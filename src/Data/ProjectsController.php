<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** /projects. */
final class ProjectsController extends DataController
{
	public function register(): void
	{
		$id = ['id' => 'prj_' . self::ULID];
		$tags = ['projects'];
		$this->route('/projects', 'GET', [$this, 'index'], [
			'query' => ['page' => '1', 'per_page' => '1–api.per_page_max'], 'summary' => 'List projects: search, filters, sorting, pages.',
			'tags' => $tags,
			'response' => 'project',
			'query' => self::listQuery(['status' => 'active | archived (comma list allowed)', 'external_id' => 'exact external ID']),
		]);
		$this->route('/projects', 'POST', [$this, 'create'], ['summary' => 'Create a project. ?dry_run=1 — check only.', 'tags' => $tags, 'request' => 'project-create', 'response' => 'project']);
		$this->route('/projects/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['summary' => 'Project by external ID of the agent.', 'tags' => $tags, 'response' => 'project', 'params' => ['external_id' => self::EXTERNAL]]);
		$this->route('/projects/{id}', 'GET', [$this, 'show'], ['summary' => 'Project with counts of landings, templates, resources, media.', 'tags' => $tags, 'response' => 'project', 'params' => $id]);
		$this->route('/projects/{id}', 'PUT', [$this, 'replace'], ['summary' => 'Replace a project (If-Match).', 'tags' => $tags, 'request' => 'project-create', 'response' => 'project', 'params' => $id]);
		$this->route('/projects/{id}', 'PATCH', [$this, 'patch'], ['summary' => 'Change part of a project: JSON Merge Patch or JSON Patch (If-Match).', 'tags' => $tags, 'request' => 'project-patch', 'response' => 'project', 'params' => $id]);
		$this->route('/projects/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete an empty project (If-Match, ?id= and X-Agent-Confirm = id).', 'tags' => $tags, 'params' => $id]);
		$this->route('/projects/{id}/duplicate', 'POST', [$this, 'duplicate'], [
			'summary' => 'Copy a project; ?include=resources,templates,media.',
			'tags' => $tags,
			'request' => 'project-duplicate',
			'response' => 'project',
			'params' => $id,
			'query' => ['include' => 'resources, templates, media (comma list)'],
		]);
	}

	public function index(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$filters = [];
		$status = $this->enumFilter($r, 'status', ProjectStore::STATUSES);
		if ($status !== null) {
			$filters['status'] = $status;
		}
		$external = $this->queryString($r, 'external_id');
		if ($external !== null) {
			$filters['external_id'] = $external;
		}
		[$orderBy, $order] = $this->sorting($r);
		$res = $this->store()->list($filters, $this->queryString($r, 'search'), $orderBy, $order, $p['per_page'], $p['offset']);
		return $this->outList('project', $res, $p);
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->outCreated('project', $this->store()->create($body, $this->isDryRun($r), $note), 'projects');
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		$external = $this->urlParam($r, 'external_id');
		$project = $this->store()->findByExternal($external) ?? throw TrlException::notFound('Project', $external);
		return $this->out('project', $project);
	}

	public function show(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->out('project', $this->store()->get($this->urlParam($r, 'id'), true));
	}

	public function replace(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->get($id);
		$expected = $this->expected($r, $current['revision'], $id);
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->out('project', $this->store()->replace($id, $body, $expected, $this->isDryRun($r), $note));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->get($id);
		$expected = $this->expected($r, $current['revision'], $id);
		[$jsonPatch, $patch, $note] = $this->patchBody($r);
		return $this->out('project', $this->store()->patch($id, $patch, $jsonPatch, $expected, $this->isDryRun($r), $note));
	}

	public function delete(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->get($id);
		$expected = $this->expected($r, $current['revision'], $id);
		return $this->respond($this->store()->delete($id, $expected, $this->isDryRun($r), $this->note($r)));
	}

	public function duplicate(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$note = $this->note($r, $body);
		$include = $this->csv($r, 'include');
		if ($include !== []) {
			$body['include'] = array_values(array_unique([...(array) ($body['include'] ?? []), ...$include]));
		}
		return $this->outCreated('project', $this->store()->duplicate($id, $body, $this->isDryRun($r), $note), 'projects');
	}

	private function store(): ProjectStore
	{
		return $this->c->get(ProjectStore::class);
	}
}
