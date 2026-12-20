<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Http;

/**
 * The site fetching its own public address through nginx, as visitors get it (Lifecycle diagnostics: the actual
 * public HTML; SEO: availability of the landings sitemap). Base and Host come from the locked defaults
 * diagnostics.self_base / diagnostics.self_host: only 127.0.0.1 or the siteurl host, http(s), no path or
 * credentials. No redirects, a size limit; a transport error goes to the PHP log, the caller gets a fixed text.
 */
final class SelfFetch
{
	public const TIMEOUT = 10;

	/**
	 * GET the path of $url at $base with Host $host.
	 *
	 * @param list<string> $headers response headers to return (lower-case names)
	 * @return array{url: string, fetched?: string, status?: int, headers?: array<string, string>, body?: string, error?: string}
	 */
	public static function get(string $url, string $base, string $host, int $maxBytes, array $headers = []): array
	{
		$base = rtrim($base, '/');
		$path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
		if (!self::allowedBase($base) || !str_starts_with($path, '/')) {
			return ['url' => $url, 'error' => 'diagnostics.self_base is not 127.0.0.1 or the site host'];
		}
		$local = strtolower((string) parse_url($base, PHP_URL_HOST)) === '127.0.0.1';
		$r = wp_remote_get($base . $path, ['headers' => ['Host' => $host], 'timeout' => self::TIMEOUT, 'redirection' => 0, 'limit_response_size' => $maxBytes, 'sslverify' => !$local]);
		if (is_wp_error($r)) {
			error_log('[ai-agent-wp-landing-builder] self fetch of ' . $url . ' failed: ' . $r->get_error_message());
			return ['url' => $url, 'error' => 'the address could not be fetched through nginx (see the PHP log)'];
		}
		$out = [];
		foreach ($headers as $h) {
			$v = wp_remote_retrieve_header($r, $h);
			if ($v !== '' && $v !== []) {
				$out[$h] = is_array($v) ? implode(', ', $v) : (string) $v;
			}
		}
		return ['url' => $url, 'fetched' => $base . $path, 'status' => (int) wp_remote_retrieve_response_code($r), 'headers' => $out, 'body' => (string) wp_remote_retrieve_body($r)];
	}

	/** Self-check base allowed: http(s), host 127.0.0.1 or the siteurl host, no path or credentials. */
	public static function allowedBase(string $base): bool
	{
		$p = parse_url($base);
		if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']) || (isset($p['path']) && trim($p['path'], '/') !== '')) {
			return false;
		}
		$site = strtolower((string) parse_url((string) get_option('siteurl'), PHP_URL_HOST));
		$host = strtolower((string) $p['host']);
		return $host === '127.0.0.1' || ($site !== '' && $host === $site);
	}

	/** Built-in self_base: the siteurl origin when it is an IP or has a port, else http://127.0.0.1. */
	public static function defaultBase(): string
	{
		$p = parse_url((string) get_option('siteurl'));
		$host = is_array($p) ? (string) ($p['host'] ?? '') : '';
		if ($host !== '' && (filter_var($host, FILTER_VALIDATE_IP) !== false || isset($p['port']))) {
			return strtolower((string) ($p['scheme'] ?? 'http')) . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '');
		}
		return 'http://127.0.0.1';
	}

	public static function defaultHost(): string
	{
		$p = parse_url((string) get_option('siteurl'));
		return is_array($p) ? strtolower((string) ($p['host'] ?? '')) . (isset($p['port']) ? ':' . $p['port'] : '') : '';
	}
}
