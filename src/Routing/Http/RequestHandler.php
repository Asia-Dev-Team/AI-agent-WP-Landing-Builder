<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Http;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PageResponderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;
use AsiaDevTeam\LandingBuilder\Core\Http\StatusPages;
use AsiaDevTeam\LandingBuilder\Routing\Expiry;
use AsiaDevTeam\LandingBuilder\Routing\NormalizedPath;
use AsiaDevTeam\LandingBuilder\Routing\PathNormalizer;
use AsiaDevTeam\LandingBuilder\Routing\RouteMap;
use AsiaDevTeam\LandingBuilder\Routing\Site;

/**
 * Public request handler — filter do_parse_request, priority 1. The preview
 * (?trl_preview=) is answered earlier by the Lifecycle module.
 *
 * Path of REQUEST_URI → normalization → route map (object cache; a miss — one indexed query for the
 * whole map) → by route type:
 *   live     → canonical form check (case, encoding, slashes → 301 to the canonical path, query kept),
 *              validity window (expiry: before "from" — 404; after "to" — on_expire: 404 | 410 | redirect |
 *              another version), then PageResponderInterface (Lifecycle) renders and exits;
 *              no responder — 503 with Retry-After;
 *   redirect → 301/302 to the target (landing — its current URL), query string kept;
 *   gone     → 410, the module's minimal page (link to the replacement URL if any);
 *   notfound → 404, own page; working (path of a draft) → own 404 with noindex (not WordPress: its slug
 *              guessing would answer 301 to someone else's post and browsers would cache it).
 * Other methods than GET/HEAD on a route → 405 (Allow: GET, HEAD). HEAD — headers only.
 * No route → return true: WordPress goes on as usual (and nothing was queried if the map was cached).
 */
final class RequestHandler
{
	/** @var \Closure(): int */
	private \Closure $clock;

