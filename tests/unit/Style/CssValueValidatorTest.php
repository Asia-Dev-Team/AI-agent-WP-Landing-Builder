<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\PropertyCatalog;
use AsiaDevTeam\LandingBuilder\Style\Css\UrlPolicy;

final class CssValueValidatorTest extends TestCase
{
	private CssValueValidator $v;

	protected function setUp(): void
	{
		$this->v = new CssValueValidator(new UrlPolicy('https://site.example/wp-content/uploads'));
	}

	/** @return iterable<string, array{string, mixed, string}> */
	public static function valid(): iterable
	{
		yield 'length px' => ['width', '320px', '320px'];
		yield 'zero unitless' => ['margin', 0, '0'];
		yield 'margin 4 values' => ['margin', '0 auto 1rem -2px', '0 auto 1rem -2px'];
		yield 'clamp' => ['font-size', 'clamp( 1rem , 0.9rem + 0.5vw , 1.25rem )', 'clamp(1rem,.9rem + .5vw,1.25rem)'];
		yield 'calc nested' => ['width', 'calc(100% - (2 * var(--gap, 1rem)))', 'calc(100% - ( 2 * var(--gap,1rem) ))'];
		yield 'min max' => ['max-width', 'min(100%, 72rem)', 'min(100%,72rem)'];
		yield 'svh' => ['min-height', '100svh', '100svh'];
		yield 'safe area' => ['padding-bottom', 'max(1rem, env(safe-area-inset-bottom))', 'max(1rem,env(safe-area-inset-bottom))'];
		yield 'hex color' => ['color', '#0A7cff', '#0a7cff'];
		yield 'named color' => ['background-color', 'RebeccaPurple', 'RebeccaPurple'];
		yield 'oklch' => ['color', 'oklch(70% 0.1 200 / .5)', 'oklch(70% .1 200 / .5)'];
		yield 'color-mix' => ['border-color', 'color-mix(in srgb, red 40%, white)', 'color-mix(in srgb,red 40%,white)'];
		yield 'rgb var slash alpha' => ['color', 'rgb(var(--x) / .5)', 'rgb(var(--x) / .5)'];
		yield 'hsl var slash alpha' => ['color', 'hsl(var(--h) 50% 40% / 30%)', 'hsl(var(--h) 50% 40% / 30%)'];
		yield 'rgb space syntax' => ['color', 'rgb(0 0 0 / .25)', 'rgb(0 0 0 / .25)'];
		yield 'rgba legacy var' => ['color', 'rgba(var(--rgb), .5)', 'rgba(var(--rgb),.5)'];
		yield 'color-mix var' => ['color', 'color-mix(in srgb, var(--a) 40%, white)', 'color-mix(in srgb,var(--a) 40%,white)'];
		yield 'color function name in a string' => ['content', '"rgb(1 2 3)"', '"rgb(1 2 3)"'];
		yield 'gradient' => ['background-image', 'linear-gradient(180deg, #0000 0%, #0008 100%)', 'linear-gradient(180deg,rgba(0,0,0,0) 0%,rgba(0,0,0,.53) 100%)'];
		yield 'media url' => ['background-image', 'url(/wp-content/uploads/2026/12/a.jpg)', 'url("/wp-content/uploads/2026/12/a.jpg")'];
		yield 'absolute media url' => ['background-image', 'url("https://site.example/wp-content/uploads/a.webp")', 'url("/wp-content/uploads/a.webp")'];
		yield 'fragment url' => ['filter', 'url(#blur)', 'url("#blur")'];
		yield 'opacity' => ['opacity', 0.5, '.5'];
		yield 'opacity percent' => ['opacity', '50%', '50%'];
		yield 'z-index' => ['z-index', 10, '10'];
		yield 'font-weight' => ['font-weight', 650, '650'];
		yield 'line-height unitless' => ['line-height', 1.5, '1.5'];
		yield 'display multi' => ['display', 'inline flex', 'inline flex'];
		yield 'grid template' => ['grid-template-columns', 'repeat(auto-fit, minmax(min(100%, 18rem), 1fr))', 'repeat(auto-fit,minmax(min(100%,18rem),1fr))'];
		yield 'grid areas strings' => ['grid-template-areas', '"head head" "side main"', '"head head" "side main"'];
		yield 'font family' => ['font-family', '"Open Sans", system-ui, sans-serif', '"Open Sans",system-ui,sans-serif'];
		yield 'font var' => ['font-family', 'var(--trl-font-inter)', 'var(--trl-font-inter)'];
		yield 'content string' => ['content', '"→"', '"→"'];
		yield 'content counter' => ['content', 'counter(step) ". "', 'counter(step) ". "'];
		yield 'content attr' => ['content', 'attr(data-label)', 'attr(data-label)'];
		yield 'transition' => ['transition', 'transform .2s ease, box-shadow .2s cubic-bezier(.2,.8,.2,1)', 'transform .2s ease,box-shadow .2s cubic-bezier(.2,.8,.2,1)'];
		yield 'times' => ['transition-duration', '200ms, .3s', '200ms,.3s'];
		yield 'transform' => ['transform', 'translateY(-4px) rotate(2deg) scale(1.02)', 'translateY(-4px) rotate(2deg) scale(1.02)'];
		yield 'box-shadow' => ['box-shadow', 'inset 0 1px 0 #fff, 0 10px 30px -10px rgb(0 0 0 / .25)', 'inset 0 1px 0 #fff,0 10px 30px -10px rgb(0 0 0 / .25)'];
		yield 'global keyword' => ['color', 'inherit', 'inherit'];
		yield 'var anywhere' => ['padding', 'var(--space-3)', 'var(--space-3)'];
		yield 'custom property' => ['--brand', '#06f', '#06f'];
		yield 'custom property string' => ['--font', '"Inter", sans-serif', '"Inter",sans-serif'];
		yield 'border radius slash' => ['border-radius', '10px 20px / 5px', '10px 20px/5px'];
		yield 'aspect ratio' => ['aspect-ratio', '16 / 9', '16/9'];
		yield 'escaped ident' => ['display', 'gr\\69 d', 'grid'];
		yield 'comment removed' => ['margin', '1px/* x */ 2px', '1px 2px'];
		yield 'comment between tokens keeps them apart' => ['--x', 'a/**/b', 'a b'];
		yield 'clip-path polygon' => ['clip-path', 'polygon(0 0, 100% 0, 100% 85%, 0 100%)', 'polygon(0 0,100% 0,100% 85%,0 100%)'];
		yield 'animation' => ['animation', 'fade-in .4s ease-out both', 'fade-in .4s ease-out both'];
		yield 'background-clip list' => ['background-clip', 'text, border-box', 'text,border-box'];
		yield 'line break escape in string' => ['content', '"a\\A b"', '"a\\A b"'];
	}

