<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions\Support;

use AsiaDevTeam\LandingBuilder\Actions\ActionsModule;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Integrations\IntegrationsModule;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Module F tests: the core container, the actions and integrations modules registered, neighbours replaced by
 * fakes of their contracts (landings, resources, routes); site http://example.test; project prj_1.
 */
abstract class ActionsTestCase extends CoreTestCase
{
	public const SELF = 'lnd_00000000000000000000000001';
	public const A = 'lnd_00000000000000000000000002';
	public const B = 'lnd_00000000000000000000000003';
	public const C = 'lnd_00000000000000000000000004';

	protected Container $c;
	protected FakeLandings $landings;
	protected FakeResources $resources;
	protected FakeRoutes $routes;
	protected FakeVersions $versions;

	protected function setUp(): void
	{
		parent::setUp();
		$this->c = $this->container();
		$this->landings = new FakeLandings();
		$this->resources = new FakeResources();
		$this->routes = new FakeRoutes();
		$this->versions = new FakeVersions($this->landings);
		$this->c->instance(VersionReaderInterface::class, $this->versions);
		$this->c->instance(LandingStoreInterface::class, $this->landings);
		$this->c->instance(ResourceStoreInterface::class, $this->resources);
		$this->c->instance(RouteServiceInterface::class, $this->routes);
		(new ActionsModule())->register($this->c);
		(new IntegrationsModule())->register($this->c);
	}

	protected function landing(string $id, string $name, string $status = 'published', array $links = [], string $project = 'prj_1'): void
	{
		$this->landings->add($id, $name, $status, $links, $project);
		if ($status === 'published') {
			$this->routes->urls[$id] = 'http://example.test/' . strtolower(str_replace(' ', '-', $name)) . '/';
		}
	}

	/** A computed document: a root with $nodes (parent n_root unless given) and sections. */
	protected static function doc(array $sections = [], array $nodes = []): array
	{
		$all = ['n_root' => ['id' => 'n_root', 'type' => 'section', 'tag' => 'main', 'children' => array_keys($nodes)]];
		foreach ($nodes as $id => $n) {
			$all[$id] = $n + ['id' => $id, 'children' => []];
		}
		return $sections + ['format_version' => 1, 'meta' => ['name' => 'Self', 'lang' => 'ru'], 'settings' => [], 'tree' => ['root' => 'n_root', 'nodes' => $all]];
	}

	protected function ctx(array $doc, string $mode = RenderContext::PUBLIC, ?array $snapshot = null): RenderContext
	{
		$opts = new RenderOptions($mode, self::SELF, 'prj_1', $snapshot !== null ? 'ver_1' : null, 'http://example.test/self/', $snapshot !== null ? ResolveContext::VERSION : ResolveContext::WORKING, [], null, $snapshot);
		return new RenderContext(new ComputedState($doc), $opts, $this->c);
	}

	/** @param list<array> $issues @return list<string> */
	protected static function codes(array $issues): array
	{
		return array_values(array_map(static fn (array $i): string => (string) $i['code'], $issues));
	}
}
