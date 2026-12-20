<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Template;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Variables;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Resolver;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Typed variables, substitution, scopes, cycles, missing values, escapes. */
#[CoversClass(Variables::class)]
#[CoversClass(Template::class)]
#[CoversClass(Resolver::class)]
final class VariablesTest extends ResolveTestCase
{
	private static function v(string $type, mixed $value, array $extra = []): array
	{
		return ['type' => $type, 'value' => $value] + $extra;
	}

	private function nodes(array $root = [], array $more = []): array
	{
		return [
			'root' => array_replace(['id' => 'root', 'type' => 'section', 'children' => array_keys($more)], $root),
		] + $more;
	}

	public function testAllTypesTypedAndInText(): void
	{
		$vars = [
			's' => self::v('string', 'Пример'),
			'n' => self::v('number', 3900),
			'f' => self::v('number', 12.5),
			'b' => self::v('boolean', true),
			'd' => self::v('datetime', '2026-12-31T18:00:00+07:00'),
			'u' => self::v('url', 'https://wa.me/15550100'),
			'img' => self::v('image', ['attachment' => 15, 'alt' => 'Пляж']),
			'a' => self::v('array', ['x', 'y']),
			'o' => self::v('object', ['phone' => '+1 555 0100', 'deep' => ['k' => 'v']]),
			'r' => self::v('ref', ['kind' => 'landing', 'id' => self::LND2]),
		];
		$content = [
			'text' => '{{var.s}}: {{var.n}} €, {{var.f}}, {{var.b}}, {{ var.o.phone }}, {{var.o.deep.k}}, {{var.a.1}}',
			'n' => ['$var' => 'n'],
			'b' => ['$var' => 'b'],
			'o' => ['$var' => 'o'],
			'a' => ['$var' => 'a.0'],
			'img' => ['$var' => 'img'],
			'r' => ['$var' => 'r'],
			'when' => '{{var.d}}',
			'href' => '{{var.u}}?utm=1',
		];
		$s = $this->resolve(self::doc(['variables' => $vars], $this->nodes([], ['t' => ['id' => 't', 'type' => 'text', 'content' => $content]])));
		$c = $s->doc['tree']['nodes']['t']['content'];
		self::assertSame('Пример: 3900 €, 12.5, true, +1 555 0100, v, y', $c['text']);
		self::assertSame(3900, $c['n']);
		self::assertTrue($c['b']);
		self::assertSame(['phone' => '+1 555 0100', 'deep' => ['k' => 'v']], $c['o']);
		self::assertSame('x', $c['a']);
		self::assertSame(['attachment' => 15, 'alt' => 'Пляж'], $c['img']);
		self::assertSame(['kind' => 'landing', 'id' => self::LND2], $c['r']);
		self::assertSame('2026-12-31T18:00:00+07:00', $c['when']);
		self::assertSame('https://wa.me/15550100?utm=1', $c['href']);
		self::assertSame([], self::codes($s, 'error'));
		self::assertSame(3900, $s->doc['variables']['n'], 'computed variables map holds values');
		self::assertSame(['level' => 'landing', 'id' => self::LND, 'state' => 'own'], $s->sources['/variables/n']);
	}

	/** @return iterable<array{string, mixed}> */
	public static function badTypes(): iterable
	{
		yield ['number', '3900'];
		yield ['boolean', 1];
		yield ['datetime', 'tomorrow'];
		yield ['url', 'javascript:alert(1)'];
		yield ['image', ['id' => 3]];
		yield ['array', ['a' => 1]];
		yield ['object', [1, 2]];
		yield ['ref', ['kind' => 'post', 'id' => '1']];
	}

	#[DataProvider('badTypes')]
	public function testTypeMismatchIsAnError(string $type, mixed $value): void
	{
		$s = $this->resolve(self::doc(['variables' => ['x' => self::v($type, $value)], 'seo' => ['title' => 'a', 'description' => ['$var' => 'x']]]));
		$i = self::issue($s, 'trl_data_variable_type');
		self::assertNotNull($i, $type);
		self::assertSame('/variables/x/value', $i['path']);
		self::assertTrue($i['blocking']);
	}

