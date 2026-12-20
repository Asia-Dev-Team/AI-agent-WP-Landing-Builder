<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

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
		$s->add('component-list-item', static fn (): array => [
			'title' => 'Node of the tree (list)',
			'description' => 'A node of the component tree in document order: the node fields (GET /schema/node) with parent and order.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'type' => ['type' => 'string'],
				'children' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'parent' => ['type' => ['null', 'string']],
				'order' => ['type' => ['null', 'integer']],
				'tag' => ['type' => 'string'],
				'anchor' => ['type' => 'string'],
				'attrs' => [
					'type' => 'object',
					'properties' => [
						'aria-labelledby' => ['type' => 'string'],
					],
				],
				'style' => [
					'type' => 'object',
					'properties' => [
						'base' => ['type' => 'object'],
						'bp' => ['type' => 'object'],
						'states' => ['type' => 'object'],
					],
				],
				'props' => [
					'type' => 'object',
					'properties' => [
						'level' => ['type' => 'integer'],
					],
				],
				'content' => [
					'type' => 'object',
					'properties' => [
						'text' => ['type' => 'string'],
						'href' => ['type' => 'string'],
						'media' => ['type' => 'object'],
					],
				],
			],
		]);
		$s->add('component-node', static fn (): array => [
			'title' => 'One node of the tree',
			'description' => 'The node (GET /schema/node) with parent, order, depth, path (ancestor ids); subtree (?subtree=1) — nested nodes; landing_id and revision of the landing.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'type' => ['type' => 'string'],
				'tag' => ['type' => 'string'],
				'content' => [
					'type' => 'object',
					'properties' => [
						'text' => ['type' => 'string'],
					],
				],
				'parent' => ['type' => ['string', 'null'], 'description' => 'Parent node id; null — the root.'],
				'order' => ['type' => ['integer', 'null'], 'description' => 'Position among the siblings; null — the root.'],
				'depth' => ['type' => 'integer'],
				'path' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'subtree' => ['type' => 'array', 'items' => ['type' => 'object']],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
			],
		]);
		$s->add('component-change', static fn (): array => [
			'title' => 'Result of a component operation',
			'description' => 'id (node id), title, landing_id, revision (new revision of the landing — send it in If-Match next time), node (the node after the change), created / deleted (node ids), id_map (old → new ids of copied nodes), warnings; source (copy-to / move-to: the source landing and its revision).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'node' => ['$ref' => 'urn:trl:schema:node'],
				'created' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'deleted' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'id_map' => [
					'type' => 'object',
					'properties' => [
						'note' => ['type' => ['string', 'null']],
					],
				],
				'warnings' => ['type' => 'array'],
				'source' => [
					'type' => ['object', 'null'],
					'properties' => [
						'landing_id' => ['type' => ['string', 'null']],
						'revision' => ['type' => 'integer'],
						'node' => ['type' => 'string'],
						'moved' => ['type' => 'boolean'],
					],
				],
			],
		]);
		$s->add('component-batch-result', static fn (): array => [
			'title' => 'Result of a component batch',
			'description' => 'id, title, landing_id, revision (saved once), results: one per operation in order (the same fields as a single operation).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'results' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'index' => ['type' => 'integer'],
							'op' => ['type' => 'string'],
							'id' => ['type' => 'string'],
							'created' => ['type' => 'array'],
							'deleted' => ['type' => 'array'],
							'id_map' => ['type' => 'object'],
							'warnings' => ['type' => 'array'],
						],
					],
				],
			],
		]);
		$s->add('component-deleted', static fn (): array => [
			'title' => 'Result of deleting a node',
			'description' => 'id, title, landing_id, revision (new revision of the landing), deleted (ids of the removed nodes: the node and its subtree).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'deleted' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
			],
		]);
		$s->add('component-library-saved', static fn (): array => [
			'title' => 'Result of saving to the library',
			'description' => 'id, title, resource (the new resource of type "component"; replace_with_instance — the landing now holds a linked instance).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'resource' => ['$ref' => 'urn:trl:schema:resource'],
			],
		]);
		$s->add('component-registry', static fn (): array => [
			'title' => 'Registry of component types (GET /registry/components)',
			'description' => 'types (id, category base|composite, title, description, tags, default_tag, children rules, content / props / params schemas, roles, behavior, accessibility notes, example node), icons, embed_providers, link_protocols, behaviors, visibility (fields of node.visibility, the schema of a condition of "when"); with ?project= also the library of the project (resources of type component).',
			'type' => 'object',
			'properties' => [
				'types' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'icons' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'embed_providers' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'link_protocols' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'behaviors' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'visibility' => [
					'type' => 'object',
					'properties' => [
						'hidden' => ['type' => 'string'],
						'bp' => ['type' => 'string'],
						'validity' => ['type' => 'string'],
						'initial' => ['type' => 'string'],
						'when' => ['type' => 'string'],
						'actions' => ['type' => 'string'],
						'condition_schema' => ['type' => 'object'],
					],
				],
			],
		]);
		$s->add('component-patch', static fn (): array => [
			'title' => 'Change of a node',
			'type' => ['object', 'array'],
			'description' => 'JSON Merge Patch of the node (null removes a key) or JSON Patch (Content-Type application/json-patch+json; paths relative to the node, e.g. /content/text). Fields — GET /schema/node.',
			'properties' => [
				'name' => ['$ref' => 'urn:trl:schema:node#/properties/name'],
				'role' => ['$ref' => 'urn:trl:schema:node#/properties/role'],
				'tag' => ['$ref' => 'urn:trl:schema:node#/properties/tag'],
				'content' => ['$ref' => 'urn:trl:schema:node#/properties/content'],
				'props' => ['$ref' => 'urn:trl:schema:node#/properties/props'],
				'settings' => ['$ref' => 'urn:trl:schema:node#/properties/settings'],
				'tokens' => ['$ref' => 'urn:trl:schema:node#/properties/tokens'],
				'variables' => ['$ref' => 'urn:trl:schema:node#/properties/variables'],
				'style' => ['$ref' => 'urn:trl:schema:node#/properties/style'],
				'visibility' => ['$ref' => 'urn:trl:schema:node#/properties/visibility'],
				'attrs' => ['$ref' => 'urn:trl:schema:node#/properties/attrs'],
				'classes' => ['$ref' => 'urn:trl:schema:node#/properties/classes'],
				'anchor' => ['$ref' => 'urn:trl:schema:node#/properties/anchor'],
				'actions' => ['$ref' => 'urn:trl:schema:node#/properties/actions'],
				'events' => ['$ref' => 'urn:trl:schema:node#/properties/events'],
				'children' => ['$ref' => 'urn:trl:schema:node#/properties/children'],
				'library' => ['$ref' => 'urn:trl:schema:node#/properties/library'],
			],
		]);
	}
}
