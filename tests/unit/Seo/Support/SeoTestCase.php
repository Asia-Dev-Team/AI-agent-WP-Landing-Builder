<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo\Support;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Seo\SeoModule;
use AsiaDevTeam\LandingBuilder\Seo\SeoPage;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * SEO tests: the core container and in-memory database (journal, jobs), the SEO module registered, neighbour
 * modules replaced by fakes of their contracts; site http://example.test; sitemap files in a temporary folder.
 */
abstract class SeoTestCase extends CoreTestCase
{
	public const LANDING = 'lnd_00000000000000000000000001';
	public const URL = 'http://example.test/bike-rental/';

	protected Container $c;
	protected FakeLandings $landings;
	protected FakeRoutes $routes;
	protected FakeMedia $media;
	protected FakeVersions $versions;
	protected string $root;

	protected function setUp(): void
	{
		parent::setUp();
		$this->c = $this->container();
		(new SeoModule())->register($this->c);
		$this->landings = new FakeLandings();
		$this->routes = new FakeRoutes([self::LANDING => self::URL]);
		$this->media = new FakeMedia();
		$this->versions = new FakeVersions();
		$this->c->instance(VersionReaderInterface::class, $this->versions);
		$this->c->instance(LandingStoreInterface::class, $this->landings);
		$this->c->instance(RouteServiceInterface::class, $this->routes);
		$this->c->instance(MediaServiceInterface::class, $this->media);
		$this->root = sys_get_temp_dir() . '/trl-seo-' . bin2hex(random_bytes(6));
		mkdir($this->root);
		$this->c->instance(SitemapFiles::class, new SitemapFiles($this->root, $this->root . '/work', 'http://example.test/'));
	}

	protected function tearDown(): void
	{
		if (is_dir($this->root)) {
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
			foreach ($it as $f) {
				$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
			}
			rmdir($this->root);
		}
		parent::tearDown();
	}

	/** A computed document: meta, settings with the SEO keys as the Resolver gives them, a page root with $nodes. */
	protected static function doc(array $sections = [], array $nodes = [], array $settings = []): array
	{
		$root = ['id' => 'n_root', 'type' => 'page', 'tag' => 'main', 'children' => array_keys(array_filter($nodes, static fn (array $n): bool => ($n['parent'] ?? 'n_root') === 'n_root'))];
		$all = ['n_root' => $root];
		foreach ($nodes as $id => $n) {
			$all[$id] = $n + ['id' => $id, 'children' => []];
		}
		return $sections + [
			'format_version' => 1,
			'meta' => ['name' => 'Bike rental', 'lang' => 'ru', 'region' => 'TH', 'locale' => 'ru_RU'],
			'route' => ['path' => '/bike-rental/'],
			'settings' => $settings + ['seo.index' => true, 'seo.follow' => true, 'seo.sitemap' => true, 'seo.jsonld_mode' => 'auto', 'seo.title_suffix' => '', 'seo.site_name' => 'Example Travel'],
			'tree' => ['root' => 'n_root', 'nodes' => $all],
			'seo' => [],
			'indexing' => [],
			'jsonld' => ['graph' => [], 'entities' => []],
		];
	}

	protected function ctx(array $doc, string $mode = RenderContext::API, ?array $snapshot = null, string $url = self::URL): RenderContext
	{
		$opts = new RenderOptions($mode, self::LANDING, 'prj_1', $snapshot !== null ? 'ver_1' : null, $url, $snapshot !== null ? ResolveContext::VERSION : ResolveContext::WORKING, [], new \DateTimeImmutable('2026-12-20T00:00:00Z'), $snapshot);
		return new RenderContext(new ComputedState($doc), $opts, $this->c);
	}

	/** @return array{page: array, graph: array} */
	protected function model(array $doc, string $mode = RenderContext::API, ?array $snapshot = null): array
	{
		return $this->c->get(SeoPage::class)->forContext($this->ctx($doc, $mode, $snapshot));
	}

	/** indexing.notify is locked (config only): a test sets it as TRL_DEFAULTS would. */
	protected function notifyMode(string $mode): void
	{
		$this->c->get(Defaults::class)->define('indexing.notify', $mode, ['enum' => Notifier::MODES], 'test', 'seo', true);
	}

	/** @param list<array> $issues @return list<string> codes */
	protected static function codes(array $issues): array
	{
		return array_values(array_map(static fn (array $i): string => (string) $i['code'], $issues));
	}
}
