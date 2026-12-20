<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Variables;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * JSON Schemas of the Resolve part (urn:trl:schema:<name>) and its document sections
 * (settings, tokens, variables, expiry, uses). Node fields `settings`, `tokens`, `variables` (Components module)
 * and project `data.settings` (Data store) reference settings-map / tokens-map / variables-map; node
 * `visibility.validity` — validity; node `library` — library-link.
 */
final class Schemas
{
	public const P = SchemaRegistry::ID_PREFIX;
	public const RESOURCE_ID = '^res_[0-7][0-9a-hjkmnp-tv-z]{25}$';
	public const VAR_NAME = '^[A-Za-z_][A-Za-z0-9_]{0,63}$';
	public const TOKEN_NAME = '^[A-Za-z0-9_-]{1,100}$';

	public static function register(SchemaRegistry $s, Document $doc, InheritableRegistry $registry): void
	{
		$s->formats()->register('trl-moment', static fn (string $v): bool => Validity::isMoment($v));
		$s->formats()->register('trl-timezone', static fn (string $v): bool => Validity::isTimezone($v));

		$moment = ['type' => ['string', 'null'], 'format' => 'trl-moment', 'description' => 'RFC 3339 with an offset ("2026-12-31T18:00:00+07:00"), a local date-time in tz ("2026-12-31T18:00") or a date ("2026-12-31"; as "to" the whole day is included).'];
		$tz = ['type' => ['string', 'null'], 'format' => 'trl-timezone', 'description' => 'IANA time zone, e.g. "Europe/Berlin"; absent — the default data.timezone.'];

		$s->add('off', [
			'title' => 'Explicitly disabled value',
			'description' => '{"$off": true} disables an inherited value at this level and below (until a lower level sets its own value).',
			'type' => 'object',
			'required' => ['$off'],
			'properties' => ['$off' => ['const' => true]],
			'additionalProperties' => false,
		]);
		$s->add('var-reference', [
			'title' => 'Typed variable reference',
			'description' => '{"$var": "price"} or {"$var": "contacts.phone"} — the whole value is replaced by the variable value keeping its type; "$default" — used when the variable is missing or disabled. System values: page.url, page.path, page.lang, page.region, page.locale, page.title, page.id, project.name, project.id.',
			'type' => 'object',
			'required' => ['$var'],
			'properties' => ['$var' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200], '$default' => []],
			'additionalProperties' => false,
		]);
		$s->add('template-string', [
			'title' => 'String with placeholders',
			'description' => 'A string with {{var.name}}, {{var.obj.field}}, {{page.url}}, {{project.name}} placeholders; "\\{{" is a literal "{{".',
			'type' => 'string',
			'pattern' => '\{\{',
		]);
		$s->add('validity', [
			'title' => 'Validity window',
			'description' => 'When a value or element is valid. Window [from, to). Outside it on_expire applies: keep — stays (warning), fallback — the fallback value (for a node: the id of the node shown instead), hide — hidden. Default rule: keep for values, hide for nodes.',
			'type' => 'object',
			'properties' => [
				'from' => $moment,
				'to' => $moment,
				'tz' => $tz,
				'on_expire' => ['enum' => [Validity::KEEP, Validity::FALLBACK, Validity::HIDE, null]],
				'fallback' => ['description' => 'Reserve value (variables, timed values) or node id (nodes).'],
			],
			'additionalProperties' => false,
		]);
		$s->add('timed-value', [
			'title' => 'Value with its own validity window',
			'description' => '{"$value": X, "$validity": {from, to, tz, on_expire, fallback}} — anywhere a module schema allows it (prices, offers, JSON-LD fields).',
			'type' => 'object',
			'required' => ['$value', '$validity'],
			'properties' => ['$value' => [], '$validity' => ['$ref' => self::P . 'validity']],
			'additionalProperties' => false,
		]);
		$s->add('variable', [
			'title' => 'Variable definition',
			'description' => 'Typed variable. value may use other variables ({{var.x}} in strings, {"$var": "x"}). image — a media reference {"attachment": <id>, …}; ref — {"kind": "resource|landing|node|version|template", "id": "…"}.',
			'type' => 'object',
			'required' => ['type'],
			'properties' => [
				'type' => ['enum' => Variables::TYPES],
				'value' => ['description' => 'The value (typed by "type"). null or absent — no value.'],
				'validity' => ['$ref' => self::P . 'validity'],
				'description' => ['type' => 'string', 'maxLength' => 1000],
			],
			'additionalProperties' => false,
		]);
		$s->add('variables-map', [
			'title' => 'Variables',
			'description' => 'name => definition, or {"$off": true} to disable an inherited variable. Names: letters, digits, "_" (not var, page, project, param).',
			'type' => 'object',
			'propertyNames' => ['pattern' => self::VAR_NAME, 'not' => ['enum' => Variables::RESERVED]],
			'additionalProperties' => ['anyOf' => [['$ref' => self::P . 'off'], ['$ref' => self::P . 'variable']]],
		]);
		if (!$s->has('tokens-map')) {
			// Shared with the Style module (it relies on this one): name → value, or a group of tokens
			// ({"color": {"primary": "#06f"}} → --color-primary); values by Style's token-value when it is loaded.
			$s->add('tokens-map', static function () use ($s): array {
				$value = $s->has('token-value') ? ['$ref' => self::P . 'token-value'] : ['type' => ['string', 'number'], 'description' => 'CSS value of the token.'];
				return [
					'title' => 'Design tokens',
					'description' => 'name → CSS value (custom property --<name>), a group of tokens ({"color": {"primary": "#06f"}} → --color-primary), {"$off": true} — explicitly unset, {"$var": …} or a string with {{var.…}}. Names: letters, digits, "-", "_".',
					'type' => 'object',
					'propertyNames' => ['pattern' => self::TOKEN_NAME],
					'additionalProperties' => ['anyOf' => [['$ref' => self::P . 'off'], ['$ref' => self::P . 'var-reference'], ['$ref' => self::P . 'template-string'], $value, ['$ref' => self::P . 'tokens-map']]],
				];
			});
		}
		$s->add('settings-map', static function () use ($registry): array {
			$props = [];
			foreach ($registry->all() as $key => $p) {
				$props[$key] = [
					'anyOf' => [['$ref' => self::P . 'off'], ['$ref' => self::P . 'var-reference'], ['$ref' => self::P . 'template-string'], $p['schema']],
					'description' => $p['description'] . ' Levels: constructor, ' . implode(', ', $p['levels']) . '.',
				];
			}
			return [
				'title' => 'Inheritable settings',
				'description' => 'key => own value, or {"$off": true}; an absent key is inherited; remove the key to reset. Keys and levels: GET /settings/inheritable.',
				'type' => 'object',
				'properties' => $props,
				'additionalProperties' => false,
			];
		});
		$s->add('uses', [
			'title' => 'Shared resources the landing uses',
			'description' => 'resources: {<resource id>: {revision?}} — design and variables resources form the project level of inheritance in this order; "revision" pins a revision (absent — the latest one). Pins apply to every reference to the resource (linked components, fonts…).',
			'type' => 'object',
			'properties' => [
				'resources' => [
					'type' => 'object',
					'propertyNames' => ['pattern' => self::RESOURCE_ID],
					'additionalProperties' => [
						'type' => 'object',
						'properties' => [
							'revision' => ['type' => 'integer', 'minimum' => 1],
							'note' => ['type' => 'string', 'maxLength' => 500],
						],
						'additionalProperties' => false,
					],
				],
			],
			'additionalProperties' => false,
		]);
		$s->add('expiry', [
			'title' => 'Validity of the landing',
			'description' => 'Window of the whole page; after "to" the rule on_expire applies to the published page (in the request handler and by POST /expiry/run): keep, unpublish_404, unpublish_410, redirect (replacement — path or URL, redirect_status), publish_version (replacement — version id).',
			'type' => 'object',
			'properties' => [
				'from' => $moment,
				'to' => $moment,
				'tz' => $tz,
				'on_expire' => ['enum' => [...Resolver::LANDING_EXPIRY_RULES, null]],
				'replacement' => ['type' => ['string', 'null'], 'maxLength' => 2048],
				'redirect_status' => ['enum' => [301, 302, 307, 308, null]],
			],
			'additionalProperties' => false,
		]);
		$s->add('library-link', [
			'title' => 'Library link of a node',
			'description' => 'ref — component resource; mode linked (expanded by the Resolver at the revision that applies) or copy (already expanded); params — values of the component parameters; overrides — "<node id in the component>" => JSON Merge Patch of that node.',
			'type' => 'object',
			'required' => ['ref', 'mode'],
			'properties' => [
				'ref' => ['type' => 'string', 'pattern' => self::RESOURCE_ID],
				'mode' => ['enum' => ['linked', 'copy']],
				'params' => ['type' => 'object'],
				'overrides' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
			],
			'additionalProperties' => false,
		]);

