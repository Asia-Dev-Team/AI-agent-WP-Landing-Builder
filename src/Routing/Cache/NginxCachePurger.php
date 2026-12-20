<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Cache;

use AsiaDevTeam\LandingBuilder\Core\Contracts\CachePurgerInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Routing\PathNormalizer;
use AsiaDevTeam\LandingBuilder\Routing\Site;

/**
 * Targeted purge of the nginx fastcgi cache.
 * Never a global purge.
 *
 * The cache key is "$scheme$request_method$host$request_uri": GET and HEAD are separate entries, and the
 * purge location removes only the key of its own method — so every URL is purged with GET and with HEAD
 * (verified: a HEAD purge removes only the HEAD entry, a GET purge only the GET entry).
 * The purge location takes the decoded $uri, the key — the raw $request_uri: a path with %XX is purged
 * with "%" doubled ("%25"), which nginx decodes back to the raw key (cache.encoded_paths = purge, verified);
 * with cache.encoded_paths = bypass such pages are served with X-Accel-Expires: 0 and not purged.
 * Only the canonical form is cached (other forms get 301) and query strings bypass the cache.
 *
 * Report per URL: { path, purge_path, get: {status, result}, head: {status, result} } — result purged (200),
 * not_cached (412), error (other status or transport error) — or { skipped: reason }.
 */
final class NginxCachePurger implements CachePurgerInterface
{
	/** @var \Closure(string, string, array<string,string>, float): (int|string) */
	private \Closure $http;

	/**
	 * @param (\Closure(string $method, string $url, array<string,string> $headers, float $timeout): (int|string))|null $http
	 *        status code or an error message; default — wp_remote_request()
	 */
	public function __construct(private readonly Defaults $defaults, ?\Closure $http = null)
	{
		$this->http = $http ?? static function (string $method, string $url, array $headers, float $timeout): int|string {
			$r = wp_remote_request($url, ['method' => $method, 'headers' => $headers, 'timeout' => $timeout, 'redirection' => 0, 'blocking' => true]);
			return is_wp_error($r) ? $r->get_error_message() : (int) wp_remote_retrieve_response_code($r);
		};
	}

	public function purge(array $urls): array
	{
		$report = [];
		$enabled = (bool) $this->defaults->get('cache.purge_enabled');
		$base = (string) $this->defaults->get('cache.purge_base');
		$host = (string) $this->defaults->get('cache.purge_host');
		$timeout = (float) $this->defaults->get('cache.purge_timeout');
		$encoded = (string) $this->defaults->get('cache.encoded_paths');
		$siteHost = Site::host();
		foreach (array_unique(array_filter($urls, 'is_string')) as $url) {
			if (!$enabled) {
				$report[$url] = ['skipped' => 'disabled'];
				continue;
			}
			if (!PurgeConfig::allowed($base)) {
				$report[$url] = ['skipped' => 'purge_base_not_allowed'];
				continue;
			}
			$p = parse_url($url);
			if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
				$report[$url] = ['skipped' => 'not_a_url'];
				continue;
			}
			$urlHost = strtolower((string) ($p['host'] ?? '')) . (isset($p['port']) ? ':' . $p['port'] : '');
			if ($urlHost !== $siteHost) {
				$report[$url] = ['skipped' => 'foreign_host'];
				continue;
			}
			$path = (string) ($p['path'] ?? '/');
			if ($path === '' || $path[0] !== '/') {
				$path = '/' . $path;
			}
			if (str_contains($path, '%') && $encoded === 'bypass') {
				$report[$url] = ['path' => $path, 'skipped' => 'encoded_path_not_cached'];
				continue;
			}
			// the cache key is the raw request URI: WordPress links use lowercase %xx, other clients send uppercase —
			// a path with %-escapes is purged in the given, the uppercase and the lowercase form
			$variants = [$path];
			if (str_contains($path, '%')) {
				$variants[] = (string) preg_replace_callback('/%[0-9a-fA-F]{2}/', static fn (array $m): string => strtoupper($m[0]), $path);
				$variants[] = (string) preg_replace_callback('/%[0-9a-fA-F]{2}/', static fn (array $m): string => strtolower($m[0]), $path);
				$variants = array_values(array_unique($variants));
			}
			$entry = ['path' => $path];
			foreach ($variants as $n => $variant) {
				$purgePath = '/purge' . PathNormalizer::purgeEncode($variant);
				if (str_ends_with($purgePath, '*')) {
					$purgePath = substr($purgePath, 0, -1) . '%252A';   // never a partial (wildcard) purge
				}
				if ($n === 0) {
					$entry['purge_path'] = $purgePath;
				} else {
					$entry['also'][] = $purgePath;
				}
				foreach (['GET', 'HEAD'] as $method) {
					$res = ($this->http)($method, rtrim($base, '/') . $purgePath, ['Host' => $host], $timeout);
					$one = is_int($res)
						? ['status' => $res, 'result' => match ($res) { 200 => 'purged', 412 => 'not_cached', default => 'error' }]
						: ['status' => null, 'result' => 'error', 'error' => $res];
					$key = strtolower($method);
					// a variant that was purged wins over "not cached"; an error is reported unless another variant purged
					if (!isset($entry[$key]) || $one['result'] === 'purged' || ($entry[$key]['result'] === 'not_cached' && $one['result'] === 'error')) {
						$entry[$key] = $one;
					}
				}
			}
			$report[$url] = $entry;
		}
		return $report;
	}
}