	#[DataProvider('valid')]
	public function testValid(string $property, mixed $value, string $css): void
	{
		$r = $this->v->compile($property, $value);
		self::assertTrue($r['ok'], $property . ': ' . ($r['message'] ?? ''));
		self::assertSame($css, $r['css']);
	}

	/** @return iterable<string, array{string, mixed, string}> */
	public static function invalid(): iterable
	{
		yield 'unknown property' => ['behavior', 'url(x.htc)', 'unknown_property'];
		yield 'moz binding' => ['-moz-binding', 'url(x.xml#b)', 'unknown_property'];
		yield 'expression' => ['width', 'expression(alert(1))', 'forbidden_function'];
		yield 'escaped expression' => ['width', '\\65 xpression(alert(1))', 'forbidden_function'];
		yield 'external url' => ['background-image', 'url(https://evil.example/x.png)', 'external_url'];
		yield 'escaped url' => ['background-image', 'u\\72l(https://evil.example/x.png)', 'external_url'];
		yield 'url function escaped' => ['background-image', '\\75\\72\\6c("//evil.example/x.png")', 'external_url'];
		yield 'protocol relative' => ['background-image', 'url(//evil.example/wp-content/uploads/x.png)', 'external_url'];
		yield 'javascript url' => ['background-image', 'url("javascript:alert(1)")', 'forbidden_scheme'];
		yield 'data url' => ['background-image', 'url("data:image/svg+xml,<svg onload=alert(1)>")', 'bad_url_chars'];
		yield 'outside uploads' => ['background-image', 'url(/wp-admin/x.png)', 'not_media'];
		yield 'dot segments' => ['background-image', 'url(/wp-content/uploads/../wp-config.php)', 'dot_segment'];
		yield 'encoded dots' => ['background-image', 'url(/wp-content/uploads/%2e%2e/x)', 'encoded_separator'];
		yield 'image-set external' => ['background-image', 'image-set("https://evil.example/a.png" 1x)', 'external_url'];
		yield 'image-set var' => ['background-image', 'image-set(var(--u) 1x)', 'var_in_image_set'];
		yield 'webkit image-set nested var' => ['background-image', '-webkit-image-set(linear-gradient(var(--c), red) 1x)', 'var_in_image_set'];
		yield 'custom property image-set var fallback' => ['--bg', 'image-set(var(--undef, "https://evil/p.gif") 1x)', 'var_in_image_set'];
		yield 'semicolon injection' => ['color', 'red; background: url(https://evil.example)', 'bad_token'];
		yield 'brace injection' => ['color', 'red} body{background:red', 'bad_token'];
		yield 'style close' => ['color', 'red</style><script>', 'bad_token'];
		yield 'at keyword' => ['color', '@import "x.css"', 'bad_token'];
		yield 'cdo' => ['color', '<!--', 'bad_token'];
		yield 'bad string' => ['content', "\"abc\ndef\"", 'bad_string'];
		yield 'escaped CR in string' => ['content', '"a\\d } body{color:red}"', 'bad_string'];
		yield 'unclosed function' => ['width', 'calc(100% - 1px', 'unbalanced'];
		yield 'string not allowed' => ['color', '"red"', 'string_not_allowed'];
		yield 'unit required' => ['width', '10', 'unit_required'];
		yield 'number unit required' => ['padding', 16, 'unit_required'];
		yield 'negative padding' => ['padding', '-4px', 'negative'];
		yield 'too many values' => ['margin', '1px 2px 3px 4px 5px', 'too_many_values'];
		yield 'bad keyword' => ['display', 'flexbox', 'bad_keyword'];
		yield 'bad color' => ['color', '#12', 'bad_color'];
		yield 'bad color name' => ['color', 'reddish', 'bad_color'];
		yield 'opacity range' => ['opacity', 2, 'out_of_range'];
		yield 'z-index float' => ['z-index', '1.5', 'not_an_integer'];
		yield 'time without unit' => ['transition-duration', '200', 'bad_time'];
		yield 'unknown unit' => ['width', '10pz', 'too_many_values'];
		yield 'env other' => ['padding', 'env(foo)', 'bad_env'];
		yield 'attr outside content' => ['width', 'attr(data-w px)', 'forbidden_function'];
		yield 'var without dashes' => ['color', 'var(brand)', 'bad_var'];
		yield 'math ident' => ['width', 'calc(foo + 1px)', 'bad_math'];
		yield 'content url' => ['content', 'url(/wp-content/uploads/a.png)', 'bad_content'];
		yield 'empty' => ['color', '   ', 'empty'];
		yield 'bool' => ['color', true, 'bad_type'];
		yield 'array for non-image' => ['color', ['a'], 'bad_type'];
		yield 'unresolved placeholder' => ['color', '{{var.brand}}', 'unresolved_variable'];
		yield 'unresolved var object' => ['color', ['$var' => 'brand'], 'unresolved_variable'];
		yield 'custom property url' => ['--bg', 'url(https://evil.example/x)', 'external_url'];
		yield 'custom property braces' => ['--x', '{color:red}', 'bad_token'];
		yield 'important misplaced' => ['color', 'red !important blue', 'bad_token'];
	}

