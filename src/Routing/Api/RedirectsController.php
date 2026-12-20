<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Routing\RouteService;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/**
 * /redirects — 301/302 redirects: source path → landing (its current URL), path or external URL.
 * Loops and chains are refused with the sequence of addresses; the source is checked like any public path
 * (it cannot take an existing address of the site).
 */
final class RedirectsController extends Controller
{
	private const ID = 'rte_[0-9a-z]{26}';

	public function register(): void
	{
		$this->route('/redirects', 'GET', [$this, 'list'], [
			'response' => 'redirect', 'summary' => 'Redirects.',
			'tags' => ['routing'],
			'query' => ['search' => 'substring of the source path', 'status' => '301|302', 'owner_landing_id' => 'redirects from previous addresses of a landing', 'target_landing_id' => 'redirects to a landing', 'orderby' => 'created_at|updated_at|path', 'order' => 'asc|desc', 'page' => '', 'per_page' => ''],
		]);
		$this->route('/redirects', 'POST', [$this, 'create'], [
			'response' => 'redirect', 'summary' => 'Create a redirect {source, target: {landing_id}|{path}|{url}, status: 301|302, note?}. ?dry_run=1 — check only.',
			'tags' => ['routing'],
			'request' => 'redirect-input',
		]);
		$this->route('/redirects/{id}', 'GET', [$this, 'get'], ['response' => 'redirect', 'summary' => 'One redirect.', 'tags' => ['routing'], 'params' => ['id' => self::ID]]);
		$this->route('/redirects/{id}', 'PUT', [$this, 'put'], ['response' => 'redirect', 'summary' => 'Replace a redirect (If-Match: revision).', 'tags' => ['routing'], 'params' => ['id' => self::ID], 'request' => 'redirect-input']);
		$this->route('/redirects/{id}', 'PATCH', [$this, 'patch'], ['response' => 'redirect', 'request' => 'redirect-patch', 'summary' => 'Change a redirect: JSON Merge Patch or JSON Patch over {source, target, status, note} (If-Match: revision).', 'tags' => ['routing'], 'params' => ['id' => self::ID]]);
		$this->route('/redirects/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete a redirect (?id=<id>, X-Agent-Confirm: <id>); the address becomes free. Optional If-Match: revision.', 'tags' => ['routing'], 'params' => ['id' => self::ID]]);
	}

	private function service(): RouteService
	{
		return $this->c->get(RouteService::class);
	}

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$svc = $this->service();
		$target = $this->queryString($r, 'target_landing_id');
		$status = $this->queryString($r, 'status');
		if ($status !== null && !in_array($status, ['301', '302'], true)) {
			throw TrlException::of('trl_validation_failed', 'status must be 301 or 302.', '/status', null, 'enum', [301, 302]);
		}
		if ($target !== null) {
			$rows = array_values(array_filter(
				$this->c->get(RouteStore::class)->activeReferencing($target),
				static fn (array $row): bool => $row['type'] === 'redirect' && ($status === null || (int) $status === (int) $row['status_code']),
			));
			return $this->respondList(array_map([$svc, 'redirectView'], array_slice($rows, $p['offset'], $p['per_page'])), count($rows), $p['page'], $p['per_page']);
		}
		$filters = ['type' => 'redirect', 'active' => true];
		if ($status !== null) {
			$filters['status_code'] = (int) $status;
		}
		$owner = $this->queryString($r, 'owner_landing_id');
		if ($owner !== null) {
			$filters['landing_id'] = $owner;
		}
		$res = $this->c->get(RouteStore::class)->list($filters, $this->queryString($r, 'search'), $this->queryString($r, 'orderby'), $this->queryString($r, 'order'), $p['per_page'], $p['offset']);
		return $this->respondList(array_map([$svc, 'redirectView'], $res['items']), $res['total'], $p['page'], $p['per_page']);
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$view = $this->service()->createRedirect($this->body($r), $this->isDryRun($r));
		return $this->respondEntity($view, $this->isDryRun($r) ? 200 : 201);
	}

	public function get(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->service()->getRedirect($this->urlParam($r, 'id')));
	}

	public function put(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$cur = $this->service()->getRedirect($id);
		$this->requireRevision($r, (int) $cur['revision'], $id);
		return $this->respondEntity($this->service()->updateRedirect($id, $this->body($r), (int) $cur['revision'], $this->isDryRun($r)));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$cur = $this->service()->getRedirect($id);
		$this->requireRevision($r, (int) $cur['revision'], $id);
		$editable = array_filter(['source' => $cur['source'], 'target' => $cur['target'], 'status' => $cur['status'], 'note' => $cur['note']], static fn (mixed $v): bool => $v !== null);
		$ct = $r->get_content_type();
		$isJsonPatch = is_array($ct) && strtolower((string) ($ct['value'] ?? '')) === 'application/json-patch+json';
		$next = $isJsonPatch ? JsonPatch::apply($editable, $this->body($r)) : JsonPatch::merge($editable, $this->body($r));
		return $this->respondEntity($this->service()->updateRedirect($id, $next, (int) $cur['revision'], $this->isDryRun($r)));
	}

	public function delete(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$cur = $this->service()->getRedirect($id);
		if ($this->ifMatch($r) !== null) {
			$this->requireRevision($r, (int) $cur['revision'], $id);
		}
		$note = $this->body($r)['note'] ?? null;
		$this->service()->deleteRedirect($id, is_string($note) ? $note : null);
		return ['id' => $id, 'title' => $cur['title'], 'deleted' => true];
	}
}
