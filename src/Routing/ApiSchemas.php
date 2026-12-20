<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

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
		$s->add('route', static fn (): array => [
			'title' => 'Route (public path)',
			'description' => 'id, type (live | working | redirect | gone | notfound), path and display_path, url, landing_id, status_code, active, origin, target / target_url (redirects), replacement / replacement_url (404/410 pages), meta, nginx_cache (live), revision, note (redirect, gone, notfound), timestamps.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'type' => ['enum' => RouteService::TYPES],
				'path' => ['type' => 'string'],
				'display_path' => ['type' => 'string'],
				'url' => ['type' => ['string', 'null']],
				'landing_id' => ['type' => ['string', 'null'], 'description' => 'Owner landing; null — a route without an owner (redirect, gone, notfound).'],
				'status_code' => ['type' => 'integer'],
				'active' => ['type' => 'boolean'],
				'origin' => ['type' => ['string', 'null'], 'description' => 'What made it: publish, unpublish, release, manual…; null for live and working routes.'],
				'target' => [
					'type' => ['object', 'null'],
					'description' => 'Redirect target: {landing_id} | {path} | {url}.',
					'properties' => [
						'landing_id' => ['type' => 'string'],
						'path' => ['type' => 'string'],
						'url' => ['type' => 'string'],
					],
				],
				'target_url' => ['type' => ['string', 'null']],
				'replacement' => [
					'type' => ['object', 'null'],
					'description' => 'Replacement link of a 404/410 page: {landing_id} | {path} | {url}.',
					'properties' => [
						'landing_id' => ['type' => 'string'],
						'path' => ['type' => 'string'],
						'url' => ['type' => 'string'],
					],
				],
				'replacement_url' => ['type' => ['string', 'null']],
				'meta' => [
					'type' => ['object', 'null'],
					'description' => 'Live route: indexable, expiry (validity window and rule of the published version), version_id.',
					'properties' => [
						'indexable' => ['type' => 'boolean'],
						'expiry' => [
							'type' => ['object', 'null'],
							'properties' => [
								'from' => ['type' => ['integer', 'null']],
								'to' => ['type' => ['integer', 'null']],
								'on_expire' => ['type' => 'string'],
								'replacement' => ['type' => ['object', 'null']],
								'status' => ['type' => ['integer', 'null']],
							],
						],
						'version_id' => ['type' => ['string', 'null']],
					],
				],
				'nginx_cache' => ['type' => 'boolean'],
				'revision' => ['type' => 'integer'],
				'note' => ['type' => ['string', 'null']],
				'created_at' => ['type' => ['string', 'null']],
				'updated_at' => ['type' => ['string', 'null']],
			],
		]);
		$s->add('landing-routes', static fn (): array => [
			'title' => 'Routes of a landing',
			'description' => 'live (public URL), working (path reserved by the draft), retired (left on unpublish), previous (earlier addresses, now redirects), final_url. A missing route is null.',
			'type' => 'object',
			'properties' => [
				'live' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:route']]],
				'working' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:route']]],
				'retired' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:route']]],
				'previous' => ['type' => 'array', 'items' => ['$ref' => 'urn:trl:schema:route']],
				'final_url' => ['type' => ['string', 'null']],
			],
		]);
		$s->add('route-conflicts', static fn (): array => [
			'title' => 'Route conflicts',
			'description' => 'conflicts (active routes that conflict now with WordPress content or the server: route, reason, conflicting object), detected (journal of such events).',
			'type' => 'object',
			'properties' => [
				'conflicts' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'detected' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
			],
		]);
		$s->add('redirect', static fn (): array => [
			'title' => 'Redirect',
			'description' => 'id, title, source / source_display / source_url, target ({landing_id} | {path} | {url}) and target_url, status (301 | 302), owner_landing_id (made by a landing URL change), origin, note, revision, timestamps, warnings.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'source' => ['type' => ['string', 'null']],
				'source_display' => ['type' => 'string'],
				'source_url' => ['type' => ['string', 'null']],
				'target' => [
					'type' => ['object', 'null'],
					'properties' => [
						'landing_id' => ['type' => ['string', 'null']],
						'path' => ['type' => 'string'],
					],
				],
				'target_url' => ['type' => ['string', 'null']],
				'status' => ['type' => 'integer'],
				'owner_landing_id' => ['type' => ['string', 'null']],
				'origin' => ['type' => 'string'],
				'note' => ['type' => ['null', 'string']],
				'revision' => ['type' => 'integer'],
				'created_at' => ['type' => ['string', 'null']],
				'updated_at' => ['type' => ['string', 'null']],
				'warnings' => ['type' => 'array'],
			],
		]);
		$s->add('lang-group', static fn (): array => [
			'title' => 'Language group',
			'description' => 'id, title, project_id, external_id, key, name, members ({landing_id, lang, region, x_default}), status, revision, state (per member: published, indexable, in hreflang, URL), issues (integrity), timestamps.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'project_id' => ['type' => ['string', 'null']],
				'external_id' => ['type' => ['string', 'null']],
				'key' => ['type' => ['string', 'null']],
				'name' => ['type' => 'string'],
				'members' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'landing_id' => ['type' => ['string', 'null']],
							'lang' => ['type' => ['string', 'null']],
							'x_default' => ['type' => 'boolean'],
						],
					],
				],
				'status' => ['type' => 'string'],
				'revision' => ['type' => 'integer'],
				'state' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'landing_id' => ['type' => ['string', 'null']],
							'hreflang' => ['type' => 'string'],
							'published' => ['type' => 'boolean'],
							'indexable' => ['type' => 'boolean'],
							'in_hreflang' => ['type' => 'boolean'],
							'url' => ['type' => ['string', 'null']],
						],
					],
				],
				'issues' => ['type' => 'array'],
				'created_at' => ['type' => ['string', 'null']],
				'updated_at' => ['type' => ['string', 'null']],
			],
		]);
		$s->add('lang-alternates', static fn (): array => [
			'title' => 'hreflang alternates of a landing',
			'description' => 'landing_id, indexable_only, alternates (hreflang, landing_id, url, x_default) as the public page shows them.',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'indexable_only' => ['type' => 'boolean'],
				'alternates' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'landing_id' => ['type' => ['string', 'null']],
							'lang' => ['type' => ['string', 'null']],
							'region' => ['type' => ['string', 'null'], 'description' => 'Region of the member ("TH"); null — language only.'],
							'hreflang' => ['type' => 'string'],
							'url' => ['type' => ['string', 'null']],
							'x_default' => ['type' => 'boolean'],
							'current' => ['type' => 'boolean'],
							'indexable' => ['type' => 'boolean'],
						],
					],
				],
			],
		]);
		$s->add('redirect-patch', static fn (): array => [
			'title' => 'Change of a redirect',
			'type' => ['object', 'array'],
			'description' => 'JSON Merge Patch or JSON Patch over {source, target, status, note}.',
			'properties' => [
				'source' => ['$ref' => 'urn:trl:schema:redirect-input#/properties/source'],
				'target' => ['$ref' => 'urn:trl:schema:redirect-input#/properties/target'],
				'status' => ['$ref' => 'urn:trl:schema:redirect-input#/properties/status'],
				'trailing_slash' => ['$ref' => 'urn:trl:schema:redirect-input#/properties/trailing_slash'],
				'note' => ['$ref' => 'urn:trl:schema:redirect-input#/properties/note'],
			],
		]);
		$s->add('lang-group-patch', static fn (): array => [
			'title' => 'Change of a language group',
			'type' => ['object', 'array'],
			'description' => 'JSON Merge Patch or JSON Patch over {name, members, key, external_id, status}.',
			'properties' => [
				'name' => ['$ref' => 'urn:trl:schema:lang-group-input#/properties/name'],
				'members' => ['$ref' => 'urn:trl:schema:lang-group-input#/properties/members'],
				'key' => ['$ref' => 'urn:trl:schema:lang-group-input#/properties/key'],
				'external_id' => ['$ref' => 'urn:trl:schema:lang-group-input#/properties/external_id'],
				'status' => ['$ref' => 'urn:trl:schema:lang-group-input#/properties/status'],
				'note' => ['$ref' => 'urn:trl:schema:lang-group-input#/properties/note'],
			],
		]);
	}
}
