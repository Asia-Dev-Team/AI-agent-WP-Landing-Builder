<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;

/**
 * Дифф документов по полям (фасад swaggest/json-diff); изменения по порядку — рабочий JSON Patch.
 */
#[CoversClass(JsonDiff::class)]
final class JsonDiffTest extends TestCase
{
    public function testEqualDocumentsHaveNoChanges(): void
    {
        $doc = ['a' => [1, ['b' => 2.0]], 'c' => null];
        self::assertSame([], JsonDiff::diff($doc, $doc));
        self::assertSame([], JsonDiff::diff(['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]), 'порядок ключей');
        self::assertSame([], JsonDiff::diff(['a' => []], ['a' => new \stdClass()]), '[] = {}');
        self::assertSame([], JsonDiff::diff([], []));
    }

    public function testNestedObjects(): void
    {
        $from = ['seo' => ['title' => 'Old', 'robots' => 'index'], 'meta' => ['lang' => 'ru'], 'gone' => 1];
        $to = ['seo' => ['title' => 'New', 'og' => ['image' => 5]], 'meta' => ['lang' => 'ru'], 'added' => true];
        self::assertSame([
            ['op' => 'replace', 'path' => '/seo/title', 'old' => 'Old', 'value' => 'New'],
            ['op' => 'remove', 'path' => '/seo/robots', 'old' => 'index'],
            ['op' => 'add', 'path' => '/seo/og', 'value' => ['image' => 5]],
            ['op' => 'remove', 'path' => '/gone', 'old' => 1],
            ['op' => 'add', 'path' => '/added', 'value' => true],
        ], JsonDiff::diff($from, $to));
    }

    public function testArraysByIndex(): void
    {
        self::assertSame([
            ['op' => 'replace', 'path' => '/l/1', 'old' => 2, 'value' => 20],
            ['op' => 'add', 'path' => '/l/3', 'value' => 4],
            ['op' => 'add', 'path' => '/l/4', 'value' => 5],
        ], JsonDiff::diff(['l' => [1, 2, 3]], ['l' => [1, 20, 3, 4, 5]]));

        self::assertSame([
            ['op' => 'remove', 'path' => '/l/2', 'old' => 3],
            ['op' => 'remove', 'path' => '/l/2', 'old' => 4],
        ], JsonDiff::diff(['l' => [1, 2, 3, 4]], ['l' => [1, 2]]), 'удаление хвоста: индекс — после предыдущих удалений');

        self::assertSame([
            ['op' => 'replace', 'path' => '/rules/0/style/color', 'old' => 'red', 'value' => 'blue'],
        ], JsonDiff::diff(['rules' => [['style' => ['color' => 'red']]]], ['rules' => [['style' => ['color' => 'blue']]]]));
    }

    public function testTypeChange(): void
    {
        self::assertSame([['op' => 'remove', 'path' => '/a/x', 'old' => 1], ['op' => 'add', 'path' => '/a/0', 'value' => 1]], JsonDiff::diff(['a' => ['x' => 1]], ['a' => [1]]), 'объект ↔ массив — по членам');
        self::assertSame([['op' => 'replace', 'path' => '/a', 'old' => 'text', 'value' => ['t' => 'text']]], JsonDiff::diff(['a' => 'text'], ['a' => ['t' => 'text']]), 'скаляр ↔ объект — одна замена');
        self::assertSame([['op' => 'replace', 'path' => '/a', 'old' => 1, 'value' => '1']], JsonDiff::diff(['a' => 1], ['a' => '1']));
        self::assertSame([['op' => 'replace', 'path' => '/a', 'old' => null, 'value' => false]], JsonDiff::diff(['a' => null], ['a' => false]));
        self::assertSame([['op' => 'replace', 'path' => '', 'old' => ['a' => 1], 'value' => 'x']], JsonDiff::diff(['a' => 1], 'x'));
    }

    public function testEmptyArrayAgainstFilledObjectOrList(): void
    {
        self::assertSame([['op' => 'add', 'path' => '/o/k', 'value' => 1]], JsonDiff::diff(['o' => []], ['o' => ['k' => 1]]));
        self::assertSame([['op' => 'add', 'path' => '/l/0', 'value' => 'x']], JsonDiff::diff(['l' => []], ['l' => ['x']]));
        self::assertSame([['op' => 'remove', 'path' => '/l/0', 'old' => 'x']], JsonDiff::diff(['l' => ['x']], ['l' => []]));
    }

    public function testKeysAreEscapedInPaths(): void
    {
        self::assertSame([['op' => 'replace', 'path' => '/a~1b/c~0d', 'old' => 1, 'value' => 2]], JsonDiff::diff(['a/b' => ['c~d' => 1]], ['a/b' => ['c~d' => 2]]));
    }

    #[DataProvider('pairs')]
    public function testPatchFromDiffTurnsFirstIntoSecond(string $from, string $to): void
    {
        $a = Json::decode($from);
        $b = Json::decode($to);
        $patch = array_map(static fn (array $c): array => array_diff_key($c, ['old' => true]), JsonDiff::diff($a, $b));
        $result = JsonPatch::apply($a, $patch);
        self::assertTrue(Json::equals($b, $result), 'got ' . Json::encode($result));
    }

    /** @return iterable<string, array{string, string}> */
    public static function pairs(): iterable
    {
        yield 'landing fragment' => [
            '{"meta":{"name":"A","lang":"ru"},"tree":{"root":"n_root","nodes":{"n_root":{"type":"section","children":["h1","p"]},"h1":{"type":"heading","content":{"text":"Hi"}},"p":{"type":"text"}}},"seo":{"title":"T","meta":[{"name":"x","content":"1"},{"name":"y","content":"2"}]}}',
            '{"meta":{"name":"B","lang":"ru","dir":"ltr"},"tree":{"root":"n_root","nodes":{"n_root":{"type":"section","children":["h1"]},"h1":{"type":"heading","content":{"text":"Hello","level":1}}}},"seo":{"title":"T","meta":[{"name":"x","content":"3"}]}}',
        ];
        yield 'arrays shrink and grow' => ['{"a":[1,[2,3],{"b":[4,5,6]}],"c":[7,8,9]}', '{"a":[1,[2],{"b":[4]},10,11],"c":[]}'];
        yield 'nested lists of lists' => ['[[1,2],[3,4],[5]]', '[[1],[3,4,4],[5,6],[7]]'];
        yield 'type changes' => ['{"a":{"x":1},"b":[1],"c":"s","d":null}', '{"a":[1],"b":{"x":1},"c":{"s":true},"d":0}'];
        yield 'escaped keys' => ['{"a/b":{"~":1},"":{"":2}}', '{"a/b":{"~":2,"/":3},"":{}}'];
        yield 'root object to object' => ['{"x":1}', '{"y":2}'];
        yield 'root list' => ['[{"a":1},{"a":2},{"a":3}]', '[{"a":1}]'];
        yield 'unicode' => ['{"t":"Пример"}', '{"t":"Пример, Страна","ё":"ё"}'];
    }
}
