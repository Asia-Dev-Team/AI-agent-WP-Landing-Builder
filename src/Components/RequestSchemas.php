<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Components\Api\ComponentsController;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/** JSON Schemas of the component API request bodies (served by GET /schema/{name}, used by OpenAPI). */
final class RequestSchemas
{
	/** @return array<string, array> */
	public static function all(): array
	{
		$nodeId = ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,63}$'];
		$index = ['type' => 'integer', 'minimum' => 0, 'description' => 'Position among the children (0 — first; absent — last).'];
		$note = ['type' => 'string', 'maxLength' => 2000, 'description' => 'Note for the journal.'];
		$spec = [
			'type' => 'object',
			'description' => 'Node to create: node fields (id optional — derived from the parent and role/type), "children" — nested node objects, "params" — parameters of a composite type (expanded into base nodes when children are absent).',
			'properties' => ['type' => ['type' => 'string'], 'params' => ['type' => 'object'], 'children' => ['type' => 'array', 'items' => ['type' => 'object']]],
			'required' => ['type'],
		];
		$fromLibrary = [
			'type' => 'object',
			'required' => ['ref'],
			'additionalProperties' => false,
			'properties' => [
				'ref' => ['type' => 'string', 'pattern' => '^res_[0-7][0-9a-hjkmnp-tv-z]{25}$', 'description' => 'Component resource of the same project.'],
				'mode' => ['enum' => ['copy', 'linked'], 'description' => 'copy — independent copy (parameters substituted now); linked — instance managed centrally by the resource.'],
				'revision' => ['type' => 'integer', 'minimum' => 1, 'description' => 'copy: revision to copy; linked: pin the landing to this revision (uses.resources).'],
				'params' => ['type' => 'object'],
				'overrides' => ['type' => 'object', 'description' => 'linked: "<node id in the component>" → merge patch.'],
				'id' => $nodeId,
				'name' => ['type' => 'string', 'maxLength' => 200],
			],
		];
		return [
			'component-create' => [
				'title' => 'Create a component',
				'type' => 'object',
				'properties' => ['parent' => $nodeId + ['description' => 'Parent node (default — the root).'], 'index' => $index, 'node' => $spec, 'from_library' => $fromLibrary, 'note' => $note],
				'oneOf' => [['required' => ['node']], ['required' => ['from_library']]],
			],
			'component-move' => ['title' => 'Move / duplicate a component', 'type' => 'object', 'properties' => ['parent' => $nodeId, 'index' => $index, 'note' => $note]],
			'component-transfer' => [
				'title' => 'Copy / move a component to another landing',
				'type' => 'object',
				'required' => ['landing'],
				'properties' => [
					'landing' => ['type' => 'string', 'pattern' => '^' . ComponentsController::LANDING . '$'],
					'target_revision' => ['type' => 'integer', 'description' => 'Current revision of the target landing (required when api.require_if_match).'],
					'parent' => $nodeId, 'index' => $index,
					'copy_refs' => ['type' => 'boolean', 'description' => 'Copy actions/events used by the nodes into the target landing when it lacks them.'],
					'note' => $note,
				],
			],
			'component-group' => ['title' => 'Group components', 'type' => 'object', 'required' => ['nodes'], 'properties' => ['nodes' => ['type' => 'array', 'minItems' => 1, 'items' => $nodeId], 'node' => ['type' => 'object', 'description' => 'The new container (default {"type": "group", "tag": "div"}).'], 'note' => $note]],
			'component-library-save' => [
				'title' => 'Save to the library',
				'type' => 'object',
				'properties' => [
					'nodes' => ['type' => 'array', 'items' => $nodeId, 'description' => 'More sibling nodes saved together (a group).'],
					'title' => ['type' => 'string', 'maxLength' => 200], 'description' => ['type' => 'string', 'maxLength' => 5000],
					'key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$'], 'external_id' => ['type' => 'string', 'maxLength' => 191],
					'params' => ['type' => 'object', 'description' => 'Parameter definitions {name: {type, default, required, description}} used as {{param.name}} / {"$param": "name"} in the nodes.'],
					'replace_with_instance' => ['type' => 'boolean', 'description' => 'Replace the saved nodes with a linked instance of the new component.'],
					'note' => $note,
				],
			],
			'component-batch' => [
				'title' => 'Batch of component operations',
				'type' => 'object',
				'required' => ['operations'],
				'properties' => [
					'operations' => ['type' => 'array', 'minItems' => 1, 'items' => [
						'type' => 'object',
						'required' => ['op'],
						'properties' => [
							'op' => ['enum' => ComponentsController::BATCH_OPS],
							'id' => $nodeId, 'parent' => $nodeId, 'index' => $index,
							'node' => ['type' => 'object'], 'from_library' => $fromLibrary,
							'patch' => ['type' => 'array', 'description' => 'patch: JSON Patch relative to the node.'],
							'merge' => ['type' => 'object', 'description' => 'patch: JSON Merge Patch of the node.'],
							'nodes' => ['type' => 'array', 'items' => $nodeId],
							'confirm' => ['type' => 'string', 'description' => 'delete: equal to id.'],
						],
					]],
					'note' => $note,
				],
			],
		];
	}
}
