<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Api;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Core routes: self-description entry point, defaults, schemas, error catalog, batch, jobs.
 * The rest of the self-description (OpenAPI, registries) comes from the Describe module.
 */
final class RootController extends Controller
{
	public function register(): void
	{
		$this->route('/', 'GET', [$this, 'index'], ['response' => 'api-index', 'summary' => 'Module, API and data format versions; links to the self-description.', 'tags' => ['describe']]);
		$this->route('/defaults', 'GET', [$this, 'getDefaults'], ['response' => 'defaults', 'summary' => 'All constructor-level defaults: value, built-in default, schema, description, locked.', 'tags' => ['describe']]);
		$this->route('/defaults', 'PATCH', [$this, 'patchDefaults'], ['response' => 'defaults', 'summary' => 'Override defaults: {key: value}; null resets to the built-in default. Needs If-Match with the defaults revision.', 'tags' => ['describe'], 'request' => 'defaults-patch', 'batch' => false, 'dry_run' => true]);
		$this->route('/schema', 'GET', [$this, 'schemaIndex'], ['response' => 'schema-index', 'summary' => 'Names of all JSON Schemas.', 'tags' => ['describe']]);
		$this->route('/schema/{name}', 'GET', [$this, 'schema'], ['response' => 'json-schema', 'summary' => 'One JSON Schema.', 'tags' => ['describe'], 'params' => ['name' => '[a-z][a-z0-9-]*']]);
		$this->route('/registry/errors', 'GET', [$this, 'errors'], ['response' => 'error-catalog', 'summary' => 'Catalog of error codes: HTTP status, message, retryable.', 'tags' => ['describe']]);
		$this->route('/batch', 'POST', [$this, 'batch'], ['response' => 'batch-result', 'summary' => 'Several operations in one request; atomic by default. Idempotency-Key and dry_run apply to the batch as a whole.', 'tags' => ['service'], 'request' => 'batch', 'batch' => false, 'tx' => true]);
		$this->route('/jobs', 'GET', [$this, 'jobs'], ['response' => 'job', 'summary' => 'Long operations.', 'tags' => ['service'], 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max', 'status' => 'queued|running|done|failed|cancelled', 'type' => 'job type']]);
		$this->route('/jobs/{id}', 'GET', [$this, 'job'], ['response' => 'job', 'summary' => 'Status of a long operation (read only).', 'tags' => ['service'], 'params' => ['id' => 'job_[0-9a-z]{26}']]);
		$this->route('/jobs/{id}/run', 'POST', [$this, 'runJob'], ['response' => 'job', 'request' => 'no-body', 'summary' => 'Process the next portion of a long operation (safe to call repeatedly; one worker at a time; "busy": true — another worker runs it now).', 'tags' => ['service'], 'params' => ['id' => 'job_[0-9a-z]{26}'], 'batch' => false]);
		$this->route('/jobs/{id}/cancel', 'POST', [$this, 'cancelJob'], ['response' => 'job', 'request' => 'no-body', 'summary' => 'Cancel a long operation.', 'tags' => ['service'], 'params' => ['id' => 'job_[0-9a-z]{26}']]);
		$this->route('/log', 'GET', [$this, 'log'], ['response' => 'log-entry', 'summary' => 'Journal of changing operations: who, when, what changed.', 'tags' => ['service'], 'query' => ['page' => '1', 'per_page' => '1–api.per_page_max', 'entity_type' => 'project|landing|resource|template|route|defaults|…', 'entity_id' => 'id', 'action' => 'create|update|delete|publish|…']]);
	}

	public function index(): array
	{
		$routes = $this->c->get(Routes::class)->all();
		return [
			'module' => ['name' => 'ai-agent-wp-landing-builder', 'version' => TRL_VERSION],
			'api' => ['namespace' => self::NS, 'version' => TRL_API_VERSION, 'routes' => count($routes)],
			'format_version' => TRL_FORMAT_VERSION,
			'db_version' => (int) get_option('trl_db_version', 0),
			'db' => [
				'version' => (int) get_option('trl_db_version', 0),
				'expected' => TRL_DB_VERSION,
				'migration_error' => ($err = get_option(Plugin::MIGRATE_ERROR_OPTION, '')) !== '' ? (string) $err : null,
			],
			'modules' => Plugin::loadedModules(),
			'limits' => [
				'agent_requests_per_minute' => defined('AI_AGENT_ACCESS_RATE_PER_MINUTE') ? (int) constant('AI_AGENT_ACCESS_RATE_PER_MINUTE') : null,
				'batch_max_operations' => (int) $this->c->get(Defaults::class)->get('api.batch_max_operations'),
				'per_page_max' => (int) $this->c->get(Defaults::class)->get('api.per_page_max'),
			],
			'links' => [
				// for the agent (describe.agent_base_url): also inside POST /batch, where no response filter runs
				'openapi' => self::agentUrl($this->c->get(Defaults::class), '/openapi'),
				'schemas' => self::agentUrl($this->c->get(Defaults::class), '/schema'),
				'defaults' => self::agentUrl($this->c->get(Defaults::class), '/defaults'),
				'errors' => self::agentUrl($this->c->get(Defaults::class), '/registry/errors'),
			],
		];
	}

	public function getDefaults(): \WP_REST_Response
	{
		$d = $this->c->get(Defaults::class)->describe();
		return $this->respondEntity($d);
	}

	public function patchDefaults(\WP_REST_Request $r): \WP_REST_Response
	{
		$defaults = $this->c->get(Defaults::class);
		$before = $defaults->revision();
		$this->requireRevision($r, $before, 'defaults');
		$changes = $this->body($r);
		$dry = $this->isDryRun($r);
		// the revision is checked again under a lock together with the write: two PATCHes with the same If-Match cannot
		// both pass; the journal entry is written under the same lock — no entry, no change
		$journal = static function (int $before, array $old, array $result) use ($changes): void {
			$diff = [];
			foreach (array_keys($changes) as $key) {
				$diff[] = ['op' => 'replace', 'path' => '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key), 'old' => $old[$key] ?? null, 'value' => $result['items'][$key]['value'] ?? null];
			}
			Audit::record('update', 'defaults', 'defaults', $before, (int) $result['revision'], 'Defaults: ' . implode(', ', array_keys($changes)), $diff);
		};
		$result = $defaults->apply($changes, $dry, $this->ifMatch($r), $journal);
		return $this->respondEntity($result + ['id' => 'defaults', 'title' => 'Defaults · defaults']);
	}

	public function schemaIndex(): array
	{
		$reg = $this->c->get(SchemaRegistry::class);
		$defaults = $this->c->get(Defaults::class);
		return array_map(static fn (string $n): array => ['name' => $n, 'id' => SchemaRegistry::ID_PREFIX . $n, 'href' => self::agentUrl($defaults, '/schema/' . $n)], $reg->names());
	}

	public function schema(\WP_REST_Request $r): array
	{
		return $this->c->get(SchemaRegistry::class)->get($this->urlParam($r, 'name'));
	}

	public function errors(): array
	{
		return Errors::catalog();
	}

	public function batch(\WP_REST_Request $r): \WP_REST_Response
	{
		$body = $this->body($r);
		$this->c->get(SchemaRegistry::class)->assert('batch', $body);
		// decoded once more with objects kept: an empty object {} in an operation body must stay an object
		$raw = json_decode((string) $r->get_body(), false, 512, JSON_BIGINT_AS_STRING);
		return $this->c->get(Batch::class)->handle($body, $raw instanceof \stdClass ? $raw : null);
	}

	public function jobs(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$res = $this->c->get(Jobs::class)->list($p['offset'], $p['per_page'], $this->queryString($r, 'status'), $this->queryString($r, 'type'));
		return $this->respondList($res['items'], $res['total'], $p['page'], $p['per_page']);
	}

	public function job(\WP_REST_Request $r): array
	{
		return $this->c->get(Jobs::class)->get($this->urlParam($r, 'id'));
	}

	public function runJob(\WP_REST_Request $r): array
	{
		return $this->c->get(Jobs::class)->step($this->urlParam($r, 'id'));
	}

	public function cancelJob(\WP_REST_Request $r): array
	{
		return $this->c->get(Jobs::class)->cancel($this->urlParam($r, 'id'));
	}

	public function log(\WP_REST_Request $r): \WP_REST_Response
	{
		$p = $this->paging($r);
		$res = Audit::query($this->queryString($r, 'entity_type'), $this->queryString($r, 'entity_id'), $p['offset'], $p['per_page'], $this->queryString($r, 'action'));
		return $this->respondList($res['items'], $res['total'], $p['page'], $p['per_page']);
	}
}
