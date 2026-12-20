<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo;

use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Seo\Api\SeoController;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Indexing;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\IndexingJob;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\AutoGraph;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Entities;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\GraphBuilder;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Vocabulary;
use AsiaDevTeam\LandingBuilder\Seo\Page\Images;
use AsiaDevTeam\LandingBuilder\Seo\Page\PageSeoBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoSettings;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;
use AsiaDevTeam\LandingBuilder\Seo\Validate\GraphChecks;
use AsiaDevTeam\LandingBuilder\Seo\Validate\PageChecks;
use AsiaDevTeam\LandingBuilder\Seo\Validate\References;
use AsiaDevTeam\LandingBuilder\Seo\Validate\SeoValidator;
use AsiaDevTeam\LandingBuilder\Seo\Validate\VisibleChecks;

/**
 * Module E — SEO, <head>, JSON-LD / Schema.org, sitemap, indexing (conflicts, checks):
 * document sections seo, indexing, jsonld; inheritable settings seo.*; resource type entity
 * (registry of reusable JSON-LD entities); the <head> contributor; the validator; the landings sitemap
 * (physical files); search engine notifications through Recrawler. Lifecycle triggers the indexing work with
 * Hooks::INDEXING_FLUSH and asks Hooks::INDEXING_PENDING for the publish answer; GET /landings/{id}/head and
 * /jsonld are Lifecycle's routes (the result of the render).
 */
final class SeoModule implements ModuleInterface
{
	public const CANONICAL_STRIP = ['utm_*', 'gclid', 'gbraid', 'wbraid', 'dclid', 'fbclid', 'msclkid', 'yclid', 'ysclid', 'ttclid', 'twclid', 'li_fat_id',
		'mc_cid', 'mc_eid', '_ga', '_gl', '_openstat', 'openstat', 'trl_*'];

	public function id(): string
	{
		return 'seo';
	}

