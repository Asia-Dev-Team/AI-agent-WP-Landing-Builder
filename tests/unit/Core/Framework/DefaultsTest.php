<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Значения по умолчанию конструктора: объявление (ключ, чужой модуль), чтение с переопределением, locked,
 * встроенные значения окружения (константа TRL_DEFAULTS из wp-config), описание для API (default_source),
 * применение PATCH /defaults (схема, неизвестный ключ, locked, null — сброс, dry_run — ответ настоящего PATCH со
 * следующей ревизией, ревизия под именованной блокировкой MySQL GET_LOCK: занята или ошибка — trl_busy, устаревшая
 * ревизия — trl_revision_conflict; не внутри транзакции; lastApplied() — что найдено под блокировкой).
 */
#[CoversClass(Defaults::class)]
final class DefaultsTest extends CoreTestCase
{
    private function defaults(): Defaults
    {
        $d = new Defaults(new SchemaRegistry());
        $d->define('routing.trailing_slash', true, ['type' => 'boolean'], 'Trailing slash.', 'routing');
        $d->define('api.per_page_default', 20, ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'Page size.', 'core');
        $d->define('api.per_page_max', 100, ['type' => 'integer'], 'Max page size.', 'core', true);
        $d->define('seo.og', ['enabled' => true, 'site_name' => 'TR'], [
            'type' => 'object',
            'properties' => ['enabled' => ['type' => 'boolean'], 'site_name' => ['type' => 'string', 'maxLength' => 10]],
            'additionalProperties' => false,
        ], 'Open Graph.', 'seo');
        return $d;
    }

    /** @return iterable<string, array{string}> */
    public static function badKeys(): iterable
    {
        foreach (['nodot', 'Upper.case', 'a.B', '.a', 'a.', 'a..b', '1a.b', 'a.1b', 'a.b-c', 'a b.c', ''] as $k) {
            yield "«{$k}»" => [$k];
        }
    }

