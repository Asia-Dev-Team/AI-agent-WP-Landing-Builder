<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Schema\FormatRegistry;
use AsiaDevTeam\LandingBuilder\Schema\ValidationError;
use AsiaDevTeam\LandingBuilder\Schema\Validator;

/**
 * Validator (opis/json-schema): ключевые слова, формат ошибок, [] как объект и как массив, $ref, oneOf/anyOf.
 */
#[CoversClass(Validator::class)]
#[CoversClass(ValidationError::class)]
final class ValidatorTest extends TestCase
{
    /**
     * @param list<string> $expected "keyword@path" каждой ошибки по порядку; [] — данные верны
     */
    #[DataProvider('keywords')]
    public function testKeyword(array $schema, mixed $data, array $expected): void
    {
        self::assertSame($expected, self::short((new Validator())->validate($data, $schema)));
    }

    /** @return iterable<string, array{array<string, mixed>, mixed, list<string>}> */
    public static function keywords(): iterable
    {
        // type
        yield 'type string ok' => [['type' => 'string'], 'x', []];
        yield 'type string bad' => [['type' => 'string'], 5, ['type@']];
        yield 'type integer int' => [['type' => 'integer'], 5, []];
        yield 'type integer 5.0' => [['type' => 'integer'], 5.0, []];
        yield 'type integer 5.5' => [['type' => 'integer'], 5.5, ['type@']];
        yield 'type number int' => [['type' => 'number'], 5, []];
        yield 'type number string' => [['type' => 'number'], '5', ['type@']];
        yield 'type list null' => [['type' => ['string', 'null']], null, []];
        yield 'type list bad' => [['type' => ['string', 'null']], 1, ['type@']];
        yield 'type boolean 0' => [['type' => 'boolean'], 0, ['type@']];
        yield 'type null false' => [['type' => 'null'], false, ['type@']];
        yield 'type object []' => [['type' => 'object'], [], []];
        yield 'type array []' => [['type' => 'array'], [], []];
        yield 'type object list' => [['type' => 'object'], [1, 2], ['type@']];
        yield 'type array assoc' => [['type' => 'array'], ['a' => 1], ['type@']];
        yield 'type object stdClass' => [['type' => 'object'], (object) ['a' => 1], []];
        yield 'type array stdClass' => [['type' => 'array'], new \stdClass(), ['type@']];
        // enum, const
        yield 'enum ok' => [['enum' => ['a', 'b', 1]], 'b', []];
        yield 'enum 1.0' => [['enum' => ['a', 'b', 1]], 1.0, []];
        yield 'enum bad' => [['enum' => ['a', 'b', 1]], 'c', ['enum@']];
        yield 'enum object' => [['enum' => [['x' => 1]]], ['x' => 1.0], []];
        yield 'const ok' => [['const' => 'x'], 'x', []];
        yield 'const bad' => [['const' => 'x'], 'y', ['const@']];
        yield 'const null' => [['const' => null], null, []];
        yield 'const null vs false' => [['const' => null], false, ['const@']];
        // objects
        yield 'required' => [['required' => ['a', 'b']], ['a' => 1], ['required@/b']];
        yield 'required on []' => [['required' => ['a', 'b']], [], ['required@/a', 'required@/b']];
        yield 'required null value present' => [['required' => ['a']], ['a' => null], []];
        yield 'properties' => [['properties' => ['a' => ['type' => 'string']]], ['a' => 1, 'b' => 2], ['type@/a']];
        yield 'additionalProperties false' => [['properties' => ['a' => true], 'additionalProperties' => false], ['a' => 1, 'b' => 2], ['additionalProperties@/b']];
        yield 'additionalProperties schema' => [['additionalProperties' => ['type' => 'integer']], ['x' => 1, 'y' => 's'], ['type@/y']];
        yield 'patternProperties' => [
            ['patternProperties' => ['^x-' => ['type' => 'string']], 'additionalProperties' => false],
            ['x-a' => 's', 'x-b' => 1, 'c' => 1],
            ['type@/x-b', 'additionalProperties@/c'],
        ];
        yield 'properties and patternProperties both apply' => [
            ['properties' => ['x-a' => ['minLength' => 2]], 'patternProperties' => ['^x-' => ['maxLength' => 3]]],
            ['x-a' => 'abcd'],
            ['maxLength@/x-a'],
        ];
        yield 'propertyNames pattern' => [['propertyNames' => ['pattern' => '^[a-z]+$']], ['ok' => 1, 'Bad' => 2], ['propertyNames@/Bad']];
        yield 'propertyNames numeric key' => [['propertyNames' => ['pattern' => '^[a-z]']], ['5' => 1], ['propertyNames@/5']];
        yield 'minProperties' => [['minProperties' => 2], ['a' => 1], ['minProperties@']];
        yield 'maxProperties' => [['maxProperties' => 1], ['a' => 1, 'b' => 2], ['maxProperties@']];
        yield 'dependentRequired' => [['dependentRequired' => ['price' => ['currency']]], ['price' => 1], ['dependentRequired@/currency']];
        yield 'dependentRequired absent trigger' => [['dependentRequired' => ['price' => ['currency']]], ['currency' => 'EUR'], []];
        yield 'dependentSchemas' => [
            ['dependentSchemas' => ['price' => ['properties' => ['currency' => ['enum' => ['EUR', 'RUB']]]]]],
            ['price' => 1, 'currency' => 'USD'],
            ['enum@/currency'],
        ];
        yield 'object keywords skip lists' => [['required' => ['a']], [1], []];
        // arrays
        yield 'items' => [['items' => ['type' => 'integer']], [1, 'x', 3, 'y'], ['type@/1', 'type@/3']];
        yield 'prefixItems' => [['prefixItems' => [['type' => 'string'], ['type' => 'integer']]], ['a', 'b'], ['type@/1']];
        yield 'prefixItems shorter data' => [['prefixItems' => [true, ['type' => 'string']]], [1], []];
        yield 'prefixItems + items false' => [['prefixItems' => [true], 'items' => false], [1, 2], ['items@']];
        yield 'items false empty ok' => [['items' => false], [], []];
        yield 'items false non-empty' => [['items' => false], [1], ['items@']];
        yield 'prefixItems + items schema' => [['prefixItems' => [['type' => 'string']], 'items' => ['type' => 'integer']], ['a', 1, 'b'], ['type@/2']];
        yield 'minItems' => [['minItems' => 2], [1], ['minItems@']];
        yield 'maxItems' => [['maxItems' => 1], [1, 2], ['maxItems@']];
        yield 'uniqueItems numbers' => [['uniqueItems' => true], [1, 2, 1.0], ['uniqueItems@']];
        yield 'uniqueItems objects any key order' => [['uniqueItems' => true], [['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]], ['uniqueItems@']];
        yield 'uniqueItems true and 1 differ' => [['uniqueItems' => true], [1, true, '1', null, 0, false], []];
        yield 'uniqueItems list order matters' => [['uniqueItems' => true], [[1, 2], [2, 1]], []];
        yield 'uniqueItems false' => [['uniqueItems' => false], [1, 1], []];
        yield 'contains none' => [['contains' => ['type' => 'string']], [1, 2], ['contains@']];
        yield 'contains one' => [['contains' => ['type' => 'string']], [1, 'a'], []];
        yield 'minContains' => [['contains' => ['type' => 'string'], 'minContains' => 2], [1, 'a'], ['minContains@']];
        yield 'maxContains' => [['contains' => ['type' => 'string'], 'maxContains' => 1], ['a', 'b'], ['maxContains@']];
        yield 'minContains 0' => [['contains' => ['type' => 'string'], 'minContains' => 0], [1], []];
        yield 'array keywords skip objects' => [['minItems' => 1], ['a' => 1], []];
        // strings
        yield 'minLength chars' => [['minLength' => 4], 'ёжик', []];
        yield 'maxLength chars' => [['maxLength' => 3], 'ёжик', ['maxLength@']];
        yield 'minLength short' => [['minLength' => 5], 'ёжик', ['minLength@']];
        yield 'maxLength emoji code points' => [['maxLength' => 2], '😀😀', []];
        yield 'pattern ok' => [['pattern' => '^\\d{3}$'], '123', []];
        yield 'pattern bad' => [['pattern' => '^\\d{3}$'], '12a', ['pattern@']];
        yield 'pattern unanchored search' => [['pattern' => 'b'], 'abc', []];
        yield 'pattern $ is end of input' => [['pattern' => '^abc$'], "abc\n", ['pattern@']];
        yield 'pattern slash' => [['pattern' => '^a/b$'], 'a/b', []];
        yield 'pattern unicode property' => [['pattern' => '^\\p{L}+$'], 'Пример', []];
        yield 'pattern \\d in a class' => [['pattern' => '^[+\\d-]+$'], '+1-555-0100', []];
        yield 'pattern \\D' => [['pattern' => '^\\D+$'], 'ab', []];
        yield 'pattern \\s is Unicode' => [['pattern' => '^\\s$'], "\u{00A0}", []];
        yield 'pattern [\\d\\s] Unicode space' => [['pattern' => '^[\\d\\s]+$'], "1\u{00A0}2 3", []];
        yield 'pattern dot one character' => [['pattern' => '^.$'], 'ж', []];
        yield 'string keywords skip numbers' => [['minLength' => 3, 'pattern' => '^x'], 5, []];
        // numbers
        yield 'minimum equal' => [['minimum' => 5], 5, []];
        yield 'minimum below' => [['minimum' => 5], 4.9, ['minimum@']];
        yield 'maximum equal float' => [['maximum' => 5], 5.0, []];
        yield 'maximum above' => [['maximum' => 5], 6, ['maximum@']];
        yield 'exclusiveMinimum equal' => [['exclusiveMinimum' => 5], 5, ['exclusiveMinimum@']];
        yield 'exclusiveMinimum above' => [['exclusiveMinimum' => 5], 5.01, []];
        yield 'exclusiveMaximum equal' => [['exclusiveMaximum' => 5], 5, ['exclusiveMaximum@']];
        yield 'multipleOf int bad' => [['multipleOf' => 2], 7, ['multipleOf@']];
        yield 'multipleOf int ok' => [['multipleOf' => 2], 8, []];
        yield 'multipleOf 0.1 ok' => [['multipleOf' => 0.1], 0.3, []];
        yield 'multipleOf 0.1 bad' => [['multipleOf' => 0.1], 0.35, ['multipleOf@']];
        yield 'multipleOf 0.01 price' => [['multipleOf' => 0.01], 19.99, []];
        yield 'multipleOf 1.5' => [['multipleOf' => 1.5], 4.5, []];
        yield 'number keywords skip strings' => [['minimum' => 5], 'x', []];
        // applicators
        yield 'allOf stops at the first failing schema' => [['allOf' => [['type' => 'integer'], ['minimum' => 5], ['maximum' => 3]]], 4, ['minimum@']];
        yield 'anyOf ok' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']]], 1, []];
        yield 'anyOf none' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']]], 1.5, ['anyOf@']];
        yield 'oneOf exactly one' => [['oneOf' => [['type' => 'integer'], ['minimum' => 0]]], -1, []];
        yield 'oneOf both' => [['oneOf' => [['type' => 'integer'], ['minimum' => 0]]], 1, ['oneOf@']];
        yield 'oneOf none, closest' => [['oneOf' => [['type' => 'integer'], ['minimum' => 0]]], -1.5, ['oneOf@', 'minimum@']];
        yield 'not matches' => [['not' => ['type' => 'string']], 'x', ['not@']];
        yield 'not ok' => [['not' => ['type' => 'string']], 1, []];
        $ifThen = ['if' => ['properties' => ['kind' => ['const' => 'a']]], 'then' => ['required' => ['x']], 'else' => ['required' => ['y']]];
        yield 'if → then' => [$ifThen, ['kind' => 'a'], ['required@/x']];
        yield 'if → else' => [$ifThen, ['kind' => 'b'], ['required@/y']];
        yield 'if → then ok' => [$ifThen, ['kind' => 'a', 'x' => 1], []];
        yield 'properties and if/then both report' => [['properties' => ['a' => ['type' => 'string']], 'if' => ['required' => ['a']], 'then' => ['required' => ['b']]], ['a' => 1], ['type@/a', 'required@/b']];
        yield 'if without then' => [['if' => ['type' => 'string']], 'x', []];
        // boolean schemas, annotations
        yield 'false subschema' => [['properties' => ['x' => false]], ['x' => 1], ['false@/x']];
        yield 'true subschema' => [['properties' => ['x' => true]], ['x' => 1], []];
        yield 'not true' => [['not' => true], 1, ['not@']];
        yield 'empty schema' => [[], ['anything' => [1, 2]], []];
        yield 'annotations ignored' => [
            ['title' => 'T', 'description' => 'D', 'examples' => [1], 'default' => 'x', 'deprecated' => true, 'readOnly' => true, 'writeOnly' => false, '$comment' => 'c', '$schema' => 'https://json-schema.org/draft/2020-12/schema', 'type' => 'integer'],
            1,
            [],
        ];
        yield 'unknown format ignored' => [['format' => 'no-such-format'], 'x', []];
        yield 'format only for strings' => [['format' => 'email'], 5, []];
    }

    public function testErrorDetails(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'a/b' => ['enum' => ['x', 'y']],
                'c' => ['const' => 3],
                'd' => ['type' => 'object', 'properties' => ['e' => ['type' => 'string']], 'additionalProperties' => false],
            ],
            'required' => ['must'],
        ];
        $errors = (new Validator())->validate(['a/b' => 'z', 'c' => 4, 'd' => ['e' => 's', 'zz' => 1]], $schema);
        self::assertSame([
            ['path' => '/must', 'keyword' => 'required', 'allowed' => null],
            ['path' => '/a~1b', 'keyword' => 'enum', 'allowed' => ['x', 'y']],
            ['path' => '/c', 'keyword' => 'const', 'allowed' => [3]],
            ['path' => '/d/zz', 'keyword' => 'additionalProperties', 'allowed' => ['e']],
        ], array_map(static fn (ValidationError $e): array => ['path' => $e->path, 'keyword' => $e->keyword, 'allowed' => $e->allowed], $errors));
        self::assertSame('Missing required property "must".', $errors[0]->message);
        foreach ($errors as $e) {
            self::assertNotSame('', $e->message);
        }
    }

    public function testMaxErrors(): void
    {
        $schema = ['items' => ['type' => 'string']];
        self::assertCount(3, (new Validator())->validate(range(1, 10), $schema, 3));
        self::assertCount(100, (new Validator())->validate(range(1, 150), $schema));
        self::assertCount(1, (new Validator())->validate(range(1, 10), $schema, 0), 'минимум 1');
    }

    // ---------------------------------------------------------------- $ref

    public function testLocalRef(): void
    {
        $schema = [
            '$defs' => ['name' => ['type' => 'string', 'minLength' => 1], 'a b' => ['type' => 'integer'], 'x/y' => ['type' => 'boolean']],
            'properties' => [
                'a' => ['$ref' => '#/$defs/name'],
                'b' => ['$ref' => '#/$defs/a%20b'],
                'c' => ['$ref' => '#/$defs/x~1y'],
                'd' => ['$ref' => '#/$defs/name', 'maxLength' => 2],
            ],
        ];
        $errors = (new Validator())->validate(['a' => '', 'b' => 's', 'c' => 1, 'd' => 'abc'], $schema);
        self::assertSame(['minLength@/a', 'type@/b', 'type@/c', 'maxLength@/d'], self::short($errors));
    }

    public function testRecursiveRefDescendsIntoData(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string'], 'children' => ['type' => 'array', 'items' => ['$ref' => '#']]],
        ];
        $data = ['name' => 'root', 'children' => [['name' => 'a', 'children' => [['name' => 'b'], ['name' => 5]]]]];
        self::assertSame(['type@/children/0/children/1/name'], self::short((new Validator())->validate($data, $schema)));
    }

