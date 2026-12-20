<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * JSON Patch (RFC 6902, примеры приложения A) и JSON Merge Patch (RFC 7396, приложение A).
 */
#[CoversClass(JsonPatch::class)]
final class JsonPatchTest extends TestCase
{
    /**
     * RFC 6902, приложение A. $expected = null — патч должен завершиться ошибкой.
     */
    #[DataProvider('rfc6902')]
    public function testRfc6902AppendixA(string $doc, string $patch, ?string $expected, ?string $reason = null): void
    {
        $document = Json::decode($doc);
        $ops = Json::decode($patch);
        if ($expected === null) {
            $e = self::patchError($document, $ops);
            self::assertSame($reason, $e->errors[0]['reason']);
            return;
        }
        self::assertJsonEquals(Json::decode($expected), JsonPatch::apply($document, $ops));
    }

    /** @return iterable<string, array{0:string, 1:string, 2:?string, 3?:string}> */
    public static function rfc6902(): iterable
    {
        yield 'A.1 adding an object member' => ['{"foo":"bar"}', '[{"op":"add","path":"/baz","value":"qux"}]', '{"baz":"qux","foo":"bar"}'];
        yield 'A.2 adding an array element' => ['{"foo":["bar","baz"]}', '[{"op":"add","path":"/foo/1","value":"qux"}]', '{"foo":["bar","qux","baz"]}'];
        yield 'A.3 removing an object member' => ['{"baz":"qux","foo":"bar"}', '[{"op":"remove","path":"/baz"}]', '{"foo":"bar"}'];
        yield 'A.4 removing an array element' => ['{"foo":["bar","qux","baz"]}', '[{"op":"remove","path":"/foo/1"}]', '{"foo":["bar","baz"]}'];
        yield 'A.5 replacing a value' => ['{"baz":"qux","foo":"bar"}', '[{"op":"replace","path":"/baz","value":"boo"}]', '{"baz":"boo","foo":"bar"}'];
        yield 'A.6 moving a value' => [
            '{"foo":{"bar":"baz","waldo":"fred"},"qux":{"corge":"grault"}}',
            '[{"op":"move","from":"/foo/waldo","path":"/qux/thud"}]',
            '{"foo":{"bar":"baz"},"qux":{"corge":"grault","thud":"fred"}}',
        ];
        yield 'A.7 moving an array element' => ['{"foo":["all","grass","cows","eat"]}', '[{"op":"move","from":"/foo/1","path":"/foo/3"}]', '{"foo":["all","cows","eat","grass"]}'];
        yield 'A.8 testing a value: success' => ['{"baz":"qux","foo":["a",2,"c"]}', '[{"op":"test","path":"/baz","value":"qux"},{"op":"test","path":"/foo/1","value":2}]', '{"baz":"qux","foo":["a",2,"c"]}'];
        yield 'A.9 testing a value: error' => ['{"baz":"qux"}', '[{"op":"test","path":"/baz","value":"bar"}]', null, 'test_failed'];
        yield 'A.10 adding a nested member object' => ['{"foo":"bar"}', '[{"op":"add","path":"/child","value":{"grandchild":{}}}]', '{"foo":"bar","child":{"grandchild":{}}}'];
        yield 'A.11 ignoring unrecognized elements' => ['{"foo":"bar"}', '[{"op":"add","path":"/baz","value":"qux","xyz":123}]', '{"foo":"bar","baz":"qux"}'];
        yield 'A.12 adding to a nonexistent target' => ['{"foo":"bar"}', '[{"op":"add","path":"/baz/bat","value":"qux"}]', null, 'path_not_found'];
        // A.13: повторный "op" — PHP берёт последний ("remove"), удалять нечего → ошибка, как и требует RFC.
        yield 'A.13 invalid JSON Patch document' => ['{"foo":"bar"}', '[{"op":"add","path":"/baz","value":"qux","op":"remove"}]', null, 'path_not_found'];
        yield 'A.14 ~ escape ordering' => ['{"/":9,"~1":10}', '[{"op":"test","path":"/~01","value":10}]', '{"/":9,"~1":10}'];
        yield 'A.15 comparing strings and numbers' => ['{"/":9,"~1":10}', '[{"op":"test","path":"/~01","value":"10"}]', null, 'test_failed'];
        yield 'A.16 adding an array value' => ['{"foo":["bar"]}', '[{"op":"add","path":"/foo/-","value":["abc","def"]}]', '{"foo":["bar",["abc","def"]]}'];
    }

