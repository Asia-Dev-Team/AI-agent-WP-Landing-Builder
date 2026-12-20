<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use AsiaDevTeam\LandingBuilder\Core\Contracts\StyleCompilerInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\StyleResult;
use AsiaDevTeam\LandingBuilder\Style\StyleCompiler;
use AsiaDevTeam\LandingBuilder\Tests\Style\Support\StyleTestCase;

/** Компилятор стилей: все уровни, точки, видимость, анимации, шрифты, размер. */
final class StyleCompilerTest extends StyleTestCase
{
	private const S = '.trl-l-lnd_test';

	private function doc(array $extra = []): array
	{
		return array_replace_recursive([
			'format_version' => 1,
			'meta' => ['name' => 'Test', 'lang' => 'ru'],
			'tokens' => ['brand' => '#06f', 'space' => ['s' => '4px', 'm' => '1rem']],
			'tree' => ['root' => 'root', 'nodes' => [
				'root' => ['id' => 'root', 'type' => 'section', 'children' => ['hero', 'hidden', 'card']],
				'hero' => ['id' => 'hero', 'type' => 'section', 'style' => [
					'base' => ['display' => 'grid', 'padding' => 'var(--space-m)', 'color' => 'var(--brand)', 'background-image' => ['linear-gradient(#0008, #0000)', ['attachment' => 5]]],
					'states' => ['hover' => ['opacity' => 0.9], 'disabled' => ['opacity' => 0.5]],
					'pseudo' => ['before' => ['content' => '""', 'position' => 'absolute']],
					'bp' => ['md' => ['base' => ['grid-template-columns' => 'repeat(2, 1fr)']], 'lg' => ['states' => ['hover' => ['transform' => 'scale(1.02)']]]],
					'media' => [['query' => '(prefers-color-scheme: dark)', 'base' => ['color' => '#eee']]],
				], 'visibility' => ['bp' => ['base' => false, 'md' => true]]],
				'hidden' => ['id' => 'hidden', 'type' => 'text', 'visibility' => ['hidden' => true], 'style' => ['base' => ['color' => 'red']]],
				'card' => ['id' => 'card', 'type' => 'group', 'tokens' => ['brand' => '#f00', 'space' => ['s' => '4px']], 'style' => ['base' => ['animation' => 'fade .3s ease both']], 'visibility' => ['bp' => ['lg' => false]]],
			]],
			'styles' => [
				'breakpoints' => [],
				'rules' => [['selector' => '.price, body > main', 'base' => ['font-weight' => 700], 'bp' => ['md' => ['base' => ['font-size' => '2rem']]]]],
				'keyframes' => ['fade' => ['from' => ['opacity' => 0], 'to' => ['opacity' => 1]]],
				'custom_css' => '.x{color:blue}',
			],
		], $extra);
	}

	private function compile(array $doc, string $mode = RenderContext::API, ?RenderContext &$ctx = null): StyleResult
	{
		$ctx = $this->ctx($doc, $mode);
		return $this->c->get(StyleCompilerInterface::class)->compile(new ComputedState($doc), $ctx);
	}

