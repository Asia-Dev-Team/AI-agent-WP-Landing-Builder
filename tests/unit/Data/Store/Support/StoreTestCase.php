<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Data\DataModule;
use AsiaDevTeam\LandingBuilder\Data\LandingRepository;
use AsiaDevTeam\LandingBuilder\Data\LandingStore;
use AsiaDevTeam\LandingBuilder\Data\ProjectRepository;
use AsiaDevTeam\LandingBuilder\Data\ProjectStore;
use AsiaDevTeam\LandingBuilder\Data\TemplateRepository;
use AsiaDevTeam\LandingBuilder\Data\TemplateStore;
use AsiaDevTeam\LandingBuilder\Db\DbModule;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Основа тестов хранилища модуля data: контейнер как у Plugin::boot() + CoreModule + DbModule + DataModule,
 * $wpdb — DataTestDb (TrlCoreTestDb с точками сохранения для Tx), репозитории в памяти (строки — в таблицах
 * TrlCoreTestDb, откат транзакции их возвращает), разделы документа других модулей — упрощённые заглушки,
 * пользователь-агент с правом trl_manage. Статическое состояние ядра (Tx, Audit, каталог Errors) сбрасывается
 * по значениям по умолчанию свойств — без привязки к их именам; error_log — во временный файл.
 */
abstract class StoreTestCase extends TestCase
{
	protected Container $c;

	protected DataTestDb $db;

	protected ?FakeResourceStore $resources = null;

	private bool $controllers = false;

	private mixed $previousWpdb = null;

	private bool $hadWpdb = false;

	private string|false $previousErrorLog = false;

	private string $errorLogFile = '';

	/** @var array<string, mixed> */
	private array $errorsCatalog = [];

