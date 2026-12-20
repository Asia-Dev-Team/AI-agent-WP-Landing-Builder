<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

/**
 * LibraryInterface on WordPress: attachments through the core functions, so the media library,
 * its caches and the hooks of other plugins behave as for any upload (the existing media
 * library). Nothing here changes WordPress globally.
 */
final class WpLibrary implements LibraryInterface
{
	public function get(int $id): ?array
	{
		if ($id < 1) {
			return null;
		}
		$post = get_post($id);
		if (!$post instanceof \WP_Post || $post->post_type !== 'attachment') {
			return null;
		}
		$file = (string) get_post_meta($id, '_wp_attached_file', true);
		$meta = wp_get_attachment_metadata($id, true);
		$meta = is_array($meta) ? $meta : [];
		$original = null;
		if (!empty($meta['original_image']) && function_exists('wp_get_original_image_path')) {
			$o = wp_get_original_image_path($id, true);
			$original = is_string($o) && $o !== '' ? $o : null;
		}
		$path = $file !== '' ? (string) get_attached_file($id, true) : '';
		return [
			'id' => $id,
			'mime' => (string) $post->post_mime_type,
			'title' => (string) $post->post_title,
			'caption' => (string) $post->post_excerpt,
			'description' => (string) $post->post_content,
			'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
			'file' => $file,
			'path' => $path,
			'url' => (string) (wp_get_attachment_url($id) ?: ''),
			'meta' => $meta,
			'original_path' => $original,
			'date_gmt' => (string) $post->post_date_gmt,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'parent' => (int) $post->post_parent,
		];
	}

	public function prime(array $ids): void
	{
		$ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
		if ($ids === []) {
			return;
		}
		if (function_exists('_prime_post_caches')) {
			_prime_post_caches($ids, false, true);
		} else {
			update_meta_cache('post', $ids);
		}
	}

	public function uploads(): array
	{
		$u = wp_upload_dir(null, false);
		return [
			'basedir' => (string) ($u['basedir'] ?? ''),
			'baseurl' => (string) ($u['baseurl'] ?? ''),
			'path' => (string) ($u['path'] ?? ''),
			'url' => (string) ($u['url'] ?? ''),
			'subdir' => (string) ($u['subdir'] ?? ''),
		];
	}

	public function sanitizeFileName(string $name): string
	{
		return sanitize_file_name($name);
	}

	public function uniqueFileName(string $dir, string $name): string
	{
		return wp_unique_filename($dir, $name);
	}

	public function withoutFilters(string $hook, array $classPrefixes, callable $fn): array
	{
		$removed = [];
		$hookObj = $GLOBALS['wp_filter'][$hook] ?? null;
		$callbacks = is_object($hookObj) && isset($hookObj->callbacks) && is_array($hookObj->callbacks) ? $hookObj->callbacks : [];
		foreach ($callbacks as $priority => $items) {
			foreach ((array) $items as $item) {
				$function = $item['function'] ?? null;
				if (!is_array($function) || !isset($function[0]) || !is_object($function[0])) {
					continue;
				}
				$class = get_class($function[0]);
				foreach ($classPrefixes as $prefix) {
					if (str_starts_with($class, $prefix)) {
						remove_filter($hook, $function, (int) $priority);
						$removed[] = ['function' => $function, 'priority' => (int) $priority, 'args' => (int) ($item['accepted_args'] ?? 1), 'name' => $class . '::' . (string) ($function[1] ?? '')];
						break;
					}
				}
			}
		}
		try {
			$result = $fn();
		} finally {
			foreach ($removed as $r) {
				add_filter($hook, $r['function'], $r['priority'], $r['args']);
			}
		}
		return [$result, array_column($removed, 'name')];
	}

	public function insert(string $absPath, array $data): int
	{
		$this->requireAdminIncludes();
		$uploads = $this->uploads();
		$rel = ltrim(str_starts_with($absPath, $uploads['basedir']) ? substr($absPath, strlen($uploads['basedir'])) : basename($absPath), '/');
		$id = wp_insert_attachment(wp_slash([
			'post_mime_type' => $data['mime'],
			'post_title' => $data['title'],
			'post_excerpt' => $data['caption'] ?? '',
			'post_content' => $data['description'] ?? '',
			'post_status' => 'inherit',
			'guid' => $uploads['baseurl'] . '/' . $rel,
		]), $absPath, 0, true);
		if ($id instanceof \WP_Error) {
			throw new \RuntimeException('wp_insert_attachment: ' . $id->get_error_message());
		}
		if (!is_int($id) || $id < 1) {
			throw new \RuntimeException('wp_insert_attachment returned no id');
		}
		return $id;
	}

