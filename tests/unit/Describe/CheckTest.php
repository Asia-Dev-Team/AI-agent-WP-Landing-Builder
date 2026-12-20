<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Support\OpenApiCheck;

/** Проверка структуры OpenAPI 3.1: исправный документ проходит, каждое нарушение находится и названо. */
#[CoversNothing]
final class CheckTest extends TestCase
{
	private static function doc(): array
	{
		return [
			'openapi' => '3.1.0',
			'info' => ['title' => 'T', 'version' => '1'],
			'paths' => [
				'/a/{id}' => [
					'get' => [
						'operationId' => 'get_a',
						'parameters' => [
							['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
							['$ref' => '#/components/parameters/q'],
						],
						'responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/A']]]], '4XX' => ['$ref' => '#/components/responses/E']],
					],
				],
			],
			'components' => [
				'schemas' => ['A' => ['type' => 'object', 'properties' => ['b' => true, 'c' => ['$ref' => '#/components/schemas/A/properties/b']]]],
				'parameters' => ['q' => ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]],
				'responses' => ['E' => ['description' => 'Error']],
			],
		];
	}

	public function testValidDocumentPasses(): void
	{
		self::assertSame([], OpenApiCheck::run(self::doc()));
	}

	public function testBrokenDocumentsAreReported(): void
	{
		$cases = [
			'openapi must be "3.1.x"' => static function (array &$d): void { $d['openapi'] = '3.0.3'; },
			'info.title and info.version' => static function (array &$d): void { unset($d['info']['version']); },
			'$ref #/components/schemas/Nope does not resolve' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['responses']['200']['content']['application/json']['schema'] = ['$ref' => '#/components/schemas/Nope']; },
			'path parameter {id} is not described' => static function (array &$d): void { array_shift($d['paths']['/a/{id}']['get']['parameters']); },
			'path parameter "x" is not in the path template' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['parameters'][] = ['name' => 'x', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]; },
			'must be required' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['parameters'][0]['required'] = false; },
			'responses must be a non-empty object' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['responses'] = new \stdClass(); },
			'bad response key "2xx"' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['responses']['2xx'] = ['description' => 'x']; },
			'description is required' => static function (array &$d): void { unset($d['components']['responses']['E']['description']); },
			'operationId "get_a" is also used' => static function (array &$d): void { $d['paths']['/b'] = ['post' => ['operationId' => 'get_a', 'responses' => ['200' => ['description' => 'x']]]]; },
			'identical up to parameter names' => static function (array &$d): void { $d['paths']['/a/{other}'] = ['get' => ['parameters' => [['name' => 'other', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'responses' => ['200' => ['description' => 'x']]]]; },
			'a schema must be an object or a boolean' => static function (array &$d): void { $d['components']['schemas']['A']['properties']['b'] = [['type' => 'string']]; },
			'unknown type "text"' => static function (array &$d): void { $d['components']['schemas']['A']['type'] = 'text'; },
			'listed twice' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['parameters'][] = ['name' => 'Q', 'in' => 'query', 'schema' => ['type' => 'string']]; $d['paths']['/a/{id}']['get']['parameters'][] = ['name' => 'Q', 'in' => 'query', 'schema' => ['type' => 'string']]; },
			'requestBody needs a non-empty content' => static function (array &$d): void { $d['paths']['/a/{id}']['get']['requestBody'] = ['content' => new \stdClass()]; },
			'bad name "a b"' => static function (array &$d): void { $d['components']['schemas']['a b'] = true; },
			'unresolved schema reference x: urn:trl:schema:y' => static function (array &$d): void { $d['x-trl-unresolved-refs'] = ['x: urn:trl:schema:y']; },
			'cannot be encoded as JSON' => static function (array &$d): void { $d['info']['title'] = "\xB1\x31"; },
		];
		foreach ($cases as $expected => $break) {
			$d = self::doc();
			$break($d);
			$problems = OpenApiCheck::run($d);
			self::assertNotEmpty(array_filter($problems, static fn (string $p): bool => str_contains($p, $expected)), "{$expected}: " . implode(' | ', $problems));
		}
	}

	public function testHeaderParametersCompareCaseInsensitively(): void
	{
		$d = self::doc();
		$d['paths']['/a/{id}']['get']['parameters'][] = ['name' => 'If-Match', 'in' => 'header', 'schema' => ['type' => 'string']];
		$d['paths']['/a/{id}']['get']['parameters'][] = ['name' => 'if-match', 'in' => 'header', 'schema' => ['type' => 'string']];
		self::assertNotEmpty(array_filter(OpenApiCheck::run($d), static fn (string $p): bool => str_contains($p, 'listed twice')));
	}
}
