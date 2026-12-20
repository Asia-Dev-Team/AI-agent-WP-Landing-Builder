<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Http\SelfFetch;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\Render\PageTemplate;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderResult;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PageResponder;
use AsiaDevTeam\LandingBuilder\Lifecycle\Render\PageRenderer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\RenderCacheStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * GET /landings/{id}/diagnostics: stored state → computed state → server HTML →
 * actual public HTML, side by side, and what the agent should check in a browser after JavaScript runs.
 * The actual public HTML is fetched by the module itself through nginx at diagnostics.self_base (locked:
 * 127.0.0.1 or the siteurl host, SSRF guard) with the Host of the site: status, hash, diff with the server
 * HTML, X-FastCGI-Cache, X-TRL-Cache. Reads only; nothing is changed.
 */
final class Diagnostics
{
	public function __construct(
		private readonly Container $c,
		private readonly VersionStore $versions,
		private readonly RenderCacheStore $cache,
		private readonly PageRenderer $renderer,
		private readonly PageResponder $responder,
	) {
	}

	public function report(string $landingId): array
	{
		$landing = $this->c->get(LandingStoreInterface::class)->get($landingId);
		$doc = is_array($landing['document'] ?? null) ? $landing['document'] : [];
		$working = $this->renderer->validateWorking($landing);
		$out = [
			'landing_id' => $landingId,
			'stored' => [
				'revision' => (int) $landing['revision'],
				'status' => $landing['status'],
				'published_version_id' => $landing['published_version_id'] ?? null,
				'updated_at' => $landing['updated_at'] ?? null,
				'document_sha256' => hash('sha256', Json::encode($doc)),
			],
			'computed' => self::renderSummary($working['result']) + ['validation' => self::counts($working['grouped']), 'blocking' => $working['blocking']],
			'server_html' => ['working' => self::htmlSummary($working['result']->html)],
			'routes' => $this->c->has(RouteServiceInterface::class) ? $this->c->get(RouteServiceInterface::class)->routesOf($landingId) : null,
			'public_html' => null,
			'browser' => null,
		];
		$versionId = $landing['published_version_id'] ?? null;
		$url = $this->c->has(RouteServiceInterface::class) ? $this->c->get(RouteServiceInterface::class)->publicUrl($landingId) : null;
		if (is_string($versionId) && $versionId !== '') {
			$version = $this->versions->version($versionId);
			$result = $this->renderer->renderVersion($landing, $version, RenderContext::PUBLIC, $url);
			$cached = is_string($url) ? $this->cache->find($versionId, $this->responder->variant($versionId, $url)) : null;
			$serverHtml = $cached['html'] ?? $result->html;
			$out['server_html']['published'] = ['version_id' => $versionId, 'render_cache' => $cached !== null ? 'stored' : 'none', 'variants' => $this->cache->variants($versionId), 'same_as_fresh_render' => $serverHtml === $result->html] + self::htmlSummary($serverHtml);
			if (is_string($url)) {
				$out['public_html'] = $this->fetch($url, $serverHtml);
				$out['browser'] = $this->browser($landingId, $url, $result, (array) ($version['snapshot']['document'] ?? []));
			} else {
				$out['public_html'] = ['error' => 'published, but the landing has no live route', 'routes' => $out['routes']];
				$out['browser'] = $this->browser($landingId, null, $result, (array) ($version['snapshot']['document'] ?? []));
			}
		} else {
			$out['browser'] = $this->browser($landingId, null, $working['result'], $doc) + ['note' => 'Not published: open a preview link (POST /landings/{id}/preview-links) for browser checks.'];
		}
		return $out;
	}