    public function testCopyAndMove(): void
    {
        $doc = ['a' => ['x' => 1], 'l' => [1, 2]];
        self::assertSame(['a' => ['x' => 1], 'l' => [1, 2], 'b' => ['x' => 1]], JsonPatch::apply($doc, [['op' => 'copy', 'from' => '/a', 'path' => '/b']]));
        self::assertSame(['a' => ['x' => 1], 'l' => [1, 2, 1]], JsonPatch::apply($doc, [['op' => 'copy', 'from' => '/l/0', 'path' => '/l/-']]));
        self::assertSame(['a' => ['x' => 1], 'l' => [2, 1]], JsonPatch::apply($doc, [['op' => 'move', 'from' => '/l/0', 'path' => '/l/1']]));
        self::assertSame($doc, JsonPatch::apply($doc, [['op' => 'move', 'from' => '/a', 'path' => '/a']]), 'from = path — ничего не меняется');
        self::assertSame(['l' => [1, 2], 'y' => 1], JsonPatch::apply($doc, [['op' => 'move', 'from' => '/a/x', 'path' => '/y'], ['op' => 'remove', 'path' => '/a']]));
    }

    public function testNullValueAndRootReplace(): void
    {
        self::assertSame(['a' => null], JsonPatch::apply([], [['op' => 'add', 'path' => '/a', 'value' => null]]));
        self::assertSame(['b' => 1], JsonPatch::apply(['a' => 1], [['op' => 'replace', 'path' => '', 'value' => ['b' => 1]]]));
        self::assertSame(['a' => 1], JsonPatch::apply(['a' => 1], []), 'пустой патч');
    }

    public function testOperationsAsStdClass(): void
    {
        $ops = json_decode('[{"op":"add","path":"/a","value":{"b":1}},{"op":"add","path":"/a/c","value":2}]');
        self::assertEquals(['a' => ['b' => 1, 'c' => 2]], JsonPatch::apply([], $ops));
    }

    public function testEmptyArrayByTokenReplaceInPlaceAndScalarParent(): void
    {
        self::assertSame(['o' => ['k' => 1]], JsonPatch::apply(['o' => []], [['op' => 'add', 'path' => '/o/k', 'value' => 1]]), '[] с именем — объект');
        self::assertSame(['l' => [1, 2]], JsonPatch::apply(['l' => []], [['op' => 'add', 'path' => '/l/0', 'value' => 1], ['op' => 'add', 'path' => '/l/-', 'value' => 2]]), '[] с «0» и «-» — массив');
        self::assertSame(['a' => 9, 'b' => 2], JsonPatch::apply(['a' => 1, 'b' => 2], [['op' => 'replace', 'path' => '/a', 'value' => 9]]), 'replace не переносит член в конец');
        $e = self::patchError(['s' => 'text'], [['op' => 'add', 'path' => '/s/0', 'value' => 1]]);
        self::assertSame(['not_container', '/s/0'], [$e->errors[0]['reason'], $e->errors[0]['path']]);
    }

    /**
     * @param list<mixed> $ops
     */
    #[DataProvider('failures')]
    public function testErrorsNameOperationPathAndReason(array $ops, int $index, string $path, string $reason, string $messagePart): void
    {
        $doc = ['a' => ['b' => 1], 'l' => [1, 2]];
        $e = self::patchError($doc, $ops);
        self::assertSame('trl_patch_failed', $e->errorCode);
        self::assertSame(422, $e->status());
        self::assertSame($index, $e->extra['operation']);
        self::assertSame($path, $e->errors[0]['path']);
        self::assertSame($reason, $e->errors[0]['reason']);
        self::assertStringContainsString("Patch operation {$index}", $e->getMessage());
        self::assertStringContainsString($messagePart, $e->getMessage());
    }

