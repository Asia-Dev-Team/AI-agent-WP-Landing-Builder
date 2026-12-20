<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Describe\OpenApi;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Describe\DescribeModule;
use AsiaDevTeam\LandingBuilder\Describe\Examples;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * OpenAPI 3.1 document of the installed module, generated on every request from the live
 * registries — so it always matches the installed version and set of modules:
 * - paths — the core route registry Api\Routes (filled by Controller::route() of every module): template,
 *   methods, URL parameter patterns, summary, description, tags, request/response schema names, query
 *   parameters, and the route flags batch / dry_run / confirm / idempotent (as x-trl-* extensions and as the
 *   common parameters an operation accepts); request bodies carry the checked examples of Examples;
 * - components.schemas — every JSON Schema of SchemaRegistry (SchemaExport: document-local references);
 * - common parameters (dry_run, If-Match, Idempotency-Key, X-Agent-Confirm + ?id=, X-TRL-Actor, page,
 *   per_page), headers (ETag, Location, X-WP-Total, X-WP-TotalPages, X-TRL-Dry-Run, Retry-After), the error
 *   response (schema "error"), security of the agent door, and the error catalog (x-trl-errors, as GET /registry/errors).
 *
 * Route meta "query": name => hint. A string hint is the parameter description (its schema is a string);
 * an array hint is the JSON Schema of the parameter. A GET route is a paginated list when its query declares
 * page or per_page (its response schema is then the schema of an item). If-Match is offered where the
 * summary of the route asks for it. A request schema may list its content types in "x-trl-content-types"
 * (uploads: multipart/form-data, a raw file); otherwise JSON. Operations without a response schema, writes
 * without a request schema and other gaps of the registry are listed in x-trl-route-problems.
 */
final class Builder
{
	public const OPENAPI_VERSION = '3.1.0';

	public const DIALECT = 'https://json-schema.org/draft/2020-12/schema';

	/** Methods of the document, in the order of an OpenAPI path item. */
	public const METHODS = ['GET', 'PUT', 'POST', 'DELETE', 'PATCH'];

	/** Defaults key: the address of the API as the agent reaches it (the agent door); empty — this site's REST address. */
	public const BASE_URL_KEY = Controller::AGENT_BASE_URL_KEY;

	private const LIST_HINTS = ['page', 'per_page'];

	/** @var list<string> problems of the route registry found while building */
	private array $problems = [];

	/** @var array<string, array> common parameters of this build */
	private array $common = [];

	public function __construct(
		private readonly Routes $routes,
		private readonly SchemaRegistry $schemas,
		private readonly Defaults $defaults,
		private readonly ?Examples $examples = null,
	) {
	}

	/** The address of the API for the agent: describe.agent_base_url, or this site's REST address when it is empty. */
	public static function baseUrl(Defaults $defaults): string
	{
		return Controller::agentUrl($defaults);
	}

