<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/** /landings (records and working copies). */
final class LandingsController extends DataController
{
	public function register(): void
	{
		$id = ['id' => 'lnd_' . self::ULID];
		$tags = ['landings'];
		$this->route('/landings', 'GET', [$this, 'index'], [
			'query' => ['page' => '1', 'per_page' => '1–api.per_page_max'], 'summary' => 'List landings: search, filters, sorting, pages; ?include=document adds documents.',
			'tags' => $tags,
			'response' => 'landing',
			'query' => self::listQuery([
				'project' => 'project ID',
				'status' => 'draft | published | unpublished | archived (comma list allowed)',
				'lang' => 'meta.lang, exact (comma list allowed)',
				'region' => 'meta.region, exact (comma list allowed)',
				'external_id' => 'exact external ID',
				'include' => 'document — add the documents',
				'orderby' => 'created_at (default) | updated_at | name | published_at',
			]),
		]);
		$this->route('/landings', 'POST', [$this, 'create'], ['summary' => 'Create a full landing in one request (draft). ?dry_run=1 — check only.', 'tags' => $tags, 'request' => 'landing-create', 'response' => 'landing']);
		$this->route('/landings/from-template', 'POST', [$this, 'fromTemplate'], ['summary' => 'Create a landing from a template with selective transfer of parts; "dropped" lists what was not transferred.', 'tags' => $tags, 'request' => 'landing-from-template', 'response' => 'landing']);
		$this->route('/landings/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['summary' => 'Landing (with document) by external ID of the agent.', 'tags' => $tags, 'response' => 'landing', 'params' => ['external_id' => self::EXTERNAL]]);
		$this->route('/landings/{id}', 'GET', [$this, 'show'], ['summary' => 'Full editable state: record and working-copy document; ETag = revision.', 'tags' => $tags, 'response' => 'landing', 'params' => $id]);
		$this->route('/landings/{id}', 'PUT', [$this, 'replace'], ['summary' => 'Replace the whole document (If-Match).', 'tags' => $tags, 'request' => 'landing-put', 'response' => 'landing', 'params' => $id]);
		$this->route('/landings/{id}', 'PATCH', [$this, 'patch'], ['summary' => 'Change any part of the document by JSON Pointer (JSON Patch) or JSON Merge Patch (If-Match).', 'tags' => $tags, 'request' => 'landing-patch', 'response' => 'landing', 'params' => $id]);
		$this->route('/landings/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete a landing that is not published, with its versions (If-Match, ?id= and X-Agent-Confirm = id).', 'tags' => $tags, 'params' => $id]);
		$this->route('/landings/{id}/duplicate', 'POST', [$this, 'duplicate'], ['summary' => 'Copy a landing as a new draft (route, canonical and external_id are not copied).', 'tags' => $tags, 'request' => 'landing-duplicate', 'response' => 'landing', 'params' => $id]);
	}

	public function index(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$filters = [];
		$project = $this->queryString($r, 'project') ?? $this->queryString($r, 'project_id');
		if ($project !== null) {
			$filters['project_id'] = $project;
		}
		$status = $this->enumFilter($r, 'status', LandingStore::STATUSES);
		if ($status !== null) {
			$filters['status'] = $status;
		}
		foreach (['lang', 'region'] as $key) {
			$values = $this->csv($r, $key);
			if ($values !== []) {
				$filters[$key] = count($values) === 1 ? $values[0] : $values;
			}
		}
		$external = $this->queryString($r, 'external_id');
		if ($external !== null) {
			$filters['external_id'] = $external;
		}
		[$orderBy, $order] = $this->sorting($r);
		$withDocument = in_array('document', $this->csv($r, 'include'), true);
		$res = $this->store()->list($filters, $this->queryString($r, 'search'), $orderBy, $order, $p['per_page'], $p['offset'], $withDocument);
		return $this->outList('landing', $res, $p);
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->outCreated('landing', $this->store()->create($body, $this->isDryRun($r), $note), 'landings');
	}

	public function fromTemplate(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->outCreated('landing', $this->c->get(TemplateStore::class)->createLanding($body, $this->isDryRun($r), $note), 'landings');
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		$external = $this->urlParam($r, 'external_id');
		$landing = $this->store()->findByExternal($external) ?? throw TrlException::notFound('Landing', $external);
		return $this->out('landing', $landing);
	}

	public function show(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->out('landing', $this->store()->get($this->urlParam($r, 'id')));
	}

	public function replace(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->repository()->get($id);
		$expected = $this->expected($r, (int) $current['revision'], $id);
		$body = $this->body($r);
		$errors = $this->c->get(SchemaRegistry::class)->validate('landing-put', $body, '', $id);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		$note = $this->note($r, $body);
		$record = array_intersect_key($body, array_flip(['name', 'external_id']));
		return $this->out('landing', $this->store()->save($id, $body['document'], $expected, 'replace', 'Replaced the document.', $this->isDryRun($r), $note, $record, '/document'));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->repository()->get($id);
		$expected = $this->expected($r, (int) $current['revision'], $id);
		[$jsonPatch, $patch, $note] = $this->patchBody($r);
		return $this->out('landing', $this->store()->patch($id, $patch, $jsonPatch, $expected, $this->isDryRun($r), $note));
	}

	public function delete(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->repository()->get($id);
		$expected = $this->expected($r, (int) $current['revision'], $id);
		return $this->respond($this->store()->delete($id, $expected, $this->isDryRun($r), $this->note($r)));
	}

	public function duplicate(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$note = $this->note($r, $body);
		return $this->outCreated('landing', $this->store()->duplicate($id, $body, $this->isDryRun($r), $note), 'landings');
	}

	private function store(): LandingStore
	{
		return $this->c->get(LandingStore::class);
	}
}
