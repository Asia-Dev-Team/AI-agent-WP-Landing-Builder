<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Probe;

/**
 * WordPressProbe on the live site: direct indexed queries to wp_posts / wp_terms / wp_users /
 * wp_postmeta (no WP_Query: ~190 000 posts), get_page_by_path() (one indexed query, object-cached),
 * the rewrite rules and the document root. Read-only.
 */
final class WpProbe implements WordPressProbe
{
	/** Statuses that make a post an existing object or a pending one (drafts — warnings). */
	private const STATUSES = ['publish', 'future', 'private', 'draft', 'pending'];

	public function rewriteRules(): array
	{
		global $wp_rewrite;
		if (!is_object($wp_rewrite) || !method_exists($wp_rewrite, 'wp_rewrite_rules')) {
			return [];
		}
		$rules = $wp_rewrite->wp_rewrite_rules();
		return is_array($rules) ? $rules : [];
	}

	public function useVerbosePageRules(): bool
	{
		global $wp_rewrite;
		return is_object($wp_rewrite) && !empty($wp_rewrite->use_verbose_page_rules);
	}

	public function pageByPath(string $path): ?array
	{
		$page = get_page_by_path($path);
		if (!$page instanceof \WP_Post) {
			return null;
		}
		// The check of WP::parse_request(): a verbose page rule matches unless the status is "hidden".
		$st = get_post_status_object($page->post_status);
		$matches = $st !== null && !(!$st->public && !$st->protected && !$st->private && $st->exclude_from_search);
		return $this->postObject($page) + ['verbose_match' => $matches];
	}

