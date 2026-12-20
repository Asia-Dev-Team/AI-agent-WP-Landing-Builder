<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResolveModulePart;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Resolver;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResourceStore;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DependencyRowsInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;

/**
 * Container with the core + the Resolve part on in-memory storage; test types `component`, `design`, `font`,
 * `collection`; test settings seo.index (landing only, landing_path /indexing/index), ui.theme (all levels),
 * ui.radius (all levels, integer), proj.only (project only).
 */
abstract class ResolveTestCase extends TestCase
{
	public const PRJ = 'prj_01000000000000000000000001';
	public const PRJ2 = 'prj_01000000000000000000000002';
	public const LND = 'lnd_01000000000000000000000001';
	public const LND2 = 'lnd_01000000000000000000000002';

	protected Container $c;

	protected MemoryResourceRows $rows;

	protected MemoryDependencyRows $deps;

	protected MemoryLandingReader $landings;

	protected NullWpdb $db;

	private mixed $previousWpdb = null;

	private string|false $previousLog = false;

	private string $logFile = '';

	protected function setUp(): void
	{
		parent::setUp();
		trl_tests_reset_wp_state();
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		$this->db = new NullWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->logFile = (string) tempnam(sys_get_temp_dir(), 'trl-resolve-log-');
		$this->previousLog = ini_set('error_log', $this->logFile);
		$c = new Container();
		$c->instance(Container::class, $c);
		$c->set(SchemaRegistry::class, static fn (): SchemaRegistry => new SchemaRegistry());
		$c->set(Defaults::class, static fn (Container $c): Defaults => new Defaults($c->get(SchemaRegistry::class)));
		$c->set(Document::class, static fn (): Document => new Document());
		$c->set(Registry::class, static fn (): Registry => new Registry());
		$c->set(Routes::class, static fn (): Routes => new Routes());
		(new CoreModule())->register($c);
		$this->c = $c;
		$this->rows = new MemoryResourceRows();
		$this->deps = new MemoryDependencyRows();
		$this->landings = new MemoryLandingReader();
		$this->c->instance(ResourceRowsInterface::class, $this->rows);
		$this->c->instance(DependencyRowsInterface::class, $this->deps);
		$this->c->instance(LandingReaderInterface::class, $this->landings);
		$this->c->instance(LandingStoreInterface::class, $this->landings);
		$part = new ResolveModulePart();
		$part->register($this->c);
		$store = $this->c->get(ResourceStore::class);
		$store->defineType('component', ['type' => 'object', 'required' => ['root', 'nodes'], 'properties' => ['root' => ['type' => 'string'], 'nodes' => ['type' => 'object'], 'params' => ['type' => 'object']]], 'test', 'Library component.');
		$store->defineType('design', ['type' => 'object', 'properties' => ['tokens' => ['type' => 'object'], 'settings' => ['type' => 'object']]], 'test', 'Design set.');
		$store->defineType('font', ['type' => 'object'], 'test', 'Font.');
		$store->defineType('collection', ['type' => 'object'], 'test', 'Collection.');
		add_action(InheritableRegistry::ACTION, static function (InheritableRegistry $r): void {
			$r->declare('seo.index', true, ['type' => 'boolean'], 'Index the page.', 'test', ['project', 'landing'], '/indexing/index');
			$r->declare('ui.theme', 'light', ['enum' => ['light', 'dark']], 'Theme.', 'test');
			$r->declare('ui.radius', 4, ['type' => 'integer', 'minimum' => 0], 'Corner radius.', 'test');
			$r->declare('proj.only', 'a', ['type' => 'string'], 'Project-level only.', 'test', ['project']);
		});
		$part->boot($this->c);
		$this->landings->addProject(self::PRJ, 'Пример');
		$this->landings->addProject(self::PRJ2, 'Other');
	}

	protected function tearDown(): void
	{
		$GLOBALS['wpdb'] = $this->previousWpdb;
		ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
		$log = is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
		@unlink($this->logFile);
		trl_tests_reset_wp_state();
		parent::tearDown();
		self::assertSame('', $log, 'nothing written to the PHP error log');
	}

	public static function rid(int $n): string
	{
		return sprintf('res_01%024d', $n);
	}

	public static function vid(int $n): string
	{
		return sprintf('ver_01%024d', $n);
	}

	protected function store(): ResourceStore
	{
		return $this->c->get(ResourceStore::class);
	}

	protected function resolver(): Resolver
	{
		return $this->c->get(Resolver::class);
	}

	/** A minimal document with a tree root → children. */
	protected static function doc(array $over = [], array $nodes = []): array
	{
		$nodes = $nodes ?: ['root' => ['id' => 'root', 'type' => 'section', 'children' => []]];
		return array_replace([
			'format_version' => 1,
			'meta' => ['name' => 'Велопрокат', 'lang' => 'ru', 'region' => 'TH', 'locale' => 'ru_RU'],
			'route' => ['path' => '/spring-sale/'],
			'settings' => [],
			'tokens' => [],
			'variables' => [],
			'tree' => ['root' => 'root', 'nodes' => $nodes],
			'seo' => ['title' => 'Велопрокат · {{project.name}}'],
			'expiry' => [],
			'uses' => ['resources' => []],
		], $over);
	}

	protected function resolve(array $doc, ?string $now = null, string $landing = self::LND): ComputedState
	{
		$t = $now !== null ? new \DateTimeImmutable($now) : new \DateTimeImmutable('2026-12-19T12:00:00Z');
		return $this->resolver()->resolve($doc, new ResolveContext($landing, self::PRJ, ResolveContext::WORKING, [], $t));
	}

	/** @return list<string> codes of issues of a level (all levels when null) */
	protected static function codes(ComputedState $s, ?string $level = null): array
	{
		return array_values(array_map(static fn (array $i): string => $i['code'], array_filter($s->issues, static fn (array $i): bool => $level === null || $i['level'] === $level)));
	}

	protected static function issue(ComputedState $s, string $code): ?array
	{
		foreach ($s->issues as $i) {
			if ($i['code'] === $code) {
				return $i;
			}
		}
		return null;
	}
}
