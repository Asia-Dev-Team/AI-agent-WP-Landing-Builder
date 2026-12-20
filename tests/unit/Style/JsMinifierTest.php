<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Style\Assets\JsMinifier;

final class JsMinifierTest extends TestCase
{
	/** @return iterable<string, array{string, string}> */
	public static function cases(): iterable
	{
		yield 'comments and spaces' => ["// line\nvar a = 1; /* block */ var b = a + 2;\n", 'var a=1;var b=a+2'];
		yield 'keeps word separation' => ['return  typeof x', 'return typeof x'];
		yield 'unary plus' => ['a = b + +c; d = e - -f;', 'a=b+ +c;d=e- -f'];
		yield 'strings untouched' => ["s = 'a  //  b' + \"c /* d */\";", "s='a  //  b'+\"c /* d */\""];
		yield 'escaped quote' => ["s = 'it\\'s  // x';", "s='it\\'s  // x'"];
		yield 'regex after =' => ['r = /ab+c\\/\\/ "x/gi;', 'r=/ab+c\\/\\/ "x/gi'];
		yield 'regex after return' => ["function f(s){return /'/.test(s)}", "function f(s){return/'/.test(s)}"];
		yield 'regex class with slash' => ['r = /[/]+/g;', 'r=/[/]+/g'];
		yield 'division' => ['x = a / b / c;', 'x=a/b/c'];
		yield 'asi return' => ["return\nx", "return\nx"];
		yield 'newline dropped after operator' => ["a = b &&\n c", 'a=b&&c'];
		yield 'newline dropped before brace' => ["if (a) {\n  b()\n}\n", "if(a){b()}"];
		yield 'number dot' => ['x = 1 .toString()', 'x=1 .toString()'];
		yield 'postfix then newline' => ["a++\nb", "a++\nb"];
	}

	#[DataProvider('cases')]
	public function testMinify(string $in, string $out): void
	{
		self::assertSame($out, JsMinifier::minify($in));
	}

	public function testBundleMinifiedModuleByModule(): void
	{
		$js = "/* trl:components */\n(function () {\n  // c\n  var a = 1;\n})();\n;\n/* trl:events */\n(function () {\n  var b = 2;\n})();\n";
		// each module minified on its own, markers stay
		self::assertSame("/* trl:components */\n(function(){var a=1})();\n/* trl:events */\n(function(){var b=2})();\n", JsMinifier::minifyBundle($js));
		self::assertSame('', JsMinifier::minifyBundle(''));
	}

	public function testEveryBundledModuleEndsWithSemicolon(): void
	{
		// two IIFEs without a separator would be parsed as a call of the first module's result
		$bundle = "/* trl:components */\n(function () { window.a = 1; })()\n;\n/* trl:events */\n(function () { window.b = 2; })()\n;\n";
		$out = JsMinifier::minifyBundle($bundle);
		foreach (explode("\n", trim($out)) as $line) {
			if ($line !== '' && !str_starts_with($line, '/* trl:')) {
				self::assertStringEndsWith(';', $line, 'module line: ' . $line);
			}
		}
		self::assertStringContainsString('/* trl:events */', $out);
	}
}