    public function testRefToRegisteredSchemaById(): void
    {
        $calls = [];
        $common = [
            '$id' => 'urn:trl:schema:common',
            '$defs' => [
                'color' => ['type' => 'string', 'pattern' => '^#[0-9a-f]{6}$'],
                'colors' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/color']],
            ],
        ];
        $resolver = static function (string $uri) use (&$calls, $common): ?array {
            $calls[] = $uri;
            return $uri === 'urn:trl:schema:common' ? $common : null;
        };
        $schema = [
            '$id' => 'urn:trl:schema:landing',
            'properties' => [
                'bg' => ['$ref' => 'urn:trl:schema:common#/$defs/color'],
                'palette' => ['$ref' => 'urn:trl:schema:common#/$defs/colors'],
                'self' => ['$ref' => 'urn:trl:schema:landing#/$defs/local'],
            ],
            '$defs' => ['local' => ['type' => 'integer']],
        ];
        $errors = (new Validator(null, $resolver))->validate(['bg' => 'red', 'palette' => ['#ffffff', 'blue'], 'self' => 'x'], $schema);
        self::assertSame(['pattern@/bg', 'pattern@/palette/1', 'type@/self'], self::short($errors));
        self::assertSame(['urn:trl:schema:common'], $calls, 'одна загрузка, без фрагмента; своя схема — без резолвера');
    }

