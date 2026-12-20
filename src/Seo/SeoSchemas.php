<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo;

use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Entities;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoSettings;

/**
 * JSON Schemas of the SEO document sections: seo, indexing, jsonld. Registered lazily, so the
 * shared schemas of other modules (var-reference, timed-value, media-ref) are referenced only when present.
 * index / follow / sitemap / mode have no value in the section skeleton: they are inheritable settings
 * (seo.index, seo.follow, seo.sitemap, seo.jsonld_mode — constructor → project → landing).
 */
final class SeoSchemas
{
	private const P = SchemaRegistry::ID_PREFIX;

	public static function register(SchemaRegistry $s): void
	{
		$s->add('seo-section', static fn (): array => self::seo($s));
		$s->add('indexing-section', static fn (): array => self::indexing());
		$s->add('jsonld-section', static fn (): array => self::jsonld($s));
	}

	/** A link: absolute http(s) or a path from the site root (not "//host"), safe to render. */
	private const LINK = ['type' => 'string', 'format' => 'safe-url', 'maxLength' => 2048, 'pattern' => '^(https?://|/(?!/))'];

	public static function ref(string $name): array
	{
		return ['$ref' => self::P . $name];
	}

	private static function text(SchemaRegistry $s, int $max, string $description): array
	{
		$str = ['type' => 'string', 'maxLength' => $max];
		return ($s->has('var-reference') ? ['anyOf' => [$str, self::ref('var-reference')]] : $str) + ['description' => $description];
	}

	private static function image(SchemaRegistry $s, string $description): array
	{
		$url = self::LINK + ['description' => 'Absolute http(s) URL or a path from the site root.'];
		$alts = [$url];
		if ($s->has('media-ref')) {
			$alts[] = self::ref('media-ref');
		}
		if ($s->has('var-reference')) {
			$alts[] = self::ref('var-reference');
		}
		return ['anyOf' => $alts, 'description' => $description];
	}

	private static function party(SchemaRegistry $s, string $description): array
	{
		return ['description' => $description, 'anyOf' => [
			['type' => 'string', 'maxLength' => 300],
			['type' => 'object', 'required' => ['name'], 'additionalProperties' => false, 'properties' => [
				'name' => self::text($s, 300, 'Name.'),
				'url' => self::LINK,
				'type' => ['enum' => ['Person', 'Organization']],
			]],
			['type' => 'object', 'required' => ['$entity'], 'additionalProperties' => false, 'properties' => ['$entity' => ['type' => 'string', 'pattern' => Entities::ID_PATTERN]]],
		]];
	}

