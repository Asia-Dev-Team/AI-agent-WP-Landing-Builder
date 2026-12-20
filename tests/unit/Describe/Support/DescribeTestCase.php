<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe\Support;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Основа тестов самоописания: контейнер, как у Plugin::boot() (ядро + CoreModule), модули по списку,
 * регистрация контроллеров (как на rest_api_init); dispatch() вызывает
 * обработчик маршрута из реестра Api\Routes (права не проверяются — их проверяет ядро, тесты здесь — о выдаче).
 * Не зависит от общих заготовок тестов ядра (tests/unit/Api, tests/unit/Core): их переписывает ПМ.
 */
abstract class DescribeTestCase extends TestCase
{
	/** Модули плагина в порядке загрузки — Plugin::MODULES без ядра (CoreModule регистрирует coreContainer()). */
	public static function allModules(): array
	{
		$list = (new \ReflectionClassConstant(\AsiaDevTeam\LandingBuilder\Core\Plugin::class, 'MODULES'))->getValue();
		return array_values(array_filter($list, static fn (string $m): bool => $m !== CoreModule::class));
	}

	protected Container $c;

	/** @var array<string, mixed> */
	private array $errorsCatalog = [];

	/** @var list<string> */
	protected array $loaded = [];

	protected function setUp(): void
	{
		parent::setUp();
		trl_tests_reset_wp_state();
		$this->errorsCatalog = (new \ReflectionProperty(Errors::class, 'catalog'))->getValue();
		$this->c = self::coreContainer();
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(Errors::class, 'catalog'))->setValue(null, $this->errorsCatalog);
		trl_tests_reset_wp_state();
		parent::tearDown();
	}

	/** Сервисы ядра, как в Plugin::boot(), и регистрация CoreModule. */
	public static function coreContainer(): Container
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
		return $c;
	}

	/**
	 * register() и boot() модулей (отсутствующие классы пропускаются).
	 *
	 * @param list<string> $classes
	 */
	protected function loadModules(array $classes): void
	{
		$modules = [];
		foreach ($classes as $class) {
			if (class_exists($class)) {
				$m = new $class();
				self::assertInstanceOf(ModuleInterface::class, $m);
				$m->register($this->c);
				$modules[] = $m;
				$this->loaded[] = $m->id();
			}
		}
		foreach ($modules as $m) {
			$m->boot($this->c);
		}
	}

	/** Как Plugin::restInit(): контроллеры регистрируют маршруты в Api\Routes. */
	protected function registerControllers(): void
	{
		foreach ($this->c->get(Registry::class)->all(Registry::CONTROLLERS) as $controller) {
			$controller->register();
		}
	}

	/** Запрос к маршруту модуля через реестр маршрутов (обработчик, обёрнутый Controller::wrap). */
	protected function dispatch(string $method, string $path, array $query = []): \WP_REST_Response
	{
		$match = $this->c->get(Routes::class)->match($method, $path);
		self::assertNotNull($match, "route {$method} {$path}");
		[$route, $params] = $match;
		$r = new \WP_REST_Request($method, '/' . Controller::NS . $path);
		$r->set_url_params($params);
		$r->set_query_params($query);
		$result = ($route['callback'])($r);
		return $result instanceof \WP_Error ? rest_convert_error_to_response($result) : rest_ensure_response($result);
	}

	/** Данные ответа как их получит клиент (JSON туда и обратно, объекты — массивы). */
	protected static function json(mixed $data): mixed
	{
		return json_decode((string) json_encode($data, JSON_THROW_ON_ERROR), true, 4096, JSON_THROW_ON_ERROR);
	}
}
