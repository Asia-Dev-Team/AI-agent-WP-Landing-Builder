<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Json: разбор с позицией ошибки, кодирование, list/assoc, равенство по JSON.
 */
#[CoversClass(Json::class)]
final class JsonTest extends TestCase
{
    public function testDecodeObjectsToAssociativeArrays(): void
    {
        self::assertSame(['a' => ['b' => [1, 2.0, 'x', null, true]], 'c' => []], Json::decode('{"a":{"b":[1,2.0,"x",null,true]},"c":{}}'));
        self::assertSame('строка', Json::decode('"\u0441\u0442\u0440\u043e\u043a\u0430"'));
        self::assertNull(Json::decode('null'));
    }

    public function testDepthLimitIs512(): void
    {
        $ok = str_repeat('[', 511) . str_repeat(']', 511);
        self::assertIsArray(Json::decode($ok));

        $deep = str_repeat('[', 512) . str_repeat(']', 512);
        $e = self::decodeError($deep);
        self::assertSame('depth', $e->errors[0]['reason']);
        self::assertSame(511, $e->extra['position']['offset']);
    }

    /**
     * @param array{offset:int, line:int, column:int} $position
     */
    #[DataProvider('brokenJson')]
    public function testDecodeErrorHasPosition(string $json, string $reason, array $position, string $detail): void
    {
        $e = self::decodeError($json);
        self::assertSame('trl_invalid_json', $e->errorCode);
        self::assertSame(400, $e->status());
        self::assertSame($reason, $e->errors[0]['reason']);
        self::assertSame($position, $e->extra['position']);
        self::assertStringContainsString("line {$position['line']}, column {$position['column']} (byte {$position['offset']})", $e->getMessage());
        self::assertStringContainsString($detail, $e->getMessage());
    }

    /** @return iterable<string, array{string, string, array{offset:int, line:int, column:int}, string}> */
    public static function brokenJson(): iterable
    {
        yield 'missing value' => ["{\"a\": 1,\n \"b\": }", 'syntax', ['offset' => 15, 'line' => 2, 'column' => 7], "unexpected '}', expected a value"];
        yield 'trailing comma' => ['[1,]', 'syntax', ['offset' => 3, 'line' => 1, 'column' => 4], 'expected a value'];
        yield 'empty input' => ['', 'syntax', ['offset' => 0, 'line' => 1, 'column' => 1], 'unexpected end of input'];
        yield 'unquoted key' => ['{a:1}', 'syntax', ['offset' => 1, 'line' => 1, 'column' => 2], 'property name in double quotes'];
        yield 'missing colon' => ['{"a" 1}', 'syntax', ['offset' => 5, 'line' => 1, 'column' => 6], "expected ':'"];
        yield 'missing comma' => ['[1 2]', 'syntax', ['offset' => 3, 'line' => 1, 'column' => 4], "expected ',' or ']'"];
        yield 'unterminated string' => ['["abc', 'syntax', ['offset' => 1, 'line' => 1, 'column' => 2], 'unterminated string'];
        yield 'leading zero' => ['[01]', 'syntax', ['offset' => 1, 'line' => 1, 'column' => 2], 'leading zeros'];
        yield 'bad literal' => ['[tru]', 'syntax', ['offset' => 1, 'line' => 1, 'column' => 2], "expected 'true'"];
        yield 'garbage after value' => ['{} x', 'syntax', ['offset' => 3, 'line' => 1, 'column' => 4], 'after the JSON value'];
        yield 'bad escape' => ['"\\x"', 'syntax', ['offset' => 1, 'line' => 1, 'column' => 2], 'invalid escape'];
        yield 'control character' => ["\"a\x01\"", 'control_character', ['offset' => 2, 'line' => 1, 'column' => 3], 'control character'];
        yield 'invalid UTF-8' => ["[\"ok\", \"\xff\"]", 'invalid_utf8', ['offset' => 8, 'line' => 1, 'column' => 9], 'invalid UTF-8'];
        yield 'lone surrogate' => ['"\\ud800"', 'invalid_utf16', ['offset' => 1, 'line' => 1, 'column' => 2], 'surrogate'];
        yield 'column counts characters' => ['{"ключ": }', 'syntax', ['offset' => 13, 'line' => 1, 'column' => 10], 'expected a value'];
        yield 'CRLF lines' => ["{\r\n\"a\":\r\n}", 'syntax', ['offset' => 9, 'line' => 3, 'column' => 1], 'expected a value'];
    }

