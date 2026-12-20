<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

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
		$s->add('integration-registry', static fn (): array => [
			'title' => 'Registry of analytics adapters (GET /registry/integrations)',
			'description' => 'providers (public id format, init schema, hosts, several per page or one, noscript, how events are sent), triggers (loading), consent, inheritance.',
			'type' => 'object',
			'properties' => [
				'providers' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'triggers' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'consent' => ['type' => 'string'],
				'inheritance' => ['type' => 'string'],
			],
		]);
		$s->add('event-registry', static fn (): array => [
			'title' => 'Registry of events (GET /registry/events)',
			'description' => 'types (conditions and targets), placeholders, repeat modes, recipients, binding, test_mode, diagnostics (window.TRL.debug).',
			'type' => 'object',
			'properties' => [
				'types' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'placeholders' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'repeat' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'recipients' => ['type' => 'string'],
				'binding' => ['type' => 'string'],
				'test_mode' => ['type' => 'string'],
				'diagnostics' => ['type' => 'string'],
			],
		]);
		$s->add('landing-integrations', static fn (): array => [
			'title' => 'Analytics of a landing',
			'description' => 'landing_id, analytics, inherit, disabled, connections (effective: inherited, own, turned off), events (with recipients), issues, client (the client config of the page).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'analytics' => ['type' => 'boolean'],
				'inherit' => ['type' => 'boolean'],
				'disabled' => ['type' => 'array'],
				'connections' => ['type' => 'array'],
				'events' => ['type' => 'array'],
				'issues' => ['type' => 'array'],
				'client' => [
					'type' => ['object', 'null'],
					'description' => 'The client config of the page (script#trl-config): connections, events, nodes, idle_ms; null — no connections.',
					'properties' => [
						'connections' => ['type' => 'array', 'items' => ['type' => 'object']],
						'events' => [],
						'nodes' => [],
						'idle_ms' => ['type' => 'integer'],
					],
				],
			],
		]);
	}
}
