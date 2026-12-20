<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing\Support;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Routing\ConflictChecker;
use AsiaDevTeam\LandingBuilder\Routing\Http\RequestHandler;
use AsiaDevTeam\LandingBuilder\Routing\Probe\WordPressProbe;
use AsiaDevTeam\LandingBuilder\Routing\RouteMap;
use AsiaDevTeam\LandingBuilder\Routing\RouteService;
use AsiaDevTeam\LandingBuilder\Routing\RoutingModule;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Base of the Routing tests: clean WordPress stubs (site https://site.example), an in-memory $wpdb for
 * Tx and the journal, the routes in MemoryRouteStore, WordPress answers from FakeProbe (plain WordPress
 * rewrite rules), the container as Plugin::boot() + CoreModule + RoutingModule.
 */
abstract class RoutingTestCase extends TestCase
{
	protected RoutingTestDb $db;
	protected MemoryRouteStore $store;
	protected FakeProbe $probe;
	protected Container $c;

	private array $errorsCatalog = [];
	private mixed $previousWpdb = null;
	private string|false $previousErrorLog = false;
	private string $errorLogFile = '';

	protected function setUp(): void
	{
		parent::setUp();
		trl_tests_reset_wp_state();
		$GLOBALS['trl_test_wp']['options']['home'] = 'https://site.example';
		$GLOBALS['trl_test_wp']['options']['siteurl'] = 'https://site.example';
		$GLOBALS['trl_test_wp']['http'] = [];
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		$this->db = new RoutingTestDb();
		$GLOBALS['wpdb'] = $this->db;
		self::resetStatics();
		$this->errorsCatalog = (new \ReflectionProperty(Errors::class, 'catalog'))->getValue();
		$this->errorLogFile = (string) tempnam(TRL_TESTS_ROOT, '.trl-routing-errlog-');
		$this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = [];

		$this->store = new MemoryRouteStore();
		$this->probe = new FakeProbe();
		$this->c = $this->buildContainer();
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(Errors::class, 'catalog'))->setValue(null, $this->errorsCatalog);
		self::resetStatics();
		ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
		$log = is_file($this->errorLogFile) ? (string) file_get_contents($this->errorLogFile) : '';
		if ($this->errorLogFile !== '' && is_file($this->errorLogFile)) {
			unlink($this->errorLogFile);
		}
		$GLOBALS['wpdb'] = $this->previousWpdb;
		unset($_SERVER['REQUEST_URI']);
		$_GET = [];
		trl_tests_reset_wp_state();
		parent::tearDown();
		self::assertSame('', $log, 'error_log() output during the test');
	}

	protected function buildContainer(): Container
	{
		$c = new Container();
		$c->instance(Container::class, $c);
		$c->set(SchemaRegistry::class, static fn (): SchemaRegistry => new SchemaRegistry());
		$c->set(Defaults::class, static fn (Container $c): Defaults => new Defaults($c->get(SchemaRegistry::class)));
		$c->set(Document::class, static fn (): Document => new Document());
		$c->set(Registry::class, static fn (): Registry => new Registry());
		$c->set(Routes::class, static fn (): Routes => new Routes());
		(new CoreModule())->register($c);
		(new RoutingModule())->register($c);
		// the purge address is config only (TRL_CACHE_PURGE_BASE); tests set it as wp-config would
		$c->get(Defaults::class)->define('cache.purge_base', 'http://127.0.0.1', ['type' => 'string', 'format' => 'uri'], 'test', 'routing', true);
		$store = $this->store;
		$probe = $this->probe;
		$c->set(RouteStore::class, static fn (): RouteStore => $store);
		$c->set(WordPressProbe::class, static fn (): WordPressProbe => $probe);
		$c->set(RequestHandler::class, static fn (Container $c): RequestHandler => new RequestHandler($c->get(RouteMap::class), $c, $c->get(Defaults::class), new RecordingEmitter(), static fn (): int => 1_800_000_000));
		return $c;
	}

	/** Override defaults (as PATCH /defaults would, without its schema check). */
	protected function setDefaults(array $values): void
	{
		$o = (array) get_option(Defaults::OPTION, []);
		update_option(Defaults::OPTION, array_merge($o, $values));
		(new \ReflectionProperty(Defaults::class, 'overrides'))->setValue($this->c->get(Defaults::class), null);
	}

	protected function routes(): RouteService
	{
		return $this->c->get(RouteService::class);
	}

	protected function checker(): ConflictChecker
	{
		return $this->c->get(ConflictChecker::class);
	}

	/** Reasons of the conflicts of a path (landing id optional). */
	protected function reasons(string $path, ?string $landingId = null, string $policy = 'always'): array
	{
		$res = $this->routes()->check($path, $landingId, $policy);
		return array_values(array_unique(array_map(static fn (array $c): string => $c['reason'], $res['conflicts'])));
	}

	protected function details(string $path, ?string $landingId = null, string $policy = 'always'): array
	{
		$res = $this->routes()->check($path, $landingId, $policy);
		return array_values(array_unique(array_map(static fn (array $c): string => $c['detail'], $res['conflicts'])));
	}

	/** Journal rows written so far. */
	protected function journal(): array
	{
		return $this->db->rows('wp_trl_log');
	}

	/** Purge requests sent (wp_remote_request stub). */
	protected function purges(): array
	{
		return array_map(static fn (array $r): string => $r['args']['method'] . ' ' . $r['url'], $GLOBALS['trl_test_wp']['http'] ?? []);
	}

	protected static function landingId(string $suffix = '1'): string
	{
		return 'lnd_' . str_pad($suffix, 26, '0', STR_PAD_LEFT);
	}

	private static function resetStatics(): void
	{
		foreach (['frames' => [], 'broken' => false, 'connection' => null, 'depth' => 0, 'rollbackOnly' => false, 'afterCommit' => [], 'afterRollback' => []] as $p => $v) {
			if (property_exists(Tx::class, $p)) {
				(new \ReflectionProperty(Tx::class, $p))->setValue(null, $v);
			}
		}
		(new \ReflectionProperty(Audit::class, 'requestId'))->setValue(null, null);
	}
}