	public function testFullPage(): void
	{
		$r = $this->compile($this->doc(), RenderContext::API, $ctx);
		$css = $r->css;
		$s = self::S;
		self::assertSame([], array_values(array_filter($r->issues, static fn (array $i): bool => $i['level'] === 'error')), json_encode($r->issues));
		// base CSS first, then tokens on the landing scope (nested groups flattened)
		self::assertStringStartsWith('.trl-page{margin:0;', $css);
		self::assertStringContainsString("{$s}{--brand:#06f;--space-s:4px;--space-m:1rem}", $css);
		// node token overrides: only what differs from the inherited value
		self::assertStringContainsString("{$s} .trl-n-card{--brand:#f00}", $css);
		// keyframes bound to the landing; animation renamed
		self::assertStringContainsString("@keyframes trl-lnd_test-fade{0%{opacity:0}100%{opacity:1}}", $css);
		self::assertStringContainsString("{$s} .trl-n-card{animation:trl-lnd_test-fade .3s ease both}", $css);
		// rules scoped, body = landing root
		self::assertStringContainsString("{$s} .price,{$s}>main{font-weight:700}", $css);
		// node base, states (disabled: :disabled and aria-disabled), pseudo-elements, media image
		self::assertStringContainsString("{$s} .trl-n-hero{display:grid;padding:var(--space-m);color:var(--brand);background-image:linear-gradient(rgba(0,0,0,.53),rgba(0,0,0,0)),url(\"/wp-content/uploads/2026/12/hero.jpg\")}", $css);
		self::assertStringContainsString("{$s} .trl-n-hero:hover{opacity:.9}", $css);
		self::assertStringContainsString("{$s} .trl-n-hero:disabled,{$s} .trl-n-hero[aria-disabled=\"true\"]{opacity:.5}", $css);
		self::assertStringContainsString("{$s} .trl-n-hero::before{content:\"\";position:absolute}", $css);
		// breakpoints mobile-first, ascending, one block each (rules first, then nodes)
		self::assertStringContainsString("@media (min-width:768px){{$s} .price,{$s}>main{font-size:2rem}{$s} .trl-n-hero{grid-template-columns:repeat(2,1fr)}}", $css);
		self::assertStringContainsString("@media (min-width:1024px){{$s} .trl-n-hero:hover{transform:scale(1.02)}}", $css);
		self::assertLessThan(strpos($css, '@media (min-width:1024px)'), strpos($css, '@media (min-width:768px)'));
		self::assertStringContainsString("@media (prefers-color-scheme:dark){{$s} .trl-n-hero{color:#eee}}", $css);
		// visibility: hero hidden below md; card hidden from lg up
		self::assertStringContainsString("@media (max-width:767.98px){{$s} .trl-n-hero{display:none!important}}", $css);
		self::assertStringContainsString("@media (min-width:1024px){{$s} .trl-n-card{display:none!important}}", $css);
		// hidden nodes are not on the page — no CSS for them
		self::assertStringNotContainsString('trl-n-hidden', $css);
		// reduced motion by default, custom CSS last
		self::assertStringContainsString('@media (prefers-reduced-motion:reduce){' . $s . ',' . $s . ' *', $css);
		self::assertStringEndsWith("{$s} .x{color:blue}", $css);
		// no raw "<" anywhere
		self::assertStringNotContainsString('<', $css);
		// dependencies: the background attachment
		self::assertContains(['type' => 'media', 'id' => '5', 'revision' => null, 'context' => '/tree/nodes/hero/style/base/background-image'], $ctx->dependencies());
	}

	public function testRenderedNodesFromBodyRenderer(): void
	{
		$doc = $this->doc();
		$ctx = $this->ctx($doc);
		$ctx->put(StyleCompiler::RENDERED_NODES, ['root', 'card']);
		$css = $this->c->get(StyleCompilerInterface::class)->compile(new ComputedState($doc), $ctx)->css;
		self::assertStringNotContainsString('trl-n-hero', $css);
		self::assertStringContainsString('trl-n-card', $css);
	}

	public function testInvalidValuesAreDroppedWithIssues(): void
	{
		$doc = $this->doc(['tree' => ['nodes' => ['hero' => ['style' => ['base' => ['width' => '10', 'margin' => 'url(https://evil.example/)'], 'bp' => ['huge' => ['base' => ['color' => 'red']]], 'states' => ['wiggle' => ['color' => 'red']]]]]]]);
		$r = $this->compile($doc);
		$errors = array_values(array_filter($r->issues, static fn (array $i): bool => $i['level'] === 'error'));
		$paths = array_column($errors, 'path');
		self::assertContains('/tree/nodes/hero/style/base/width', $paths);
		self::assertContains('/tree/nodes/hero/style/base/margin', $paths);
		self::assertContains('/tree/nodes/hero/style/bp/huge', $paths);
		self::assertContains('/tree/nodes/hero/style/states/wiggle', $paths);
		self::assertTrue($errors[0]['blocking']);
		self::assertStringNotContainsString(';width:10', $r->css);
		self::assertStringNotContainsString('evil', $r->css);
	}

	public function testUnresolvedVariableIsAnError(): void
	{
		$r = $this->compile($this->doc(['tree' => ['nodes' => ['hero' => ['style' => ['base' => ['color' => '{{var.brand}}']]]]]]));
		self::assertContains('/tree/nodes/hero/style/base/color', array_column($r->issues, 'path'));
	}

