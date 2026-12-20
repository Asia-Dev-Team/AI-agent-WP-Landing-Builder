<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Routing\Lang\LangGroups;

/**
 * /lang-groups — groups of language versions (shared resources of type lang_group; the same objects are
 * visible in /resources?type=lang_group). The facade checks the integrity of the group: landings of the
 * same project, each landing in one group, unique language-region, one x-default.
 */
final class LangGroupsController extends Controller
{
	private const ID = 'res_[0-9a-z]{26}';

	public function register(): void
	{
		$this->route('/lang-groups', 'GET', [$this, 'list'], [
			'response' => 'lang-group', 'summary' => 'Language groups.',
			'tags' => ['languages'],
			'query' => ['project_id' => 'project', 'landing_id' => 'the group of a landing', 'page' => '', 'per_page' => ''],
		]);
		$this->route('/lang-groups', 'POST', [$this, 'create'], [
			'response' => 'lang-group', 'summary' => 'Create a group {project_id, members: [{landing_id, lang, region?, x_default?}], name?, key?, external_id?}. ?dry_run=1 — check only.',
			'tags' => ['languages'],
			'request' => 'lang-group-input',
		]);
		$this->route('/lang-groups/alternates', 'GET', [$this, 'alternates'], [
			'response' => 'lang-alternates', 'summary' => 'hreflang alternates of a landing as the public page will show them: published indexable members (indexable_only=0 — all published, as the language switcher).',
			'tags' => ['languages'],
			'query' => ['landing_id' => ['type' => 'string', 'required' => true, 'description' => 'landing'], 'indexable_only' => '1 (default) | 0'],
		]);
		$this->route('/lang-groups/by-external/{external_id}', 'GET', [$this, 'byExternal'], ['response' => 'lang-group', 'summary' => 'A group by external_id of the agent.', 'tags' => ['languages'], 'params' => ['external_id' => '[^/]+']]);
		$this->route('/lang-groups/{id}', 'GET', [$this, 'get'], ['response' => 'lang-group', 'summary' => 'One group with the state of its members (published, indexable, in hreflang, URL) and integrity issues.', 'tags' => ['languages'], 'params' => ['id' => self::ID]]);
		$this->route('/lang-groups/{id}', 'PUT', [$this, 'put'], ['response' => 'lang-group', 'summary' => 'Replace a group (If-Match: revision).', 'tags' => ['languages'], 'params' => ['id' => self::ID], 'request' => 'lang-group-input']);
		$this->route('/lang-groups/{id}', 'PATCH', [$this, 'patch'], ['response' => 'lang-group', 'request' => 'lang-group-patch', 'summary' => 'Change a group: JSON Merge Patch or JSON Patch over {name, members, key, external_id, status} (If-Match: revision).', 'tags' => ['languages'], 'params' => ['id' => self::ID]]);
		$this->route('/lang-groups/{id}', 'DELETE', [$this, 'delete'], ['response' => 'deleted', 'summary' => 'Delete a group (?id=<id>, X-Agent-Confirm: <id>). Published pages lose their hreflang links. Optional If-Match: revision.', 'tags' => ['languages'], 'params' => ['id' => self::ID]]);
	}

	private function groups(): LangGroups
	{
		return $this->c->get(LangGroups::class);
	}

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$res = $this->groups()->search($this->queryString($r, 'project_id'), $this->queryString($r, 'landing_id'), $p['per_page'], $p['offset']);
		return $this->respondList(array_map([$this->groups(), 'view'], $res['items']), (int) $res['total'], $p['page'], $p['per_page']);
	}

	public function alternates(\WP_REST_Request $r): array
	{
		$landing = $this->queryString($r, 'landing_id') ?? throw TrlException::of('trl_validation_failed', 'Query parameter landing_id is required.', '/landing_id', null, 'required');
		$all = $this->queryString($r, 'indexable_only');
		$indexableOnly = !($all === '0' || $all === 'false');
		return ['landing_id' => $landing, 'indexable_only' => $indexableOnly, 'alternates' => $this->groups()->alternates($landing, $indexableOnly)];
	}

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$note = is_string($body['note'] ?? null) ? $body['note'] : null;
		unset($body['note']);
		$res = $this->groups()->create($body, $this->isDryRun($r), $note);
		return $this->respondEntity($this->groups()->view($res), $this->isDryRun($r) ? 200 : 201);
	}

	public function get(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->groups()->view($this->groups()->get($this->urlParam($r, 'id'))));
	}

	public function byExternal(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->respondEntity($this->groups()->view($this->groups()->byExternal($this->urlParam($r, 'external_id'))));
	}

	public function put(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$cur = $this->groups()->get($id);
		$this->requireRevision($r, (int) $cur['revision'], $id);
		$body = $this->body($r);
		$note = is_string($body['note'] ?? null) ? $body['note'] : null;
		unset($body['note']);
		return $this->respondEntity($this->groups()->view($this->groups()->replace($id, $body, (int) $cur['revision'], $this->isDryRun($r), $note)));
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$id = $this->urlParam($r, 'id');
		$cur = $this->groups()->get($id);
		$this->requireRevision($r, (int) $cur['revision'], $id);
		$ct = $r->get_content_type();
		$isJsonPatch = is_array($ct) && strtolower((string) ($ct['value'] ?? '')) === 'application/json-patch+json';
		$body = $this->body($r);
		$note = null;
		if (!$isJsonPatch && is_string($body['note'] ?? null)) {
			$note = $body['note'];
			unset($body['note']);
		}
		return $this->respondEntity($this->groups()->view($this->groups()->patch($id, $body, $isJsonPatch, (int) $cur['revision'], $this->isDryRun($r), $note)));
	}

	public function delete(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'id');
		$cur = $this->groups()->get($id);
		$given = $this->ifMatch($r);
		if ($given !== null) {
			$this->requireRevision($r, (int) $cur['revision'], $id);
		}
		$res = $this->groups()->delete($id, $given, $this->isDryRun($r));
		return ['id' => $id, 'title' => $this->groups()->view($cur)['title'], 'deleted' => (bool) ($res['deleted'] ?? !$this->isDryRun($r)), 'warnings' => $res['warnings'] ?? []];
	}
}