    public function testRelativeRefIsResolvedAgainstId(): void
    {
        $seen = [];
        $resolver = static function (string $uri) use (&$seen): ?array {
            $seen[] = $uri;
            return ['$id' => $uri, '$defs' => ['x' => ['$ref' => '#/$defs/y'], 'y' => ['type' => 'string']]];
        };
        $schema = ['$id' => 'https://site.example/schemas/trl/landing.json', '$ref' => 'common.json#/$defs/x'];
        self::assertSame(['type@'], self::short((new Validator(null, $resolver))->validate(1, $schema)));
        self::assertSame(['https://site.example/schemas/trl/common.json'], $seen);
    }

    public function testEmbeddedIdChangesTheBase(): void
    {
        $schema = [
            '$defs' => ['z' => ['type' => 'integer']],
            'properties' => [
                'inner' => [
                    '$id' => 'https://x.test/inner.json',
                    '$defs' => ['z' => ['type' => 'string']],
                    'properties' => ['v' => ['$ref' => '#/$defs/z']],
                ],
                'outer' => ['$ref' => '#/$defs/z'],
                'byId' => ['$ref' => 'https://x.test/inner.json#/$defs/z'],
            ],
        ];
        $errors = (new Validator())->validate(['inner' => ['v' => 1], 'outer' => 's', 'byId' => 2], $schema);
        self::assertSame(['type@/inner/v', 'type@/outer', 'type@/byId'], self::short($errors));
        self::assertSame(['string'], $errors[0]->allowed);
        self::assertSame(['integer'], $errors[1]->allowed);

        // Ссылка на вложенный $id не зависит от того, проверялся ли он раньше по данным.
        $calls = 0;
        $resolver = static function (string $uri) use (&$calls): ?array {
            $calls++;
            return null;
        };
        self::assertSame(['type@/byId'], self::short((new Validator(null, $resolver))->validate(['byId' => 2], $schema)));
        self::assertSame(0, $calls);
        $nested = ['$id' => 'https://x.test/schemas/root.json', '$defs' => ['part' => ['$id' => 'part.json', 'type' => 'boolean']], '$ref' => 'https://x.test/schemas/part.json'];
        self::assertSame(['type@'], self::short((new Validator())->validate(1, $nested)), 'относительный вложенный $id');
    }

