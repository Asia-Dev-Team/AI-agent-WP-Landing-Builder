<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support;

require_once __DIR__ . '/Fakes.php';

use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Lifecycle\LifecycleModule;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Lifecycle tests: the in-memory database of the core tests (Tx, journal, jobs, the module's tables), the
 * Lifecycle module registered, the neighbour modules replaced by fakes of their contracts.
 */
abstract class LifecycleTestCase extends CoreTestCase
{
	protected Container $c;
	protected FakeLandings $landings;
	protected FakeRoutes $routes;
	protected FakeResources $resources;
	protected FakeSnapshots $snapshots;
	protected FakeDependencies $deps;
	protected RecordingPurger $purger;
	protected RecordingHook $hook;

	protected function setUp(): void
	{
		parent::setUp();
		$this->c = $this->container();
		$this->landings = new FakeLandings();
		$this->routes = new FakeRoutes();
		$this->resources = new FakeResources();
		$this->snapshots = new FakeSnapshots($this->resources);
		$this->deps = new FakeDependencies();
		$this->purger = new RecordingPurger();
		$this->hook = new RecordingHook();
		$this->c->instance(LandingStoreInterface::class, $this->landings);
		$this->c->instance(RouteServiceInterface::class, $this->routes);
		$this->c->instance(ResourceStoreInterface::class, $this->resources);
		$this->c->instance(SnapshotServiceInterface::class, $this->snapshots);
		$this->c->instance(DependencyServiceInterface::class, $this->deps);
		$this->c->instance(ProjectStoreInterface::class, new FakeProjects());
		$this->c->instance(Emitter::class, new ThrowingSink());
		$this->c->instance(Schema::class, new Schema());
		$this->db->keys['wp_trl_render_cache'] = ['variant'];
		$this->db->keys['wp_trl_import_items'] = ['item_key'];
		$module = new LifecycleModule();
		$module->register($this->c);
		$reg = $this->c->get(Registry::class);
		$reg->add(Registry::PURGERS, $this->purger);
		$reg->add(Registry::PUBLISH_HOOKS, $this->hook);
		foreach ($reg->all(Registry::CONTROLLERS) as $ctrl) {
			$ctrl->register();
		}
		trl_tests_set_user(new \WP_User(7, 'ai-agent', ['ai-agent'], []));
		$GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = true;
		$_GET = [];
		unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE']);
	}

	protected function tearDown(): void
	{
		$_GET = [];
		unset($_SERVER['HTTP_IF_NONE_MATCH'], $_SERVER['HTTP_IF_MODIFIED_SINCE'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']);
		parent::tearDown();
	}

	/** A landing document: route, indexing, optional uses of resources and extra sections. */
	protected static function doc(string $path = '/promo/', array $extra = []): array
	{
		return $extra + ['format_version' => 1, 'meta' => ['name' => 'Promo', 'lang' => 'ru'], 'route' => ['path' => $path], 'indexing' => ['index' => true]];
	}

	/** Request to a route of the module, as the REST server runs it. */
	protected function dispatch(string $method, string $path, array $headers = [], array $query = [], ?array $body = null): \WP_REST_Response
	{
		$match = $this->c->get(Routes::class)->match($method, $path);
		self::assertNotNull($match, "route {$method} {$path}");
		[$route, $params] = $match;
		$r = new \WP_REST_Request($method, '/ai-landing/v1' . $path);
		$r->set_url_params($params);
		$r->set_query_params($query);
		foreach ($headers as $k => $v) {
			$r->set_header($k, $v);
		}
		if ($body !== null) {
			$r->set_header('Content-Type', 'application/json');
			$r->set_body((string) json_encode($body));
		}
		$res = ($route['callback'])($r);
		return $res instanceof \WP_Error ? rest_convert_error_to_response($res) : rest_ensure_response($res);
	}

	/** Run $fn and assert it throws TrlException with $code. */
	protected static function assertTrlError(string $code, callable $fn): TrlException
	{
		try {
			$fn();
		} catch (TrlException $e) {
			self::assertSame($code, $e->errorCode, $e->getMessage());
			return $e;
		}
		self::fail("expected {$code}");
	}

	protected static function code(\WP_REST_Response $r): ?string
	{
		$d = $r->get_data();
		return is_array($d) ? ($d['code'] ?? null) : null;
	}

	/** Rows of a table of the in-memory database. @return list<array> */
	protected function table(string $short): array
	{
		return $this->db->tables['wp_trl_' . $short] ?? [];
	}
}
