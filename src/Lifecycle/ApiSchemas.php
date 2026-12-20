<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle;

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
		$s->add('version', static fn (): array => [
			'title' => 'Version of a landing',
			'description' => 'id (ver_…), landing_id, number, checksum, note, created_at, created_by, published (served now).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'number' => ['type' => 'integer'],
				'checksum' => ['type' => 'string'],
				'note' => ['type' => ['string', 'null']],
				'created_at' => ['type' => ['string', 'null']],
				'created_by' => ['type' => ['integer', 'null']],
				'published' => ['type' => 'boolean'],
			],
		]);
		$s->add('version-detail', static fn (): array => [
			'title' => 'One version',
			'description' => 'id, number, checksum, note, created_at, landing_id, published, document, resources (id → {revision, type} pinned in the snapshot), deps (dependency manifest); ?include=snapshot — the whole snapshot.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'number' => ['type' => 'integer'],
				'checksum' => ['type' => 'string'],
				'note' => ['type' => ['string', 'null']],
				'created_at' => ['type' => ['string', 'null']],
				'landing_id' => ['type' => ['string', 'null']],
				'published' => ['type' => 'boolean'],
				'document' => ['$ref' => 'urn:trl:schema:landing-document'],
				'resources' => [
					'type' => 'object',
					'additionalProperties' => ['type' => 'object'],
				],
				'deps' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
			],
		]);
		$s->add('landing-diff', static fn (): array => [
			'title' => 'Field diff of two states of a landing',
			'description' => 'landing_id, from, to, changes (op, path, old, value), resources (resource revisions that differ: id, type, from_revision, to_revision).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'from' => [
					'type' => 'object',
					'properties' => [
						'ref' => ['type' => 'string'],
						'number' => ['type' => 'integer'],
					],
				],
				'to' => [
					'type' => 'object',
					'properties' => [
						'ref' => ['type' => 'string'],
						'revision' => ['type' => 'integer'],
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
				'resources' => ['type' => 'array'],
			],
		]);
		$s->add('preview-link', static fn (): array => [
			'title' => 'Preview link',
			'description' => 'id (tok_…), landing_id, version_id (null — the working copy), status (active | expired | revoked), expires_at, revoked_at, created_at, created_by, note. Only the answer of POST carries url and token (token_shown_once).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'version_id' => ['type' => ['string', 'null'], 'description' => 'null — the working copy.'],
				'status' => ['type' => 'string'],
				'expires_at' => ['type' => ['string', 'null']],
				'revoked_at' => ['type' => ['null', 'string']],
				'created_at' => ['type' => ['string', 'null']],
				'created_by' => ['type' => ['integer', 'null']],
				'note' => ['type' => ['string', 'null']],
				'title' => ['type' => 'string'],
				'url' => ['type' => ['string', 'null']],
				'token' => ['type' => 'string'],
				'token_shown_once' => ['type' => 'boolean'],
			],
		]);
		$s->add('publish-result', static fn (): array => [
			'title' => 'Result of a publication',
			'description' => 'id, title, landing_id, action (publish | rollback), status, revision, version (id, number, checksum, note, created, source), previous_version_id, url, route (the live route), previous_route, validation (errors, warnings, info), changed_dependencies, cache (targeted purge), indexing. ?dry_run=1: publishable, source, validation, url — nothing is published.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'publishable' => ['type' => 'boolean'],
				'source' => ['type' => ['string', 'null']],
				'revision' => ['type' => 'integer'],
				'version' => [
					'type' => ['object', 'null'],
					'properties' => [
						'id' => ['type' => ['null', 'string']],
						'created' => ['type' => 'boolean'],
						'checksum' => ['type' => 'string'],
						'number' => ['type' => 'integer'],
						'note' => ['type' => ['string', 'null']],
						'created_at' => ['type' => ['string', 'null']],
						'source' => ['type' => ['string', 'null']],
					],
				],
				'url' => ['type' => ['string', 'null']],
				'validation' => [
					'type' => 'object',
					'properties' => [
						'errors' => ['type' => 'array'],
						'warnings' => [
							'type' => 'array',
							'items' => ['type' => 'object'],
						],
						'info' => [
							'type' => 'array',
							'items' => ['type' => 'object'],
						],
					],
				],
				'changed_dependencies' => ['type' => 'array'],
				'published_version_id' => ['type' => ['string', 'null'], 'description' => '?dry_run=1: the version published now; null — none.'],
				'dry_run' => ['type' => 'boolean'],
				'action' => ['type' => 'string'],
				'status' => ['type' => 'string'],
				'previous_version_id' => ['type' => ['null', 'string']],
				'route' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:route']], 'description' => 'The live route after the publication.'],
				'previous_route' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:route']], 'description' => 'The earlier address, now a redirect; null — the address did not change.'],
				'cache' => [
					'type' => 'object',
					'properties' => [
						'purge' => [
							'type' => 'object',
							'properties' => [
								'status' => ['type' => 'string'],
								'urls' => ['type' => 'array'],
								'report' => ['type' => 'array'],
							],
						],
						'render_cache_cleared' => [
							'type' => 'array',
							'items' => ['type' => 'string'],
						],
						'affected_landings' => ['type' => 'array'],
					],
				],
				'indexing' => [
					'type' => 'object',
					'properties' => [
						'status' => ['type' => 'string'],
						'sitemap' => ['type' => 'string'],
						'notify' => ['type' => 'string'],
						'mode' => ['type' => 'string'],
						'check' => ['type' => 'string'],
					],
				],
			],
		]);
		$s->add('unpublish-result', static fn (): array => [
			'title' => 'Result of taking a landing down',
			'description' => 'id, title, landing_id, action, status, behavior (404 | 410 | redirect), target, previous_version_id, url, route (the route left at the address), cache, indexing.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'landing_id' => ['type' => ['string', 'null']],
				'action' => ['type' => 'string'],
				'status' => ['type' => 'string'],
				'behavior' => ['type' => 'string'],
				'target' => [
					'type' => ['object', 'null'],
					'description' => 'Redirect target or replacement link of 404/410 as given: {landing_id} | {path} | {url}; null — none.',
					'properties' => ['landing_id' => ['type' => 'string'], 'path' => ['type' => 'string'], 'url' => ['type' => 'string']],
				],
				'previous_version_id' => ['type' => ['string', 'null']],
				'url' => ['type' => ['string', 'null']],
				'route' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:route']], 'description' => 'The route left at the address (404, 410 or redirect).'],
				'cache' => [
					'type' => 'object',
					'properties' => [
						'purge' => [
							'type' => 'object',
							'properties' => [
								'status' => ['type' => 'string'],
								'urls' => ['type' => 'array'],
								'report' => ['type' => 'array'],
							],
						],
						'render_cache_cleared' => [
							'type' => 'array',
							'items' => ['type' => 'string'],
						],
						'affected_landings' => [
							'type' => 'array',
							'items' => ['type' => 'string'],
						],
					],
				],
				'indexing' => [
					'type' => 'object',
					'properties' => [
						'notify' => ['type' => 'string'],
						'reason' => ['type' => ['string', 'null']],
						'status' => ['type' => 'string'],
						'sitemap' => ['type' => 'string'],
						'mode' => ['type' => 'string'],
						'check' => ['type' => 'string'],
					],
				],
			],
		]);
		$s->add('batch-accepted', static fn (): array => [
			'title' => 'Started batch (202)',
			'description' => 'id and batch_id (the job id), title, job (the long operation: follow GET /jobs/{id}, advance it with POST /jobs/{id}/run).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'batch_id' => ['type' => ['string', 'null']],
				'job' => ['$ref' => 'urn:trl:schema:job'],
			],
		]);
		$s->add('expiry-run-result', static fn (): array => [
			'title' => 'Result of applying validity rules',
			'description' => 'now, dry_run, checked, actions (landing, rule, action taken), errors.',
			'type' => 'object',
			'properties' => [
				'now' => ['type' => 'string'],
				'dry_run' => ['type' => 'boolean'],
				'checked' => ['type' => 'integer'],
				'actions' => ['type' => 'array'],
				'errors' => ['type' => 'array'],
			],
		]);
		$s->add('landing-html', static fn (): array => [
			'title' => 'Final HTML of a landing',
			'description' => 'landing_id, version, mode, bytes, sha256, headers (of the page), issues (render), html.',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'version' => ['type' => ['string', 'null']],
				'mode' => ['type' => 'string'],
				'bytes' => ['type' => 'integer'],
				'sha256' => ['type' => 'string'],
				'headers' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Response headers of the page (name → value); {} when none.'],
				'issues' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'level' => ['type' => 'string'],
							'code' => ['type' => 'string'],
							'message' => ['type' => 'string'],
							'path' => ['type' => ['string', 'null']],
							'entity_id' => ['type' => ['string', 'null']],
							'blocking' => ['type' => 'boolean'],
						],
					],
				],
				'html' => ['type' => 'string'],
			],
		]);
		$s->add('landing-head', static fn (): array => [
			'title' => 'Final <head> of a landing',
			'description' => 'landing_id, version, tags (in order: tag, attrs, content, key, order) and html.',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'version' => ['type' => ['string', 'null']],
				'tags' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'tag' => ['type' => 'string'],
							'attrs' => ['type' => ['object', 'array']],
							'content' => ['type' => ['null', 'string']],
							'key' => ['type' => 'string'],
							'order' => ['type' => 'integer'],
						],
					],
				],
				'html' => ['type' => 'string'],
			],
		]);
		$s->add('landing-jsonld', static fn (): array => [
			'title' => 'JSON-LD of a landing',
			'description' => 'landing_id, version, jsonld (the blocks of the page).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'version' => ['type' => ['string', 'null']],
				'jsonld' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
			],
		]);
		$s->add('landing-url', static fn (): array => [
			'title' => 'Public URL of a landing',
			'description' => 'landing_id, status, url (live; null — not published), final_url, routes (live, working, retired, previous).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'status' => ['type' => 'string'],
				'url' => ['type' => ['string', 'null']],
				'final_url' => ['type' => ['string', 'null']],
				'routes' => ['$ref' => 'urn:trl:schema:landing-routes'],
			],
		]);
		$s->add('validation-report', static fn (): array => [
			'title' => 'Validation of a landing',
			'description' => 'landing_id, version, valid, blocking, errors (block publication), warnings, info — items {level, code, message, path, entity_id, blocking, check, module}; changed_dependencies (since the published version).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'version' => ['type' => ['string', 'null']],
				'valid' => ['type' => 'boolean'],
				'blocking' => ['type' => 'boolean'],
				'errors' => ['type' => 'array'],
				'warnings' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'level' => ['type' => 'string'],
							'code' => ['type' => 'string'],
							'message' => ['type' => 'string'],
							'path' => ['type' => 'string'],
							'entity_id' => ['type' => ['string', 'null']],
							'blocking' => ['type' => 'boolean'],
						],
					],
				],
				'info' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'level' => ['type' => 'string'],
							'code' => ['type' => 'string'],
							'message' => ['type' => 'string'],
							'path' => ['type' => 'string'],
							'entity_id' => ['type' => ['string', 'null']],
							'blocking' => ['type' => 'boolean'],
							'check' => ['type' => 'string'],
							'module' => ['type' => 'string'],
						],
					],
				],
				'changed_dependencies' => ['type' => 'array'],
			],
		]);
		$s->add('landing-diagnostics', static fn (): array => [
			'title' => 'Diagnostics of a landing',
			'description' => 'landing_id, stored, computed, server_html, routes, public_html (through nginx: status, hash, X-FastCGI-Cache, diff), browser (what to check after JavaScript).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'stored' => [
					'type' => 'object',
					'properties' => [
						'revision' => ['type' => 'integer'],
						'status' => ['type' => 'string'],
						'published_version_id' => ['type' => ['string', 'null']],
						'updated_at' => ['type' => ['string', 'null']],
						'document_sha256' => ['type' => 'string'],
					],
				],
				'computed' => [
					'type' => 'object',
					'properties' => [
						'next_boundary' => ['type' => ['string', 'null']],
						'dependencies' => ['type' => 'integer'],
						'client_modules' => ['type' => 'array', 'items' => ['type' => 'string']],
						'head_tags' => ['type' => 'integer'],
						'jsonld_blocks' => ['type' => 'integer'],
						'css_bytes' => ['type' => 'integer'],
						'validation' => [
							'type' => 'object',
							'properties' => [
								'errors' => ['type' => 'integer'],
								'warnings' => ['type' => 'integer'],
								'info' => ['type' => 'integer'],
								'items' => ['type' => 'object'],
							],
						],
						'blocking' => ['type' => 'boolean'],
					],
				],
				'server_html' => [
					'type' => 'object',
					'properties' => [
						'working' => [
							'type' => 'object',
							'properties' => [
								'sha256' => ['type' => 'string'],
								'bytes' => ['type' => 'integer'],
							],
						],
						'published' => [
							'type' => 'object',
							'properties' => [
								'version_id' => ['type' => 'string'],
								'render_cache' => ['enum' => ['stored', 'none']],
								'variants' => ['type' => 'array', 'items' => ['type' => 'object']],
								'same_as_fresh_render' => ['type' => 'boolean'],
								'sha256' => ['type' => 'string'],
								'bytes' => ['type' => 'integer'],
							],
						],
					],
				],
				'routes' => ['oneOf' => [['type' => 'null'], ['$ref' => 'urn:trl:schema:landing-routes']]],
				'public_html' => [
					'type' => ['object', 'null'],
					'description' => 'null — not published; {url, error} — could not fetch (or {error, routes} without a live route); else the page as nginx serves it.',
					'properties' => [
						'url' => ['type' => 'string'],
						'error' => ['type' => 'string'],
						'fetched' => ['type' => 'string'],
						'status' => ['type' => 'integer'],
						'headers' => ['type' => ['object', 'array']],
						'same_as_server' => ['type' => 'boolean'],
						'diff' => ['type' => 'array', 'items' => ['type' => 'object']],
						'sha256' => ['type' => 'string'],
						'bytes' => ['type' => 'integer'],
						'routes' => ['$ref' => 'urn:trl:schema:landing-routes'],
					],
				],
				'browser' => [
					'type' => ['object', 'null'],
					'properties' => [
						'url' => ['type' => ['string', 'null'], 'description' => 'Public URL; null — not published.'],
						'debug_url' => ['type' => ['string', 'null']],
						'expect' => [
							'type' => 'object',
							'properties' => [
								'title' => ['type' => ['string', 'null']],
								'html_lang' => ['type' => 'string'],
								'body' => ['type' => 'string'],
								'top_nodes' => ['type' => 'array', 'items' => ['type' => 'string']],
								'client_modules' => ['type' => 'array', 'items' => ['type' => 'string']],
								'config' => ['type' => ['string', 'null'], 'description' => 'CSS selector of the client config; null — the page has no client scripts.'],
								'events' => ['type' => 'array', 'items' => ['type' => 'object']],
								'debug_log' => ['type' => 'string'],
								'console_errors' => ['type' => 'integer'],
							],
						],
						'note' => ['type' => ['string', 'null']],
					],
				],
			],
		]);
		$s->add('bundle', static fn (): array => [
			'title' => 'Export bundle (bundle_format 1)',
			'description' => 'bundle_format, generator, exported_at, scope (landing | project), projects, landings (with documents), resources, resource_revisions, templates, dependencies, media and fonts (manifest; ?inline_media=1 — files in base64), inline_media, redacted (secrets left out).',
			'type' => 'object',
			'properties' => [
				'bundle_format' => ['type' => 'integer'],
				'generator' => [
					'type' => 'object',
					'properties' => [
						'name' => ['type' => 'string'],
						'version' => ['type' => ['string', 'null']],
						'document_format' => ['type' => 'integer'],
						'site' => ['type' => 'string'],
					],
				],
				'exported_at' => ['type' => ['string', 'null']],
				'scope' => ['type' => 'string'],
				'projects' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'landings' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'resources' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'resource_revisions' => ['type' => 'array'],
				'templates' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'dependencies' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'media' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'fonts' => [
					'type' => 'array',
					'items' => ['type' => 'object'],
				],
				'inline_media' => ['type' => 'boolean'],
				'redacted' => ['type' => 'array'],
			],
		]);
		$s->add('import-plan', static fn (): array => [
			'title' => 'Plan of an import',
			'description' => 'dry_run, import_id (parts), compatible, scope, project_id, create_project, source_project_id, overwrite, landings / resources / templates / media (source_id, action create | overwrite | reuse, target_id…), conflicts (error items), warnings.',
			'type' => 'object',
			'properties' => [
				'dry_run' => ['type' => 'boolean'],
				'compatible' => ['type' => 'boolean'],
				'scope' => ['type' => 'string'],
				'project_id' => ['type' => ['string', 'null']],
				'create_project' => ['type' => 'boolean'],
				'source_project_id' => ['type' => ['string', 'null']],
				'overwrite' => ['type' => 'boolean'],
				'landings' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'source_id' => ['type' => ['string', 'null']],
							'name' => ['type' => 'string'],
							'external_id' => ['type' => ['string', 'null']],
							'action' => ['type' => 'string'],
							'target_id' => ['type' => ['string', 'null']],
							'drop_route' => ['type' => 'boolean'],
						],
					],
				],
				'resources' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'source_id' => ['type' => ['string', 'null']],
							'type' => ['type' => 'string'],
							'key' => ['type' => ['string', 'null']],
							'action' => ['type' => 'string'],
							'drop_external_id' => ['type' => ['boolean', 'null']],
						],
					],
				],
				'templates' => ['type' => 'integer'],
				'media' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'source_id' => ['type' => ['string', 'null']],
							'action' => ['type' => 'string'],
							'target_id' => ['type' => ['integer', 'null']],
						],
					],
				],
				'conflicts' => ['type' => 'array', 'items' => self::importWarning()],
				'warnings' => ['type' => 'array', 'items' => self::importWarning()],
			],
		]);
		$s->add('import-accepted', static fn (): array => [
			'title' => 'Started import (202)',
			'description' => 'id (the job id), title, import_id, job (follow GET /jobs/{id}, advance it with POST /jobs/{id}/run; result when done — import_id, project_id, map, landings, warnings).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'import_id' => ['type' => ['string', 'null']],
				'job' => ['allOf' => [
					['$ref' => 'urn:trl:schema:job'],
					['properties' => ['result' => ['oneOf' => [['type' => 'null'], [
						'type' => 'object',
						'description' => 'When the import is done: import_id, project_id, map (source id → new id by kind), landings (new landing ids), warnings.',
						'properties' => [
							'import_id' => ['type' => 'string'],
							'project_id' => ['type' => ['string', 'null']],
							'map' => ['type' => ['object', 'array']],
							'landings' => ['type' => 'array', 'items' => ['type' => 'string']],
							'warnings' => ['type' => 'array', 'items' => self::importWarning()],
						],
					]]]]],
				]],
			],
		]);
		$s->add('import-session', static fn (): array => [
			'title' => 'Import in parts',
			'description' => 'id (imp_…), title, status (receiving | ready | queued | running | done | failed), scope, parts_expected, parts_received, bytes, sha256, job_id, note, map (created objects: source id → new id), timestamps, expires_at.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'status' => ['type' => 'string'],
				'scope' => ['type' => 'string'],
				'parts_expected' => ['type' => 'integer'],
				'parts_received' => [
					'type' => 'array',
					'items' => ['type' => 'integer'],
				],
				'bytes' => ['type' => 'integer'],
				'sha256' => ['type' => ['string', 'null'], 'description' => 'SHA-256 of the whole bundle JSON given at the start; null — not given.'],
				'job_id' => ['type' => ['null', 'string']],
				'note' => ['type' => ['string', 'null']],
				'map' => [
					'type' => ['array', 'object'],
					'properties' => [
						'media' => [
							'type' => 'object',
							'additionalProperties' => ['type' => 'string'],
						],
					],
				],
				'created_at' => ['type' => ['string', 'null']],
				'updated_at' => ['type' => ['string', 'null']],
				'expires_at' => ['type' => ['string', 'null']],
			],
		]);
		$s->add('import-result', static fn (): array => [
			'title' => 'Result of an import request',
			'description' => '?dry_run=1 — the plan (import-plan); otherwise 202 with the started job (import-accepted).',
			'oneOf' => [
				['$ref' => 'urn:trl:schema:import-plan'],
				['$ref' => 'urn:trl:schema:import-accepted'],
			],
		]);
		$s->add('publish-input', static fn (): array => [
			'title' => 'Publication',
			'type' => 'object',
			'properties' => [
				'version' => ['type' => ['string', 'integer'], 'description' => 'What to publish: "working" (default), a version id or number.'],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('rollback-input', static fn (): array => [
			'title' => 'Rollback',
			'type' => 'object',
			'properties' => [
				'version' => ['type' => ['string', 'integer'], 'description' => 'Version to publish again (default — the one before the published).'],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('restore-input', static fn (): array => [
			'title' => 'Restore a version into the working copy',
			'type' => 'object',
			'required' => ['version'],
			'properties' => [
				'version' => ['type' => ['string', 'integer'], 'description' => '"working" (the working copy), "published", a version id (ver_…) or a version number.'],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('unpublish-input', static fn (): array => [
			'title' => 'Take a landing down',
			'type' => 'object',
			'required' => ['behavior'],
			'properties' => [
				'behavior' => ['enum' => ['404', '410', 'redirect'], 'description' => 'What the address answers: 404, 410 or a redirect.'],
				'target' => ['description' => 'redirect — the target (required); 404/410 — an optional replacement link: {landing_id} | {path} | {url}.'],
				'status' => ['enum' => [301, 302], 'default' => 301],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('publish-batch-input', static fn (): array => [
			'title' => 'Batch publication',
			'type' => 'object',
			'required' => ['items'],
			'properties' => [
				'items' => [
					'type' => 'array',
					'minItems' => 1,
					'items' => [
						'type' => 'object',
						'required' => ['landing_id'],
						'properties' => [
							'landing_id' => ['type' => 'string'],
							'version' => ['type' => ['string', 'integer'], 'description' => '"working" (the working copy), "published", a version id (ver_…) or a version number.'],
						],
					],
				],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('rollback-batch-input', static fn (): array => [
			'title' => 'Batch rollback',
			'type' => 'object',
			'description' => 'Either batch_id (a finished publish.batch or rollback.batch: every landing returns to its state before it; landings not published before it are taken down with behavior) or items.',
			'properties' => [
				'batch_id' => ['type' => 'string', 'pattern' => '^job_[0-9a-z]{26}$'],
				'behavior' => ['enum' => ['404', '410', 'redirect'], 'default' => '404'],
				'target' => new \stdClass(),
				'status' => ['enum' => [301, 302], 'default' => 301],
				'items' => [
					'type' => 'array',
					'minItems' => 1,
					'items' => [
						'type' => 'object',
						'required' => ['landing_id'],
						'properties' => [
							'landing_id' => ['type' => 'string'],
							'version' => ['type' => ['string', 'integer'], 'description' => '"working" (the working copy), "published", a version id (ver_…) or a version number.'],
						],
					],
				],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('preview-link-create', static fn (): array => [
			'title' => 'New preview link',
			'type' => 'object',
			'properties' => [
				'version' => ['type' => ['string', 'integer'], 'description' => '"working" (default), "published", a version id or number.'],
				'ttl' => [
					'type' => 'integer',
					'minimum' => 60,
					'description' => 'Lifetime in seconds (default lifecycle.preview_ttl, at most lifecycle.preview_ttl_max).',
				],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('expiry-run-input', static fn (): array => [
			'title' => 'Apply validity rules now',
			'type' => 'object',
			'properties' => [
				'now' => ['type' => 'string', 'format' => 'date-time', 'description' => 'Moment to apply the rules for (ISO 8601; default — now).'],
			],
		]);
		$s->add('import-options', static fn (): array => [
			'title' => 'Import options',
			'type' => 'object',
			'properties' => [
				'project_id' => [
					'type' => ['string', 'null'],
					'description' => 'Target project (required for a landing bundle; a project bundle without it creates a new project).',
				],
				'overwrite' => [
					'type' => 'boolean',
					'default' => false,
					'description' => 'Replace the working copy of landings with the same external_id in the target project; add a revision to such resources.',
				],
				'landings' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
					'description' => 'Source landing ids to import (default — all).',
				],
				'overrides' => [
					'type' => 'object',
					'additionalProperties' => [
						'type' => 'object',
						'properties' => [
							'name' => ['type' => 'string'],
							'external_id' => ['type' => ['string', 'null']],
							'document' => ['type' => 'object', 'description' => 'JSON Merge Patch over the imported document.'],
						],
					],
					'description' => '{<source landing id>: {name?, external_id?, document?}}.',
				],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('bundle-import', static fn (): array => [
			'title' => 'Import of a bundle',
			'type' => 'object',
			'required' => ['bundle'],
			'description' => 'The bundle of GET /landings/{id}/export or GET /projects/{id}/export and the import options.',
			'properties' => [
				'bundle' => ['$ref' => 'urn:trl:schema:bundle'],
			],
			'allOf' => [
				['$ref' => 'urn:trl:schema:import-options'],
			],
		]);
		$s->add('import-start', static fn (): array => [
			'title' => 'Start an import in parts',
			'type' => 'object',
			'required' => ['parts'],
			'properties' => [
				'parts' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
				'sha256' => ['type' => 'string', 'pattern' => '^[0-9a-fA-F]{64}$', 'description' => 'Of the whole bundle JSON.'],
				'scope' => ['enum' => ['landing', 'project'], 'default' => 'landing'],
				'note' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Why the change is made: stored in the change log (GET /log).'],
			],
		]);
		$s->add('import-part', static fn (): array => [
			'title' => 'One part of a bundle',
			'type' => 'object',
			'required' => ['data'],
			'properties' => [
				'data' => ['type' => 'string', 'contentEncoding' => 'base64', 'description' => 'Base64 of the bytes of this part of the bundle JSON.'],
			],
		]);
	}

	/** Conflict or warning item of an import plan and of the finished import job. */
	private static function importWarning(): array
	{
		return [
			'type' => 'object',
			'description' => 'An error item (code, message, entity_id, path — JSON Pointer in the bundle, reason, allowed, retryable); reason source_site_urls (path /generator/site) adds paths.',
			'properties' => [
				'code' => ['type' => 'string'],
				'message' => ['type' => 'string'],
				'entity_id' => ['type' => ['string', 'null']],
				'path' => ['type' => ['string', 'null']],
				'reason' => ['type' => ['string', 'null']],
				'allowed' => ['type' => ['array', 'null']],
				'retryable' => ['type' => 'boolean'],
				'paths' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
					'description' => 'reason source_site_urls: JSON Pointers (in the bundle) of the values that start with the address of the source site (generator.site); they are imported as they are — change them where needed.',
				],
			],
		];
	}
}
