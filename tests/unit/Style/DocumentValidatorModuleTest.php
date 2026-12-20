<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use AsiaDevTeam\LandingBuilder\Core\Contracts\StyleCompilerInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Style\DocumentValidator;
use AsiaDevTeam\LandingBuilder\Style\StyleModule;
use AsiaDevTeam\LandingBuilder\Style\StyleValidator;
use AsiaDevTeam\LandingBuilder\Tests\Style\Support\StyleTestCase;

/** Проверка документа при сохранении, схемы, регистрация модуля, справочник /registry/styles. */
final class DocumentValidatorModuleTest extends StyleTestCase
{
	private function errors(array $doc): array
	{
		return $this->c->get(DocumentValidator::class)->validate($doc);
	}

	public function testBlockingErrorsWithPaths(): void
	{
		$doc = [
			'tokens' => ['brand' => 'url(https://evil.example/x)', 'group' => ['ok' => '#fff', 'bad' => '{x}']],
			'tree' => ['nodes' => ['hero' => ['style' => [
				'base' => ['width' => '10', 'color' => '{{var.brand}}', 'margin' => ['$var' => 'm']],
				'states' => ['hover' => ['colr' => 'red']],
				'bp' => ['md' => ['base' => ['padding' => '-1px']]],
				'media' => [['query' => '(orientation: diagonal)', 'base' => ['color' => 'red']]],
			], 'tokens' => ['bad' => 'expression(1)']]]],
			'styles' => [
				'rules' => [['selector' => '&.a', 'base' => ['color' => 'red']], ['selector' => '.ok', 'base' => ['background' => 'url(//evil.example/a.png)']]],
				'keyframes' => ['k' => ['from' => ['opacity' => 'x']]],
				'custom_css' => ".a{color:red}\n@import 'x';",
				'fonts' => ['res_00000000000000000000000001' => ['preload' => true]],
			],
			'identity' => ['manifest' => ['start_url' => 'https://evil.example/']],
		];
		$errors = $this->errors($doc);
		$byPath = [];
		foreach ($errors as $e) {
			$byPath[$e['path']] = $e;
		}
		self::assertSame('external_url', $byPath['/tokens/brand']['reason']);
		self::assertSame('bad_token', $byPath['/tokens/group/bad']['reason']);
		self::assertArrayNotHasKey('/tokens/group/ok', $byPath);
		self::assertSame('unit_required', $byPath['/tree/nodes/hero/style/base/width']['reason']);
		self::assertArrayNotHasKey('/tree/nodes/hero/style/base/color', $byPath);     // checked after substitution
		self::assertArrayNotHasKey('/tree/nodes/hero/style/base/margin', $byPath);
		self::assertSame('unknown_property', $byPath['/tree/nodes/hero/style/states/hover/colr']['reason']);
		self::assertSame('negative', $byPath['/tree/nodes/hero/style/bp/md/base/padding']['reason']);
		self::assertSame('trl_style_bad_media', $byPath['/tree/nodes/hero/style/media/0/query']['code']);
		self::assertSame('forbidden_function', $byPath['/tree/nodes/hero/tokens/bad']['reason']);
		self::assertSame('nesting_not_supported', $byPath['/styles/rules/0/selector']['reason']);
		self::assertSame('external_url', $byPath['/styles/rules/1/base/background']['reason']);
		self::assertSame('/styles/keyframes/k/from/opacity', $byPath['/styles/keyframes/k/from/opacity']['path']);
		self::assertSame(['offset' => 14, 'line' => 2, 'column' => 1], $byPath['/styles/custom_css']['position']);
		self::assertSame('trl_style_font_not_used', $byPath['/styles/fonts/res_00000000000000000000000001']['code']);
		self::assertSame('not_site_path', $byPath['/identity/manifest/start_url']['reason']);
		foreach ($errors as $e) {
			self::assertSame(array_keys(Errors::item('x')), array_slice(array_keys($e), 0, 7));
			self::assertSame(422, Errors::status($e['code']), $e['code']);
		}
	}