    /** @return iterable<string, array{list<mixed>, int, string, string, string}> */
    public static function failures(): iterable
    {
        $ok = ['op' => 'add', 'path' => '/x', 'value' => 1];
        yield 'not an object' => [[$ok, 'add'], 1, '', 'invalid_operation', 'should be a JSON object'];
        yield 'unknown op' => [[['op' => 'merge', 'path' => '/a']], 0, '', 'unknown_op', '"op" must be one of'];
        yield 'missing op' => [[['path' => '/a']], 0, '', 'unknown_op', '"op"'];
        yield 'missing path' => [[['op' => 'remove']], 0, '', 'invalid_path', '"path"'];
        yield 'bad path' => [[['op' => 'remove', 'path' => 'a']], 0, 'a', 'invalid_path', '"path"'];
        yield 'missing value' => [[$ok, ['op' => 'replace', 'path' => '/a']], 1, '/a', 'missing_value', '"value" is required'];
        yield 'missing from' => [[['op' => 'move', 'path' => '/a']], 0, '/a', 'missing_from', '"from" is required'];
        yield 'bad from' => [[['op' => 'copy', 'from' => 5, 'path' => '/a']], 0, '/a', 'invalid_from', '"from"'];
        yield 'remove missing' => [[$ok, $ok, ['op' => 'remove', 'path' => '/a/zz']], 2, '/a/zz', 'path_not_found', '(remove /a/zz)'];
        yield 'replace missing index' => [[['op' => 'replace', 'path' => '/l/5', 'value' => 0]], 0, '/l/5', 'path_not_found', '(replace /l/5)'];
        yield 'move from missing' => [[['op' => 'move', 'from' => '/nope', 'path' => '/a/c']], 0, '/nope', 'path_not_found', '(move /a/c)'];
        yield 'move into own child' => [[['op' => 'move', 'from' => '/a', 'path' => '/a/b/c']], 0, '/a/b/c', 'invalid_move', 'own child'];
        yield 'test failed' => [[['op' => 'test', 'path' => '/a/b', 'value' => 2]], 0, '/a/b', 'test_failed', 'the value at the path is 1, expected 2'];
        yield 'remove root' => [[['op' => 'remove', 'path' => '']], 0, '', 'invalid_target', 'root'];
        yield 'replace root with a scalar' => [[['op' => 'replace', 'path' => '', 'value' => 5]], 0, '', 'invalid_target', 'root'];
    }

    public function testPatchMustBeAList(): void
    {
        $e = self::patchError(['a' => 1], ['op' => 'remove', 'path' => '/a']);
        self::assertSame('invalid_patch', $e->errors[0]['reason']);
        self::assertSame([], $e->extra);
    }

    // ---------------------------------------------------------------- ограничения: число операций, объём copy

    public function testAtMost1000Operations(): void
    {
        $test = ['op' => 'test', 'path' => '/a', 'value' => 1];
        self::assertSame(['a' => 1], JsonPatch::apply(['a' => 1], array_fill(0, JsonPatch::MAX_OPERATIONS, $test)), '1000 операций — можно');

        $e = self::patchError(['a' => 1], array_fill(0, JsonPatch::MAX_OPERATIONS + 1, $test));
        self::assertSame('trl_patch_failed', $e->errorCode);
        self::assertSame(422, $e->status());
        self::assertSame('too_many_operations', $e->errors[0]['reason']);
        self::assertSame('', $e->errors[0]['path']);
        self::assertSame([], $e->extra, 'ошибка всего патча, не операции');
        self::assertStringContainsString('1000', $e->getMessage());
    }

    public function testTooManyOperationsIsCheckedBeforeAnyOperationRuns(): void
    {
        $ops = array_fill(0, 1001, ['op' => 'add', 'path' => '/x', 'value' => 1]);
        $ops[0] = ['op' => 'bogus'];
        self::assertSame('too_many_operations', self::patchError([], $ops)->errors[0]['reason']);
    }

