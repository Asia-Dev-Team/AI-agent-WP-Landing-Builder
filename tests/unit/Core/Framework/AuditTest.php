<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Журнал изменяющих операций: запись (автор, время, ревизии, сжатый дифф, request_id, автор со стороны
 * агента из X-TRL-Actor, заметка), откат вместе с транзакцией, выборка с фильтрами и типами.
 */
#[CoversClass(Audit::class)]
final class AuditTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        unset($_SERVER['HTTP_X_TRL_ACTOR']);
        trl_tests_set_user(new \WP_User(7, 'ai-agent', ['ai-agent'], []));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_X_TRL_ACTOR']);
        parent::tearDown();
    }

    /** @return array<string, ?string> */
    private function lastRow(): array
    {
        $rows = $this->db->rows('wp_trl_log');
        self::assertNotEmpty($rows);
        return $rows[count($rows) - 1];
    }

    public function testTable(): void
    {
        self::assertSame('wp_trl_log', Audit::table());
    }

    public function testRecordWritesAllColumns(): void
    {
        $_SERVER['HTTP_X_TRL_ACTOR'] = 'shtab:planner';
        Audit::record('update', 'landing', 'lnd_1', 3, 4, 'Changed title', [['op' => 'replace', 'path' => '/meta/title', 'old' => 'A', 'value' => 'Б']], 'by request #12');
        $row = $this->lastRow();
        self::assertTrue(Ids::isValid((string) $row['id'], 'log'));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d{6}$/', (string) $row['at']);
        self::assertEqualsWithDelta(time(), strtotime(substr((string) $row['at'], 0, 19) . ' UTC'), 5);
        self::assertSame('7', $row['actor']);
        self::assertSame('ai-agent', $row['actor_login']);
        self::assertSame('update', $row['action']);
        self::assertSame('landing', $row['entity_type']);
        self::assertSame('lnd_1', $row['entity_id']);
        self::assertSame('3', $row['revision_before']);
        self::assertSame('4', $row['revision_after']);
        self::assertSame('Changed title', $row['summary']);
        self::assertSame([['op' => 'replace', 'path' => '/meta/title', 'old' => 'A', 'value' => 'Б']], json_decode((string) $row['diff'], true));
        self::assertStringContainsString('"Б"', (string) $row['diff'], 'без \\u-экранирования');
        self::assertTrue(Ids::isValid((string) $row['request_id'], 'req'));
        self::assertSame('shtab:planner', $row['actor_ext']);
        self::assertSame('by request #12', $row['note']);
    }

    public function testRecordDefaultsAndAnonymousActor(): void
    {
        trl_tests_set_user(null);
        Audit::record('delete', 'route', 'rt_1');
        $row = $this->lastRow();
        self::assertSame('0', $row['actor']);
        self::assertSame('', $row['actor_login']);
        self::assertNull($row['revision_before']);
        self::assertNull($row['revision_after']);
        self::assertSame('', $row['summary']);
        self::assertNull($row['diff']);
        self::assertNull($row['actor_ext']);
        self::assertNull($row['note']);
    }

    public function testRequestIdIsSharedWithinRequest(): void
    {
        Audit::record('create', 'landing', 'lnd_1');
        Audit::record('create', 'landing', 'lnd_2');
        [$a, $b] = $this->db->rows('wp_trl_log');
        self::assertSame($a['request_id'], $b['request_id']);
        self::assertSame(Audit::requestId(), $a['request_id']);
        self::assertNotSame($a['id'], $b['id']);
    }

    public function testLongTextsAreCut(): void
    {
        Audit::record('update', 'landing', 'lnd_1', null, null, str_repeat('я', 2500), null, str_repeat('ж', 2100));
        $row = $this->lastRow();
        self::assertSame(2000, mb_strlen((string) $row['summary']));
        self::assertSame(2000, mb_strlen((string) $row['note']));
    }

    public function testExternalActorIsSanitized(): void
    {
        self::assertNull(Audit::externalActor());
        $_SERVER['HTTP_X_TRL_ACTOR'] = "  внешний\x00\x07\x1f\x7f-агент\n ";
        self::assertSame('внешний-агент', Audit::externalActor());
        $_SERVER['HTTP_X_TRL_ACTOR'] = " \t\r\n ";
        self::assertNull(Audit::externalActor());
        $_SERVER['HTTP_X_TRL_ACTOR'] = str_repeat('ю', 300);
        self::assertSame(191, mb_strlen((string) Audit::externalActor()));
        $_SERVER['HTTP_X_TRL_ACTOR'] = "bad\xff";
        self::assertNull(Audit::externalActor(), 'невалидный UTF-8 — нет автора (preg /u не сработал)');
    }

    public function testDiffIsCompacted(): void
    {
        $big = str_repeat('x', 2100);
        $diff = [['op' => 'replace', 'path' => '/a', 'old' => $big, 'value' => 'small'], ['op' => 'remove', 'path' => '/b']];
        for ($i = 0; $i < 600; $i++) {
            $diff[] = ['op' => 'add', 'path' => "/c/{$i}", 'value' => $i];
        }
        Audit::record('update', 'landing', 'lnd_1', 1, 2, '', $diff);
        $stored = json_decode((string) $this->lastRow()['diff'], true);
        self::assertCount(501, $stored, '500 изменений + отметка об обрезке');
        self::assertSame(['$truncated' => true, 'bytes' => strlen(json_encode($big))], $stored[0]['old']);
        self::assertSame('small', $stored[0]['value']);
        self::assertSame(['op' => 'remove', 'path' => '/b'], $stored[1], 'без old/value — как есть');
        self::assertSame(['$truncated' => true, 'changes' => 602], $stored[500]);
    }

    public function testDiffOf500ChangesIsNotMarkedTruncatedAndExact2000BytesIsKept(): void
    {
        $diff = [['op' => 'add', 'path' => '/a', 'value' => str_repeat('y', 1998)]]; // JSON — 2000 байт с кавычками
        for ($i = 1; $i < 500; $i++) {
            $diff[] = ['op' => 'add', 'path' => "/c/{$i}", 'value' => null];
        }
        Audit::record('update', 'landing', 'lnd_1', 1, 2, '', $diff);
        $stored = json_decode((string) $this->lastRow()['diff'], true);
        self::assertCount(500, $stored);
        self::assertSame(str_repeat('y', 1998), $stored[0]['value']);
        self::assertNull($stored[499]['value']);
    }

    public function testRecordIsRolledBackWithTransaction(): void
    {
        try {
            Tx::run(static function (): void {
                Audit::record('update', 'landing', 'lnd_1');
                throw new \RuntimeException('fail');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame([], $this->db->rows('wp_trl_log'));
        Tx::run(static fn () => Audit::record('update', 'landing', 'lnd_1'));
        self::assertCount(1, $this->db->rows('wp_trl_log'));
    }

    public function testQueryFiltersSortsPagesAndCastsTypes(): void
    {
        $rows = [
            ['log_a', '2026-12-01 10:00:00.000001', 'create', 'landing', 'lnd_1', null, '1', null],
            ['log_b', '2026-12-01 10:00:00.000003', 'update', 'landing', 'lnd_1', '1', '2', '[{"op":"replace","path":"/x","value":1}]'],
            ['log_c', '2026-12-01 10:00:00.000002', 'update', 'landing', 'lnd_2', '4', '5', null],
            ['log_d', '2026-12-01 10:00:00.000004', 'delete', 'route', 'rt_1', '2', null, ''],
        ];
        foreach ($rows as [$id, $at, $action, $type, $eid, $rb, $ra, $diff]) {
            $this->db->insert('wp_trl_log', ['id' => $id, 'at' => $at, 'actor' => '7', 'actor_login' => 'ai-agent', 'action' => $action,
                'entity_type' => $type, 'entity_id' => $eid, 'revision_before' => $rb, 'revision_after' => $ra, 'summary' => '',
                'diff' => $diff, 'request_id' => 'req_1', 'actor_ext' => null, 'note' => null]);
        }

        $all = Audit::query(null, null, 0, 10);
        self::assertSame(4, $all['total']);
        self::assertSame(['log_d', 'log_b', 'log_c', 'log_a'], array_column($all['items'], 'id'), 'новые первыми');
        $b = $all['items'][1];
        self::assertSame(7, $b['actor']);
        self::assertSame(1, $b['revision_before']);
        self::assertSame(2, $b['revision_after']);
        self::assertSame([['op' => 'replace', 'path' => '/x', 'value' => 1]], $b['diff']);
        self::assertNull($all['items'][0]['revision_after']);
        self::assertNull($all['items'][0]['diff'], 'пустой дифф — null');

        $landing = Audit::query('landing', null, 0, 10);
        self::assertSame(3, $landing['total']);
        self::assertSame(['log_b', 'log_c', 'log_a'], array_column($landing['items'], 'id'));

        $one = Audit::query('landing', 'lnd_1', 0, 10, 'update');
        self::assertSame(1, $one['total']);
        self::assertSame(['log_b'], array_column($one['items'], 'id'));

        $page = Audit::query('', '', 1, 2, '');
        self::assertSame(4, $page['total'], 'пустые строки — без фильтра');
        self::assertSame(['log_b', 'log_c'], array_column($page['items'], 'id'), 'offset 1, limit 2');

        $none = Audit::query('project', null, 0, 10);
        self::assertSame(['items' => [], 'total' => 0], $none);
    }

    public function testQueryOrdersEqualTimesByIdDescending(): void
    {
        foreach (['log_b', 'log_d', 'log_a', 'log_c'] as $id) {
            $this->db->insert('wp_trl_log', ['id' => $id, 'at' => '2026-12-01 10:00:00.000000', 'actor' => '7', 'actor_login' => 'ai-agent', 'action' => 'update',
                'entity_type' => 'landing', 'entity_id' => 'lnd_1', 'revision_before' => null, 'revision_after' => null, 'summary' => '',
                'diff' => null, 'request_id' => 'req_1', 'actor_ext' => null, 'note' => null]);
        }
        self::assertSame(['log_d', 'log_c', 'log_b', 'log_a'], array_column(Audit::query(null, null, 0, 10)['items'], 'id'), 'одно время — порядок по id (ULID растёт), не по порядку вставки');
        self::assertSame(['log_b', 'log_a'], array_column(Audit::query(null, null, 2, 2)['items'], 'id'), 'страницы при равном времени стабильны');
    }

    /** Время с микросекундами + ULID: записи одной секунды (пакет операций) выдаются от новой к старой. */
    public function testRecordsOfOneSecondComeNewestFirst(): void
    {
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            Audit::record('update', 'landing', "lnd_{$i}");
            $ids[] = "lnd_{$i}";
        }
        $rows = $this->db->rows('wp_trl_log');
        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/\.\d{6}$/D', (string) $row['at']);
        }
        self::assertSame(array_reverse($ids), array_column(Audit::query(null, null, 0, 10)['items'], 'entity_id'));
    }

    public function testQueryNegativeLimitAndOffsetAreZero(): void
    {
        foreach (['lnd_1', 'lnd_2', 'lnd_3'] as $id) {
            Audit::record('update', 'landing', $id);
        }
        $page = Audit::query(null, null, -5, 2);
        self::assertSame(3, $page['total']);
        self::assertSame(['lnd_3', 'lnd_2'], array_column($page['items'], 'entity_id'), 'отрицательный offset — 0');
        self::assertSame(['items' => [], 'total' => 3], Audit::query(null, null, 0, -1), 'отрицательный limit — 0 строк (а не «все» или ошибка SQL)');
        self::assertSame([], Audit::query(null, null, PHP_INT_MIN, PHP_INT_MIN)['items']);
    }

    public function testQueryFilterValuesAreEscaped(): void
    {
        Audit::record('update', 'landing', "it's");
        $res = Audit::query(null, "it's", 0, 10);
        self::assertSame(1, $res['total']);
        self::assertSame("it's", $res['items'][0]['entity_id']);
        self::assertSame(0, Audit::query("x' OR '1'='1", null, 0, 10)['total']);
    }
}