	public function testScopesLookupFromTheNodeUp(): void
	{
		$this->c->get(Defaults::class)->apply(['data.variables' => ['brand' => self::v('string', 'Example Travel'), 'phone' => self::v('string', 'c')]]);
		$vres = self::rid(5);
		$this->rows->seed($vres, self::PRJ, 'variables', ['variables' => ['phone' => self::v('string', 'p'), 'city' => self::v('string', 'Springfield')]], 'shared', 2);
		$nodes = $this->nodes(['variables' => ['city' => self::v('string', 'Downtown')]], [
			'a' => ['id' => 'a', 'type' => 'text', 'content' => ['t' => '{{var.brand}}/{{var.phone}}/{{var.city}}']],
		]);
		$nodes['a']['variables'] = ['phone' => self::v('string', 'node-{{var.city}}')];
		$s = $this->resolve(self::doc(['uses' => ['resources' => [$vres => []]], 'variables' => ['brand' => self::v('string', 'TR')], 'seo' => ['title' => '{{var.city}} {{var.phone}}']], $nodes));
		self::assertSame('TR/node-Downtown/Downtown', $s->doc['tree']['nodes']['a']['content']['t']);
		self::assertSame('Springfield p', $s->doc['seo']['title'], 'landing scope does not see node variables');
		self::assertSame(['level' => 'project', 'id' => $vres, 'state' => 'inherited', 'revision' => 2], $s->sources['/variables/phone']);
		self::assertSame(['phone' => 'node-Downtown'], $s->doc['tree']['nodes']['a']['variables']);
		self::assertSame('own', $s->sources['/tree/nodes/a/variables/phone']['state']);

		$x = $this->resolver()->explainNode(self::doc(['uses' => ['resources' => [$vres => []]]], $nodes), new \AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext(self::LND, self::PRJ), 'a');
		self::assertSame('Downtown', $x['node']['variables']['city']['value']);
		self::assertSame(['level' => 'node', 'id' => 'root', 'state' => 'inherited'], $x['node']['variables']['city']['source']);
	}

	public function testVariableUsingVariablesAndSystemValues(): void
	{
		$vars = [
			'base' => self::v('number', 3900),
			'price' => self::v('number', ['$var' => 'base']),
			'label' => self::v('string', '{{var.price}} € — {{project.name}}'),
		];
		$s = $this->resolve(self::doc(['variables' => $vars, 'seo' => ['title' => 'Велопрокат', 'og' => ['title' => '{{page.title}}', 'url' => '{{page.url}}', 'x' => '{{var.label}}', 'lang' => '{{page.lang}}', 'id' => ['$var' => 'page.id']]]]));
		$og = $s->doc['seo']['og'];
		self::assertSame('Велопрокат', $og['title']);
		self::assertSame('http://example.test/spring-sale/', $og['url']);
		self::assertSame('3900 € — Пример', $og['x']);
		self::assertSame('ru', $og['lang']);
		self::assertSame(self::LND, $og['id']);
		self::assertSame(3900, $s->doc['variables']['price']);
	}

	public function testCycleAndDepth(): void
	{
		$vars = ['a' => self::v('string', '{{var.b}}'), 'b' => self::v('string', 'x{{var.c}}'), 'c' => self::v('string', '{{var.a}}'), 'self' => self::v('string', '{{var.self}}')];
		$s = $this->resolve(self::doc(['variables' => $vars, 'seo' => ['title' => '[{{var.a}}]', 'description' => '{{var.self}}']]));
		$i = self::issue($s, 'trl_data_variable_cycle');
		self::assertNotNull($i);
		self::assertTrue($i['blocking']);
		self::assertSame(['a', 'b', 'c', 'a'], $i['cycle']);
		self::assertSame('/variables/a/value', $i['path']);
		self::assertCount(2, array_filter($s->issues, static fn (array $x): bool => $x['code'] === 'trl_data_variable_cycle'));

		$deep = [];
		for ($k = 0; $k < 40; $k++) {
			$deep["v{$k}"] = self::v('string', '{{var.v' . ($k + 1) . '}}');
		}
		$deep['v40'] = self::v('string', 'end');
		$s = $this->resolve(self::doc(['variables' => $deep, 'seo' => ['title' => '{{var.v0}}']]));
		self::assertContains('trl_data_variable_depth', self::codes($s));
	}