    #[DataProvider('badKeys')]
    public function testDefineRejectsBadKey(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Defaults(new SchemaRegistry()))->define($key, 1, [], 'x', 'm');
    }

    public function testDefineAcceptsDottedKeys(): void
    {
        $d = new Defaults(new SchemaRegistry());
        foreach (['a.b', 'routing.trailing_slash', 'a.b.c', 'a1.b_2'] as $k) {
            $d->define($k, 1, [], 'x', 'm');
            self::assertTrue($d->has($k), $k);
        }
        self::assertFalse($d->has('a.c'));
    }

    public function testGetUnknownKeyIsLogicError(): void
    {
        $this->expectException(\LogicException::class);
        $this->defaults()->get('nope.nope');
    }

    public function testGetReturnsBuiltInOrStoredOverrideButNeverForLocked(): void
    {
        self::assertSame(20, $this->defaults()->get('api.per_page_default'));
        update_option(Defaults::OPTION, ['api.per_page_default' => 50, 'api.per_page_max' => 1000]);
        $d = $this->defaults();
        self::assertSame(50, $d->get('api.per_page_default'));
        self::assertSame(100, $d->get('api.per_page_max'), 'locked — переопределение в опции не действует');
        self::assertSame(
            ['api.per_page_default' => 50, 'api.per_page_max' => 100, 'routing.trailing_slash' => true, 'seo.og' => ['enabled' => true, 'site_name' => 'TR']],
            $d->values(),
            'values() — по ключам'
        );
    }

    public function testBrokenOptionIsIgnored(): void
    {
        update_option(Defaults::OPTION, 'garbage');
        self::assertSame(20, $this->defaults()->get('api.per_page_default'));
    }

    public function testDescribe(): void
    {
        update_option(Defaults::OPTION, ['api.per_page_default' => 50, 'api.per_page_max' => 1]);
        update_option(Defaults::REVISION_OPTION, 4);
        $desc = $this->defaults()->describe();
        self::assertSame(4, $desc['revision']);
        self::assertSame(['api.per_page_default', 'api.per_page_max', 'routing.trailing_slash', 'seo.og'], array_keys($desc['items']));
        self::assertSame([
            'value' => 50, 'default' => 20, 'default_source' => 'plugin', 'overridden' => true, 'locked' => false, 'module' => 'core',
            'description' => 'Page size.', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
        ], $desc['items']['api.per_page_default']);
        self::assertSame(100, $desc['items']['api.per_page_max']['value']);
        self::assertFalse($desc['items']['api.per_page_max']['overridden']);
        self::assertTrue($desc['items']['api.per_page_max']['locked']);
        self::assertFalse($desc['items']['routing.trailing_slash']['overridden']);
    }

    public function testApplySavesOverridesAndBumpsRevision(): void
    {
        $d = $this->defaults();
        self::assertSame(0, $d->revision());
        $res = $d->apply(['api.per_page_default' => 40, 'routing.trailing_slash' => false]);
        self::assertSame(1, $res['revision']);
        self::assertSame(40, $res['items']['api.per_page_default']['value']);
        self::assertTrue($res['items']['api.per_page_default']['overridden']);
        self::assertFalse($res['items']['routing.trailing_slash']['value']);
        self::assertSame(['api.per_page_default' => 40, 'routing.trailing_slash' => false], get_option(Defaults::OPTION), 'опция — по ключам');
        self::assertSame(1, get_option(Defaults::REVISION_OPTION));
        self::assertSame(40, $d->get('api.per_page_default'), 'тот же объект видит новое значение');
        self::assertSame(40, $this->defaults()->get('api.per_page_default'), 'новый объект читает опцию');

        $d->apply(['seo.og' => ['enabled' => false, 'site_name' => 'X']]);
        self::assertSame(2, $d->revision());
        self::assertSame(40, $d->get('api.per_page_default'), 'прежние переопределения сохраняются');
    }

    public function testApplyNullResetsToBuiltIn(): void
    {
        $d = $this->defaults();
        $d->apply(['api.per_page_default' => 40]);
        $res = $d->apply(['api.per_page_default' => null]);
        self::assertSame(20, $res['items']['api.per_page_default']['value']);
        self::assertFalse($res['items']['api.per_page_default']['overridden']);
        self::assertSame([], get_option(Defaults::OPTION));
        self::assertSame(2, $d->revision());
    }

    public function testApplyUnknownKey(): void
    {
        $e = $this->applyError($this->defaults(), ['nope.x' => 1, 'a/b~c' => 2]);
        self::assertSame('trl_validation_failed', $e->errorCode);
        self::assertSame(422, $e->status());
        self::assertCount(2, $e->errors);
        self::assertSame('/nope.x', $e->errors[0]['path']);
        self::assertSame('unknown_key', $e->errors[0]['reason']);
        self::assertSame(['routing.trailing_slash', 'api.per_page_default', 'api.per_page_max', 'seo.og'], $e->errors[0]['allowed']);
        self::assertSame('/a~1b~0c', $e->errors[1]['path'], 'ключ экранирован как JSON Pointer');
    }

    public function testApplyLockedKeyEvenWithNull(): void
    {
        $e = $this->applyError($this->defaults(), ['api.per_page_max' => 500, 'routing.trailing_slash' => false]);
        self::assertCount(1, $e->errors);
        self::assertSame('trl_locked_default', $e->errors[0]['code']);
        self::assertSame('/api.per_page_max', $e->errors[0]['path']);
        self::assertSame([], get_option(Defaults::OPTION, []), 'всё или ничего: trailing_slash тоже не сохранён');

        $e = $this->applyError($this->defaults(), ['api.per_page_max' => null]);
        self::assertSame('trl_locked_default', $e->errors[0]['code']);
    }

    public function testApplyValidatesAgainstSchema(): void
    {
        $d = $this->defaults();
        $e = $this->applyError($d, [
            'api.per_page_default' => 0,
            'routing.trailing_slash' => 'yes',
            'seo.og' => ['enabled' => true, 'site_name' => 'Far too long', 'extra' => 1],
        ]);
        $byPath = [];
        foreach ($e->errors as $item) {
            self::assertSame('trl_validation_failed', $item['code']);
            $byPath[$item['path']] = $item['reason'];
        }
        self::assertSame('minimum', $byPath['/api.per_page_default'] ?? null);
        self::assertSame('type', $byPath['/routing.trailing_slash'] ?? null);
        self::assertSame('maxLength', $byPath['/seo.og/site_name'] ?? null, 'путь внутри значения — дописан к ключу');
        self::assertSame('additionalProperties', $byPath['/seo.og/extra'] ?? null);
        self::assertSame(0, $d->revision(), 'ничего не сохранено');
        self::assertFalse(get_option(Defaults::OPTION));
        self::assertSame(20, $d->get('api.per_page_default'), 'кэш объекта не испорчен');
    }

    public function testDryRunValidatesButSavesNothing(): void
    {
        $d = $this->defaults();
        $res = $d->apply(['api.per_page_default' => 40], true);
        self::assertSame(1, $res['revision'], 'ответ — как у настоящего PATCH: следующая ревизия');
        self::assertFalse(get_option(Defaults::OPTION));
        self::assertFalse(get_option(Defaults::REVISION_OPTION));
        self::assertSame(20, $d->get('api.per_page_default'));

        $e = $this->applyError($d, ['api.per_page_default' => 0], true);
        self::assertSame('minimum', $e->errors[0]['reason'], 'dry_run проверяет так же');
    }

    /** Правила API: «?dry_run=1 — проверка без сохранения, ответ как при успехе (вычисленный результат)». */
    public function testDryRunAnswersWithComputedResult(): void
    {
        $d = $this->defaults();
        $res = $d->apply(['api.per_page_default' => 40, 'routing.trailing_slash' => false], true);
        self::assertSame(40, $res['items']['api.per_page_default']['value']);
        self::assertTrue($res['items']['api.per_page_default']['overridden']);
        self::assertFalse($res['items']['routing.trailing_slash']['value']);
        self::assertTrue($res['items']['routing.trailing_slash']['overridden']);
        self::assertFalse($res['items']['seo.og']['overridden'], 'нетронутые ключи — как были');
        self::assertSame(1, $res['revision'], 'ревизия, которую дал бы настоящий PATCH');

        self::assertSame(20, $d->get('api.per_page_default'), 'после dry_run объект снова видит сохранённые значения');
        self::assertTrue($d->get('routing.trailing_slash'));
        self::assertFalse($d->describe()['items']['api.per_page_default']['overridden']);
        self::assertFalse(get_option(Defaults::OPTION));
    }

    public function testDryRunResetShowsBuiltInValueAndKeepsStoredOverride(): void
    {
        $d = $this->defaults();
        $d->apply(['api.per_page_default' => 40, 'seo.og' => ['enabled' => false, 'site_name' => 'X']]);
        $res = $d->apply(['api.per_page_default' => null], true);
        self::assertSame(20, $res['items']['api.per_page_default']['value'], 'null в dry_run — показать встроенное значение');
        self::assertFalse($res['items']['api.per_page_default']['overridden']);
        self::assertSame(['enabled' => false, 'site_name' => 'X'], $res['items']['seo.og']['value'], 'прочие переопределения в ответе сохранены');
        self::assertSame(2, $res['revision']);

        self::assertSame(40, $d->get('api.per_page_default'), 'сохранённое переопределение не сброшено');
        self::assertSame(['api.per_page_default' => 40, 'seo.og' => ['enabled' => false, 'site_name' => 'X']], get_option(Defaults::OPTION));
        self::assertSame(1, $d->revision());
    }

    public function testDryRunAnswerEqualsRealApply(): void
    {
        $changes = ['api.per_page_default' => 33, 'seo.og' => ['enabled' => true, 'site_name' => 'Y']];
        $dry = $this->defaults()->apply($changes, true);
        $real = $this->defaults()->apply($changes);
        self::assertSame($real, $dry, 'включая ревизию');
    }

    public function testDryRunChecksRevisionAndMergesWithFreshStoredOverrides(): void
    {
        $d = $this->defaults();
        $d->get('api.per_page_default'); // объект запомнил переопределения (пустые)
        update_option(Defaults::OPTION, ['routing.trailing_slash' => false]); // другой запрос записал
        update_option(Defaults::REVISION_OPTION, 4);
        $e = $this->applyError($d, ['api.per_page_default' => 40], true, 3);
        self::assertSame(['trl_revision_conflict', 4], [$e->errorCode, $e->extra['current_revision']], 'dry_run проверяет If-Match так же');

        $res = $d->apply(['api.per_page_default' => 40], true, 4);
        self::assertSame(5, $res['revision']);
        self::assertFalse($res['items']['routing.trailing_slash']['value'], 'ответ — поверх свежей опции из базы, а не кэша объекта');
        self::assertSame(['routing.trailing_slash' => false], get_option(Defaults::OPTION), 'ничего не записано');
        self::assertSame(4, get_option(Defaults::REVISION_OPTION));
        self::assertSame([], $this->db->queries, 'без блокировки');
    }

    public function testDryRunOnFreshObjectDoesNotPoisonLaterReads(): void
    {
        update_option(Defaults::OPTION, ['api.per_page_default' => 50]);
        $d = $this->defaults();
        $d->apply(['api.per_page_default' => 70], true);
        self::assertSame(50, $d->get('api.per_page_default'), 'кэш переопределений после dry_run — сохранённые, а не применённые');
        self::assertSame(['api.per_page_default' => 50], get_option(Defaults::OPTION));
    }


    // ---------------------------------------------------------------- define(): владелец ключа

    public function testDefineOfKeyOwnedByAnotherModuleIsLogicError(): void
    {
        $d = $this->defaults();
        try {
            $d->define('routing.trailing_slash', false, ['type' => 'boolean'], 'Hijack.', 'seo');
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertStringContainsString('routing.trailing_slash', $e->getMessage());
            self::assertStringContainsString('routing', $e->getMessage());
        }
        self::assertTrue($d->get('routing.trailing_slash'), 'чужое объявление не применилось');
        self::assertSame('routing', $d->describe()['items']['routing.trailing_slash']['module']);

        $d->define('routing.trailing_slash', false, ['type' => 'boolean'], 'Redefined.', 'routing');
        self::assertFalse($d->get('routing.trailing_slash'), 'тот же модуль может переобъявить своё значение');
        self::assertSame('Redefined.', $d->describe()['items']['routing.trailing_slash']['description']);
    }

    // ---------------------------------------------------------------- TRL_DEFAULTS (wp-config)

    /**
     * Константа процесса: тесты — в отдельном процессе, ключи tdef.* — только этих тестов.
     * Значения: tdef.plain — переопределено, tdef.locked — locked, переопределено, tdef.bad — не по схеме.
     */
    private function envDefaults(): Defaults
    {
        if (!defined('TRL_DEFAULTS')) {
            define('TRL_DEFAULTS', ['tdef.plain' => 7, 'tdef.locked' => 'https://env.test/', 'tdef.bad' => 'not-an-integer', 'tdef.list' => ['a', 'b']]);
        }
        $d = new Defaults(new SchemaRegistry());
        $d->define('tdef.plain', 5, ['type' => 'integer', 'minimum' => 1], 'Plain.', 'test');
        $d->define('tdef.locked', 'https://prod.test/', ['type' => 'string'], 'Locked.', 'test', true);
        $d->define('tdef.bad', 3, ['type' => 'integer'], 'Bad env value.', 'test');
        $d->define('tdef.list', [], ['type' => 'array', 'items' => ['type' => 'string']], 'List.', 'test');
        $d->define('tdef.untouched', 'u', ['type' => 'string'], 'Not in TRL_DEFAULTS.', 'test');
        return $d;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWpConfigReplacesBuiltInValueAlsoOfLockedKey(): void
    {
        $d = $this->envDefaults();
        self::assertSame(7, $d->get('tdef.plain'));
        self::assertSame('https://env.test/', $d->get('tdef.locked'), 'locked-значение окружения (cache.purge_base у разных сайтов) — тоже');
        self::assertSame(['a', 'b'], $d->get('tdef.list'));
        self::assertSame('u', $d->get('tdef.untouched'));

        $items = $d->describe()['items'];
        self::assertSame([7, 7, 'wp-config', false], [$items['tdef.plain']['value'], $items['tdef.plain']['default'], $items['tdef.plain']['default_source'], $items['tdef.plain']['overridden']]);
        self::assertSame(['https://env.test/', 'wp-config', true], [$items['tdef.locked']['default'], $items['tdef.locked']['default_source'], $items['tdef.locked']['locked']]);
        self::assertSame(['u', 'plugin'], [$items['tdef.untouched']['default'], $items['tdef.untouched']['default_source']]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testStoredOverrideStillWinsOverWpConfigExceptForLocked(): void
    {
        update_option(Defaults::OPTION, ['tdef.plain' => 9, 'tdef.locked' => 'https://evil.test/']);
        $d = $this->envDefaults();
        self::assertSame(9, $d->get('tdef.plain'), 'PATCH /defaults — над встроенным значением окружения');
        self::assertSame('https://env.test/', $d->get('tdef.locked'), 'locked не переопределяется опцией');
        $items = $d->describe()['items'];
        self::assertSame([9, 7, 'wp-config', true], [$items['tdef.plain']['value'], $items['tdef.plain']['default'], $items['tdef.plain']['default_source'], $items['tdef.plain']['overridden']]);

        $res = $d->apply(['tdef.plain' => null]);
        self::assertSame(7, $res['items']['tdef.plain']['value'], 'сброс — к значению из wp-config, а не к значению плагина');
        self::assertSame(7, $d->get('tdef.plain'));
        $e = $this->applyError($d, ['tdef.locked' => 'x']);
        self::assertSame('trl_locked_default', $e->errors[0]['code']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWpConfigValueNotMatchingSchemaIsIgnoredAndLoggedOnce(): void
    {
        $d = $this->envDefaults();
        self::assertSame(3, $d->get('tdef.bad'), 'не по схеме — значение плагина');
        self::assertSame(3, $d->get('tdef.bad'));
        $d->describe();
        self::assertSame('plugin', $d->describe()['items']['tdef.bad']['default_source']);
        $log = $this->errorLog();
        self::assertStringContainsString("TRL_DEFAULTS['tdef.bad'] does not match its schema; the plugin's value is used", $log);
        self::assertSame(1, substr_count($log, "TRL_DEFAULTS['tdef.bad']"), 'проверяется один раз за запрос');
        self::assertStringNotContainsString('tdef.plain', $log);

        $d->define('tdef.bad', 4, ['type' => 'string'], 'Now a string.', 'test');
        self::assertSame('not-an-integer', $d->get('tdef.bad'), 'переобъявление сбрасывает проверку: новая схема принимает значение');
    }

    // ---------------------------------------------------------------- apply(): именованная блокировка и ревизия

    private static function lockName(): string
    {
        return 'trl_defaults_' . substr(md5('|wp_'), 0, 16);
    }

    public function testApplyWritesUnderNamedLock(): void
    {
        $d = $this->defaults();
        $this->db->before('/GET_LOCK/', static function (): void {
            self::assertFalse(get_option(Defaults::REVISION_OPTION), 'блокировка берётся до записи');
        }, 1);
        $this->db->before('/RELEASE_LOCK/', static function (): void {
            self::assertSame(1, get_option(Defaults::REVISION_OPTION), 'и снимается после неё');
            self::assertSame(['api.per_page_default' => 40], get_option(Defaults::OPTION));
        }, 1);
        $d->apply(['api.per_page_default' => 40]);
        self::assertSame([
            "SELECT GET_LOCK('" . self::lockName() . "', 5)",
            "SELECT RELEASE_LOCK('" . self::lockName() . "')",
        ], $this->db->queries, 'имя — по базе и префиксу таблиц, ожидание 5 с');
        self::assertSame([], $this->db->locks, 'блокировка отпущена');
    }

    public function testApplyReadsRevisionPastObjectCache(): void
    {
        $d = $this->defaults();
        wp_cache_set(Defaults::REVISION_OPTION, 5, 'options');
        wp_cache_set(Defaults::OPTION, ['stale' => 1], 'options');
        wp_cache_set('notoptions', [Defaults::REVISION_OPTION => true, 'other' => true], 'options');
        $d->apply(['api.per_page_default' => 40]);
        self::assertFalse(wp_cache_get(Defaults::REVISION_OPTION, 'options'), 'кэш опций сброшен перед чтением');
        self::assertFalse(wp_cache_get(Defaults::OPTION, 'options'));
        self::assertSame(['other' => true], wp_cache_get('notoptions', 'options'), 'и запись «опции нет» убрана');
    }

    public function testLockHeldByAnotherRequestIsBusy(): void
    {
        $this->db->locksHeldElsewhere = [self::lockName()];
        $d = $this->defaults();
        try {
            $d->apply(['api.per_page_default' => 40]);
            self::fail('TrlException expected');
        } catch (TrlException $e) {
            self::assertSame('trl_busy', $e->errorCode);
            self::assertSame(503, $e->status());
            self::assertTrue($e->toWpError()->get_error_data()['errors'][0]['retryable']);
        }
        self::assertFalse(get_option(Defaults::OPTION), 'ничего не записано');
        self::assertFalse(get_option(Defaults::REVISION_OPTION));
        self::assertSame([], $this->db->queriesMatching('/RELEASE_LOCK/'), 'чужую блокировку не отпускает');
        self::assertSame(20, $d->get('api.per_page_default'));
    }

    public function testLockErrorIsBusyButNoDatabaseProceedsWithoutLock(): void
    {
        $this->db->failOn('/GET_LOCK/', 'MySQL error');
        $e = $this->applyError($this->defaults(), ['api.per_page_default' => 40]);
        self::assertSame(['trl_busy', 503], [$e->errorCode, $e->status()], 'GET_LOCK вернул NULL — без блокировки не пишем');
        self::assertFalse(get_option(Defaults::REVISION_OPTION));
        self::assertSame([], $this->db->queriesMatching('/RELEASE_LOCK/'));

        unset($GLOBALS['wpdb']);
        $this->defaults()->apply(['api.per_page_default' => 41]);
        self::assertSame(1, get_option(Defaults::REVISION_OPTION), 'без $wpdb (юнит-тесты) — без блокировки, запись есть');
    }

    public function testStaleExpectedRevisionAtWriteTimeIsConflict(): void
    {
        $d = $this->defaults();
        update_option(Defaults::REVISION_OPTION, 3);
        $e = $this->applyError($d, ['api.per_page_default' => 40], false, 2);
        self::assertSame('trl_revision_conflict', $e->errorCode);
        self::assertSame(409, $e->status());
        self::assertSame(['current_revision' => 3], $e->extra);
        self::assertSame(['defaults', 'stale_revision', [3]], [$e->errors[0]['entity_id'], $e->errors[0]['reason'], $e->errors[0]['allowed']]);
        self::assertSame(3, $e->toWpError()->get_error_data()['current_revision']);
        self::assertFalse(get_option(Defaults::OPTION), 'ничего не записано');
        self::assertSame(3, get_option(Defaults::REVISION_OPTION));
        self::assertCount(1, $this->db->queriesMatching('/RELEASE_LOCK/'), 'блокировка отпущена и при конфликте');
        self::assertSame([], $this->db->locks);
    }

    public function testConcurrentPatchWithSameRevisionLosesUnderLock(): void
    {
        $d = $this->defaults();
        // другой запрос с тем же If-Match: 0 успел записать, пока этот ждал блокировку
        $this->db->before('/GET_LOCK/', static function (): void {
            update_option(Defaults::OPTION, ['routing.trailing_slash' => false]);
            update_option(Defaults::REVISION_OPTION, 1);
        }, 1);
        $e = $this->applyError($d, ['api.per_page_default' => 40], false, 0);
        self::assertSame('trl_revision_conflict', $e->errorCode);
        self::assertSame(1, $e->extra['current_revision']);
        self::assertSame(['routing.trailing_slash' => false], get_option(Defaults::OPTION), 'запись другого запроса не затёрта');

        $res = $d->apply(['api.per_page_default' => 40], false, 1);
        self::assertSame(2, $res['revision']);
        self::assertSame(['api.per_page_default' => 40, 'routing.trailing_slash' => false], get_option(Defaults::OPTION), 'слияние со свежей опцией из базы, а не с кэшем объекта');
        self::assertFalse($res['items']['routing.trailing_slash']['value']);
    }

    public function testDryRunAndInvalidChangesTakeNoLock(): void
    {
        $d = $this->defaults();
        $d->apply(['api.per_page_default' => 40], true, 0);
        $this->applyError($d, ['api.per_page_default' => 0]);
        $this->applyError($d, ['nope.x' => 1]);
        self::assertSame([], $this->db->queries, 'dry_run и ошибки проверки — без GET_LOCK');
    }

    public function testApplyInsideTransactionIsLogicError(): void
    {
        $d = $this->defaults();
        try {
            Tx::run(static fn () => $d->apply(['api.per_page_default' => 40]));
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertStringContainsString('must not run inside a database transaction', $e->getMessage());
        }
        self::assertFalse(get_option(Defaults::OPTION), 'опции (кэш Redis) не тронуты');
        self::assertSame([], $this->db->queriesMatching('/GET_LOCK/'));
    }

    public function testEmptyChangesWriteNothing(): void
    {
        $d = $this->defaults();
        update_option(Defaults::REVISION_OPTION, 2);
        $res = $d->apply([], false, 0);
        self::assertSame(2, $res['revision'], 'пустой PATCH — текущее описание, ревизия не растёт');
        self::assertSame(2, get_option(Defaults::REVISION_OPTION));
        self::assertSame([], $this->db->queries);
        self::assertNull($d->lastApplied());
    }

    public function testLastAppliedReportsRevisionAndOldValuesFoundUnderTheLock(): void
    {
        $d = $this->defaults();
        self::assertNull($d->lastApplied());
        $d->apply(['api.per_page_default' => 40]);
        self::assertSame(['revision_before' => 0, 'old' => ['api.per_page_default' => 20]], $d->lastApplied());

        // другой запрос изменил значение после того, как этот объект его прочитал
        update_option(Defaults::OPTION, ['api.per_page_default' => 55]);
        update_option(Defaults::REVISION_OPTION, 7);
        $d->apply(['api.per_page_default' => null, 'routing.trailing_slash' => false]);
        self::assertSame(['revision_before' => 7, 'old' => ['api.per_page_default' => 55, 'routing.trailing_slash' => true]], $d->lastApplied(),
            'старые значения — из базы под блокировкой, а не из кэша объекта (для журнала)');

        $this->applyError($d, ['api.per_page_default' => 0]);
        self::assertNull($d->lastApplied(), 'неудачный apply() сбрасывает');
        $d->apply(['api.per_page_default' => 41], true);
        self::assertNull($d->lastApplied(), 'dry_run — тоже');
    }

    private function applyError(Defaults $d, array $changes, bool $dryRun = false, ?int $expectedRevision = null): TrlException
    {
        try {
            $d->apply($changes, $dryRun, $expectedRevision);
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('TrlException expected');
    }
}
