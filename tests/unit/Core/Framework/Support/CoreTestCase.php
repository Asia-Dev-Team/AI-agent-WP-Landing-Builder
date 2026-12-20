<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Api\Idempotency;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Основа тестов ядра: чистое состояние WordPress-заглушек, своя база в памяти (TrlCoreTestDb) в $wpdb,
 * сброс статического состояния ядра (Tx, Audit, каталог Errors), error_log — во временный файл
 * (ядро пишет туда сбои; в выводе теста их быть не должно), контейнер как у Plugin::boot() + CoreModule.
 */
abstract class CoreTestCase extends TestCase
{
    protected \TrlCoreTestDb $db;

    private mixed $previousWpdb = null;

    private bool $hadWpdb = false;

    private string|false $previousErrorLog = false;

    private string $errorLogFile = '';

    /** @var array<string, mixed>|null каталог ошибок до теста; null — setUp() не дошёл до его сохранения */
    private ?array $errorsCatalog = null;

    protected function setUp(): void
    {
        parent::setUp();
        trl_tests_reset_wp_state();
        $this->hadWpdb = array_key_exists('wpdb', $GLOBALS);
        $this->previousWpdb = $GLOBALS['wpdb'] ?? null;
        $this->db = new \TrlCoreTestDb();
        $GLOBALS['wpdb'] = $this->db;
        self::resetTx();
        self::setStatic(Audit::class, 'requestId', null);
        $this->errorsCatalog = self::getStatic(Errors::class, 'catalog');
        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'trl-core-errlog-');
        $this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        if ($this->errorsCatalog !== null) {
            // setUp() упал раньше — не затирать каталог пустым (иначе все следующие тесты получат 500)
            self::setStatic(Errors::class, 'catalog', $this->errorsCatalog);
            $this->errorsCatalog = null;
        }
        self::resetTx();
        self::setStatic(Audit::class, 'requestId', null);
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

    /** Что ядро записало через error_log() за тест. */
    protected function errorLog(): string
    {
        clearstatcache(true, $this->errorLogFile);
        return is_file($this->errorLogFile) ? (string) file_get_contents($this->errorLogFile) : '';
    }

    /** Контейнер с сервисами ядра, как в Plugin::boot(), и регистрацией CoreModule (значения по умолчанию, схемы). */
    protected function container(): Container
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

    protected static function resetTx(): void
    {
        self::setStatic(Tx::class, 'frames', []);
        self::setStatic(Tx::class, 'broken', false);
        self::setStatic(Tx::class, 'lostAtLock', false);
        // фильтры WordPress сбрасываются между тестами: Tx снова повесит свой фильтр "query"
        self::setStatic(Tx::class, 'guarded', false);
    }

    protected static function getStatic(string $class, string $property): mixed
    {
        return (new \ReflectionProperty($class, $property))->getValue();
    }

    protected static function setStatic(string $class, string $property, mixed $value): void
    {
        (new \ReflectionProperty($class, $property))->setValue(null, $value);
    }

    /** Новый REST-запрос с заголовками, параметрами запроса и телом. */
    protected static function request(string $method, string $route = '/ai-landing/v1/test', array $headers = [], array $query = [], ?string $body = null, array $urlParams = []): \WP_REST_Request
    {
        $r = new \WP_REST_Request($method, $route);
        foreach ($headers as $k => $v) {
            $r->set_header($k, $v);
        }
        $r->set_query_params($query);
        $r->set_url_params($urlParams);
        if ($body !== null) {
            $r->set_body($body);
        }
        return $r;
    }
}
