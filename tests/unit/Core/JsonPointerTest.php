<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * JSON Pointer (RFC 6901, фасад swaggest/json-diff): разбор, экранирование, чтение, ошибки.
 */
#[CoversClass(JsonPointer::class)]
final class JsonPointerTest extends TestCase
{
    /** Документ из RFC 6901, раздел 5. */
    private const RFC_DOC = '{"foo":["bar","baz"],"":0,"a/b":1,"c%d":2,"e^f":3,"g|h":4,"i\\\\j":5,"k\\"l":6," ":7,"m~n":8}';

    #[DataProvider('rfcPointers')]
    public function testRfc6901Examples(string $pointer, mixed $expected): void
    {
        $doc = Json::decode(self::RFC_DOC);
        self::assertSame($expected === '__doc__' ? $doc : $expected, JsonPointer::get($doc, $pointer));
        self::assertTrue(JsonPointer::has($doc, $pointer));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function rfcPointers(): iterable
    {
        yield 'whole document' => ['', '__doc__'];
        yield '/foo' => ['/foo', ['bar', 'baz']];
        yield '/foo/0' => ['/foo/0', 'bar'];
        yield '/' => ['/', 0];
        yield '/a~1b' => ['/a~1b', 1];
        yield '/c%d' => ['/c%d', 2];
        yield '/e^f' => ['/e^f', 3];
        yield '/g|h' => ['/g|h', 4];
        yield '/i\\j' => ['/i\\j', 5];
        yield '/k"l' => ['/k"l', 6];
        yield '/ ' => ['/ ', 7];
        yield '/m~0n' => ['/m~0n', 8];
    }

    public function testParseAndAppend(): void
    {
        self::assertSame([], JsonPointer::parse(''));
        self::assertSame([''], JsonPointer::parse('/'));
        self::assertSame(['a', 'b/c', 'd~e', ''], JsonPointer::parse('/a/b~1c/d~0e/'));
        self::assertSame('~1', JsonPointer::parse('/~01')[0], '~01 → ~1, а не /');
        self::assertSame('/~01', JsonPointer::append('', '~1'));
        self::assertSame('/items/3', JsonPointer::append('/items', 3));
        self::assertSame('d~0e', JsonPointer::escape('d~e'));
        self::assertSame('/a/x~1y', JsonPointer::append('/a', 'x/y'));
        self::assertSame('/0', JsonPointer::append('', 0));
        foreach (['/a~1b~0c', '/~0~1', '/a//b', '/ü/ё'] as $pointer) {
            self::assertSame($pointer, array_reduce(JsonPointer::parse($pointer), JsonPointer::append(...), ''));
        }
    }

    #[DataProvider('invalidPointers')]
    public function testInvalidPointer(string $pointer): void
    {
        self::assertFalse(JsonPointer::isValid($pointer));
        $e = self::error(static fn () => JsonPointer::parse($pointer));
        self::assertSame('trl_bad_request', $e->errorCode);
        self::assertSame('invalid_pointer', $e->errors[0]['reason']);
        self::assertSame($pointer, $e->errors[0]['path']);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPointers(): iterable
    {
        yield 'no leading slash' => ['a/b'];
        yield 'bad escape ~2' => ['/a~2'];
        yield 'lone ~ at the end' => ['/a~'];
        yield 'URI fragment form' => ['#/a'];
    }

    public function testHasRethrowsSyntaxErrors(): void
    {
        $this->expectException(TrlException::class);
        JsonPointer::has(['a' => 1], 'a');
    }

    #[DataProvider('missing')]
    public function testGetErrors(string $pointer, string $reason): void
    {
        $doc = ['foo' => ['bar', 'baz'], 's' => 'text', 'o' => ['k' => null]];
        self::assertFalse(JsonPointer::has($doc, $pointer));
        $e = self::error(static fn () => JsonPointer::get($doc, $pointer));
        self::assertSame('trl_not_found', $e->errorCode);
        self::assertSame($reason, $e->errors[0]['reason']);
        self::assertSame($pointer, $e->errors[0]['path']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function missing(): iterable
    {
        yield 'missing member' => ['/nope', 'path_not_found'];
        yield 'missing nested member' => ['/o/x/y', 'path_not_found'];
        yield 'index past the end' => ['/foo/2', 'path_not_found'];
        yield 'dash on read' => ['/foo/-', 'path_not_found'];
        yield 'leading zero index' => ['/foo/01', 'path_not_found'];
        yield 'name on an array' => ['/foo/x', 'path_not_found'];
        yield 'inside a string' => ['/s/0', 'not_container'];
        yield 'inside null' => ['/o/k/x', 'not_container'];
        yield 'huge index' => ['/foo/99999999999999999999', 'path_not_found'];
    }

    public function testNullValueExists(): void
    {
        self::assertTrue(JsonPointer::has(['k' => null], '/k'));
        self::assertNull(JsonPointer::get(['k' => null], '/k'));
    }

    public function testTokensArrayInsteadOfString(): void
    {
        $doc = ['a/b' => ['c' => [10, 20]]];
        self::assertSame(20, JsonPointer::get($doc, ['a/b', 'c', '1']));
    }

    public function testReadsStdClass(): void
    {
        $doc = (object) ['a' => (object) ['b' => [1, (object) ['c' => 'x']]]];
        self::assertSame('x', JsonPointer::get($doc, '/a/b/1/c'));
        self::assertFalse(JsonPointer::has($doc, '/a/z'));
    }

    public function testPointerDeeperThan512TokensIsRejected(): void
    {
        $e = self::error(static fn () => JsonPointer::parse(str_repeat('/a', Json::MAX_DEPTH + 1)));
        self::assertSame('trl_bad_request', $e->errorCode);
        self::assertSame(400, $e->status());
        self::assertSame('too_deep', $e->errors[0]['reason']);
        self::assertStringContainsString((string) Json::MAX_DEPTH, $e->getMessage());
        self::assertCount(Json::MAX_DEPTH, JsonPointer::parse(str_repeat('/a', Json::MAX_DEPTH)));
    }

    private static function error(callable $fn): TrlException
    {
        try {
            $fn();
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('No TrlException');
    }
}
