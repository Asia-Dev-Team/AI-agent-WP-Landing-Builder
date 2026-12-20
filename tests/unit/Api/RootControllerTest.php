<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\RootController;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Plugin;
use AsiaDevTeam\LandingBuilder\Tests\Api\Support\ApiTestCase;

/**
 * Маршруты ядра: GET / (версии, db.version/expected/migration_error), значения по умолчанию (PATCH /defaults —
 * сверка ревизии и журнал под блокировкой, сбой журнала откатывает изменение, dry_run через собственную поддержку
 * маршрута), схемы, каталог ошибок, журнал и задачи (пустой фильтр — нет фильтра), id задачи — только из пути.
 */
#[CoversClass(RootController::class)]
final class RootControllerTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new RootController($this->c))->register();
    }

    public function testIndex(): void
    {
        $d = $this->dispatch('GET', '/')->get_data();
        self::assertSame(['name' => 'ai-agent-wp-landing-builder', 'version' => TRL_VERSION], $d['module']);
        self::assertSame('ai-landing/v1', $d['api']['namespace']);
        self::assertSame(TRL_FORMAT_VERSION, $d['format_version']);
        self::assertSame(['agent_requests_per_minute' => null, 'batch_max_operations' => 100, 'per_page_max' => 100], $d['limits']);
        self::assertSame('http://example.test/wp-json/ai-landing/v1/openapi', $d['links']['openapi']);
        self::assertSame(count($this->c->get(\AsiaDevTeam\LandingBuilder\Api\Routes::class)->all()), $d['api']['routes']);
        self::assertSame(['version' => 0, 'expected' => TRL_DB_VERSION, 'migration_error' => null], $d['db']);

        update_option('trl_db_version', TRL_DB_VERSION - 1);
        update_option(Plugin::MIGRATE_ERROR_OPTION, 'Database update failed (trl_internal); see the PHP error log.');
        $d = $this->dispatch('GET', '/')->get_data();
        self::assertSame(['version' => TRL_DB_VERSION - 1, 'expected' => TRL_DB_VERSION, 'migration_error' => 'Database update failed (trl_internal); see the PHP error log.'], $d['db']);
        self::assertSame(TRL_DB_VERSION - 1, $d['db_version']);
        update_option(Plugin::MIGRATE_ERROR_OPTION, '');
        self::assertNull($this->dispatch('GET', '/')->get_data()['db']['migration_error'], 'пустая строка — нет ошибки');
    }

    public function testLinksAreTheAgentAddressAlsoInsideBatch(): void
    {
        $this->c->get(Defaults::class)->define(\AsiaDevTeam\LandingBuilder\Api\Controller::AGENT_BASE_URL_KEY, 'https://door.example/api', ['type' => 'string'], 'test', 'describe', true);
        self::assertSame('https://door.example/api/openapi', $this->dispatch('GET', '/')->get_data()['links']['openapi']);
        $index = $this->dispatch('GET', '/schema')->get_data();
        self::assertSame('https://door.example/api/schema/' . $index[0]['name'], $index[0]['href']);
        $b = $this->dispatch('POST', '/batch', [], [], ['operations' => [['method' => 'GET', 'path' => '/']]])->get_data();
        self::assertSame('https://door.example/api/schema', $b['results'][0]['body']['links']['schemas'], json_encode($b));
    }

    public function testSchemasAndErrorCatalog(): void
    {
        $names = array_column($this->dispatch('GET', '/schema')->get_data(), 'name');
        foreach (['batch', 'defaults-patch', 'error', 'error-item', 'landing-document'] as $n) {
            self::assertContains($n, $names);
        }
        $doc = $this->dispatch('GET', '/schema/landing-document')->get_data();
        self::assertSame('urn:trl:schema:landing-document', $doc['$id']);
        self::assertFalse($doc['additionalProperties']);
        self::assertSame(404, $this->dispatch('GET', '/schema/nope')->get_status());
        self::assertSame(409, $this->dispatch('GET', '/registry/errors')->get_data()['trl_revision_conflict']['status']);
    }

    public function testGetDefaultsHasEtagOfRevision(): void
    {
        update_option(Defaults::REVISION_OPTION, 3);
        $r = $this->dispatch('GET', '/defaults');
        self::assertSame('"3"', $r->get_headers()['ETag']);
        self::assertSame(3, $r->get_data()['revision']);
        self::assertTrue($r->get_data()['items']['api.per_page_max']['locked']);
    }

    public function testPatchDefaultsNeedsIfMatchAndValidates(): void
    {
        self::assertSame(428, $this->dispatch('PATCH', '/defaults', [], [], ['api.per_page_default' => 30])->get_status());
        $stale = $this->dispatch('PATCH', '/defaults', ['If-Match' => '"5"'], [], ['api.per_page_default' => 30]);
        self::assertSame(409, $stale->get_status());
        self::assertSame(0, $stale->get_data()['data']['current_revision']);

        $locked = $this->dispatch('PATCH', '/defaults', ['If-Match' => '"0"'], [], ['api.per_page_max' => 500]);
        self::assertSame(422, $locked->get_status());
        self::assertSame('trl_locked_default', $locked->get_data()['data']['errors'][0]['code']);

        $dry = $this->dispatch('PATCH', '/defaults', ['If-Match' => '"0"'], ['dry_run' => '1'], ['api.per_page_default' => 30]);
        self::assertSame(200, $dry->get_status());
        self::assertSame(['1', '"1"', 1, 30], [$dry->get_headers()['X-TRL-Dry-Run'] ?? null, $dry->get_headers()['ETag'], $dry->get_data()['revision'], $dry->get_data()['items']['api.per_page_default']['value']], 'ответ настоящего PATCH: revision + 1');
        self::assertSame(0, $this->c->get(Defaults::class)->revision(), 'dry_run — без сохранения');
        self::assertSame([], $this->db->rows('wp_trl_log'), 'и без журнала');
        self::assertSame([], $this->db->queriesMatching('/GET_LOCK/'), 'и без блокировки');
        self::assertSame(409, $this->dispatch('PATCH', '/defaults', ['If-Match' => '"7"'], ['dry_run' => '1'], ['api.per_page_default' => 30])->get_status(), 'dry_run сверяет ревизию');

        $ok = $this->dispatch('PATCH', '/defaults', ['If-Match' => '"0"'], [], ['api.per_page_default' => 30]);
        self::assertSame(200, $ok->get_status());
        self::assertSame('"1"', $ok->get_headers()['ETag']);
        self::assertSame(30, $ok->get_data()['items']['api.per_page_default']['value']);
        self::assertSame(30, $this->c->get(Defaults::class)->get('api.per_page_default'));
    }

    public function testPatchDefaultsRechecksRevisionUnderTheLock(): void
    {
        // между проверкой If-Match в маршруте и записью другой PATCH успел поднять ревизию
        $this->db->before('/^SELECT GET_LOCK/', static function (): void {
            update_option(Defaults::REVISION_OPTION, 1);
        }, 1);
        $r = $this->dispatch('PATCH', '/defaults', ['If-Match' => '"0"'], [], ['api.per_page_default' => 30]);
        self::assertSame(409, $r->get_status());
        self::assertSame('trl_revision_conflict', self::code($r));
        self::assertSame(20, $this->c->get(Defaults::class)->get('api.per_page_default'));
        self::assertSame([], $this->db->rows('wp_trl_log'));
    }

    public function testFailedJournalUndoesTheChange(): void
    {
        $this->db->failOn('/^INSERT INTO `wp_trl_log`/', 'Table is full', 1);
        $r = $this->dispatch('PATCH', '/defaults', ['If-Match' => '"0"'], [], ['api.per_page_default' => 30]);
        self::assertSame([500, 'trl_internal'], [$r->get_status(), self::code($r)]);
        self::assertSame(0, $this->c->get(Defaults::class)->revision(), 'нет записи журнала — нет изменения');
        self::assertSame(20, $this->c->get(Defaults::class)->get('api.per_page_default'));
        self::assertSame([], get_option(Defaults::OPTION, []));
        $journalAt = array_search("INSERT INTO `wp_trl_log`", array_map(static fn (string $q): string => substr($q, 0, 24), $this->db->queries), true);
        $unlockAt = array_search(true, array_map(static fn (string $q): bool => str_starts_with($q, 'SELECT RELEASE_LOCK'), $this->db->queries), true);
        self::assertLessThan($unlockAt, $journalAt, 'журнал пишется под блокировкой');
    }

    public function testLogRouteListsJournal(): void
    {
        Audit::record('update', 'landing', 'lnd_1', 1, 2);
        Audit::record('delete', 'route', 'rt_1');
        $r = $this->dispatch('GET', '/log', [], ['entity_type' => 'landing', 'action' => '']);
        self::assertSame(['lnd_1'], array_column($r->get_data(), 'entity_id'));
        self::assertSame('1', $r->get_headers()['X-WP-Total']);
        self::assertSame(2, $r->get_data()[0]['revision_after']);
        $all = $this->dispatch('GET', '/log', [], ['entity_type' => '', 'entity_id' => '', 'action' => '']);
        self::assertSame('2', $all->get_headers()['X-WP-Total'], 'пустые фильтры — нет фильтра');
    }

    public function testJobsRouteEmptyFiltersMeanNoFilter(): void
    {
        foreach ([['queued', 'a'], ['done', 'b']] as $i => [$status, $type]) {
            $this->db->insert('wp_trl_jobs', ['id' => 'job_' . str_pad((string) $i, 26, '0', STR_PAD_LEFT), 'type' => $type, 'status' => $status, 'params' => '{}', 'state' => '{}',
                'progress_done' => 0, 'progress_total' => 0, 'result' => null, 'error' => null, 'created_by' => 7, 'created_at' => '2026-12-01 10:00:0' . $i, 'updated_at' => '2026-12-01 10:00:00']);
        }
        self::assertSame('2', $this->dispatch('GET', '/jobs', [], ['status' => '', 'type' => ''])->get_headers()['X-WP-Total']);
        self::assertSame('1', $this->dispatch('GET', '/jobs', [], ['status' => 'done', 'type' => ''])->get_headers()['X-WP-Total']);
        self::assertSame('1', $this->dispatch('GET', '/jobs', [], ['type' => 'a'])->get_headers()['X-WP-Total']);
    }

    /** id задачи — только из пути: тело {"id": …} и ?id= его не подменяют. */
    public function testUrlIdIsNotOverriddenByBodyOrQuery(): void
    {
        $jobs = new \AsiaDevTeam\LandingBuilder\Api\Jobs();
        $jobs->register(new class implements \AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface {
            public function type(): string
            {
                return 't';
            }

            public function start(array $params, string $jobId): array
            {
                return ['total' => 1];
            }

            public function step(array $params, array $state, float $deadline, string $jobId): array
            {
                return $state;
            }
        });
        $this->c->instance(\AsiaDevTeam\LandingBuilder\Api\Jobs::class, $jobs);
        $a = $jobs->create('t', [])['id'];
        $b = $jobs->create('t', [])['id'];
        $r = $this->dispatch('POST', '/jobs/' . $a . '/cancel', [], [], ['id' => $b]);
        self::assertSame($a, $r->get_data()['id']);
        self::assertSame('queued', $jobs->get($b)['status'], 'задача из тела не тронута');
    }


    public function testPatchDefaultsIsJournaled(): void
    {
        $this->dispatch('PATCH', '/defaults', ['If-Match' => '"0"'], [], ['api.per_page_default' => 30]);
        $rows = $this->db->rows('wp_trl_log');
        self::assertCount(1, $rows);
        self::assertSame(['update', 'defaults', 'defaults', '0', '1', 'Defaults: api.per_page_default'], [$rows[0]['action'], $rows[0]['entity_type'], $rows[0]['entity_id'], $rows[0]['revision_before'], $rows[0]['revision_after'], $rows[0]['summary']]);
        self::assertSame([['op' => 'replace', 'path' => '/api.per_page_default', 'old' => 20, 'value' => 30]], json_decode((string) $rows[0]['diff'], true));
    }
}
