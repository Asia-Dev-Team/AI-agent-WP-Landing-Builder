<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\TrlException;

/** /templates. */
final class TemplatesController extends DataController
{
	public function register(): void
	{
		$id = ['id' => 'tpl_' . self::ULID];
		$tags = ['templates'];
		$this->route('/templates', 'GET', [$this, 'index'], [
			'query' => ['page' => '1', 'per_page' => '1–api.per_page_max'], 'summary' => 'List templates: search, project filter, sorting, pages; ?include=payload adds payloads.',
			'tags' => $tags,
			'response' => 'template',
			'query' => self::listQuery([
				'project' => 'project ID, or "shared" for templates of all projects',
				'external_id' => 'exact external ID',
				'include' => 'payload — add the payloads',
			]),
		]);
		$this->route('/templates', 'POST', [$this, 'create'], ['summary' => 'Create a template from a landing (from_landing + parts) or from a partial document (payload).', 'tags' => $tags, 'request' => 'template-create', 'response' => 'template']);
		$this->route('/templates/import', 'POST', [$this, 'import'], ['summary' => 'Import an exported template (new ID). ?dry_run=1 — check only.', 'tags' => $tags, 'request' => 'template-import', 'response' => 'template']);
		$this->route('/templates/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['summary' => 'Template by external ID of the agent.', 'tags' => $tags, 'response' => 'template', 'params' => ['external_id' => self::EXTERNAL]]);
		$this->route('/templates/{id}', 'GET', [$this, 'show'], ['summary' => 'Template with its payload.', 'tags' => $tags, 'response' => 'template', 'params' => $id]);
		$this->route('/templates/{id}', 'PUT', [$this, 'replace'], ['summary' => 'Replace a template (If-Match).', 'tags' => $tags, 'request' => 'template-put', 'response' => 'template', 'params' => $id]);
		$this->route('/templates/{id}', 'PATCH', [$this, 'patch'], ['summary' => 'Change part of a template: JSON Merge Patch or JSON Patch (If-Match).', 'tags' => $tags, 'request' => 'template-patch', 'response' => 'template', 'params' => $id]);
		$this->route('/templates/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete a template (If-Match, ?id= and X-Agent-Confirm = id). Landings made from it are not affected.', 'tags' => $tags, 'params' => $id]);
		$this->route('/templates/{id}/duplicate', 'POST', [$this, 'duplicate'], ['summary' => 'Copy a template.', 'tags' => $tags, 'request' => 'template-duplicate', 'response' => 'template', 'params' => $id]);
		$this->route('/templates/{id}/export', 'GET', [$this, 'export'], ['summary' => 'Portable JSON of a template (template_format) for POST /templates/import.', 'tags' => $tags, 'response' => 'template-export', 'params' => $id]);
	}

	public function index(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$filters = [];
		$project = $this->queryString($r, 'project') ?? $this->queryString($r, 'project_id');
		if ($project !== null) {
			$filters['project_id'] = in_array($project, ['shared', 'none', 'null'], true) ? null : $project;
		}
		$external = $this->queryString($r, 'external_id');
		if ($external !== null) {
			$filters['external_id'] = $external;
		}
		[$orderBy, $order] = $this->sorting($r);
		$withPayload = in_array('payload', $this->csv($r, 'include'), true);
		$res = $this->store()->list($filters, $this->queryString($r, 'search'), $orderBy, $order, $p['per_page'], $p['offset'], $withPayload);
		return $this->outList('template', $res, $p);
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->outCreated('template', $this->store()->create($body, $this->isDryRun($r), $note), 'templates');
	}

	public function import(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->outCreated('template', $this->store()->import($body, $this->isDryRun($r), $note), 'templates');
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		$external = $this->urlParam($r, 'external_id');
		$template = $this->store()->findByExternal($external) ?? throw TrlException::notFound('Template', $external);
		return $this->out('template', $template);
	}

	public function show(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->out('template', $this->store()->get($this->urlParam($r, 'id')));
	}

	public function replace(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->get($id);
		$expected = $this->expected($r, $current['revision'], $id);
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->out('template', $this->store()->replace($id, $body, $expected, $this->isDryRun($r), $note));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->get($id);
		$expected = $this->expected($r, $current['revision'], $id);
		[$jsonPatch, $patch, $note] = $this->patchBody($r);
		return $this->out('template', $this->store()->patch($id, $patch, $jsonPatch, $expected, $this->isDryRun($r), $note));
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
		return $this->outCreated('template', $this->store()->duplicate($id, $body, $this->isDryRun($r), $note), 'templates');
	}

	public function export(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->out('template-export', $this->store()->export($this->urlParam($r, 'id')));
	}

	private function store(): TemplateStore
	{
		return $this->c->get(TemplateStore::class);
	}
}