	public function testExpansionBudgetStopsExponentialGrowth(): void
	{
		// text: every level doubles the string (2^20 × 16 bytes without the limit)
		$vars = [];
		for ($k = 0; $k < 20; $k++) {
			$vars["v{$k}"] = self::v('string', '{{var.v' . ($k + 1) . '}}{{var.v' . ($k + 1) . '}}');
		}
		$vars['v20'] = self::v('string', str_repeat('x', 16));
		$s = $this->resolve(self::doc(['variables' => $vars, 'seo' => ['title' => 'T', 'description' => '{{var.v0}}']]));
		$i = self::issue($s, 'trl_data_expansion_limit');
		self::assertNotNull($i, 'the limit is an error');
		self::assertTrue($i['blocking']);
		self::assertNotNull($i['path']);
		self::assertLessThanOrEqual(\AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Run::MAX_STRING, strlen((string) ($s->doc['seo']['description'] ?? '')), 'the oversized value is dropped');
		self::assertCount(1, array_filter($s->issues, static fn (array $x): bool => $x['code'] === 'trl_data_expansion_limit'), 'reported once');

		// typed: arrays of arrays (2^22 leaves without the limit), also when nothing on the page uses them
		$vars = [];
		for ($k = 0; $k < 22; $k++) {
			$vars["a{$k}"] = self::v('array', [['$var' => 'a' . ($k + 1)], ['$var' => 'a' . ($k + 1)]]);
		}
		$vars['a22'] = self::v('array', ['leaf']);
		$s = $this->resolve(self::doc(['variables' => $vars, 'seo' => ['title' => 'T']]));
		self::assertContains('trl_data_expansion_limit', self::codes($s, 'error'));
		self::assertLessThan(16 << 20, strlen((string) json_encode($s->doc['variables'])));
	}

	public function testMissingDisabledAndDefaults(): void
	{
		$this->c->get(Defaults::class)->apply(['data.variables' => ['promo' => self::v('string', 'SALE')]]);
		$nodes = $this->nodes([], [
			't' => ['id' => 't', 'type' => 'text', 'content' => ['a' => 'x{{var.nope}}y', 'b' => ['$var' => 'nope'], 'c' => ['$var' => 'nope', '$default' => 0], 'd' => '[{{var.promo}}]', 'e' => ['$var' => 'promo', '$default' => 'none'], 'f' => '{{var.obj.missing}}']],
		]);
		$s = $this->resolve(self::doc(['variables' => ['promo' => ['$off' => true], 'obj' => self::v('object', ['k' => 1])]], $nodes));
		$c = $s->doc['tree']['nodes']['t']['content'];
		self::assertSame('xy', $c['a']);
		self::assertArrayNotHasKey('b', $c, 'a missing typed value is removed');
		self::assertSame(0, $c['c']);
		self::assertSame('[]', $c['d'], 'disabled → nothing inserted');
		self::assertSame('none', $c['e']);
		$missing = self::issue($s, 'trl_data_variable_missing');
		self::assertSame('/tree/nodes/t/content/a', $missing['path']);
		self::assertTrue($missing['blocking']);
		self::assertContains('trl_data_variable_disabled', self::codes($s, 'warning'));
		self::assertContains('trl_data_variable_path', self::codes($s, 'error'));
		self::assertNull($s->doc['variables']['promo']);
		self::assertSame('disabled', $s->sources['/variables/promo']['state']);
	}

	public function testUnusedProblemsAreNotErrors(): void
	{
		$s = $this->resolve(self::doc(['variables' => ['unused' => ['type' => 'string'], 'loop' => self::v('string', '{{var.loop}}')]]));
		self::assertSame([], self::codes($s, 'error'), 'values nobody uses do not block');
		self::assertNull($s->doc['variables']['unused']);
	}

