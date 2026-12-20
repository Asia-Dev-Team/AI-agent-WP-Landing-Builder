<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Who uses an attachment (dependency check before replacement and deletion).
 *
 * Builder: working copies of landings and published versions — the dependency graph (A2's
 * DependencyServiceInterface; trl_dependencies directly while A2 is absent).
 * Site: featured images and image meta that hold the attachment ID; post meta, term meta and options that
 * contain the file path; post contents. wp_posts can be large, so post contents are searched synchronously only among posts modified after the upload (a post can contain
 * the file only if it was edited after it existed) and only while they are few
 * (media.usage_sync_posts_max); otherwise the long operation "media.usage-scan" does a full scan and its
 * result counts for media.usage_scan_ttl seconds.
 */
final class UsageFinder
{
	/** Meta keys that may hold an attachment ID (as the whole value). */
	private const META_ID_KEYS = ['image', 'thumbnail', 'logo', 'icon', 'photo', 'media', 'attachment', 'gallery', 'banner', 'cover', 'avatar'];

	private const EXCLUDED_POST_TYPES = ['revision', 'attachment', 'trl_landing'];

	/**
	 * @param \Closure(): ?DependencyServiceInterface $deps
	 * @param \Closure(): array $settings
	 */
	public function __construct(
		private readonly MetaStore $store,
		private readonly \Closure $deps,
		private readonly \Closure $settings,
	) {
	}

	/**
	 * Use by the builder.
	 *
	 * @return array{working: list<array>, published: list<array>, old_versions: list<array>}
	 */
	public function builder(int $id): array
	{
		$service = ($this->deps)();
		$working = [];
		$published = [];
		$old = [];
		if ($service instanceof DependencyServiceInterface) {
			$d = $service->dependents('media', (string) $id);
			foreach ($d['working'] ?? [] as $w) {
				$working[$w['landing_id']]['contexts'][] = $w['context'];
			}
			foreach ($d['published'] ?? [] as $p) {
				$row = ['landing_id' => $p['landing_id'], 'version_id' => $p['version_id']];
				if (!empty($p['current'])) {
					$published[] = $row;
				} else {
					$old[] = $row;
				}
			}
		} else {
			$versionIds = [];
			foreach ($this->store->dependents([$id]) as $r) {
				if ($r['from_type'] === 'version') {
					$versionIds[$r['from_id']] = true;
				} else {
					$working[$r['from_id']]['contexts'][] = $r['context'];
				}
			}
			$versions = $this->store->versions(array_keys($versionIds));
			$vLandings = $this->store->landings(array_values(array_unique(array_column($versions, 'landing_id'))));
			foreach ($versions as $v) {
				$row = ['landing_id' => $v['landing_id'], 'version_id' => $v['id'], 'number' => $v['number']];
				if (($vLandings[$v['landing_id']]['published_version_id'] ?? null) === $v['id']) {
					$published[] = $row;
				} else {
					$old[] = $row;
				}
			}
		}
		$names = $this->store->landings(array_values(array_unique([...array_keys($working), ...array_column($published, 'landing_id'), ...array_column($old, 'landing_id')])));
		$named = static fn (array $r): array => $r + ['landing_name' => $names[$r['landing_id']]['name'] ?? null, 'landing_status' => $names[$r['landing_id']]['status'] ?? null];
		$w = [];
		foreach ($working as $landingId => $info) {
			$w[] = $named(['landing_id' => (string) $landingId, 'contexts' => array_values(array_unique($info['contexts']))]);
		}
		return ['working' => $w, 'published' => array_map($named, $published), 'old_versions' => array_map($named, $old)];
	}

