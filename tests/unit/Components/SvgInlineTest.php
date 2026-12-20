<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\Svg;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\SvgRejected;

/** Встроенный в страницу SVG (Svg::inline): атаки, префикс id, атрибуты корня, отказы. */
#[CoversClass(Svg::class)]
final class SvgInlineTest extends TestCase
{
	private Svg $s;

	protected function setUp(): void
	{
		$this->s = new Svg(200000);
	}

	public function testXxeIsRejectedBeforeParsing(): void
	{
		self::assertSame('doctype', $this->reason('<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>'));
	}

	public function testBillionLaughsIsRejected(): void
	{
		$bomb = '<!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;&lol;">]><svg><text>&lol2;</text></svg>';
		self::assertSame('doctype', $this->reason($bomb));
	}

	/** @return array<string, array{string, string}> */
	public static function attacks(): array
	{
		return [
			'script' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><circle r="1"/></svg>', '<script'],
			'onload' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><circle r="1"/></svg>', 'onload'],
			'onclick on child' => ['<svg xmlns="http://www.w3.org/2000/svg"><circle r="1" onclick="alert(1)"/></svg>', 'onclick'],
			'foreignObject' => ['<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" src="javascript:alert(1)"/></foreignObject></svg>', 'foreignobject'],
			'xlink js' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="javascript:alert(1)"/></svg>', 'javascript'],
			'external use' => ['<svg xmlns="http://www.w3.org/2000/svg"><use href="https://evil.test/s.svg#a"/></svg>', 'evil.test'],
			'animate href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a><animate attributeName="href" to="javascript:alert(1)"/></a><use href="#x"><animate attributeName="href" values="javascript:alert(1)"/></use></svg>', 'javascript'],
			'set handler' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect><set attributeName="onmouseover" to="alert(1)"/></rect></svg>', 'onmouseover'],
			'entity encoded js' => ['<svg xmlns="http://www.w3.org/2000/svg"><use href="java&#x73;cript:alert(1)"/></svg>', 'script:'],
		];
	}

	#[DataProvider('attacks')]
	public function testAttacks(string $svg, string $forbidden): void
	{
		$r = $this->s->inline($svg);
		self::assertContains(true, array_column($r['removed'], 'dangerous'), json_encode($r['removed']));
		self::assertStringNotContainsString($forbidden, strtolower($r['svg']));
	}

	public function testStyleElementIsDroppedAndStyleAttributeFiltered(): void
	{
		$r = $this->s->inline('<svg xmlns="http://www.w3.org/2000/svg"><style>body{display:none}</style><rect style="fill:red;background:url(https://evil.test/x);behavior:url(x.htc)" fill="url(https://evil.test/g)"/><circle style="fill:red;behavior:url(x.htc)"/></svg>');
		self::assertSame('<svg><rect/><circle/></svg>', $r['svg']);
		self::assertNotContains(true, array_column($r['removed'], 'dangerous'));
	}

	public function testImagesOnlyFromSiteOrInlineRaster(): void
	{
		$r = $this->s->inline('<svg xmlns="http://www.w3.org/2000/svg"><image href="https://tracker.test/p.png"/><image href="data:image/png;base64,iVBORw0KGgo="/><image href="data:image/svg+xml;base64,PHN2Zz4="/></svg>');
		self::assertSame('<svg><image/><image href="data:image/png;base64,iVBORw0KGgo="/><image/></svg>', $r['svg']);
	}

	public function testIdsArePrefixedWithReferences(): void
	{
		$r = $this->s->inline('<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10" aria-labelledby="t"><title id="t">Logo</title><defs><linearGradient id="g"><stop offset="0" stop-color="red"/></linearGradient></defs><rect fill="url(#g)" style="stroke:url(#g)"/><use xlink:href="#g"/></svg>', 'hero');
		self::assertSame('<svg viewBox="0 0 10 10" aria-labelledby="trl-hero-t"><title id="trl-hero-t">Logo</title><defs><linearGradient id="trl-hero-g"><stop offset="0" stop-color="red"/></linearGradient></defs><rect fill="url(#trl-hero-g)" style="stroke:url(#trl-hero-g)"/><use xlink:href="#trl-hero-g"/></svg>', $r['svg']);
	}

	public function testRootAttributesAndCdataText(): void
	{
		$r = $this->s->inline('<svg xmlns="http://www.w3.org/2000/svg"><text><![CDATA[<script>x</script>]]></text></svg>', '', ['class' => 'x', 'role' => 'img', 'aria-label' => 'L']);
		self::assertSame('<svg class="x" role="img" aria-label="L"><text>&lt;script&gt;x&lt;/script&gt;</text></svg>', $r['svg']);
	}

	public function testMalformedAndNonSvgAreRefused(): void
	{
		self::assertSame('parse_error', $this->reason('<svg><circle></svg>'));
		self::assertSame('not_svg', $this->reason('<html><body/></html>'));
		self::assertSame('empty', $this->reason('  '));
	}

	private function reason(string $svg): string
	{
		try {
			$this->s->inline($svg);
		} catch (SvgRejected $e) {
			return $e->reason;
		}
		self::fail('expected SvgRejected');
	}
}
