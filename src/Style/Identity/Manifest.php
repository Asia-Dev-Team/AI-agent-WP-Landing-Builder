<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Identity;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\PageTemplate;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;

/**
 * Web App Manifest of a landing. Built from the computed identity section; published pages
 * link a physical file uploads/trl/manifests/<landing>-<hash>.webmanifest (the ".json" ending would not
 * reach PHP, and a file is served by nginx directly); preview and API link the same JSON as a data: URL.
 * The name contains the hash of the content: a changed manifest is a new URL (a site's service worker
 * may keep static files forever).
 */
final class Manifest
{
	/**
	 * @param callable(int):?array $attachment attachment id → {url, mime, width, height} or null
	 * @return array|null manifest, null when identity.manifest is not enabled
	 */
	public static function build(ComputedState $state, string $publicUrl, callable $attachment): ?array
	{
		$identity = is_array($state->doc['identity'] ?? null) ? $state->doc['identity'] : [];
		$m = $identity['manifest'] ?? null;
		if (!is_array($m) || ($m['enabled'] ?? true) === false) {
			return null;
		}
		$meta = is_array($state->doc['meta'] ?? null) ? $state->doc['meta'] : [];
		$path = (string) (parse_url($publicUrl, PHP_URL_PATH) ?: '/');
		$name = (string) ($m['name'] ?? $meta['name'] ?? $state->doc['seo']['title'] ?? 'Landing');
		$out = ['name' => $name];
		if (isset($m['short_name'])) {
			$out['short_name'] = (string) $m['short_name'];
		}
		if (isset($m['description'])) {
			$out['description'] = (string) $m['description'];
		}
		$start = self::sitePath($m['start_url'] ?? null) ?? $path;
		$out['id'] = self::sitePath($m['id'] ?? null) ?? $start;
		$out['start_url'] = $start;
		$out['scope'] = self::sitePath($m['scope'] ?? null) ?? $path;
		$out['display'] = in_array($m['display'] ?? null, ['fullscreen', 'standalone', 'minimal-ui', 'browser'], true) ? $m['display'] : 'standalone';
		if (isset($m['orientation'])) {
			$out['orientation'] = (string) $m['orientation'];
		}
		if (isset($m['background_color'])) {
			$out['background_color'] = (string) $m['background_color'];
		}
		$theme = $m['theme_color'] ?? $identity['theme_color'] ?? null;
		if (is_array($theme)) {
			$theme = $theme[0]['color'] ?? null;
		}
		if (is_string($theme) && $theme !== '') {
			$out['theme_color'] = $theme;
		}
		if (isset($meta['lang']) && is_string($meta['lang']) && $meta['lang'] !== '') {
			$out['lang'] = PageTemplate::langAttr($meta);
		}
		if (in_array($meta['dir'] ?? null, ['ltr', 'rtl'], true)) {
			$out['dir'] = $meta['dir'];
		}
		if (!empty($m['categories']) && is_array($m['categories'])) {
			$out['categories'] = array_values(array_map('strval', $m['categories']));
		}
		$icons = [];
		foreach ((array) ($identity['icons'] ?? []) as $icon) {
			if (!is_array($icon) || !is_int($icon['attachment'] ?? null) || ($icon['rel'] ?? 'icon') !== 'icon' || ($icon['in_manifest'] ?? true) === false) {
				continue;
			}
			$a = $attachment($icon['attachment']);
			if ($a === null || !is_string($a['url'] ?? null)) {
				continue;
			}
			$entry = ['src' => $a['url']];
			$sizes = $icon['sizes'] ?? ((isset($a['width'], $a['height']) && $a['width'] > 0) ? $a['width'] . 'x' . $a['height'] : null);
			if (is_string($sizes) && $sizes !== '') {
				$entry['sizes'] = $sizes;
			}
			$type = $icon['type'] ?? $a['mime'] ?? null;
			if (is_string($type) && $type !== '') {
				$entry['type'] = $type;
			}
			if (isset($icon['purpose'])) {
				$entry['purpose'] = (string) $icon['purpose'];
			}
			$icons[] = $entry;
		}
		if ($icons !== []) {
			$out['icons'] = $icons;
		}
		return $out;
	}

	public static function json(array $manifest): string
	{
		return (string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
	}

	/** File name: <landing>-<16 hex of sha256>.webmanifest */
	public static function fileName(string $landingId, string $json): string
	{
		return PageTemplate::cssId($landingId) . '-' . substr(hash('sha256', $json), 0, 16) . '.webmanifest';
	}

	public static function dataUrl(string $json): string
	{
		return 'data:application/manifest+json;base64,' . base64_encode($json);
	}

	/**
	 * Write the manifest file (idempotent) and return its root-relative URL.
	 *
	 * @throws \AsiaDevTeam\LandingBuilder\Core\TrlException
	 */
	public static function write(AssetStore $store, string $landingId, string $json): string
	{
		$name = self::fileName($landingId, $json);
		$store->put('trl/manifests', $name, $json);
		return $store->relativeUrl('trl/manifests', $name);
	}

	/** A path of this site from "/x/", "x/?a=1" or an absolute URL of the site host; null otherwise. */
	private static function sitePath(mixed $v): ?string
	{
		if (!is_string($v) || $v === '') {
			return null;
		}
		if (preg_match('#^https?://#i', $v)) {
			$host = parse_url($v, PHP_URL_HOST);
			$site = function_exists('home_url') ? parse_url((string) home_url('/'), PHP_URL_HOST) : null;
			if (!is_string($host) || ($site !== null && strtolower($host) !== strtolower((string) $site))) {
				return null;
			}
			$p = (string) (parse_url($v, PHP_URL_PATH) ?: '/');
			$q = parse_url($v, PHP_URL_QUERY);
			return $p . (is_string($q) && $q !== '' ? '?' . $q : '');
		}
		if (str_starts_with($v, '/') && !str_starts_with($v, '//')) {
			return $v;
		}
		return null;
	}

	/** Validation of start_url/scope/id values (document check). */
	public static function validSitePath(string $v): bool
	{
		return self::sitePath($v) !== null && !preg_match('/[\x00-\x20"<>\\\\]/', $v);
	}
}
