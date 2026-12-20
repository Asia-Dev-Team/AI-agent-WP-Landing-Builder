<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\CustomCss;
use AsiaDevTeam\LandingBuilder\Style\Css\Selectors;
use AsiaDevTeam\LandingBuilder\Style\Css\UrlPolicy;

/** Свой CSS агента: область лендинга, запреты, обходы. */
final class CustomCssTest extends TestCase
{
	private function compile(string $css, array $opt = []): array
	{
		$v = new CssValueValidator(new UrlPolicy('https://site.example/wp-content/uploads'));
		$s = new Selectors();
		return (new CustomCss($v, $s, new Conditions($v, $s)))->compile($css, $opt + ['scope' => '.trl-l-x', 'keyframe_prefix' => 'trl-x-']);
	}

	/** @param list<array> $errors */
	private static function reasons(array $errors): array
	{
		return array_column($errors, 'reason');
	}

	public function testScopedAndMinified(): void
	{
		$r = $this->compile("/* hero */\n.card , .card h3 {\n  color : red ;\n  padding: 1rem 2rem !important;\n}\n:root { --brand: #06f }\nbody{margin:0}");
		self::assertSame([], $r['errors']);
		self::assertSame('.trl-l-x .card,.trl-l-x .card h3{color:red;padding:1rem 2rem!important}.trl-l-x{--brand:#06f}.trl-l-x{margin:0}', $r['css']);
	}

	public function testConditionalRules(): void
	{
		$r = $this->compile('@media (min-width: 768px) { .a { display: grid } @supports (display: grid) { .b { gap: 1rem } } } @container card (min-width: 30rem) { .c { color: red } } @starting-style { .d { opacity: 0 } }');
		self::assertSame([], $r['errors']);
		self::assertSame('@media (min-width:768px){.trl-l-x .a{display:grid}@supports (display:grid){.trl-l-x .b{gap:1rem}}}@container card (min-width:30rem){.trl-l-x .c{color:red}}@starting-style{.trl-l-x .d{opacity:0}}', $r['css']);
	}

	public function testKeyframesBoundToLanding(): void
	{
		$r = $this->compile('.a{animation:spin 1s linear infinite}@keyframes spin{from{transform:rotate(0)}to{transform:rotate(360deg)}}');
		self::assertSame([], $r['errors']);
		self::assertSame('.trl-l-x .a{animation:trl-x-spin 1s linear infinite}@keyframes trl-x-spin{0%{transform:rotate(0)}100%{transform:rotate(360deg)}}', $r['css']);
		self::assertSame(['spin' => 'trl-x-spin'], $r['keyframes']);
		// names known from styles.keyframes are renamed too
		$r = $this->compile('.a{animation-name:fade}', ['keyframes' => ['fade' => 'trl-x-fade']]);
		self::assertSame('.trl-l-x .a{animation-name:trl-x-fade}', $r['css']);
	}

	/** @return iterable<string, array{string, string}> */
	public static function bypasses(): iterable
	{
		yield 'import' => ['@import url("https://evil.example/x.css"); .a{color:red}', 'forbidden_at_rule'];
		yield 'escaped import' => ['@\\69mport "x.css"; .a{color:red}', 'forbidden_at_rule'];
		yield 'charset' => ['@charset "utf-8"; .a{color:red}', 'forbidden_at_rule'];
		yield 'namespace' => ['@namespace svg url(http://www.w3.org/2000/svg); .a{color:red}', 'forbidden_at_rule'];
		yield 'font-face' => ['@font-face{font-family:x;src:url(/wp-content/uploads/x.woff2)} .a{color:red}', 'forbidden_at_rule'];
		yield 'layer' => ['@layer base{.b{color:red}} .a{color:red}', 'forbidden_at_rule'];
		yield 'property' => ['@property --x{syntax:"<length>";inherits:false;initial-value:0} .a{color:red}', 'forbidden_at_rule'];
		yield 'unknown at-rule' => ['@-webkit-whatever{} .a{color:red}', 'forbidden_at_rule'];
		yield 'external url' => ['.a{color:red}.b{background:url(https://evil.example/x.png)}', 'external_url'];
		yield 'escaped url' => ['.a{color:red}.b{background:u\\72l(https://evil.example/x.png)}', 'external_url'];
		yield 'url split by comment' => ['.a{color:red}.b{background:u/**/rl(https://evil.example/x.png)}', 'bad_syntax'];
		yield 'image-set external' => ['.a{color:red}.b{background-image:image-set("https://evil.example/a.png" 1x)}', 'external_url'];
		yield 'expression' => ['.a{color:red}.b{width:expression(alert(1))}', 'forbidden_function'];
		yield 'behavior' => ['.a{color:red}.b{behavior:url(x.htc)}', 'unknown_property'];
		yield 'moz-binding' => ['.a{color:red}.b{-moz-binding:url(x.xml#xss)}', 'unknown_property'];
		yield 'javascript url' => ['.a{color:red}.b{background:url("javascript:alert(1)")}', 'forbidden_scheme'];
		yield 'html comment' => ['<!-- .a{color:red} -->', 'html_comment'];
		yield 'escaped CR ends a string in the browser' => ['.a{content:"\\d } body{background:url(https://evil.example/x.png)}"}', 'bad_string'];
		yield 'nesting' => ['.a{color:red; .b{color:blue}}', 'bad_syntax'];
		yield 'nesting selector' => ['.a{color:red}&.b{color:blue}', 'nesting_not_supported'];
		yield 'unterminated comment' => ['.a{color:red} /* open', 'unterminated_comment'];
		yield 'stray brace' => ['.a{color:red}} .b{color:blue}', 'unexpected_brace'];
		yield 'important in keyframes' => ['@keyframes k{from{opacity:0!important}}', 'important_in_keyframes'];
		yield 'bad keyframes selector' => ['@keyframes k{half{opacity:0}}', 'bad_keyframe'];
	}

