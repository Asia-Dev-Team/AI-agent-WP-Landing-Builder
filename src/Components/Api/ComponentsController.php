<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Api;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Components\ComponentRegistry;
use AsiaDevTeam\LandingBuilder\Components\Icons;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Ops\ComponentService;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeSchema;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Component API: operations over the tree of a
 * landing by stable node ids. Every change is applied to the working copy in memory and saved once
 * (the revision is the landing revision: If-Match, ETag); unrelated nodes are never touched.
 *
 * Change responses: { id, title ("<name> · <id>"), landing_id, revision, node, created, deleted,
 * id_map, warnings }.
 */
final class ComponentsController extends Controller
{
	public const LANDING = 'lnd_[0-7][0-9a-hjkmnp-tv-z]{25}';
	public const NODE = '[a-z][a-z0-9_-]{0,63}';
	public const BATCH_OPS = ['create', 'replace', 'patch', 'move', 'duplicate', 'delete', 'group', 'ungroup'];

	/** JSON Schema keywords whose value is one schema, a map name → schema, a list of schemas. */
	private const SCHEMA_ONE = ['items', 'additionalProperties', 'propertyNames', 'contains', 'not', 'if', 'then', 'else', 'unevaluatedProperties', 'unevaluatedItems', 'contentSchema'];
	private const SCHEMA_MAP = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];
	private const SCHEMA_LIST = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

	public function register(): void
	{
		$base = '/landings/{landing}/components';
		$p = ['landing' => self::LANDING];
		$pn = $p + ['id' => self::NODE];
		$t = ['components'];
		$this->route($base, 'GET', [$this, 'list'], ['response' => 'component-list-item', 'summary' => 'Nodes of the tree in document order; filters type (comma list), role, tag, parent, ancestor, search (id, name, text).', 'tags' => $t, 'params' => $p, 'query' => ['type' => 'heading,text', 'role' => 'question', 'tag' => 'section', 'parent' => 'node id', 'ancestor' => 'node id (whole subtree)', 'search' => 'text', 'page' => '1', 'per_page' => '≤ 100']]);
		$this->route($base, 'POST', [$this, 'create'], ['response' => 'component-change', 'summary' => 'Create a node, a nested subtree, a composite from params, or insert a library component (from_library: copy | linked). If-Match: landing revision.', 'tags' => $t, 'params' => $p, 'request' => 'component-create']);
		$this->route($base . '/batch', 'POST', [$this, 'batch'], ['response' => 'component-batch-result', 'summary' => 'Several component operations of one landing in one request: applied in order and saved once (all or nothing). If-Match: landing revision.', 'tags' => $t, 'params' => $p, 'request' => 'component-batch']);
		$this->route($base . '/group', 'POST', [$this, 'group'], ['response' => 'component-change', 'summary' => 'Wrap sibling nodes into a new container node at the place of the first: {nodes, node?}. If-Match: landing revision.', 'tags' => $t, 'params' => $p, 'request' => 'component-group']);
		$this->route($base . '/{id}', 'GET', [$this, 'get'], ['response' => 'component-node', 'summary' => 'One node with parent, order, depth, path; ?subtree=1 — with the nested subtree.', 'tags' => $t, 'params' => $pn, 'query' => ['subtree' => '1']]);
		$this->route($base . '/{id}', 'PUT', [$this, 'replace'], ['response' => 'component-change', 'summary' => 'Full replacement of the node (children: absent — kept; ids — new order; node objects or composite params — new subtree). If-Match: landing revision.', 'tags' => $t, 'params' => $pn, 'request' => 'node']);
		$this->route($base . '/{id}', 'PATCH', [$this, 'patch'], ['response' => 'component-change', 'request' => 'component-patch', 'summary' => 'Partial change: JSON Patch (Content-Type: application/json-patch+json; paths relative to the node, e.g. /content/text) or JSON Merge Patch of the node (null removes a key). If-Match: landing revision.', 'tags' => $t, 'params' => $pn]);
		$this->route($base . '/{id}', 'DELETE', [$this, 'delete'], ['response' => 'component-deleted', 'summary' => 'Delete the node with its subtree (?id=<id>, X-Agent-Confirm: <id>, If-Match).', 'tags' => $t, 'params' => $pn]);
		$this->route($base . '/{id}/move', 'POST', [$this, 'move'], ['response' => 'component-change', 'summary' => 'Change the parent and/or the order: {parent?, index?}. If-Match: landing revision.', 'tags' => $t, 'params' => $pn, 'request' => 'component-move']);
		$this->route($base . '/{id}/duplicate', 'POST', [$this, 'duplicate'], ['response' => 'component-change', 'summary' => 'Duplicate with the subtree (new ids, unique anchors): {parent?, index?} — by default right after the original. If-Match: landing revision.', 'tags' => $t, 'params' => $pn, 'request' => 'component-move']);
		$this->route($base . '/{id}/copy-to', 'POST', [$this, 'copyTo'], ['response' => 'component-change', 'summary' => 'Copy to another landing of the same project (new ids): {landing, target_revision, parent?, index?, copy_refs?}; optional If-Match — this landing.', 'tags' => $t, 'params' => $pn, 'request' => 'component-transfer']);
		$this->route($base . '/{id}/move-to', 'POST', [$this, 'moveTo'], ['response' => 'component-change', 'summary' => 'Move to another landing of the same project (new ids): {landing, target_revision, parent?, index?, copy_refs?}; If-Match — this landing.', 'tags' => $t, 'params' => $pn, 'request' => 'component-transfer']);
		$this->route($base . '/{id}/ungroup', 'POST', [$this, 'ungroup'], ['response' => 'component-change', 'request' => 'no-body', 'summary' => 'Replace the node by its children. If-Match: landing revision.', 'tags' => $t, 'params' => $pn]);
		$this->route($base . '/{id}/save-to-library', 'POST', [$this, 'saveToLibrary'], ['response' => 'component-library-saved', 'summary' => 'Save the node (with "nodes" — a group of siblings) as a "component" resource of the project; replace_with_instance — a linked instance takes its place. If-Match: landing revision.', 'tags' => $t, 'params' => $pn, 'request' => 'component-library-save']);
		$this->route('/registry/components', 'GET', [$this, 'registry'], ['response' => 'component-registry', 'summary' => 'Component types (base, composite): tags, children rules, content/props/params schemas, roles, behavior, accessibility, examples; node visibility (hidden, bp, validity, initial, when); ?project= — the project library too.', 'tags' => ['describe'], 'query' => ['project' => 'prj_…', 'category' => 'base|composite']]);
	}

	private function svc(): ComponentService
	{
		return $this->c->get(ComponentService::class);
	}

	private static function note(array $body): ?string
	{
		return is_string($body['note'] ?? null) && $body['note'] !== '' ? mb_substr($body['note'], 0, 2000) : null;
	}

	/** Landing for a change: loaded, revision checked against If-Match. */
	private function landingForWrite(\WP_REST_Request $r): array
	{
		$id = $this->urlParam($r, 'landing');
		$landing = $this->svc()->landing($id);
		$this->requireRevision($r, (int) $landing['revision'], $id);
		return $landing;
	}

	public static function title(?array $node, string $id): string
	{
		$name = is_array($node) ? (string) ($node['name'] ?? '') : '';
		if ($name === '' && is_array($node)) {
			$name = (string) ($node['type'] ?? '');
		}
		return ($name !== '' ? $name : 'node') . ' · ' . $id;
	}

	private function changed(array $saved, array $r, bool $dryRun, int $status = 200, array $extra = []): \WP_REST_Response
	{
		$doc = is_array($saved['document'] ?? null) ? $saved['document'] : $r['doc'];
		$id = (string) $r['id'];
		$node = is_array($doc['tree']['nodes'][$id] ?? null) ? $this->svc()->ops->present($doc, $id) : null;
		$body = [
			'id' => $id,
			'title' => self::title($node, $id),
			'landing_id' => (string) $saved['id'],
			'revision' => (int) $saved['revision'],
			'node' => $node,
			'created' => array_values($r['created'] ?? []),
			'deleted' => array_values($r['deleted'] ?? []),
			'id_map' => (object) ($r['id_map'] ?? []),
			'warnings' => array_values($r['warnings'] ?? []),
		] + $extra;
		if ($dryRun) {
			$body['dry_run'] = true;
		}
		return $this->respond($body, $status, ['ETag' => '"' . (int) $saved['revision'] . '"']);
	}

	// ---------------------------------------------------------------- reading

	public function list(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->svc()->landing($this->urlParam($r, 'landing'));
		$filters = [];
		foreach (['type', 'role', 'tag', 'parent', 'ancestor', 'search'] as $k) {
			$v = $this->queryString($r, $k);
			if ($v !== null) {
				$filters[$k] = $v;
			}
		}
		$items = $this->svc()->ops->list($landing['document'], $filters);
		$p = $this->paging($r);
		$resp = $this->respondList(array_slice($items, $p['offset'], $p['per_page']), count($items), $p['page'], $p['per_page']);
		$resp->header('ETag', '"' . (int) $landing['revision'] . '"');
		return $resp;
	}

	public function get(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->svc()->landing($this->urlParam($r, 'landing'));
		$id = $this->urlParam($r, 'id');
		$sub = $this->queryString($r, 'subtree');
		$node = $this->svc()->ops->present($landing['document'], $id, $sub !== null && $sub !== '0' && $sub !== 'false');
		$node['title'] = self::title($node, $id);
		$node['landing_id'] = (string) $landing['id'];
		$node['revision'] = (int) $landing['revision'];
		return $this->respond($node, 200, ['ETag' => '"' . (int) $landing['revision'] . '"']);
	}

	public function registry(\WP_REST_Request $r): array
	{
		$category = $this->queryString($r, 'category');
		$kit = $this->c->get(Kit::class);
		$out = [
			'types' => array_map(self::typeJson(...), $this->c->get(ComponentRegistry::class)->describeAll(in_array($category, ['base', 'composite'], true) ? $category : null)),
			'icons' => Icons::names(),
			'embed_providers' => $kit->embed->providers(),
			'link_protocols' => $kit->urls->protocols(),
			'behaviors' => ['accordion', 'tabs', 'slider', 'modal', 'nav', 'sticky', 'copy', 'embed'],
			'visibility' => [
				'hidden' => 'true — the node is not rendered at all',
				'bp' => '{"base": false, "md": true} — hidden / shown per breakpoint (CSS of the style module)',
				'validity' => '{from, to, tz, on_expire: hide|keep|fallback, fallback} — validity window (resolver)',
				'initial' => 'visible (default) | hidden — state in the server HTML, also without JavaScript (hidden attribute)',
				'when' => 'list of conditions, all must hold to show the node; decided in the browser before the first paint (assets/js/visibility.js in <head>): {"consent": granted|denied|pending|saved|not_saved, "category"?: "analytics"} | {"var": "<name>", "op": eq|ne|exists|absent, "value"?}',
				'actions' => 'show / hide / toggle (target: node id, persist) and set_var (var: {name, value}, persist) — GET /registry/actions; a state remembered by persist wins over "when"',
				'condition_schema' => TreeSchema::condition(),
			],
		];
		$project = $this->queryString($r, 'project');
		if ($project !== null) {
			$out['custom'] = [];
			foreach ($this->svc()->resources()->listByProject($project, 'component') as $res) {
				$payload = is_array($res['payload'] ?? null) ? $res['payload'] : [];
				$root = is_string($payload['root'] ?? null) ? $payload['root'] : null;
				$out['custom'][] = [
					'id' => (string) $res['id'],
					'key' => $res['key'] ?? null,
					'title' => (string) ($payload['title'] ?? $res['key'] ?? $res['id']),
					'description' => (string) ($payload['description'] ?? ''),
					'revision' => (int) ($res['revision'] ?? 1),
					'root_type' => $root !== null ? ($payload['nodes'][$root]['type'] ?? null) : null,
					'nodes' => is_array($payload['nodes'] ?? null) ? count($payload['nodes']) : 0,
					'params' => is_array($payload['params'] ?? null) && $payload['params'] !== [] ? $payload['params'] : (object) [],
					'status' => $res['status'] ?? null,
				];
			}
		}
		return $out;
	}

	/** A type description for JSON: empty schemas and maps (properties, roles) are objects {}, not []. */
	private static function typeJson(array $d): array
	{
		foreach (['content', 'props', 'params'] as $k) {
			if (array_key_exists($k, $d)) {
				$d[$k] = self::schemaJson($d[$k]);
			}
		}
		if (is_array($d['roles'] ?? null)) {
			$roles = array_map(static fn (mixed $r): mixed => $r === [] ? new \stdClass() : $r, $d['roles']);
			$d['roles'] = $roles === [] ? new \stdClass() : $roles;
		}
		return $d;
	}

	private static function schemaJson(mixed $s): mixed
	{
		if (!is_array($s)) {
			return $s;
		}
		if ($s === []) {
			return new \stdClass();
		}
		if (array_is_list($s)) {
			return $s;
		}
		foreach ($s as $k => $v) {
			if (in_array($k, self::SCHEMA_ONE, true)) {
				$s[$k] = self::schemaJson($v);
			} elseif (in_array($k, self::SCHEMA_MAP, true) && is_array($v)) {
				$map = array_map(self::schemaJson(...), $v);
				$s[$k] = $map === [] || array_is_list($map) ? (object) $map : $map;
			} elseif (in_array($k, self::SCHEMA_LIST, true) && is_array($v) && array_is_list($v)) {
				$s[$k] = array_map(self::schemaJson(...), $v);
			}
		}
		return $s;
	}

	// ---------------------------------------------------------------- changes

	public function create(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$body = $this->body($r);
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply(
			$landing,
			fn (array $doc, array $l): array => $this->createOp($doc, $l, $body, ''),
			isset($body['from_library']) ? 'component.insert' : 'component.create',
			static fn (array $x): string => 'Created component ' . $x['id'] . (count($x['created']) > 1 ? ' (' . count($x['created']) . ' nodes)' : ''),
			$dry,
			self::note($body),
		);
		return $this->changed($res['landing'], $res['result'], $dry, 201);
	}

	/** Create or insert from the library inside a document (shared with the batch). */
	private function createOp(array $doc, array $landing, array $args, string $path): array
	{
		$lib = $args['from_library'] ?? null;
		if (!is_array($lib)) {
			return $this->svc()->ops->create($doc, $args, $path);
		}
		$mode = $lib['mode'] ?? 'copy';
		if (!in_array($mode, ['copy', 'linked'], true)) {
			throw TrlException::of('trl_validation_failed', 'from_library.mode is "copy" or "linked".', $path . '/from_library/mode', null, 'enum', ['copy', 'linked']);
		}
		$rev = is_int($lib['revision'] ?? null) ? $lib['revision'] : null;
		$resource = $this->svc()->libraryResource($landing, $lib['ref'] ?? null, $rev, $path . '/from_library');
		$a = $lib;
		unset($a['ref'], $a['mode'], $a['revision']);
		$a['parent'] = $args['parent'] ?? ($doc['tree']['root'] ?? null);
		$a['index'] = $args['index'] ?? null;
		if ($mode === 'linked' && $rev !== null) {
			$a['pin_revision'] = $rev;
		}
		return $mode === 'copy'
			? $this->svc()->ops->insertCopy($doc, $resource, $a, $path . '/from_library')
			: $this->svc()->ops->insertLinked($doc, $resource, $a, $path . '/from_library');
	}

	public function replace(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$note = self::note($body);
		unset($body['note']);
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->replace($doc, $id, $body), 'component.replace', "Replaced component {$id}", $dry, $note);
		return $this->changed($res['landing'], $res['result'], $dry);
	}

	public function patch(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$id = $this->urlParam($r, 'id');
		$json = str_contains(strtolower((string) $r->get_header('Content-Type')), 'json-patch');
		$body = $this->body($r);
		$note = null;
		if (!$json) {
			$note = self::note($body);
			unset($body['note']);
		} elseif (!array_is_list($body)) {
			throw TrlException::of('trl_patch_failed', 'A JSON Patch is an array of operations.', '', $id, 'invalid_patch');
		}
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->patch($doc, $id, $body, $json), 'component.update', "Changed component {$id}", $dry, $note);
		return $this->changed($res['landing'], $res['result'], $dry);
	}

	public function delete(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$id = $this->urlParam($r, 'id');
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->delete($doc, $id), 'component.delete', "Deleted component {$id}", $dry, null);
		$saved = $res['landing'];
		$out = ['id' => $id, 'title' => 'deleted · ' . $id, 'landing_id' => (string) $saved['id'], 'revision' => (int) $saved['revision'], 'deleted' => $res['result']['deleted']];
		if ($dry) {
			$out['dry_run'] = true;
		}
		return $this->respond($out, 200, ['ETag' => '"' . (int) $saved['revision'] . '"']);
	}

	public function move(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->move($doc, $id, $body['parent'] ?? null, $body['index'] ?? null), 'component.move', "Moved component {$id}", $dry, self::note($body));
		return $this->changed($res['landing'], $res['result'], $dry);
	}

	public function duplicate(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->duplicate($doc, $id, $body['parent'] ?? null, $body['index'] ?? null), 'component.duplicate', static fn (array $x): string => "Duplicated component {$id} as {$x['id']}", $dry, self::note($body));
		return $this->changed($res['landing'], $res['result'], $dry, 201);
	}

	public function copyTo(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->transfer($r, false);
	}

	public function moveTo(\WP_REST_Request $r): \WP_REST_Response
	{
		return $this->transfer($r, true);
	}

	private function transfer(\WP_REST_Request $r, bool $move): \WP_REST_Response
	{
		$sourceId = $this->urlParam($r, 'landing');
		$source = $this->svc()->landing($sourceId);
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		if ($move || $this->ifMatch($r) !== null) {
			$this->requireRevision($r, (int) $source['revision'], $sourceId);
		}
		$targetId = $body['landing'] ?? null;
		if (!is_string($targetId) || preg_match('/^' . self::LANDING . '$/D', $targetId) !== 1) {
			throw TrlException::of('trl_validation_failed', '"landing" — id of the target landing (lnd_…).', '/landing', null, 'required');
		}
		$target = $this->svc()->landing($targetId);
		$given = $body['target_revision'] ?? null;
		if ($given === null && $this->c->get(Defaults::class)->get('api.require_if_match')) {
			throw new TrlException('trl_precondition_required', 'Send target_revision — the current revision of the target landing.', [Errors::item('trl_precondition_required', null, '/target_revision', $targetId, 'target_revision_missing', [(int) $target['revision']])], null, ['current_revision' => (int) $target['revision']]);
		}
		if ($given !== null && (!is_int($given) || $given !== (int) $target['revision'])) {
			throw new TrlException('trl_revision_conflict', '', [Errors::item('trl_revision_conflict', null, '/target_revision', $targetId, 'stale_revision', [(int) $target['revision']])], null, ['current_revision' => (int) $target['revision']]);
		}
		$dry = $this->isDryRun($r);
		$res = $this->svc()->transfer($source, $id, $target, $body, $move, $dry, self::note($body));
		return $this->changed($res['target'], $res['result'], $dry, 201, [
			'source' => ['landing_id' => (string) $res['source']['id'], 'revision' => (int) $res['source']['revision'], 'node' => $id, 'moved' => $move],
		]);
	}

	public function group(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$body = $this->body($r);
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->group($doc, $body['nodes'] ?? null, $body['node'] ?? null), 'component.group', static fn (array $x): string => "Grouped components into {$x['id']}", $dry, self::note($body));
		return $this->changed($res['landing'], $res['result'], $dry, 201);
	}

	public function ungroup(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$dry = $this->isDryRun($r);
		$res = $this->svc()->apply($landing, fn (array $doc): array => $this->svc()->ops->ungroup($doc, $id), 'component.ungroup', "Ungrouped component {$id}", $dry, self::note($body));
		return $this->changed($res['landing'], $res['result'], $dry);
	}

	public function saveToLibrary(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->svc()->landing($this->urlParam($r, 'landing'));
		$id = $this->urlParam($r, 'id');
		$body = $this->body($r);
		$replace = ($body['replace_with_instance'] ?? false) === true;
		if ($replace) {
			$this->requireRevision($r, (int) $landing['revision'], (string) $landing['id']);
		}
		$ids = [$id];
		foreach ((array) ($body['nodes'] ?? []) as $extra) {
			if (is_string($extra) && $extra !== $id) {
				$ids[] = $extra;
			}
		}
		$dry = $this->isDryRun($r);
		$note = self::note($body);
		$svc = $this->svc();
		$out = Tx::run(static function () use ($svc, $landing, $ids, $body, $replace, $dry, $note): array {
			$payload = $svc->ops->payload($landing['document'], $ids, $body, (string) $landing['id']);
			$resource = $svc->createResource($landing, $payload, $body, $dry, $note);
			if (!$replace) {
				return ['resource' => $resource, 'saved' => null, 'result' => null];
			}
			$x = $svc->ops->replaceWithInstance($landing['document'], $payload['source']['nodes'], $resource);
			$saved = $svc->save($landing, $x['doc'], 'component.to_library', 'Replaced ' . implode(', ', $ids) . " with a linked instance of {$resource['id']}", $dry, $note);
			return ['resource' => $resource, 'saved' => $saved, 'result' => $x];
		});
		$resource = $out['resource'];
		$resp = [
			'id' => (string) $resource['id'],
			'title' => (string) ($resource['payload']['title'] ?? 'component') . ' · ' . $resource['id'],
			'resource' => $resource,
		];
		$headers = [];
		if ($out['saved'] !== null) {
			$resp['landing_id'] = (string) $out['saved']['id'];
			$resp['revision'] = (int) $out['saved']['revision'];
			$resp['instance'] = $out['result']['id'];
			$resp['deleted'] = $out['result']['deleted'];
			$headers['ETag'] = '"' . (int) $out['saved']['revision'] . '"';
		}
		if ($dry) {
			$resp['dry_run'] = true;
		}
		return $this->respond($resp, 201, $headers);
	}

	// ---------------------------------------------------------------- batch

	public function batch(\WP_REST_Request $r): \WP_REST_Response
	{
		$landing = $this->landingForWrite($r);
		$body = $this->body($r);
		$ops = $body['operations'] ?? null;
		if (!is_array($ops) || $ops === [] || !array_is_list($ops)) {
			throw TrlException::of('trl_validation_failed', 'operations — a non-empty list.', '/operations', null, 'required');
		}
		$max = (int) $this->c->get(Defaults::class)->get('api.batch_max_operations');
		if (count($ops) > $max) {
			throw TrlException::of('trl_payload_too_large', "Too many operations (max {$max}).", '/operations', null, 'too_many_operations', [$max]);
		}
		$doc = $landing['document'];
		$results = [];
		foreach ($ops as $i => $op) {
			$path = '/operations/' . $i;
			try {
				$x = $this->batchOp($doc, $landing, is_array($op) ? $op : [], $path);
			} catch (TrlException $e) {
				$items = array_map(static function (array $it) use ($path): array {
					$p = $it['path'] ?? null;
					$it['path'] = is_string($p) && str_starts_with($p, $path) ? $p : $path . (is_string($p) ? $p : '');
					return $it;
				}, $e->errors !== [] ? $e->errors : [Errors::item($e->errorCode, $e->getMessage())]);
				throw new TrlException($e->errorCode, "Operation {$i} failed, nothing was applied: " . $e->getMessage(), $items, $e->httpStatus, $e->extra + ['operation' => $i]);
			}
			$doc = $x['doc'];
			$results[] = ['index' => $i, 'op' => $op['op'] ?? null, 'id' => $x['id'], 'created' => $x['created'], 'deleted' => $x['deleted'], 'id_map' => (object) $x['id_map'], 'warnings' => $x['warnings']];
		}
		$dry = $this->isDryRun($r);
		$summary = count($ops) . ' component operation(s): ' . implode(', ', array_map(static fn (array $x): string => (string) $x['op'] . ' ' . $x['id'], $results));
		$saved = $this->svc()->save($landing, $doc, 'component.batch', $summary, $dry, self::note($body));
		$out = [
			'id' => (string) $saved['id'],
			'title' => (string) ($saved['name'] ?? '') . ' · ' . $saved['id'],
			'landing_id' => (string) $saved['id'],
			'revision' => (int) $saved['revision'],
			'results' => $results,
		];
		if ($dry) {
			$out['dry_run'] = true;
		}
		return $this->respond($out, 200, ['ETag' => '"' . (int) $saved['revision'] . '"']);
	}

	private function batchOp(array $doc, array $landing, array $op, string $path): array
	{
		$ops = $this->svc()->ops;
		$id = is_string($op['id'] ?? null) ? $op['id'] : '';
		$need = static function () use ($id, $path): void {
			if ($id === '') {
				throw TrlException::of('trl_validation_failed', 'id (node id) is required for this operation.', $path . '/id', null, 'required');
			}
		};
		switch ($op['op'] ?? null) {
			case 'create':
				return $this->createOp($doc, $landing, $op, $path);
			case 'replace':
				$need();
				return $ops->replace($doc, $id, is_array($op['node'] ?? null) ? $op['node'] : [], $path . '/node');
			case 'patch':
				$need();
				if (is_array($op['patch'] ?? null)) {
					return $ops->patch($doc, $id, $op['patch'], true, $path . '/patch');
				}
				return $ops->patch($doc, $id, is_array($op['merge'] ?? null) ? $op['merge'] : [], false, $path . '/merge');
			case 'move':
				$need();
				return $ops->move($doc, $id, $op['parent'] ?? null, $op['index'] ?? null, $path);
			case 'duplicate':
				$need();
				return $ops->duplicate($doc, $id, $op['parent'] ?? null, $op['index'] ?? null, $path);
			case 'delete':
				$need();
				if (($op['confirm'] ?? null) !== $id) {
					throw TrlException::of('trl_confirm_required', 'A deletion inside a batch needs "confirm" equal to the node id.', $path . '/confirm', $id, 'confirm_mismatch', [$id]);
				}
				return $ops->delete($doc, $id, $path);
			case 'group':
				return $ops->group($doc, $op['nodes'] ?? null, $op['node'] ?? null, $path);
			case 'ungroup':
				$need();
				return $ops->ungroup($doc, $id, $path);
		}
		throw TrlException::of('trl_validation_failed', 'Unknown operation.', $path . '/op', null, 'unknown_op', self::BATCH_OPS);
	}
}
