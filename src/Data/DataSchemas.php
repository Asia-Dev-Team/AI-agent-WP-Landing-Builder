<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * JSON Schemas of projects, landings (records) and templates, and the "meta" section of the landing
 * document. Descriptions are for the agent (English); GET /schema/{name} serves them.
 */
final class DataSchemas
{
	public const TEMPLATE_FORMAT = 1;

	/** BCP 47 language tag (RFC 5646, without grandfathered tags). */
	public const BCP47 = '^([A-Za-z]{2,3}(-[A-Za-z]{3}){0,3}|[A-Za-z]{5,8})(-[A-Za-z]{4})?(-([A-Za-z]{2}|[0-9]{3}))?(-([A-Za-z0-9]{5,8}|[0-9][A-Za-z0-9]{3}))*(-[0-9A-WY-Za-wy-z](-[A-Za-z0-9]{2,8})+)*(-[xX](-[A-Za-z0-9]{1,8})+)?$';

	/** ISO 3166-1 alpha-2 country or UN M.49 area code. */
	public const REGION = '^([A-Z]{2}|[0-9]{3})$';

	public const LOCALE = '^[a-z]{2,3}(_[A-Z][a-z]{3})?(_([A-Z]{2}|[0-9]{3}))?$';

	public const META_DEFAULT = ['name' => '', 'lang' => 'ru', 'dir' => 'ltr', 'locale' => 'ru_RU'];

	public static function id(string $prefix): array
	{
		return ['type' => 'string', 'pattern' => '^' . $prefix . '_[0-7][0-9a-hjkmnp-tv-z]{25}$'];
	}

	public static function externalId(): array
	{
		return [
			'type' => ['string', 'null'],
			'minLength' => 1,
			'maxLength' => 191,
			'pattern' => '^[^\x00-\x1F\x7F]+$',
			'description' => 'External ID of the agent (unique per entity type); null — none.',
		];
	}

	public static function name(string $what): array
	{
		return ['type' => 'string', 'minLength' => 1, 'maxLength' => 255, 'pattern' => '\S', 'description' => "Internal name of the {$what}."];
	}

	public static function note(): array
	{
		return ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'];
	}