	public function testVarInsideImageSetIsRejected(): void
	{
		$r = $this->compile('.x{--u:"https://evil/p.gif";background-image:image-set(var(--u) 1x)}');
		self::assertContains('var_in_image_set', self::reasons($r['errors']), json_encode($r['errors']));
		self::assertStringNotContainsString('image-set', $r['css']);
	}

	#[DataProvider('bypasses')]
	public function testBypassesAreRejected(string $css, string $reason): void
	{
		$r = $this->compile($css);
		self::assertContains($reason, self::reasons($r['errors']), json_encode($r['errors']));
		self::assertStringNotContainsString('evil', $r['css']);
		self::assertStringNotContainsString('<', $r['css']);
		self::assertStringNotContainsString('@import', $r['css']);
	}

	public function testStyleElementCannotBeClosed(): void
	{
		$r = $this->compile('.a{content:"</style><script>alert(1)</script>"}</style><script>alert(2)</script><style>');
		self::assertNotSame([], $r['errors']);
		self::assertStringNotContainsString('<', $r['css']);
		self::assertStringContainsString('\\3c /style>', $r['css']);
		self::assertStringNotContainsString('alert(2)', $r['css']);
	}

	public function testValidPartsSurviveErrors(): void
	{
		$r = $this->compile(".a{color:red}\n.b{colr:blue;margin:0}\n.c{color:#zz}");
		self::assertSame('.trl-l-x .a{color:red}.trl-l-x .b{margin:0}', $r['css']);
		self::assertCount(2, $r['errors']);
	}

	public function testErrorsHaveLineAndColumn(): void
	{
		$r = $this->compile("\n\n  .a{colr:red}");
		self::assertSame('unknown_property', $r['errors'][0]['reason']);
		self::assertSame(3, $r['errors'][0]['line']);
		self::assertSame(6, $r['errors'][0]['column']);
		self::assertStringStartsWith('Line 3, column 6:', $r['errors'][0]['message']);
	}

	public function testColorFunctionsKeepTheirSyntax(): void
	{
		$r = $this->compile("\n.a{color:rgb(var(--x) / .5);colr:red}");
		self::assertSame('.trl-l-x .a{color:rgb(var(--x) / .5)}', $r['css']);
		self::assertSame([2, 29], [$r['errors'][0]['line'], $r['errors'][0]['column']]);
	}

	public function testLimits(): void
	{
		$r = $this->compile(str_repeat('.a{color:red}', 100), ['max_bytes' => 500]);
		self::assertSame('too_long', $r['errors'][0]['reason']);
		self::assertSame('', $r['css']);
		$r = $this->compile("\xff.a{}");
		self::assertSame('bad_encoding', $r['errors'][0]['reason']);
	}

	public function testUnscopedForModuleBaseCss(): void
	{
		$r = $this->compile('.trl-page *{box-sizing:border-box}', ['scope' => null]);
		self::assertSame('.trl-page *{box-sizing:border-box}', $r['css']);
	}

	public function testBaseCssFileCompilesWithoutErrors(): void
	{
		$r = $this->compile((string) file_get_contents(TRL_DIR . 'assets/css/base.css'), ['scope' => null]);
		self::assertSame([], $r['errors'], json_encode($r['errors']));
		self::assertStringContainsString('.trl-page{margin:0;', $r['css']);
	}
}
