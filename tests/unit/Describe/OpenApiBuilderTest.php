<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Describe\DescribeController;
use AsiaDevTeam\LandingBuilder\Describe\DescribeModule;
use AsiaDevTeam\LandingBuilder\Describe\OpenApi\Builder;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Support\OpenApiCheck;
use AsiaDevTeam\LandingBuilder\Describe\OpenApi\SchemaExport;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Fixture\SampleController;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Support\DescribeTestCase;

/**
 * Генератор OpenAPI на маршрутах ядра и маршрутах-образцах: каждый маршрут реестра Api\Routes описан,
 * метаданные route() (шаблон, параметры, summary, tags, схемы, query, batch/dry_run/confirm/idempotent) переходят
 * в документ, общие параметры и ответы подключаются по виду операции, примеры — в тела запросов, документ
 * проходит проверку структуры; пробелы реестра (нет схем, повтор пути) попадают в x-trl-route-problems.
 */
#[CoversClass(Builder::class)]
#[CoversClass(DescribeController::class)]
#[CoversClass(DescribeModule::class)]
final class OpenApiBuilderTest extends DescribeTestCase
{
	private SampleController $sample;

	protected function setUp(): void
	{
		parent::setUp();
		$s = $this->c->get(SchemaRegistry::class);
		$s->add('widget', ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'revision' => ['type' => 'integer'], 'parts' => ['$ref' => '#/$defs/parts']], '$defs' => ['parts' => ['type' => 'array', 'items' => ['$ref' => 'urn:trl:schema:widget-part']]]]);
		$s->add('widget-patch', ['type' => ['object', 'array'], 'description' => 'Merge Patch or JSON Patch.']);
		$s->add('box-upload', ['type' => 'object', 'x-trl-content-types' => ['multipart/form-data', 'application/octet-stream'], 'properties' => ['filename' => ['type' => 'string']]]);
		$s->add('widget-part', ['type' => 'object', 'properties' => []]);
		$s->add('widget-create', ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string'], 'extra' => []]]);
		$this->loadModules([DescribeModule::class]);
		$this->sample = new SampleController($this->c);
	}

	/** The document as a client decodes it (objects → arrays); $raw — the builder output (for Check: {} stays an object). */
	private function build(?array &$raw = null): array
	{
		$this->sample->register();
		$this->registerControllers(); // RootController comes from CoreModule, DescribeController from DescribeModule
		$raw = $this->c->get(Builder::class)->build();
		return self::json($raw);
	}

	public function testEveryRouteOfTheRegistryIsDescribedAndTheDocumentPassesTheCheck(): void
	{
		$doc = $this->build($raw);
		self::assertSame([], OpenApiCheck::run($raw));
		self::assertSame('3.1.0', $doc['openapi']);
		self::assertSame(TRL_VERSION, $doc['info']['version']);
		self::assertSame(TRL_API_VERSION, $doc['info']['x-trl-api-version']);
		self::assertSame(TRL_FORMAT_VERSION, $doc['info']['x-trl-format-version']);
		foreach ($this->c->get(Routes::class)->all() as $r) {
			foreach ($r['methods'] as $m) {
				self::assertArrayHasKey(strtolower($m), $doc['paths'][$r['template']] ?? [], "{$m} {$r['template']}");
			}
		}
		self::assertSame([['url' => 'http://example.test/wp-json/ai-landing/v1', 'description' => 'The API as the agent reaches it (the agent door).']], $doc['servers'], 'describe.agent_base_url empty: this site');
		// every schema of the registry is a component
		self::assertSame($this->c->get(SchemaRegistry::class)->names(), array_keys($doc['components']['schemas']));
		self::assertArrayHasKey('trl_revision_conflict', $doc['x-trl-errors']);
		self::assertSame(429, $doc['x-trl-errors']['ai_agent_access_rate']['status']);
	}

	public function testPathParametersQueryHintsAndListPaging(): void
	{
		$doc = $this->build();
		$list = $doc['paths']['/widgets']['get'];
		self::assertSame('get_widgets', $list['operationId']);
		self::assertSame(['widgets'], $list['tags']);
		self::assertTrue($list['x-trl-list']);
		$params = self::params($doc, $list);
		self::assertSame(['type' => 'string'], $params['query:search']['schema']);
		self::assertSame('substring of the name', $params['query:search']['description']);
		self::assertSame(['enum' => ['red', 'blue']], $params['query:color']['schema'], 'a schema hint is the parameter schema');
		self::assertSame(100, $params['query:per_page']['schema']['maximum']);
		self::assertArrayHasKey('query:page', $params);
		self::assertArrayNotHasKey('query:search', array_filter($params, static fn (array $p): bool => $p['name'] === 'page'), 'page/per_page are the common parameters');
		$ok = $list['responses']['200'];
		self::assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/widget']], $ok['content']['application/json']['schema']);
		self::assertArrayHasKey('X-WP-Total', $ok['headers']);

		$one = $doc['paths']['/widgets/{id}']['get'];
		$p = self::params($doc, $one);
		self::assertSame(['type' => 'string', 'pattern' => '^(?:wdg_[0-9a-z]{4})$'], $p['path:id']['schema']);
		self::assertTrue($p['path:id']['required']);
		self::assertSame('Longer text.', $one['description']);
		self::assertSame(['$ref' => '#/components/schemas/widget'], $one['responses']['200']['content']['application/json']['schema']);
		self::assertArrayHasKey('ETag', $one['responses']['200']['headers']);
		self::assertSame(['$ref' => '#/components/responses/Error'], $one['responses']['4XX']);
		self::assertArrayNotHasKey('query:page', $p, 'not a list');
	}

	public function testWritesGetTheCommonParametersByTheirFlags(): void
	{
		$doc = $this->build();
		$create = $doc['paths']['/widgets']['post'];
		$p = self::params($doc, $create);
		self::assertArrayHasKey('query:dry_run', $p, 'tx route: universal dry run');
		self::assertArrayHasKey('header:idempotency-key', $p);
		self::assertArrayHasKey('header:x-trl-actor', $p);
		self::assertArrayNotHasKey('header:if-match', $p, 'the summary does not ask for If-Match');
		self::assertArrayHasKey('Location', $create['responses']['2XX']['headers']);
		self::assertArrayHasKey('ETag', $create['responses']['2XX']['headers'], 'an entity with a revision');
		self::assertSame(['$ref' => '#/components/responses/RetryLater'], $create['responses']['429']);
		self::assertTrue($create['requestBody']['required']);
		self::assertSame(['$ref' => '#/components/schemas/widget-create'], $create['requestBody']['content']['application/json']['schema']);
		self::assertArrayHasKey('2XX', $create['responses']);
		self::assertTrue($create['x-trl-batch']);
		self::assertTrue($create['x-trl-dry-run']);

		$patch = $doc['paths']['/widgets/{id}']['patch'];
		$p = self::params($doc, $patch);
		self::assertTrue($p['header:if-match']['required'] === false && isset($p['query:if_match']));
		self::assertSame(['type' => 'array', 'items' => ['type' => 'object']], $patch['requestBody']['content']['application/json-patch+json']['schema'], 'no json-patch schema without the data module');
		self::assertSame(['$ref' => '#/components/schemas/widget-patch'], $patch['requestBody']['content']['application/json']['schema']);
		self::assertSame(['$ref' => '#/components/schemas/widget-patch'], $patch['requestBody']['content']['application/merge-patch+json']['schema']);
		$defaults = $doc['paths']['/defaults']['patch']['requestBody']['content'];
		self::assertArrayNotHasKey('application/json-patch+json', $defaults, 'defaults-patch is an object: only Merge Patch');
		self::assertSame(['api.per_page_default' => 50], $defaults['application/json']['examples']['defaults-patch']['value'], 'checked example of the route');

		$delete = $doc['paths']['/widgets/{id}']['delete'];
		$p = self::params($doc, $delete);
		self::assertTrue($p['header:x-agent-confirm']['required']);
		self::assertTrue($p['query:id']['required']);
		self::assertArrayHasKey('header:if-match', $p);
		self::assertSame('id', $delete['x-trl-confirm']);
		self::assertArrayNotHasKey('ETag', $delete['responses']['200']['headers'] ?? []);

		$remove = $doc['paths']['/boxes/{box}/widgets/{wid}']['delete'];
		self::assertSame('wid', $remove['x-trl-confirm']);
		self::assertArrayNotHasKey('header:if-match', self::params($doc, $remove));
		self::assertStringContainsString('X-Agent-Confirm: <wid>', $remove['description']);

		$upload = $doc['paths']['/boxes/{box}/upload']['post'];
		$p = self::params($doc, $upload);
		self::assertArrayNotHasKey('query:dry_run', $p, 'tx = false without own dry run: dry_run answers 400');
		self::assertArrayHasKey('header:if-match', $p, 'the summary asks for If-Match');
		self::assertSame(['multipart/form-data', 'application/octet-stream'], array_keys($upload['requestBody']['content']));
		self::assertSame('file', $upload['requestBody']['content']['multipart/form-data']['schema']['required'][0]);
		self::assertFalse($upload['x-trl-batch']);
		self::assertFalse($upload['x-trl-dry-run']);
		self::assertStringContainsString('Not available inside POST /batch', $upload['description']);
		self::assertTrue($upload['requestBody']['required']);

		$scanOp = $doc['paths']['/boxes/{box}/scan']['post'];
		$scan = self::params($doc, $scanOp);
		self::assertArrayHasKey('query:dry_run', $scan, 'own dry run');
		self::assertArrayNotHasKey('header:idempotency-key', $scan, 'idempotent: false');
		self::assertArrayNotHasKey('header:if-match', $scan);
		self::assertFalse($scanOp['requestBody']['required'], 'no-body');
		self::assertStringContainsString('Idempotency-Key is not applied', $scanOp['description']);
		self::assertArrayNotHasKey('x-trl-tx', $scanOp);
		self::assertArrayNotHasKey('x-trl-request-schema', $scanOp);
		$batch = $doc['paths']['/batch']['post']['requestBody']['content']['application/json'];
		self::assertArrayHasKey('batch-project-and-landing', $batch['examples']);
	}

	public function testSchemasAreRewrittenToDocumentReferences(): void
	{
		$doc = $this->build($raw);
		$w = $doc['components']['schemas']['widget'];
		self::assertArrayNotHasKey('$id', $w);
		self::assertSame('#/components/schemas/widget/$defs/parts', $w['properties']['parts']['$ref']);
		self::assertSame('#/components/schemas/widget-part', $w['$defs']['parts']['items']['$ref']);
		self::assertInstanceOf(\stdClass::class, $raw['components']['schemas']['widget-part']['properties'], 'empty map → {}');
		self::assertInstanceOf(\stdClass::class, $raw['components']['schemas']['widget-create']['properties']['extra'], 'empty schema [] → {}');
		self::assertSame('{}', json_encode($raw['components']['schemas']['widget-create']['properties']['extra']));
		// the registry keeps its URN form
		self::assertSame('urn:trl:schema:widget-part', $this->c->get(SchemaRegistry::class)->get('widget')['$defs']['parts']['items']['$ref']);
	}

	public function testProblemsOfTheRegistryAreReported(): void
	{
		$this->sample->withMissingSchema = true;
		$this->sample->withDuplicate = true;
		$this->build($raw);
		$doc = self::json($raw);
		$problems = OpenApiCheck::run($raw);
		$has = static fn (string $needle): bool => array_filter($problems, static fn (string $p): bool => str_contains($p, $needle)) !== [];
		self::assertTrue($has('"no-such-schema" is not registered'));
		self::assertTrue($has('Path /widgets/{wid} is the same as /widgets/{id}'), 'other parameter names, any method');
		self::assertTrue($has('POST /bare: no response schema'));
		self::assertTrue($has('POST /bare: no request schema'));
		self::assertSame('A widget.', $doc['paths']['/widgets/{id}']['get']['summary'], 'the first registration wins');
		self::assertArrayNotHasKey('/widgets/{wid}', $doc['paths']);
	}

	public function testUnresolvedSchemaReferenceIsDroppedAndReported(): void
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		$schemas->add('dangling', ['type' => 'object', 'properties' => ['x' => ['$ref' => 'urn:trl:schema:absent#/x']]]);
		$schemas->add('anchored', ['type' => 'object', 'properties' => ['y' => ['$ref' => '#name'], 'z' => ['$id' => 'urn:x', 'type' => 'string']]]);
		$doc = $this->build($raw);
		self::assertEqualsCanonicalizing(['anchored: #name', 'dangling: urn:trl:schema:absent#/x'], $doc['x-trl-unresolved-refs'], 'a missing schema and an anchor (no document-local form)');
		self::assertSame('urn:trl:schema:absent#/x', $doc['components']['schemas']['dangling']['properties']['x']['x-trl-unresolved-ref']);
		self::assertArrayNotHasKey('$id', $doc['components']['schemas']['anchored']['properties']['z'], 'nested $id removed');
		self::assertEqualsCanonicalizing(['unresolved schema reference anchored: #name', 'unresolved schema reference dangling: urn:trl:schema:absent#/x'], OpenApiCheck::run($raw));
	}

	public function testOpenApiRouteServesTheDocument(): void
	{
		$this->build();
		$r = $this->dispatch('GET', '/openapi');
		self::assertSame(200, $r->get_status());
		$full = self::json($r->get_data());
		self::assertSame('3.1.0', $full['openapi']);
		self::assertArrayHasKey('/openapi', $full['paths']);
		self::assertArrayHasKey('/registry/examples', $full['paths']);
	}

	public function testTheAgentDoorIsTheFirstServerAndTheBaseOfTheLinks(): void
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		$defaults = new \AsiaDevTeam\LandingBuilder\Core\Defaults($schemas);
		$defaults->define(Builder::BASE_URL_KEY, 'https://door.example/wp-json/ai-landing/v1/', ['type' => 'string'], 'test', 'describe', true);
		self::assertSame('https://door.example/wp-json/ai-landing/v1', Builder::baseUrl($defaults));
		$doc = (new Builder($this->c->get(Routes::class), $schemas, $defaults))->build();
		self::assertSame('https://door.example/wp-json/ai-landing/v1', $doc['servers'][0]['url']);
		self::assertSame('http://example.test/wp-json/ai-landing/v1', $doc['servers'][1]['url']);
		self::assertDoesNotMatchRegularExpression('~https?://\d~', $doc['info']['description'], 'no IP addresses in the guide');
	}

	public function testOperationIdsAreUnique(): void
	{
		self::assertSame('get_root', Builder::operationId('GET', '/'));
		self::assertSame('post_landings_landing_components_id_move', Builder::operationId('POST', '/landings/{landing}/components/{id}/move'));
		self::assertSame('#/components/schemas/x/$defs/y', SchemaExport::ref('x', '/$defs/y'));
	}

	/** @return array<string, array> "in:name" (header names in lower case) => resolved parameter */
	private static function params(array $doc, array $op): array
	{
		$out = [];
		foreach ($op['parameters'] ?? [] as $p) {
			if (isset($p['$ref'])) {
				$p = $doc['components']['parameters'][substr($p['$ref'], strlen('#/components/parameters/'))];
			}
			$out[$p['in'] . ':' . ($p['in'] === 'header' ? strtolower($p['name']) : $p['name'])] = $p;
		}
		return $out;
	}
}