	/** The page through nginx, as visitors get it; compared with the server HTML. */
	private function fetch(string $url, string $serverHtml): array
	{
		$d = $this->c->get(Defaults::class);
		$r = SelfFetch::get($url, (string) $d->get('diagnostics.self_base'), (string) $d->get('diagnostics.self_host'), 5 * 1024 * 1024,
			['x-fastcgi-cache', 'x-trl-cache', 'x-trl-route', 'etag', 'last-modified', 'cache-control', 'x-robots-tag', 'content-type', 'location']);
		if (isset($r['error'])) {
			return ['url' => $url, 'error' => $r['error']];
		}
		$body = $r['body'];
		return [
			'url' => $url,
			'fetched' => $r['fetched'],
			'status' => $r['status'],
			'headers' => $r['headers'],
			'same_as_server' => hash('sha256', $body) === hash('sha256', $serverHtml),
			'diff' => self::diff($serverHtml, $body),
		] + self::htmlSummary($body);
	}

	/** What to check in a browser after the client JavaScript runs. */
	private function browser(string $landingId, ?string $url, RenderResult $result, array $doc): array
	{
		$title = null;
		foreach ($result->head as $t) {
			if ($t->tag === 'title') {
				$title = $t->content;
			}
		}
		$root = $result->state->rootId();
		$nodes = [];
		foreach ($root !== null ? $result->state->children($root) : [] as $n) {
			$nodes[] = '.trl-n-' . PageTemplate::cssId((string) $n['id']);
		}
		$events = [];
		foreach ((array) ($doc['events'] ?? []) as $key => $e) {
			if (is_array($e)) {
				$events[] = ['id' => $e['id'] ?? $key, 'name' => $e['name'] ?? null, 'type' => $e['type'] ?? null, 'recipients' => count((array) ($e['recipients'] ?? []))];
			}
		}
		return [
			'url' => $url,
			'debug_url' => $url !== null ? $url . (str_contains($url, '?') ? '&' : '?') . 'trl_debug=1' : null,
			'expect' => [
				'title' => $title,
				'html_lang' => PageTemplate::langAttr((array) ($result->state->doc['meta'] ?? [])),
				'body' => 'body.trl-page.trl-l-' . PageTemplate::cssId($landingId),
				'top_nodes' => array_slice($nodes, 0, 50),
				'client_modules' => array_keys($result->scripts),
				'config' => $result->scripts !== [] ? 'script#trl-config[type="application/json"]' : null,
				'events' => $events,
				'debug_log' => 'window.TRL.debug (with ?trl_debug=1: events are logged, not sent)',
				'console_errors' => 0,
			],
		];
	}

	private static function renderSummary(RenderResult $r): array
	{
		return [
			'next_boundary' => $r->state->doc['$computed']['next_boundary'] ?? null,
			'dependencies' => count($r->dependencies),
			'client_modules' => array_keys($r->scripts),
			'head_tags' => count($r->head),
			'jsonld_blocks' => count($r->jsonld()),
			'css_bytes' => strlen($r->css),
		];
	}

	private static function htmlSummary(string $html): array
	{
		return ['sha256' => hash('sha256', $html), 'bytes' => strlen($html)];
	}

	/** @param array{errors: list, warnings: list, info: list} $g */
	private static function counts(array $g): array
	{
		return ['errors' => count($g['errors'] ?? []), 'warnings' => count($g['warnings'] ?? []), 'info' => count($g['info'] ?? []), 'items' => $g];
	}

	/** First differing lines (line numbers from 1); [] — equal. */
	private static function diff(string $a, string $b, int $max = 20): array
	{
		if ($a === $b) {
			return [];
		}
		$la = explode("\n", $a);
		$lb = explode("\n", $b);
		$out = [];
		for ($i = 0, $n = max(count($la), count($lb)); $i < $n && count($out) < $max; $i++) {
			if (($la[$i] ?? null) !== ($lb[$i] ?? null)) {
				$out[] = ['line' => $i + 1, 'server' => isset($la[$i]) ? mb_substr($la[$i], 0, 300) : null, 'public' => isset($lb[$i]) ? mb_substr($lb[$i], 0, 300) : null];
			}
		}
		return $out;
	}
}