	#[DataProvider('invalid')]
	public function testInvalid(string $property, mixed $value, string $reason): void
	{
		$r = $this->v->compile($property, $value);
		self::assertFalse($r['ok'], "{$property}: expected {$reason}");
		self::assertSame($reason, $r['reason'], $r['message']);
	}

	public function testImageSetOfSiteMediaIsAllowed(): void
	{
		foreach (['background-image', '--bg'] as $prop) {
			$r = $this->v->compile($prop, 'image-set("/wp-content/uploads/a.png" 1x, "/wp-content/uploads/a@2x.png" 2x)');
			self::assertTrue($r['ok'], $r['message'] ?? '');
			self::assertStringContainsString('/wp-content/uploads/a.png', (string) $r['css']);
		}
	}

	public function testImportant(): void
	{
		$r = $this->v->compile('color', 'red !important');
		self::assertTrue($r['ok']);
		self::assertSame('red', $r['css']);
		self::assertTrue($r['important']);
	}

	public function testStringsNeverContainRawLessThan(): void
	{
		$r = $this->v->compile('content', '"</style><script>alert(1)</script>"');
		self::assertTrue($r['ok']);
		self::assertStringNotContainsString('<', (string) $r['css']);
		self::assertStringContainsString('\\3c /style>', (string) $r['css']);
	}

	public function testPlaceholdersAcceptedOnlyWhenAllowed(): void
	{
		self::assertTrue($this->v->compile('width', '{{var.w}}px', ['placeholders' => true])['placeholder']);
		self::assertTrue($this->v->compile('width', ['$var' => 'w'], ['placeholders' => true])['ok']);
		self::assertNotNull($this->v->validate('width', '{{var.w}}px'));
		self::assertNull($this->v->validate('width', '12px'));
	}

