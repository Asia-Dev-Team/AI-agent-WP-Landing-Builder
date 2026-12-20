<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Cache;

/**
 * Where the nginx cache purge requests go (SSRF protection). The values are "locked" defaults:
 * changed only by code/config (constants TRL_CACHE_PURGE_BASE, TRL_CACHE_PURGE_HOST in wp-config.php),
 * never through the API, and only to 127.0.0.1 or the host of siteurl.
 *
 * Without TRL_CACHE_PURGE_BASE the base is empty and no purge request is sent. The Host header defaults to
 * the host of siteurl.
 */
final class PurgeConfig
{
	public static function defaultBase(): string
	{
		$site = self::siteParts();
		$given = defined('TRL_CACHE_PURGE_BASE') ? (string) constant('TRL_CACHE_PURGE_BASE') : '';
		if ($given !== '' && self::allowed($given, $site['host'])) {
			return rtrim($given, '/');
		}
		return '';
	}

	public static function defaultHost(): string
	{
		$site = self::siteParts();
		$given = defined('TRL_CACHE_PURGE_HOST') ? (string) constant('TRL_CACHE_PURGE_HOST') : '';
		if ($given !== '' && preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/D', $given) === 1) {
			return strtolower($given);
		}
		return $site['host'] . ($site['port'] !== null ? ':' . $site['port'] : '');
	}

	/** Base URL allowed: http(s), host 127.0.0.1 or the siteurl host, no path/query/credentials. */
	public static function allowed(string $base, ?string $siteHost = null): bool
	{
		$p = parse_url($base);
		if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || empty($p['host'])) {
			return false;
		}
		if (isset($p['user']) || isset($p['pass']) || isset($p['query']) || (isset($p['path']) && $p['path'] !== '' && $p['path'] !== '/')) {
			return false;
		}
		$host = strtolower((string) $p['host']);
		$siteHost ??= self::siteParts()['host'];
		return $host === '127.0.0.1' || ($siteHost !== '' && $host === strtolower($siteHost));
	}

	/** @return array{scheme: string, host: string, port: ?int} */
	private static function siteParts(): array
	{
		$p = parse_url((string) get_option('siteurl'));
		return [
			'scheme' => is_array($p) ? strtolower((string) ($p['scheme'] ?? 'http')) : 'http',
			'host' => is_array($p) ? strtolower((string) ($p['host'] ?? '')) : '',
			'port' => is_array($p) && isset($p['port']) ? (int) $p['port'] : null,
		];
	}
}