	public function testBreakpointsOverriddenByLandingAndDefaults(): void
	{
		$doc = $this->doc(['styles' => ['breakpoints' => ['md' => '50em', 'tablet' => 600, 'xl' => ['$off' => true]]]]);
		$css = $this->compile($doc)->css;
		self::assertStringContainsString('@media (min-width:50em){', $css);
		self::assertStringContainsString('@media (max-width:49.99875em)', $css);
		$this->c->get(Defaults::class)->apply(['style.breakpoints' => ['md' => '700px', 'lg' => '1100px']]);
		$css = $this->compile($this->doc())->css;
		self::assertStringContainsString('@media (min-width:700px){', $css);
		self::assertStringContainsString('@media (min-width:1100px){', $css);
	}

	public function testPublishedVersionReadsDefaultsFromSnapshot(): void
	{
		$this->c->get(Defaults::class)->apply(['style.reduced_motion' => 'none']);
		$doc = $this->doc();
		$snapshot = ['document' => $doc, 'resources' => [], 'resolved_context' => ['defaults' => ['style.reduced_motion' => 'reduce', 'style.breakpoints' => ['md' => '900px']]]];
		$ctx = $this->ctx($doc, RenderContext::PUBLIC, $snapshot);
		$css = $this->c->get(StyleCompilerInterface::class)->compile(new ComputedState($doc), $ctx)->css;
		self::assertStringContainsString('prefers-reduced-motion:reduce', $css);
		self::assertStringContainsString('@media (min-width:900px){', $css);
		// the working copy follows the current defaults
		self::assertStringNotContainsString('prefers-reduced-motion:reduce', $this->compile($doc)->css);
	}

	public function testReducedMotionOffByLanding(): void
	{
		$css = $this->compile($this->doc(['styles' => ['reduced_motion' => 'none']]))->css;
		self::assertStringNotContainsString('prefers-reduced-motion', $css);
	}

	public function testLargeCssGoesToFile(): void
	{
		$this->c->get(Defaults::class)->apply(['style.inline_css_max_bytes' => 100]);
		$r = $this->compile($this->doc());
		self::assertSame('', $r->css);
		$links = array_values(array_filter($r->headTags, static fn (HeadTag $t): bool => ($t->attrs['rel'] ?? '') === 'stylesheet'));
		self::assertCount(1, $links);
		$href = (string) $links[0]->attrs['href'];
		self::assertMatchesRegularExpression('#^/wp-content/uploads/trl/css/[0-9a-f]{20}\.css$#', $href);
		$file = $this->uploads . substr($href, strlen('/wp-content/uploads'));
		self::assertFileExists($file);
		self::assertStringContainsString('.trl-n-hero', (string) file_get_contents($file));
		self::assertStringContainsString('rel="stylesheet"', $links[0]->html());
		// same content → same file name
		self::assertSame($href, $this->compile($this->doc())->headTags[0]->attrs['href'] ?? $href);
	}