	public function testValidateReturnsErrorItem(): void
	{
		$e = $this->v->validate('width', 'expression(1)');
		self::assertIsArray($e);
		self::assertSame('trl_style_invalid_value', $e['code']);
		self::assertSame('forbidden_function', $e['reason']);
		self::assertNull($e['path']);
		self::assertFalse($e['retryable']);
	}

	public function testAttachmentImages(): void
	{
		$media = static fn (int $id, ?string $size): ?string => $id === 5 ? 'https://site.example/wp-content/uploads/2026/12/hero' . ($size === null ? '' : '-' . $size) . '.jpg' : null;
		$r = $this->v->compile('background-image', ['attachment' => 5], ['media' => $media]);
		self::assertTrue($r['ok'], $r['message'] ?? '');
		self::assertSame('url("/wp-content/uploads/2026/12/hero.jpg")', $r['css']);
		self::assertSame([5], $r['media']);

		$r = $this->v->compile('background-image', ['linear-gradient(#0008, #0000)', ['attachment' => 5, 'size' => '1536']], ['media' => $media]);
		self::assertTrue($r['ok'], $r['message'] ?? '');
		self::assertSame('linear-gradient(rgba(0,0,0,.53),rgba(0,0,0,0)),url("/wp-content/uploads/2026/12/hero-1536.jpg")', $r['css']);

		self::assertSame('media_not_found', $this->v->compile('background-image', ['attachment' => 99], ['media' => $media])['reason']);
		self::assertSame('bad_media_ref', $this->v->compile('background-image', ['attachment' => '5'])['reason']);
		self::assertSame('bad_media_ref', $this->v->compile('background-image', ['attachment' => 5, 'href' => 'x'])['reason']);
		// without a media resolver (save time): structural check, the dependency is reported
		$r = $this->v->compile('background-image', ['attachment' => 5]);
		self::assertTrue($r['ok']);
		self::assertNull($r['css']);
		self::assertSame([5], $r['media']);
		// external attachment URL (offloaded media) is still refused
		$ext = static fn (): string => 'https://cdn.example.org/x.png';
		self::assertSame('external_url', $this->v->compile('background-image', ['attachment' => 5], ['media' => $ext])['reason']);
	}

	public function testKeyframesRenamed(): void
	{
		$r = $this->v->compile('animation', 'fade .3s ease, spin 1s linear infinite', ['keyframes' => ['fade' => 'trl-x-fade']]);
		self::assertSame('trl-x-fade .3s ease,spin 1s linear infinite', $r['css']);
		$r = $this->v->compile('animation-name', 'fade', ['keyframes' => ['fade' => 'trl-x-fade']]);
		self::assertSame('trl-x-fade', $r['css']);
	}

	public function testFamiliesCollected(): void
	{
		$r = $this->v->compile('font-family', '"Inter", Open Sans, sans-serif');
		self::assertSame(['Inter', 'Open Sans', 'sans-serif'], $r['families']);
	}

	public function testEveryCatalogPropertyHasKindAndDescription(): void
	{
		foreach (array_keys(PropertyCatalog::all()) as $name) {
			$d = PropertyCatalog::describe($name);
			self::assertNotNull($d);
			self::assertNotSame('', $d['description'], $name);
			self::assertContains($d['kind'], ['length', 'color', 'number', 'enum', 'time', 'image', 'family', 'content', 'generic'], $name);
			// the initial value, when given, passes the validator itself
			if (is_string($d['initial']) && !in_array($d['initial'], ['canvastext'], true)) {
				$r = $this->v->compile($name, $d['initial']);
				self::assertTrue($r['ok'], "{$name}: initial {$d['initial']} — " . ($r['message'] ?? ''));
			}
			if (is_string($d['example'])) {
				$r = $this->v->compile($name, $d['example']);
				self::assertTrue($r['ok'], "{$name}: example {$d['example']} — " . ($r['message'] ?? ''));
			}
		}
	}

	public function testSection71Coverage(): void
	{
		// palettes/variables, typography, sizes, min/max, content width, spacing, alignment,
		// positioning, grid, flexbox, order, layers, backgrounds, background images, gradients,
		// opacity, borders, radii, shadows, animations, transitions, display rules
		foreach (['color', 'font-size', 'width', 'min-width', 'max-width', 'margin', 'padding', 'align-items', 'justify-content', 'position', 'top',
			'grid-template-columns', 'flex', 'order', 'z-index', 'background', 'background-image', 'opacity', 'border', 'border-radius', 'box-shadow',
			'animation', 'transition', 'display', 'visibility', 'text-align', 'line-height', 'letter-spacing', 'gap', 'object-fit', 'aspect-ratio'] as $p) {
			self::assertTrue(PropertyCatalog::has($p), $p);
		}
	}
}
