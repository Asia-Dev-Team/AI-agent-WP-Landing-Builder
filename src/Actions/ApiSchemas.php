<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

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
		$s->add('action-registry', static fn (): array => [
			'title' => 'Registry of actions (GET /registry/actions)',
			'description' => 'types (id, title, description, required fields, produces_link, default_open, builtin), messengers, map_providers, url_params (base rules, locked denied names), placeholders, place_of_use, link_sources, chains (order of the actions of a node), client_steps, client_storage (localStorage keys of show / hide / toggle / set_var and of consent decisions, per project).',
			'type' => 'object',
			'properties' => [
				'types' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'messengers' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'map_providers' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'url_params' => [
					'type' => 'object',
					'properties' => [
						'base' => ['type' => 'object'],
						'locked_deny' => ['type' => 'array'],
						'setting' => ['type' => 'string'],
					],
				],
				'placeholders' => [
					'type' => 'object',
					'properties' => [
						'{{visit.<name>|<default>}}' => ['type' => 'string'],
						'{{node.id}}, {{node.name}}, {{node.type}}, {{node.role}}' => ['type' => 'string'],
						'{{action.id}}, {{action.name}}, {{action.type}}, {{placement}}' => ['type' => 'string'],
						'{{var.*}}, {{page.*}}, {{project.*}}' => ['type' => 'string'],
					],
				],
				'place_of_use' => ['type' => 'string'],
				'link_sources' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'chains' => ['type' => 'string'],
				'client_steps' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'client_storage' => [
					'type' => 'object',
					'properties' => [
						'visibility' => ['type' => 'string'],
						'variables' => ['type' => 'string'],
						'consent' => ['type' => 'string'],
						'unavailable' => ['type' => 'string'],
					],
				],
			],
		]);
		$s->add('link-map', static fn (): array => [
			'title' => 'Map of internal links',
			'description' => 'project_id, landings (id, name, URL), edges (from, to, node, anchor, attrs, kind manual|nav|catalog|auto|breadcrumb), truncated.',
			'type' => 'object',
			'properties' => [
				'project_id' => ['type' => ['string', 'null'], 'description' => '?project= filter; null — all projects.'],
				'landings' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'edges' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'truncated' => ['type' => 'boolean'],
			],
		]);
		$s->add('link-report', static fn (): array => [
			'title' => 'Linking report',
			'description' => 'project_id, scope (broken), total, items (orphans: landings without incoming links; broken: links to missing or unpublished landings; stale: pages whose fixed lists differ from now), truncated.',
			'type' => 'object',
			'properties' => [
				'project_id' => ['type' => ['string', 'null'], 'description' => '?project= filter; null — all projects.'],
				'scope' => ['type' => 'string'],
				'total' => ['type' => 'integer'],
				'items' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'truncated' => ['type' => 'boolean'],
			],
		]);
		$s->add('landing-links', static fn (): array => [
			'title' => 'Links of a landing',
			'description' => 'landing_id, incoming and outgoing (published graph), working (targets of the working copy with problems), parent, groups, breadcrumbs (from the parent chain).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'incoming' => ['type' => 'array'],
				'outgoing' => ['type' => 'array'],
				'working' => ['type' => 'array'],
				'parent' => ['type' => ['string', 'null'], 'description' => 'links.parent of the landing (landing id); null — none.'],
				'groups' => ['type' => 'array'],
				'breadcrumbs' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'name' => ['type' => 'string'],
							'landing_id' => ['type' => ['string', 'null']],
						],
					],
				],
			],
		]);
		$s->add('published-item', static fn (): array => [
			'title' => 'Published material',
			'description' => 'A published landing for external use: id, URL, title, description, language, groups, lastmod, image.',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'project_id' => ['type' => ['string', 'null']],
				'url' => ['type' => ['string', 'null']],
				'title' => ['type' => 'string'],
				'description' => ['type' => ['string', 'null']],
				'lang' => ['type' => ['string', 'null']],
				'groups' => ['type' => 'array', 'items' => ['type' => 'string']],
				'lastmod' => ['type' => ['string', 'null']],
				'image' => ['type' => ['string', 'null'], 'description' => 'URL of seo.og.image; null — none.'],
			],
		]);
	}
}
