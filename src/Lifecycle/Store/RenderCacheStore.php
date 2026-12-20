<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Store;

use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * Ready HTML of published versions (table trl_render_cache, "fast path").
 *
 * Row: version_id, variant (SHA-256 of what the HTML depends on besides the snapshot — see
 * Http\PageResponder::variant()), hash (SHA-256 of the HTML — the ETag), html, css, created_at.
 * The css column holds the variant's service envelope as JSON — {v, headers, valid_until, links,
 * rendered_at, render_ms, css_bytes}: response headers of the page (X-Robots-Tag of the indexing rules…),
 * the moment the HTML stops being valid (nearest validity boundary of its values), and the public URLs of
 * the landings it links to at render time (a changed URL makes the row stale). The page CSS itself is
 * inside the HTML (or in its own file). The table has a two-column key, so it is queried directly.
 */
final class RenderCacheStore
{
	public function __construct(private readonly Schema $schema)
	{
	}

	public function table(): string
	{
		return $this->schema->table('render_cache');
	}

	/** @return array{version_id:string, variant:string, hash:string, html:string, envelope:array, created_at:string}|null */
	public function find(string $versionId, string $variant): ?array
	{
		return $this->row('WHERE `version_id` = %s AND `variant` = %s LIMIT 1', [$versionId, $variant]);
	}

	/** Any stored variant of a version (the fallback when a render fails), or null. */
	public function anyVariant(string $versionId): ?array
	{
		return $this->row('WHERE `version_id` = %s ORDER BY `created_at` DESC LIMIT 1', [$versionId]);
	}

	/** Store a variant atomically (REPLACE by the key), then drop the other variants of the version. */
	public function put(string $versionId, string $variant, string $html, array $envelope, int $now): void
	{
		$this->exec('REPLACE INTO `' . $this->table() . '` (`version_id`, `variant`, `hash`, `html`, `css`, `created_at`) VALUES (%s, %s, %s, %s, %s, %s)', [
			$versionId, $variant, hash('sha256', $html), $html, Json::encode($envelope), gmdate('Y-m-d H:i:s', $now),
		]);
		$this->exec('DELETE FROM `' . $this->table() . '` WHERE `version_id` = %s AND `variant` <> %s', [$versionId, $variant]);
	}

	/** Drop every variant of these versions. @param list<string> $versionIds @return int rows removed */
	public function forget(array $versionIds): int
	{
		$ids = array_values(array_unique(array_filter($versionIds, static fn (mixed $v): bool => is_string($v) && $v !== '')));
		$n = 0;
		foreach (array_chunk($ids, 200) as $chunk) {
			$n += $this->exec('DELETE FROM `' . $this->table() . '` WHERE `version_id` IN (' . implode(', ', array_fill(0, count($chunk), '%s')) . ')', $chunk);
		}
		return $n;
	}

	/** Variants stored for a version (no HTML), for diagnostics. @return list<array> */
	public function variants(string $versionId): array
	{
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare('SELECT `variant`, `hash`, `css`, `created_at` FROM `' . $this->table() . '` WHERE `version_id` = %s', $versionId), ARRAY_A);
		$this->check();
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $r) {
			$out[] = ['variant' => (string) $r['variant'], 'hash' => (string) $r['hash'], 'envelope' => self::envelope($r['css'] ?? null), 'created_at' => str_replace(' ', 'T', (string) $r['created_at']) . 'Z'];
		}
		return $out;
	}

	/** Cached version ids after $after, in order (the periodic clean-up walks the table page by page). @return list<string> */
	public function versionIds(string $after, int $limit): array
	{
		global $wpdb;
		$rows = $wpdb->get_col($wpdb->prepare('SELECT `version_id` FROM `' . $this->table() . '` WHERE `version_id` > %s ORDER BY `version_id` LIMIT %d', $after, max(1, $limit)));
		$this->check();
		return array_values(array_unique(array_map('strval', is_array($rows) ? $rows : [])));
	}

	private function row(string $where, array $args): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare('SELECT `version_id`, `variant`, `hash`, `html`, `css`, `created_at` FROM `' . $this->table() . '` ' . $where, ...$args), ARRAY_A);
		$this->check();
		if (!is_array($row)) {
			return null;
		}
		return [
			'version_id' => (string) $row['version_id'],
			'variant' => (string) $row['variant'],
			'hash' => (string) $row['hash'],
			'html' => (string) $row['html'],
			'envelope' => self::envelope($row['css'] ?? null),
			'created_at' => (string) $row['created_at'],
		];
	}

	private function exec(string $sql, array $args): int
	{
		global $wpdb;
		$n = $wpdb->query($wpdb->prepare($sql, ...$args));
		if ($n === false) {
			$this->fail();
		}
		return (int) $n;
	}

	private function check(): void
	{
		global $wpdb;
		if ((string) $wpdb->last_error !== '') {
			$this->fail();
		}
	}

	private function fail(): never
	{
		global $wpdb;
		error_log('[ai-agent-wp-landing-builder] database error (render cache): ' . (string) $wpdb->last_error);
		throw new TrlException('trl_internal', 'Database error.');
	}

	private static function envelope(?string $json): array
	{
		if ($json === null || $json === '') {
			return [];
		}
		try {
			$v = Json::decode($json);
		} catch (TrlException) {
			return [];
		}
		return is_array($v) ? $v : [];
	}
}