	/**
	 * Use by the rest of the site (synchronous part).
	 *
	 * @return array{featured_image: list<int>, postmeta: list<array>, termmeta: list<array>, options: list<string>,
	 *               posts_content: array, attached_to: ?int, in_use: bool, complete: bool}
	 */
	public function site(array $att, ?array $metaRow): array
	{
		global $wpdb;
		$id = (int) $att['id'];
		$s = ($this->settings)();
		$patterns = self::patterns($att);
		$like = static fn (string $col): string => '(' . implode(' OR ', array_fill(0, count($patterns), "({$col} LIKE %s AND {$col} REGEXP %s)")) . ')';
		$pargs = array_merge(...array_map(static fn (array $p): array => $p, $patterns ?: [[]]));
		$keyLike = '(' . implode(' OR ', array_fill(0, count(self::META_ID_KEYS), 'meta_key LIKE %s')) . ')';
		$keyArgs = array_map(static fn (string $k): string => '%' . $k . '%', self::META_ID_KEYS);

		$featured = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 100", (string) $id)));
		// one pass over post meta: image-like keys holding the ID, or any value containing the file path
		$postmeta = [];
		$sql = "SELECT post_id, meta_key, meta_value = %s AS by_id FROM {$wpdb->postmeta} WHERE post_id <> %d AND meta_key <> '_thumbnail_id' AND ((meta_value = %s AND {$keyLike})" . ($patterns !== [] ? ' OR ' . $like('meta_value') : '') . ') LIMIT 100';
		foreach ((array) $wpdb->get_results($wpdb->prepare($sql, (string) $id, $id, (string) $id, ...$keyArgs, ...$pargs), ARRAY_A) as $r) {
			$postmeta[] = ['post_id' => (int) $r['post_id'], 'meta_key' => (string) $r['meta_key'], 'by' => !empty($r['by_id']) ? 'id' : 'path'];
		}
		$termmeta = [];
		if (isset($wpdb->termmeta)) {
			$sql = "SELECT term_id, meta_key FROM {$wpdb->termmeta} WHERE (meta_value = %s AND {$keyLike})" . ($patterns !== [] ? ' OR ' . $like('meta_value') : '') . ' LIMIT 50';
			foreach ((array) $wpdb->get_results($wpdb->prepare($sql, (string) $id, ...$keyArgs, ...$pargs), ARRAY_A) as $r) {
				$termmeta[] = ['term_id' => (int) $r['term_id'], 'meta_key' => (string) $r['meta_key']];
			}
		}
		$sql = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s AND ((option_name IN ('site_icon', 'site_logo') AND option_value = %s) OR option_value LIKE %s"
			. ($patterns !== [] ? ' OR ' . $like('option_value') : '') . ') LIMIT 50';
		$options = array_map('strval', (array) $wpdb->get_col($wpdb->prepare($sql, $wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%', (string) $id, '%' . $wpdb->esc_like('"custom_logo";i:' . $id . ';') . '%', ...$pargs)));

		$posts = ['checked' => false, 'scope' => null, 'found' => [], 'scanned_at' => null, 'reason' => null];
		if ($patterns !== []) {
			$since = (string) ($att['date_gmt'] ?? '');
			$since = preg_match('/^\d{4}-\d{2}-\d{2} /', $since) === 1 && $since !== '0000-00-00 00:00:00' ? $since : '1970-01-01 00:00:00';
			$types = implode(', ', array_fill(0, count(self::EXCLUDED_POST_TYPES), '%s'));
			$count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_modified_gmt >= %s AND post_type NOT IN ({$types})", $since, ...self::EXCLUDED_POST_TYPES));
			$scan = $metaRow['usage_scan'] ?? null;
			$scanFresh = is_array($scan) && isset($scan['at']) && strtotime((string) $scan['at']) >= time() - (int) $s['usage_scan_ttl'] && ($scan['file'] ?? '') === (string) $att['file'];
			if ($count <= (int) $s['usage_sync_posts_max']) {
				$rows = $wpdb->get_results($wpdb->prepare(
					"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_modified_gmt >= %s AND post_type NOT IN ({$types}) AND (" . $like('post_content') . ' OR ' . $like('post_excerpt') . ') LIMIT 100',
					$since, ...self::EXCLUDED_POST_TYPES, ...$pargs, ...$pargs,
				), ARRAY_A);
				$posts = ['checked' => true, 'scope' => 'modified_since_upload', 'found' => array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'type' => (string) $r['post_type']], (array) $rows), 'scanned_at' => gmdate('Y-m-d\TH:i:s\Z'), 'reason' => null, 'posts_checked' => $count];
			} elseif ($scanFresh) {
				$posts = ['checked' => true, 'scope' => 'full_scan', 'found' => (array) ($scan['found'] ?? []), 'scanned_at' => (string) $scan['at'], 'reason' => null];
			} else {
				$posts['reason'] = "{$count} posts were modified after the upload: a full scan is needed (POST /media/usage-scan).";
			}
		} else {
			$posts = ['checked' => true, 'scope' => 'no_file', 'found' => [], 'scanned_at' => null, 'reason' => null];
		}

		$inUse = $featured !== [] || $postmeta !== [] || $termmeta !== [] || $options !== [] || $posts['found'] !== [];
		return [
			'featured_image' => $featured,
			'postmeta' => $postmeta,
			'termmeta' => $termmeta,
			'options' => $options,
			'posts_content' => $posts,
			'attached_to' => (int) ($att['parent'] ?? 0) > 0 ? (int) $att['parent'] : null,
			'in_use' => $inUse,
			'complete' => (bool) $posts['checked'],
		];
	}

	/**
	 * Full scan of post contents (long operation "media.usage-scan").
	 *
	 * @return array{at: string, file: string, found: list<array{id: int, type: string}>}
	 */
	public function scanPosts(array $att): array
	{
		global $wpdb;
		$patterns = self::patterns($att);
		$found = [];
		if ($patterns !== []) {
			$like = static fn (string $col): string => '(' . implode(' OR ', array_fill(0, count($patterns), "({$col} LIKE %s AND {$col} REGEXP %s)")) . ')';
			$pargs = array_merge(...$patterns);
			$types = implode(', ', array_fill(0, count(self::EXCLUDED_POST_TYPES), '%s'));
			$rows = $wpdb->get_results($wpdb->prepare(
				"SELECT ID, post_type FROM {$wpdb->posts} WHERE post_type NOT IN ({$types}) AND (" . $like('post_content') . ' OR ' . $like('post_excerpt') . ') LIMIT 100',
				...self::EXCLUDED_POST_TYPES, ...$pargs, ...$pargs,
			), ARRAY_A);
			$found = array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'type' => (string) $r['post_type']], (array) $rows);
		}
		return ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'file' => (string) $att['file'], 'found' => $found];
	}

	/**
	 * Refuse an operation on an attachment used by the rest of the site (or not fully checked).
	 *
	 * @throws TrlException trl_dependency_conflict (used), trl_media_scan_required (not fully checked)
	 */
	public function assertNotUsedBySite(array $att, ?array $metaRow, string $operation): array
	{
		$site = $this->site($att, $metaRow);
		$id = (string) $att['id'];
		if ($site['in_use']) {
			$items = [];
			foreach ($site['featured_image'] as $p) {
				$items[] = Errors::item('trl_dependency_conflict', "Featured image of post {$p}.", null, 'post:' . $p, 'used_by_site');
			}
			foreach ($site['postmeta'] as $m) {
				$items[] = Errors::item('trl_dependency_conflict', "Post {$m['post_id']}, meta {$m['meta_key']}.", null, 'post:' . $m['post_id'], 'used_by_site');
			}
			foreach ($site['termmeta'] as $m) {
				$items[] = Errors::item('trl_dependency_conflict', "Term {$m['term_id']}, meta {$m['meta_key']}.", null, 'term:' . $m['term_id'], 'used_by_site');
			}
			foreach ($site['options'] as $o) {
				$items[] = Errors::item('trl_dependency_conflict', "Site option {$o}.", null, 'option:' . $o, 'used_by_site');
			}
			foreach ($site['posts_content']['found'] as $p) {
				$items[] = Errors::item('trl_dependency_conflict', "Content of {$p['type']} {$p['id']}.", null, 'post:' . $p['id'], 'used_by_site');
			}
			throw new TrlException('trl_dependency_conflict', "Attachment {$id} is used by the site outside the builder; {$operation} is not allowed. Use per-use overrides in the media reference (alt, title) or edit it through wp/v2/media.", array_slice($items, 0, 100), null, ['site_usage' => $site]);
		}
		if (!$site['complete']) {
			throw new TrlException('trl_media_scan_required', (string) $site['posts_content']['reason'], [
				Errors::item('trl_media_scan_required', (string) $site['posts_content']['reason'], null, $id, 'scan_required', ['POST /media/usage-scan']),
			], null, ['site_usage' => $site]);
		}
		return $site;
	}

	/**
	 * Search patterns of the attachment file, each a pair [LIKE, REGEXP]: the LIKE "%<dir>/<name>%" filters
	 * cheaply, the regular expression keeps only the file itself and its WordPress copies —
	 * <dir>/<name>[-WxH][-scaled|-rotated][-e<timestamp>].<ext> — so "photo-1.jpg" next to "photo.jpg" is
	 * not taken for it. A second pair for the percent-encoded form of non-ASCII names.
	 *
	 * @return list<array{0: string, 1: string}> [] — the attachment has no file
	 */
	public static function patterns(array $att): array
	{
		global $wpdb;
		$file = (string) ($att['file'] ?? '');
		if ($file === '') {
			return [];
		}
		$base = (string) preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $file);
		$base = (string) preg_replace('/-(scaled|rotated)$/', '', $base);
		$esc = static fn (string $s): string => method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($s) : addcslashes($s, '_%\\');
		$pair = static fn (string $b): array => [
			'%' . $esc($b) . '%',
			preg_quote($b, null) . '(-[0-9]+x[0-9]+)?(-scaled|-rotated)?(-e[0-9]+)?\.[A-Za-z0-9]{2,5}',
		];
		$out = [$pair($base)];
		$encoded = implode('/', array_map('rawurlencode', explode('/', $base)));
		if ($encoded !== $base) {
			$out[] = $pair($encoded);
		}
		return $out;
	}
}
