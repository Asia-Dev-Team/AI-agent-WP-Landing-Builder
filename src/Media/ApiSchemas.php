<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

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
		$s->add('media-check', static fn (): array => [
			'title' => 'Check of an attachment',
			'description' => 'id, ok, served, problems, file (exists, readable, sha256 unchanged), url (HTTP answer; ?http=0 — skipped), sizes, original_image, derivatives, checked_at.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer'],
				'ok' => ['type' => 'boolean'],
				'served' => ['type' => ['boolean', 'null'], 'description' => 'The URL answers 2xx; null — not checked (?http=0).'],
				'problems' => ['type' => 'array', 'items' => ['type' => 'string']],
				'file' => [
					'type' => 'object',
					'properties' => [
						'path' => ['type' => 'string'],
						'exists' => ['type' => 'boolean'],
						'readable' => ['type' => 'boolean'],
						'bytes' => ['type' => ['integer', 'null']],
						'sha256_matches' => ['type' => ['boolean', 'null'], 'description' => 'null — no stored checksum or the file is not readable.'],
					],
				],
				'url' => [
					'type' => ['object', 'null'],
					'properties' => [
						'url' => ['type' => ['string', 'null']],
						'checked' => ['type' => 'boolean'],
						'ok' => ['type' => ['boolean', 'null']],
						'status' => ['type' => ['integer', 'null']],
						'content_type' => ['type' => ['string', 'null']],
						'elapsed_ms' => ['type' => ['integer', 'null']],
						'error' => ['type' => ['string', 'null']],
					],
				],
				'sizes' => [
					'type' => 'object',
					'properties' => [
						'total' => ['type' => 'integer'],
						'missing' => ['type' => 'array', 'items' => ['type' => 'string']],
					],
				],
				'original_image' => ['type' => ['object', 'null'], 'properties' => ['exists' => ['type' => 'boolean']], 'description' => 'The original kept by WordPress for a scaled big image; null — none.'],
				'derivatives' => [
					'type' => 'object',
					'properties' => [
						'total' => ['type' => 'integer'],
						'ready' => ['type' => 'integer'],
						'missing' => ['type' => 'integer'],
						'pending' => ['type' => 'integer'],
						'failed' => ['type' => 'integer'],
						'stale' => ['type' => 'integer'],
					],
				],
				'checked_at' => ['type' => ['string', 'null']],
			],
		]);
		$s->add('media-derivatives', static fn (): array => [
			'title' => 'Derivatives of an attachment',
			'description' => 'id, title, local_file, derivatives (width, height, format, quality, crop, focal, URL, bytes, status).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer'],
				'title' => ['type' => 'string'],
				'local_file' => ['type' => 'boolean'],
				'derivatives' => ['type' => 'array'],
			],
		]);
		$s->add('media-derivatives-result', static fn (): array => [
			'title' => 'Result of making derivatives',
			'description' => 'id, title, derivatives, ready, pending (queued beyond the time budget), job (the queue job, when any), dry_run.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer'],
				'title' => ['type' => 'string'],
				'derivatives' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'key' => ['type' => 'string'],
							'url' => ['type' => ['string', 'null']],
							'width' => ['type' => 'integer'],
							'height' => ['type' => 'integer'],
							'mime' => ['type' => 'string'],
							'quality' => ['type' => 'integer'],
							'crop' => ['type' => 'array'],
							'exists' => ['type' => 'boolean'],
						],
					],
				],
				'ready' => ['type' => 'integer'],
				'pending' => ['type' => 'integer'],
				'job' => ['oneOf' => [['$ref' => 'urn:trl:schema:job'], ['type' => 'null']], 'description' => 'The long operation that makes the pending derivatives; null — none.'],
				'dry_run' => ['type' => 'boolean'],
			],
		]);
		$s->add('media-projects', static fn (): array => [
			'title' => 'Projects of an attachment',
			'description' => 'id, title, projects (ids of the projects the attachment is bound to).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer'],
				'title' => ['type' => 'string'],
				'projects' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
			],
		]);
		$s->add('media-binding', static fn (): array => [
			'title' => 'Result of binding an attachment to a project',
			'description' => 'id, title, project_id / attachment, bound, changed, projects (after the change).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => ['integer', 'string']],
				'title' => ['type' => 'string'],
				'project_id' => ['type' => ['string', 'null']],
				'bound' => ['type' => 'boolean'],
				'changed' => ['type' => 'boolean'],
				'projects' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'attachment' => ['type' => 'integer'],
			],
		]);
		$s->add('media-url', static fn (): array => [
			'title' => 'URL of an image variant',
			'description' => 'attachment, url (absolute), width, height, mime, alt, derivative (a derivative file, not the original), pending (queued: the original URL is returned until it is made).',
			'type' => 'object',
			'properties' => [
				'attachment' => ['type' => 'integer'],
				'url' => ['type' => ['string', 'null']],
				'width' => ['type' => 'integer'],
				'height' => ['type' => 'integer'],
				'mime' => ['type' => 'string'],
				'alt' => ['type' => ['string', 'null']],
				'derivative' => ['type' => 'boolean'],
				'pending' => ['type' => 'boolean'],
			],
		]);
		$s->add('media-usage', static fn (): array => [
			'title' => 'Who uses an attachment',
			'description' => 'id, title, owned, builder (working copies, published and old versions), site (posts, meta, options), in_use, deletable, replaceable, scan_job (?deep=1: the full scan job).',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'integer'],
				'title' => ['type' => 'string'],
				'owned' => ['type' => 'boolean'],
				'builder' => [
					'type' => 'object',
					'properties' => [
						'working' => ['type' => 'array'],
						'published' => ['type' => 'array'],
						'old_versions' => ['type' => 'array'],
					],
				],
				'site' => [
					'type' => 'object',
					'properties' => [
						'featured_image' => ['type' => 'array'],
						'postmeta' => ['type' => 'array'],
						'termmeta' => ['type' => 'array'],
						'options' => ['type' => 'array'],
						'posts_content' => [
							'type' => 'object',
							'properties' => [
								'checked' => ['type' => 'boolean'],
								'scope' => ['type' => ['string', 'null']],
								'found' => ['type' => 'array'],
								'scanned_at' => ['type' => ['string', 'null']],
								'reason' => ['type' => ['string', 'null'], 'description' => 'Why the check is incomplete (a full scan is needed); null — complete.'],
								'posts_checked' => ['type' => 'integer'],
							],
						],
						'attached_to' => ['type' => ['integer', 'null'], 'description' => 'Post the attachment is attached to; null — none.'],
						'in_use' => ['type' => 'boolean'],
						'complete' => ['type' => 'boolean'],
					],
				],
				'in_use' => ['type' => 'boolean'],
				'deletable' => ['type' => 'boolean'],
				'replaceable' => ['type' => 'boolean'],
				'scan_job' => ['oneOf' => [['$ref' => 'urn:trl:schema:job'], ['type' => 'null']], 'description' => 'Full scan started for this check (POST /media/usage-scan); null — none.'],
			],
		]);
		$s->add('media-formats', static fn (): array => [
			'title' => 'Media support of the server',
			'description' => 'derivative_formats, engines, picture_formats, uploads (allowed types), max_upload_bytes, max_pixels, svg_max_bytes, srcset_widths, max_width, quality.',
			'type' => 'object',
			'properties' => [
				'derivative_formats' => [
					'type' => 'object',
					'properties' => [
						'avif' => ['type' => 'boolean'],
						'webp' => ['type' => 'boolean'],
						'jpeg' => ['type' => 'boolean'],
						'png' => ['type' => 'boolean'],
					],
				],
				'engines' => [
					'type' => 'object',
					'properties' => [
						'image/avif' => ['type' => 'string'],
						'image/webp' => ['type' => 'string'],
						'image/jpeg' => ['type' => 'string'],
						'image/png' => ['type' => 'string'],
					],
				],
				'picture_formats' => [
					'type' => 'array',
					'items' => ['type' => 'string'],
				],
				'uploads' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'kind' => ['type' => 'string'],
							'mime' => ['type' => 'string'],
							'extensions' => ['type' => 'array'],
							'group' => ['type' => 'string'],
							'enabled' => ['type' => 'boolean'],
						],
					],
				],
				'max_upload_bytes' => ['type' => 'integer'],
				'max_pixels' => ['type' => 'integer'],
				'svg_max_bytes' => ['type' => 'integer'],
				'srcset_widths' => [
					'type' => 'array',
					'items' => ['type' => 'integer'],
				],
				'max_width' => ['type' => 'integer'],
				'quality' => [
					'type' => 'object',
					'properties' => [
						'jpeg' => ['type' => 'integer'],
						'webp' => ['type' => 'integer'],
						'avif' => ['type' => 'integer'],
					],
				],
			],
		]);
		$s->add('media-derivatives-run', static fn (): array => [
			'title' => 'Queue of derivatives',
			'description' => 'pending (derivatives waiting in the queue), job (the long operation that makes them, null when nothing is queued).',
			'type' => 'object',
			'properties' => [
				'pending' => ['type' => 'integer'],
				'job' => [
					'oneOf' => [
						['$ref' => 'urn:trl:schema:job'],
						['type' => 'null'],
					],
				],
			],
		]);
		$s->add('media-project-bind', static fn (): array => [
			'title' => 'Bind an attachment to a project',
			'type' => 'object',
			'required' => ['project_id'],
			'properties' => [
				'project_id' => ['type' => 'string', 'pattern' => '^prj_[0-7][0-9a-hjkmnp-tv-z]{25}$'],
			],
		]);
		$s->add('media-derivatives-cleanup', static fn (): array => [
			'title' => 'Cleanup of unused derivatives',
			'type' => 'object',
			'properties' => [
				'report_only' => ['type' => 'boolean', 'default' => false, 'description' => 'true — only list the files, delete nothing.'],
			],
		]);
	}
}