	public function testValidDocumentHasNoErrors(): void
	{
		$doc = [
			'tokens' => ['brand' => '#06f', 'font' => ['body' => 'var(--trl-font-inter)']],
			'uses' => ['resources' => ['res_00000000000000000000000001' => []]],
			'tree' => ['nodes' => ['hero' => ['style' => ['base' => ['width' => 'min(100%, 72rem)', 'background-image' => ['attachment' => 5]], 'media' => [['query' => '(prefers-reduced-motion: reduce)', 'base' => ['animation' => 'none']]]]]]],
			'styles' => ['rules' => [['selector' => 'h2', 'base' => ['animation' => 'k 1s']]], 'keyframes' => ['k' => ['50%' => ['opacity' => 0.5]]], 'custom_css' => '.a{animation:k 1s}', 'fonts' => ['res_00000000000000000000000001' => ['preload' => ['400-normal']]]],
			'identity' => ['manifest' => ['start_url' => '/x/']],
		];
		self::assertSame([], $this->errors($doc));
	}

	public function testFilterAppends(): void
	{
		$prev = [Errors::item('trl_validation_failed', 'other module', '/meta')];
		$out = $this->c->get(DocumentValidator::class)->filter($prev, ['tree' => ['nodes' => ['a' => ['style' => ['base' => ['width' => '1']]]]]], 'lnd_x');
		self::assertSame('/meta', $out[0]['path']);
		self::assertSame('/tree/nodes/a/style/base/width', $out[1]['path']);
	}

	public function testSchemasDescribeAndValidateDocumentSections(): void
	{
		$schemas = $this->c->get(SchemaRegistry::class);
		foreach (['node-style', 'style-rule', 'styles', 'identity', 'design', 'font', 'font-create', 'token-value', 'tokens-map', 'css-value', 'style-declarations'] as $name) {
			self::assertTrue($schemas->has($name), $name);
		}
		$sections = $this->c->get(Document::class)->sections();
		self::assertSame(StyleModule::ID, $sections['styles']['module']);
		self::assertSame(StyleModule::ID, $sections['identity']['module']);
		self::assertArrayHasKey('tokens', $sections);
		$ok = ['base' => ['color' => 'red', '--x' => 1, 'background-image' => [['attachment' => 5], 'linear-gradient(red, blue)']], 'states' => ['hover' => ['opacity' => 0.5]], 'bp' => ['md' => ['base' => ['display' => 'none']]], 'media' => [['query' => '(hover: hover)', 'pseudo' => ['before' => ['content' => '""']]]]];
		self::assertSame([], $schemas->validate('node-style', $ok));
		$bad = $schemas->validate('node-style', ['base' => ['behavior' => 'x'], 'states' => ['wiggle' => []], 'media' => [['query' => '(foo)']], 'bp' => ['md' => ['bp' => []]]]);
		$paths = array_column($bad, 'path');
		self::assertContains('/base/behavior', $paths);
		self::assertContains('/media/0/query', $paths);
		self::assertSame([], $schemas->validate('styles', ['breakpoints' => ['md' => '48em', 'xl' => ['$off' => true]], 'rules' => [['selector' => '.a', 'base' => []]], 'keyframes' => ['k' => ['from, 50%' => ['opacity' => 0]]], 'custom_css' => '', 'reduced_motion' => 'none']));
		self::assertNotSame([], $schemas->validate('styles', ['breakpoints' => ['base' => '1px']]));
		self::assertNotSame([], $schemas->validate('identity', ['theme_color' => 'not-a-color']));
		self::assertSame([], $schemas->validate('identity', ['theme_color' => [['color' => '#fff', 'media' => '(prefers-color-scheme: light)']], 'icons' => [['attachment' => 1, 'sizes' => '192x192', 'purpose' => 'any maskable']]]));
		// the resource types are defined with the store
		self::assertSame(['font', 'design'], array_keys($this->resources->types()));
	}

