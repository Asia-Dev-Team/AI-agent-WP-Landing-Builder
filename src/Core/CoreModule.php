<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Api\RootController;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/** Core defaults, schemas and routes (self-description entry point, defaults, batch, jobs). */
final class CoreModule implements ModuleInterface
{
	public function id(): string
	{
		return 'core';
	}

	public function register(Container $c): void
	{
		$d = $c->get(Defaults::class);
		$d->define('api.require_if_match', true, ['type' => 'boolean'], 'Writes (PUT, PATCH, DELETE) of versioned entities require If-Match with the current revision; without it — 428.', 'core');
		$d->define('api.per_page_default', 20, ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'Default page size of lists.', 'core');
		$d->define('api.per_page_max', 100, ['type' => 'integer'], 'Maximum page size of lists.', 'core', true);
		$d->define('api.batch_max_operations', 100, ['type' => 'integer', 'minimum' => 1, 'maximum' => 500], 'Maximum operations in one POST /batch.', 'core');
		$d->define('api.idempotency_ttl', 86400, ['type' => 'integer', 'minimum' => 3600, 'maximum' => 604800], 'How long an Idempotency-Key is remembered, seconds.', 'core');
		$d->define('api.job_step_seconds', 8, ['type' => 'number', 'minimum' => 1, 'maximum' => 25], 'Time budget of one portion of a long operation, seconds.', 'core');

		$schemas = $c->get(SchemaRegistry::class);
		ApiSchemas::register($schemas);
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_duplicate_head_tag' => 'A duplicate <head> element was replaced.',
			'trl_tree_cycle' => 'Cycle in the component tree.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'core');
		}
		$schemas->add(Document::SCHEMA_NAME, static fn (): array => $c->get(Document::class)->schema());
		$schemas->add('error', [
			'title' => 'Error response',
			'type' => 'object',
			'required' => ['code', 'message', 'data'],
			'properties' => [
				'code' => ['type' => 'string'],
				'message' => ['type' => 'string'],
				'data' => [
					'type' => 'object',
					'properties' => [
						'status' => ['type' => 'integer'],
						'errors' => ['type' => 'array', 'items' => ['$ref' => SchemaRegistry::ID_PREFIX . 'error-item']],
					],
				],
			],
		]);
		$schemas->add('error-item', [
			'title' => 'One problem',
			'type' => 'object',
			'required' => ['code', 'message', 'retryable'],
			'properties' => [
				'code' => ['type' => 'string', 'description' => 'Machine-readable code, see GET /registry/errors.'],
				'message' => ['type' => 'string'],
				'entity_id' => ['type' => ['string', 'null']],
				'path' => ['type' => ['string', 'null'], 'description' => 'JSON Pointer to the problem field.'],
				'reason' => ['type' => ['string', 'null']],
				'allowed' => ['type' => ['array', 'null']],
				'retryable' => ['type' => 'boolean'],
			],
		]);
		$schemas->add('defaults-patch', [
			'title' => 'Defaults override',
			'type' => 'object',
			'description' => 'key => value; null resets the key to its built-in default.',
			'additionalProperties' => true,
		]);
		$schemas->add('batch', [
			'title' => 'Batch request',
			'type' => 'object',
			'required' => ['operations'],
			'properties' => [
				'atomic' => ['type' => 'boolean', 'default' => true],
				'operations' => [
					'type' => 'array',
					'minItems' => 1,
					'items' => [
						'type' => 'object',
						'required' => ['method', 'path'],
						'properties' => [
							'id' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{1,64}$', 'description' => 'Name for references ${id:/json/pointer} in later operations.'],
							'method' => ['enum' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']],
							'path' => ['type' => 'string', 'pattern' => '^/', 'description' => 'Route path relative to /wp-json/ai-landing/v1, may contain ?query.'],
							'headers' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
							'content_type' => ['type' => 'string'],
							'body' => ['description' => 'Request body of the operation (any JSON value).'],
						],
						'additionalProperties' => false,
					],
				],
			],
			'additionalProperties' => false,
		]);

		$c->get(Registry::class)->add(Registry::CONTROLLERS, new RootController($c));
	}

	public function boot(Container $c): void
	{
		add_action(\AsiaDevTeam\LandingBuilder\Api\Jobs::CRON_HOOK, static fn () => $c->get(\AsiaDevTeam\LandingBuilder\Api\Jobs::class)->tick());
	}
}