	/** The OpenAPI document. */
	public function build(): array
	{
		$this->problems = [];
		$this->common = $this->commonParameters();
		$examples = $this->examplesByRoute();
		$paths = [];
		$usedTags = [];
		foreach ($this->operations() as $op) {
			$paths[$op['path']][strtolower($op['method'])] = $this->operation($op, $examples[$op['method'] . ' ' . $op['template']] ?? []);
			foreach ($op['tags'] as $t) {
				$usedTags[$t] = true;
			}
		}
		$paths = $this->orderPaths($paths);

		$export = SchemaExport::forRegistry($this->schemas);
		$schemas = [];
		foreach ($this->schemas->names() as $name) {
			$schemas[$name] = $export->export($name, $this->schemas->get($name));
		}
		$components = [
			'schemas' => $schemas === [] ? new \stdClass() : $schemas,
			'parameters' => $this->common,
			'headers' => self::commonHeaders(),
			'responses' => $this->commonResponses(),
			'securitySchemes' => self::securitySchemes(),
		];

		$tags = [];
		foreach (array_keys($usedTags) as $t) {
			$tags[] = ['name' => (string) $t, 'description' => 'Routes of the group "' . $t . '".'];
		}
		usort($tags, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

		$base = self::baseUrl($this->defaults);
		$servers = [['url' => $base, 'description' => 'The API as the agent reaches it (the agent door).']];
		$local = rtrim((string) rest_url(Controller::NS), '/');
		if ($local !== $base) {
			$servers[] = ['url' => $local, 'description' => 'This site\'s own REST address (not reachable by the agent directly).'];
		}

		$doc = [
			'openapi' => self::OPENAPI_VERSION,
			'jsonSchemaDialect' => self::DIALECT,
			'info' => $this->info(),
			'servers' => $servers,
			'security' => [
				['applicationPassword' => [], 'agentDoorHeader' => []],
			],
			'tags' => $tags,
			'paths' => $paths === [] ? new \stdClass() : $paths,
			'components' => $components,
			'x-trl-errors' => DescribeModule::errorCatalog(),
		];
		$unresolved = $export->missing();
		if ($unresolved !== []) {
			$doc['x-trl-unresolved-refs'] = $unresolved;
		}
		if ($this->problems !== []) {
			$doc['x-trl-route-problems'] = $this->problems;
		}
		return $doc;
	}

	// ---------------------------------------------------------------- operations

	/**
	 * Operations of the route registry, one per (template, method); a repeated (template, method) is a
	 * problem (WordPress and POST /batch serve the first one) and is skipped, as is the same path written
	 * with other parameter names (OpenAPI 3.1 §4.8.8: such paths are identical).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function operations(): array
	{
		$out = [];
		$seen = [];
		$templates = [];
		$ids = [];
		foreach ($this->routes->all() as $r) {
			$template = (string) $r['template'];
			$key = self::templateKey($template);
			if (isset($templates[$key]) && $templates[$key] !== $template) {
				$this->problems[] = "Path {$template} is the same as {$templates[$key]} with other parameter names: only the first one is described.";
				continue;
			}
			$templates[$key] = $template;
			foreach ((array) $r['methods'] as $method) {
				$method = strtoupper((string) $method);
				if (!in_array($method, self::METHODS, true)) {
					continue;
				}
				if (isset($seen[$method . ' ' . $key])) {
					$this->problems[] = "Duplicate operation {$method} {$template}: only the first one is served.";
					continue;
				}
				$seen[$method . ' ' . $key] = true;
				$query = self::queryParams((array) ($r['query'] ?? []));
				$opId = self::operationId($method, $template);
				$n = 2;
				$baseId = $opId;
				while (isset($ids[$opId])) {
					$opId = $baseId . '_' . $n++;
				}
				$ids[$opId] = true;
				$tags = array_values(array_filter(array_map('strval', (array) ($r['tags'] ?? [])), static fn (string $t): bool => $t !== ''));
				$op = [
					'method' => $method,
					'path' => $template === '' ? '/' : $template,
					'template' => $template,
					'operation_id' => $opId,
					'summary' => (string) ($r['summary'] ?? ''),
					'description' => (string) ($r['description'] ?? ''),
					'tags' => $tags === [] ? ['other'] : $tags,
					'params' => (array) ($r['params'] ?? []),
					'query' => $query,
					'request' => is_string($r['request'] ?? null) && $r['request'] !== '' ? $r['request'] : null,
					'response' => is_string($r['response'] ?? null) && $r['response'] !== '' ? $r['response'] : null,
					// a GET with page / per_page answers a list, unless the route says otherwise (meta list: false)
					'list' => $method === 'GET' && ($r['list'] ?? (array_intersect(array_keys($query), self::LIST_HINTS) !== [])) === true,
					'batch' => (bool) ($r['batch'] ?? true),
					'dry_run' => (bool) ($r['dry_run'] ?? false),
					'confirm' => $method === 'DELETE' ? ($r['confirm'] ?? 'id') : false,
					'idempotent' => (bool) ($r['idempotent'] ?? true),
				];
				if ($op['response'] === null) {
					$this->problems[] = "{$method} {$template}: no response schema (route meta \"response\").";
				}
				if ($op['request'] === null && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
					$this->problems[] = "{$method} {$template}: no request schema (route meta \"request\").";
				}
				$out[] = $op;
			}
		}
		return $out;
	}

	/** Paths compare equal regardless of the names of their template parameters (OpenAPI 3.1 §4.8.8). */
	private static function templateKey(string $template): string
	{
		return (string) preg_replace('/\{[^}]*\}/', '{}', $template);
	}

	/** @return array<string, string|array> name => hint */
	private static function queryParams(array $query): array
	{
		$out = [];
		foreach ($query as $k => $v) {
			if (is_int($k) && is_string($v)) {
				$out[$v] = '';
			} elseif (is_string($k) && $k !== '') {
				$out[$k] = is_array($v) ? $v : (is_scalar($v) ? (string) $v : '');
			}
		}
		return $out;
	}

	public static function operationId(string $method, string $template): string
	{
		$slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(str_replace(['{', '}'], '', $template))), '_');
		return strtolower($method) . '_' . ($slug === '' ? 'root' : $slug);
	}

	/** Does the summary ask for If-Match (the revision of the changed entity)? */
	private static function wantsIfMatch(array $op): bool
	{
		return $op['method'] !== 'GET' && str_contains($op['summary'] . ' ' . $op['description'], 'If-Match');
	}

	/**
	 * @param array<string, mixed> $op
	 * @param list<array> $examples checked examples of this route
	 */
	private function operation(array $op, array $examples): array
	{
		$method = $op['method'];
		$write = $method !== 'GET';
		$o = [
			'operationId' => $op['operation_id'],
			'summary' => $op['summary'] !== '' ? $op['summary'] : $method . ' ' . $op['path'],
			'tags' => $op['tags'],
		];
		$notes = [];
		if ($op['description'] !== '') {
			$notes[] = $op['description'];
		}
		if ($write) {
			$notes[] = $op['dry_run']
				? '`?dry_run=1` — full check and the computed result, nothing is saved (response header X-TRL-Dry-Run: 1).'
				: 'No dry run: it changes files or WordPress objects (`?dry_run=1` answers 400, reason dry_run_unsupported).';
			$notes[] = $op['batch'] ? 'Can be an operation of POST /batch.' : 'Not available inside POST /batch — send it as a separate request.';
			if (!$op['idempotent']) {
				$notes[] = 'Idempotency-Key is not applied: every request makes a new object.';
			}
		}
		if ($method === 'DELETE') {
			$confirm = $op['confirm'];
			$notes[] = $confirm === false
				? 'The agent gate still requires `?id=<value>` and `X-Agent-Confirm: <value>`.'
				: 'Confirmation: `?id=<' . $confirm . '>` and header `X-Agent-Confirm: <' . $confirm . '>` (the agent gate compares the header with ?id=, the module — with the path parameter {' . $confirm . '}).';
		}
		if ($notes !== []) {
			$o['description'] = implode("\n\n", $notes);
		}
		$o['parameters'] = $this->parameters($op);
		if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
			$o['requestBody'] = $this->requestBody($op, $examples);
		}
		$o['responses'] = $this->responses($op);
		if ($write) {
			$o['x-trl-batch'] = $op['batch'];
			$o['x-trl-dry-run'] = $op['dry_run'];
		}
		if ($method === 'DELETE') {
			$o['x-trl-confirm'] = $op['confirm'];
		}
		if ($op['list']) {
			$o['x-trl-list'] = true;
		}
		return $o;
	}

	/** @param array<string, mixed> $op */
	private function parameters(array $op): array
	{
		$params = [];
		$names = [];
		preg_match_all('/\{([^}]+)\}/', $op['template'], $m);
		foreach ($m[1] as $name) {
			$pattern = is_string($op['params'][$name] ?? null) ? $op['params'][$name] : '[^/]+';
			$params[] = [
				'name' => $name,
				'in' => 'path',
				'required' => true,
				'description' => self::pathParamDescription($name),
				'schema' => ['type' => 'string', 'pattern' => '^(?:' . $pattern . ')$'],
			];
			$names['path:' . $name] = true;
		}
		$method = $op['method'];
		foreach ($op['query'] as $name => $hint) {
			if (($op['list'] && in_array($name, self::LIST_HINTS, true)) || isset($names['query:' . $name])) {
				continue;
			}
			$p = ['name' => $name, 'in' => 'query', 'required' => false];
			if (is_array($hint) && ($hint['required'] ?? null) === true) {
				// a parameter without which the route answers 422: {"type": …, "description": …, "required": true}
				$p['required'] = true;
				unset($hint['required']);
			}
			if (is_array($hint)) {
				$p['schema'] = $hint === [] ? new \stdClass() : $hint;
				if (is_string($hint['description'] ?? null)) {
					$p['description'] = $hint['description'];
				}
			} else {
				if ($hint !== '') {
					$p['description'] = $hint;
				}
				$p['schema'] = ['type' => 'string'];
			}
			$params[] = $p;
			$names['query:' . $name] = true;
		}
		$refs = [];
		if ($op['list']) {
			$refs[] = 'page';
			$refs[] = 'per_page';
		}
		if ($method !== 'GET') {
			if ($op['dry_run']) {
				$refs[] = 'dry_run';
			}
			if (self::wantsIfMatch($op)) {
				$refs[] = 'If-Match';
				$refs[] = 'if_match';
			}
			if ($op['idempotent']) {
				$refs[] = 'Idempotency-Key';
			}
			$refs[] = 'X-TRL-Actor';
		}
		if ($method === 'DELETE') {
			$refs[] = 'X-Agent-Confirm';
			$refs[] = 'confirm_id';
		}
		foreach ($refs as $ref) {
			$p = $this->common[$ref];
			$key = $p['in'] . ':' . $p['name'];
			if (isset($names[$key])) {
				continue; // the route describes it itself
			}
			$params[] = ['$ref' => '#/components/parameters/' . $ref];
			$names[$key] = true;
		}
		return $params;
	}

	private static function pathParamDescription(string $name): string
	{
		return match ($name) {
			'id' => 'ID of the entity.',
			'external_id' => 'External ID of the agent (exact, URL-encoded).',
			'landing', 'landing_id' => 'ID of the landing.',
			'attachment' => 'ID of the attachment.',
			'name' => 'Name.',
			'n' => 'Number of the part, from 1.',
			default => 'Path parameter "' . $name . '".',
		};
	}

	/**
	 * @param array<string, mixed> $op
	 * @param list<array> $examples
	 */
	private function requestBody(array $op, array $examples): array
	{
		$method = $op['method'];
		$name = $op['request'];
		$schema = $name !== null ? $this->schemaRef($name) : ['type' => 'object'];
		$types = ['application/json'];
		$def = $name !== null && $this->schemas->has($name) ? $this->schemas->get($name) : [];
		if (is_array($def['x-trl-content-types'] ?? null)) {
			$types = array_values(array_filter($def['x-trl-content-types'], 'is_string'));
		}
		$content = [];
		foreach ($types as $t) {
			$content[$t] = ['schema' => str_starts_with($t, 'application/json') || str_ends_with($t, '+json') ? $schema : self::nonJsonSchema($t)];
		}
		if ($method === 'PATCH') {
			// JSON Merge Patch always; JSON Patch where the request schema accepts an array (or there is none)
			$content['application/merge-patch+json'] = ['schema' => $schema];
			$type = (array) ($def['type'] ?? ['object', 'array']);
			if ($name === null || in_array('array', $type, true)) {
				$content['application/json-patch+json'] = ['schema' => $this->schemas->has('json-patch') ? $this->schemaRef('json-patch') : ['type' => 'array', 'items' => ['type' => 'object']]];
			}
		}
		foreach ($examples as $ex) {
			$ct = is_string($ex['content_type'] ?? null) ? $ex['content_type'] : 'application/json';
			if (isset($content[$ct])) {
				$content[$ct]['examples'][(string) $ex['id']] = ['summary' => (string) $ex['title'], 'description' => (string) $ex['description'], 'value' => $ex['value']];
			}
		}
		return ['required' => $name !== null && $name !== 'no-body', 'content' => $content];
	}

	private static function nonJsonSchema(string $type): array
	{
		return $type === 'multipart/form-data'
			? ['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'contentMediaType' => 'application/octet-stream', 'description' => 'The file.']], 'additionalProperties' => ['type' => 'string'], 'description' => 'The file in the field "file"; other fields as in the JSON form.']
			: ['type' => 'string', 'contentMediaType' => $type, 'description' => 'The file as the raw body (Content-Disposition: attachment; filename="…"); other fields in the query string.'];
	}

	/** Reference to a component schema; a name that is not registered is reported as a problem. */
	private function schemaRef(string $name): array
	{
		if (!$this->schemas->has($name)) {
			$this->problems[] = "Schema \"{$name}\" is not registered.";
			return ['description' => "Schema \"{$name}\" is not installed.", 'x-trl-unresolved-ref' => SchemaRegistry::ID_PREFIX . $name];
		}
		return ['$ref' => SchemaExport::ref($name)];
	}

	/** Does the response schema describe an entity with a revision (the answer carries an ETag)? */
	private function isEntity(?string $name): bool
	{
		if ($name === null || !$this->schemas->has($name)) {
			return false;
		}
		$s = $this->schemas->get($name);
		return isset($s['properties']['revision']) && isset($s['properties']['id']);
	}

	/** @param array<string, mixed> $op */
	private function responses(array $op): array
	{
		$method = $op['method'];
		$schema = $op['response'] !== null ? $this->schemaRef($op['response']) : new \stdClass();
		if ($op['list']) {
			$schema = ['type' => 'array', 'items' => $schema];
		}
		$headers = [];
		if ($op['list']) {
			$headers['X-WP-Total'] = ['$ref' => '#/components/headers/X-WP-Total'];
			$headers['X-WP-TotalPages'] = ['$ref' => '#/components/headers/X-WP-TotalPages'];
		} elseif ($method !== 'DELETE' && $this->isEntity($op['response'])) {
			$headers['ETag'] = ['$ref' => '#/components/headers/ETag'];
		}
		if ($method === 'POST') {
			$headers['Location'] = ['$ref' => '#/components/headers/Location'];
		}
		if ($method !== 'GET') {
			if ($op['dry_run']) {
				$headers['X-TRL-Dry-Run'] = ['$ref' => '#/components/headers/X-TRL-Dry-Run'];
			}
			if ($op['idempotent']) {
				$headers['Idempotent-Replayed'] = ['$ref' => '#/components/headers/Idempotent-Replayed'];
			}
		}
		$ok = [
			'description' => match ($method) {
				'GET' => $op['list'] ? 'A page of the list.' : 'OK.',
				'POST' => 'Success: 200 OK, 201 Created (a new entity; Location header) or 202 Accepted (a long operation: follow GET /jobs/{id}, run portions with POST /jobs/{id}/run).',
				'DELETE' => 'Deleted.',
				default => 'Changed.',
			},
			'content' => ['application/json' => ['schema' => $schema]],
		];
		if ($headers !== []) {
			$ok['headers'] = $headers;
		}
		return [
			$method === 'POST' ? '2XX' : '200' => $ok,
			'429' => ['$ref' => '#/components/responses/RetryLater'],
			'503' => ['$ref' => '#/components/responses/RetryLater'],
			'4XX' => ['$ref' => '#/components/responses/Error'],
			'5XX' => ['$ref' => '#/components/responses/Error'],
		];
	}

	// ---------------------------------------------------------------- components

	/** @return array<string, array> name => parameter object */
	private function commonParameters(): array
	{
		$perPageMax = $this->defaultInt('api.per_page_max', 100);
		$perPageDefault = $this->defaultInt('api.per_page_default', 20);
		return [
			'page' => ['name' => 'page', 'in' => 'query', 'required' => false, 'description' => 'Page number, from 1. Totals — headers X-WP-Total, X-WP-TotalPages.', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
			'per_page' => ['name' => 'per_page', 'in' => 'query', 'required' => false, 'description' => 'Items per page (default api.per_page_default, at most api.per_page_max).', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => $perPageMax, 'default' => $perPageDefault]],
			'dry_run' => ['name' => 'dry_run', 'in' => 'query', 'required' => false, 'description' => 'Check without saving: the answer the operation would give (computed result), nothing is written; response header X-TRL-Dry-Run: 1. Only in the query string (a body field "dry_run" is data).', 'schema' => ['type' => 'string', 'enum' => ['1', '0', 'true', 'false', 'yes', 'no', 'on', 'off']]],
			'If-Match' => ['name' => 'If-Match', 'in' => 'header', 'required' => false, 'description' => 'Current revision of the entity being changed ("12", W/"12" or 12; the ETag of the last read). Without it — 428 trl_precondition_required (api.require_if_match), stale — 409 trl_revision_conflict with data.current_revision.', 'schema' => ['type' => 'string', 'pattern' => '^\s*(W/)?"?[0-9]{1,18}"?\s*$'], 'example' => '"3"'],
			'if_match' => ['name' => 'if_match', 'in' => 'query', 'required' => false, 'description' => 'The revision as a query parameter — instead of the If-Match header (when a proxy weakens ETags).', 'schema' => ['type' => 'integer', 'minimum' => 0]],
			'Idempotency-Key' => ['name' => 'Idempotency-Key', 'in' => 'header', 'required' => false, 'description' => 'Repeat protection for any write: a repeat with the same key and body returns the stored answer of the first successful run (header Idempotent-Replayed: true); the same key with another body — 422 trl_idempotency_mismatch; while the first run is in progress — 409 trl_idempotency_in_progress. Only successful answers are stored; keys live api.idempotency_ttl seconds. Ignored for operations inside POST /batch (use it on the batch).', 'schema' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'pattern' => '^[\x21-\x7e]+$']],
			'X-TRL-Actor' => ['name' => 'X-TRL-Actor', 'in' => 'header', 'required' => false, 'description' => 'Author on the agent side, written to the change log (GET /log) next to the WordPress user. Free text, up to 191 characters.', 'schema' => ['type' => 'string', 'maxLength' => 191]],
			'X-Agent-Confirm' => ['name' => 'X-Agent-Confirm', 'in' => 'header', 'required' => true, 'description' => 'Delete confirmation: equal to the ID of the deleted entity (also checked inside POST /batch, per operation).', 'schema' => ['type' => 'string', 'minLength' => 1]],
			'confirm_id' => ['name' => 'id', 'in' => 'query', 'required' => true, 'description' => 'The ID of the deleted entity once more: the agent gate compares X-Agent-Confirm with this parameter before routing.', 'schema' => ['type' => 'string', 'minLength' => 1]],
		];
	}

	private static function commonHeaders(): array
	{
		return [
			'ETag' => ['description' => 'Revision of the returned entity ("12") — send it back in If-Match to change the entity.', 'schema' => ['type' => 'string']],
			'Location' => ['description' => 'With 201 Created: the address of the new entity.', 'schema' => ['type' => 'string', 'format' => 'uri']],
			'X-WP-Total' => ['description' => 'Total number of items matching the filters.', 'schema' => ['type' => 'integer']],
			'X-WP-TotalPages' => ['description' => 'Total number of pages.', 'schema' => ['type' => 'integer']],
			'X-TRL-Dry-Run' => ['description' => '"1" — a dry run: nothing was saved.', 'schema' => ['type' => 'string', 'enum' => ['1']]],
			'Idempotent-Replayed' => ['description' => '"true" — the stored answer of an earlier request with the same Idempotency-Key.', 'schema' => ['type' => 'string', 'enum' => ['true']]],
			'Retry-After' => ['description' => 'Seconds to wait before repeating the request.', 'schema' => ['type' => 'integer', 'minimum' => 1]],
		];
	}

	private function commonResponses(): array
	{
		$error = ['application/json' => ['schema' => $this->schemaRef('error')]];
		return [
			'Error' => [
				'description' => 'Error: {code, message, data: {status, errors: [{code, message, entity_id, path (JSON Pointer), reason, allowed, retryable}]}} — also for the answers of WordPress and of the agent door. Codes — GET /registry/errors (also x-trl-errors of this document). Retry only when retryable is true.',
				'content' => $error,
			],
			'RetryLater' => [
				'description' => 'Try again later: 429 — the request limit of the agent door (ai_agent_access_rate), 503 — the database is busy (trl_busy); nothing was applied. Header Retry-After — seconds to wait.',
				'headers' => ['Retry-After' => ['$ref' => '#/components/headers/Retry-After']],
				'content' => $error,
			],
		];
	}

	private static function securitySchemes(): array
	{
		return [
			'applicationPassword' => ['type' => 'http', 'scheme' => 'basic', 'description' => 'WordPress user ai-agent of the AI-agent WP Access plugin with an application password ("ai-agent:<password>"), accepted only together with the door header. Issued by the site owner; never put it into documents or data.'],
			'agentDoorHeader' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-AI-Agent-Door', 'description' => 'Door secret of the AI-agent WP Access plugin, issued by the site owner.'],
		];
	}

	private function info(): array
	{
		return [
			'title' => 'AI-agent WP Landing Builder API',
			'version' => (string) (defined('TRL_VERSION') ? constant('TRL_VERSION') : '0'),
			'summary' => 'Landing builder of a WordPress site managed by an external AI agent: projects, landings, components, styles, media, URLs, SEO, actions, analytics, preview, publication.',
			'description' => $this->guide(),
			'x-trl-api-version' => (string) (defined('TRL_API_VERSION') ? constant('TRL_API_VERSION') : '1'),
			'x-trl-format-version' => (int) (defined('TRL_FORMAT_VERSION') ? constant('TRL_FORMAT_VERSION') : 1),
			'x-trl-db-version' => (int) (defined('TRL_DB_VERSION') ? constant('TRL_DB_VERSION') : 1),
			'x-trl-namespace' => Controller::NS,
			'x-trl-modules' => Plugin::loadedModules(),
		];
	}

	/** The agent's quick guide (Markdown): enough to start with a clean context, without the source code. */
	public function guide(): string
	{
		$rate = defined('AI_AGENT_ACCESS_RATE_PER_MINUTE') ? (int) constant('AI_AGENT_ACCESS_RATE_PER_MINUTE') . ' requests per minute for all clients of the agent' : 'a request limit per minute';
		$batch = $this->defaultInt('api.batch_max_operations', 0);
		$perPage = $this->defaultInt('api.per_page_max', 0);
		return <<<MD
		Everything the builder can do is available here. Start with `GET /` (versions, links), then this document
		(`GET /openapi`), the registries (`GET /registry/components` — with `?project=` also the project library of
		user components, `/registry/styles` — visual properties, `/registry/actions`, `/registry/integrations`,
		`/registry/events`, `/registry/errors`, `/registry/examples`, `/resources/types`, `/settings/inheritable`)
		and the defaults (`GET /defaults`).

		**Access.** Only through the agent door of the AI-agent WP Access plugin: the WordPress user `ai-agent` with an
		application password (Basic) and the door header `X-AI-Agent-Door` (see `securitySchemes`), issued by the site
		owner. The door allows {$rate}: send many changes in one request, long work runs as jobs.

		**Conventions.**
		- JSON only; paths never end with `.json`/`.xml`. IDs are ULIDs with a prefix (`prj_`, `lnd_`, `res_`, `tpl_`,
		  `ver_`, `job_` …); node IDs inside a landing are chosen by you. `external_id` — your ID, unique per entity
		  type: `GET /<entities>/by-external/{external_id}`.
		- Reads return `revision` and `ETag`; a change sends `If-Match: "<revision>"` where the operation asks for it.
		  Missing — 428, stale — 409 with `data.current_revision`.
		- `PATCH`: JSON Patch (`Content-Type: application/json-patch+json`, RFC 6902) or JSON Merge Patch (any other
		  JSON type, RFC 7396; `null` removes a key = resets an override). Change only what is needed.
		- `?dry_run=1` on a write: full check and the computed result, nothing saved (`X-TRL-Dry-Run: 1`).
		- `Idempotency-Key: <unique string>` on writes: a repeat returns the first answer instead of a second object.
		- `DELETE /<entities>/{id}?id={id}` with `X-Agent-Confirm: {id}`.
		- `X-TRL-Actor: <who on the agent side>` and `note` in the body — recorded in `GET /log`.
		- Lists: `page`, `per_page` (≤ {$perPage}), filters, `orderby`, `order`; totals in `X-WP-Total`, `X-WP-TotalPages`.
		- Many changes at once: `POST /batch` (up to {$batch} operations, atomic by default; `\${op_id:/json/pointer}`
		  refers to an earlier result; every DELETE inside carries its own `X-Agent-Confirm`). Operations marked
		  `x-trl-batch: false` are sent alone. `GET /` inside a batch has only the links of the core.
		- Long operations answer 202 with a job: poll `GET /jobs/{id}`, advance it with `POST /jobs/{id}/run`.
		- Errors: `{code, message, data: {status, errors: [{code, message, entity_id, path, reason, allowed, retryable}]}}`;
		  `path` is a JSON Pointer into your request or document; retry only when `retryable` is true (429 and 503 —
		  after `Retry-After` seconds).

		**Typical flow.** `POST /projects` → `POST /media/upload` (images, then reference them by attachment ID) →
		`POST /landings` with the full document in one request (`GET /registry/examples` has checked bodies; request
		bodies here carry them as examples) → `GET /landings/{id}/computed`, `/html`, `/validate` → preview links →
		publish → check the public URL. New landings are drafts; editing the working copy never changes the published
		page until you publish.
		MD;
	}

	/** @return array<string, list<array>> "METHOD /template" => valid examples of that route */
	private function examplesByRoute(): array
	{
		if ($this->examples === null) {
			return [];
		}
		$out = [];
		foreach ($this->examples->all() as $ex) {
			if (($ex['valid'] ?? false) === true && is_string($ex['route'] ?? null)) {
				$out[$ex['route']][] = $ex;
			}
		}
		return $out;
	}

	private function defaultInt(string $key, int $fallback): int
	{
		return $this->defaults->has($key) ? (int) $this->defaults->get($key) : $fallback;
	}

	/** Paths sorted by template, methods in the OpenAPI order. */
	private function orderPaths(array $paths): array
	{
		ksort($paths, SORT_STRING);
		foreach ($paths as $p => $item) {
			$sorted = [];
			foreach (self::METHODS as $m) {
				$k = strtolower($m);
				if (isset($item[$k])) {
					$sorted[$k] = $item[$k];
				}
			}
			$paths[$p] = $sorted;
		}
		return $paths;
	}
}