	private static function seo(SchemaRegistry $s): array
	{
		$date = ['type' => 'string', 'format' => 'date-time', 'description' => 'RFC 3339 date-time.'];
		return [
			'title' => 'SEO of the page',
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'title' => self::text($s, 1000, 'HTML <title> exactly as given: the site name is not added (only the setting seo.title_suffix adds a suffix), nothing is cut.'),
				'description' => self::text($s, 5000, 'Meta description; nothing is cut (length is a recommendation of /validate).'),
				'canonical' => ['description' => 'Canonical URL. Absent — the page\'s own clean URL. A string — absolute http(s) URL or a path from the site root; marketing and technical parameters (setting seo.canonical_strip_params) are removed. {"landing_id": "lnd_…"} — the current public URL of another landing.', 'anyOf' => [
					self::LINK,
					['type' => 'object', 'required' => ['landing_id'], 'additionalProperties' => false, 'properties' => ['landing_id' => ['type' => 'string', 'pattern' => '^lnd_[0-9a-z]{26}$']]],
				]],
				'robots' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 100], 'description' => 'Extra robots directives besides index/follow: noarchive, nosnippet, noimageindex, notranslate, indexifembedded, max-snippet:N, max-image-preview:none|standard|large, max-video-preview:N, unavailable_after:<date>. index/follow — section indexing.'],
				'meta' => ['type' => 'array', 'maxItems' => 50, 'description' => 'Additional meta tags. A tag that repeats one formed from the fields above is left out (warning).', 'items' => [
					'type' => 'object', 'required' => ['content'], 'additionalProperties' => false, 'minProperties' => 2, 'maxProperties' => 2,
					'properties' => [
						'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
						'property' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
						'http_equiv' => ['enum' => ['content-language', 'x-ua-compatible']],
						'content' => self::text($s, 5000, 'Value.'),
					],
				]],
				'og' => ['type' => 'object', 'additionalProperties' => false, 'description' => 'Open Graph; absent fields fall back to title, description, canonical URL, meta.locale.', 'properties' => [
					'title' => self::text($s, 1000, 'og:title (default — the title).'),
					'description' => self::text($s, 5000, 'og:description (default — the description).'),
					'url' => self::LINK + ['description' => 'og:url (default — the canonical URL).'],
					'type' => ['type' => 'string', 'maxLength' => 100, 'description' => 'og:type (default "website"; "article" adds article:published_time / modified_time / author).'],
					'image' => self::image($s, 'og:image: media reference (a 1200 px wide variant is used) or an absolute URL.'),
					'image_alt' => self::text($s, 1000, 'og:image:alt (default — the alt of the media).'),
					'site_name' => self::text($s, 300, 'og:site_name (default — the setting seo.site_name).'),
					'locale' => ['type' => 'string', 'pattern' => '^[a-z]{2,3}(_[A-Z]{2})?$', 'description' => 'og:locale (default — meta.locale).'],
				]],
				'twitter' => ['type' => 'object', 'additionalProperties' => false, 'description' => 'Twitter (X) card; absent fields fall back to Open Graph.', 'properties' => [
					'card' => ['enum' => ['summary', 'summary_large_image', 'app', 'player']],
					'title' => self::text($s, 1000, 'twitter:title.'),
					'description' => self::text($s, 5000, 'twitter:description.'),
					'image' => self::image($s, 'twitter:image (default — og:image).'),
					'image_alt' => self::text($s, 1000, 'twitter:image:alt.'),
				]],
				'published_at' => $date + ['description' => 'Date of publication (article:published_time, JSON-LD datePublished).'],
				'modified_at' => $date + ['description' => 'Date of change (article:modified_time, JSON-LD dateModified, sitemap lastmod).'],
				'author' => self::party($s, 'Author: a name, {name, url, type: Person|Organization} or {"$entity": "res_…"} (meta author, JSON-LD author).'),
				'publisher' => self::party($s, 'Publisher: like author (JSON-LD publisher).'),
				'breadcrumbs' => ['type' => 'array', 'maxItems' => 20, 'description' => 'Breadcrumbs (JSON-LD BreadcrumbList; the visible trail is a component). The last item without a link gets the canonical URL.', 'items' => [
					'type' => 'object', 'required' => ['name'], 'additionalProperties' => false, 'maxProperties' => 2,
					'properties' => [
						'name' => self::text($s, 300, 'Text of the item.'),
						'url' => self::LINK,
						'path' => ['pattern' => '^/(?!/)'] + self::LINK,
						'landing_id' => ['type' => 'string', 'pattern' => '^lnd_[0-9a-z]{26}$'],
					],
				]],
			],
		];
	}

	private static function indexing(): array
	{
		return [
			'title' => 'Indexing of the page',
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'index' => ['type' => 'boolean', 'description' => 'Indexable (setting seo.index at the landing level; absent — inherited).'],
				'follow' => ['type' => 'boolean', 'description' => 'Links followed (setting seo.follow).'],
				'sitemap' => ['type' => 'boolean', 'description' => 'Included in the landings sitemap when published, indexable and canonical (setting seo.sitemap).'],
				'headers' => ['type' => 'object', 'additionalProperties' => false, 'description' => 'Allowed HTTP headers of indexing.', 'properties' => [
					'x_robots_tag' => ['enum' => ['auto', 'always', 'never'], 'description' => 'X-Robots-Tag: auto (default) — only when the page restricts indexing (noindex, nofollow, directives); always; never. A preview is always noindex.'],
				]],
			],
		];
	}

	private static function jsonld(SchemaRegistry $s): array
	{
		$value = ['description' => 'Any JSON value; special objects: {"$var": "name"} (variable — the same value as on the page), {"$node": "<node id>", "field": "/content/text", "as": "text|number|url|image|image_url|raw"} (value of a visible node), {"$entity": "res_…"} (reference to a project entity), {"$value": …, "$validity": {…}} (value with its own validity window — prices, offers; schema urn:trl:schema:timed-value), {"@value": …, "@language": "ru"} (language value).'];
		// a timed value or a variable reference is checked against its own schema (Data module)
		foreach (['$validity' => 'timed-value', '$var' => 'var-reference'] as $key => $name) {
			if ($s->has($name)) {
				$value['allOf'][] = ['if' => ['type' => 'object', 'required' => [$key]], 'then' => self::ref($name)];
			}
		}
		$node = [
			'type' => 'object',
			'minProperties' => 1,
			'description' => 'A JSON-LD node: "@type" (string or list), "@id" (absolute IRI, "#name" relative to the page URL), any Schema.org properties, nested nodes, arrays.',
			'properties' => [
				'@type' => ['anyOf' => [['type' => 'string', 'minLength' => 1, 'maxLength' => 200], ['type' => 'array', 'minItems' => 1, 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]]],
				'@id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2048],
			],
			'additionalProperties' => $value,
		];
		$parts = [];
		foreach (\AsiaDevTeam\LandingBuilder\Seo\JsonLd\AutoGraph::PARTS as $p) {
			$parts[$p] = ['type' => 'boolean'];
		}
		return [
			'title' => 'Structured data (JSON-LD) of the page',
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'mode' => ['enum' => SeoSettings::JSONLD_MODES, 'description' => 'auto — formed from the page data and listed entities; manual — only graph and entities; combined — both (nodes with one @id merged, graph wins); off — no structured data. Setting seo.jsonld_mode; absent — inherited.'],
				'context' => ['description' => '@context (default "https://schema.org").', 'anyOf' => [['type' => 'string', 'maxLength' => 500], ['type' => 'object'], ['type' => 'array', 'maxItems' => 10]]],
				'graph' => ['type' => 'array', 'maxItems' => 200, 'items' => $node, 'description' => 'Nodes of @graph managed by the agent (manual, combined).'],
				'entities' => ['type' => 'array', 'maxItems' => 100, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => Entities::ID_PATTERN], 'description' => 'Project entities (resources of type entity) included in the graph; entities referenced with {"$entity"} join by themselves.'],
				'main_entity' => ['description' => 'Main entity of the page: an @id, {"$entity": "res_…"} or {"@id": …}; WebPage.mainEntity points to it, automatic offers and reviews attach to it.', 'anyOf' => [
					['type' => 'string', 'minLength' => 1, 'maxLength' => 2048],
					['type' => 'object', 'required' => ['$entity'], 'additionalProperties' => false, 'properties' => ['$entity' => ['type' => 'string', 'pattern' => Entities::ID_PATTERN]]],
					['type' => 'object', 'required' => ['@id'], 'additionalProperties' => false, 'properties' => ['@id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2048]]],
				]],
				'auto' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $parts, 'description' => 'Parts of the automatic graph (default all true).'],
				'exclude' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'string', 'maxLength' => 100], 'description' => 'Node ids (composites, videos) left out of the automatic graph.'],
			],
		];
	}
}