	public function register(Container $c): void
	{
		self::registerErrors();
		self::defaults($c->get(Defaults::class));
		SeoSchemas::register($c->get(SchemaRegistry::class));
		ApiSchemas::register($c->get(SchemaRegistry::class));
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_seo_breadcrumb_target' => 'A breadcrumb points to a landing without a public URL: the item is shown without a link.',
			'trl_seo_breadcrumb_url' => 'A breadcrumb address is not an absolute http(s) URL or a site path: the item is shown without a link.',
			'trl_seo_canonical_external' => 'Canonical points to another site.',
			'trl_seo_canonical_invalid' => 'Canonical must be an absolute http(s) URL, a path from the site root or {"landing_id": …}: the page URL is used.',
			'trl_seo_canonical_other' => 'The canonical points to another URL: that URL is indexed; the page is not in the sitemap and has no hreflang.',
			'trl_seo_canonical_params' => 'Marketing and technical parameters are removed from the canonical URL.',
			'trl_seo_canonical_target' => 'The canonical points to a landing without a public URL: the page URL is used.',
			'trl_seo_description_length' => 'The meta description is shorter or longer than search engines usually show.',
			'trl_seo_description_missing' => 'The page has no meta description: set /seo/description.',
			'trl_seo_hreflang_lang' => 'The language in the language group differs from the page language (meta.lang).',
			'trl_seo_hreflang_not_reciprocal' => 'An hreflang alternate does not link back to this page.',
			'trl_seo_hreflang_x_default' => 'The language group has no x-default version.',
			'trl_seo_image_missing' => 'The Open Graph image is not available: og:image is left out.',
			'trl_seo_image_pending' => 'The Open Graph image variant is being made: the original file is used until it is ready.',
			'trl_seo_json_invalid' => 'The JSON-LD graph cannot be encoded as JSON.',
			'trl_seo_jsonld_auto_skipped' => 'An automatic item (FAQ without question or answer, video without name or address…) is not marked up.',
			'trl_seo_jsonld_context' => '@context is not Schema.org: the vocabulary and profile checks are skipped.',
			'trl_seo_jsonld_entity_missing' => 'The graph refers to an entity of the project that does not exist.',
			'trl_seo_jsonld_entity_node' => 'An entity of the project cannot take values of page nodes: the property is left out.',
			'trl_seo_jsonld_expired' => 'A structured data value is past its validity.',
			'trl_seo_jsonld_id_conflict' => 'An @id is defined more than once with different properties.',
			'trl_seo_jsonld_id_invalid' => '@id must be an absolute IRI or a blank node; "#name" is made absolute against the page URL.',
			'trl_seo_jsonld_image_missing' => 'An image of the graph is not available: the property is left out.',
			'trl_seo_jsonld_keyword' => 'Unknown JSON-LD keyword.',
			'trl_seo_jsonld_language' => '@language must be a BCP 47 language tag (ru, en, ru-TH…).',
			'trl_seo_jsonld_node_field' => 'A linked node has no such field: the property is left out.',
			'trl_seo_jsonld_node_hidden' => 'A linked node is not shown: the property is left out as well.',
			'trl_seo_jsonld_node_invalid' => 'A node of the JSON-LD graph must be an object.',
			'trl_seo_jsonld_node_missing' => 'A $node reference is not a node of the component tree.',
			'trl_seo_jsonld_offers_unattached' => 'Offers of the page are not marked up: set /jsonld/main_entity.',
			'trl_seo_jsonld_ref_external' => 'The graph refers to an @id of another page of the site.',
			'trl_seo_jsonld_ref_missing' => 'The graph refers to an @id no node defines.',
			'trl_seo_jsonld_reviews_unattached' => 'Reviews of the page are not marked up: set /jsonld/main_entity.',
			'trl_seo_jsonld_type_invalid' => '@type must be a non-empty string or a list of strings.',
			'trl_seo_jsonld_type_missing' => 'A node of the graph has no @type.',
			'trl_seo_jsonld_unresolved' => 'Unresolved special value in the graph ($var, $node, $entity, $value/$validity are supported).',
			'trl_seo_jsonld_value_validity' => 'A structured data value is outside its validity window.',
			'trl_seo_meta_duplicate' => 'A meta tag is set more than once.',
			'trl_seo_no_public_url' => 'The landing has no public URL yet: canonical, og:url and absolute URLs cannot be formed.',
			'trl_seo_nofollow' => 'Links of the page are not followed (nofollow).',
			'trl_seo_noindex' => 'The page is closed from indexing (noindex): it is not in the sitemap and search engines are not notified.',
			'trl_seo_og_image_missing' => 'No Open Graph image: social networks pick an image themselves. Set /seo/og/image.',
			'trl_seo_profile_recommended' => 'A recommended property of the rich result profile is missing.',
			'trl_seo_profile_required' => 'A required property of the rich result profile is missing: the node is not eligible for the rich result.',
			'trl_seo_robots_directive' => 'A robots directive is ignored: index and follow are set by /indexing.',
			'trl_seo_sitemap_excluded' => 'When published, the page is not in the landings sitemap.',
			'trl_seo_sitemap_included' => 'When published, the page is included in the landings sitemap.',
			'trl_seo_sitemap_missing' => 'The page is not in the landings sitemap yet: it is rebuilt after publishing (or POST /sitemap).',
			'trl_seo_sitemap_stale' => 'The page is in the landings sitemap but must not be: rebuild it (POST /sitemap).',
			'trl_seo_title_length' => 'The title is longer than search engines usually show.',
			'trl_seo_title_missing' => 'The page has no title: set /seo/title.',
			'trl_seo_url_invalid' => 'og:url must be an absolute http(s) URL or a site path; the canonical URL is used.',
			'trl_seo_visible_mismatch' => 'A value of the structured data is not shown on the page: link it to the page value or show it.',
			'trl_seo_vocab_domain' => 'A property is not expected on this Schema.org type.',
			'trl_seo_vocab_pending' => 'A type is from pending.schema.org (not core yet).',
			'trl_seo_vocab_property' => 'A property is not in Schema.org.',
			'trl_seo_vocab_range' => 'A value does not match the expected Schema.org type of the property.',
			'trl_seo_vocab_superseded' => 'A Schema.org type is superseded.',
			'trl_seo_vocab_type' => 'A type is not in Schema.org.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'seo');
		}
		$doc = $c->get(Document::class);
		$doc->section('seo', SeoSchemas::ref('seo-section'), [], 'seo', 'SEO of the page: title, description, canonical, robots directives, additional meta, Open Graph, Twitter, dates, author, publisher, breadcrumbs.');
		$doc->section('indexing', SeoSchemas::ref('indexing-section'), [], 'seo', 'Indexing: index, follow, sitemap (inheritable settings seo.index, seo.follow, seo.sitemap), allowed indexing headers.');
		$doc->section('jsonld', SeoSchemas::ref('jsonld-section'), ['graph' => [], 'entities' => []], 'seo', 'Structured data (JSON-LD): mode, the agent\'s graph, project entities, main entity, parts of the automatic graph.');

