<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Describe;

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
		$s->add('openapi-document', static fn (): array => [
			'title' => 'OpenAPI 3.1 document (GET /openapi)',
			'description' => 'OpenAPI 3.1 of the installed module: info (versions, quick guide), servers (the agent door first), paths (every route of the registry), components (schemas — every JSON Schema, parameters, headers, responses, securitySchemes), x-trl-errors (catalog of error codes), x-trl-route-problems (gaps of the route registry, when any).',
			'type' => 'object',
			'required' => ['openapi', 'info', 'paths', 'components'],
			'properties' => [
				'openapi' => ['type' => 'string', 'const' => '3.1.0'],
				'jsonSchemaDialect' => ['type' => 'string'],
				'info' => ['type' => 'object'],
				'servers' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'security' => ['type' => 'array'],
				'tags' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'paths' => ['type' => 'object'],
				'components' => ['type' => 'object'],
				'x-trl-errors' => ['$ref' => 'urn:trl:schema:error-catalog'],
				'x-trl-route-problems' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'x-trl-unresolved-refs' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
			],
		]);
		$s->add('example-list', static fn (): array => [
			'title' => 'Checked example objects (GET /registry/examples)',
			'description' => 'Examples of request bodies of the main operations: id, entity, title, description, route ("METHOD /template"), schema (request schema name), content_type, value (the body), available (its schema is installed), valid (passes the schema of this installation), errors.',
			'type' => 'array',
			'items' => [
				'type' => 'object',
				'properties' => [
					'id' => ['type' => 'string'],
					'entity' => ['type' => 'string'],
					'title' => ['type' => 'string'],
					'description' => ['type' => ['string', 'null']],
					'route' => ['type' => 'string'],
					'schema' => ['type' => 'string'],
					'value' => ['type' => ['object', 'array']],
					'source' => ['type' => ['string', 'null']],
					'content_type' => ['type' => 'string'],
					'available' => ['type' => 'boolean'],
					'valid' => ['type' => 'boolean'],
					'errors' => ['type' => 'array'],
				],
			],
		]);
	}
}
