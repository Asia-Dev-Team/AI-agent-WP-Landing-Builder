<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssError;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\Selectors;
use AsiaDevTeam\LandingBuilder\Style\Css\UrlPolicy;

final class SelectorsConditionsTest extends TestCase
{
	/** @return iterable<string, array{string, list<string>}> */
	public static function scoped(): iterable
	{
		yield 'descendant' => ['.card h3', ['.trl-l-x .card h3']];
		yield 'list' => ['a:hover, a:focus-visible', ['.trl-l-x a:hover', '.trl-l-x a:focus-visible']];
		yield 'combinators' => ['.nav > li + li ~ li', ['.trl-l-x .nav>li+li~li']];
		yield 'body is the root' => ['body', ['.trl-l-x']];
		yield 'root custom properties' => [':root', ['.trl-l-x']];
		yield 'body child' => ['body > main .a', ['.trl-l-x>main .a']];
		yield 'html body' => ['html body .a', ['.trl-l-x .a']];
		yield 'body with class' => ['body.dark .a', ['.trl-l-x.dark .a']];
		yield 'pseudo-element' => ['.btn::before', ['.trl-l-x .btn::before']];
		yield 'legacy pseudo-element' => ['.btn:after', ['.trl-l-x .btn::after']];
		yield 'nth' => ['li:nth-child(2n+1)', ['.trl-l-x li:nth-child(2n+1)']];
		yield 'nth minus' => ['li:nth-child(2n-1)', ['.trl-l-x li:nth-child(2n-1)']];
		yield 'nth of' => ['li:nth-child(odd of .x)', ['.trl-l-x li:nth-child(odd of .x)']];
		yield 'is where not' => [':is(h1, h2):not(.a) :where(p)', ['.trl-l-x :is(h1,h2):not(.a) :where(p)']];
		yield 'has relative' => ['.card:has(> img)', ['.trl-l-x .card:has(>img)']];
		yield 'attribute' => ['a[href^="https://" i]', ['.trl-l-x a[href^="https://" i]']];
		yield 'attribute bare' => ['[data-state=open]', ['.trl-l-x [data-state="open"]']];
		yield 'id' => ['#hero', ['.trl-l-x #hero']];
		yield 'node classes' => ['.trl-n-hero:hover .trl-n-title', ['.trl-l-x .trl-n-hero:hover .trl-n-title']];
		yield 'escaped class' => ['.\\31 0col', ['.trl-l-x .\\31 0col']];
		yield 'universal' => ['* + *', ['.trl-l-x *+*']];
		yield 'lang dir' => [':lang(ru) :dir(rtl)', ['.trl-l-x :lang(ru) :dir(rtl)']];
		yield 'descendant element after class' => ['.a div', ['.trl-l-x .a div']];
	}

	#[DataProvider('scoped')]
	public function testScoped(string $selector, array $expected): void
	{
		self::assertSame($expected, (new Selectors())->scopeString($selector, '.trl-l-x'));
	}

	/** @return iterable<string, array{string}> */
	public static function badSelectors(): iterable
	{
		yield 'nesting' => ['&:hover'];
		yield 'namespace' => ['svg|a'];
		yield 'part' => ['x-a::part(label)'];
		yield 'slotted' => ['::slotted(p)'];
		yield 'host' => [':host'];
		yield 'unknown pseudo' => [':hovr'];
		yield 'bad id' => ['#1a'];
		yield 'leading combinator' => ['> a'];
		yield 'trailing combinator' => ['a >'];
		yield 'double combinator' => ['a > + b'];
		yield 'empty in list' => ['a,,b'];
		yield 'braces' => ['a{color:red}'];
		yield 'element glued after class (comment)' => ['.a/**/div'];
		yield 'pseudo-element not last' => ['a::before .b'];
		yield 'bad nth' => ['li:nth-child(foo)'];
		yield 'style close' => ['a</style>'];
		yield 'at' => ['@media'];
		yield 'unclosed attribute' => ['a[href'];
		yield 'bad attribute op' => ['a[href!=x]'];
	}

	#[DataProvider('badSelectors')]
	public function testBadSelectors(string $selector): void
	{
		$this->expectException(CssError::class);
		(new Selectors())->scopeString($selector, '.trl-l-x');
	}

	private function conditions(): Conditions
	{
		return new Conditions(new CssValueValidator(new UrlPolicy('/wp-content/uploads')), new Selectors());
	}

	/** @return iterable<string, array{string, string}> */
	public static function media(): iterable
	{
		yield 'type and feature' => ['screen and (min-width: 48em)', 'screen and (min-width:48em)'];
		yield 'range' => ['(width >= 768px)', '(width>=768px)'];
		yield 'double range' => ['(400px < width <= 800px)', '(400px<width<=800px)'];
		yield 'reduced motion' => ['(prefers-reduced-motion: reduce)', '(prefers-reduced-motion:reduce)'];
		yield 'and' => ['(hover: hover) and (pointer: fine)', '(hover:hover) and (pointer:fine)'];
		yield 'not type' => ['not print', 'not print'];
		yield 'only' => ['only screen and (orientation: landscape)', 'only screen and (orientation:landscape)'];
		yield 'list' => ['screen, print', 'screen,print'];
		yield 'nested or' => ['((min-width: 1px) or (max-width: 2px))', '((min-width:1px) or (max-width:2px))'];
		yield 'not condition' => ['not (hover: hover)', 'not (hover:hover)'];
		yield 'boolean' => ['(hover)', '(hover)'];
		yield 'ratio' => ['(min-aspect-ratio: 16/9)', '(min-aspect-ratio:16/9)'];
		yield 'resolution' => ['(min-resolution: 2dppx)', '(min-resolution:2dppx)'];
		yield 'color scheme' => ['(prefers-color-scheme: dark)', '(prefers-color-scheme:dark)'];
		yield 'case' => ['SCREEN AND (MIN-WIDTH: 10px)', 'screen and (min-width:10px)'];
	}

	#[DataProvider('media')]
	public function testMedia(string $query, string $expected): void
	{
		self::assertSame($expected, $this->conditions()->mediaString($query));
	}

	/** @return iterable<string, array{string}> */
	public static function badMedia(): iterable
	{
		yield 'unknown type' => ['tv'];
		yield 'unknown feature' => ['(foo: 1)'];
		yield 'bad value' => ['(orientation: diagonal)'];
		yield 'no unit' => ['(min-width: 10)'];
		yield 'mixed and or' => ['(a) and (b) or (c)'];
		yield 'or after type' => ['screen and (hover) or (pointer)'];
		yield 'mixed range directions' => ['(400px < width > 800px)'];
		yield 'min on discrete' => ['(min-orientation: portrait)'];
		yield 'empty' => [''];
		yield 'stray comma' => ['screen,,print'];
		yield 'script' => ['screen and (min-width: expression(1))'];
	}

	#[DataProvider('badMedia')]
	public function testBadMedia(string $query): void
	{
		$this->expectException(CssError::class);
		$this->conditions()->mediaString($query);
	}

	public function testContainerAndSupports(): void
	{
		$c = $this->conditions();
		self::assertSame('card (min-width:30rem)', $c->container('card (min-width: 30rem)'));
		self::assertSame('(inline-size>400px)', $c->container('(inline-size > 400px)'));
		self::assertSame('(display:grid) and (not (display:inline-grid))', $c->supports('(display: grid) and (not (display: inline-grid))'));
		self::assertSame('selector(.a:has(b))', $c->supports('selector(.a:has(b))'));
		$this->expectException(CssError::class);
		$c->supports('(behavior: url(x.htc))');
	}
}