	public function __construct(
		private readonly RouteMap $map,
		private readonly Container $c,
		private readonly Defaults $defaults,
		private readonly Emitter $emitter,
		?\Closure $clock = null,
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	/**
	 * @param bool $continue value of the filter (false — someone already answered)
	 */
	public function handle(mixed $continue = true): mixed
	{
		if ($continue === false) {
			return $continue;
		}
		$uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
		$q = strpos($uri, '?');
		$rawPath = $q === false ? $uri : substr($uri, 0, $q);
		$query = $q === false ? '' : substr($uri, $q + 1);
		if ($rawPath === '' || $rawPath[0] !== '/') {
			return $continue;
		}
		$restPrefix = '/' . trim((string) (function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json'), '/') . '/';
		if (stripos($rawPath . '/', $restPrefix) === 0 || isset($_GET['rest_route'])) {
			return $continue;
		}
		$np = PathNormalizer::parseRequest($rawPath);
		if ($np === null) {
			return $continue;
		}
		try {
			$entry = $this->map->lookup($np->key);
		} catch (\Throwable $e) {
			// the builder must never take the site down (tables missing, database error): WordPress answers
			error_log('[ai-agent-wp-landing-builder] route map unavailable: ' . $e->getMessage());
			return $continue;
		}
		if ($entry === null) {
			return $continue;
		}
		$method = strtoupper(isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
		// another Host (www., an IP…): pages live on the site's host only — its cache keys are the ones purged
		$host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
		if ($host !== '' && preg_replace('/\.(?=:\d+$|$)/', '', $host) !== Site::host()) {
			$this->send(301, ['Location' => Site::url($entry['path']) . ($query !== '' ? '?' . $query : ''), 'X-Redirect-By' => 'ai-agent-wp-landing-builder'] + $this->noStore(), '', $method === 'HEAD', $entry);
		}
		$this->dispatch($entry, $np, $rawPath, $query, $method);
	}

	private function dispatch(array $entry, NormalizedPath $np, string $rawPath, string $query, string $method): never
	{
		$head = $method === 'HEAD';
		if ($method !== 'GET' && $head === false) {
			$this->send($method === 'OPTIONS' ? 204 : 405, ['Allow' => 'GET, HEAD'] + $this->noStore(), '', true, $entry);
		}
		switch ($entry['type']) {
			case 'redirect':
				$this->redirectTo((array) ($entry['target']['to'] ?? []), (int) $entry['status'], $query, $head, $entry);
				// no break: redirectTo() never returns
			case 'gone':
				$this->page(410, $entry['target']['replacement'] ?? null, $head, $entry);
				// no break
			case 'live':
				break;
			default: // notfound, working
				$this->page(404, $entry['target']['replacement'] ?? null, $head, $entry);
		}

		if ($rawPath !== $entry['path']) {
			$this->send(301, ['Location' => Site::url($entry['path']) . ($query !== '' ? '?' . $query : ''), 'X-Redirect-By' => 'ai-agent-wp-landing-builder'] + $this->redirectCache(301), '', $head, $entry);
		}

		$meta = (array) ($entry['target']['meta'] ?? []);
		$expiry = is_array($meta['expiry'] ?? null) ? $meta['expiry'] : null;
		$now = ($this->clock)();
		$versionId = isset($meta['version_id']) && is_string($meta['version_id']) ? $meta['version_id'] : null;
		$state = Expiry::state($expiry, $now);
		if ($state === 'before') {
			$this->page(404, null, $head, $entry);
		}
		if ($state === 'expired') {
			switch ($expiry['on_expire']) {
				case '404':
				case '410':
					$this->page((int) $expiry['on_expire'], $expiry['replacement'] ?? null, $head, $entry);
					// no break
				case 'redirect':
					$this->redirectTo((array) $expiry['replacement'], (int) ($expiry['status'] ?? 302), $query, $head, $entry);
					// no break
				case 'version':
					$versionId = (string) ($expiry['replacement']['version_id'] ?? $versionId);
					break;
			}
		}

		if (!$this->c->has(PageResponderInterface::class)) {
			$this->send(503, ['Content-Type' => 'text/html; charset=UTF-8', 'Retry-After' => '120', 'X-Robots-Tag' => 'noindex'] + $this->noStore(), $this->statusBody(503, null), $head, $entry);
		}
		$match = [
			'route_id' => $entry['id'],
			'path' => $entry['path'],
			'url' => Site::url($entry['path']),
			'type' => 'live',
			'landing_id' => $entry['landing_id'],
			'status_code' => 200,
			'query' => $query,
			'version_id' => $versionId,
			'expired' => $state === 'expired',
			'expires_at' => Expiry::nextBoundary($expiry, $now),
			'nginx_cache' => !$np->hasEncoded() || $this->defaults->get('cache.encoded_paths') !== 'bypass',
			'indexable' => ($meta['indexable'] ?? true) !== false,
		];
		try {
			$this->c->get(PageResponderInterface::class)->respond($match, $head);
		} catch (ResponseSent $sent) {
			throw $sent;
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] page of route ' . $entry['id'] . ' failed: ' . $e::class . ': ' . $e->getMessage());
			$this->send(503, ['Content-Type' => 'text/html; charset=UTF-8', 'Retry-After' => '60', 'X-Robots-Tag' => 'noindex'] + $this->noStore(), $this->statusBody(503, null), $head, $entry);
		}
	}

	/** @param array $to RedirectTarget */
	private function redirectTo(array $to, int $status, string $query, bool $head, array $entry): never
	{
		$url = $this->resolve($to);
		if ($url === null) {
			// target landing is not published: follow its own retired route, else 404
			$retired = isset($to['landing_id']) ? $this->retiredOf((string) $to['landing_id']) : null;
			if ($retired !== null && $retired['type'] === 'redirect') {
				$url = $this->resolve((array) ($retired['target']['to'] ?? []));
				$status = (int) $retired['status'];
			} elseif ($retired !== null && $retired['type'] === 'gone') {
				$this->page(410, $retired['target']['replacement'] ?? null, $head, $entry);
			}
			if ($url === null) {
				$this->page(404, null, $head, $entry);
			}
		}
		if ($query !== '') {
			$url .= (str_contains($url, '?') ? '&' : '?') . $query;
		}
		$this->send($status === 302 ? 302 : 301, ['Location' => $url, 'X-Redirect-By' => 'ai-agent-wp-landing-builder'] + $this->redirectCache($status), '', $head, $entry);
	}

	private function page(int $status, mixed $replacement, bool $head, array $entry): never
	{
		$replacementUrl = is_array($replacement) ? $this->resolve($replacement) : null;
		$headers = ['Content-Type' => 'text/html; charset=UTF-8', 'X-Robots-Tag' => 'noindex, nofollow'] + $this->noStore();
		if ($replacementUrl !== null) {
			$headers['Link'] = '<' . strtr($replacementUrl, ['<' => '%3C', '>' => '%3E', '"' => '%22']) . '>; rel="alternate"';
		}
		$this->send($status, $headers, $this->statusBody($status, $replacementUrl), $head, $entry);
	}

	private function statusBody(int $status, ?string $replacementUrl): string
	{
		$texts = $this->defaults->has('routing.status_pages') ? (array) $this->defaults->get('routing.status_pages') : [];
		return StatusPages::render($status, $replacementUrl, Site::origin() . '/', $texts);
	}

	private function resolve(array $to): ?string
	{
		if (isset($to['landing_id'])) {
			$live = $this->map->liveOf((string) $to['landing_id']);
			return $live !== null ? Site::url((string) $live['path']) : null;
		}
		if (isset($to['path'])) {
			return Site::url((string) $to['path']);
		}
		return isset($to['url']) && is_string($to['url']) ? $to['url'] : null;
	}

	private function retiredOf(string $landingId): ?array
	{
		foreach ($this->map->ownedBy($landingId) as $r) {
			if (($r['target']['origin'] ?? null) === 'unpublish') {
				return $r;
			}
		}
		return null;
	}

	/** @return array<string, string> */
	private function noStore(): array
	{
		return ['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'X-Accel-Expires' => '0'];
	}

	/** 301 — cacheable by browsers for routing.redirect_browser_cache seconds; 302 — never. nginx never caches them. */
	private function redirectCache(int $status): array
	{
		$ttl = (int) $this->defaults->get('routing.redirect_browser_cache');
		if ($status === 301 && $ttl > 0) {
			return ['Cache-Control' => 'public, max-age=' . $ttl, 'X-Accel-Expires' => '0'];
		}
		return $this->noStore();
	}

	/** @param array<string, string> $headers */
	private function send(int $status, array $headers, string $body, bool $head, array $entry): never
	{
		$headers['X-TRL-Route'] = (string) $entry['id'];
		$this->emitter->emit($status, $headers, $body, $head);
	}
}
