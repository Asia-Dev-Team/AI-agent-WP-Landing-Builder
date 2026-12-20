<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Routing\RouteService;

/**
 * /routes — public paths: list, check of a path, routes of a landing, current conflicts, deleting a freed
 * address (redirect, gone, notfound).
 */
final class RoutesController extends Controller
{
	private const ID = 'rte_[0-9a-z]{26}';

	public function register(): void
	{
		$this->route('/routes/check', 'GET', [$this, 'check'], [
			'summary' => 'Check a public path before reserving or publishing: canonical form, final URL, conflicts (with reason and conflicting object) and warnings. Changes nothing.',
			'tags' => ['routing'],
			'query' => ['path' => ['type' => 'string', 'required' => true, 'description' => 'path from the domain root'], 'landing_id' => 'landing that will use the path (its own routes are not conflicts)', 'trailing_slash' => 'always|never (default routing.trailing_slash)'],
			'response' => 'route-check',
		]);
		$this->route('/routes/conflicts', 'GET', [$this, 'conflicts'], [
			'response' => 'route-conflicts', 'summary' => 'Active routes that conflict now with WordPress content or the server (e.g. a post published later at a landing path), and the journal of such events.',
			'tags' => ['routing'],
			'query' => ['page' => 'page of routes checked', 'per_page' => 'routes per page (max 100)'],
			'list' => false,
		]);
		$this->route('/routes/by-landing/{landing_id}', 'GET', [$this, 'ofLanding'], [
			'response' => 'landing-routes', 'summary' => 'Routes of a landing: live (public URL), working (path reserved by the draft), retired (left on unpublish), previous addresses, final URL.',
			'tags' => ['routing'],
			'params' => ['landing_id' => 'lnd_[0-9a-z]{26}'],
		]);
		$this->route('/routes', 'GET', [$this, 'list'], [
			'response' => 'route', 'summary' => 'Routes (public paths): live, working, redirect, gone, notfound.',
			'tags' => ['routing'],
			'query' => ['type' => 'live|working|redirect|gone|notfound (comma-separated)', 'landing_id' => 'owner landing', 'active' => '1 (default) | 0 | all', 'search' => 'substring of the path', 'orderby' => 'created_at|updated_at|path|type', 'order' => 'asc|desc', 'page' => '', 'per_page' => ''],
		]);
		$this->route('/routes/{id}', 'GET', [$this, 'get'], ['response' => 'route', 'summary' => 'One route.', 'tags' => ['routing'], 'params' => ['id' => self::ID]]);
		$this->route('/routes/{id}', 'DELETE', [$this, 'delete'], [
			'response' => 'deleted', 'summary' => 'Free an address: delete a redirect, gone (410) or notfound (404) route. Live and working routes follow their landing. Needs ?id=<id> and X-Agent-Confirm: <id>.',
			'tags' => ['routing'],
			'params' => ['id' => self::ID],
		]);
	}

	private function service(): RouteService
	{
		return $this->c->get(RouteService::class);
	}

	public function check(\WP_REST_Request $r): array
	{
		$path = $this->queryString($r, 'path') ?? throw TrlException::of('trl_validation_failed', 'Query parameter path is required.', '/path', null, 'required');
		$ts = $this->queryString($r, 'trailing_slash');
		if ($ts !== null && !in_array($ts, ['always', 'never'], true)) {
			throw TrlException::of('trl_validation_failed', 'trailing_slash must be always or never.', '/trailing_slash', null, 'enum', ['always', 'never']);
		}
		return $this->service()->check($path, $this->queryString($r, 'landing_id'), $ts);
	}

	public function conflicts(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$res = $this->service()->currentConflicts($p['per_page'], $p['offset']);
		$journal = Audit::query('route', null, 0, 50, 'route.wp_conflict');
		return $this->respond(['conflicts' => $res['items'], 'detected' => $journal['items']], 200, [
			'X-WP-Total' => $res['total'],
			'X-WP-TotalPages' => (int) ceil($res['total'] / max(1, $p['per_page'])),
		]);
	}

	public function ofLanding(\WP_REST_Request $r): array
	{
		return $this->service()->routesOf($this->urlParam($r, 'landing_id'));
	}

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$filters = [];
		$type = $this->queryString($r, 'type');
		if ($type !== null) {
			$types = array_map('trim', explode(',', $type));
			foreach ($types as $t) {
				if (!in_array($t, RouteService::TYPES, true)) {
					throw TrlException::of('trl_validation_failed', 'Unknown route type.', '/type', null, 'enum', RouteService::TYPES);
				}
			}
			$filters['type'] = count($types) === 1 ? $types[0] : $types;
		}
		$landing = $this->queryString($r, 'landing_id');
		if ($landing !== null) {
			$filters['landing_id'] = $landing;
		}
		$active = $this->queryString($r, 'active');
		if ($active === null || $active === '1' || $active === 'true') {
			$filters['active'] = true;
		} elseif ($active === '0' || $active === 'false') {
			$filters['active'] = false;
		}
		$res = $this->c->get(\AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore::class)->list(
			$filters,
			$this->queryString($r, 'search'),
			$this->queryString($r, 'orderby'),
			$this->queryString($r, 'order'),
			$p['per_page'],
			$p['offset'],
		);
		return $this->respondList(array_map([$this->service(), 'view'], $res['items']), $res['total'], $p['page'], $p['per_page']);
	}

	public function get(\WP_REST_Request $r): array
	{
		$row = $this->c->get(\AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore::class)->find($this->urlParam($r, 'id'));
		if ($row === null) {
			throw TrlException::notFound('Route', $this->urlParam($r, 'id'));
		}
		return $this->service()->view($row);
	}

	public function delete(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$note = $this->body($r)['note'] ?? null;
		$view = $this->service()->deleteRoute($id, is_string($note) ? $note : null);
		return ['id' => $id, 'title' => $view['display_path'] . ' · ' . $id, 'deleted' => true, 'route' => $view];
	}
}
