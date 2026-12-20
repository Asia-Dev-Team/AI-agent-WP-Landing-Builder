<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Http\SelfFetch;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Indexing;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;

/**
 * Landings sitemap and indexing status: GET /sitemap (address, state, number of URLs, optional
 * check through nginx), POST /sitemap (rebuild; a long operation when large), GET /sitemap/check?url= (is the
 * URL in the sitemap and why not), GET /indexing/status?landing= (search engine notifications).
 */
final class SeoController extends Controller
{
	private const ID = 'landings-sitemap';

	public function register(): void
	{
		$t = ['seo'];
		$this->route('/sitemap', 'GET', [$this, 'state'], [
			'response' => 'sitemap-state', 'summary' => 'The landings sitemap: public address, files (index and parts), number of URLs, write access to the site root; ?check=1 — fetch it through nginx (status, content type).',
			'tags' => $t, 'query' => ['check' => '1 — also fetch the file through nginx'],
		]);
		$this->route('/sitemap', 'POST', [$this, 'rebuild'], [
			'response' => 'sitemap-state', 'request' => 'no-body', 'summary' => 'Rebuild the landings sitemap now (writes files: no dry_run); with more published landings than sitemap.sync_limit — a long operation (202, /jobs/{id}/run).',
			'tags' => $t, 'batch' => false,
		]);
		$this->route('/sitemap/check', 'GET', [$this, 'check'], [
			'response' => 'sitemap-check', 'summary' => 'Is a URL in the landings sitemap, should it be, and why not (not_a_landing, not_published, noindex, excluded, canonical_elsewhere, expired, not_started).',
			'tags' => $t, 'query' => ['url' => ['type' => 'string', 'required' => true, 'description' => 'absolute URL or path from the site root']],
		]);
		$this->route('/indexing/status', 'GET', [$this, 'indexing'], [
			'response' => 'indexing-status', 'summary' => 'Search engine notifications of a landing (Recrawler): mode, last result with the answers of each service, history, pending long operation.',
			'tags' => $t, 'query' => ['landing' => ['type' => 'string', 'required' => true, 'description' => 'landing id'], 'limit' => '1–100, default 20'],
		]);
	}

	public function state(\WP_REST_Request $r): array
	{
		$files = $this->c->get(SitemapFiles::class);
		$indexing = $this->c->get(Indexing::class);
		$out = ['id' => self::ID, 'title' => 'Landings sitemap · ' . self::ID] + $files->state() + [
			'limits' => ['max_urls' => $indexing->maxUrls(), 'max_bytes' => $indexing->maxBytes()],
			'published_landings' => $this->c->get(SitemapBuilder::class)->publishedCount(),
			'jobs' => $this->pendingJobs(null),
		];
		if (in_array($this->queryString($r, 'check'), ['1', 'true'], true)) {
			$out['http'] = $this->fetch($files->url());
		}
		return $out;
	}

	public function rebuild(\WP_REST_Request $r): \WP_REST_Response
	{
		try {
			$res = $this->c->get(Indexing::class)->rebuild();
		} catch (TrlException $e) {
			throw $e;
		} catch (\RuntimeException $e) {
			error_log('[ai-agent-wp-landing-builder] sitemap: ' . $e->getMessage());
			throw new TrlException('trl_seo_sitemap_write');
		}
		$files = $this->c->get(SitemapFiles::class);
		if ($res['job'] !== null) {
			Audit::record('sitemap.rebuild', 'sitemap', self::ID, null, null, 'Rebuild of the landings sitemap queued: job ' . $res['job']['id'] . '.');
			return new \WP_REST_Response(['id' => self::ID, 'title' => 'Landings sitemap · ' . self::ID, 'status' => 'queued', 'job' => $res['job'], 'run' => 'POST /jobs/' . $res['job']['id'] . '/run'], 202);
		}
		if ($res['result'] === null) {
			// another rebuild holds the files: it builds once more at its end, with this state of the site
			return new \WP_REST_Response(['id' => self::ID, 'title' => 'Landings sitemap · ' . self::ID, 'status' => 'pending', 'result' => null] + $files->state(), 202);
		}
		Audit::record('sitemap.rebuild', 'sitemap', self::ID, null, null, "Landings sitemap rebuilt: {$res['result']['urls']} URLs, {$res['result']['parts']} file(s).");
		return new \WP_REST_Response(['id' => self::ID, 'title' => 'Landings sitemap · ' . self::ID, 'status' => 'rebuilt', 'result' => $res['result']] + $files->state(), 200);
	}

