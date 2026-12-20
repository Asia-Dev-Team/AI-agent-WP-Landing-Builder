<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media\Fixture;

use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Media\Derivatives;
use AsiaDevTeam\LandingBuilder\Media\ImageRenderer;
use AsiaDevTeam\LandingBuilder\Media\MediaModule;
use AsiaDevTeam\LandingBuilder\Media\MediaService;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Основа тестов модуля медиа: заглушки WordPress в исходном состоянии, $wpdb без SQL (транзакции ядра и
 * журнал), медиатека в памяти с временной папкой uploads, хранилище модуля в памяти, движок производных
 * без обработки картинок, коды ошибок модуля в каталоге (восстанавливается после теста).
 */
abstract class MediaTestCase extends TestCase
{
    protected MediaWpdb $db;

    private mixed $previousWpdb = null;

    private array $catalog = [];

    private string|false $previousErrorLog = false;

    private string $errorLogFile = '';

    protected FakeLibrary $lib;

    protected MemoryMetaStore $store;

    protected FakeEngine $engine;

    protected Defaults $defaults;

    protected SchemaRegistry $schemas;

    /** @var array<string, mixed> переопределения настроек модуля */
    protected array $overrides = [];

    /** @var int вызовы «создать операцию media.derivatives» */
    protected int $jobEnsured = 0;

    protected function setUp(): void
    {
        parent::setUp();
        trl_tests_reset_wp_state();
        $this->previousWpdb = $GLOBALS['wpdb'] ?? null;
        $this->db = new MediaWpdb();
        $GLOBALS['wpdb'] = $this->db;
        self::resetStatics();
        $this->catalog = (new \ReflectionProperty(Errors::class, 'catalog'))->getValue();
        $this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'trl-media-errlog-');
        $this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
        $this->lib = new FakeLibrary();
        $this->store = new MemoryMetaStore();
        $this->engine = new FakeEngine();
        $this->schemas = new SchemaRegistry();
        $this->defaults = new Defaults($this->schemas);
        $module = new MediaModule();
        $define = new \ReflectionMethod($module, 'defaults');
        $define->invoke($module, $this->defaults);
        (new \ReflectionMethod($module, 'errors'))->invoke($module);
        (new \ReflectionMethod($module, 'schemas'))->invoke($module, $this->schemas);
        $this->overrides = [];
        $this->jobEnsured = 0;
    }

    protected function tearDown(): void
    {
        $this->lib->cleanup();
        (new \ReflectionProperty(Errors::class, 'catalog'))->setValue(null, $this->catalog);
        self::resetStatics();
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        if (is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }
        $GLOBALS['wpdb'] = $this->previousWpdb;
        trl_tests_reset_wp_state();
        parent::tearDown();
    }

    /** Что модуль записал через error_log(). */
    protected function errorLog(): string
    {
        clearstatcache(true, $this->errorLogFile);
        return is_file($this->errorLogFile) ? (string) file_get_contents($this->errorLogFile) : '';
    }

    private static function resetStatics(): void
    {
        foreach (['frames' => [], 'broken' => false, 'connection' => null] as $prop => $value) {
            if (property_exists(Tx::class, $prop)) {
                (new \ReflectionProperty(Tx::class, $prop))->setValue(null, $value);
            }
        }
        if (property_exists(Audit::class, 'requestId')) {
            (new \ReflectionProperty(Audit::class, 'requestId'))->setValue(null, null);
        }
    }

    protected function settings(): array
    {
        return array_replace(MediaModule::settings($this->defaults), $this->overrides);
    }

    protected function derivatives(?array $engines = null): Derivatives
    {
        return new Derivatives($this->lib, $this->store, $engines ?? [$this->engine], fn (): array => $this->settings(), function (): void {
            $this->jobEnsured++;
        });
    }

    protected function service(?Derivatives $d = null): MediaService
    {
        $d ??= $this->derivatives();
        return new MediaService($this->lib, $this->store, $d, new ImageRenderer($d, fn (): array => $this->settings()), fn (): array => $this->settings());
    }
}
