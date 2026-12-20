<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Schema\Validator;

/**
 * (new Validator())->normalize(): [] → {} там, где схема требует объект («type» без «array»).
 */
#[CoversClass(Validator::class)]
final class ValidatorNormalizeTest extends TestCase
{
    /** Без «type» схема объект не требует: [] остаётся (untyped). */
    public function testNormalizeTurnsEmptyArraysIntoObjectsWhereTheSchemaWantsObjects(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'settings' => ['type' => 'object'],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'nodes' => ['type' => 'object', 'additionalProperties' => ['$ref' => '#/$defs/node']],
                'maybe' => ['type' => ['object', 'null']],
                'either' => ['type' => ['object', 'array']],
                'untyped' => ['properties' => ['x' => true]],
                'free' => [],
                'rows' => ['type' => 'array', 'items' => ['type' => 'object']],
                'pair' => ['prefixItems' => [['type' => 'object'], ['type' => 'array']]],
                'x-meta' => [],
            ],
            'patternProperties' => ['^x-' => ['type' => 'object']],
            '$defs' => ['node' => ['type' => 'object', 'properties' => ['props' => ['type' => 'object'], 'children' => ['type' => 'array']]]],
        ];
        $data = [
            'settings' => [], 'tags' => [], 'nodes' => ['n1' => ['props' => [], 'children' => []]],
            'maybe' => [], 'either' => [], 'untyped' => [], 'free' => [], 'rows' => [[], ['a' => 1]], 'pair' => [[], []], 'x-meta' => [],
        ];
        $out = (new Validator())->normalize($data, $schema);
        self::assertSame(
            '{"settings":{},"tags":[],"nodes":{"n1":{"props":{},"children":[]}},"maybe":{},"either":[],"untyped":[],"free":[],"rows":[{},{"a":1}],"pair":[{},[]],"x-meta":{}}',
            Json::encode($out)
        );
        self::assertSame([], $data['settings'], 'вход не меняется');
        self::assertSame('{}', Json::encode((new Validator())->normalize([], $schema)), 'корень');
        self::assertSame('{"nodes":{}}', Json::encode((new Validator())->normalize(['nodes' => []], $schema)));
    }

    public function testNormalizeFollowsOneOfAndIfThen(): void
    {
        $oneOf = ['oneOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['x' => ['type' => 'object']]]]];
        self::assertSame('{"x":{}}', Json::encode((new Validator())->normalize(['x' => []], $oneOf)));
        self::assertSame('"s"', Json::encode((new Validator())->normalize('s', $oneOf)));

        $ifThen = ['if' => ['properties' => ['kind' => ['const' => 'a']]], 'then' => ['properties' => ['cfg' => ['type' => 'object']]], 'else' => ['properties' => ['cfg' => ['type' => 'array']]]];
        self::assertSame('{"kind":"a","cfg":{}}', Json::encode((new Validator())->normalize(['kind' => 'a', 'cfg' => []], $ifThen)));
        self::assertSame('{"kind":"b","cfg":[]}', Json::encode((new Validator())->normalize(['kind' => 'b', 'cfg' => []], $ifThen)));

        $allOf = ['allOf' => [['properties' => ['a' => ['type' => 'object']]], ['properties' => ['b' => ['type' => 'object']]]]];
        self::assertSame('{"a":{},"b":{}}', Json::encode((new Validator())->normalize(['a' => [], 'b' => []], $allOf)));
    }

    public function testNormalizeKeepsStdClassAndUsesTheResolver(): void
    {
        $resolver = static fn (string $uri): ?array => $uri === 'urn:trl:schema:cfg' ? ['type' => 'object', 'properties' => ['inner' => ['type' => 'object']]] : null;
        $schema = ['properties' => ['cfg' => ['$ref' => 'urn:trl:schema:cfg']]];
        $out = (new Validator(null, $resolver))->normalize((object) ['cfg' => ['inner' => []]], $schema);
        self::assertInstanceOf(\stdClass::class, $out);
        self::assertSame('{"cfg":{"inner":{}}}', Json::encode($out));
    }

    public function testNormalizedDataStillValidates(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'maxProperties' => 0]], 'required' => ['a']];
        $out = (new Validator())->normalize(['a' => []], $schema);
        self::assertSame([], (new Validator())->validate($out, $schema));
    }
}
