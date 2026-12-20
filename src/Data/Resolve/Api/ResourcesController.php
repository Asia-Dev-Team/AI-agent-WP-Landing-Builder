<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResourceStore;

/**
 * Shared objects: /resources … CRUD with revisions, prepared changes
 * (draft → diff → apply), rollback, dependents, duplicate, export/import.
 */
final class ResourcesController extends Controller
{
	private const ID = 'res_[0-9a-z]{26}';

	public function register(): void
	{
		$id = ['id' => self::ID];
		$t = ['resources'];
		$this->route('/resources', 'GET', [$this, 'list'], ['response' => 'resource', 'summary' => 'Shared resources: filters project, type (comma list), status, key; search (key, external_id); orderby key|type|created_at|updated_at; summary=1 — without payloads.', 'tags' => $t, 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max', 'project' => 'prj_…', 'type' => 'variables,design,…', 'status' => 'active|archived', 'key' => 'key', 'search' => 'text', 'orderby' => 'key|type|created_at|updated_at', 'order' => 'asc|desc', 'summary' => '1']]);
		$this->route('/resources', 'POST', [$this, 'create'], ['summary' => 'Create a resource (revision 1).', 'tags' => $t, 'request' => 'resource-create', 'response' => 'resource']);
		$this->route('/resources/types', 'GET', [$this, 'types'], ['response' => 'resource-types', 'summary' => 'Resource types: owner module, description, payload schema.', 'tags' => $t]);
		$this->route('/resources/import', 'POST', [$this, 'import'], ['summary' => 'Import an exported resource into a project (new id; keep_history — with its revisions).', 'tags' => $t, 'request' => 'resource-import', 'response' => 'resource']);
		$this->route('/resources/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['summary' => 'Resource by external ID of the agent.', 'tags' => $t, 'params' => ['external_id' => '[^/]+'], 'response' => 'resource']);
		$this->route('/resources/{id}', 'GET', [$this, 'get'], ['summary' => 'Resource (current revision; ?revision=N — a revision from history).', 'tags' => $t, 'params' => $id, 'response' => 'resource', 'query' => ['revision' => 'N']]);
		$this->route('/resources/{id}', 'PUT', [$this, 'put'], ['summary' => 'Replace the content: a new revision. If-Match.', 'tags' => $t, 'params' => $id, 'request' => 'resource-put', 'response' => 'resource']);
		$this->route('/resources/{id}', 'PATCH', [$this, 'patch'], ['request' => 'resource-patch', 'query' => ['note' => 'the change note for the journal'], 'summary' => 'Change {key, external_id, status, payload}: JSON Patch (application/json-patch+json, paths /payload/…) or JSON Merge Patch; a new revision. If-Match. ?note=', 'tags' => $t, 'params' => $id, 'response' => 'resource']);
		$this->route('/resources/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete (?id=<id>, X-Agent-Confirm: <id>, If-Match). Refused while a working copy or a published version uses it.', 'tags' => $t, 'params' => $id]);
		$this->route('/resources/{id}/revisions', 'GET', [$this, 'revisions'], ['response' => 'resource-revision', 'summary' => 'History of revisions (newest first); include_payload=1.', 'tags' => $t, 'params' => $id, 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max', 'include_payload' => '1']]);
		$this->route('/resources/{id}/dependents', 'GET', [$this, 'dependents'], ['response' => 'resource-dependents', 'summary' => 'Who uses the resource: working copies (pinned or following the latest), versions (published or old), resources.', 'tags' => $t, 'params' => $id]);
		$this->route('/resources/{id}/draft', 'GET', [$this, 'getDraft'], ['response' => 'resource-draft', 'summary' => 'Prepared changes and their diff against the current revision.', 'tags' => $t, 'params' => $id]);
		$this->route('/resources/{id}/draft', 'PUT', [$this, 'putDraft'], ['response' => 'resource-draft', 'request' => 'resource-draft-input', 'summary' => 'Prepare changes: {payload, note?}. Does not change the revision or any page. If-Match (resource revision).', 'tags' => $t, 'params' => $id]);
		$this->route('/resources/{id}/draft', 'PATCH', [$this, 'patchDraft'], ['response' => 'resource-draft', 'request' => 'resource-draft-patch', 'query' => ['note' => 'the change note for the journal'], 'summary' => 'Prepare changes by a patch of the payload (over the draft, or over the current payload). If-Match. ?note=', 'tags' => $t, 'params' => $id]);
		$this->route('/resources/{id}/draft', 'DELETE', [$this, 'deleteDraft'], ['response' => 'resource', 'summary' => 'Discard the prepared changes (?id=<id>, X-Agent-Confirm: <id>, If-Match).', 'tags' => $t, 'params' => $id]);
		$this->route('/resources/{id}/diff', 'GET', [$this, 'diff'], ['response' => 'resource-diff', 'summary' => 'Field diff: ?from=&to= (revision number, current, draft; default current → draft) + dependents.', 'tags' => $t, 'params' => $id, 'query' => ['from' => 'N|current|draft', 'to' => 'N|current|draft']]);
		$this->route('/resources/{id}/apply', 'POST', [$this, 'apply'], ['response' => 'resource-apply-result', 'summary' => 'Apply the prepared changes as the next revision: {landings?, pin_others?, note?}. If-Match. Published pages do not change.', 'tags' => $t, 'params' => $id, 'request' => 'resource-apply']);
		$this->route('/resources/{id}/rollback', 'POST', [$this, 'rollback'], ['summary' => 'Roll back: a new revision with the content of {revision}. If-Match.', 'tags' => $t, 'params' => $id, 'request' => 'resource-rollback', 'response' => 'resource']);
		$this->route('/resources/{id}/duplicate', 'POST', [$this, 'duplicate'], ['summary' => 'Copy as a new resource: {key?, external_id?, project_id?, status?}.', 'tags' => $t, 'params' => $id, 'request' => 'resource-duplicate', 'response' => 'resource']);
		$this->route('/resources/{id}/export', 'GET', [$this, 'export'], ['summary' => 'Export (resource_format 1); history=1 — with all revisions.', 'tags' => $t, 'params' => $id, 'response' => 'resource-export', 'query' => ['history' => '1']]);
	}

	private function store(): ResourceStore
	{
		return $this->c->get(ResourceStore::class);
	}

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$filters = [];
		foreach (['project' => 'project_id', 'status' => 'status', 'key' => 'key'] as $q => $col) {
			$v = $this->queryParam($r, $q);
			if (is_string($v) && $v !== '') {
				$filters[$col] = $v;
			}
		}
		$type = $this->queryParam($r, 'type');
		if (is_string($type) && $type !== '') {
			$types = array_values(array_filter(array_map('trim', explode(',', $type))));
			$filters['type'] = count($types) === 1 ? $types[0] : $types;
		}
		$search = $this->queryString($r, 'search');
		$res = $this->store()->search($filters, $search, $this->queryString($r, 'orderby'), $this->queryString($r, 'order'), $p['per_page'], $p['offset'], !$this->flag($r, 'summary'));
		return $this->respondList($res['items'], $res['total'], $p['page'], $p['per_page']);
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = self::note($body);
		unset($body['note']);
		return $this->created($this->store()->create($body, $this->isDryRun($r), $note), $r);
	}

	public function types(): array
	{
		$out = [];
		foreach ($this->store()->types() as $type => $t) {
			$out[] = ['type' => $type, 'module' => $t['module'], 'description' => $t['description'], 'schema' => ResourceStore::schemaName($type), 'payload_schema' => $t['schema']];
		}
		return $out;
	}

	public function import(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = self::note($body);
		unset($body['note']);
		return $this->created($this->store()->import($body, $this->isDryRun($r), $note), $r);
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->store()->byExternal(rawurldecode($this->urlParam($r, 'external_id'))));
	}

	public function get(\WP_REST_Request $r): \WP_REST_Response
	{
		$rev = $this->queryParam($r, 'revision');
		$revision = is_scalar($rev) && ctype_digit((string) $rev) ? (int) $rev : null;
		return $this->respondEntity($this->store()->get($this->urlParam($r, 'id'), $revision));
	}

	public function put(\WP_REST_Request $r): \WP_REST_Response
	{
		[$id, $expected] = $this->revisionOf($r);
		$body = $this->body($r);
		$note = self::note($body);
		unset($body['note']);
		return $this->respondEntity($this->store()->replace($id, $body, $expected, $this->isDryRun($r), $note));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		[$id, $expected] = $this->revisionOf($r);
		$body = $this->body($r);
		$json = $this->isJsonPatch($r);
		$note = $this->queryString($r, 'note');
		if (!$json && isset($body['note']) && is_string($body['note'])) {
			$note ??= $body['note'];
			unset($body['note']);
		}
		return $this->respondEntity($this->store()->patch($id, $body, $json, $expected, $this->isDryRun($r), $note));
	}

	public function delete(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		[, $expected] = $this->revisionOf($r);
		return $this->store()->delete($id, $expected, $this->isDryRun($r));
	}

	public function revisions(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$res = $this->store()->revisions($this->urlParam($r, 'id'), $p['per_page'], $p['offset'], $this->flag($r, 'include_payload'));
		return $this->respondList($res['items'], $res['total'], $p['page'], $p['per_page']);
	}

	public function dependents(\WP_REST_Request $r): array
	{
		return $this->store()->dependents($this->urlParam($r, 'id'));
	}

	public function getDraft(\WP_REST_Request $r): \WP_REST_Response
	{
		$d = $this->store()->draft($this->urlParam($r, 'id'));
		return $this->respondEntity($d);
	}

	public function putDraft(\WP_REST_Request $r): \WP_REST_Response
	{
		[$id, $expected] = $this->revisionOf($r);
		$body = $this->body($r);
		if (!array_key_exists('payload', $body)) {
			throw TrlException::of('trl_validation_failed', 'Send {"payload": …} — the whole prepared payload.', '/payload', $id, 'required');
		}
		return $this->respondEntity($this->store()->setDraft($id, $body['payload'], $expected, $this->isDryRun($r), self::note($body)));
	}

	public function patchDraft(\WP_REST_Request $r): \WP_REST_Response
	{
		[$id, $expected] = $this->revisionOf($r);
		return $this->respondEntity($this->store()->patchDraft($id, $this->body($r), $this->isJsonPatch($r), $expected, $this->isDryRun($r), $this->queryString($r, 'note')));
	}

	public function deleteDraft(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		[, $expected] = $this->revisionOf($r);
		return $this->respondEntity($this->store()->discardDraft($id, $expected, $this->queryString($r, 'note')));
	}

	public function diff(\WP_REST_Request $r): array
	{
		return $this->store()->diff($this->urlParam($r, 'id'), $this->queryString($r, 'from'), $this->queryString($r, 'to'));
	}

	public function apply(\WP_REST_Request $r): array
	{
		[$id, $expected] = $this->revisionOf($r);
		return $this->store()->apply($id, $expected, $this->body($r), $this->isDryRun($r));
	}

	public function rollback(\WP_REST_Request $r): \WP_REST_Response
	{
		[$id, $expected] = $this->revisionOf($r);
		$body = $this->body($r);
		if (!isset($body['revision']) || !is_int($body['revision']) || $body['revision'] < 1) {
			throw TrlException::of('trl_validation_failed', 'Send {"revision": N} — the revision whose content becomes current.', '/revision', $id, 'required');
		}
		return $this->respondEntity($this->store()->rollback($id, $body['revision'], $expected, $this->isDryRun($r), self::note($body)));
	}

	public function duplicate(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = self::note($body);
		unset($body['note']);
		return $this->created($this->store()->duplicate($this->urlParam($r, 'id'), $body, $this->isDryRun($r), $note), $r);
	}

	public function export(\WP_REST_Request $r): array
	{
		return $this->store()->export($this->urlParam($r, 'id'), $this->flag($r, 'history'));
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Resource id from the URL and the expected revision: If-Match (required by api.require_if_match) — the
	 * store re-checks it under a row lock.
	 *
	 * @return array{0:string, 1:?int}
	 */
	private function revisionOf(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$current = $this->store()->get($id)['revision'];
		$this->requireRevision($r, (int) $current, $id);
		return [$id, $this->ifMatch($r) ?? (int) $current];
	}

	/** 201 + Location for a new resource (200 for a dry run). */
	private function created(array $record, \WP_REST_Request $r): \WP_REST_Response
	{
		if ($this->isDryRun($r)) {
			return $this->respondEntity($record);
		}
		$resp = $this->respondEntity($record, 201);
		$resp->header('Location', self::agentUrl($this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class), '/resources/' . $record['id']));
		return $resp;
	}

	private function isJsonPatch(\WP_REST_Request $r): bool
	{
		return str_contains(strtolower((string) $r->get_header('Content-Type')), 'json-patch');
	}


	private function flag(\WP_REST_Request $r, string $name): bool
	{
		$v = $this->queryParam($r, $name);
		return $v !== null && $v !== '' && $v !== '0' && $v !== 'false';
	}

	private static function note(array $body): ?string
	{
		return isset($body['note']) && is_string($body['note']) && $body['note'] !== '' ? $body['note'] : null;
	}
}
