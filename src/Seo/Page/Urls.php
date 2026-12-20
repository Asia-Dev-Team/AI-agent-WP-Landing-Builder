<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

/**
 * URL helpers of the SEO module (absolute URLs in metadata, canonical without marketing and
 * technical parameters).
 */
final class Urls
{
	/** Origin of the public site from home_url(): scheme://host[:port] ('' when unknown). */
	public static function origin(): string
	{
		$home = function_exists('home_url') ? (string) home_url('/') : '';
		$p = parse_url($home);
		if (!is_array($p) || empty($p['host'])) {
			return '';
		}
		return strtolower((string) ($p['scheme'] ?? 'https')) . '://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
	}

	/** host[:port] of the site in lower case. */
	public static function host(): string
	{
		$o = self::origin();
		return $o === '' ? '' : (string) preg_replace('#^https?://#', '', $o);
	}

	/** Absolute http(s) URL without control characters. */
	public static function isAbsoluteHttp(string $url): bool
	{
		return preg_match('#^https?://[^/\s?\#]+#i', $url) === 1 && preg_match('/[\x00-\x20\x7f]/', $url) !== 1;
	}

	/**
	 * Make a URL absolute: http(s) stays, "//host/…" gets https:, "/path" — the site origin, "#frag" — $base
	 * without its fragment. Anything else (other schemes, relative paths without "/") — null.
	 */
	public static function absolute(string $url, string $base = ''): ?string
	{
		$u = trim($url);
		if ($u === '' || preg_match('/[\x00-\x20\x7f]/', $u) === 1) {
			return null;
		}
		if (preg_match('#^https?://#i', $u) === 1) {
			return self::isAbsoluteHttp($u) ? $u : null;
		}
		if (str_starts_with($u, '//')) {
			$abs = 'https:' . $u;
			return self::isAbsoluteHttp($abs) ? $abs : null;
		}
		if (str_starts_with($u, '/')) {
			$o = self::origin();
			return $o === '' ? null : $o . $u;
		}
		if (str_starts_with($u, '#')) {
			if ($base === '' && self::origin() === '') {
				return null;
			}
			$b = $base !== '' ? $base : self::origin() . '/';
			$hash = strpos($b, '#');
			return ($hash === false ? $b : substr($b, 0, $hash)) . $u;
		}
		return null;
	}

	/** Same host (and port) as the site. */
	public static function sameSite(string $url): bool
	{
		$p = parse_url($url);
		if (!is_array($p) || empty($p['host'])) {
			return false;
		}
		$host = strtolower((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
		return $host === self::host();
	}

	/** URL without its fragment. */
	public static function withoutFragment(string $url): string
	{
		$hash = strpos($url, '#');
		return $hash === false ? $url : substr($url, 0, $hash);
	}

	/**
	 * Remove query parameters whose name matches one of $patterns (case-insensitive; "*" at the end — prefix,
	 * e.g. "utm_*") and the fragment. Other parameters are kept in their order and spelling.
	 *
	 * @param list<string> $patterns
	 * @return array{url: string, removed: list<string>}
	 */
	public static function stripParams(string $url, array $patterns): array
	{
		$url = self::withoutFragment($url);
		$q = strpos($url, '?');
		if ($q === false) {
			return ['url' => $url, 'removed' => []];
		}
		$base = substr($url, 0, $q);
		$query = substr($url, $q + 1);
		$keep = [];
		$removed = [];
		foreach ($query === '' ? [] : explode('&', $query) as $pair) {
			if ($pair === '') {
				continue;
			}
			$name = strtolower(rawurldecode(explode('=', $pair, 2)[0]));
			if (self::matches($name, $patterns)) {
				$removed[] = $name;
			} else {
				$keep[] = $pair;
			}
		}
		return ['url' => $base . ($keep !== [] ? '?' . implode('&', $keep) : ''), 'removed' => array_values(array_unique($removed))];
	}

	/** @param list<string> $patterns */
	public static function matches(string $name, array $patterns): bool
	{
		foreach ($patterns as $p) {
			$p = strtolower((string) $p);
			if ($p === '') {
				continue;
			}
			if (str_ends_with($p, '*') ? str_starts_with($name, substr($p, 0, -1)) : $name === $p) {
				return true;
			}
		}
		return false;
	}

	/** Two URLs are the same page: case-insensitive scheme and host, the rest as is, no fragment. */
	public static function same(string $a, string $b): bool
	{
		return self::key($a) === self::key($b);
	}

	private static function key(string $url): string
	{
		$url = self::withoutFragment($url);
		if (preg_match('#^(https?://[^/?]+)(.*)$#i', $url, $m) === 1) {
			return strtolower($m[1]) . ($m[2] === '' || $m[2][0] === '?' ? '/' . $m[2] : $m[2]);
		}
		return $url;
	}
}