	protected function setUp(): void
	{
		parent::setUp();
		require_once __DIR__ . '/MemoryRepositories.php';
		trl_tests_reset_wp_state();
		$this->hadWpdb = array_key_exists('wpdb', $GLOBALS);
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		$this->db = new DataTestDb();
		$GLOBALS['wpdb'] = $this->db;
		self::resetStatics(Tx::class);
		self::resetStatics(Audit::class);
		$this->errorsCatalog = (new \ReflectionProperty(Errors::class, 'catalog'))->getValue();
		$this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'trl-data-errlog-');
		$this->previousErrorLog = ini_set('error_log', $this->errorLogFile);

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
		(new DbModule())->register($c);
		(new DataModule())->register($c);
		$this->c = $c;
		$this->otherSections($c->get(Document::class));
		$c->set(ProjectRepository::class, static fn (Container $c): ProjectRepository => new MemoryProjectRepository($c->get(Schema::class)));
		$c->set(LandingRepository::class, static fn (Container $c): LandingRepository => new MemoryLandingRepository($c->get(Schema::class)));
		$c->set(TemplateRepository::class, static fn (Container $c): TemplateRepository => new MemoryTemplateRepository($c->get(Schema::class)));
		trl_tests_set_user(new \WP_User(7, 'ai-agent', ['ai-agent'], []));
		$GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = true;
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(Errors::class, 'catalog'))->setValue(null, $this->errorsCatalog);
		self::resetStatics(Tx::class);
		self::resetStatics(Audit::class);
		ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
		if ($this->errorLogFile !== '' && is_file($this->errorLogFile)) {
			unlink($this->errorLogFile);
		}
		if ($this->hadWpdb) {
			$GLOBALS['wpdb'] = $this->previousWpdb;
		} else {
			unset($GLOBALS['wpdb']);
		}
		trl_tests_reset_wp_state();
		parent::tearDown();
	}

	/** Что код записал через error_log() за тест. */
	protected function errorLog(): string
	{
		clearstatcache(true, $this->errorLogFile);
		return is_file($this->errorLogFile) ? (string) file_get_contents($this->errorLogFile) : '';
	}

	/** Статические свойства класса — к значениям по умолчанию. */
	private static function resetStatics(string $class): void
	{
		$rc = new \ReflectionClass($class);
		foreach ($rc->getDefaultProperties() as $name => $default) {
			$p = $rc->getProperty($name);
			if ($p->isStatic()) {
				$p->setValue(null, $default);
			}
		}
	}

	protected function projects(): ProjectStore
	{
		return $this->c->get(ProjectStore::class);
	}

	protected function landings(): LandingStore
	{
		return $this->c->get(LandingStore::class);
	}

	protected function templates(): TemplateStore
	{
		return $this->c->get(TemplateStore::class);
	}

	/** Хранилище ресурсов (как модуль data/resolve) — для проверок изоляции проектов. */
	protected function withResources(?FakeResourceStore $store = null): FakeResourceStore
	{
		$this->resources = $store ?? new FakeResourceStore();
		$store = $this->resources;
		$this->c->set(ResourceStoreInterface::class, static fn (): FakeResourceStore => $store);
		return $store;
	}

	protected function project(string $name = 'Project', array $extra = []): array
	{
		return $this->projects()->create(['name' => $name] + $extra);
	}

	protected function landing(string $projectId, array $document = [], array $extra = []): array
	{
		return $this->landings()->create(['project_id' => $projectId, 'name' => $extra['name'] ?? 'Landing', 'document' => $document] + $extra);
	}

	/** @return list<array<string, ?string>> записи журнала */
	protected function audit(?string $action = null): array
	{
		$rows = $this->db->tables['wp_trl_log'] ?? [];
		return array_values(array_filter($rows, static fn (array $r): bool => $action === null || $r['action'] === $action));
	}

	/** @return array<int, array> записи WordPress (заглушка) */
	protected function posts(): array
	{
		return $GLOBALS['trl_test_wp']['posts'] ?? [];
	}

	/** Выполнить и вернуть TrlException с ожидаемым кодом. */
	protected function trl(string $code, callable $fn): TrlException
	{
		try {
			$fn();
		} catch (TrlException $e) {
			self::assertSame($code, $e->errorCode, $e->getMessage() . ' ' . json_encode($e->errors));
			return $e;
		}
		self::fail("TrlException {$code} expected");
	}

	/** @return list<?string> пути элементов ошибки */
	protected static function paths(TrlException $e): array
	{
		return array_map(static fn (array $i): ?string => $i['path'], $e->errors);
	}

	/**
	 * Запрос к маршруту, как его выполнит REST-сервер: права, затем обработчик.
	 * $body — массив (JSON) или строка как есть.
	 */
	protected function dispatch(string $method, string $path, array $headers = [], array $query = [], array|string|null $body = null): \WP_REST_Response
	{
		if (!$this->controllers) {
			foreach ($this->c->get(Registry::class)->all(Registry::CONTROLLERS) as $controller) {
				$controller->register();
			}
			$this->controllers = true;
		}
		$match = $this->c->get(Routes::class)->match($method, $path);
		self::assertNotNull($match, "route {$method} {$path}");
		[$route, $params] = $match;
		$r = new \WP_REST_Request($method, '/' . Controller::NS . $path);
		$r->set_url_params($params);
		$r->set_query_params($query);
		foreach ($headers as $k => $v) {
			$r->set_header($k, $v);
		}
		if ($body !== null) {
			if (!isset($headers['Content-Type'])) {
				$r->set_header('Content-Type', 'application/json');
			}
			$r->set_body(is_string($body) ? $body : (string) json_encode($body));
		}
		$allowed = ($route['permission'])($r);
		if ($allowed !== true) {
			return rest_convert_error_to_response($allowed);
		}
		$result = ($route['callback'])($r);
		return $result instanceof \WP_Error ? rest_convert_error_to_response($result) : rest_ensure_response($result);
	}

	/** Тело ответа как JSON-массив (stdClass → массив), как его увидит агент. */
	protected static function json(\WP_REST_Response $r): mixed
	{
		return json_decode((string) json_encode($r->get_data()), true);
	}

	/** Полный документ лендинга для тестов: все разделы, медиа, подключения, события с получателями. */
	protected static function sampleDocument(): array
	{
		return [
			'meta' => ['lang' => 'en', 'region' => 'TH', 'dir' => 'ltr', 'locale' => 'en_US'],
			'route' => ['path' => '/spring-sale/'],
			'tree' => ['root' => 'root', 'nodes' => [
				'root' => ['type' => 'section', 'tag' => 'main', 'children' => ['hero-title', 'hero-img']],
				'hero-title' => ['type' => 'heading', 'parent' => 'root', 'content' => ['text' => 'Bike rental'], 'style' => ['base' => ['color' => '#111']], 'classes' => ['big'], 'actions' => ['act_call'], 'events' => ['evt_cta'], 'children' => []],
				'hero-img' => ['type' => 'image', 'parent' => 'root', 'content' => ['image' => ['attachment' => 55, 'alt' => 'Car']], 'children' => []],
			]],
			'styles' => ['custom_css' => '.x{color:red}'],
			'tokens' => ['primary' => '#f00'],
			'variables' => ['price' => ['type' => 'number', 'value' => 3900]],
			'seo' => ['title' => 'Bike rental', 'canonical' => 'https://site.example/spring-sale/', 'og' => ['image' => ['attachment' => 56]]],
			'jsonld' => ['mode' => 'manual', 'graph' => [['@type' => 'Service']]],
			'actions' => ['act_call' => ['type' => 'tel', 'value' => '+1 555 0100']],
			'events' => ['evt_cta' => ['name' => 'cta', 'recipients' => [['connection' => 'ym1', 'event_name' => 'cta'], ['connection' => 'ga1', 'event_name' => 'cta_click']]]],
			'integrations' => ['inherit' => false, 'connections' => [['id' => 'ym1', 'provider' => 'metrika', 'public_id' => '123'], ['id' => 'ga1', 'provider' => 'ga4', 'public_id' => 'G-1']]],
			'links' => ['related' => ['lnd_01jf0000000000000000000000']],
			'indexing' => ['index' => true, 'follow' => true],
		];
	}

	/**
	 * Разделы документа, которые объявят другие модули, — упрощённые схемы; уже объявленные (часть resolve модуля
	 * data: settings, tokens, variables, expiry, uses) остаются как есть. Для settings объявляются ключи
	 * test.a, test.b, test.c (целые, все уровни), если есть реестр наследуемых параметров.
	 */
	private function otherSections(Document $d): void
	{
		$registry = 'AsiaDevTeam\\LandingBuilder\\Data\\Resolve\\InheritableRegistry';
		if ($this->c->has($registry)) {
			foreach (['test.a', 'test.b', 'test.c'] as $key) {
				$this->c->get($registry)->declare($key, 0, ['type' => 'integer'], 'Test setting.', 'test');
			}
		}
		$open = ['type' => 'object'];
		$sections = [
			'route' => [['type' => 'object', 'additionalProperties' => false, 'properties' => ['path' => ['type' => 'string', 'pattern' => '^/']]], []],
			'settings' => [$open, []],
			'tokens' => [$open, []],
			'variables' => [$open, []],
			'tree' => [[
				'type' => 'object',
				'required' => ['root', 'nodes'],
				'properties' => [
					'root' => ['type' => 'string'],
					'nodes' => ['type' => 'object', 'additionalProperties' => [
						'type' => 'object',
						'required' => ['type'],
						'properties' => [
							'type' => ['type' => 'string'],
							'children' => ['type' => 'array'],
							'content' => ['type' => 'object'],
							'style' => ['type' => 'object'],
							'library' => ['type' => 'object'],
						],
					]],
				],
			], ['root' => 'root', 'nodes' => ['root' => ['type' => 'section', 'children' => []]]]],
			'styles' => [$open, []],
			'seo' => [['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'canonical' => ['type' => ['string', 'null']], 'og' => ['type' => 'object']]], []],
			'jsonld' => [$open, ['mode' => 'auto']],
			'actions' => [$open, []],
			'integrations' => [['type' => 'object', 'properties' => ['inherit' => ['type' => 'boolean'], 'connections' => ['type' => 'array']]], ['inherit' => true, 'connections' => []]],
			'events' => [$open, []],
			'links' => [$open, []],
			'indexing' => [$open, ['index' => true]],
			'expiry' => [$open, []],
			'uses' => [['type' => 'object', 'properties' => ['resources' => ['type' => 'object']]], ['resources' => []]],
		];
		foreach ($sections as $name => [$schema, $default]) {
			if (!$d->hasSection($name)) {
				$d->section($name, $schema, $default, 'test', ucfirst($name) . '.');
			}
		}
	}
}
