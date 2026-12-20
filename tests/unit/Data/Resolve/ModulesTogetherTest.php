<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Every module present in the tree registers in one container together with the Resolve part: no clash of
 * document sections or schemas (tokens, tokens-map are shared with Style), the document schema is built and
 * accepts the Resolve sections.
 */
#[CoversNothing]
final class ModulesTogetherTest extends TestCase
{
	private const MODULES = [
		'AsiaDevTeam\\LandingBuilder\\Db\\DbModule',
		'AsiaDevTeam\\LandingBuilder\\Data\\DataModule',
		'AsiaDevTeam\\LandingBuilder\\Components\\ComponentsModule',
		'AsiaDevTeam\\LandingBuilder\\Style\\StyleModule',
		'AsiaDevTeam\\LandingBuilder\\Routing\\RoutingModule',
		'AsiaDevTeam\\LandingBuilder\\Media\\MediaModule',
		'AsiaDevTeam\\LandingBuilder\\Seo\\SeoModule',
		'AsiaDevTeam\\LandingBuilder\\Actions\\ActionsModule',
		'AsiaDevTeam\\LandingBuilder\\Integrations\\IntegrationsModule',
		'AsiaDevTeam\\LandingBuilder\\Lifecycle\\LifecycleModule',
		'AsiaDevTeam\\LandingBuilder\\Describe\\DescribeModule',
	];

	protected function setUp(): void
	{
		trl_tests_reset_wp_state();
	}

	protected function tearDown(): void
	{
		trl_tests_reset_wp_state();
	}

	public function testModulesRegisterTogether(): void
	{
		$c = new Container();
		$c->instance(Container::class, $c);
		$c->set(SchemaRegistry::class, static fn (): SchemaRegistry => new SchemaRegistry());
		$c->set(Defaults::class, static fn (Container $c): Defaults => new Defaults($c->get(SchemaRegistry::class)));
		$c->set(Document::class, static fn (): Document => new Document());
		$c->set(Registry::class, static fn (): Registry => new Registry());
		$c->set(Routes::class, static fn (): Routes => new Routes());
		$c->set(Idempotency::class, static fn (Container $c): Idempotency => new Idempotency($c->get(Defaults::class)));
		$c->set(Batch::class, static fn (Container $c): Batch => new Batch($c->get(Routes::class), $c->get(Defaults::class)));
		$c->set(Jobs::class, static fn (Container $c): Jobs => new Jobs((float) $c->get(Defaults::class)->get('api.job_step_seconds')));
		$c->set(Pipeline::class, static fn (Container $c): Pipeline => new Pipeline($c));
		(new CoreModule())->register($c);
		$loaded = [];
		foreach (self::MODULES as $class) {
			if (class_exists($class)) {
				$m = new $class();
				self::assertInstanceOf(ModuleInterface::class, $m);
				$m->register($c);
				$loaded[] = $m;
			}
		}
		foreach ($loaded as $m) {
			$m->boot($c);
		}
		self::assertTrue($c->has(ResolverInterface::class) && $c->has(ResourceStoreInterface::class));
		$doc = $c->get(Document::class);
		foreach (['settings', 'tokens', 'variables', 'expiry', 'uses'] as $section) {
			self::assertTrue($doc->hasSection($section), $section);
		}
		$schemas = $c->get(SchemaRegistry::class);
		$errors = $schemas->validate('variables-map', ['price' => ['type' => 'number', 'value' => 1]]);
		self::assertSame([], $errors);
		$tokens = $schemas->validate('tokens-map', ['color' => ['primary' => '#06f'], 'space' => '8px', 'off' => ['$off' => true]]);
		self::assertSame([], $tokens);
		$full = $schemas->get(Document::SCHEMA_NAME);
		self::assertArrayHasKey('uses', $full['properties']);
		self::assertSame([], $schemas->validate('uses', ['resources' => ['res_01000000000000000000000001' => ['revision' => 2]]]));
	}
}
