<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

/**
 * Origin of the public site, from home_url(): public URLs are origin + canonical path (paths are
 * relative to the domain root). E.g. https://example.com, or http://203.0.113.10:8080 for a copy on an address with a port.
 */
final class Site
{
	/** scheme://host[:port] */
	public static function origin(): string
	{
		$p = wp_parse_url(home_url('/'));
		if (!is_array($p) || empty($p['host'])) {
			return '';
		}
		return strtolower((string) ($p['scheme'] ?? 'https')) . '://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
	}

	/** host[:port] in lower case. */
	public static function host(): string
	{
		$p = wp_parse_url(home_url('/'));
		if (!is_array($p) || empty($p['host'])) {
			return '';
		}
		return strtolower((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
	}

	/** Absolute URL of a canonical path. */
	public static function url(string $canonicalPath): string
	{
		return self::origin() . $canonicalPath;
	}
}
