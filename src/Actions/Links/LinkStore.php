<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Links;

use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Repository;

/**
 * Table trl_links: internal links of the published versions — from_landing, to_landing,
 * node_id, anchor, attrs (JSON), kind (manual | auto | nav | breadcrumb | catalog). Rewritten for a landing when
 * it is published, removed when it is taken down or deleted.
 */
class LinkStore extends Repository
{
	protected const TABLE = 'links';
	protected const JSON = ['attrs'];
	protected const ENTITY = 'Link';

	/** Replace the outgoing links of a landing. @param list<array{to:string, node:string, anchor:?string, attrs:?array, kind:string}> $rows */
	public function replaceFrom(string $landingId, array $rows): void
	{
		$this->deleteFrom($landingId);
		foreach ($rows as $r) {
			$this->insert([
				'from_landing' => $landingId,
				'to_landing' => $r['to'],
				'node_id' => mb_substr($r['node'], 0, 80),
				'anchor' => $r['anchor'] === null ? null : mb_substr($r['anchor'], 0, 1000),
				'attrs' => $r['attrs'] === null || $r['attrs'] === [] ? null : $r['attrs'],
				'kind' => $r['kind'],
			]);
		}
	}

	/** @throws TrlException trl_internal when the delete fails (a publication must not keep stale rows) */
	public function deleteFrom(string $landingId): void
	{
		global $wpdb;
		if ($wpdb->query($wpdb->prepare('DELETE FROM `' . $this->tableName() . '` WHERE `from_landing` = %s', $landingId)) === false) {
			error_log('[ai-agent-wp-landing-builder] trl_links delete: ' . (string) $wpdb->last_error);
			throw new TrlException('trl_internal');
		}
	}

	/** Rows at most in one answer (more — truncated). */
	public const MAX_ROWS = 20000;

	/**
	 * Rows from or to these landings (null — all).
	 *
	 * @param list<string>|null $landingIds
	 * @return array{rows: list<array>, truncated: bool}
	 */
	public function rows(?array $landingIds = null, string $column = 'from_landing'): array
	{
		global $wpdb;
		$col = $column === 'to_landing' ? 'to_landing' : 'from_landing';
		$sql = 'SELECT `from_landing`, `to_landing`, `node_id`, `anchor`, `attrs`, `kind` FROM `' . $this->tableName() . '`';
		$args = [];
		if ($landingIds !== null) {
			if ($landingIds === []) {
				return ['rows' => [], 'truncated' => false];
			}
			$sql .= " WHERE `{$col}` IN (" . implode(', ', array_fill(0, count($landingIds), '%s')) . ')';
			$args = array_values($landingIds);
		}
		$sql .= ' ORDER BY `id` LIMIT ' . (self::MAX_ROWS + 1);
		$rows = $wpdb->get_results($args === [] ? $sql : $wpdb->prepare($sql, ...$args), ARRAY_A);
		$out = [];
		foreach (is_array($rows) ? $rows : [] as $r) {
			$attrs = is_string($r['attrs'] ?? null) && $r['attrs'] !== '' ? Json::decode($r['attrs']) : null;
			$out[] = [
				'from' => (string) $r['from_landing'],
				'to' => (string) $r['to_landing'],
				'node' => (string) $r['node_id'],
				'anchor' => $r['anchor'] === null ? null : (string) $r['anchor'],
				'attrs' => is_array($attrs) ? $attrs : null,
				'kind' => (string) $r['kind'],
			];
		}
		$cut = count($out) > self::MAX_ROWS;
		return ['rows' => $cut ? array_slice($out, 0, self::MAX_ROWS) : $out, 'truncated' => $cut];
	}
}