	public function generateMeta(int $id, string $absPath, array $extra = [], bool $wpSizes = true): array
	{
		$this->requireAdminIncludes();
		$meta = $wpSizes ? wp_generate_attachment_metadata($id, $absPath) : [];
		$meta = (is_array($meta) ? $meta : []) + $extra;
		if (!isset($meta['file']) && function_exists('_wp_relative_upload_path')) {
			$meta['file'] = _wp_relative_upload_path($absPath);
		}
		if (!isset($meta['filesize']) && is_file($absPath)) {
			$meta['filesize'] = (int) filesize($absPath);
		}
		wp_update_attachment_metadata($id, $meta);
		return $meta;
	}

	public function updateFields(int $id, array $fields): void
	{
		$post = ['ID' => $id];
		foreach (['title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content'] as $k => $col) {
			if (array_key_exists($k, $fields)) {
				$post[$col] = (string) $fields[$k];
			}
		}
		if (count($post) > 1) {
			$r = wp_update_post(wp_slash($post), true);
			if ($r instanceof \WP_Error) {
				throw new \RuntimeException('wp_update_post: ' . $r->get_error_message());
			}
		}
		if (array_key_exists('alt', $fields)) {
			update_post_meta($id, '_wp_attachment_image_alt', wp_slash((string) $fields['alt']));
		}
	}

	public function setFile(int $id, string $absPath, string $mime): void
	{
		update_attached_file($id, $absPath);
		$r = wp_update_post(['ID' => $id, 'post_mime_type' => $mime], true);
		if ($r instanceof \WP_Error) {
			throw new \RuntimeException('wp_update_post: ' . $r->get_error_message());
		}
	}

	public function delete(int $id): bool
	{
		return (bool) wp_delete_attachment($id, true);
	}

	public function deleteFiles(int $id, array $meta, string $absFile): void
	{
		$this->requireAdminIncludes();
		$backup = get_post_meta($id, '_wp_attachment_backup_sizes', true);
		wp_delete_attachment_files($id, $meta, is_array($backup) ? $backup : [], $absFile);
	}

	public function head(string $url, int $timeout): array
	{
		$start = microtime(true);
		$r = wp_safe_remote_head($url, ['timeout' => $timeout, 'redirection' => 0, 'limit_response_size' => 1024]);
		$elapsed = (int) round((microtime(true) - $start) * 1000);
		if ($r instanceof \WP_Error) {
			return ['status' => 0, 'content_type' => '', 'length' => null, 'error' => $r->get_error_message(), 'elapsed_ms' => $elapsed];
		}
		$len = wp_remote_retrieve_header($r, 'content-length');
		return [
			'status' => (int) wp_remote_retrieve_response_code($r),
			'content_type' => (string) wp_remote_retrieve_header($r, 'content-type'),
			'length' => is_numeric($len) ? (int) $len : null,
			'error' => null,
			'elapsed_ms' => $elapsed,
		];
	}

	public function maxUploadSize(): int
	{
		return (int) wp_max_upload_size();
	}

	public function editorSupports(string $mime): bool
	{
		return (bool) wp_image_editor_supports(['mime_type' => $mime]);
	}

	public function isAgentContext(): bool
	{
		return (defined('REST_REQUEST') && constant('REST_REQUEST'))
			|| (defined('WP_CLI') && constant('WP_CLI'))
			|| (function_exists('wp_doing_cron') && wp_doing_cron());
	}

	public function action(string $hook, mixed ...$args): void
	{
		do_action($hook, ...$args);
	}

	private function requireAdminIncludes(): void
	{
		foreach (['image.php', 'file.php', 'media.php'] as $f) {
			if (is_file(ABSPATH . 'wp-admin/includes/' . $f)) {
				require_once ABSPATH . 'wp-admin/includes/' . $f;
			}
		}
	}
}
