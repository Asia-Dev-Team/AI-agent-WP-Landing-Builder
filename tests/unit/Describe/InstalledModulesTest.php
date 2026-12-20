<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Describe\DescribeModule;
use AsiaDevTeam\LandingBuilder\Describe\Examples;
use AsiaDevTeam\LandingBuilder\Describe\OpenApi\Builder;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Support\OpenApiCheck;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Describe\Support\DescribeTestCase;

/**
 * Самоописание всей установки: все модули, что есть в дереве, вместе (как Plugin::boot() + rest_api_init).
 * OpenAPI описывает каждый маршрут реестра и проходит проверку структуры, все схемы разрешаются, примеры
 * проходят установленные схемы, ссылки GET / ведут на реестры модулей.
 * Падение здесь — расхождение модулей с контрактом самоописания (в сообщении — что именно).
 */
#[CoversClass(Builder::class)]
#[CoversClass(Examples::class)]
#[CoversClass(DescribeModule::class)]
final class InstalledModulesTest extends DescribeTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->loadModules(self::allModules());
		$this->registerControllers();
	}

	public function testOpenApiDescribesEveryRouteAndPassesTheCheck(): void
	{
		$raw = $this->c->get(Builder::class)->build();
		$doc = self::json($raw);
		self::assertSame([], OpenApiCheck::run($raw), 'OpenAPI problems');
		$ops = 0;
		foreach ($this->c->get(Routes::class)->all() as $r) {
			foreach ($r['methods'] as $m) {
				self::assertArrayHasKey(strtolower($m), $doc['paths'][$r['template']] ?? [], "{$m} {$r['template']} is described");
				$ops++;
			}
		}
		$described = 0;
		foreach ($doc['paths'] as $item) {
			$described += count($item);
		}
		self::assertSame($ops, $described, 'one operation per route and method');
		self::assertSame($this->c->get(SchemaRegistry::class)->names(), array_keys($doc['components']['schemas']), 'every JSON Schema is a component');
		self::assertContains('describe', $this->loaded);
	}

	public function testEverySchemaNamedByARouteIsRegistered(): void
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		$missing = [];
		foreach ($this->c->get(Routes::class)->all() as $r) {
			foreach (['request', 'response'] as $k) {
				if (is_string($r[$k] ?? null) && !$schemas->has($r[$k])) {
					$missing[] = implode(',', $r['methods']) . ' ' . $r['template'] . " {$k}: {$r[$k]}";
				}
			}
		}
		self::assertSame([], $missing);
	}

	public function testEveryRegisteredSchemaBuildsAndItsReferencesResolve(): void
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		$resolve = $schemas->resolver();
		$broken = [];
		foreach ($schemas->names() as $name) {
			$walk = static function (mixed $node) use (&$walk, &$broken, $resolve, $name): void {
				if (!is_array($node)) {
					return;
				}
				foreach ($node as $k => $v) {
					if ($k === '$ref' && is_string($v) && str_starts_with($v, SchemaRegistry::ID_PREFIX) && $resolve($v) === null) {
						$broken[] = "{$name}: {$v}";
					}
					$walk($v);
				}
			};
			$walk($schemas->get($name));
		}
		self::assertSame([], $broken);
	}

	public function testExamplesPassTheInstalledSchemas(): void
	{
		$items = $this->c->get(Examples::class)->all();
		self::assertNotEmpty($items);
		$bad = [];
		foreach ($items as $ex) {
			if ($ex['available'] && $ex['valid'] !== true) {
				$bad[] = $ex['id'] . ': ' . json_encode($ex['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			}
		}
		self::assertSame([], $bad);
		$ids = array_column($items, 'id');
		foreach (['project-create', 'landing-create-full', 'landing-json-patch', 'batch-project-and-landing', 'defaults-patch'] as $id) {
			self::assertContains($id, $ids);
		}
		$full = $items[array_search('landing-create-full', $ids, true)];
		self::assertTrue($full['available']);
		self::assertSame('POST /landings', $full['route']);
		// the tree of the full landing also passes the integrity filter of the components module
		if (class_exists(\AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator::class) && $this->c->has(\AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator::class)) {
			$doc = $this->c->get(Document::class)->upgrade($full['value']['document']);
			$errors = $this->c->get(\AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator::class)->filter([], $doc, null);
			self::assertSame([], $errors, 'tree integrity of the full landing example');
		}
	}

	public function testExamplesRouteFiltersAndReportsUnknownIds(): void
	{
		$r = $this->dispatch('GET', '/registry/examples', ['entity' => 'project']);
		self::assertSame(200, $r->get_status());
		$data = self::json($r->get_data());
		self::assertNotEmpty($data);
		self::assertSame(['project'], array_values(array_unique(array_column($data, 'entity'))));
		self::assertSame(404, $this->dispatch('GET', '/registry/examples', ['id' => 'nope'])->get_status());
	}

	public function testRootIndexGetsLinksToTheSelfDescription(): void
	{
		$response = $this->dispatch('GET', '/');
		$request = new \WP_REST_Request('GET', '/' . Controller::NS);
		$response = DescribeModule::rootLinks($this->c, $response, $request);
		$links = $response->get_data()['links'];
		self::assertSame('http://example.test/wp-json/ai-landing/v1/openapi', $links['openapi'], 'the core link is kept');
		self::assertSame('http://example.test/wp-json/ai-landing/v1/registry/examples', $links['examples']);
		foreach (DescribeModule::REGISTRIES as $n => $path) {
			self::assertSame('http://example.test/wp-json/ai-landing/v1' . $path, $links[$n] ?? null, "link {$n}: served by its module");
		}
		// other routes and other methods are not touched
		$other = DescribeModule::rootLinks($this->c, new \WP_REST_Response(['links' => []]), new \WP_REST_Request('GET', '/' . Controller::NS . '/defaults'));
		self::assertSame(['links' => []], $other->get_data());
		$post = DescribeModule::rootLinks($this->c, new \WP_REST_Response(['links' => []]), new \WP_REST_Request('POST', '/' . Controller::NS));
		self::assertSame(['links' => []], $post->get_data());
	}

	/** Every "?x=" a summary mentions is a declared query parameter (or a common one). */
	public function testQueryParametersOfTheSummariesAreDeclared(): void
	{
		$common = ['dry_run', 'page', 'per_page', 'if_match'];
		$bad = [];
		foreach ($this->c->get(Routes::class)->all() as $r) {
			preg_match_all('/[?&]([a-z_]+)=/', (string) $r['summary'] . ' ' . (string) $r['description'], $m);
			$declared = array_map('strval', array_keys((array) $r['query']));
			preg_match_all('/\{([^}]+)\}/', (string) $r['template'], $p);
			foreach (array_unique($m[1]) as $name) {
				$allowed = in_array($name, $common, true) || in_array($name, $declared, true) || in_array($name, $p[1], true)
					|| ($name === 'id' && in_array('DELETE', $r['methods'], true));
				if (!$allowed) {
					$bad[] = implode(',', $r['methods']) . ' ' . $r['template'] . ': ?' . $name;
				}
			}
		}
		self::assertSame([], $bad);
	}

	public function testChecksOfRequestBodiesAndExamples(): void
	{
		$doc = self::json($this->c->get(Builder::class)->build());
		$landing = $doc['paths']['/landings']['post']['requestBody']['content']['application/json'];
		self::assertArrayHasKey('landing-create-full', $landing['examples']);
		$patch = $doc['paths']['/landings/{id}']['patch']['requestBody']['content'];
		self::assertArrayHasKey('landing-json-patch', $patch['application/json-patch+json']['examples']);
		self::assertArrayHasKey('landing-merge-patch', $patch['application/json']['examples']);
		self::assertSame(['multipart/form-data', 'application/octet-stream', 'application/json'], array_keys($doc['paths']['/media/upload']['post']['requestBody']['content']));
		self::assertArrayNotHasKey('application/json-patch+json', $doc['paths']['/defaults']['patch']['requestBody']['content']);
		self::assertNotContains('#/components/parameters/Idempotency-Key', array_column($doc['paths']['/landings/{landing}/preview-links']['post']['parameters'], '$ref'), 'preview links are not idempotent');
		$run = array_column($doc['paths']['/jobs/{id}/run']['post']['parameters'], '$ref');
		self::assertNotContains('#/components/parameters/If-Match', $run);
	}

	public function testTheFullDocumentStaysWithinAReasonableSize(): void
	{
		$json = (string) json_encode($this->c->get(Builder::class)->build(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		self::assertLessThan(4 * 1024 * 1024, strlen($json), 'GET /openapi must stay of a reasonable size');
	}
}
