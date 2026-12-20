<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Http;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PageResponderInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Render\PageRenderer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\RenderCacheStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Public page of a published landing (PageResponderInterface; fast path, headers).
 *
 * Fast path: route map (Routing, object cache) → one indexed query to trl_render_cache by (version, variant)
 * → output. The variant is the SHA-256 of what the HTML depends on besides the immutable snapshot: the
 * module version, the revision of /defaults, the version id and the public URL. A stored variant is still checked against its
 * envelope: it is stale after the nearest validity boundary of its values (valid_until) and when a landing
 * it links to has another public URL now. A miss renders the snapshot (Pipeline, VERSION mode,
 * RenderContext::PUBLIC) and stores the variant. When the render fails, a stored variant of the version (of
 * any key) is served with X-Accel-Expires: 0 and the error goes to the PHP log; without one — the error
 * goes up (Routing answers 503).
 *
 * Headers: Content-Type; browsers Cache-Control: no-cache (revalidate: ETag / Last-Modified, 304); nginx
 * X-Accel-Expires = lifecycle.page_ttl, never past the landing's expires_at or the values' boundary, 0 when
 * the route is not cacheable (paths with %XX under cache.encoded_paths = bypass); page headers of the render
 * (X-Robots-Tag of the indexing rules, noindex forced for a non-indexable route); Server-Timing;
 * X-TRL-Cache: HIT|MISS|STALE. Foreign headers (another plugin's PHP session…) are removed by the emitter. HEAD — no body.
 */
final class PageResponder implements PageResponderInterface
{
	/** @var \Closure(): int */
	private \Closure $clock;

	public function __construct(
		private readonly Container $c,
		private readonly VersionStore $versions,
		private readonly RenderCacheStore $cache,
		private readonly PageRenderer $renderer,
		private readonly Emitter $emitter,
		?\Closure $clock = null,
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	public function respond(array $match, bool $headOnly): never
	{
		$t0 = microtime(true);
		$now = ($this->clock)();
		$landingId = (string) ($match['landing_id'] ?? '');
		$versionId = is_string($match['version_id'] ?? null) && $match['version_id'] !== '' ? $match['version_id'] : null;
		if ($versionId === null && $landingId !== '' && $this->c->has(LandingStoreInterface::class)) {
			$versionId = $this->c->get(LandingStoreInterface::class)->get($landingId)['published_version_id'] ?? null;
		}
		if (!is_string($versionId) || $versionId === '') {
			throw new TrlException('trl_internal', "Landing {$landingId} has a live route but no published version.");
		}
		$url = is_string($match['url'] ?? null) ? $match['url'] : '';
		$page = $this->page($landingId, $versionId, $url, $now);
		$headers = $this->headers($page, $match, $now);
		$timing = sprintf('trl;desc="%s";dur=%.1f', strtolower($page['state']), (microtime(true) - $t0) * 1000);
		if ($page['state'] === 'MISS') {
			$timing .= sprintf(', trl-render;dur=%.1f', (float) ($page['envelope']['render_ms'] ?? 0));
		}
		$headers['Server-Timing'] = isset($headers['Server-Timing']) && $headers['Server-Timing'] !== '' ? $headers['Server-Timing'] . ', ' . $timing : $timing;
		if (isset($match['route_id']) && is_string($match['route_id'])) {
			$headers['X-TRL-Route'] = $match['route_id'];
		}
		$this->emitter->emit($this->notModified($headers) ? 304 : 200, $headers, $page['html'], $headOnly);
	}

	/**
	 * Cached page of a version, a fresh render (stored for the next request) or, when the render fails, a
	 * stored variant of the version.
	 *
	 * @return array{html:string, hash:string, envelope:array, created_at:int, state:string}
	 */
	public function page(string $landingId, string $versionId, string $url, int $now): array
	{
		$variant = $this->variant($versionId, $url);
		try {
			$row = $this->cache->find($versionId, $variant);
		} catch (\Throwable) {
			$row = null;   // the cache is an accelerator: a database hiccup renders instead
		}
		if ($row !== null && $this->fresh($row['envelope'], $now)) {
			return self::fromRow($row, 'HIT');
		}
		try {
			return $this->render($landingId, $versionId, $url, $now, true);
		} catch (\Throwable $e) {
			$stale = $this->cache->anyVariant($versionId);
			if ($stale === null) {
				throw $e;
			}
			error_log('[ai-agent-wp-landing-builder] render of version ' . $versionId . ' failed, a stored copy is served: ' . $e::class . ': ' . $e->getMessage());
			return self::fromRow($stale, 'STALE');
		}
	}

	/**
	 * Render a version; $store — keep it in the render cache.
	 *
	 * @return array{html:string, hash:string, envelope:array, created_at:int, state:string}
	 */
	public function render(string $landingId, string $versionId, string $url, int $now, bool $store): array
	{
		$t0 = microtime(true);
		$version = $this->versions->version($versionId);
		$landingId = $landingId !== '' ? $landingId : $version['landing_id'];
		$landing = ['id' => $landingId, 'project_id' => $version['snapshot']['resolved_context']['project']['id'] ?? null];
		$result = $this->renderer->renderVersion($landing, $version, RenderContext::PUBLIC, $url !== '' ? $url : null, (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('UTC')));
		$links = [];
		$routes = $this->c->has(RouteServiceInterface::class) ? $this->c->get(RouteServiceInterface::class) : null;
		foreach (PageRenderer::linkedLandings($result, $landingId) as $lid) {
			$links[$lid] = $routes?->publicUrl($lid);
		}
		$envelope = [
			'v' => 1,
			'headers' => $result->headers,
			'valid_until' => PageRenderer::nextBoundary($result),
			'links' => $links,
			'rendered_at' => $now,
			'render_ms' => round((microtime(true) - $t0) * 1000, 1),
			'css_bytes' => strlen($result->css),
		];
		if ($store) {
			try {
				$this->cache->put($versionId, $this->variant($versionId, $url), $result->html, $envelope, $now);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] render cache write failed: ' . $e->getMessage());
			}
		}
		return ['html' => $result->html, 'hash' => hash('sha256', $result->html), 'envelope' => $envelope, 'created_at' => $now, 'state' => 'MISS'];
	}

	/**
	 * Variant key: SHA-256 of the module version, the revision of /defaults (live defaults such as
	 * components.youtube_nocookie or embed_providers reach published pages), the version id and the public URL. The data mixed in at
	 * output time (language alternates, URLs of linked landings, validity) is checked on every hit against
	 * the envelope and dropped by the Invalidator on publication changes.
	 */
	public function variant(string $versionId, string $url): string
	{
		return hash('sha256', (string) json_encode(['f' => 2, 'module' => defined('TRL_VERSION') ? TRL_VERSION : '', 'defaults' => $this->c->get(Defaults::class)->revision(), 'version' => $versionId, 'url' => $url, 'mode' => RenderContext::PUBLIC]));
	}

	/** Is a stored variant still valid: before its validity boundary, linked landings at the same URLs. */
	public function fresh(array $envelope, int $now): bool
	{
		if (($envelope['v'] ?? null) !== 1) {
			return false;
		}
		$until = $envelope['valid_until'] ?? null;
		if (is_int($until) && $until <= $now) {
			return false;
		}
		$links = is_array($envelope['links'] ?? null) ? $envelope['links'] : [];
		if ($links !== []) {
			$routes = $this->c->has(RouteServiceInterface::class) ? $this->c->get(RouteServiceInterface::class) : null;
			foreach ($links as $lid => $url) {
				if (($routes?->publicUrl((string) $lid)) !== $url) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * nginx TTL in seconds: lifecycle.page_ttl, not past the landing's expiry boundary or the values' boundary;
	 * 0 when the route must not be cached by nginx.
	 */
	public function ttl(array $match, ?int $validUntil, int $now): int
	{
		if (array_key_exists('nginx_cache', $match) && $match['nginx_cache'] === false) {
			return 0;
		}
		$ttl = (int) $this->c->get(Defaults::class)->get('lifecycle.page_ttl');
		foreach ([self::time($match['expires_at'] ?? null), $validUntil] as $b) {
			if ($b !== null) {
				$ttl = min($ttl, $b - $now);
			}
		}
		return max(0, $ttl);
	}

	/** @return array<string, string> */
	private function headers(array $page, array $match, int $now): array
	{
		$h = ['Content-Type' => 'text/html; charset=UTF-8'];
		foreach (Headers::fromRender((array) ($page['envelope']['headers'] ?? [])) as $name => $value) {
			$h[$name] = $value;
		}
		if (($match['indexable'] ?? true) === false && !str_contains(strtolower($h['X-Robots-Tag'] ?? ''), 'noindex')) {
			$h['X-Robots-Tag'] = 'noindex' . (isset($h['X-Robots-Tag']) && $h['X-Robots-Tag'] !== '' ? ', ' . $h['X-Robots-Tag'] : '');
		}
		$validUntil = $page['envelope']['valid_until'] ?? null;
		$h['Cache-Control'] = 'no-cache';
		$h['X-Accel-Expires'] = $page['state'] === 'STALE' ? '0' : (string) $this->ttl($match, is_int($validUntil) ? $validUntil : null, $now);
		$h['ETag'] = '"' . substr($page['hash'], 0, 32) . '"';
		$h['Last-Modified'] = Headers::httpDate($page['created_at']);
		$h['X-TRL-Cache'] = $page['state'];
		return $h;
	}

	/** Conditional GET: If-None-Match first, then If-Modified-Since. */
	private function notModified(array $headers): bool
	{
		$inm = isset($_SERVER['HTTP_IF_NONE_MATCH']) && is_string($_SERVER['HTTP_IF_NONE_MATCH']) ? $_SERVER['HTTP_IF_NONE_MATCH'] : '';
		if ($inm !== '') {
			return Headers::etagMatches($inm, $headers['ETag']);
		}
		$ims = isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) && is_string($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) : false;
		$lm = strtotime($headers['Last-Modified']);
		return $ims !== false && $lm !== false && $ims >= $lm;
	}

	private static function fromRow(array $row, string $state): array
	{
		$at = $row['envelope']['rendered_at'] ?? null;
		return ['html' => $row['html'], 'hash' => $row['hash'], 'envelope' => $row['envelope'], 'created_at' => is_int($at) ? $at : (int) strtotime($row['created_at'] . ' UTC'), 'state' => $state];
	}

	private static function time(mixed $v): ?int
	{
		if (is_int($v)) {
			return $v;
		}
		if (is_string($v) && $v !== '') {
			$t = strtotime($v);
			return $t === false ? null : $t;
		}
		return null;
	}
}
