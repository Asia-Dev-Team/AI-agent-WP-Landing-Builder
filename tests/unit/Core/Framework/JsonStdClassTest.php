<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * JSON, раскодированный без assoc (json_decode($s, false)): операции JSON Patch — объекты \stdClass (применяются как
 * массивы, результат — массивы; бюджет copy считается и для них, номер и путь операции в ошибке — те же), JsonPointer::get читает члены \stdClass по имени
 * (в том числе «0», «a/b», «~», пустое имя).
 */
#[CoversClass(JsonPatch::class)]
#[CoversClass(JsonPointer::class)]
final class JsonStdClassTest extends TestCase
{
    private static function error(callable $fn): TrlException
    {
        try {
            $fn();
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('TrlException expected');
    }

    public function testCopyBudgetAppliesToStdClassOperations(): void
    {
        $ops = json_decode((string) json_encode(array_fill(0, 30, ['op' => 'copy', 'from' => '/a', 'path' => '/a/-'])));
        self::assertInstanceOf(\stdClass::class, $ops[0], 'предпосылка: операции — объекты');
        $e = self::error(static fn () => JsonPatch::apply(['a' => ['xxxxxxxx']], $ops));
        self::assertSame('trl_patch_failed', $e->errorCode);
        self::assertSame('copy_budget_exceeded', $e->errors[0]['reason']);
        self::assertSame('/a/-', $e->errors[0]['path']);
        self::assertSame('copy', $e->extra['op']);
        self::assertLessThan(30, $e->extra['operation'], 'остановлено до конца бомбы');
        self::assertStringContainsString((string) JsonPatch::MAX_COPY_BYTES, $e->getMessage());
    }

    public function testBudgetIsSharedByArrayAndStdClassOperations(): void
    {
        $big = str_repeat('y', (int) (JsonPatch::MAX_COPY_BYTES * 0.6));
        $ops = [
            ['op' => 'copy', 'from' => '/v', 'path' => '/c1'],
            (object) ['op' => 'copy', 'from' => '/v', 'path' => '/c2'],
        ];
        $e = self::error(static fn () => JsonPatch::apply(['v' => $big], $ops));
        self::assertSame('copy_budget_exceeded', $e->errors[0]['reason']);
        self::assertSame(1, $e->extra['operation'], 'второе копирование — объект — превышает общий бюджет');
        self::assertSame('/c2', $e->errors[0]['path']);
    }

    public function testStdClassOperationsApplyLikeArrays(): void
    {
        $ops = json_decode('[{"op":"add","path":"/obj","value":{"k":1}},{"op":"copy","from":"/obj","path":"/copy"},{"op":"test","path":"/copy/k","value":1},{"op":"replace","path":"/n","value":2}]');
        $out = JsonPatch::apply(['n' => 1], $ops);
        self::assertSame(2, $out['n']);
        self::assertSame(['k' => 1], $out['obj'], 'значения операций-объектов приходят в документ массивами');
        self::assertSame(['k' => 1], $out['copy']);

        $e = self::error(static fn () => JsonPatch::apply(['n' => 1], json_decode('[{"op":"test","path":"/n","value":5}]')));
        self::assertSame(['test_failed', '/n', 0, 'test'], [$e->errors[0]['reason'], $e->errors[0]['path'], $e->extra['operation'], $e->extra['op']]);
    }

    public function testPointerReadsStdClassMembersByName(): void
    {
        $doc = json_decode('{"0":"zero","a/b":{"~x":[10,{"deep":true}]},"":"empty","list":[{"id":"n1"}],"null":null}');
        self::assertSame('zero', JsonPointer::get($doc, '/0'), 'имя «0» у объекта — член, не индекс');
        self::assertSame(10, JsonPointer::get($doc, '/a~1b/~0x/0'));
        self::assertTrue(JsonPointer::get($doc, '/a~1b/~0x/1/deep'));
        self::assertSame('empty', JsonPointer::get($doc, '/'), 'пустое имя');
        self::assertSame('n1', JsonPointer::get($doc, '/list/0/id'));
        self::assertNull(JsonPointer::get($doc, '/null'));
        self::assertSame($doc, JsonPointer::get($doc, ''));
        self::assertTrue(JsonPointer::has($doc, '/a~1b/~0x'));
        self::assertFalse(JsonPointer::has($doc, '/a~1b/nope'));

        $e = self::error(static fn () => JsonPointer::get($doc, '/a~1b/missing/x'));
        self::assertSame(['trl_not_found', 'path_not_found', '/a~1b/missing/x'], [$e->errorCode, $e->errors[0]['reason'], $e->errors[0]['path']]);
        self::assertStringContainsString('"/a~1b/missing"', $e->getMessage(), 'сообщение — до первого отсутствующего члена');

        $e = self::error(static fn () => JsonPointer::get($doc, '/0/x'));
        self::assertSame('not_container', $e->errors[0]['reason'], 'внутри строки адресовать нечего');
    }

    public function testEmptyStdClassIsObjectNotList(): void
    {
        $doc = json_decode('{"o":{},"l":[]}');
        $e = self::error(static fn () => JsonPointer::get($doc, '/o/0'));
        self::assertSame('path_not_found', $e->errors[0]['reason'], 'пустой объект: «0» — имя, его нет');
        $e = self::error(static fn () => JsonPointer::get($doc, '/l/0'));
        self::assertSame('path_not_found', $e->errors[0]['reason']);
    }
}
