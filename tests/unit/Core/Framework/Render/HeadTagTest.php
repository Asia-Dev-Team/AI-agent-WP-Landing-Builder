<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Render;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Html;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;

/**
 * Элемент <head> — граница всего, что модули кладут в <head>: разрешённые теги (title, meta, link, script, style;
 * без base и noscript), ключи де-дупликации (meta — по имени или свой ключ; link — один на rel для canonical и т. п.,
 * один на hreflang для alternate, иначе rel+href), безопасная сериализация (имена атрибутов без учёта регистра,
 * без on*, style, srcdoc, formaction и значений-не-скаляров; href/src/imagesrcset только безопасных схем, без
 * управляющих символов, пробелов, «\» и user:pass@; data: — только растровые картинки и манифест; скрипты, стили,
 * prefetch/prerender и preload кроме image/font/fetch — только со своего сайта (схема, хост, порт home_url) или
 * по https с хоста, разрешённого кодом; meta http-equiv — только content-language и x-ua-compatible),
 * экранирование Html::esc, JSON в script, CSS в style.
 */
#[CoversClass(HeadTag::class)]
#[CoversClass(Html::class)]
final class HeadTagTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        trl_tests_reset_wp_state(); // home_url() → http://example.test: «свой сайт» для скриптов и стилей
        self::resetHosts();
    }

    protected function tearDown(): void
    {
        self::resetHosts();
        trl_tests_reset_wp_state();
        parent::tearDown();
    }

    private static function resetHosts(): void
    {
        (new \ReflectionProperty(HeadTag::class, 'hosts'))->setValue(null, []);
    }

    // ---------------------------------------------------------------- теги

    /** @return iterable<string, array{string}> */
    public static function forbiddenTags(): iterable
    {
        foreach (['base', 'BASE', 'div', 'body', 'iframe', 'object', 'Title', 'SCRIPT', 'svg', '', 'noscript', 'NOSCRIPT', 'template'] as $t) {
            yield "«{$t}»" => [$t];
        }
    }

    #[DataProvider('forbiddenTags')]
    public function testOnlyHeadTagsAreAllowed(string $tag): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HeadTag($tag);
    }

    /** base перенаправил бы все относительные адреса страницы. */
    public function testBaseIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('base');
        new HeadTag('base', ['href' => '/']);
    }

    // ---------------------------------------------------------------- фабрики и ключи

    public function testFactoriesSetKeysAndOrder(): void
    {
        $t = HeadTag::title('Hi');
        self::assertSame(['title', 'title', 10], [$t->tag, $t->key, $t->order]);

        $m = HeadTag::meta('Description', 'Text');
        self::assertSame(['name' => 'Description', 'content' => 'Text'], $m->attrs);
        self::assertSame('meta:name=description', $m->key, 'ключ — в нижнем регистре');
        self::assertSame(30, $m->order);
        self::assertSame('meta:property=og:title', HeadTag::meta('og:title', 'T', 'property', 35)->key);
        self::assertSame(35, HeadTag::meta('og:title', 'T', 'property', 35)->order);

        $j = HeadTag::jsonld(['@type' => 'Thing']);
        self::assertSame(['script', ['type' => 'application/ld+json'], 'jsonld', 90], [$j->tag, $j->attrs, $j->key, $j->order]);
        self::assertSame(['jsonld:faq', 91], [HeadTag::jsonld([], 'jsonld:faq', 91)->key, HeadTag::jsonld([], 'jsonld:faq', 91)->order]);
        self::assertNull((new HeadTag('meta', ['charset' => 'utf-8']))->key);
        self::assertSame(50, (new HeadTag('meta'))->order);
    }

    public function testMetaAttrIsNormalizedAndCustomKeyAllowsSeveralTagsWithOneName(): void
    {
        $m = HeadTag::meta('og:title', 'T', 'Property');
        self::assertSame(['property' => 'og:title', 'content' => 'T'], $m->attrs, 'имя атрибута — в нижнем регистре');
        self::assertSame('meta:property=og:title', $m->key);
        self::assertSame('<meta property="og:title" content="T">', $m->html());

        $a = HeadTag::meta('og:image', 'https://e.test/1.jpg', 'property', 35, 'meta:og:image:0');
        $b = HeadTag::meta('og:image', 'https://e.test/2.jpg', 'property', 35, 'meta:og:image:1');
        self::assertSame(['meta:og:image:0', 'meta:og:image:1'], [$a->key, $b->key], 'og:image, article:tag — свой ключ на каждый тег');
        self::assertSame(['property' => 'og:image', 'content' => 'https://e.test/2.jpg'], $b->attrs);
    }

    /** @return iterable<string, array{string, string, array, string}> */
    public static function linkKeys(): iterable
    {
        foreach (['canonical', 'prev', 'next', 'manifest', 'license', 'shortlink', 'search', 'author'] as $rel) {
            yield "{$rel} — один на страницу" => [$rel, '/a', [], 'link:' . $rel];
        }
        yield 'rel в другом регистре и с пробелами' => [' Canonical ', 'https://e.test/a', [], 'link:canonical'];
        yield 'alternate + hreflang — один на язык' => ['alternate', 'https://e.test/en/', ['hreflang' => 'EN-us'], 'link:alternate:en-us'];
        yield 'alternate + HREFLANG в верхнем регистре' => ['alternate', 'https://e.test/en/', ['HREFLANG' => 'en'], 'link:alternate:en'];
        yield 'alternate без hreflang — по адресу' => ['alternate', '/feed.xml', ['type' => 'application/rss+xml'], 'link:alternate:/feed.xml'];
        yield 'alternate с hreflang-не-строкой — по адресу' => ['alternate', '/x', ['hreflang' => 5], 'link:alternate:/x'];
        yield 'stylesheet — rel + href' => ['stylesheet', '/a.css', [], 'link:stylesheet:/a.css'];
        yield 'preload — rel + href' => ['preload', '/f.woff2', ['as' => 'font'], 'link:preload:/f.woff2'];
    }

    #[DataProvider('linkKeys')]
    public function testLinkKeys(string $rel, string $href, array $attrs, string $key): void
    {
        $l = HeadTag::link($rel, $href, $attrs);
        self::assertSame($key, $l->key);
        self::assertSame(40, $l->order);
    }

    public function testLinkExplicitKeyAndOrderWin(): void
    {
        $l = HeadTag::link('canonical', '/x', [], 'canonical', 41);
        self::assertSame(['canonical', 41], [$l->key, $l->order]);
        $l = HeadTag::link('canonical', 'https://e.test/a', ['hreflang' => 'ru', 'rel' => 'ignored']);
        self::assertSame(['rel' => 'canonical', 'href' => 'https://e.test/a', 'hreflang' => 'ru'], $l->attrs, 'rel и href нельзя перебить');
    }

    public function testLinkRelAndHrefCannotBeOverriddenByCaseVariants(): void
    {
        $l = HeadTag::link('canonical', 'https://e.test/a', ['HREF' => 'https://evil.test/', 'Rel' => 'stylesheet', 'rEl' => 'x', 'Media' => 'all']);
        self::assertSame(['rel' => 'canonical', 'href' => 'https://e.test/a', 'media' => 'all'], $l->attrs);
        self::assertSame('link:canonical', $l->key);
        self::assertSame('<link rel="canonical" href="https://e.test/a" media="all">', $l->html());
    }

    // ---------------------------------------------------------------- сериализация и экранирование

    public function testVoidElementsAndAttributeEscaping(): void
    {
        self::assertSame('<meta name="description" content="&quot;A&quot; &lt;b&gt; &amp; &apos;c&apos;">', HeadTag::meta('description', '"A" <b> & \'c\'')->html());
        self::assertSame('<link rel="preload" href="/f.woff2" as="font" crossorigin>', HeadTag::link('preload', '/f.woff2', ['as' => 'font', 'crossorigin' => true])->html());
        self::assertSame('<meta name="x" content="5">', (new HeadTag('meta', ['name' => 'x', 'content' => 5]))->html(), 'число — строкой');
    }

    public function testEscapingEncodesExistingEntitiesAndBrokenUtf8(): void
    {
        self::assertSame('<meta name="d" content="&amp;amp; &amp;lt;">', HeadTag::meta('d', '&amp; &lt;')->html(), 'готовые сущности видны как текст');
        self::assertSame('<title>Tom &amp;amp; Jerry</title>', HeadTag::title('Tom &amp; Jerry')->html());
        self::assertSame("<meta name=\"d\" content=\"a\u{FFFD}b\">", HeadTag::meta('d', "a\xffb")->html(), 'неверный UTF-8 — U+FFFD');
        self::assertSame('&lt;a href=&quot;x&quot;&gt;&apos;&amp;', Html::esc('<a href="x">\'&'));
        self::assertSame('Пример', Html::esc('Пример'));
    }

    public function testNullFalseAndBadAttributeNamesAreSkipped(): void
    {
        $html = (new HeadTag('link', [
            'rel' => 'icon', 'sizes' => null, 'disabled' => false, '"onx' => 'a', 'a b' => 'c', 'x>y' => 'd', '' => 'e',
            'data-x.y:z_w-1' => 'ok', ':ns' => 'ok2',
        ]))->html();
        self::assertSame('<link rel="icon" data-x.y:z_w-1="ok" :ns="ok2">', $html);
    }

    // ---------------------------------------------------------------- имена атрибутов без учёта регистра

    public function testAttributeNamesAreLowercasedAndLastDuplicateWins(): void
    {
        $t = new HeadTag('meta', ['NAME' => 'x', 'Content' => '1', 'content' => '2']);
        self::assertSame(['name' => 'x', 'content' => '2'], $t->attrs, 'одно имя без учёта регистра — последний выигрывает');
        self::assertSame('<meta name="x" content="2">', $t->html());
        self::assertSame(['content' => '1'], (new HeadTag('meta', ['content' => '2', 'CONTENT' => '1']))->attrs);
    }

    /** Атака «Type»/«type»: браузер берёт первый из одинаковых атрибутов, проверка — другой. Теперь атрибут один. */
    public function testTypeCannotBeShadowedByCaseVariant(): void
    {
        foreach ([['type' => 'application/json', 'Type' => 'text/javascript'], ['TYPE' => 'module', 'type' => 'application/ld+json', 'tYpE' => '']] as $attrs) {
            try {
                new HeadTag('script', $attrs, 'alert(1)');
                self::fail('inline script with a JS type must be rejected: ' . json_encode($attrs));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        $ok = new HeadTag('script', ['Type' => 'text/javascript', 'type' => 'application/json'], '{"a":1}');
        self::assertSame(['type' => 'application/json'], $ok->attrs);
        self::assertSame('<script type="application/json">{"a":1}</script>', $ok->html(), 'в выводе один type — тот, что проверен');
    }

    public function testUppercaseSrcCountsAsExternalScript(): void
    {
        self::assertSame('<script src="/a.js" defer></script>', (new HeadTag('script', ['SRC' => '/a.js', 'Defer' => true]))->html());
        $this->expectException(\InvalidArgumentException::class);
        new HeadTag('script', ['SRC' => '/a.js'], 'alert(1)');
    }

    // ---------------------------------------------------------------- обработчики событий и опасные атрибуты

    /** @return iterable<string, array{array, string}> */
    public static function droppedAttributes(): iterable
    {
        yield '<link onload> (preload → stylesheet)' => [['rel' => 'preload', 'href' => '/a.css', 'as' => 'style', 'onload' => "this.rel='stylesheet'"], '<link rel="preload" href="/a.css" as="style">'];
        yield 'ONLOAD' => [['rel' => 'icon', 'href' => '/i.png', 'ONLOAD' => 'alert(1)'], '<link rel="icon" href="/i.png">'];
        yield 'onerror' => [['rel' => 'icon', 'href' => '/x', 'onerror' => 'alert(1)', 'OnError' => 'alert(2)'], '<link rel="icon" href="/x">'];
        yield 'onclick true' => [['rel' => 'icon', 'onclick' => true], '<link rel="icon">'];
        yield 'on' => [['rel' => 'icon', 'on' => 'x'], '<link rel="icon">'];
        yield 'style' => [['rel' => 'icon', 'style' => 'background:url(javascript:x)'], '<link rel="icon">'];
        yield 'STYLE' => [['rel' => 'icon', 'STYLE' => 'x'], '<link rel="icon">'];
        yield 'srcdoc' => [['rel' => 'icon', 'srcdoc' => '<script>x</script>'], '<link rel="icon">'];
        yield 'FormAction' => [['rel' => 'icon', 'FormAction' => 'javascript:x'], '<link rel="icon">'];
    }

    #[DataProvider('droppedAttributes')]
    public function testDangerousAttributesAreNotOutput(array $attrs, string $expected): void
    {
        self::assertSame($expected, (new HeadTag('link', $attrs))->html());
    }

    public function testEventHandlerOnMetaAndScriptIsDropped(): void
    {
        self::assertSame('<meta name="a" content="b">', (new HeadTag('meta', ['name' => 'a', 'content' => 'b', 'onmouseover' => 'x()', 'style' => 'x']))->html());
        self::assertSame('<script src="/a.js"></script>', (new HeadTag('script', ['src' => '/a.js', 'onload' => 'steal()']))->html());
        self::assertSame('<script type="application/ld+json">{}</script>', (new HeadTag('script', ['type' => 'application/ld+json', 'onerror' => 'x()'], '{}'))->html());
    }

    // ---------------------------------------------------------------- meta http-equiv

    /** @return iterable<string, array{string, bool}> */
    public static function httpEquiv(): iterable
    {
        yield 'content-language' => ['content-language', true];
        yield 'Content-Language' => ['Content-Language', true];
        yield 'X-UA-Compatible' => ['X-UA-Compatible', true];
        yield 'refresh (редирект)' => ['refresh', false];
        yield 'set-cookie' => ['set-cookie', false];
        yield 'content-security-policy' => ['content-security-policy', false];
        yield 'content-type' => ['content-type', false];
        yield 'пусто' => ['', false];
    }

    #[DataProvider('httpEquiv')]
    public function testMetaHttpEquivIsLimited(string $value, bool $allowed): void
    {
        $tag = HeadTag::meta($value, '0; url=https://evil.test/', 'http-equiv');
        self::assertSame($allowed ? '<meta http-equiv="' . $value . '" content="0; url=https://evil.test/">' : '', $tag->html());
        self::assertSame($allowed, (new HeadTag('meta', ['HTTP-EQUIV' => $value, 'content' => 'x']))->html() !== '', 'имя атрибута — в любом регистре');
    }

    // ---------------------------------------------------------------- адреса href/src

    /** @return iterable<string, array{string, string}> адрес => что выводится ('' — отказ) */
    public static function urls(): iterable
    {
        yield 'https' => ['https://e.test/a.css?v=1#x', 'https://e.test/a.css?v=1#x'];
        yield 'http' => ['http://e.test/a', 'http://e.test/a'];
        yield 'HTTPS upper' => ['HTTPS://E.TEST/', 'HTTPS://E.TEST/'];
        yield 'protocol-relative' => ['//cdn.test/f.woff2', '//cdn.test/f.woff2'];
        yield 'site-relative' => ['/wp-content/a.png', '/wp-content/a.png'];
        yield 'fragment' => ['#main', '#main'];
        yield 'trimmed' => ["  /a.css\n", '/a.css'];
        yield 'percent-encoded space' => ['/a%20b.css', '/a%20b.css'];
        yield 'data png' => ['data:image/png;base64,iVBORw0KGgo=', 'data:image/png;base64,iVBORw0KGgo='];
        yield 'data svg (может нести скрипт)' => ['data:image/svg+xml,%3Csvg%3E', ''];
        yield 'data x-icon' => ['data:image/x-icon;base64,AAAB', 'data:image/x-icon;base64,AAAB'];
        yield 'data avif' => ['data:image/avif;base64,AA', 'data:image/avif;base64,AA'];
        yield 'data manifest' => ['data:application/manifest+json,{}', 'data:application/manifest+json,{}'];
        yield 'DATA upper' => ['DATA:IMAGE/PNG;base64,AA', 'DATA:IMAGE/PNG;base64,AA'];
        yield 'javascript:' => ['javascript:alert(1)', ''];
        yield 'JavaScript: mixed case' => ['JavaScript:alert(1)', ''];
        yield 'javascript: after spaces' => ['  javascript:alert(1)', ''];
        yield 'java<TAB>script:' => ["java\tscript:alert(1)", ''];
        yield 'java<LF>script:' => ["java\nscript:alert(1)", ''];
        yield 'space inside' => ['/a b.css', ''];
        yield 'NUL inside' => ["/a\0.css", ''];
        yield 'DEL inside' => ["/a\x7f.css", ''];
        yield 'CR inside' => ["https://e.test/\rx", ''];
        yield 'vbscript:' => ['vbscript:msgbox(1)', ''];
        yield 'data:text/html' => ['data:text/html,<script>alert(1)</script>', ''];
        yield 'data:text/javascript' => ['data:text/javascript,alert(1)', ''];
        yield 'data:image without separator' => ['data:image/png', ''];
        yield 'data:image/svg+xml spoofed' => ['data:image/svg+xmlfoo,x', ''];
        yield 'data:application/json' => ['data:application/json,{}', ''];
        yield 'file:' => ['file:///etc/passwd', ''];
        yield 'relative without slash' => ['a.css', ''];
        yield 'http with one slash' => ['http:/e.test', ''];
        yield 'empty' => ['', ''];
        yield 'only spaces' => ['   ', ''];
        yield 'backslash after slash' => ['/\\evil.test/x.js', ''];
        yield 'backslash in authority' => ['https://evil.test\\@example.test/x.js', ''];
        yield 'backslash in path' => ['/a\\b.css', ''];
        yield 'user:pass@' => ['https://user:pass@e.test/a', ''];
        yield 'user@' => ['//user@e.test/a', ''];
        yield 'no host' => ['https://', ''];
        yield 'no host, path' => ['http:///a', ''];
    }

    #[DataProvider('urls')]
    public function testUrlPolicy(string $url, string $expected): void
    {
        self::assertSame($expected, HeadTag::url($url));
    }

    public function testUnsafeHrefIsDroppedFromNonResourceAndWholeResourceTagIsLeftOut(): void
    {
        self::assertSame('<link rel="icon">', HeadTag::link('icon', 'data:text/html,<b>')->html(), 'не ресурс — атрибут опущен');
        self::assertSame('<link rel="icon" href="data:image/png;base64,AA">', HeadTag::link('icon', 'data:image/png;base64,AA')->html());
        self::assertSame('<link rel="canonical">', HeadTag::link('canonical', '/a b')->html());
        self::assertSame('', (new HeadTag('link', ['rel' => 'stylesheet', 'href' => 'javascript:alert(1)']))->html(), 'стиль с опасным адресом — тега нет');
        self::assertSame('', (new HeadTag('script', ['src' => 'JAVASCRIPT:alert(1)', 'defer' => true]))->html(), 'скрипт с опасным адресом — тега нет');
        self::assertSame('', (new HeadTag('script', ['src' => "/a\n.js"]))->html());
        self::assertSame('<link rel="preload" href="/f.woff2" as="font">', (new HeadTag('link', ['rel' => 'preload', 'HREF' => ' /f.woff2 ', 'as' => 'font']))->html(), 'HREF в верхнем регистре тоже проверяется, адрес — без пробелов');
        self::assertSame('<meta name="x" content="javascript:alert(1)">', (new HeadTag('meta', ['name' => 'x', 'content' => 'javascript:alert(1)']))->html(), 'проверяются только href и src');
    }

    // ---------------------------------------------------------------- скрипты и стили — только своего сайта или разрешённого хоста

    /** @return iterable<string, array{array}> атрибуты тега, который загружает код или стили */
    public static function resourceTags(): iterable
    {
        yield 'script' => [['tag' => 'script']];
        yield 'link stylesheet' => [['tag' => 'link', 'rel' => 'stylesheet']];
        yield 'link STYLESHEET' => [['tag' => 'link', 'rel' => 'STYLESHEET']];
        yield 'link alternate stylesheet' => [['tag' => 'link', 'rel' => 'alternate  stylesheet']];
        yield 'link modulepreload' => [['tag' => 'link', 'rel' => 'modulepreload']];
        yield 'link import' => [['tag' => 'link', 'rel' => 'import']];
        yield 'link preload as=script' => [['tag' => 'link', 'rel' => 'preload', 'as' => 'script']];
        yield 'link preload as=STYLE' => [['tag' => 'link', 'rel' => 'preload', 'as' => 'STYLE']];
        yield 'link preload as=worker' => [['tag' => 'link', 'rel' => 'preload', 'as' => 'worker']];
        yield 'link preload as=document' => [['tag' => 'link', 'rel' => 'preload', 'as' => 'document']];
        yield 'link preload as=iframe' => [['tag' => 'link', 'rel' => 'preload', 'as' => 'iframe']];
        yield 'link preload без as' => [['tag' => 'link', 'rel' => 'preload']];
        yield 'link prefetch' => [['tag' => 'link', 'rel' => 'prefetch']];
        yield 'link prerender' => [['tag' => 'link', 'rel' => 'prerender']];
    }

    private static function resource(array $spec, string $url): HeadTag
    {
        $tag = $spec['tag'];
        unset($spec['tag']);
        return $tag === 'script' ? new HeadTag('script', ['src' => $url]) : new HeadTag('link', $spec + ['href' => $url]);
    }

    #[DataProvider('resourceTags')]
    public function testResourceFromOwnSiteIsOutput(array $spec): void
    {
        foreach (['/assets/a', 'http://example.test/a', 'HTTP://EXAMPLE.TEST/a', '//example.test/a', 'http://example.test:80/a'] as $url) {
            self::assertStringContainsString('="' . $url . '"', self::resource($spec, $url)->html(), $url);
        }
    }

    #[DataProvider('resourceTags')]
    public function testResourceFromForeignPlaceIsLeftOut(array $spec): void
    {
        foreach ([
            'https://cdn.evil.test/a', '//evil.test/a', 'https://www.example.test/a', 'https://example.test.evil.test/a',
            'https://example.test@evil.test/a', 'https://evil.test/?u=//example.test/', '#frag', 'data:image/png;base64,AA',
            'https://example.test/a', 'http://example.test:8080/a', '/\\evil.test/a',
        ] as $url) {
            self::assertSame('', self::resource($spec, $url)->html(), $url);
        }
    }

    public function testAllowHostOpensOneExactHostOverHttpsOnly(): void
    {
        $gtm = new HeadTag('script', ['src' => 'https://www.googletagmanager.com/gtag/js?id=G-1', 'async' => true]);
        self::assertSame('', $gtm->html(), 'до разрешения — нет');
        HeadTag::allowHost('  WWW.GoogleTagManager.com ');
        self::assertSame('<script src="https://www.googletagmanager.com/gtag/js?id=G-1" async></script>', $gtm->html(), 'хост — без учёта регистра и пробелов');
        self::assertSame('', (new HeadTag('script', ['src' => 'https://googletagmanager.com/x.js']))->html(), 'только точный хост, без поддоменов и родителя');
        self::assertSame('', (new HeadTag('script', ['src' => 'http://www.googletagmanager.com/x.js']))->html(), 'разрешённый хост — только по https');
        self::assertSame('', (new HeadTag('script', ['src' => 'https://www.googletagmanager.com:8443/x.js']))->html(), 'и только на порту 443');
        self::assertSame('', (new HeadTag('link', ['rel' => 'stylesheet', 'href' => '//www.googletagmanager.com/a.css']))->html(), '«//» на http-сайте — http');

        update_option('home', 'https://example.test');
        self::assertSame('<link rel="stylesheet" href="//www.googletagmanager.com/a.css">', (new HeadTag('link', ['rel' => 'stylesheet', 'href' => '//www.googletagmanager.com/a.css']))->html(), '«//» на https-сайте — https');
        self::assertSame('<script src="https://example.test/a.js"></script>', (new HeadTag('script', ['src' => 'https://example.test/a.js']))->html(), 'свой сайт — по его схеме');
        self::assertSame('', (new HeadTag('script', ['src' => 'http://example.test/a.js']))->html());

        foreach (['evil.test/x', 'evil test', '*.evil.test', '', 'evil.test:443'] as $bad) {
            HeadTag::allowHost($bad);
        }
        self::assertSame(['www.googletagmanager.com' => true], (new \ReflectionProperty(HeadTag::class, 'hosts'))->getValue(), 'неверные имена хостов не принимаются');
    }

    public function testNonResourceLinksMayPointAnywhere(): void
    {
        self::assertSame('<link rel="preload" href="https://cdn.test/f.woff2" as="font">', HeadTag::link('preload', 'https://cdn.test/f.woff2', ['as' => 'font'])->html());
        self::assertSame('<link rel="preload" href="https://cdn.test/i.avif" as="image">', HeadTag::link('preload', 'https://cdn.test/i.avif', ['as' => 'image'])->html());
        self::assertSame('<link rel="preload" href="https://api.test/d.json" as="fetch" crossorigin>', HeadTag::link('preload', 'https://api.test/d.json', ['as' => 'fetch', 'crossorigin' => true])->html());
        self::assertSame('<link rel="preload" href="https://cdn.test/f.woff2" as=" Font ">', HeadTag::link('preload', 'https://cdn.test/f.woff2', ['as' => ' Font '])->html(), 'as — без учёта регистра и пробелов');
        self::assertSame('<link rel="icon" href="https://cdn.test/i.png">', HeadTag::link('icon', 'https://cdn.test/i.png')->html());
        self::assertSame('<link rel="canonical" href="https://other.test/a">', HeadTag::link('canonical', 'https://other.test/a')->html());
        self::assertSame('<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>', HeadTag::link('preconnect', 'https://fonts.gstatic.com', ['crossorigin' => true])->html());
    }

    public function testResourceLinkWithoutHrefIsHarmless(): void
    {
        self::assertSame('<link rel="stylesheet">', (new HeadTag('link', ['rel' => 'stylesheet']))->html());
    }

    /** В http(s) браузер считает «\\» тем же, что «/»: «/\\evil.test» — чужой хост; такой адрес не принимается. */
    public function testBackslashCannotSmuggleForeignHostIntoResource(): void
    {
        self::assertSame('', (new HeadTag('script', ['src' => '/\\evil.test/x.js']))->html());
        self::assertSame('', (new HeadTag('link', ['rel' => 'stylesheet', 'href' => '/\\evil.test/a.css']))->html());
        self::assertSame('', (new HeadTag('script', ['src' => 'https://evil.test\\@example.test/x.js']))->html());
        self::assertSame('<link rel="icon">', HeadTag::link('icon', '/\\evil.test/i.png')->html(), 'у не-ресурса атрибут просто опущен');
    }

    // ---------------------------------------------------------------- imagesrcset и значения-не-скаляры

    public function testImagesrcsetCandidatesPassTheUrlPolicy(): void
    {
        $ok = HeadTag::link('preload', '/a.avif', ['as' => 'image', 'imagesrcset' => ' /a-480.avif 480w ,, https://cdn.test/a-960.avif 960w, /a@2x.avif 2x,/b.avif ', 'imagesizes' => '100vw']);
        self::assertSame('<link rel="preload" href="/a.avif" as="image" imagesrcset="/a-480.avif 480w, https://cdn.test/a-960.avif 960w, /a@2x.avif 2x, /b.avif" imagesizes="100vw">', $ok->html());
        foreach ([
            'javascript:alert(1) 480w', '/a.avif 480w, javascript:x 960w', 'data:image/png;base64,AA 1x', '/a.avif 2y', '/a.avif 480w 2x', '/\\evil.test/a.avif 1x',
        ] as $bad) {
            self::assertSame('<link rel="preload" href="/a.avif" as="image">', HeadTag::link('preload', '/a.avif', ['as' => 'image', 'imagesrcset' => $bad])->html(), $bad);
        }
    }

    public function testNonScalarAttributeValuesAreSkipped(): void
    {
        self::assertSame('<link rel="icon" href="/i.png">', (new HeadTag('link', ['rel' => 'icon', 'href' => '/i.png', 'sizes' => ['16x16'], 'data-x' => new \stdClass()]))->html());
        self::assertSame('<meta name="a">', (new HeadTag('meta', ['name' => 'a', 'content' => ['x']]))->html());
    }

    // ---------------------------------------------------------------- содержимое: title, JSON, CSS

    public function testTitleIsEscaped(): void
    {
        self::assertSame('<title>&lt;/title&gt;&lt;script&gt;x()&lt;/script&gt; &amp; Co</title>', HeadTag::title('</title><script>x()</script> & Co')->html());
        self::assertSame('<title id="t">&lt;img src=x onerror=alert(1)&gt;</title>', (new HeadTag('title', ['id' => 't'], '<img src=x onerror=alert(1)>'))->html());
    }

    /** noscript в <head> — разметка внутри (img, link) вне контроля сериализации: тег не разрешён. */
    public function testNoscriptIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('noscript');
        new HeadTag('noscript', [], '<img src=x>');
    }

    public function testJsonldCannotCloseScript(): void
    {
        $html = HeadTag::jsonld(['name' => '</script><script>alert(1)</script>', 'a' => 'x & y', 'url' => 'https://e.test/a', 'ru' => 'Пример'])->html();
        self::assertStringStartsWith('<script type="application/ld+json">', $html);
        self::assertStringEndsWith('</script>', $html);
        self::assertSame(1, substr_count(strtolower($html), '</script'), 'единственный закрывающий тег — свой');
        self::assertSame(2, substr_count($html, '<'), 'других «<», кроме двух тегов, нет');
        self::assertStringContainsString('https://e.test/a', $html, 'слэши не экранируются');
        self::assertStringContainsString('Пример', $html, 'юникод как есть');
        $json = substr($html, strlen('<script type="application/ld+json">'), -strlen('</script>'));
        self::assertSame(['name' => '</script><script>alert(1)</script>', 'a' => 'x & y', 'url' => 'https://e.test/a', 'ru' => 'Пример'], json_decode($json, true), 'JSON остаётся тем же');
    }

    /** JSON-LD кодируется с JSON_HEX_TAG | JSON_HEX_AMP: в содержимом нет «<», «>», «&» — ни тегов, ни сущностей, ни «<!--». */
    public function testJsonldHexEncodesTagsAndAmpersands(): void
    {
        $t = HeadTag::jsonld(['name' => '<!--<script>x & y</script>-->', 'q' => "it's \"q\""]);
        self::assertSame('{"name":"\u003C!--\u003Cscript\u003Ex \u0026 y\u003C/script\u003E--\u003E","q":"it\'s \\"q\\""}', $t->content);
        foreach (['<', '>', '&'] as $ch) {
            self::assertStringNotContainsString($ch, (string) $t->content, $ch);
        }
        self::assertSame(['name' => '<!--<script>x & y</script>-->', 'q' => "it's \"q\""], json_decode((string) $t->content, true));
    }

    /** @return iterable<string, array{array}> */
    public static function unencodableJsonld(): iterable
    {
        yield 'invalid UTF-8' => [['name' => "bad\xff"]];
        yield 'NAN' => [['v' => NAN]];
        yield 'INF' => [['v' => INF]];
    }

    /** Ошибка кодирования — исключение, а не пустой или усечённый блок. */
    #[DataProvider('unencodableJsonld')]
    public function testJsonldThatCannotBeEncodedThrows(array $data): void
    {
        $this->expectException(\JsonException::class);
        HeadTag::jsonld($data);
    }

    public function testInlineJsonScriptEscapesEveryLessThan(): void
    {
        $tag = new HeadTag('script', ['type' => 'application/json', 'id' => 'cfg'], '{"a":"</SCRIPT><!--<script>"}');
        $html = $tag->html();
        self::assertSame('<script type="application/json" id="cfg">{"a":"\u003c/SCRIPT>\u003c!--\u003cscript>"}</script>', $html);
        $open = '<script type="application/json" id="cfg">';
        self::assertSame(['a' => '</SCRIPT><!--<script>'], json_decode(substr($html, strlen($open), -strlen('</script>')), true));
        self::assertInstanceOf(HeadTag::class, new HeadTag('script', ['type' => 'Application/LD+JSON'], '{}'), 'тип без учёта регистра');
    }

    /** @return iterable<string, array{array, ?string}> */
    public static function forbiddenScripts(): iterable
    {
        yield 'no type' => [[], 'alert(1)'];
        yield 'text/javascript' => [['type' => 'text/javascript'], 'alert(1)'];
        yield 'module' => [['type' => 'module'], 'import x from "y"'];
        yield 'src with inline body' => [['src' => '/a.js'], 'alert(1)'];
        yield 'empty inline js' => [[], null];
    }

    #[DataProvider('forbiddenScripts')]
    public function testInlineJavascriptIsRejected(array $attrs, ?string $content): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HeadTag('script', $attrs, $content);
    }

    public function testExternalScriptByUrlIsAllowed(): void
    {
        self::assertSame('<script src="/assets/js/x.js?v=1" defer></script>', (new HeadTag('script', ['src' => '/assets/js/x.js?v=1', 'defer' => true]))->html());
        self::assertSame('<script src="/m.js" type="module"></script>', (new HeadTag('script', ['src' => '/m.js', 'type' => 'module'], ''))->html());
    }

    public function testStyleCannotBeClosedFromInside(): void
    {
        foreach (['</style><script>alert(1)</script>', '</st</styleyle><script>alert(1)</script>', '</STYLE >', '<!--</style>', '</st</style', '<</style>'] as $css) {
            $html = (new HeadTag('style', ['id' => 's'], 'a{color:red}' . $css))->html();
            self::assertSame(1, substr_count(strtolower($html), '</style'), $css);
            self::assertSame(1, substr_count($html, '</'), 'единственное «</» — свой закрывающий тег: ' . $css);
            self::assertStringStartsWith('<style id="s">a{color:red}', $html);
            self::assertStringEndsWith('</style>', $html);
        }
        self::assertSame('<style>\3c /st\3c /style</style>', (new HeadTag('style', [], '</st</style'))->html(), 'однопроходная замена не обходится');
    }

    public function testCssEscapesOnlyEndTagOpenAsCssEscape(): void
    {
        self::assertSame('a::after{content:"\3c /style>"}', HeadTag::css('a::after{content:"</style>"}'));
        self::assertSame('a{color:red}', HeadTag::css('a{color:red}'), 'обычный CSS не меняется');
        self::assertSame('<style><<</style>', (new HeadTag('style', [], '<<'))->html(), 'одиночный «<» не закрывает style и остаётся');
        self::assertSame('<\3c /', HeadTag::css('<</'), 'замена не добавляет «<»');
        self::assertSame('\3c /STYLE', HeadTag::css('</STYLE'), 'регистр не важен: заменяется «</»');
    }

    /** Диапазоны в медиазапросах (Media Queries 4) — валидный CSS с «<» и «<=»: не портятся. */
    public function testMediaRangeQueriesArePreserved(): void
    {
        foreach (['@media (width < 768px){.a{display:none}}', '@media (400px <= width <= 700px){.b{c:d}}', '@container (inline-size<30em){.c{d:e}}'] as $css) {
            self::assertSame($css, HeadTag::css($css));
            self::assertSame('<style>' . $css . '</style>', (new HeadTag('style', [], $css))->html());
        }
    }

    public function testEmptyContentElements(): void
    {
        self::assertSame('<title></title>', (new HeadTag('title'))->html());
        self::assertSame('<style></style>', (new HeadTag('style'))->html());
    }
}
