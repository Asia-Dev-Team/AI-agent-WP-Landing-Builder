<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Assets;

use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Files the style module writes into uploads: page CSS and JS bundles
 * (uploads/trl/css, uploads/trl/js), web app manifests (uploads/trl/manifests) and font files
 * (uploads/trl-fonts/<project>). Never inside the plugin folder (a plugin update would wipe them).
 *
 * Names are content-addressed by the callers (hash of the content), so a file never changes once
 * written: a site's service worker may cache static files without a query string forever, and a new
 * content is a new name.
 *
 * Writing: temporary file in the same folder + rename() under an exclusive flock() of the folder's
 * lock file — no races between PHP workers, no half-written files visible to nginx.
 */
final class AssetStore
{
	/** Relative folders the store may write to (pattern on the folder below uploads). */
	private const FOLDERS = '#^(trl/(css|js|manifests)|trl-fonts/[a-z0-9_-]{1,64})$#D';

	private string $baseDir;

	private string $baseUrl;

	public function __construct(?string $baseDir = null, ?string $baseUrl = null)
	{
		if ($baseDir === null || $baseUrl === null) {
			$u = function_exists('wp_get_upload_dir') ? wp_get_upload_dir() : [];
			$baseDir ??= (string) ($u['basedir'] ?? '');
			$baseUrl ??= (string) ($u['baseurl'] ?? '');
		}
		$this->baseDir = rtrim($baseDir, '/');
		$this->baseUrl = rtrim($baseUrl, '/');
	}

	public function path(string $folder, string $name): string
	{
		self::check($folder, $name);
		return $this->baseDir . '/' . $folder . '/' . $name;
	}

	/** Absolute URL of a stored file. */
	public function url(string $folder, string $name): string
	{
		self::check($folder, $name);
		return $this->baseUrl . '/' . $folder . '/' . $name;
	}

	/** Root-relative URL ("/wp-content/uploads/trl/css/…"): survives a change of the site host. */
	public function relativeUrl(string $folder, string $name): string
	{
		$url = $this->url($folder, $name);
		$path = parse_url($url, PHP_URL_PATH);
		return is_string($path) && $path !== '' ? $path : $url;
	}

	public function exists(string $folder, string $name): bool
	{
		return is_file($this->path($folder, $name));
	}

	public function read(string $folder, string $name): ?string
	{
		$p = $this->path($folder, $name);
		if (!is_file($p)) {
			return null;
		}
		$s = file_get_contents($p);
		return $s === false ? null : $s;
	}

	/**
	 * Write a file atomically unless a file of the same size already exists (content-addressed names).
	 *
	 * @return array{path:string, url:string, written:bool}
	 * @throws TrlException trl_style_asset_write
	 */
	public function put(string $folder, string $name, string $content): array
	{
		$target = $this->path($folder, $name);
		$dir = dirname($target);
		if (is_file($target) && filesize($target) === strlen($content)) {
			return ['path' => $target, 'url' => $this->url($folder, $name), 'written' => false];
		}
		if ($this->baseDir === '' || (!is_dir($dir) && !self::mkdir($dir))) {
			throw new TrlException('trl_style_asset_write', "Cannot create the folder for generated files ({$folder}).");
		}
		$lock = @fopen($dir . '/.trl.lock', 'c');
		if ($lock === false) {
			throw new TrlException('trl_style_asset_write', "The folder for generated files is not writable ({$folder}).");
		}
		try {
			flock($lock, LOCK_EX);
			clearstatcache(true, $target);
			if (is_file($target) && filesize($target) === strlen($content)) {
				return ['path' => $target, 'url' => $this->url($folder, $name), 'written' => false];
			}
			$tmp = @tempnam($dir, '.trl-');
			if ($tmp === false) {
				throw new TrlException('trl_style_asset_write', "Cannot create a temporary file ({$folder}).");
			}
			if (@file_put_contents($tmp, $content) !== strlen($content) || !@chmod($tmp, 0644) || !@rename($tmp, $target)) {
				@unlink($tmp);
				throw new TrlException('trl_style_asset_write', "Cannot write a generated file ({$folder}/{$name}).");
			}
			return ['path' => $target, 'url' => $this->url($folder, $name), 'written' => true];
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	public function delete(string $folder, string $name): bool
	{
		$p = $this->path($folder, $name);
		return is_file($p) && @unlink($p);
	}

	/**
	 * Remove generated files older than $minAgeSeconds that are not in $keep (names). For CSS/JS
	 * bundles and manifests no longer referenced by any cached page (the caller — lifecycle module —
	 * knows which names are in use).
	 *
	 * @param list<string> $keep
	 * @return list<string> removed names
	 */
	public function prune(string $folder, array $keep, int $minAgeSeconds): array
	{
		self::check($folder, 'x');
		$dir = $this->baseDir . '/' . $folder;
		$removed = [];
		$keepSet = array_flip($keep);
		foreach (glob($dir . '/*') ?: [] as $file) {
			$name = basename($file);
			if (isset($keepSet[$name]) || str_starts_with($name, '.') || !is_file($file)) {
				continue;
			}
			if (time() - (int) filemtime($file) >= $minAgeSeconds && @unlink($file)) {
				$removed[] = $name;
			}
		}
		return $removed;
	}

	private static function check(string $folder, string $name): void
	{
		if (!preg_match(self::FOLDERS, $folder) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,190}$/D', $name) || str_contains($name, '..')) {
			throw new \InvalidArgumentException("Bad generated file location: {$folder}/{$name}");
		}
	}

	private static function mkdir(string $dir): bool
	{
		if (function_exists('wp_mkdir_p')) {
			return wp_mkdir_p($dir);
		}
		return @mkdir($dir, 0755, true) || is_dir($dir);
	}
}
