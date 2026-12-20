<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\Svg;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\SvgRejected;

/**
 * Очистка загружаемого SVG-файла (Svg::file): известные атаки (XSS через script, события,
 * javascript:-ссылки, анимации, стили, foreignObject, чужие пространства имён; XXE и раздувание
 * сущностей; внешние ресурсы), сохранение безопасной разметки, размеры.
 */
#[CoversClass(Svg::class)]
final class SvgFileTest extends TestCase
{
    private const NS = 'xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"';

    private function clean(string $svg): array
    {
        return (new Svg(1024 * 1024))->file($svg);
    }

    /** Результат без опасного: ни script, ни on*, ни javascript:, ни внешних ссылок. */
    private static function assertSafe(string $out): void
    {
        $flat = strtolower((string) preg_replace('/\s+/', '', html_entity_decode($out, ENT_QUOTES | ENT_XML1)));
        self::assertStringNotContainsString('<script', $flat);
        self::assertStringNotContainsString('javascript:', $flat);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+=/i', $out);
        self::assertStringNotContainsString('foreignobject', $flat);
        self::assertStringNotContainsString('evil.example', $flat);
        $dom = new \DOMDocument();
        self::assertTrue($dom->loadXML($out, LIBXML_NONET), 'output is well-formed XML');
        self::assertSame('svg', $dom->documentElement?->localName);
    }

    /** @return iterable<string, array{string}> */
    public static function attacks(): iterable
    {
        $ns = self::NS;
        yield 'script element' => ["<svg {$ns}><script>alert(1)</script><rect width=\"1\" height=\"1\"/></svg>"];
        yield 'script with xlink:href' => ["<svg {$ns}><script xlink:href=\"https://evil.example/x.js\"/></svg>"];
        yield 'uppercase SCRIPT' => ["<svg {$ns}><SCRIPT>alert(1)</SCRIPT></svg>"];
        yield 'onload on root' => ["<svg {$ns} onload=\"alert(1)\"><rect/></svg>"];
        yield 'onclick on child' => ["<svg {$ns}><rect onclick=\"alert(1)\" width=\"5\" height=\"5\"/></svg>"];
        yield 'mixed case event' => ["<svg {$ns}><circle OnMouseOver=\"alert(1)\" r=\"3\"/></svg>"];
        yield 'a with javascript href' => ["<svg {$ns}><a xlink:href=\"javascript:alert(1)\"><text>x</text></a></svg>"];
        yield 'a with entity-encoded javascript' => ["<svg {$ns}><a href=\"&#106;avascript:alert(1)\"><rect/></a></svg>"];
        yield 'use with external href' => ["<svg {$ns}><use href=\"https://evil.example/sprite.svg#icon\"/></svg>"];
        yield 'use with data svg' => ["<svg {$ns}><use href=\"data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=#x\"/></svg>"];
        yield 'image external' => ["<svg {$ns}><image href=\"https://evil.example/track.png\" width=\"1\" height=\"1\"/></svg>"];
        yield 'image svg data uri' => ["<svg {$ns}><image xlink:href=\"data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+\"/></svg>"];
        yield 'animate href to javascript' => ["<svg {$ns}><a><animate attributeName=\"href\" to=\"javascript:alert(1)\"/><text>x</text></a></svg>"];
        yield 'set onclick' => ["<svg {$ns}><rect><set attributeName=\"onclick\" to=\"alert(1)\"/></rect></svg>"];
        yield 'animate xlink:href' => ["<svg {$ns}><animate attributeName=\"xlink:href\" values=\"javascript:alert(1)\"/></svg>"];
        yield 'foreignObject with html' => ["<svg {$ns}><foreignObject><iframe xmlns=\"http://www.w3.org/1999/xhtml\" src=\"javascript:alert(1)\"/></foreignObject></svg>"];
        yield 'xhtml namespace script' => ["<svg {$ns} xmlns:h=\"http://www.w3.org/1999/xhtml\"><h:script>alert(1)</h:script></svg>"];
        yield 'style import' => ["<svg {$ns}><style>@import url(https://evil.example/x.css);</style><rect/></svg>"];
        yield 'style external url' => ["<svg {$ns}><style>rect{fill:url(https://evil.example/p.svg#a)}</style><rect/></svg>"];
        yield 'style escape trick' => ["<svg {$ns}><style>rect{background:url(\\6a avascript:alert(1))}</style></svg>"];
        yield 'style attribute javascript url' => ["<svg {$ns}><rect style=\"fill:url(javascript:alert(1))\"/></svg>"];
        yield 'style attribute expression' => ["<svg {$ns}><rect style=\"width:expression(alert(1))\"/></svg>"];
        yield 'fill external url' => ["<svg {$ns}><rect fill=\"url(https://evil.example/g.svg#g)\"/></svg>"];
        yield 'feImage external' => ["<svg {$ns}><filter id=\"f\"><feImage href=\"https://evil.example/i.png\"/></filter></svg>"];
        yield 'handler element' => ["<svg {$ns}><handler type=\"text/javascript\">alert(1)</handler></svg>"];
        yield 'xml:base' => ["<svg {$ns} xml:base=\"https://evil.example/\"><use href=\"#a\"/></svg>"];
        yield 'iframe element' => ["<svg {$ns}><iframe src=\"https://evil.example\"/></svg>"];
        yield 'comment with script' => ["<svg {$ns}><!-- <script>alert(1)</script> --><rect/></svg>"];
        yield 'cdata script text' => ["<svg {$ns}><script><![CDATA[alert(1)]]></script></svg>"];
        yield 'whitespace in scheme' => ["<svg {$ns}><a xlink:href=\" java&#x09;script:alert(1)\"><rect/></a></svg>"];
    }

