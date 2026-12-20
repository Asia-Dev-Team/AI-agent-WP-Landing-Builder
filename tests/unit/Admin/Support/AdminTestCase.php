<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Admin\Support;

require_once __DIR__ . '/AdminFakes.php';

use AsiaDevTeam\LandingBuilder\Admin\AdminModule;
use AsiaDevTeam\LandingBuilder\Admin\AgentAccess;
use AsiaDevTeam\LandingBuilder\Admin\DashboardData;
use AsiaDevTeam\LandingBuilder\Admin\DashboardPage;
use AsiaDevTeam\LandingBuilder\Admin\PreviewAction;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support\StoreTestCase;

/**
 * Dashboard tests: the real data stores of the module data (in memory, StoreTestCase), the real version and
 * preview-link stores of lifecycle on the same in-memory database, routes and the route store — fakes, the
 * notifier of seo (only status()/mode() are used: its sitemap builder is not constructed), the module admin
 * registered. The current user is an administrator (manage_options).
 */
abstract class AdminTestCase extends StoreTestCase
{
	protected FakeRoutes $routes;
	protected FakeRouteStore $routeStore;

	protected function setUp(): void
	{
		parent::setUp();
		$c = $this->c;
		$this->routes = new FakeRoutes();
		$this->routeStore = new FakeRouteStore($this->routes);
		$c->instance(RouteServiceInterface::class, $this->routes);
		$c->instance(RouteStore::class, $this->routeStore);
		$c->set(VersionStore::class, static fn ($c): VersionStore => new VersionStore($c->get(Schema::class)));
		$c->set(VersionReaderInterface::class, static fn ($c): VersionStore => $c->get(VersionStore::class));
		$c->set(PreviewTokenStore::class, static fn ($c): PreviewTokenStore => new PreviewTokenStore($c->get(Schema::class)));
		$c->get(Defaults::class)->define('indexing.notify', 'simulate', ['enum' => Notifier::MODES], 'Test.', 'seo', true);
		$c->get(Defaults::class)->define('indexing.notify_interval', 60, ['type' => 'integer'], 'Test.', 'seo');
		$c->get(Defaults::class)->define('lifecycle.preview_ttl_max', 2592000, ['type' => 'integer'], 'Test.', 'lifecycle');
		$sitemap = (new \ReflectionClass(SitemapBuilder::class))->newInstanceWithoutConstructor();
		$c->set(Notifier::class, static fn ($c): Notifier => new Notifier($c->get(\AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface::class), $sitemap, $c->get(Defaults::class)));
		(new AdminModule())->register($c);
		trl_tests_set_user(new \WP_User(1, 'owner', ['administrator'], []));
		$GLOBALS['trl_test_wp']['display_names'][1] = 'Owner';
		$GLOBALS['trl_test_wp']['caps']['manage_options'] = true;
	}

	protected function data(): DashboardData
	{
		return $this->c->get(DashboardData::class);
	}

	protected function page(?AgentAccess $agent = null): DashboardPage
	{
		return $agent === null ? $this->c->get(DashboardPage::class) : new DashboardPage($this->data(), $agent);
	}

	protected function preview(): PreviewAction
	{
		return $this->c->get(PreviewAction::class);
	}

	/** Agent access with the door's functions given by name (none — AI-agent WP Access is absent). @param array<string, callable> $fns */
	protected static function agent(array $fns): AgentAccess
	{
		return new AgentAccess(static fn (string $name): ?callable => $fns[$name] ?? null);
	}

	/** A landing published with version 1 at $path. */
	protected function published(string $projectId, string $name, string $path): array
	{
		$l = $this->landing($projectId, [], ['name' => $name]);
		$versions = $this->c->get(VersionStore::class);
		$v = Tx::run(static fn (): array => $versions->create($l['id'], ['document' => []], 'first', \AsiaDevTeam\LandingBuilder\Core\Ids::new('ver')));
		$this->routes->set($l['id'], $path, null);
		return $this->landings()->updateRecord($l['id'], ['status' => 'published', 'published_version_id' => $v['id'], 'published_at' => '2026-12-20 10:00:00'], null, 'publish', "Published version 1 of {$l['id']}.");
	}
}
