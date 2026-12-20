<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo;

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
		$s->add('sitemap-state', static fn (): array => [
			'title' => 'Landings sitemap',
			'description' => 'id, title, url (public address), exists, index, writable (PHP can write the site root), urls, parts, updated_at, files, limits, published_landings, jobs; POST adds status and result; ?check=1 — fetched through nginx.',
			'type' => 'object',
			'properties' => [
				'id' => ['type' => 'string'],
				'title' => ['type' => 'string'],
				'url' => ['type' => ['string', 'null']],
				'exists' => ['type' => 'boolean'],
				'index' => ['type' => 'boolean'],
				'writable' => ['type' => 'boolean'],
				'urls' => ['type' => 'integer'],
				'parts' => ['type' => 'integer'],
				'updated_at' => ['type' => ['string', 'null']],
				'files' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'name' => ['type' => 'string'],
							'url' => ['type' => ['string', 'null']],
							'urls' => ['type' => 'integer'],
							'bytes' => ['type' => 'integer'],
							'updated_at' => ['type' => ['string', 'null']],
						],
					],
				],
				'limits' => [
					'type' => 'object',
					'properties' => [
						'max_urls' => ['type' => 'integer'],
						'max_bytes' => ['type' => 'integer'],
					],
				],
				'published_landings' => ['type' => 'integer'],
				'jobs' => ['type' => 'array'],
				'http' => [
					'type' => 'object',
					'properties' => [
						'url' => ['type' => ['string', 'null']],
						'status' => ['type' => 'integer'],
						'content_type' => ['type' => 'string'],
						'xml' => ['type' => 'boolean'],
					],
				],
				'status' => ['type' => 'string'],
				'result' => [
					'type' => ['object', 'null'],
					'properties' => [
						'urls' => ['type' => 'integer'],
						'parts' => ['type' => 'integer'],
						'files' => [
							'type' => 'array',
							'items' => ['type' => 'string'],
						],
						'url' => ['type' => ['string', 'null']],
					],
				],
			],
		]);
		$s->add('sitemap-check', static fn (): array => [
			'title' => 'Is a URL in the landings sitemap',
			'description' => 'url, sitemap, in_sitemap, landing_id, expected, reason (not_a_landing, not_published, noindex, excluded, canonical_elsewhere, expired, not_started), sitemap_url, stale.',
			'type' => 'object',
			'properties' => [
				'url' => ['type' => ['string', 'null']],
				'sitemap' => ['type' => 'string'],
				'in_sitemap' => ['type' => 'boolean'],
				'landing_id' => ['type' => ['string', 'null']],
				'expected' => ['type' => 'boolean'],
				'reason' => ['type' => ['string', 'null']],
				'sitemap_url' => ['type' => ['string', 'null']],
				'stale' => ['type' => 'boolean'],
			],
		]);
		$s->add('indexing-status', static fn (): array => [
			'title' => 'Search engine notifications of a landing',
			'description' => 'landing_id, mode (recrawler | simulate | off), interval, recrawler, last (last result with the answers of each service), items (history), jobs (pending).',
			'type' => 'object',
			'properties' => [
				'landing_id' => ['type' => ['string', 'null']],
				'mode' => ['type' => 'string'],
				'interval' => ['type' => 'integer'],
				'recrawler' => [
					'type' => 'object',
					'properties' => [
						'listening' => ['type' => 'boolean'],
					],
				],
				'last' => [
					'type' => ['object', 'null'],
					'description' => 'The latest notification (the first of items); null — none yet.',
					'properties' => [
						'id' => ['type' => 'string'],
						'at' => ['type' => 'string'],
						'action' => ['type' => 'string'],
						'status' => ['type' => 'string'],
						'reason' => ['type' => ['string', 'null']],
						'hook' => ['type' => ['string', 'null'], 'description' => 'Recrawler event: post_added | post_updated; null — skipped before the call.'],
						'url' => ['type' => ['string', 'null']],
						'engines' => ['type' => 'array'],
						'summary' => ['type' => 'string'],
					],
				],
				'items' => [
					'type' => 'array',
					'items' => [
						'type' => 'object',
						'properties' => [
							'id' => ['type' => 'string'],
							'at' => ['type' => 'string'],
							'action' => ['type' => 'string'],
							'status' => ['type' => 'string'],
							'reason' => ['type' => ['string', 'null']],
							'hook' => ['type' => ['null', 'string']],
							'url' => ['type' => ['null', 'string']],
							'engines' => ['type' => 'array'],
							'summary' => ['type' => 'string'],
						],
					],
				],
				'jobs' => ['type' => 'array'],
			],
		]);
	}
}