	public function testEscapesAndLiteralZones(): void
	{
		$doc = self::doc([
			'variables' => ['x' => self::v('string', 'X')],
			'styles' => ['custom_css' => '.a::after{content:"{{var.x}}"}', 'rules' => []],
			'jsonld' => ['graph' => [['$$type' => 'literal', 't' => '\{{var.x}} = {{var.x}}']]],
			'route' => ['path' => '/{{var.x}}/'],
		]);
		$s = $this->resolve($doc);
		self::assertSame('.a::after{content:"{{var.x}}"}', $s->doc['styles']['custom_css']);
		self::assertSame(['$type' => 'literal', 't' => '{{var.x}} = X'], $s->doc['jsonld']['graph'][0]);
		self::assertSame('/{{var.x}}/', $s->doc['route']['path']);
	}

	public function testNoSubstitutionFilterAndValueCheck(): void
	{
		add_filter(Resolver::NO_SUBSTITUTION_FILTER, static fn (array $p): array => [...$p, '/seo/raw']);
		add_filter(Resolver::VALUE_CHECK_FILTER, static function (array $issues, string $path, mixed $value): array {
			if (str_contains($path, '/style/') && is_string($value) && !preg_match('/^\d+px$/', $value)) {
				$issues[] = ['level' => 'error', 'code' => 'trl_style_invalid_value', 'message' => 'Bad CSS length.', 'path' => $path];
			}
			return $issues;
		}, 10, 3);
		$nodes = $this->nodes([], ['b' => ['id' => 'b', 'type' => 'box', 'style' => ['base' => ['padding' => '{{var.pad}}', 'margin' => '{{var.m}}']]]]);
		$s = $this->resolve(self::doc(['variables' => ['pad' => self::v('string', '8px'), 'm' => self::v('string', '8px; color:red')], 'seo' => ['title' => 't', 'raw' => '{{var.pad}}']], $nodes));
		$style = $s->doc['tree']['nodes']['b']['style']['base'];
		self::assertSame('8px', $style['padding']);
		self::assertArrayNotHasKey('margin', $style, 'a value rejected by the check is removed');
		self::assertSame('/tree/nodes/b/style/base/margin', self::issue($s, 'trl_style_invalid_value')['path']);
		self::assertSame('{{var.pad}}', $s->doc['seo']['raw']);
	}

	public function testParamOutsideComponentIsAnError(): void
	{
		$s = $this->resolve(self::doc(['seo' => ['title' => '{{param.x}}', 'k' => ['$param' => 'x']]]));
		self::assertContains('trl_data_param_outside_component', self::codes($s, 'error'));
		self::assertArrayNotHasKey('k', $s->doc['seo']);
	}

	public function testImageInTextUsesMediaUrl(): void
	{
		$this->c->instance(\AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface::class, new class implements \AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface {
			public function attachment(int $id): ?array
			{
				return ['id' => $id, 'url' => "https://site.example/u/{$id}.jpg", 'alt' => 'media alt', 'width' => 800, 'height' => 600];
			}

			public function imageHtml(array $ref, array $options, \AsiaDevTeam\LandingBuilder\Core\Render\RenderContext $ctx): string
			{
				throw new \LogicException('not used in this test');
			}

			public function imageUrl(array|int $ref, array $variant = []): ?array
			{
				throw new \LogicException('not used in this test');
			}
			public function findBySha256(string $sha256): ?int
			{
				return null;
			}

			public function importFile(string $bytes, string $filename, array $fields): int
			{
				throw new \LogicException('not used in this test');
			}

			public function bindProject(int $id, string $projectId): void
			{
			}
		});
		$s = $this->resolve(self::doc(['variables' => ['hero' => self::v('image', ['attachment' => 7, 'alt' => 'own alt'])], 'seo' => ['title' => 't', 'og' => ['image' => '{{var.hero}}', 'w' => ['$var' => 'hero.width'], 'alt' => '{{var.hero.alt}}']]]));
		self::assertSame('https://site.example/u/7.jpg', $s->doc['seo']['og']['image']);
		self::assertSame(800, $s->doc['seo']['og']['w']);
		self::assertSame('own alt', $s->doc['seo']['og']['alt']);
	}
}
