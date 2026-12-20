<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Реестр схем: повторная регистрация имени и разбор фрагмента в resolver().
 */
#[CoversClass(SchemaRegistry::class)]
final class SchemaRegistryTest extends TestCase
{
    public function testAddingTheSameSchemaAgainIsANoOp(): void
    {
        $r = new SchemaRegistry();
        $r->add('a', ['type' => 'object', 'properties' => ['x' => ['const' => 1]]]);
        $r->add('a', ['properties' => ['x' => ['const' => 1.0]], 'type' => 'object']); // JSON-равная: порядок ключей, 1 == 1.0
        self::assertSame(['$id' => 'urn:trl:schema:a', 'type' => 'object', 'properties' => ['x' => ['const' => 1]]], $r->get('a'), 'остаётся первая');

        $builds = 0;
        $lazy = static function () use (&$builds): array {
            $builds++;
            return ['type' => 'string'];
        };
        $r->add('lazy', $lazy);
        $r->add('lazy', $lazy);
        self::assertSame('string', $r->get('lazy')['type']);
        $r->add('lazy', $lazy); // и после сборки — та же функция
        self::assertSame('string', $r->get('lazy')['type']);
        self::assertSame(1, $builds, 'ленивая схема собирается один раз');
        self::assertSame(['a', 'lazy'], $r->names());
    }

    /**
     * @param array<string, mixed>|\Closure $first
     * @param array<string, mixed>|\Closure $second
     */
    #[DataProvider('conflicts')]
    public function testAddingAnotherSchemaUnderATakenNameThrows(array|\Closure $first, array|\Closure $second): void
    {
        $r = new SchemaRegistry();
        $r->add('taken', $first);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Schema "taken" is already registered with a different schema');
        $r->add('taken', $second);
    }

    /** @return iterable<string, array{array<string, mixed>|\Closure, array<string, mixed>|\Closure}> */
    public static function conflicts(): iterable
    {
        yield 'другой массив' => [['type' => 'string'], ['type' => 'integer']];
        yield 'лишний ключ' => [['type' => 'string'], ['type' => 'string', 'minLength' => 1]];
        yield 'две разные функции' => [static fn (): array => ['type' => 'string'], static fn (): array => ['type' => 'string']];
        yield 'массив и функция' => [['type' => 'string'], static fn (): array => ['type' => 'string']];
        yield 'функция и массив' => [static fn (): array => ['type' => 'string'], ['type' => 'string']];
    }

    public function testBadNames(): void
    {
        foreach (['Bad', '1a', "abc\n", '', 'a_b'] as $name) {
            try {
                (new SchemaRegistry())->add($name, []);
                self::fail('принято имя ' . var_export($name, true));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[DataProvider('fragments')]
    public function testResolverReadsTheFragmentAsAJsonPointer(string $ref, mixed $expected): void
    {
        $r = new SchemaRegistry();
        $r->add('x', [
            '$defs' => [
                'a/b' => ['type' => 'integer'],
                'm~n' => ['type' => 'string'],
                '' => ['type' => 'boolean'],
                'sp ace' => ['type' => 'null'],
                '%41' => ['minimum' => 1],
                't' => true,
                'f' => false,
            ],
            '' => ['const' => 'root-empty-key'],
            'oneOf' => [['type' => 'string'], ['type' => 'number']],
        ]);
        self::assertSame($expected, ($r->resolver())($ref));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function fragments(): iterable
    {
        yield '~1' => ['urn:trl:schema:x#/$defs/a~1b', ['type' => 'integer']];
        yield '~0' => ['urn:trl:schema:x#/$defs/m~0n', ['type' => 'string']];
        yield 'empty key in $defs' => ['urn:trl:schema:x#/$defs/', ['type' => 'boolean']];
        yield '"/" is the key ""' => ['urn:trl:schema:x#/', ['const' => 'root-empty-key']];
        yield 'percent-decoded' => ['urn:trl:schema:x#/$defs/sp%20ace', ['type' => 'null']];
        yield 'decoded once' => ['urn:trl:schema:x#/$defs/%2541', ['minimum' => 1]];
        yield 'array index' => ['urn:trl:schema:x#/oneOf/1', ['type' => 'number']];
        yield 'boolean true' => ['urn:trl:schema:x#/$defs/t', true];
        yield 'boolean false' => ['urn:trl:schema:x#/$defs/f', false];
        yield 'not a schema' => ['urn:trl:schema:x#/$defs/a~1b/type', null];
        yield 'missing' => ['urn:trl:schema:x#/$defs/nope', null];
        yield 'index out of range' => ['urn:trl:schema:x#/oneOf/2', null];
        yield 'bad escape' => ['urn:trl:schema:x#/$defs/a~2b', null];
        yield 'anchor, not a pointer' => ['urn:trl:schema:x#name', null];
        yield 'unknown schema' => ['urn:trl:schema:nope', null];
        yield 'not ours' => ['https://example.com/x', null];
    }

    public function testResolverWholeSchema(): void
    {
        $r = new SchemaRegistry();
        $r->add('x', ['type' => 'string']);
        $whole = ['$id' => 'urn:trl:schema:x', 'type' => 'string'];
        self::assertSame($whole, ($r->resolver())('urn:trl:schema:x'));
        self::assertSame($whole, ($r->resolver())('urn:trl:schema:x#'));
    }

    public function testRefsBetweenRegisteredSchemas(): void
    {
        $r = new SchemaRegistry();
        $r->add('common', ['$defs' => ['a/b' => ['type' => 'integer'], 'never' => false]]);
        $errors = $r->check(['n' => 's', 'z' => 1], [
            'properties' => [
                'n' => ['$ref' => 'urn:trl:schema:common#/$defs/a~1b'],
                'z' => ['$ref' => 'urn:trl:schema:common#/$defs/never'],
            ],
        ]);
        self::assertSame(['type@/n', 'false@/z'], array_map(static fn (array $e): string => $e['keyword'] . '@' . $e['path'], $errors));
    }
}