	public function postByName(string $slug, string $postType): ?array
	{
		global $wpdb;
		$in = "'" . implode("','", self::STATUSES) . "'";
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status IN ({$in})"
			. " ORDER BY FIELD(post_status, 'publish', 'private', 'future', 'pending', 'draft') LIMIT 1",
			self::wpSlug($slug),
			$postType,
		), ARRAY_A);
		return is_array($row) ? $this->rowObject($row) : null;
	}

	public function attachmentByName(string $slug): ?array
	{
		global $wpdb;
		$id = (int) $wpdb->get_var($wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'attachment' AND post_status = 'inherit' LIMIT 1",
			self::wpSlug($slug),
		));
		if ($id <= 0) {
			return null;
		}
		$post = get_post($id);
		if (!$post instanceof \WP_Post) {
			return null;
		}
		$path = wp_parse_url((string) get_attachment_link($post), PHP_URL_PATH);
		return $this->postObject($post) + ['path' => is_string($path) ? $path : null];
	}

	public function postById(int $id): ?array
	{
		$post = $id > 0 ? get_post($id) : null;
		return $post instanceof \WP_Post && in_array($post->post_status, [...self::STATUSES, 'inherit'], true) ? $this->postObject($post) : null;
	}

	public function termBySlug(string $taxonomy, string $slug): ?array
	{
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT t.term_id, t.name FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.slug = %s AND tt.taxonomy = %s LIMIT 1",
			self::wpSlug($slug),
			$taxonomy,
		), ARRAY_A);
		if (!is_array($row)) {
			return null;
		}
		$link = get_term_link((int) $row['term_id'], $taxonomy);
		return ['type' => 'term:' . $taxonomy, 'id' => (int) $row['term_id'], 'title' => (string) $row['name'], 'url' => is_string($link) ? $link : null];
	}

	public function userByNicename(string $nicename): ?array
	{
		global $wpdb;
		$id = (int) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE user_nicename = %s LIMIT 1", self::wpSlug($nicename)));
		return $id > 0 ? ['type' => 'user', 'id' => $id, 'title' => null, 'url' => get_author_posts_url($id)] : null;
	}

	public function queryVarOwner(string $var): ?array
	{
		foreach (get_taxonomies([], 'objects') as $tax) {
			if (!empty($tax->query_var) && $tax->query_var === $var) {
				return ['kind' => 'taxonomy', 'name' => (string) $tax->name];
			}
		}
		foreach (get_post_types([], 'objects') as $type) {
			if (!empty($type->query_var) && $type->query_var === $var) {
				return ['kind' => 'post_type', 'name' => (string) $type->name];
			}
		}
		return null;
	}

	public function oldSlugOwners(string $slug): array
	{
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT p.ID, p.post_type, p.post_status, p.post_title FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id"
			. " WHERE m.meta_key = '_wp_old_slug' AND m.meta_value = %s AND p.post_status = 'publish' LIMIT 5",
			self::wpSlug($slug),
		), ARRAY_A);
		return array_map([$this, 'rowObject'], is_array($rows) ? $rows : []);
	}

	public function draftsWithSlug(string $slug): array
	{
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare(
			"SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} WHERE post_name = %s AND post_status IN ('draft', 'pending') AND post_type NOT IN ('revision', 'nav_menu_item', %s) LIMIT 5",
			self::wpSlug($slug),
			\AsiaDevTeam\LandingBuilder\Core\PostType::NAME,
		), ARRAY_A);
		return array_map([$this, 'rowObject'], is_array($rows) ? $rows : []);
	}

	public function fileAt(string $decodedPath): ?array
	{
		$roots = array_unique(array_filter([
			rtrim(ABSPATH, '/'),
			isset($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/') : '',
		]));
		$segments = array_values(array_filter(explode('/', $decodedPath), static fn (string $s): bool => $s !== ''));
		if ($segments === []) {
			return null;
		}
		foreach ($roots as $root) {
			foreach (array_unique([implode('/', $segments), mb_strtolower(implode('/', $segments), 'UTF-8')]) as $rel) {
				$parts = explode('/', $rel);
				$path = $root;
				foreach ($parts as $i => $part) {
					$path .= '/' . $part;
					$isLast = $i === count($parts) - 1;
					if ($isLast && is_file($path)) {
						return ['type' => 'file', 'id' => '/' . $rel];
					}
					if (is_dir($path)) {
						return ['type' => 'directory', 'id' => '/' . implode('/', array_slice($parts, 0, $i + 1)) . '/'];
					}
					if (!$isLast && is_file($path)) {
						return ['type' => 'file', 'id' => '/' . implode('/', array_slice($parts, 0, $i + 1))];
					}
				}
			}
		}
		return null;
	}

	public function indexNowKey(): ?string
	{
		$o = get_option('recrawler_index_now');
		$key = is_array($o) && isset($o['api_key']) && is_string($o['api_key']) ? $o['api_key'] : '';
		return $key !== '' ? $key : null;
	}

	public function permalinkPath(int $postId): ?string
	{
		$link = get_permalink($postId);
		$path = is_string($link) ? wp_parse_url($link, PHP_URL_PATH) : null;
		return is_string($path) ? $path : null;
	}

	/**
	 * Decoded segment → the form WordPress stores in post_name / slug / user_nicename: lower case,
	 * non-ASCII bytes percent-encoded with lower-case hex (as sanitize_title_with_dashes() does).
	 */
	public static function wpSlug(string $decoded): string
	{
		$s = mb_strtolower($decoded, 'UTF-8');
		return (string) preg_replace_callback('/[\x80-\xFF]/', static fn (array $m): string => '%' . bin2hex($m[0]), $s);
	}

	private function postObject(\WP_Post $p): array
	{
		$link = get_permalink($p);
		return ['type' => (string) $p->post_type, 'id' => (int) $p->ID, 'status' => (string) $p->post_status, 'title' => (string) $p->post_title, 'url' => is_string($link) ? $link : null];
	}

	private function rowObject(array $r): array
	{
		$id = (int) $r['ID'];
		$link = get_permalink($id);
		return ['type' => (string) $r['post_type'], 'id' => $id, 'status' => (string) $r['post_status'], 'title' => (string) $r['post_title'], 'url' => is_string($link) ? $link : null];
	}
}