	public function testDefaultsAndFormats(): void
	{
		$d = $this->c->get(Defaults::class)->describe()['items'];
		foreach (['style.breakpoints', 'style.inline_css_max_bytes', 'style.custom_css_max_bytes', 'style.reduced_motion', 'style.font_max_bytes', 'style.font_display', 'style.fallback_fonts', 'style.favicon_fallback', 'style.tokens'] as $k) {
			self::assertArrayHasKey($k, $d);
			self::assertNotSame('', $d[$k]['description']);
		}
		$f = $this->c->get(SchemaRegistry::class)->formats();
		self::assertTrue($f->check('css-color', 'oklch(70% .1 200)'));
		self::assertFalse($f->check('css-color', 'url(x)'));
		self::assertTrue($f->check('css-length', 'clamp(1rem, 2vw, 3rem)'));
		self::assertTrue($f->check('css-media-query', 'screen and (min-width: 40em)'));
		self::assertTrue($f->check('css-selector', '.a > b:hover'));
		self::assertFalse($f->check('css-selector', '&.a'));
		self::assertTrue($f->check('css-breakpoint', '48em'));
		self::assertFalse($f->check('css-breakpoint', '48vw'));
		self::assertTrue($f->check('css-unicode-range', 'U+0400-04FF'));
		$this->expectException(\AsiaDevTeam\LandingBuilder\Core\TrlException::class);
		$this->c->get(Defaults::class)->apply(['style.breakpoints' => ['md' => '10vw']]);
	}

	public function testRegistryAndCompilerServices(): void
	{
		self::assertInstanceOf(\AsiaDevTeam\LandingBuilder\Style\StyleCompiler::class, $this->c->get(StyleCompilerInterface::class));
		$reg = $this->c->get(Registry::class);
		self::assertNotSame([], array_filter($reg->all(Registry::VALIDATORS), static fn ($v): bool => $v instanceof StyleValidator));
		$this->routes();
		$r = $this->dispatch('GET', '/registry/styles');
		self::assertSame(200, $r->get_status());
		$data = $r->get_data();
		self::assertSame('length', $data['properties']['width']['kind']);
		self::assertContains('px', $data['properties']['width']['units']);
		self::assertSame('auto', $data['properties']['width']['initial']);
		self::assertArrayHasKey('hover', $data['node_style']['states']);
		self::assertSame('640px', $data['breakpoints']['default']['sm']);
		self::assertContains('@import', $data['custom_css']['forbidden_at_rules']);
		$one = $this->dispatch('GET', '/registry/styles', [], ['property' => 'Color'])->get_data();
		self::assertSame(['color'], array_keys($one['properties']));
		$group = $this->dispatch('GET', '/registry/styles', [], ['group' => 'grid'])->get_data();
		self::assertContains('grid-template-columns', array_keys($group['properties']));
		self::assertNotContains('color', array_keys($group['properties']));
	}

	public function testRecommendations(): void
	{
		$state = new ComputedState(['tree' => ['nodes' => ['a' => ['style' => ['base' => ['width' => '1200px', 'animation' => 'x 1s']]], 'b' => ['style' => ['base' => ['min-width' => '100vw']]]]], 'styles' => ['reduced_motion' => 'none']]);
		$issues = (new StyleValidator())->validate($state, $this->ctx([]));
		self::assertSame(['trl_style_overflow_risk', 'trl_style_overflow_risk', 'trl_style_reduced_motion'], array_column($issues, 'code'));
		self::assertFalse(Issues::hasBlocking($issues));
	}