    #[DataProvider('attacks')]
    public function testAttacksAreNeutralised(string $svg): void
    {
        $r = $this->clean($svg);
        self::assertSafe($r['svg']);
        self::assertNotSame([], $r['removed'], 'the report lists what was removed');
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejected(): iterable
    {
        $ns = self::NS;
        yield 'XXE external entity' => ["<?xml version=\"1.0\"?><!DOCTYPE svg [<!ENTITY x SYSTEM \"file:///etc/passwd\">]><svg {$ns}><text>&x;</text></svg>", 'doctype'];
        yield 'billion laughs' => ["<!DOCTYPE svg [<!ENTITY a \"aaaa\"><!ENTITY b \"&a;&a;&a;&a;\">]><svg {$ns}><text>&b;</text></svg>", 'doctype'];
        yield 'public doctype' => ["<!DOCTYPE svg PUBLIC \"-//W3C//DTD SVG 1.1//EN\" \"http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd\"><svg {$ns}/>", 'doctype'];
        yield 'xml-stylesheet' => ["<?xml version=\"1.0\"?><?xml-stylesheet href=\"https://evil.example/x.xsl\" type=\"text/xsl\"?><svg {$ns}/>", 'processing_instruction'];
        yield 'not well-formed' => ["<svg {$ns}><rect></svg>", 'parse_error'];
        yield 'root is html' => ['<html><svg/></html>', 'not_svg'];
        yield 'root in another namespace' => ['<svg xmlns="http://www.w3.org/1999/xhtml"/>', 'not_svg'];
        yield 'svgz' => ["\x1F\x8B\x08\x00compressed", 'compressed'];
        yield 'utf-16' => ["\xFF\xFE<\x00s\x00", 'encoding'];
        yield 'latin-1 declared' => ["<?xml version=\"1.0\" encoding=\"ISO-8859-1\"?><svg {$ns}/>", 'encoding'];
        yield 'undeclared entity' => ["<svg {$ns}><text>&nbsp;</text></svg>", 'parse_error'];
    }

    #[DataProvider('rejected')]
    public function testUnsafeDocumentsAreRejected(string $svg, string $reason): void
    {
        try {
            $this->clean($svg);
            self::fail('expected SvgRejected');
        } catch (SvgRejected $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testTooLargeIsRejected(): void
    {
        $this->expectException(SvgRejected::class);
        (new Svg(1000))->file('<svg xmlns="http://www.w3.org/2000/svg">' . str_repeat(' ', 2000) . '</svg>');
    }

    public function testSafeIconIsKept(): void
    {
        $svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<svg ' . self::NS . ' viewBox="0 0 24 24" width="48" height="48" role="img" aria-label="Phone">'
            . '<title>Phone</title><defs><linearGradient id="g"><stop offset="0" stop-color="#f00"/><stop offset="1" stop-color="#00f"/></linearGradient>'
            . '<symbol id="s"><path d="M0 0h24v24H0z"/></symbol></defs>'
            . '<style>.a{fill:url(#g)} @media (prefers-reduced-motion: reduce){.a{animation:none}}</style>'
            . '<g class="a" transform="translate(1 1)"><use xlink:href="#s"/><circle cx="12" cy="12" r="5" fill="url(#g)" style="opacity:.5"/>'
            . '<animateTransform attributeName="transform" type="rotate" from="0 12 12" to="360 12 12" dur="2s" repeatCount="indefinite"/></g>'
            . '<image width="1" height="1" href="data:image/png;base64,iVBORw0KGgo="/>'
            . '<text x="1" y="20" font-family="Arial">Звонок ☎</text></svg>';
        $r = $this->clean($svg);
        self::assertSame([], $r['removed']);
        self::assertSame(48, $r['width']);
        self::assertSame(48, $r['height']);
        foreach (['<title>Phone</title>', 'linearGradient id="g"', 'fill="url(#g)"', 'xlink:href="#s"', 'animateTransform', 'data:image/png;base64', 'Звонок ☎', '.a{fill:url(#g)}'] as $part) {
            self::assertStringContainsString($part, $r['svg']);
        }
        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $r['svg']);
    }

    public function testLinkIsUnwrappedKeepingContent(): void
    {
        $r = $this->clean('<svg ' . self::NS . '><a href="https://example.com"><rect id="kept" width="2" height="2"/></a></svg>');
        self::assertStringContainsString('id="kept"', $r['svg']);
        self::assertStringNotContainsString('<a', $r['svg']);
        self::assertStringNotContainsString('example.com', $r['svg']);
    }

    public function testMissingNamespaceIsAdded(): void
    {
        $r = $this->clean('<svg viewBox="0 0 10 5"><rect width="10" height="5"/></svg>');
        self::assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $r['svg']);
        self::assertSame([10, 5], [$r['width'], $r['height']]);
    }

    public function testDimensionsFromViewBoxAndOneSide(): void
    {
        $r = $this->clean('<svg xmlns="http://www.w3.org/2000/svg" width="100px" viewBox="0 0 200 50"/>');
        self::assertSame([100, 25], [$r['width'], $r['height']]);
        $r = $this->clean('<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="2em"/>');
        self::assertSame([null, null], [$r['width'], $r['height']]);
    }

    public function testForeignAttributesAndMetadataRemoved(): void
    {
        $r = $this->clean('<svg ' . self::NS . ' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" inkscape:version="1.0"><metadata><x/></metadata><rect data-x="1" width="1" height="1"/></svg>');
        self::assertStringNotContainsString('inkscape:version', $r['svg']);
        self::assertStringNotContainsString('<metadata', $r['svg']);
        self::assertStringNotContainsString('data-x', $r['svg']);
    }
}
