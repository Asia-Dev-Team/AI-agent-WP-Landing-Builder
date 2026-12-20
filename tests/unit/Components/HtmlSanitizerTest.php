<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\UrlPolicy;

#[CoversClass(HtmlSanitizer::class)]
final class HtmlSanitizerTest extends TestCase
{
	private HtmlSanitizer $s;

	protected function setUp(): void
	{
		$this->s = new HtmlSanitizer(new UrlPolicy(['http', 'https', 'mailto', 'tel'], [], 'example.test'));
	}

	/** @return array<string, array{string}> */
	public static function attacks(): array
	{
		return [
			'script' => ['<p>x</p><script>alert(1)</script>'],
			'onerror' => ['<img src="https://example.test/a.png" onerror="alert(1)">'],
			'js href' => ['<a href="javascript:alert(1)">x</a>'],
			'js href upper' => ['<a href="JaVaScRiPt:alert(1)">x</a>'],
			'js href entity' => ['<a href="java&#115;cript:alert(1)">x</a>'],
			'js href hex entity' => ['<a href="&#x6A;avascript:alert(1)">x</a>'],
			'js href tab' => ["<a href=\"java\tscript:alert(1)\">x</a>"],
			'js href newline' => ["<a href=\"java\nscript:alert(1)\">x</a>"],
			'js href leading space' => ['<a href="  javascript:alert(1)">x</a>'],
			'vbscript' => ['<a href="vbscript:msgbox(1)">x</a>'],
			'data html' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
			'iframe' => ['<iframe src="https://evil.test"></iframe>'],
			'iframe srcdoc' => ['<iframe srcdoc="<script>alert(1)</script>"></iframe>'],
			'object' => ['<object data="x.swf"></object>'],
			'embed' => ['<embed src="x.swf">'],
			'form' => ['<form action="https://evil.test"><input name="p"></form>'],
			'svg onload' => ['<svg onload="alert(1)"></svg>'],
			'svg script' => ['<svg><script>alert(1)</script></svg>'],
			'math' => ['<math><mtext><img src=x onerror=alert(1)></mtext></math>'],
			'base' => ['<base href="https://evil.test/">'],
			'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.test">'],
			'link' => ['<link rel="stylesheet" href="https://evil.test/x.css">'],
			'event on div' => ['<div onclick="alert(1)">x</div>'],
			'formaction' => ['<button formaction="javascript:alert(1)">x</button>'],
			'details ontoggle' => ['<details open ontoggle="alert(1)"><summary>x</summary></details>'],
		];
	}

	#[DataProvider('attacks')]
	public function testAttacksAreRemovedAndMarkedDangerous(string $html): void
	{
		$r = $this->s->sanitize($html);
		self::assertTrue($r['dangerous'], 'dangerous for: ' . $html . ' → ' . json_encode($r['removed']));
		$out = strtolower($r['html']);
		foreach (['<script', 'onerror', 'onload', 'onclick', 'ontoggle', 'javascript:', 'vbscript:', 'data:text', '<iframe', '<object', '<embed', '<form', '<base', '<meta', '<link', 'formaction', 'srcdoc'] as $bad) {
			self::assertStringNotContainsString($bad, $out, $html);
		}
	}

	public function testNoscriptAndTemplateAreDroppedWithContent(): void
	{
		// mXSS classic: in a browser with scripts on, <noscript> content is raw text
		$r = $this->s->sanitize('<noscript><p title="</noscript><img src=x onerror=alert(1)>"></p></noscript><template><b>t</b></template>ok');
		self::assertSame('ok', $r['html']);
	}

	public function testStyleElementAndAttributeAreRemoved(): void
	{
		$r = $this->s->sanitize('<style>body{display:none}</style><p style="position:fixed;inset:0">x</p>');
		self::assertSame('<p>x</p>', $r['html']);
		self::assertTrue($r['dangerous'], 'style element is dangerous');
	}

	public function testAllowedContentIsKept(): void
	{
		$html = '<h2 id="prices">Цены</h2><p>Текст <strong>жирный</strong>, <em>курсив</em>, <a href="/contacts/" title="t">ссылка</a>, <a href="tel:+15550100">звонок</a>.</p><ul><li>1</li></ul><table><thead><tr><th scope="col">A</th></tr></thead><tbody><tr><td colspan="2">B</td></tr></tbody></table><blockquote cite="https://example.test/q">Q</blockquote>';
		$r = $this->s->sanitize($html);
		self::assertFalse($r['dangerous']);
		self::assertSame([], $r['removed']);
		self::assertSame(str_replace('tel:+', 'tel:&#43;', $html), $r['html'], 'the library encodes "+" in attributes');
	}

	public function testTextIsEncodedFaithfully(): void
	{
		self::assertSame('<p>5 &lt; 6 &amp;amp; &#34;q&#34;</p>', $this->s->clean('<p>5 &lt; 6 &amp;amp; "q"</p>'));
	}

	public function testBlankTargetGetsNoopener(): void
	{
		self::assertSame('<a href="https://example.test/" target="_blank" rel="noopener">x</a>', $this->s->clean('<a href="https://example.test/" target="_blank">x</a>'));
		self::assertSame('<a href="https://example.test/" target="_blank" rel="nofollow noopener">x</a>', $this->s->clean('<a href="https://example.test/" target="_blank" rel="nofollow evil">x</a>'));
	}

	public function testImagesOnlyFromTheSite(): void
	{
		self::assertSame('<img src="https://example.test/a.png" alt loading="lazy" decoding="async" />', $this->s->clean('<img src="https://example.test/a.png">'));
		self::assertSame('', $this->s->clean('<img src="https://tracker.test/p.gif">'));
		self::assertSame('<img src="/wp-content/uploads/a.png" alt="A" loading="lazy" decoding="async" />', $this->s->clean('<img src="/wp-content/uploads/a.png" alt="A">'));
	}

	public function testBackslashAndUserinfoImagesAreExternal(): void
	{
		foreach (['\\/evil.test/p.gif', 'https://evil.test\\@example.test/p.gif', 'https://x@example.test/p.gif', '/\\evil.test/p.gif'] as $src) {
			self::assertSame('', $this->s->clean('<img src="' . $src . '">'), $src);
			$h = $this->s->clean('<img src="/a.png" srcset="/a.png 1x, ' . $src . ' 2x">');
			self::assertStringNotContainsString('evil', $h, $src);
			self::assertStringNotContainsString('srcset', $h, $src);
		}
	}

	public function testInlineModeUnwrapsBlocks(): void
	{
		self::assertSame('Заголовок <em>и</em> текст ', $this->s->clean('<p>Заголовок <em>и</em> текст</p>', HtmlSanitizer::INLINE));
	}

	public function testNoInteractiveUnwrapsLinks(): void
	{
		self::assertSame('<strong>x</strong> y', $this->s->clean('<strong>x</strong> <a href="/a">y</a>', HtmlSanitizer::INLINE, true));
	}

	public function testUnknownElementsAreUnwrappedHarmlessly(): void
	{
		$r = $this->s->sanitize('<font color="red">red</font><center>c</center>');
		self::assertSame('redc', $r['html']);
		self::assertFalse($r['dangerous']);
		self::assertNotSame([], $r['removed']);
	}

	public function testReservedClassesAndIdsAreDropped(): void
	{
		self::assertSame('<p class="ok">x</p>', $this->s->clean('<p class="trl-page ok" id="trl-main">x</p>'));
		self::assertSame('<p data-x="1" aria-label="L">x</p>', $this->s->clean('<p data-x="1" data-trl-actions="a" aria-label="L">x</p>'));
	}

	public function testOversizedInputIsRefused(): void
	{
		$s = new HtmlSanitizer(new UrlPolicy(['https']), 10);
		$r = $s->sanitize('<p>12345678901</p>');
		self::assertSame('', $r['html']);
		self::assertSame('too_large', $r['removed'][0]['reason']);
	}
}