	public function testDesignSetAndFonts(): void
	{
		$woff2 = self::woff2(true);
		$sha = hash('sha256', $woff2);
		mkdir($this->uploads . '/trl-fonts/prj_test', 0755, true);
		file_put_contents($this->uploads . '/trl-fonts/prj_test/' . $sha . '.woff2', $woff2);
		$font = $this->resources->add('prj_test', 'font', 'inter', [
			'family' => 'Inter', 'fallback' => ['system-ui', 'Arial', 'sans-serif'], 'display' => 'swap',
			'fallback_metrics' => ['local' => 'Arial', 'size_adjust' => '107%'],
			'faces' => [['id' => '100-900-normal', 'file' => $sha, 'format' => 'woff2', 'weight' => '100 900', 'style' => 'normal', 'unicode_range' => 'U+0000-00FF,U+0400-04FF', 'preload' => true]],
		]);
		$design = $this->resources->add('prj_test', 'design', 'brand', [
			'tokens' => ['brand' => '#0a0', 'radius' => '12px'],
			'breakpoints' => ['tablet' => '600px'],
			'rules' => [['selector' => 'h2', 'base' => ['font-family' => 'var(--trl-font-inter)']]],
			'keyframes' => ['pop' => ['to' => ['transform' => 'scale(1.1)']]],
			'custom_css' => '.badge{border-radius:var(--radius)}',
		]);
		$other = $this->resources->add('prj_other', 'font', 'x', ['family' => 'X', 'faces' => []]);
		$doc = $this->doc(['uses' => ['resources' => [$font['id'] => [], $design['id'] => [], $other['id'] => []]]]);
		$r = $this->compile($doc, RenderContext::API, $ctx);
		$css = $r->css;
		$s = self::S;
		self::assertStringStartsWith('@font-face{font-family:"Inter";src:url("/wp-content/uploads/trl-fonts/prj_test/' . $sha . '.woff2") format("woff2");font-weight:100 900;font-style:normal;font-display:swap;unicode-range:U+0000-00FF,U+0400-04FF}@font-face{font-family:"Inter Fallback";src:local("Arial");size-adjust:107%}', $css);
		// font variable, design tokens under landing tokens (landing #06f wins over design #0a0)
		self::assertStringContainsString("{$s}{--trl-font-inter:\"Inter\",\"Inter Fallback\",system-ui,\"Arial\",sans-serif;--brand:#06f;--radius:12px;", $css);
		self::assertStringContainsString("{$s} h2{font-family:var(--trl-font-inter)}", $css);
		self::assertStringContainsString('@keyframes trl-lnd_test-pop{100%{transform:scale(1.1)}}', $css);
		self::assertStringContainsString("{$s} .badge{border-radius:var(--radius)}", $css);
		// preload of the used font: same-site path, crossorigin
		$preloads = array_values(array_filter($r->headTags, static fn (HeadTag $t): bool => ($t->attrs['rel'] ?? '') === 'preload'));
		self::assertCount(1, $preloads);
		self::assertSame('<link rel="preload" href="/wp-content/uploads/trl-fonts/prj_test/' . $sha . '.woff2" as="font" type="font/woff2" crossorigin>', $preloads[0]->html());
		// the font of another project is ignored
		self::assertContains('trl_style_resource_missing', array_column($r->issues, 'code'));
		self::assertStringNotContainsString('"X"', $css);
		// dependencies with revisions
		$deps = $ctx->dependencies();
		self::assertContains(['type' => 'font', 'id' => $font['id'], 'revision' => 1, 'context' => '/uses/resources/' . $font['id']], $deps);
		self::assertContains(['type' => 'resource', 'id' => $design['id'], 'revision' => 1, 'context' => '/uses/resources/' . $design['id']], $deps);
	}

	public function testUnusedFontIsNotPreloadedAndMissingFileReported(): void
	{
		$font = $this->resources->add('prj_test', 'font', 'lora', ['family' => 'Lora', 'faces' => [['id' => 'a', 'file' => str_repeat('a', 64), 'format' => 'woff2', 'preload' => true]]]);
		$r = $this->compile($this->doc(['uses' => ['resources' => [$font['id'] => []]]]));
		$codes = array_column($r->issues, 'code');
		self::assertContains('trl_font_file_missing', $codes);
		self::assertContains('trl_font_unused', $codes);
		self::assertSame([], array_filter($r->headTags, static fn (HeadTag $t): bool => ($t->attrs['rel'] ?? '') === 'preload'));
	}

	public function testPinnedRevisionIsUsed(): void
	{
		$design = $this->resources->add('prj_test', 'design', 'brand', ['tokens' => ['accent' => '#111']]);
		$this->resources->replace($design['id'], ['payload' => ['tokens' => ['accent' => '#222']]], 1);
		$css = $this->compile($this->doc(['uses' => ['resources' => [$design['id'] => ['revision' => 1]]]]))->css;
		self::assertStringContainsString('--accent:#111', $css);
		$css = $this->compile($this->doc(['uses' => ['resources' => [$design['id'] => []]]]))->css;
		self::assertStringContainsString('--accent:#222', $css);
	}

	public function testEmptyDocument(): void
	{
		$r = $this->compile(['format_version' => 1]);
		self::assertStringStartsWith('.trl-page{', $r->css);
		self::assertSame([], $r->issues);
	}
}
