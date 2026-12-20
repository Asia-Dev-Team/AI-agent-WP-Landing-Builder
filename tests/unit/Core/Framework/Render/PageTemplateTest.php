<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Render;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Html;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\PageTemplate;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Core\Render\ScriptBundle;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * HTML-документ лендинга без темы: lang/dir, <head> (charset, теги — отклонённые HeadTag не выводятся, CSS),
 * класс области, места body-start и body-end, конфигурация клиентских модулей и один отложенный файл
 * ScriptBundle (uploads/trl/js/<хэш>.js; пишет его только рендер страницы — public/preview, рендер API лишь
 * берёт готовый); без сборки — файлы модулей по одному (по имени) с версией по содержимому.
 * viewport шаблон сам не выводит — его первым тегом добавляет Pipeline (PipelineTest).
 */
#[CoversClass(PageTemplate::class)]
final class PageTemplateTest extends CoreTestCase
{
    private const UPLOADS_URL = 'http://example.test/wp-content/uploads';

    /** @var list<string> файлы и папки, созданные тестом в копии плагина */
    private array $created = [];

    private string $uploads = '';

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        $this->created = [];
        if ($this->uploads !== '') {
            self::rmTree($this->uploads);
            $this->uploads = '';
        }
        parent::tearDown();
    }

    private function ctx(array $doc = [], ?RenderOptions $options = null): RenderContext
    {
        return new RenderContext(new ComputedState($doc), $options ?? new RenderOptions(), new Container());
    }

    /** @return iterable<string, array{array, string}> */
    public static function langs(): iterable
    {
        yield 'default' => [[], 'ru'];
        yield 'lang' => [['lang' => 'en'], 'en'];
        yield 'three letters' => [['lang' => 'fil'], 'fil'];
        yield 'script' => [['lang' => 'zh-Hant'], 'zh-Hant'];
        yield 'lang + region' => [['lang' => 'ru', 'region' => 'TH'], 'ru-TH'];
        yield 'numeric region' => [['lang' => 'es', 'region' => '419'], 'es-419'];
        yield 'region only' => [['region' => 'TH'], 'ru-TH'];
        yield 'bad region' => [['lang' => 'en', 'region' => 'th'], 'en'];
        yield 'bad lang' => [['lang' => 'EN'], 'ru'];
        yield 'injection' => [['lang' => 'en" onload="x', 'region' => 'TH"'], 'ru'];
        yield 'too long' => [['lang' => 'english'], 'ru'];
        yield 'number' => [['lang' => 12, 'region' => 840], 'ru-840'];
        yield 'lang with trailing newline' => [['lang' => "en\n"], 'ru'];
        yield 'region with trailing newline' => [['lang' => 'en', 'region' => "TH\n"], 'en'];
        yield 'script with trailing newline' => [['lang' => "zh-Hant\n", 'region' => 'TW'], 'ru-TW'];
    }

    #[DataProvider('langs')]
    public function testLangAttr(array $meta, string $expected): void
    {
        self::assertSame($expected, PageTemplate::langAttr($meta));
    }

    public function testCssId(): void
    {
        self::assertSame('lnd_01jfxabc', PageTemplate::cssId('lnd_01JFXABC'));
        self::assertSame('a-b--c-d', PageTemplate::cssId('a b"<c>d'));
        self::assertSame('----', PageTemplate::cssId('ф/.'), 'многобайтный символ — по байтам');
        self::assertSame('', PageTemplate::cssId(''));
    }

    /** Html::esc — экранирование шаблона: кодирует и готовые сущности, битый UTF-8 заменяет, фильтров WordPress не зовёт. */
    public function testHtmlEsc(): void
    {
        add_filter('esc_html', static fn (): string => 'FILTERED');
        add_filter('attribute_escape', static fn (): string => 'FILTERED');
        self::assertSame('&lt;a href=&quot;x&quot;&gt;&apos;&amp;amp;&lt;/a&gt;', Html::esc('<a href="x">\'&amp;</a>'));
        self::assertSame("a\u{FFFD}b", Html::esc("a\xffb"));
        self::assertSame('Привет', Html::esc('Привет'));
    }

    public function testHtmlWithoutScripts(): void
    {
        $head = [HeadTag::title('Привет'), HeadTag::meta('description', 'D')];
        $html = PageTemplate::html(new ComputedState(['meta' => ['lang' => 'ru', 'region' => 'TH', 'dir' => 'rtl']]),
            $this->ctx([], new RenderOptions(landingId: 'lnd_01ABC')), $head, 'a{color:red}', '<main>Body</main>');
        self::assertSame(
            "<!DOCTYPE html>\n<html lang=\"ru-TH\" dir=\"rtl\">\n<head>\n"
            . "<meta charset=\"utf-8\">\n"
            . "<title>Привет</title>\n<meta name=\"description\" content=\"D\">\n"
            . "<style id=\"trl-css\">a{color:red}</style>\n</head>\n"
            . "<body class=\"trl-page trl-l-lnd_01abc\">\n<main>Body</main>\n</body>\n</html>\n",
            $html
        );
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('wp-content/themes', $html);
        self::assertStringNotContainsString('viewport', $html, 'viewport — тег конвейера, не шаблона: участник может заменить его без дубля');
    }

    public function testRejectedHeadTagsLeaveNoTrace(): void
    {
        $head = [
            HeadTag::title('T'),
            new HeadTag('script', ['src' => 'https://evil.test/x.js']),
            HeadTag::meta('refresh', '0; url=https://evil.test/', 'http-equiv'),
            new HeadTag('link', ['rel' => 'stylesheet', 'href' => '//evil.test/a.css']),
            HeadTag::meta('description', 'D'),
        ];
        $html = PageTemplate::html(new ComputedState([]), $this->ctx(), $head, '', '');
        self::assertStringContainsString("<meta charset=\"utf-8\">\n<title>T</title>\n<meta name=\"description\" content=\"D\">\n</head>", $html, 'ни тегов, ни пустых строк');
        self::assertStringNotContainsString('evil.test', $html);
    }

    public function testDefaultsDraftScopeLtrAndNoEmptyStyle(): void
    {
        $html = PageTemplate::html(new ComputedState([]), $this->ctx(), [], '', '');
        self::assertStringContainsString('<html lang="ru" dir="ltr">', $html);
        self::assertStringContainsString('<body class="trl-page trl-l-draft">', $html);
        self::assertStringNotContainsString('<style', $html);
        self::assertStringContainsString('dir="ltr"', PageTemplate::html(new ComputedState(['meta' => ['dir' => 'RTL" x']]), $this->ctx(), [], '', ''), 'dir — только rtl или ltr');
    }

    public function testPageCssCannotCloseStyle(): void
    {
        $html = PageTemplate::html(new ComputedState([]), $this->ctx(), [], 'a{b:c}</st</styleyle><script>alert(1)</script>', '');
        self::assertSame(1, substr_count(strtolower($html), '</style'));
        self::assertStringContainsString('<style id="trl-css">a{b:c}\3c /st\3c /styleyle><script>alert(1)\3c /script></style>' . "\n</head>", $html,
            '«<script» остаётся текстом внутри style: элемент не закрыт, «</» заменены');
        self::assertStringNotContainsString('</script', strtolower($html), 'нет ни одного закрывающего script');
    }

    public function testPageCssKeepsMediaRangeQueries(): void
    {
        $css = '.a{display:block}@media (width < 768px){.a{display:none}}@media (768px <= width){.b{c:d}}';
        $html = PageTemplate::html(new ComputedState([]), $this->ctx(), [], $css, '');
        self::assertStringContainsString('<style id="trl-css">' . $css . "</style>\n", $html);
    }

    // ---------------------------------------------------------------- места body-start и body-end

    public function testBodySlotsSurroundTheTreeInOrder(): void
    {
        $ctx = $this->ctx();
        $ctx->bodyEnd('<div id="end-b"></div>', 60);
        $ctx->bodyStart('<noscript><img src="/px.gif" alt=""></noscript>', 80, 'analytics:noscript');
        $ctx->bodyStart('<a class="skip" href="#main">К содержимому</a>', 10, 'skip');
        $ctx->bodyEnd('<div id="end-a"></div>', 20);
        $html = PageTemplate::html(new ComputedState([]), $ctx, [], '', '<main id="main"></main>');
        self::assertStringContainsString(
            "<body class=\"trl-page trl-l-draft\">\n"
            . "<a class=\"skip\" href=\"#main\">К содержимому</a>\n<noscript><img src=\"/px.gif\" alt=\"\"></noscript>\n"
            . "<main id=\"main\"></main>\n"
            . "<div id=\"end-a\"></div>\n<div id=\"end-b\"></div>\n"
            . "</body>\n</html>\n",
            $html,
            'сразу после <body> — start по order, потом дерево, потом end по order'
        );
    }

    public function testBodyEndComesBeforeScripts(): void
    {
        $ctx = $this->ctx();
        $ctx->bodyEnd('<div id="consent"></div>');
        $ctx->useScript('trl-missing-module');
        $html = PageTemplate::html(new ComputedState([]), $ctx, [], '', '<p>x</p>');
        self::assertLessThan(strpos($html, 'id="trl-config"'), strpos($html, 'id="consent"'));
        self::assertGreaterThan(strpos($html, '<p>x</p>'), strpos($html, 'id="consent"'));
    }

    public function testEmptySlotsAddNoLines(): void
    {
        $html = PageTemplate::html(new ComputedState([]), $this->ctx(), [], '', '<p>x</p>');
        self::assertStringContainsString("<body class=\"trl-page trl-l-draft\">\n<p>x</p>\n</body>", $html);
    }

    // ---------------------------------------------------------------- клиентские модули

    /** Конфиг кодируется с JSON_THROW_ON_ERROR: данные, которые нельзя закодировать, — исключение, а не пустой конфиг. */
    public function testScriptsConfigThatCannotBeEncodedThrows(): void
    {
        $ctx = $this->ctx();
        $ctx->useScript('trl-missing-module', ['title' => "bad\xff"]);
        $this->expectException(\JsonException::class);
        PageTemplate::html(new ComputedState([]), $ctx, [], '', '');
    }

    public function testScriptsConfigOnlyWhenModuleFileIsMissing(): void
    {
        $this->useUploads();
        $ctx = $this->ctx([], new RenderOptions(mode: RenderContext::PREVIEW, landingId: 'lnd_1', projectId: 'prj_1', versionId: 'ver_2'));
        $ctx->useScript('trl-missing-module', ['a' => '</script><b>&']);
        $html = PageTemplate::html(new ComputedState([]), $ctx, [], '', '<p>x</p>');
        self::assertStringContainsString(
            '<script type="application/json" id="trl-config">{"mode":"preview","landing":"lnd_1","project":"prj_1","version":"ver_2","modules":{"trl-missing-module":{"a":"\u003C/script\u003E\u003Cb\u003E\u0026"}}}</script>' . "\n</body>",
            $html
        );
        self::assertStringNotContainsString('<script src=', $html, 'файла модуля нет — ни сборки, ни тега');
        self::assertSame(1, substr_count(strtolower($html), '</script'), '</script> из данных конфига не встречается');
        self::assertDirectoryDoesNotExist($this->uploads . '/trl', 'пустая сборка не пишется');
    }

    public function testScriptsAreBundledIntoOneDeferredFileByContentHash(): void
    {
        $this->useUploads();
        $a = 'trl-unit-a' . bin2hex(random_bytes(3));
        $b = 'trl-unit-b' . bin2hex(random_bytes(3));
        $this->makeModuleFile($a, "console.log('a');");
        $this->makeModuleFile($b, "console.log('b');");
        $ctx = $this->ctx([], new RenderOptions(RenderContext::PUBLIC, 'lnd_1'));
        $ctx->useScript($b, ['x' => 1]);
        $ctx->useScript($a);
        $html = PageTemplate::html(new ComputedState([]), $ctx, [], '', '<p>x</p>');

        $url = ScriptBundle::url([$a, $b], false);
        self::assertIsString($url);
        self::assertMatchesRegularExpression('#^' . preg_quote(self::UPLOADS_URL, '#') . '/trl/js/[0-9a-f]{20}\.js$#', $url);
        $tag = '<script src="' . $url . '" defer></script>';
        self::assertStringContainsString($tag . "\n</body>", $html, 'один отложенный файл в конце <body>');
        self::assertSame(1, substr_count($html, '<script src='), 'модули — не по одному');
        self::assertLessThan(strpos($html, $tag), strpos($html, 'id="trl-config"'), 'конфиг — до сборки');
        self::assertStringContainsString('"modules":{"' . $b . '":{"x":1},"' . $a . '":[]}', $html, 'конфиг — в порядке запросов');
        self::assertStringNotContainsString(TRL_URL . 'assets/js/', $html);
    }

    public function testApiRenderNeverWritesTheBundleButUsesAnExistingOne(): void
    {
        $this->useUploads();
        $b = 'trl-unit-b' . bin2hex(random_bytes(3));
        $a = 'trl-unit-a' . bin2hex(random_bytes(3));
        $this->makeModuleFile($b, 'b();');
        $this->makeModuleFile($a, 'a();');
        $api = $this->ctx([], new RenderOptions(RenderContext::API, 'lnd_1'));
        $api->useScript($b);
        $api->useScript($a);
        $html = PageTemplate::html(new ComputedState([]), $api, [], '', '');
        self::assertDirectoryDoesNotExist($this->uploads . '/trl', 'GET …/html, validate, dry run файлов не пишут');
        $va = substr((string) md5_file(TRL_DIR . 'assets/js/' . $a . '.js'), 0, 10);
        $vb = substr((string) md5_file(TRL_DIR . 'assets/js/' . $b . '.js'), 0, 10);
        self::assertStringContainsString(
            '<script src="' . TRL_URL . 'assets/js/' . $a . '.js?v=' . $va . "\" defer></script>\n"
            . '<script src="' . TRL_URL . 'assets/js/' . $b . '.js?v=' . $vb . "\" defer></script>\n</body>",
            $html,
            'до первой публичной страницы — файлы по одному, по имени модуля'
        );

        $preview = $this->ctx([], new RenderOptions(RenderContext::PREVIEW, 'lnd_1'));
        $preview->useScript($a);
        $preview->useScript($b);
        PageTemplate::html(new ComputedState([]), $preview, [], '', '');
        $url = ScriptBundle::url([$a, $b], false);
        self::assertIsString($url, 'предпросмотр сборку пишет');
        $again = PageTemplate::html(new ComputedState([]), $api, [], '', '');
        self::assertStringContainsString('<script src="' . $url . '" defer></script>', $again, 'API берёт готовую сборку');
        self::assertStringNotContainsString(TRL_URL . 'assets/js/', $again);
    }

    public function testWithoutUploadsModulesAreLinkedOneByOneWithContentVersion(): void
    {
        $module = 'trl-unit-' . bin2hex(random_bytes(4));
        $file = $this->makeModuleFile($module, "console.log('v1');");
        $ctx = $this->ctx([], new RenderOptions(RenderContext::PUBLIC, 'lnd_1'));
        $ctx->useScript($module, ['x' => 1]);
        $ctx->useScript('trl-missing-module');
        $html = PageTemplate::html(new ComputedState([]), $ctx, [], '', '<p>x</p>');
        $ver = substr((string) md5_file($file), 0, 10);
        $tag = '<script src="' . TRL_URL . 'assets/js/' . $module . '.js?v=' . $ver . '" defer></script>';
        self::assertStringContainsString($tag . "\n</body>", $html);
        self::assertSame(1, substr_count($html, '<script src='), 'файла нет — тега нет');
        self::assertLessThan(strpos($html, $tag), strpos($html, 'id="trl-config"'), 'конфиг — до модулей');
        self::assertStringContainsString('"mode":"public"', $html);
        self::assertStringContainsString('"version":null', $html);

        file_put_contents($file, "console.log('v2');");
        clearstatcache();
        $html2 = PageTemplate::html(new ComputedState([]), $ctx, [], '', '');
        self::assertStringNotContainsString('?v=' . $ver, $html2, 'другое содержимое — другая версия');
        self::assertStringContainsString('?v=' . substr((string) md5_file($file), 0, 10), $html2);
    }

    private function useUploads(): void
    {
        $this->uploads = sys_get_temp_dir() . '/trl-uploads-' . bin2hex(random_bytes(6));
        mkdir($this->uploads, 0755, true);
        $GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $this->uploads, 'baseurl' => self::UPLOADS_URL];
    }

    private function makeModuleFile(string $module, string $content): string
    {
        $dir = '';
        foreach (['assets', 'js'] as $part) {
            $dir .= ($dir === '' ? '' : '/') . $part;
            $abs = TRL_DIR . $dir;
            if (!is_dir($abs)) {
                mkdir($abs);
                $this->created[] = $abs;
            }
        }
        $file = TRL_DIR . 'assets/js/' . $module . '.js';
        file_put_contents($file, $content);
        $this->created[] = $file;
        return $file;
    }

    private static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $p = $dir . '/' . $name;
                is_dir($p) ? self::rmTree($p) : unlink($p);
            }
        }
        rmdir($dir);
    }
}