    /** Copy-бомба: каждая операция дописывает в «a» копию самой «a» — 25 операций дали бы 2^25 элементов. */
    public function testCopyBombIsStoppedByCopyBudget(): void
    {
        $ops = array_fill(0, 25, ['op' => 'copy', 'from' => '/a', 'path' => '/a/-']);
        $e = self::patchError(['a' => ['xxxxxxxx']], $ops);
        self::assertSame('trl_patch_failed', $e->errorCode);
        self::assertSame('copy_budget_exceeded', $e->errors[0]['reason']);
        self::assertSame('/a/-', $e->errors[0]['path']);
        self::assertSame('copy', $e->extra['op']);
        self::assertGreaterThan(10, $e->extra['operation'], 'небольшие копии проходят');
        self::assertLessThan(25, $e->extra['operation'], 'остановлено до конца патча');
        self::assertStringContainsString((string) JsonPatch::MAX_COPY_BYTES, $e->getMessage());
    }

    public function testCopyBombFromRootIsStopped(): void
    {
        $ops = [];
        for ($i = 0; $i < 25; $i++) {
            $ops[] = ['op' => 'copy', 'from' => '', 'path' => '/c' . $i];
        }
        self::assertSame('copy_budget_exceeded', self::patchError(['seed' => str_repeat('s', 64)], $ops)->errors[0]['reason']);
    }

    public function testCopyBudgetCountsTheWholePatchNotOneOperation(): void
    {
        $big = str_repeat('b', 6 * 1024 * 1024); // 6 МБ: одна-две копии — в пределах 16 МБ, три — нет
        $two = JsonPatch::apply(['big' => $big], [['op' => 'copy', 'from' => '/big', 'path' => '/c1'], ['op' => 'copy', 'from' => '/big', 'path' => '/c2']]);
        self::assertSame(['big', 'c1', 'c2'], array_keys($two));

        $e = self::patchError(['big' => $big], [
            ['op' => 'copy', 'from' => '/big', 'path' => '/c1'],
            ['op' => 'copy', 'from' => '/big', 'path' => '/c2'],
            ['op' => 'copy', 'from' => '/big', 'path' => '/c3'],
        ]);
        self::assertSame('copy_budget_exceeded', $e->errors[0]['reason']);
        self::assertSame(2, $e->extra['operation']);
        self::assertSame('/c3', $e->errors[0]['path']);
    }

    public function testManySmallCopiesFitTheBudget(): void
    {
        $ops = array_fill(0, 1000, ['op' => 'copy', 'from' => '/v', 'path' => '/l/-']);
        $out = JsonPatch::apply(['v' => str_repeat('v', 1000), 'l' => []], $ops);
        self::assertCount(1000, $out['l']);
    }

    public function testCopyFromMissingPathIsReportedByTheOperation(): void
    {
        $e = self::patchError(['a' => 1], [['op' => 'copy', 'from' => '/nope', 'path' => '/b']]);
        self::assertSame('path_not_found', $e->errors[0]['reason'], 'проверка бюджета не прячет ошибку «from»');
        self::assertSame('/nope', $e->errors[0]['path']);
        self::assertSame(0, $e->extra['operation']);
    }

    /** Операции-\stdClass (json_decode без assoc) тоже ограничены бюджетом copy. */
    public function testCopyBudgetAppliesToStdClassOperations(): void
    {
        $ops = json_decode((string) json_encode(array_fill(0, 25, ['op' => 'copy', 'from' => '/a', 'path' => '/a/-'])));
        try {
            JsonPatch::apply(['a' => ['xxxxxxxx']], $ops);
        } catch (TrlException $e) {
            self::assertSame('copy_budget_exceeded', $e->errors[0]['reason']);
            return;
        }
        self::fail('copy bomb of stdClass operations was applied without the copy budget');
    }

