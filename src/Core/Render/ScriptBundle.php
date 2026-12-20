<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

use AsiaDevTeam\LandingBuilder\Core\Hooks;

/**
 * One deferred file with the client modules a page uses: the files
 * assets/js/<module>.js concatenated in a stable order into uploads/trl/js/<content hash>.js.
 * Written once, atomically; the name changes with the content, so caches (nginx, browsers, a site's
 * service worker that keeps unversioned static files forever) never serve a stale bundle, and a
 * published snapshot keeps pointing at the bundle it was rendered with.
 */
final class ScriptBundle
{
	/**
	 * URL of one client file that is loaded on demand (an analytics adapter fetched by events.js after consent):
	 * assets/js/<relative> minified (Hooks::SCRIPT_BUNDLE_CODE) into uploads/trl/js/<hash>.js. $relative —
	 * lower-case path segments ("integrations/ga4.js"). Null — no such file or uploads not writable (then the
	 * caller links the plugin file with ?v=).
	 */
	public static function assetUrl(string $relative, bool $write = true): ?string
	{
		if (!function_exists('wp_upload_dir') || !preg_match('#^[a-z0-9-]+(/[a-z0-9-]+)*\.js$#D', $relative)) {
			return null;
		}
		$file = TRL_DIR . 'assets/js/' . $relative;
		$code = is_file($file) ? file_get_contents($file) : false;
		if ($code === false) {
			return null;
		}
		$js = "/* trl:{$relative} */\n" . rtrim($code) . "\n;\n";
		return self::store($js, [$relative], $write);
	}

	/**
	 * @param list<string> $modules client module names (RenderContext::useScript)
	 * @param bool $write create the file if it is missing; false for API renders (GET …/html, validate, dry
	 *                    run): the URL is returned only when the bundle already exists
	 * @return string|null URL of the bundle; null — nothing to bundle, not written yet (with $write false) or
	 *                     uploads not writable (the template then links the module files one by one)
	 */
	public static function url(array $modules, bool $write = true): ?string
	{
		if (!function_exists('wp_upload_dir')) {
			return null;
		}
		$modules = array_values(array_unique($modules));
		sort($modules);
		$parts = [];
		foreach ($modules as $m) {
			if (!preg_match('/^[a-z][a-z0-9-]*$/D', $m)) {
				continue;
			}
			$file = TRL_DIR . 'assets/js/' . $m . '.js';
			if (!is_file($file)) {
				continue;
			}
			$code = file_get_contents($file);
			if ($code === false) {
				return null;
			}
			$parts[] = "/* trl:{$m} */\n" . rtrim($code) . "\n;";
		}
		if ($parts === []) {
			return null;
		}
		$js = implode("\n", $parts) . "\n";
		return self::store($js, $modules, $write);
	}

	/** Minify (filter), name by content hash, write once under a lock; the URL or null. */
	private static function store(string $js, array $modules, bool $write): ?string
	{
		if (function_exists('apply_filters')) {
			$filtered = apply_filters(Hooks::SCRIPT_BUNDLE_CODE, $js, $modules);
			if (is_string($filtered) && $filtered !== '') {
				$js = $filtered;
			}
		}
		$name = substr(sha1($js), 0, 20) . '.js';
		$up = wp_upload_dir(null, false);
		if (!is_array($up) || !empty($up['error']) || empty($up['basedir']) || empty($up['baseurl'])) {
			return null;
		}
		$dir = rtrim((string) $up['basedir'], '/') . '/trl/js';
		$path = $dir . '/' . $name;
		if (!is_file($path)) {
			if (!$write || !wp_mkdir_p($dir)) {
				return null;
			}
			// one writer at a time (two first renders of a new bundle), atomic rename: readers never see half a file
			$lock = fopen($dir . '/.lock', 'c');
			if ($lock === false || !flock($lock, LOCK_EX)) {
				return null;
			}
			try {
				if (!is_file($path)) {
					$tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
					if (file_put_contents($tmp, $js) === false || !rename($tmp, $path)) {
						if (is_file($tmp)) {
							unlink($tmp);
						}
						return null;
					}
				}
			} finally {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		}
		return rtrim((string) $up['baseurl'], '/') . '/trl/js/' . $name;
	}
}