    public function testBrokenSchemaThrows(): void
    {
        $this->expectException(\Throwable::class);
        (new Validator())->validate(['a' => 1], ['$ref' => 'urn:trl:schema:missing']);
    }

    // ---------------------------------------------------------------- oneOf / anyOf

    public function testOneOfReportsTheClosestAlternative(): void
    {
        $schema = self::nodeUnion();
        $errors = (new Validator())->validate(['type' => 'hero', 'content' => ['title' => 5]], $schema);
        self::assertSame(['oneOf@', 'type@/content/title'], self::short($errors));
    }

    public function testOneOfWithAWrongDiscriminatorListsTheAllowedValues(): void
    {
        $errors = (new Validator())->validate(['type' => 'heroo', 'content' => []], self::nodeUnion());
        self::assertCount(1, $errors);
        self::assertSame('/type', $errors[0]->path);
        self::assertSame('oneOf', $errors[0]->keyword);
        self::assertSame(['hero', 'text'], $errors[0]->allowed);
    }

    public function testEnumDiscriminatorAndMissingDiscriminator(): void
    {
        $schema = ['oneOf' => [
            ['properties' => ['kind' => ['enum' => ['a', 'b']], 'x' => ['type' => 'integer']], 'required' => ['kind']],
            ['properties' => ['kind' => ['const' => 'c']], 'required' => ['kind', 'y']],
        ]];
        $v = new Validator();
        self::assertSame([], $v->validate(['kind' => 'b', 'x' => 1], $schema));
        self::assertSame(['oneOf@', 'type@/x'], self::short($v->validate(['kind' => 'a', 'x' => 's'], $schema)));
        self::assertSame(['oneOf@', 'required@/y'], self::short($v->validate(['kind' => 'c'], $schema)));
        self::assertSame(['oneOf@', 'required@/kind'], self::short($v->validate(['x' => 1], $schema)), 'без дискриминатора — альтернатива с меньшим числом ошибок');
    }