    public function testValidSurrogatePairDecodes(): void
    {
        self::assertSame('😀', Json::decode('"\ud83d\ude00"'));
    }

    public function testEncodeKeepsUnicodeSlashesAndZeroFraction(): void
    {
        self::assertSame('{"url":"https://site.example/a/","name":"Пример","price":1.0,"n":2}', Json::encode(['url' => 'https://site.example/a/', 'name' => 'Пример', 'price' => 1.0, 'n' => 2]));
        self::assertSame("{\n    \"a\": [\n        1\n    ]\n}", Json::encode(['a' => [1]], true));
        self::assertSame('{}', Json::encode(new \stdClass()));
        self::assertSame('[]', Json::encode([]));
    }

    public function testEncodeThrowsOnInvalidValues(): void
    {
        $this->expectException(\JsonException::class);
        Json::encode("\xff");
    }

    public function testEncodeThrowsOnInfinity(): void
    {
        $this->expectException(\JsonException::class);
        Json::encode(INF);
    }

    public function testRoundTrip(): void
    {
        $json = '{"a":[1,2.5,1.0,"x/y","ё"],"b":{"c":null,"d":false}}';
        self::assertSame($json, Json::encode(Json::decode($json)));
    }

    public function testListAssocObject(): void
    {
        self::assertTrue(Json::isList([]));
        self::assertTrue(Json::isList([1, 2]));
        self::assertFalse(Json::isList([1 => 'a']));
        self::assertFalse(Json::isList('x'));

        self::assertFalse(Json::isAssoc([]), '[] — не обязательно объект');
        self::assertTrue(Json::isAssoc(['a' => 1]));
        self::assertTrue(Json::isAssoc([1 => 'a']));
        self::assertFalse(Json::isAssoc([1, 2]));

        self::assertTrue(Json::isObject([]));
        self::assertTrue(Json::isObject(['a' => 1]));
        self::assertTrue(Json::isObject(new \stdClass()));
        self::assertFalse(Json::isObject([1]));
        self::assertFalse(Json::isObject(null));
    }

    #[DataProvider('equality')]
    public function testEquals(mixed $a, mixed $b, bool $expected): void
    {
        self::assertSame($expected, Json::equals($a, $b));
        self::assertSame($expected, Json::equals($b, $a));
    }

    /** @return iterable<string, array{mixed, mixed, bool}> */
    public static function equality(): iterable
    {
        yield 'int and float' => [1, 1.0, true];
        yield 'different numbers' => [1, 1.5, false];
        yield 'string and number' => ['1', 1, false];
        yield 'bool and int' => [true, 1, false];
        yield 'null and empty' => [null, [], false];
        yield 'null and false' => [null, false, false];
        yield 'object key order' => [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1.0], true];
        yield 'list order matters' => [[1, 2], [2, 1], false];
        yield 'list and object' => [[1, 2], [1 => 2, 0 => 1], false];
        yield 'stdClass and array' => [(object) ['a' => (object) ['b' => [1]]], ['a' => ['b' => [1]]], true];
        yield 'empty object and empty array' => [new \stdClass(), [], true];
        yield 'missing key' => [['a' => 1], ['b' => 1], false];
        yield 'different sizes' => [['a' => 1], ['a' => 1, 'b' => 2], false];
        yield 'nested difference' => [['a' => ['b' => [1, ['c' => 'x']]]], ['a' => ['b' => [1, ['c' => 'y']]]], false];
        yield 'strings' => ['ё', 'ё', true];
    }

    private static function decodeError(string $json): TrlException
    {
        try {
            Json::decode($json);
        } catch (TrlException $e) {
            return $e;
        }
        self::fail('No exception for ' . var_export($json, true));
    }
}