		// Resource API bodies
		$s->add('resource-create', [
			'title' => 'Create a resource',
			'type' => 'object',
			'required' => ['project_id', 'type', 'payload'],
			'properties' => [
				'project_id' => ['type' => 'string', 'pattern' => '^prj_[0-7][0-9a-hjkmnp-tv-z]{25}$'],
				'type' => ['type' => 'string', 'description' => 'Resource type, see GET /resources/types.'],
				'key' => ['type' => ['string', 'null'], 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$', 'description' => 'Stable identifier inside the project and type.'],
				'external_id' => ['type' => ['string', 'null'], 'minLength' => 1, 'maxLength' => 191],
				'status' => ['enum' => ResourceStore::STATUSES],
				'payload' => ['description' => 'Content, by the schema of the type (GET /schema/resource-<type>).'],
				'note' => ['type' => 'string', 'maxLength' => 2000],
			],
			'additionalProperties' => false,
		]);
		$s->add('resource-put', [
			'title' => 'Replace a resource (new revision)',
			'type' => 'object',
			'required' => ['payload'],
			'properties' => [
				'key' => ['type' => ['string', 'null'], 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$'],
				'external_id' => ['type' => ['string', 'null'], 'maxLength' => 191],
				'status' => ['enum' => ResourceStore::STATUSES],
				'payload' => [],
				'note' => ['type' => 'string', 'maxLength' => 2000],
				'id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'project_id' => ['type' => 'string'], 'revision' => ['type' => 'integer'],
				'title' => [], 'draft' => [], 'created_at' => [], 'updated_at' => [], 'created_by' => [], 'updated_by' => [],
			],
			'additionalProperties' => false,
		]);
		$s->add('resource-apply', [
			'title' => 'Apply prepared changes',
			'type' => 'object',
			'properties' => [
				'note' => ['type' => 'string', 'maxLength' => 2000],
				'landings' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Working copies that take the new revision (default: all that follow the latest one; pinned ones listed here are unpinned).'],
				'pin_others' => ['type' => 'boolean', 'description' => 'Pin the working copies that are not listed on the previous revision.'],
			],
			'additionalProperties' => false,
		]);
		$s->add('resource-rollback', [
			'title' => 'Roll back to a revision',
			'type' => 'object',
			'required' => ['revision'],
			'properties' => ['revision' => ['type' => 'integer', 'minimum' => 1], 'note' => ['type' => 'string', 'maxLength' => 2000]],
			'additionalProperties' => false,
		]);
		$s->add('resource-duplicate', [
			'title' => 'Duplicate a resource',
			'type' => 'object',
			'properties' => [
				'key' => ['type' => ['string', 'null'], 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$'],
				'external_id' => ['type' => ['string', 'null'], 'maxLength' => 191],
				'project_id' => ['type' => 'string', 'pattern' => '^prj_[0-7][0-9a-hjkmnp-tv-z]{25}$'],
				'status' => ['enum' => ResourceStore::STATUSES],
				'note' => ['type' => 'string', 'maxLength' => 2000],
			],
			'additionalProperties' => false,
		]);
		$s->add('resource-export', [
			'title' => 'Exported resource',
			'type' => 'object',
			'required' => ['resource_format', 'resource'],
			'properties' => [
				'resource_format' => ['const' => 1],
				'exported_at' => ['type' => 'string'],
				'resource' => [
					'type' => 'object',
					'required' => ['type', 'payload'],
					'properties' => [
						'source_id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'key' => ['type' => ['string', 'null']],
						'external_id' => ['type' => ['string', 'null']], 'status' => ['enum' => ResourceStore::STATUSES],
						'revision' => ['type' => 'integer'], 'payload' => [],
					],
				],
				'revisions' => ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['payload']]],
			],
		]);
		$s->add('resource-import', [
			'title' => 'Import a resource',
			'type' => 'object',
			'required' => ['project_id', 'data'],
			'properties' => [
				'project_id' => ['type' => 'string', 'pattern' => '^prj_[0-7][0-9a-hjkmnp-tv-z]{25}$'],
				'data' => ['$ref' => self::P . 'resource-export'],
				'key' => ['type' => ['string', 'null'], 'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,190}$'],
				'external_id' => ['type' => ['string', 'null'], 'maxLength' => 191],
				'keep_history' => ['type' => 'boolean', 'description' => 'The exported revisions become the history (renumbered from 1).'],
				'note' => ['type' => 'string', 'maxLength' => 2000],
			],
			'additionalProperties' => false,
		]);
		$s->add('resource', [
			'title' => 'Shared resource',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'external_id' => ['type' => ['string', 'null']],
				'project_id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'key' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'], 'payload' => [],
				'draft' => ['type' => ['object', 'null'], 'properties' => ['payload' => [], 'base_revision' => ['type' => 'integer'], 'stale' => ['type' => 'boolean']]],
				'status' => ['enum' => ResourceStore::STATUSES],
				'created_at' => ['type' => ['string', 'null']], 'updated_at' => ['type' => ['string', 'null']],
				'created_by' => ['type' => 'integer'], 'updated_by' => ['type' => 'integer'],
			],
		]);

		// Document sections
		$doc->section('settings', ['$ref' => self::P . 'settings-map'], [], 'data', 'Landing-level overrides of inheritable settings (constructor → project → landing → nodes).');
		if (!$doc->hasSection('tokens')) {
			$doc->section('tokens', ['$ref' => self::P . 'tokens-map'], [], 'data', 'Landing-level design tokens (override project design resources and constructor tokens).');
		}
		$doc->section('variables', ['$ref' => self::P . 'variables-map'], [], 'data', 'Landing-level variables (override project variables resources and constructor variables).');
		$doc->section('expiry', ['$ref' => self::P . 'expiry'], [], 'data', 'Validity window of the landing and the rule after it ends.');
		$doc->section('uses', ['$ref' => self::P . 'uses'], ['resources' => []], 'data', 'Shared resources the landing uses, with optional pinned revisions.');
	}

	/** Payload schema of the `variables` resource type. */
	public static function variablesResource(): array
	{
		return [
			'type' => 'object',
			'required' => ['variables'],
			'properties' => [
				'description' => ['type' => 'string', 'maxLength' => 2000],
				'variables' => ['$ref' => self::P . 'variables-map'],
			],
			'additionalProperties' => false,
		];
	}
}
