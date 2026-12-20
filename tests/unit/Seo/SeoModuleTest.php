<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Seo\Api\SeoController;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\IndexingJob;
use AsiaDevTeam\LandingBuilder\Seo\SeoModule;
use AsiaDevTeam\LandingBuilder\Seo\SeoSchemas;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** Registration: sections and their schemas, inheritable settings, defaults, errors, registry, job, hooks. */
#[CoversClass(SeoModule::class)]
#[CoversClass(SeoSchemas::class)]
final class SeoModuleTest extends SeoTestCase
{
	public function testSectionsSchemasAndDefaults(): void
	{
		$doc = $this->c->get(Document::class);
		foreach (['seo', 'indexing', 'jsonld'] as $s) {
			self::assertTrue($doc->hasSection($s), $s);
			self::assertSame('seo', $doc->sections()[$s]['module']);
		}
		self::assertSame([], $doc->sections()['indexing']['default'], 'index/follow/sitemap have no value in the skeleton: they inherit');
		$schemas = $this->c->get(SchemaRegistry::class);
		self::assertSame([], $schemas->validate('seo-section', [
			'title' => 'Велопрокат', 'description' => 'Описание', 'canonical' => '/bike-rental/?utm_source=x', 'robots' => ['max-image-preview:large'],
			'meta' => [['name' => 'yandex-verification', 'content' => 'abc']], 'og' => ['image' => 'https://example.test/a.jpg', 'type' => 'article', 'url' => '/bike-rental/'],
			'twitter' => ['card' => 'summary'], 'published_at' => '2026-12-01T10:00:00+07:00', 'author' => ['name' => 'Mike', 'type' => 'Person'],
			'publisher' => ['$entity' => 'res_00000000000000000000000001'], 'breadcrumbs' => [['name' => 'Главная', 'path' => '/'], ['name' => 'Велопрокат']],
		]));
		self::assertNotSame([], $schemas->validate('seo-section', ['meta' => [['name' => 'a', 'property' => 'b', 'content' => 'c']]]), 'one of name/property/http_equiv');
		self::assertNotSame([], $schemas->validate('seo-section', ['canonical' => 'javascript:alert(1)']));
		self::assertNotSame([], $schemas->validate('seo-section', ['canonical' => '//evil.example/x']), 'no protocol-relative links');
		self::assertNotSame([], $schemas->validate('seo-section', ['breadcrumbs' => [['name' => 'x', 'path' => "/a\nb"]]]), 'safe-url');
		self::assertNotSame([], $schemas->validate('seo-section', ['twitter' => ['site' => '@x']]), 'removed field');
		self::assertNotSame([], $schemas->validate('indexing-section', ['headers' => ['content_language' => true]]), 'removed field');
		self::assertNotSame([], $schemas->validate('jsonld-section', ['main_entity' => []]), 'main_entity: an @id or {"$entity"} / {"@id"}');
		self::assertNotSame([], $schemas->validate('jsonld-section', ['page_type' => 'AboutPage']), 'removed field');
		self::assertFalse($schemas->has('sitemap-rebuild'));
		self::assertSame([], $schemas->validate('indexing-section', ['index' => false, 'headers' => ['x_robots_tag' => 'always']]));
		self::assertNotSame([], $schemas->validate('indexing-section', ['headers' => ['x_robots_tag' => 'sometimes']]));
		self::assertSame([], $schemas->validate('jsonld-section', ['mode' => 'combined', 'graph' => [['@type' => 'Service', '@id' => '#svc', 'offers' => ['@type' => 'Offer', 'price' => ['$var' => 'price']]]], 'entities' => ['res_00000000000000000000000001'], 'auto' => ['faq' => false]]));
		self::assertNotSame([], $schemas->validate('jsonld-section', ['mode' => 'sometimes']));

		$d = $this->c->get(Defaults::class);
		self::assertSame('recrawler', $d->get('indexing.notify'), 'production');
		self::assertTrue($d->describe()['items']['indexing.notify']['locked'], 'config only (TRL_DEFAULTS)');
		$GLOBALS['trl_test_wp']['environment'] = 'staging';
		$other = $this->container();
		(new SeoModule())->register($other);
		self::assertSame('simulate', $other->get(Defaults::class)->get('indexing.notify'), 'outside production: simulate');
		self::assertSame(60, $d->get('indexing.notify_interval'));
		self::assertSame(50000, $d->get('sitemap.max_urls'));
		self::assertSame(52428800, $d->get('sitemap.max_bytes'));
		self::assertContains('utm_*', $d->get('seo.canonical_strip_params'));
		self::assertSame(500, Errors::status('trl_seo_sitemap_write'));
		self::assertSame(422, Errors::status('trl_seo_reference_invalid'));
	}

	public function testInheritableSettingsDeclared(): void
	{
		$registry = new class {
			public array $declared = [];

			public function declare(string $key, mixed $default, array $schema, string $description, string $module, array $levels = [], ?string $landingPath = null): void
			{
				$this->declared[$key] = [$default, $levels, $landingPath];
			}
		};
		do_action(Hooks::INHERITABLE_PARAMS, $registry);
		self::assertSame([true, ['project', 'landing'], '/indexing/index'], $registry->declared['seo.index']);
		self::assertSame('/indexing/follow', $registry->declared['seo.follow'][2]);
		self::assertSame('/indexing/sitemap', $registry->declared['seo.sitemap'][2]);
		self::assertSame(['auto', ['project', 'landing'], '/jsonld/mode'], $registry->declared['seo.jsonld_mode']);
		self::assertSame('', $registry->declared['seo.title_suffix'][0]);
	}

	public function testRegistryJobAndHooks(): void
	{
		$r = $this->c->get(Registry::class);
		self::assertCount(1, array_filter($r->all(Registry::CONTROLLERS), static fn (object $o): bool => $o instanceof SeoController));
		self::assertCount(1, $r->all(Registry::HEAD));
		self::assertCount(1, $r->all(Registry::VALIDATORS));
		self::assertContains(IndexingJob::TYPE, $this->c->get(Jobs::class)->types());

		(new SeoModule())->boot($this->c);
		self::assertNotFalse(has_filter(Hooks::INDEXING_PENDING));
		self::assertNotFalse(has_action(Hooks::INDEXING_FLUSH));
		self::assertNotFalse(has_filter(Hooks::EXPIRY_CONFLICTS));
		self::assertNotFalse(has_filter(Hooks::VALIDATE_DOCUMENT));
		self::assertNotFalse(has_filter(Hooks::VALIDATE_RESOURCE));
		self::assertNotFalse(has_action(Hooks::DEACTIVATE));
		$pending = apply_filters(Hooks::INDEXING_PENDING, ['status' => 'queued'], self::LANDING, self::URL);
		self::assertSame(['notify' => 'skipped', 'reason' => 'not_found', 'status' => 'queued', 'sitemap' => 'queued', 'mode' => 'recrawler'], $pending);

		file_put_contents($this->root . '/landings-sitemap.xml', '<urlset/>');
		file_put_contents($this->root . '/landings-sitemap-2.xml', '<urlset/>');
		file_put_contents($this->root . '/robots.txt', 'User-agent: *');
		do_action(Hooks::DEACTIVATE);
		self::assertFileDoesNotExist($this->root . '/landings-sitemap.xml');
		self::assertFileDoesNotExist($this->root . '/landings-sitemap-2.xml');
		self::assertFileExists($this->root . '/robots.txt', 'other files are never touched');
	}
}