		add_action(Hooks::INHERITABLE_PARAMS, static function (mixed $params): void {
			if (!is_object($params) || !method_exists($params, 'declare')) {
				return;
			}
			$levels = ['project', 'landing'];
			$params->declare('seo.index', true, ['type' => 'boolean'], 'Pages are indexable (meta robots index/noindex). Landing: /indexing/index.', 'seo', $levels, '/indexing/index');
			$params->declare('seo.follow', true, ['type' => 'boolean'], 'Links of pages are followed (follow/nofollow). Landing: /indexing/follow.', 'seo', $levels, '/indexing/follow');
			$params->declare('seo.sitemap', true, ['type' => 'boolean'], 'Published indexable canonical pages are in the landings sitemap. Landing: /indexing/sitemap.', 'seo', $levels, '/indexing/sitemap');
			$params->declare('seo.jsonld_mode', 'auto', ['enum' => SeoSettings::JSONLD_MODES], 'Structured data mode: auto | manual | combined | off. Landing: /jsonld/mode.', 'seo', $levels, '/jsonld/mode');
			$params->declare('seo.title_suffix', '', ['type' => 'string', 'maxLength' => 200], 'Text added to the end of every <title> (e.g. " — Example"); empty — nothing is added.', 'seo', $levels);
			$params->declare('seo.site_name', '', ['type' => 'string', 'maxLength' => 300], 'Site name for og:site_name and the WebSite node; empty — not given.', 'seo', $levels);
		});

		if ($c->has(ResourceStoreInterface::class)) {
			$c->get(ResourceStoreInterface::class)->defineType(Entities::TYPE, Entities::payloadSchema(), 'seo', 'Reusable JSON-LD entity of the project: Organization, LocalBusiness, Service, Product, Person… with a stable @id; referenced from landings by resource id (jsonld.entities, {"$entity": "res_…"}).');
		}

		$opt = static fn (Container $c, string $id): ?object => $c->has($id) ? $c->get($id) : null;
		$c->set(SeoSettings::class, static fn (Container $c): SeoSettings => new SeoSettings($c->get(Defaults::class)));
		$c->set(SeoHead::class, static fn (Container $c): SeoHead => new SeoHead($c->get(SeoPage::class)));
		$c->set(References::class, static fn (Container $c): References => new References($opt($c, ResourceStoreInterface::class), $opt($c, LandingStoreInterface::class)));
		$c->set(Images::class, static fn (Container $c): Images => new Images($opt($c, MediaServiceInterface::class)));
		$c->set(PageSeoBuilder::class, static fn (Container $c): PageSeoBuilder => new PageSeoBuilder($c->get(SeoSettings::class), $c->get(Images::class), $opt($c, RouteServiceInterface::class)));
		$c->set(Entities::class, static fn (Container $c): Entities => new Entities($opt($c, ResourceStoreInterface::class)));
		$c->set(GraphBuilder::class, static fn (Container $c): GraphBuilder => new GraphBuilder($c->get(SeoSettings::class), $c->get(Entities::class), new AutoGraph($c->get(Images::class)), $c->get(Images::class)));
		$c->set(SeoPage::class, static fn (Container $c): SeoPage => new SeoPage($c->get(PageSeoBuilder::class), $c->get(GraphBuilder::class)));
		$c->set(SitemapFiles::class, static fn (): SitemapFiles => SitemapFiles::fromWordPress());
		$c->set(SitemapBuilder::class, static fn (Container $c): SitemapBuilder => new SitemapBuilder($c->get(LandingStoreInterface::class), $c->get(SeoPage::class), $c->get(PageSeoBuilder::class), $c->get(Images::class),
			$opt($c, VersionReaderInterface::class), $opt($c, ResolverInterface::class), $opt($c, RouteServiceInterface::class)));
		$c->set(SeoValidator::class, static fn (Container $c): SeoValidator => new SeoValidator($c->get(SeoPage::class), new PageChecks($c->get(SitemapFiles::class), $opt($c, LandingStoreInterface::class)), new GraphChecks(Vocabulary::default()), new VisibleChecks()));
		$c->set(Notifier::class, static fn (Container $c): Notifier => new Notifier($c->get(LandingStoreInterface::class), $c->get(SitemapBuilder::class), $c->get(Defaults::class)));
		$c->set(Indexing::class, static fn (Container $c): Indexing => new Indexing($c->get(Notifier::class), $c->get(SitemapBuilder::class), $c->get(SitemapFiles::class), $c->get(Defaults::class), $c->get(LandingStoreInterface::class), $opt($c, Jobs::class)));

