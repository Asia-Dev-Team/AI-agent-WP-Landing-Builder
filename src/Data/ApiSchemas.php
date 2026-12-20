<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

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
		$s->add('resource-types', static fn (): array => [
			'title' => 'Resource types (GET /resources/types)',
			'description' => 'Every shared resource type: type, owner module, description, schema (name of the payload schema) and payload_schema (the schema itself).',
			'type' => 'array',
			'items' => [
				'type' => 'object',
				'properties' => [
					'type' => ['type' => 'string'],
					'module' => ['type' => 'string'],
					'description' => ['type' => ['string', 'null']],
					'schema' => ['type' => 'string'],
					'payload_schema' => ['type' => 'object'],
				],
			],
		]);
		$s->add('resource-draft', static fn (): array => [
			'title' => 'Prepared changes of a resource (draft)',
			'description' => 'id, title, resource_id, revision (current revision of the resource), base_revision (revision the draft was prepared over), stale (the resource changed since), payload (prepared content), changes (field diff against the current revision: op, path, old, value).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'resource_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'base_revision' => ['type' => 'integer'],
				'stale' => ['type' => 'boolean'],
				'payload' => [
					'type' => 'object',
					'properties' => [
						'variables' => [
							'type' => 'object',
							'properties' => [
								'phone' => ['type' => 'object'],
							],
						],
					],
				],
				'changes' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'op' => ['type' => 'string'],
							'path' => ['type' => 'string'],
							'old' => ['type' => 'string'],
							'value' => ['type' => 'string'],
						],
					],
				],
			],
		]);
		$s->add('resource-diff', static fn (): array => [
			'title' => 'Field diff of resource revisions',
			'description' => 'resource_id, from / to (revision numbers, current or draft), changes (op, path, old, value), draft_stale, dependents (who would see the change).',
			'type' => 'object',
			'properties' => [
				'resource_id' => ['type' => ['string', 'null']],
				'title' => ['type' => 'string'],
				'from' => [
					'type' => 'object',
					'properties' => [
						'revision' => ['type' => 'integer'],
					],
				],
				'to' => [
					'type' => 'object',
					'properties' => [
						'draft' => ['type' => 'boolean'],
						'base_revision' => ['type' => 'integer'],
					],
				],
				'changes' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'op' => ['type' => 'string'],
							'path' => ['type' => 'string'],
							'old' => ['type' => 'string'],
							'value' => ['type' => 'string'],
						],
					],
				],
				'draft_stale' => ['type' => 'boolean'],
				'dependents' => [
					'type' => 'object',
					'properties' => [
						'resource_id' => ['type' => ['string', 'null']],
						'revision' => ['type' => 'integer'],
						'working' => ['type' => 'array'],
						'versions' => ['type' => 'array'],
						'resources' => ['type' => 'array'],
					],
				],
			],
		]);
		$s->add('resource-dependents', static fn (): array => [
			'title' => 'Who uses a resource',
			'description' => 'resource_id, revision, working (working copies: pinned revision or following the latest), versions (published and old versions with the revision in their snapshot), resources (other resources referring to it).',
			'type' => 'object',
			'properties' => [
				'resource_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'working' => ['type' => 'array'],
				'versions' => ['type' => 'array'],
				'resources' => ['type' => 'array'],
			],
		]);
		$s->add('resource-revision', static fn (): array => [
			'title' => 'Revision of a resource (history)',
			'description' => 'resource_id, revision, note, created_at, created_by; payload with include_payload=1.',
			'type' => 'object',
			'properties' => [
				'resource_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'note' => ['type' => ['string', 'null']],
				'created_at' => ['type' => ['string', 'null']],
				'created_by' => ['type' => ['integer', 'null']],
				'payload' => ['description' => 'Content of the revision (include_payload=1).'],
			],
		]);
		$s->add('resource-apply-result', static fn (): array => [
			'title' => 'Result of applying prepared changes',
			'description' => 'id, title, resource (the resource with the new revision), previous_revision, revision, follows (working copies that follow the latest revision and now see the change), pinned / unpinned (working copies pinned or released by the request), ignored, published (published pages that keep the old revision until republished).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'resource' => ['$ref' => 'urn:trl:schema:resource'],
				'previous_revision' => ['type' => 'integer'],
				'revision' => ['type' => 'integer'],
				'follows' => ['type' => 'array'],
				'pinned' => ['type' => 'array'],
				'unpinned' => ['type' => 'array'],
				'ignored' => ['type' => 'array'],
				'published' => ['type' => 'array'],
			],
		]);
		$s->add('landing-computed', static fn (): array => [
			'title' => 'Computed state of a landing',
			'description' => 'id, title, landing_id, revision, version_id, mode, computed (the document after inheritance and variables: settings, tokens, variables, tree…), resolve (resource revisions used), next_boundary (next moment a validity period changes the page), dependencies, issues, blocking, sources (explain=1: the source of every value).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'version_id' => ['type' => ['string', 'null'], 'description' => '?version= — the version resolved; null — the working copy.'],
				'mode' => ['type' => 'string'],
				'computed' => [
					'type' => 'object',
					'properties' => [
						'format_version' => ['type' => 'integer'],
						'meta' => ['type' => 'object'],
						'route' => ['type' => 'object'],
						'variables' => ['type' => 'object'],
						'tokens' => ['type' => 'object'],
						'seo' => ['type' => 'object'],
						'indexing' => ['type' => 'object'],
						'tree' => ['type' => 'object'],
						'uses' => ['type' => 'object'],
						'identity' => ['type' => 'object'],
						'settings' => ['type' => 'object'],
						'expiry' => ['type' => 'object'],
						'styles' => ['type' => 'object'],
						'jsonld' => ['type' => 'object'],
						'actions' => ['type' => 'object'],
						'links' => ['type' => 'object'],
						'integrations' => ['type' => 'object'],
						'events' => ['type' => 'object'],
					],
				],
				'resolve' => [
					'type' => 'object',
					'properties' => [
						'mode' => ['type' => 'string'],
						'now' => ['type' => 'string'],
						'next_boundary' => ['type' => ['string', 'null']],
						'expiry' => ['type' => ['object', 'array']],
						'validity' => ['type' => 'array'],
						'hidden_nodes' => ['type' => ['object', 'array'], 'description' => 'Node id → {reason, path}; [] when none.'],
						'removed_nodes' => ['type' => ['object', 'array'], 'description' => 'Every node removed from the tree with a hidden one (its subtree included): node id → id of the hidden node; [] when none.'],
						'pins' => ['type' => ['object', 'array'], 'description' => 'Resource id → pinned revision; [] when none.'],
						'resources' => ['type' => ['object', 'array'], 'description' => 'Resource id → {type, revision} used; [] when none.'],
						'fixed' => ['type' => ['object', 'array']],
					],
				],
				'next_boundary' => ['type' => ['string', 'null'], 'description' => 'Next moment a validity period changes the page; null — none.'],
				'dependencies' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'issues' => [
					'type' => 'object',
					'properties' => [
						'errors' => ['type' => 'array'],
						'warnings' => ['type' => 'array'],
						'info' => ['type' => 'array'],
					],
				],
				'blocking' => ['type' => 'boolean'],
				'sources' => [
					'type' => 'object',
					'properties' => [
						'/settings/actions.url_params' => ['type' => 'object'],
						'/settings/components.base_css' => ['type' => 'object'],
						'/settings/components.heading_checks' => ['type' => 'object'],
						'/settings/components.i18n' => ['type' => 'object'],
						'/settings/components.video_facade' => ['type' => 'object'],
						'/settings/seo.follow' => ['type' => 'object'],
						'/settings/seo.index' => ['type' => 'object'],
						'/settings/seo.jsonld_mode' => ['type' => 'object'],
						'/settings/seo.site_name' => ['type' => 'object'],
						'/settings/seo.sitemap' => ['type' => 'object'],
						'/settings/seo.title_suffix' => ['type' => 'object'],
						'/tokens/brand' => ['type' => 'object'],
						'/tokens/radius' => ['type' => 'object'],
						'/tree/nodes/cta/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/hero/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/img/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/lead/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/main/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/note-2/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/page/settings/components.video_facade' => ['type' => 'object'],
						'/tree/nodes/title/settings/components.video_facade' => ['type' => 'object'],
						'/variables/phone' => ['type' => 'object'],
						'/variables/price' => ['type' => 'object'],
					],
				],
			],
		]);
		$s->add('landing-dependencies', static fn (): array => [
			'title' => 'Dependency map of a landing',
			'description' => 'id, title, landing_id, revision, working (resources with revision used / latest / pinned, media, fonts, linked landings of the working copy), published (the same for the published version), changed_since_published, dependents (who depends on this landing), issues.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'working' => [
					'type' => 'object',
					'properties' => [
						'resources' => [
							'type' => 'array',
							'items' => ['type' => 'object'],
						],
						'fonts' => [
							'type' => 'array',
							'items' => ['type' => 'string'],
						],
						'media' => [
							'type' => 'array',
							'items' => ['type' => 'object'],
						],
						'landings' => ['type' => 'array'],
					],
				],
				'published' => [
					'type' => ['object', 'null'],
					'description' => 'The published version and its dependencies (rows: type, id, revision, context…); null — not published.',
					'properties' => [
						'version_id' => ['type' => 'string'],
						'dependencies' => ['type' => 'array', 'items' => ['type' => 'object']],
					],
				],
				'changed_since_published' => ['type' => 'array'],
				'dependents' => [
					'type' => 'object',
					'properties' => [
						'working' => ['type' => 'array'],
						'published' => ['type' => 'array'],
					],
				],
				'issues' => [
					'type' => 'object',
					'properties' => [
						'errors' => ['type' => 'array'],
						'warnings' => ['type' => 'array'],
						'info' => ['type' => 'array'],
					],
				],
			],
		]);
		$s->add('expiry-report', static fn (): array => [
			'title' => 'Validity report (GET /expiry/report)',
			'description' => 'now, days, horizon, counts, expired / upcoming / pending (data and the components and pages that depend on it), conflicts (visible data vs structured data), conflicts_checked, truncated.',
			'type' => 'object',
			'properties' => [
				'now' => ['type' => 'string'],
				'days' => ['type' => 'integer'],
				'horizon' => ['type' => 'string'],
				'counts' => [
					'type' => 'object',
					'properties' => [
						'expired' => ['type' => 'integer'],
						'upcoming' => ['type' => 'integer'],
						'pending' => ['type' => 'integer'],
						'conflicts' => ['type' => 'integer'],
					],
				],
				'expired' => ['type' => 'array'],
				'upcoming' => ['type' => 'array'],
				'pending' => ['type' => 'array'],
				'conflicts' => ['type' => 'array'],
				'conflicts_checked' => ['type' => 'boolean'],
				'truncated' => ['type' => 'boolean'],
			],
		]);
		$s->add('inheritable-settings', static fn (): array => [
			'title' => 'Inheritable settings (GET /settings/inheritable)',
			'description' => 'levels (constructor → project → landing → section → component), settings (key, levels where it can be set, constructor value, schema, owner module), tokens and variables of the constructor level, timezone.',
			'type' => 'object',
			'properties' => [
				'levels' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'settings' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'key' => ['type' => 'string'],
							'levels' => ['type' => 'array'],
							'value' => ['type' => ['object', 'boolean', 'array', 'string']],
							'schema' => ['type' => 'object'],
							'module' => ['type' => 'string'],
							'description' => ['type' => ['string', 'null']],
							'landing_path' => ['type' => ['null', 'string']],
						],
					],
				],
				'tokens' => ['type' => 'array'],
				'variables' => ['type' => 'array'],
				'timezone' => ['type' => 'string'],
			],
		]);
		$s->add('resource-patch', static fn (): array => [
			'title' => 'Change of a resource',
			'type' => ['object', 'array'],
			'description' => 'JSON Merge Patch over {key, external_id, status, payload} (null removes a key) or JSON Patch (Content-Type application/json-patch+json, paths /payload/…). Makes a new revision; ?note= — the change note.',
			'properties' => [
				'key' => ['$ref' => 'urn:trl:schema:resource-create#/properties/key'],
				'external_id' => ['$ref' => 'urn:trl:schema:resource-create#/properties/external_id'],
				'status' => ['$ref' => 'urn:trl:schema:resource-create#/properties/status'],
				'payload' => ['type' => 'object', 'description' => 'Content by the schema of the resource type (GET /resources/types).'],
			],
			'items' => ['$ref' => 'urn:trl:schema:json-patch'],
		]);
		$s->add('resource-draft-input', static fn (): array => [
			'title' => 'Prepared changes of a resource',
			'type' => 'object',
			'required' => ['payload'],
			'additionalProperties' => false,
			'properties' => [
				'payload' => ['type' => 'object', 'description' => 'The whole prepared content, by the schema of the resource type (GET /resources/types).'],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('resource-draft-patch', static fn (): array => [
			'title' => 'Patch of prepared changes',
			'type' => ['object', 'array'],
			'description' => 'JSON Merge Patch over the payload (over the draft, or over the current payload when there is no draft) or JSON Patch (application/json-patch+json, paths inside the payload). ?note= — the change note.',
		]);
	}
}
