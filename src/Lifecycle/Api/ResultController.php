<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderResult;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Diagnostics;
use AsiaDevTeam\LandingBuilder\Lifecycle\Render\PageRenderer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Result of a landing: final HTML, head, JSON-LD, public URL, validation, journal and
 * diagnostics — of the working copy (default), the published version or any version (?version=).
 */
final class ResultController extends Controller
{
	private const ID = '[^/]+';
	private const MODES = [RenderContext::API, RenderContext::PUBLIC, RenderContext::PREVIEW];

	public function register(): void
	{
		$t = ['result'];
		$p = ['id' => self::ID];
		$q = ['version' => 'working (default) | published | version id | number', 'mode' => 'api (default) | public | preview'];
		$this->route('/landings/{id}/html', 'GET', [$this, 'html'], ['response' => 'landing-html', 'summary' => 'Final HTML document as the server forms it, with the page headers and render issues.', 'tags' => $t, 'params' => $p, 'query' => $q]);
		$this->route('/landings/{id}/head', 'GET', [$this, 'head'], ['response' => 'landing-head', 'summary' => 'Final <head>: tags in order (tag, attributes, content, key) and as HTML.', 'tags' => $t, 'params' => $p, 'query' => $q]);
		$this->route('/landings/{id}/jsonld', 'GET', [$this, 'jsonld'], ['response' => 'landing-jsonld', 'summary' => 'JSON-LD blocks of the page.', 'tags' => $t, 'params' => $p, 'query' => $q]);
		$this->route('/landings/{id}/url', 'GET', [$this, 'url'], ['response' => 'landing-url', 'summary' => 'Actual public URL (live route), the address of the working copy, all routes of the landing.', 'tags' => $t, 'params' => $p]);
		$this->route('/landings/{id}/validate', 'GET', [$this, 'validate'], ['response' => 'validation-report', 'summary' => 'Checks of every module: errors (blocking publication), warnings, info; dependencies changed since the published version.', 'tags' => $t, 'params' => $p, 'query' => ['version' => $q['version']]]);
		$this->route('/landings/{id}/history', 'GET', [$this, 'history'], ['response' => 'log-entry', 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max', 'action' => 'filter by action (save, publish, preview.create…)'], 'summary' => 'Journal of the landing: who, when, what changed (saves, versions, publication, preview links); ?action=.', 'tags' => $t, 'params' => $p]);
		$this->route('/landings/{id}/diagnostics', 'GET', [$this, 'diagnostics'], ['response' => 'landing-diagnostics', 'summary' => 'Stored vs computed state vs server HTML vs actual public HTML through nginx (hash, diff, X-FastCGI-Cache), and what to check in a browser after JavaScript.', 'tags' => $t, 'params' => $p]);
	}

	public function html(\WP_REST_Request $r): array
	{
		[$res, $ref] = $this->render($r);
		return ['landing_id' => $this->urlParam($r, 'id'), 'version' => $ref, 'mode' => $this->mode($r), 'bytes' => strlen($res->html), 'sha256' => hash('sha256', $res->html), 'headers' => $res->headers === [] ? new \stdClass() : $res->headers, 'issues' => $res->issues, 'html' => $res->html];
	}

	public function head(\WP_REST_Request $r): array
	{
		[$res, $ref] = $this->render($r);
		$tags = array_map(static fn (HeadTag $t): array => ['tag' => $t->tag, 'attrs' => $t->attrs, 'content' => $t->content, 'key' => $t->key, 'order' => $t->order], $res->head);
		return ['landing_id' => $this->urlParam($r, 'id'), 'version' => $ref, 'tags' => $tags, 'html' => $res->headHtml()];
	}

	public function jsonld(\WP_REST_Request $r): array
	{
		[$res, $ref] = $this->render($r);
		return ['landing_id' => $this->urlParam($r, 'id'), 'version' => $ref, 'jsonld' => $res->jsonld()];
	}

	public function url(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$landing = $this->landings()->get($id);
		$routes = $this->c->get(RouteServiceInterface::class);
		$all = $routes->routesOf($id);
		return ['landing_id' => $id, 'status' => $landing['status'], 'url' => $routes->publicUrl($id), 'final_url' => $all['final_url'] ?? null, 'routes' => $all];
	}

	public function validate(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$landing = $this->landings()->get($id);
		$ref = $this->queryString($r, 'version') ?? 'working';
		$renderer = $this->c->get(PageRenderer::class);
		if ($ref === 'working') {
			$v = $renderer->validateWorking($landing);
			$changed = $this->c->get(SnapshotServiceInterface::class)->changedSincePublished($id)['changes'];
		} else {
			$version = $this->version($landing, $ref);
			$ref = $version['id'];
			$v = $renderer->validateVersion($landing, $version);
			$changed = null;
		}
		return ['landing_id' => $id, 'version' => $ref, 'valid' => !$v['blocking'], 'blocking' => $v['blocking'], 'errors' => $v['grouped']['errors'], 'warnings' => $v['grouped']['warnings'], 'info' => $v['grouped']['info'], 'changed_dependencies' => $changed];
	}

	public function history(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$this->landings()->get($id);
		$pg = $this->paging($r);
		$res = Audit::query('landing', $id, $pg['offset'], $pg['per_page'], $this->queryString($r, 'action'));
		return $this->respondList($res['items'], $res['total'], $pg['page'], $pg['per_page']);
	}

	public function diagnostics(\WP_REST_Request $r): array
	{
		return $this->c->get(Diagnostics::class)->report($this->urlParam($r, 'id'));
	}

	/** @return array{0: RenderResult, 1: string} */
	private function render(\WP_REST_Request $r): array
	{
		$landing = $this->landings()->get($this->urlParam($r, 'id'));
		$ref = $this->queryString($r, 'version') ?? 'working';
		$renderer = $this->c->get(PageRenderer::class);
		if ($ref === 'working') {
			return [$renderer->renderWorking($landing, $this->mode($r)), 'working'];
		}
		$v = $this->version($landing, $ref);
		return [$renderer->renderVersion($landing, $v, $this->mode($r)), $v['id']];
	}

	private function version(array $landing, string $ref): array
	{
		if ($ref === 'published') {
			$ref = $landing['published_version_id'] ?? '';
			if ($ref === '' || $ref === null) {
				throw TrlException::of('trl_lifecycle_not_published', 'The landing has no published version.', '/version', (string) $landing['id'], 'not_published', ['working']);
			}
		}
		return $this->c->get(VersionStore::class)->ofLanding((string) $landing['id'], $ref);
	}

	private function mode(\WP_REST_Request $r): string
	{
		$m = $this->queryString($r, 'mode') ?? RenderContext::API;
		if (!in_array($m, self::MODES, true)) {
			throw TrlException::of('trl_validation_failed', 'mode must be api, public or preview.', '/mode', null, 'enum', self::MODES);
		}
		return $m;
	}

	private function landings(): LandingStoreInterface
	{
		return $this->c->get(LandingStoreInterface::class);
	}
}