    public function testAtomicNothingIsAppliedOnFailure(): void
    {
        $inner = (object) ['deep' => 1];
        $doc = ['a' => 1, 'obj' => $inner, 'l' => [1, 2, 3]];
        $copy = $doc;
        $ops = [
            ['op' => 'replace', 'path' => '/a', 'value' => 2],
            ['op' => 'add', 'path' => '/obj/deep2', 'value' => 2],
            ['op' => 'remove', 'path' => '/l/0'],
            ['op' => 'test', 'path' => '/a', 'value' => 999],
        ];
        $e = self::patchError($doc, $ops);
        self::assertSame(3, $e->extra['operation']);
        self::assertSame('test', $e->extra['op']);
        self::assertSame($copy, $doc);
        self::assertEquals((object) ['deep' => 1], $inner, 'вложенный объект не тронут');
    }

    #[DataProvider('rfc7396')]
    public function testRfc7396AppendixA(string $target, string $patch, string $expected): void
    {
        self::assertJsonEquals(Json::decode($expected), JsonPatch::mergeValue(Json::decode($target), Json::decode($patch)));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function rfc7396(): iterable
    {
        $cases = [
            ['{"a":"b"}', '{"a":"c"}', '{"a":"c"}'],
            ['{"a":"b"}', '{"b":"c"}', '{"a":"b","b":"c"}'],
            ['{"a":"b"}', '{"a":null}', '{}'],
            ['{"a":"b","b":"c"}', '{"a":null}', '{"b":"c"}'],
            ['{"a":["b"]}', '{"a":"c"}', '{"a":"c"}'],
            ['{"a":"c"}', '{"a":["b"]}', '{"a":["b"]}'],
            ['{"a":{"b":"c"}}', '{"a":{"b":"d","c":null}}', '{"a":{"b":"d"}}'],
            ['{"a":[{"b":"c"}]}', '{"a":[1]}', '{"a":[1]}'],
            ['["a","b"]', '["c","d"]', '["c","d"]'],
            ['{"a":"b"}', '["c"]', '["c"]'],
            ['{"a":"foo"}', 'null', 'null'],
            ['{"a":"foo"}', '"bar"', '"bar"'],
            ['{"e":null}', '{"a":1}', '{"e":null,"a":1}'],
            ['[1,2]', '{"a":"b","c":null}', '{"a":"b"}'],
            ['{}', '{"a":{"bb":{"ccc":null}}}', '{"a":{"bb":{}}}'],
        ];
        foreach ($cases as $i => $case) {
            yield 'A.' . ($i + 1) . ' ' . $case[1] => $case;
        }
    }

    public function testMergeRfc7396Section3Example(): void
    {
        $target = Json::decode('{"title":"Goodbye!","author":{"givenName":"John","familyName":"Doe"},"tags":["example","sample"],"content":"This will be unchanged"}');
        $patch = Json::decode('{"title":"Hello!","phoneNumber":"+01-123-456-7890","author":{"familyName":null},"tags":["example"]}');
        $expected = Json::decode('{"title":"Hello!","author":{"givenName":"John"},"tags":["example"],"content":"This will be unchanged","phoneNumber":"+01-123-456-7890"}');
        self::assertJsonEquals($expected, JsonPatch::merge($target, $patch));
        self::assertSame('Goodbye!', $target['title'], 'вход не меняется');
    }

    public function testMergeEmptyArrayPatchValue(): void
    {
        $doc = ['settings' => ['a' => 1], 'tags' => ['x', 'y']];
        self::assertSame($doc, JsonPatch::merge($doc, ['settings' => [], 'tags' => []]), '[] = {}: ничего не меняет');
        self::assertSame(['a' => ['b' => 1]], JsonPatch::mergeValue([], (object) ['a' => (object) ['b' => 1]]), 'stdClass в патче');
        self::assertSame(['x', 'y'], JsonPatch::merge(['a' => 1], ['x', 'y']), 'патч-список заменяет документ');
    }

    private static function patchError(array $doc, array $ops): TrlException
    {
        try {
            JsonPatch::apply($doc, $ops);
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('No TrlException');
    }

    private static function assertJsonEquals(mixed $expected, mixed $actual): void
    {
        self::assertTrue(Json::equals($expected, $actual), 'Expected ' . Json::encode($expected) . ', got ' . Json::encode($actual));
    }
}