		$registry = $c->get(Registry::class);
		$registry->add(Registry::CONTROLLERS, new SeoController($c));
		$registry->add(Registry::HEAD, new class ($c) implements HeadContributorInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function head(ComputedState $state, RenderContext $ctx): array
			{
				return $this->c->get(SeoHead::class)->head($state, $ctx);
			}
		});
		$registry->add(Registry::VALIDATORS, new class ($c) implements ValidatorContributorInterface {
			public function __construct(private readonly Container $c)
			{
			}

			public function validate(ComputedState $state, RenderContext $ctx): array
			{
				return $this->c->get(SeoValidator::class)->validate($state, $ctx);
			}
		});
		if ($c->has(Jobs::class)) {
			$c->get(Jobs::class)->register(new IndexingJob($c));
		}
	}

	public function boot(Container $c): void
	{
		add_filter(Hooks::INDEXING_PENDING, static function (mixed $indexing, mixed $landingId = null) use ($c): mixed {
			return is_string($landingId) ? $c->get(Notifier::class)->pending($landingId) + (is_array($indexing) ? $indexing : []) : $indexing;
		}, 10, 2);
		add_action(Hooks::INDEXING_FLUSH, static function (mixed $landingIds = []) use ($c): void {
			try {
				$c->get(Indexing::class)->flush(is_array($landingIds) ? $landingIds : []);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] seo flush: ' . $e::class . ': ' . $e->getMessage());
			}
		}, 10, 1);
		add_filter(Hooks::VALIDATE_DOCUMENT, static function (mixed $errors, mixed $document = [], mixed $landingId = null, mixed $projectId = null) use ($c): mixed {
			return is_array($errors) && is_array($document) ? [...$errors, ...$c->get(References::class)->document($document, is_string($projectId) ? $projectId : null)] : $errors;
		}, 10, 4);
		add_filter(Hooks::VALIDATE_RESOURCE, static function (mixed $errors, mixed $type = null, mixed $payload = null, mixed $projectId = null) use ($c): mixed {
			return is_array($errors) && is_string($type) ? [...$errors, ...$c->get(References::class)->resource($type, $payload, is_string($projectId) ? $projectId : null)] : $errors;
		}, 10, 4);
		add_filter(Hooks::EXPIRY_CONFLICTS, static function (mixed $conflicts, mixed $landing = [], mixed $state = null) use ($c): mixed {
			if (!is_array($conflicts) || !is_array($landing) || !$state instanceof ComputedState) {
				return $conflicts;
			}
			return [...$conflicts, ...$c->get(SeoValidator::class)->conflicts($landing, $state)];
		}, 10, 3);
		add_action(Hooks::DEACTIVATE, static function () use ($c): void {
			$c->get(SitemapFiles::class)->delete();
		});
		add_action('activated_plugin', static function (mixed $plugin = '') use ($c): void {
			if (defined('TRL_FILE') && is_string($plugin) && function_exists('plugin_basename') && $plugin === plugin_basename(TRL_FILE)) {
				try {
					$c->get(Indexing::class)->rebuild();
				} catch (\Throwable $e) {
					error_log('[ai-agent-wp-landing-builder] sitemap on activation: ' . $e->getMessage());
				}
			}
		}, 10, 1);
	}

	public static function registerErrors(): void
	{
		Errors::register('trl_seo_sitemap_write', 500, 'The landings sitemap could not be written: check write access of PHP to the site root (GET /sitemap → writable).', false, 'seo');
		Errors::register('trl_seo_reference_invalid', 422, 'A JSON-LD entity or a landing the SEO data refers to does not exist, is not an entity or belongs to another project.', false, 'seo');
	}

	private static function defaults(Defaults $d): void
	{
		$m = 'seo';
		$d->define('seo.canonical_strip_params', self::CANONICAL_STRIP, ['type' => 'array', 'maxItems' => 200, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100]], 'Query parameters removed from a canonical URL given by the agent (marketing and technical; "*" at the end — prefix). The default canonical has no parameters at all.', $m);
		// locked: on a copy of the site a real notification would go to Google with the production key (Recrawler
		// sends to Google past WP_HTTP_BLOCK_EXTERNAL); outside production the default is simulate
		$env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
		$d->define('indexing.notify', $env === 'production' ? 'recrawler' : 'simulate', ['enum' => Notifier::MODES], 'Search engine notifications after publishing: recrawler — Recrawler\'s own hooks (its settings are not changed); simulate — only the journal; off. Default: recrawler in production, simulate elsewhere. Config only: TRL_DEFAULTS in wp-config.', $m, true);
		$d->define('indexing.notify_interval', 60, ['type' => 'integer', 'minimum' => 0, 'maximum' => 86400], 'Own throttling: a landing is announced not more often than once in this many seconds.', $m);
		$d->define('sitemap.max_urls', 50000, ['type' => 'integer', 'minimum' => 1, 'maximum' => 50000], 'URLs per sitemap file; more — sitemap index and parts landings-sitemap-N.xml (protocol limit 50 000).', $m);
		$d->define('sitemap.max_bytes', 52428800, ['type' => 'integer', 'minimum' => 10240, 'maximum' => 52428800], 'Bytes per sitemap file (protocol limit 50 MB uncompressed).', $m);
		$d->define('sitemap.sync_limit', 300, ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000], 'Up to this many published landings the sitemap is rebuilt right after the publish answer; more — a long operation seo.indexing (/jobs).', $m);
	}
}