	public function check(\WP_REST_Request $r): array
	{
		$given = $this->queryString($r, 'url') ?? throw TrlException::of('trl_validation_failed', 'Query parameter url is required.', '/url', null, 'required');
		$abs = Urls::absolute($given);
		if ($abs === null || !Urls::sameSite($abs)) {
			throw TrlException::of('trl_validation_failed', 'url must be an address of this site: absolute or a path from the root.', '/url', null, 'not_this_site');
		}
		$url = Urls::stripParams($abs, ['*'])['url'];
		$files = $this->c->get(SitemapFiles::class);
		$present = $files->contains($url);
		$out = ['url' => $url, 'sitemap' => $files->url(), 'in_sitemap' => $present, 'landing_id' => null, 'expected' => false, 'reason' => 'not_a_landing', 'sitemap_url' => null];
		$landingId = $this->landingAt($url);
		$landing = null;
		if ($landingId !== null) {
			try {
				$landing = $this->c->get(LandingStoreInterface::class)->get($landingId);
			} catch (TrlException) {
				$landing = null;   // the route outlived its landing
			}
		}
		if ($landing !== null) {
			$entry = $this->c->get(SitemapBuilder::class)->entry($landing);
			$out['landing_id'] = $landingId;
			$out['expected'] = $entry['include'];
			$out['reason'] = $entry['reason'];
			$out['sitemap_url'] = $entry['include'] ? $entry['url'] : null;
			if ($entry['include']) {
				$out['in_sitemap'] = $files->contains((string) $entry['url']);
			}
		}
		$out['stale'] = $out['in_sitemap'] !== $out['expected'];
		if ($out['stale']) {
			$out['hint'] = 'The file differs from what it should contain: POST /sitemap rebuilds it.';
		}
		return $out;
	}

	public function indexing(\WP_REST_Request $r): array
	{
		$landing = $this->queryString($r, 'landing') ?? throw TrlException::of('trl_validation_failed', 'Query parameter landing is required.', '/landing', null, 'required');
		$this->c->get(LandingStoreInterface::class)->get($landing);   // trl_not_found
		$raw = $this->queryString($r, 'limit') ?? '20';
		if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 100) {
			throw TrlException::of('trl_validation_failed', 'limit must be an integer from 1 to 100.', '/limit', null, 'bad_limit');
		}
		$limit = (int) $raw;
		return $this->c->get(Notifier::class)->status($landing, $limit) + ['jobs' => $this->pendingJobs($landing)];
	}

	/** The landing whose live route answers this URL, or null. */
	private function landingAt(string $url): ?string
	{
		if (!$this->c->has(RouteServiceInterface::class)) {
			return null;
		}
		$path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
		try {
			$res = $this->c->get(RouteServiceInterface::class)->check($path);
		} catch (TrlException) {
			return null;
		}
		$found = null;
		foreach ($res['conflicts'] as $c) {
			$o = $c['object'] ?? null;
			if (is_array($o) && is_string($o['landing_id'] ?? null)) {
				if (($o['route_type'] ?? null) === 'live') {
					return $o['landing_id'];
				}
				$found ??= $o['landing_id'];   // a draft's reserved path, a retired address: the landing, not published
			}
		}
		return $found;
	}

	/** Queued or running seo.indexing operations (of a landing). @return list<array{id: string, status: string, landing_ids: int, sitemap: bool}> */
	private function pendingJobs(?string $landingId): array
	{
		if (!$this->c->has(\AsiaDevTeam\LandingBuilder\Api\Jobs::class)) {
			return [];
		}
		$out = [];
		foreach (['queued', 'running'] as $status) {
			foreach ($this->c->get(\AsiaDevTeam\LandingBuilder\Api\Jobs::class)->list(0, 20, $status, \AsiaDevTeam\LandingBuilder\Seo\Indexing\IndexingJob::TYPE)['items'] as $j) {
				$ids = (array) ($j['params']['landing_ids'] ?? []);
				if ($landingId === null || in_array($landingId, $ids, true)) {
					$out[] = ['id' => $j['id'], 'status' => $j['status'], 'landing_ids' => count($ids), 'sitemap' => ($j['params']['sitemap'] ?? false) === true, 'run' => 'POST /jobs/' . $j['id'] . '/run'];
				}
			}
		}
		return $out;
	}

	/** The sitemap through nginx (Core\Http\SelfFetch: diagnostics.self_base — 127.0.0.1 or the site host only). */
	private function fetch(string $url): array
	{
		$d = $this->c->get(Defaults::class);
		if (!$d->has('diagnostics.self_base') || !$d->has('diagnostics.self_host')) {
			return ['url' => $url, 'error' => 'diagnostics.self_base is not defined'];
		}
		// only the beginning of the file is needed: status, type, XML declaration
		$r = SelfFetch::get($url, (string) $d->get('diagnostics.self_base'), (string) $d->get('diagnostics.self_host'), 64 * 1024, ['content-type']);
		if (isset($r['error'])) {
			return ['url' => $url, 'error' => $r['error']];
		}
		return ['url' => $url, 'status' => $r['status'], 'content_type' => $r['headers']['content-type'] ?? '', 'xml' => str_starts_with(ltrim($r['body']), '<?xml')];
	}
}