    public function testOneOfMatchingSeveral(): void
    {
        $errors = (new Validator())->validate(5, ['oneOf' => [['type' => 'integer'], ['type' => 'number'], ['type' => 'string']]]);
        self::assertSame(['oneOf@'], self::short($errors));
    }

    public function testAnyOfOfTypesUnionsAllowed(): void
    {
        $errors = (new Validator())->validate(5, ['anyOf' => [['type' => 'string'], ['type' => 'object']]]);
        self::assertSame(['anyOf@'], self::short($errors));
        self::assertSame(['string', 'object'], $errors[0]->allowed);
    }

    public function testNullableOneOfPointsAtTheMember(): void
    {
        $schema = ['oneOf' => [['type' => 'null'], ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]]]];
        self::assertSame(['oneOf@', 'type@/a'], self::short((new Validator())->validate(['a' => 1], $schema)));
        self::assertSame([], (new Validator())->validate(null, $schema));
    }

    // ---------------------------------------------------------------- formats, broken schemas

    public function testFormatsComeFromTheRegistry(): void
    {
        $formats = new FormatRegistry();
        $formats->register('even-length', static fn (string $v): bool => strlen($v) % 2 === 0);
        $v = new Validator($formats);
        self::assertSame([], $v->validate('ab', ['format' => 'even-length']));
        self::assertSame(['format@'], self::short($v->validate('abc', ['format' => 'even-length'])));
        self::assertSame([], (new Validator(new FormatRegistry()))->validate('abc', ['format' => 'even-length']), 'чужой реестр — формат неизвестен');
        self::assertSame(['format@/when'], self::short($v->validate(['when' => '2026-02-30'], ['properties' => ['when' => ['format' => 'date']]])));
    }

    public function testDefaultRegistryIsShared(): void
    {
        FormatRegistry::defaults()->register('trl-test-shared', static fn (string $v): bool => $v === 'ok');
        self::assertSame([], (new Validator())->validate('ok', ['format' => 'trl-test-shared']));
        self::assertSame(['format@'], self::short((new Validator())->validate('no', ['format' => 'trl-test-shared'])));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private static function nodeUnion(): array
    {
        return [
            '$defs' => [
                'hero' => [
                    'type' => 'object',
                    'properties' => ['type' => ['const' => 'hero'], 'content' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]],
                    'required' => ['type'],
                ],
                'text' => [
                    'type' => 'object',
                    'properties' => ['type' => ['const' => 'text'], 'content' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]],
                    'required' => ['type', 'content'],
                ],
            ],
            'oneOf' => [['$ref' => '#/$defs/hero'], ['$ref' => '#/$defs/text']],
        ];
    }

    /**
     * @param list<ValidationError> $errors
     * @return list<string>
     */
    private static function short(array $errors): array
    {
        return array_map(static fn (ValidationError $e): string => $e->keyword . '@' . $e->path, $errors);
    }
}