	/** Schema of the "meta" document section. */
	public static function meta(): array
	{
		return [
			'type' => 'object',
			'required' => ['lang'],
			'additionalProperties' => false,
			'properties' => [
				'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Internal name of the landing; mirrors the landing record field "name" (changing it renames the landing).'],
				'lang' => ['type' => 'string', 'maxLength' => 20, 'pattern' => self::BCP47, 'description' => 'Content language, a BCP 47 tag: "ru", "en", "pt-BR", "zh-Hans". Copied to the landing record field "lang" on save.'],
				'region' => ['type' => 'string', 'pattern' => self::REGION, 'description' => 'Target region: ISO 3166-1 alpha-2 country ("TH", "RU") or UN M.49 area ("150" — Europe). Copied to the landing record field "region" on save; absent — no region.'],
				'dir' => ['enum' => ['ltr', 'rtl'], 'description' => 'Text direction of the page (<html dir>).'],
				'locale' => ['type' => 'string', 'pattern' => self::LOCALE, 'description' => 'Locale for formats and og:locale, e.g. "ru_RU", "en_US".'],
				'title_internal' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Optional internal title for lists and reports (not shown on the page).'],
			],
		];
	}

	public static function register(SchemaRegistry $s): void
	{
		$ref = static fn (string $name): array => ['$ref' => SchemaRegistry::ID_PREFIX . $name];
		$parts = ['type' => 'array', 'items' => $ref('template-part'), 'uniqueItems' => true, 'minItems' => 1];
		$date = ['type' => ['string', 'null'], 'format' => 'date-time'];
		$user = ['type' => 'integer', 'description' => 'WordPress user ID (0 — system).'];

		if (!$s->has('json-patch')) {
			$s->add('json-patch', [
				'title' => 'JSON Patch (RFC 6902)',
				'description' => 'Send with Content-Type: application/json-patch+json. Paths are JSON Pointers into the target.',
				'type' => 'array',
				'items' => [
					'type' => 'object',
					'required' => ['op', 'path'],
					'properties' => [
						'op' => ['enum' => JsonPatch::OPS],
						'path' => ['type' => 'string', 'format' => 'json-pointer'],
						'from' => ['type' => 'string', 'format' => 'json-pointer'],
						'value' => true,
					],
					'additionalProperties' => false,
				],
			]);
		}

		$s->add('template-part', [
			'title' => 'Template part',
			'description' => 'structure — tree (node ids, types, hierarchy, tags, roles, attributes, visibility, node settings, library links), document settings, meta lang/region/dir/locale; content — node content and props; styles — tokens, styles section, node style/tokens/classes; media — media references (objects with "attachment"), without it they are removed; variables — variables section and node variables; seo — seo (without canonical) and indexing; jsonld; actions — actions section and node actions; events — events section and node events; integrations — integrations section (connections are dropped when the landing is created in another project). Never part of a template: route (public path), seo.canonical, meta.name, links, expiry, external IDs.',
			'enum' => TemplateParts::PARTS,
		]);

		// ---------------------------------------------------------------- projects

		$s->add('project-data', static function () use ($s): array {
			$settings = $s->has('settings-map')
				? ['$ref' => SchemaRegistry::ID_PREFIX . 'settings-map']
				: ['type' => 'object'];
			return [
				'title' => 'Project data',
				'type' => 'object',
				'additionalProperties' => false,
				'properties' => [
					'settings' => $settings + ['description' => 'Project-level overrides of the constructor defaults, inherited by the project\'s landings ("constructor → project → landing → section → component").'],
					'publish' => ['type' => 'object', 'description' => 'Shared publishing parameters of the project (free-form object read by the lifecycle, routing and SEO modules).'],
				],
			];
		});

		$projectFields = [
			'name' => self::name('project'),
			'status' => ['enum' => ProjectStore::STATUSES, 'description' => 'active | archived (archived — kept for history, still editable).'],
			'external_id' => self::externalId(),
			'data' => $ref('project-data'),
		];

		$s->add('project', [
			'title' => 'Project',
			'description' => 'Container of landings and shared resources of one project. Shared variables, design sets, structured entities and integration settings are resources (GET /resources?project=), media — GET /media?project=.',
			'type' => 'object',
			'properties' => [
				'id' => self::id('prj'),
				'title' => ['type' => 'string', 'description' => '"<name> · <id>".'],
			] + $projectFields + [
				'revision' => ['type' => 'integer', 'description' => 'Revision; send it in If-Match to change or delete.'],
				'created_at' => $date,
				'updated_at' => $date,
				'created_by' => $user,
				'updated_by' => $user,
				'counts' => [
					'type' => 'object',
					'properties' => ['landings' => ['type' => 'integer'], 'templates' => ['type' => 'integer'], 'resources' => ['type' => 'integer'], 'media' => ['type' => 'integer']],
				],
			],
		]);

		$s->add('project-create', [
			'title' => 'New project / full replacement (PUT)',
			'description' => 'PUT replaces name, status and data (absent status — active, absent data — empty); external_id changes only when the key is present.',
			'type' => 'object',
			'required' => ['name'],
			'additionalProperties' => false,
			'properties' => $projectFields + ['note' => self::note()],
		]);

		$s->add('project-patch', [
			'title' => 'Project change (PATCH)',
			'description' => 'JSON Merge Patch (RFC 7396, Content-Type application/json or application/merge-patch+json; null removes a key) or JSON Patch (RFC 6902, Content-Type application/json-patch+json) over {name, status, external_id, data}. The result is validated as a whole. Change note — ?note=.',
			'type' => ['object', 'array'],
		]);

		$s->add('project-duplicate', [
			'title' => 'Project copy',
			'description' => 'Copies name (with data.copy_suffix), status and data. include (or ?include=resources,templates,media): resources — copies of the shared resources with new IDs; templates — copies of the project templates (references to copied resources re-pointed); media — bind the project media to the copy as well. Landings are not copied.',
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'name' => self::name('copy'),
				'status' => $projectFields['status'],
				'external_id' => self::externalId(),
				'include' => ['type' => 'array', 'items' => ['enum' => ProjectStore::INCLUDE], 'uniqueItems' => true],
				'note' => self::note(),
			],
		]);

		// ---------------------------------------------------------------- landings

		$s->add('landing', [
			'title' => 'Landing',
			'description' => 'Landing record and its working copy. The document is the full editable state; publication works on versions (module lifecycle). A new landing is always a draft.',
			'type' => 'object',
			'properties' => [
				'id' => self::id('lnd'),
				'title' => ['type' => 'string', 'description' => '"<name> · <id>".'],
				'external_id' => self::externalId(),
				'project_id' => self::id('prj'),
				'post_id' => ['type' => ['integer', 'null'], 'description' => 'Anchor post of the hidden post type trl_landing (media, Recrawler); null until it is created after the commit.'],
				'name' => ['type' => 'string', 'description' => 'Internal name (= document meta.name).'],
				'lang' => ['type' => 'string', 'description' => 'From document meta.lang.'],
				'region' => ['type' => ['string', 'null'], 'description' => 'From document meta.region.'],
				'status' => ['enum' => LandingStore::STATUSES, 'description' => 'draft | published | unpublished | archived — changed by publication commands, not by edits.'],
				'revision' => ['type' => 'integer', 'description' => 'Revision of the working copy; every edit of the document, name or external_id adds one. Send it in If-Match.'],
				'published_version_id' => ['type' => ['string', 'null']],
				'live_route_id' => ['type' => ['string', 'null'], 'description' => 'Route serving the published version.'],
				'working_route_id' => ['type' => ['string', 'null'], 'description' => 'Path reserved by the working copy.'],
				'created_at' => $date,
				'updated_at' => $date,
				'published_at' => $date,
				'created_by' => $user,
				'updated_by' => $user,
				'document' => $ref(Document::SCHEMA_NAME),
			],
		]);

		$s->add('landing-create', [
			'title' => 'New landing',
			'description' => 'Full landing in one request: the document may contain every section (tree, styles, seo, jsonld, actions, events…); missing sections get their defaults, missing meta lang/dir/locale/region — data.new_landing_meta. Media are referenced by attachment IDs uploaded before. Status — draft.',
			'type' => 'object',
			'required' => ['project_id', 'name'],
			'additionalProperties' => false,
			'properties' => [
				'project_id' => self::id('prj'),
				'name' => self::name('landing'),
				'external_id' => self::externalId(),
				'document' => ['type' => 'object', 'description' => 'Landing document (schema landing-document). format_version may be omitted.'],
				'note' => self::note(),
			],
		]);

		$s->add('landing-put', [
			'title' => 'Landing full replacement (PUT)',
			'description' => 'Replaces the whole document (missing sections get their defaults). name — renames (otherwise taken from document meta.name, or kept); external_id changes only when the key is present.',
			'type' => 'object',
			'required' => ['document'],
			'additionalProperties' => false,
			'properties' => [
				'document' => ['type' => 'object', 'description' => 'Landing document (schema landing-document).'],
				'name' => self::name('landing'),
				'external_id' => self::externalId(),
				'note' => self::note(),
			],
		]);

		$s->add('landing-patch', [
			'title' => 'Landing change (PATCH)',
			'description' => 'Change only what is needed: JSON Patch (RFC 6902, Content-Type application/json-patch+json), e.g. [{"op":"replace","path":"/tree/nodes/hero-title/content/text","value":"…"}], or JSON Merge Patch (RFC 7396, other JSON content types) over the document: null removes a key = resets an override. Paths are JSON Pointers into the document. A failing patch changes nothing. Change note — ?note=.',
			'type' => ['object', 'array'],
		]);

		$s->add('landing-duplicate', [
			'title' => 'Landing copy',
			'description' => 'Copy with a new ID as a draft; node IDs are kept. Not copied: external_id, public path (route), canonical. Into another project of the same site: references to resources of the source project, analytics connections and links are dropped (listed in "dropped").',
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'name' => self::name('copy'),
				'external_id' => self::externalId(),
				'project_id' => self::id('prj'),
				'note' => self::note(),
			],
		]);

		$s->add('landing-from-template', [
			'title' => 'New landing from a template',
			'description' => 'Selective transfer: parts — a subset of the template parts (default — all of them). Never transferred: IDs of other objects, public path, canonical, external_id, analytics connections of another project, resources of another project; everything dropped is listed in the response field "dropped". overrides — JSON Merge Patch applied to the resulting document.',
			'type' => 'object',
			'required' => ['template_id', 'project_id', 'name'],
			'additionalProperties' => false,
			'properties' => [
				'template_id' => self::id('tpl'),
				'project_id' => self::id('prj'),
				'name' => self::name('landing'),
				'external_id' => self::externalId(),
				'parts' => $parts,
				'overrides' => ['type' => 'object', 'description' => 'JSON Merge Patch over the document built from the template.'],
				'note' => self::note(),
			],
		]);

		// ---------------------------------------------------------------- templates

		$templateFields = [
			'name' => self::name('template'),
			'external_id' => self::externalId(),
			'project_id' => ['type' => ['string', 'null'], 'pattern' => '^prj_[0-7][0-9a-hjkmnp-tv-z]{25}$', 'description' => 'Owner project; null — shared by all projects.'],
			'parts' => $parts + ['description' => 'Composition chosen by the agent.'],
			'payload' => [
				'type' => 'object',
				'additionalProperties' => false,
				'properties' => [
					'document' => ['type' => 'object', 'description' => 'Partial landing document (sections of schema landing-document): only the data of the template parts. format_version may be omitted.'],
				],
			],
		];
		// Responses: the payload document is normalized by the document schema (empty objects as {}).
		$templatePayloadOut = ['type' => 'object', 'properties' => ['document' => $ref(Document::SCHEMA_NAME) + ['description' => 'Partial landing document: only the data of the template parts.']]];

		$s->add('template', [
			'title' => 'Template',
			'description' => 'Reusable composition of landing data. payload is returned by GET /templates/{id} and with ?include=payload in lists.',
			'type' => 'object',
			'properties' => [
				'id' => self::id('tpl'),
				'title' => ['type' => 'string'],
			] + ['payload' => $templatePayloadOut] + $templateFields + [
				'source' => [
					'type' => ['object', 'null'],
					'description' => 'Where the template came from: {landing_id, project_id, landing_revision} or {imported_from} — informational.',
				],
				'revision' => ['type' => 'integer'],
				'created_at' => $date,
				'updated_at' => $date,
				'created_by' => $user,
				'updated_by' => $user,
			],
		]);

		$s->add('template-create', [
			'title' => 'New template',
			'description' => 'Either from_landing (the working copy of a landing; parts — what to keep; project_id — the landing project (default) or null for a shared template) or payload.document (partial landing document; data of parts not listed is removed). parts default — data.template_default_parts.',
			'type' => 'object',
			'required' => ['name'],
			'additionalProperties' => false,
			'properties' => $templateFields + [
				'from_landing' => self::id('lnd'),
				'note' => self::note(),
			],
		]);

		$s->add('template-put', [
			'title' => 'Template full replacement (PUT)',
			'description' => 'Replaces name, parts and payload; project_id and external_id change only when the key is present.',
			'type' => 'object',
			'required' => ['name', 'parts', 'payload'],
			'additionalProperties' => false,
			'properties' => $templateFields + ['note' => self::note()],
		]);

		$s->add('template-patch', [
			'title' => 'Template change (PATCH)',
			'description' => 'JSON Merge Patch or JSON Patch (by Content-Type) over {name, external_id, project_id, parts, payload}. Data of parts not listed in parts is removed from the payload. Change note — ?note=.',
			'type' => ['object', 'array'],
		]);

		$s->add('template-duplicate', [
			'title' => 'Template copy',
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'name' => self::name('copy'),
				'external_id' => self::externalId(),
				'project_id' => $templateFields['project_id'],
				'note' => self::note(),
			],
		]);

		$s->add('template-export', [
			'title' => 'Exported template',
			'description' => 'Portable JSON of a template; import it with POST /templates/import.',
			'type' => 'object',
			'required' => ['template_format', 'template'],
			'properties' => [
				'template_format' => ['const' => self::TEMPLATE_FORMAT],
				'format_version' => ['type' => 'integer', 'description' => 'Landing document format of the payload.'],
				'exported_at' => $date,
				'generator' => ['type' => 'object'],
				'template' => [
					'type' => 'object',
					'required' => ['name', 'parts', 'payload'],
					'properties' => [
						'id' => ['type' => 'string', 'description' => 'ID on the exporting site (informational; import gives a new ID).'],
						'name' => $templateFields['name'],
						'external_id' => $templateFields['external_id'],
						'project_id' => ['type' => ['string', 'null'], 'description' => 'Project on the exporting site (informational).'],
						'parts' => $templateFields['parts'],
						'payload' => $templateFields['payload'],
						'source' => ['type' => ['object', 'null']],
					],
				],
			],
		]);

		$s->add('template-import', [
			'title' => 'Template import',
			'description' => 'Body: an export (template_format, template) plus optional project_id (default — shared), name and external_id overrides (external_id: null — import without it). Checked like a new template; gets a new ID. ?dry_run=1 — check only.',
			'type' => 'object',
			'required' => ['template_format', 'template'],
			'additionalProperties' => true,
			'properties' => [
				'template_format' => ['type' => 'integer'],
				'template' => ['type' => 'object'],
				'project_id' => $templateFields['project_id'],
				'name' => self::name('template'),
				'external_id' => self::externalId(),
				'note' => self::note(),
			],
		]);
	}
}