	public function testEntranceAnimationHidingTheMainImageIsReported(): void
	{
		$doc = static fn (array $heroStyle, array $imgProps = [], array $keyframes = ['fade-in' => ['from' => ['opacity' => 0], 'to' => ['opacity' => 1]]]): array => [
			'tree' => ['root' => 'page', 'nodes' => [
				'page' => ['id' => 'page', 'type' => 'page', 'children' => ['hero', 'features']],
				'hero' => ['id' => 'hero', 'type' => 'hero', 'children' => ['img'], 'style' => $heroStyle],
				'img' => ['id' => 'img', 'type' => 'image', 'content' => ['media' => ['attachment' => 5, 'priority' => true]], 'props' => $imgProps],
				'features' => ['id' => 'features', 'type' => 'features', 'style' => ['base' => ['animation' => 'fade-in .6s ease-out both']]],
			]],
			'styles' => ['keyframes' => $keyframes],
		];
		$check = function (array $d): array {
			return array_values(array_filter((new StyleValidator())->validate(new ComputedState($d), $this->ctx($d)), static fn (array $i): bool => $i['code'] === 'trl_style_lcp_hidden'));
		};

		// the ancestor of the priority image fades in from opacity 0 (acceptance: no LCP recorded)
		$found = $check($doc(['base' => ['animation' => 'fade-in .6s ease-out both']]));
		self::assertCount(1, $found);
		self::assertSame('warning', $found[0]['level']);
		self::assertSame('/tree/nodes/hero/style/base/animation', $found[0]['path']);
		self::assertSame('hero', $found[0]['entity_id']);
		// visibility: hidden at the start, animation-name in a breakpoint
		self::assertSame('/tree/nodes/hero/style/bp/md/base/animation-name', $check($doc(['bp' => ['md' => ['base' => ['animation-name' => 'pop']]]], [], ['pop' => ['0%, 50%' => ['visibility' => 'hidden'], 'to' => ['visibility' => 'visible']]]))[0]['path']);
		// animation on the image itself, opacity as a string
		$d = $doc([], [], ['in' => ['from' => ['opacity' => '0'], 'to' => ['opacity' => '1']]]);
		$d['tree']['nodes']['img']['style'] = ['base' => ['animation' => 'in 1s']];
		self::assertSame('/tree/nodes/img/style/base/animation', $check($d)[0]['path']);

		// not reported: animation below the first screen (features), a start that is visible, an image without priority
		self::assertSame([], $check($doc([])));
		self::assertSame([], $check($doc(['base' => ['animation' => 'slide 1s']], [], ['slide' => ['from' => ['opacity' => 0.4, 'transform' => 'translateY(1rem)'], 'to' => ['opacity' => 1]]])));
		self::assertSame([], $check($doc(['base' => ['animation' => 'fade-in 1s']], ['priority' => false])));
		self::assertFalse(Issues::hasBlocking($check($doc(['base' => ['animation' => 'fade-in 1s']]))));
	}

	public function testResolverExtensionPoint(): void
	{
		(new StyleModule())->boot($this->c);
		self::assertNull(apply_filters('trl_style_value_error', null, 'width', '10px'));
		self::assertSame('unit_required', apply_filters('trl_style_value_error', null, 'width', '10')['reason']);
		$errors = apply_filters('trl_validate_document', [], ['tree' => ['nodes' => ['a' => ['style' => ['base' => ['width' => '1']]]]]], 'lnd_x', 'prj_x');
		self::assertSame('/tree/nodes/a/style/base/width', $errors[0]['path']);
		self::assertSame("/* trl:x */\nvar a=1;\n", apply_filters(Hooks::SCRIPT_BUNDLE_CODE, "/* trl:x */\nvar a = 1; // one\n", ['x']));
		// values substituted by the resolver
		$check = static fn (string $path, mixed $value): array => apply_filters(Hooks::RESOLVE_VALUE_CHECK, [], $path, $value, '{{var.x}}', 'lnd_x');
		self::assertSame([], $check('/tree/nodes/a/style/base/width', '12px'));
		self::assertSame('unit_required', $check('/tree/nodes/a/style/bp/md/states/hover/width', '12')[0]['reason']);
		self::assertSame('/tree/nodes/a/style/bp/md/states/hover/width', $check('/tree/nodes/a/style/bp/md/states/hover/width', '12')[0]['path']);
		self::assertSame('external_url', $check('/styles/rules/0/pseudo/before/background-image/1', 'url(https://evil.example/x.png)')[0]['reason']);
		self::assertSame([], $check('/tree/nodes/a/style/base/background-image', ['attachment' => 5]));
		self::assertSame('bad_color', $check('/styles/keyframes/k/from/color', 'nope')[0]['reason']);
		self::assertSame('trl_style_bad_media', $check('/tree/nodes/a/style/media/0/query', '(foo: 1)')[0]['code']);
		self::assertSame('bad_token', $check('/tokens/color/primary', 'red;}')[0]['reason']);
		self::assertSame('external_url', $check('/tree/nodes/a/tokens/bg', 'url(//evil.example/a)')[0]['reason']);
		self::assertSame([], $check('/seo/title', 'url(https://evil.example)'));     // not a style path
		self::assertSame([], $check('/tree/nodes/a/content/text', 'red;}'));
	}
}
