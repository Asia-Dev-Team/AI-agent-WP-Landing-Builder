<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Schemas of what the routes of this module answer and accept: named by
 * the route meta "response" / "request" and served by GET /schema/{name} and GET /openapi. Descriptive only —
 * nothing validates against them at runtime; the shapes follow the actual answers of the routes.
 */
final class ApiSchemas
{
	public static function register(SchemaRegistry $s): void
	{
		$s->add('api-index', static fn (): array => [
			'title' => 'Self-description entry point (GET /)',
			'description' => 'Module, API and data format versions, database state, loaded modules, limits of the agent door and links to the rest of the self-description (OpenAPI, schemas, defaults, registries, examples). Inside POST /batch the answer has only the links of the core.',
			'type' => 'object',
			'properties' => [
				'module' => [
					'type' => 'object',
					'properties' => [
						'name' => ['type' => 'string'],
						'version' => ['type' => ['string', 'null']],
					],
				],
				'api' => [
					'type' => 'object',
					'properties' => [
						'namespace' => ['type' => 'string'],
						'version' => ['type' => ['string', 'null']],
						'routes' => ['type' => 'integer'],
					],
				],
				'format_version' => ['type' => 'integer'],
				'db_version' => ['type' => 'integer'],
				'db' => [
					'type' => 'object',
					'properties' => [
						'version' => ['type' => ['integer', 'null']],
						'expected' => ['type' => 'integer'],
						'migration_error' => ['type' => ['string', 'null'], 'description' => 'What failed in the last database migration and when; null — none.'],
					],
				],
				'modules' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'limits' => [
					'type' => 'object',
					'properties' => [
						'agent_requests_per_minute' => ['type' => 'integer'],
						'batch_max_operations' => ['type' => 'integer'],
						'per_page_max' => ['type' => 'integer'],
					],
				],
				'links' => [
					'type' => 'object',
					'properties' => [
						'openapi' => ['type' => 'string'],
						'schemas' => ['type' => 'string'],
						'defaults' => ['type' => 'string'],
						'errors' => ['type' => 'string'],
						'components' => ['type' => 'string'],
						'styles' => ['type' => 'string'],
						'actions' => ['type' => 'string'],
						'integrations' => ['type' => 'string'],
						'events' => ['type' => 'string'],
						'resource_types' => ['type' => 'string'],
						'inheritable' => ['type' => 'string'],
						'examples' => ['type' => 'string'],
					],
				],
			],
		]);
		$s->add('defaults', static fn (): array => [
			'title' => 'Constructor defaults (GET/PATCH /defaults)',
			'description' => 'revision (also the ETag; send it in If-Match to PATCH) and items: key => {value (in effect), default (built in), overridden, locked (security or integrity limit: cannot be changed through the API), schema, description, module, default_source}.',
			'type' => 'object',
			'properties' => [
				'revision' => ['type' => 'integer'],
				'items' => [
					'type' => 'object',
					'additionalProperties' => [
						'type' => 'object',
						'properties' => [
							'value' => ['type' => ['string', 'array', 'object', 'integer', 'boolean']],
							'default' => ['type' => ['string', 'array', 'object', 'integer', 'boolean']],
							'default_source' => ['type' => 'string'],
							'overridden' => ['type' => 'boolean'],
							'locked' => ['type' => 'boolean'],
							'module' => ['type' => 'string'],
							'description' => ['type' => ['string', 'null']],
							'schema' => ['type' => 'object'],
						],
					],
				],
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
			],
		]);
		$s->add('schema-index', static fn (): array => [
			'title' => 'Names of the JSON Schemas (GET /schema)',
			'description' => 'Every registered schema: name, $id (urn:trl:schema:<name>, the form $ref uses) and href (GET /schema/{name}).',
			'type' => 'array',
			'items' => [
				'type' => 'object',
				'properties' => [
					'name' => ['type' => 'string'],
					'id' => ['type' => 'string'],
					'href' => ['type' => 'string'],
				],
			],
		]);
		$s->add('json-schema', static fn (): array => ['title' => 'JSON Schema (draft 2020-12)', 'description' => 'A JSON Schema (draft 2020-12) document.', 'type' => ['object', 'boolean']]);
		$s->add('error-catalog', static fn (): array => [
			'title' => 'Catalog of error codes (GET /registry/errors)',
			'description' => 'code => {status (HTTP), message, retryable, module}: every code the API returns, also the codes of the agent door (module agent-gate) and the check codes of GET /landings/{id}/validate.',
			'type' => 'object',
			'additionalProperties' => [
				'type' => 'object',
				'properties' => [
					'status' => ['type' => 'integer'],
					'message' => ['type' => 'string'],
					'retryable' => ['type' => 'boolean'],
					'module' => ['type' => 'string'],
				],
			],
		]);
		$s->add('batch-result', static fn (): array => [
			'title' => 'Result of POST /batch',
			'description' => 'atomic, status (applied | partial | failed), title, results: one per operation in order — index, id (the operation name for ${id:/pointer} references), method, path, status (HTTP), headers (Location, ETag…), body (the answer of the operation: the entity or an error object).',
			'type' => 'object',
			'properties' => [
				'atomic' => ['type' => 'boolean'],
				'status' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'results' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
			],
		]);
		$s->add('job', static fn (): array => [
			'title' => 'Long operation (job)',
			'description' => 'A long operation: id (job_…), type, status (queued | running | done | failed | cancelled), progress {done, total}, params, result (when done), errors, error, timestamps. Advance it with POST /jobs/{id}/run (safe to repeat; "busy": true — another worker runs a portion now), read it with GET /jobs/{id}.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'type' => ['type' => 'string'],
				'status' => ['type' => 'string'],
				'progress' => [
					'type' => 'object',
					'properties' => [
						'done' => ['type' => 'integer'],
						'total' => ['type' => 'integer'],
					],
				],
				'params' => [
					'type' => 'object',
					'properties' => [
						'import_id' => ['type' => ['string', 'null']],
						'scope' => ['type' => 'string'],
						'options' => ['type' => 'object'],
						'items' => ['type' => 'array'],
						'note' => ['type' => ['null', 'string']],
						'attachments' => ['type' => 'array'],
						'report_only' => ['type' => 'boolean'],
					],
				],
				'result' => [
					'type' => ['object', 'null'],
					'properties' => [
						'import_id' => ['type' => ['string', 'null']],
						'project_id' => ['type' => ['string', 'null']],
						'map' => ['type' => 'object'],
						'landings' => ['type' => 'array'],
						'warnings' => ['type' => 'array'],
						'batch_id' => ['type' => ['string', 'null']],
						'phase' => ['type' => 'string'],
						'switched' => ['type' => 'boolean'],
						'items' => ['type' => 'array'],
						'affected_landings' => ['type' => 'array'],
						'purge' => ['type' => 'object'],
						'attachments' => ['type' => 'object'],
					],
				],
				'errors' => ['type' => 'array'],
				'error' => [
					'type' => ['null', 'object'],
					'properties' => [
						'code' => ['type' => 'string'],
						'message' => ['type' => 'string'],
						'errors' => ['type' => 'array'],
					],
				],
				'created_at' => ['type' => ['string', 'null']],
				'updated_at' => ['type' => ['string', 'null']],
				'finished_at' => ['type' => ['string', 'null']],
				'title' => ['type' => 'string'],
				'busy' => ['type' => 'boolean', 'description' => 'true — another worker processes a portion of this job now (POST /jobs/{id}/run).'],
			],
		]);
		$s->add('log-entry', static fn (): array => [
			'title' => 'Change log entry',
			'description' => 'One changing operation: id, at (UTC), actor (WordPress user id) and actor_login, actor_ext (X-TRL-Actor), action, entity_type and entity_id, revision_before / revision_after, summary, note (from the request), diff (changed fields: op, path, old, value), request_id.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'at' => ['type' => 'string'],
				'actor' => ['type' => 'integer'],
				'actor_login' => ['type' => 'string'],
				'actor_ext' => ['type' => ['string', 'null']],
				'action' => ['type' => 'string'],
				'entity_type' => ['type' => 'string'],
				'entity_id' => ['type' => ['string', 'null']],
				'revision_before' => ['type' => ['integer', 'null']],
				'revision_after' => ['type' => ['null', 'integer']],
				'summary' => ['type' => 'string'],
				'note' => ['type' => ['null', 'string']],
				'diff' => [
					'type' => ['null', 'array'],
					'items' => [
						'type' => 'object',
						'properties' => [
							'op' => ['type' => 'string'],
							'path' => ['type' => 'string'],
							'old' => ['description' => 'Value before (any JSON type; {"$truncated": true, "bytes": n} when too large).'],
							'value' => ['description' => 'Value after (any JSON type; {"$truncated": true, "bytes": n} when too large).'],
						],
					],
				],
				'request_id' => ['type' => ['string', 'null']],
			],
		]);
		$s->add('deleted', static fn (): array => [
			'title' => 'Result of a delete',
			'description' => 'id, title and deleted: true; some deletes add details: warnings, versions (deleted versions of a landing), derivatives_deleted (files), route (the freed route).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => ['string', 'integer']],
				'title' => ['type' => 'string'],
				'deleted' => ['type' => 'boolean'],
				'versions' => ['type' => 'integer'],
				'warnings' => ['type' => 'array'],
				'route' => [
					'type' => 'object',
					'description' => 'DELETE /routes/{id}: the freed route (as GET /routes/{id} showed it).',
					'properties' => [
						'id' => ['type' => 'string'],
						'type' => ['type' => 'string'],
						'path' => ['type' => 'string'],
						'display_path' => ['type' => 'string'],
						'url' => ['type' => ['string', 'null']],
						'landing_id' => ['type' => ['string', 'null']],
						'status_code' => ['type' => 'integer'],
						'active' => ['type' => 'boolean'],
						'origin' => ['type' => ['string', 'null']],
						'target' => ['type' => ['object', 'null']],
						'target_url' => ['type' => ['string', 'null']],
						'replacement' => ['type' => ['object', 'null']],
						'replacement_url' => ['type' => ['string', 'null']],
						'revision' => ['type' => 'integer'],
						'note' => ['type' => ['string', 'null']],
						'created_at' => ['type' => ['string', 'null']],
						'updated_at' => ['type' => ['string', 'null']],
					],
				],
				'derivatives_deleted' => ['type' => 'integer'],
			],
		]);
		$s->add('no-body', static fn (): array => ['title' => 'No request body', 'type' => 'object', 'maxProperties' => 0, 'description' => 'No body (an empty JSON object or nothing).']);
	}
}
