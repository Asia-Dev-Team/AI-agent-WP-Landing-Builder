<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Render;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;

/**
 * Состояние одного рендера: заголовки ответа страницы (header(): имя и значение проверяются, заголовки
 * можно только из разрешающего списка — X-Robots-Tag, Referrer-Policy, Server-Timing, Content-Language, Link, остальные
 * (заголовки ответчика, CSP, CORS…) запрещены; Link — только подсказки preload image/font, preconnect, dns-prefetch;
 * ключи — в нижнем регистре, повтор заменяет), места body-start / body-end (порядок,
 * замена по ключу), слияние конфигов клиентских модулей, зависимости без повторов, замечания, общий мешок.
 * Дерево и циклы — в PipelineTest.
 */
#[CoversClass(RenderContext::class)]
final class RenderContextTest extends TestCase
{
    private function ctx(?ComputedState $state = null): RenderContext
    {
        return new RenderContext($state ?? new ComputedState([]), new RenderOptions(), new Container());
    }

    // ---------------------------------------------------------------- header()

    public function testHeadersAreStoredLowerCaseAndLaterCallReplaces(): void
    {
        $ctx = $this->ctx();
        self::assertSame([], $ctx->headers());
        $ctx->header('X-Robots-Tag', 'noindex');
        $ctx->header('Referrer-Policy', 'strict-origin-when-cross-origin');
        $ctx->header('x-robots-tag', 'noindex, nofollow');
        $ctx->header('Link', '<https://e.test/a>; rel="preload"; as="image"');
        $ctx->header('Server-Timing', '');
        self::assertSame([
            'x-robots-tag' => 'noindex, nofollow',
            'referrer-policy' => 'strict-origin-when-cross-origin',
            'link' => '<https://e.test/a>; rel="preload"; as="image"',
            'server-timing' => '',
        ], $ctx->headers());
        $ctx->header('CONTENT-LANGUAGE', 'ru');
        self::assertSame('ru', $ctx->headers()['content-language'], 'разрешающий список — без учёта регистра');
    }

    /** @return iterable<string, array{string}> */
    public static function badHeaderNames(): iterable
    {
        foreach (['', 'X Robots', 'X_Robots', '-X', 'X:Y', "X\nY", 'Заголовок', str_repeat('a', 65), 'X-Robots-Tag '] as $n) {
            yield json_encode($n, JSON_UNESCAPED_UNICODE) => [$n];
        }
    }

    #[DataProvider('badHeaderNames')]
    public function testBadHeaderNameIsRefused(string $name): void
    {
        $ctx = $this->ctx();
        try {
            $ctx->header($name, 'v');
            self::fail('InvalidArgumentException expected');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $ctx->headers());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badHeaderValues(): iterable
    {
        yield 'CRLF (подмена ответа)' => ["a\r\nSet-Cookie: x=1"];
        yield 'LF' => ["a\nb"];
        yield 'NUL' => ["a\0b"];
        yield 'TAB' => ["a\tb"];
        yield 'DEL' => ["a\x7fb"];
    }

    #[DataProvider('badHeaderValues')]
    public function testControlCharactersInValueAreRefused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ctx()->header('X-Robots-Tag', $value);
    }

    /** @return iterable<string, array{string}> */
    public static function reservedHeaders(): iterable
    {
        foreach (['Content-Security-Policy', 'Access-Control-Allow-Origin', 'X-Frame-Options', 'Strict-Transport-Security', 'X-Custom', str_repeat('a', 64),
            'Content-Type', 'content-length', 'Content-Encoding', 'Content-Disposition', 'Transfer-Encoding', 'Cache-Control', 'Expires', 'Pragma',
            'SET-COOKIE', 'Location', 'Refresh', 'Status', 'Connection', 'ETag', 'Last-Modified', 'Vary',
            'X-Accel-Expires', 'X-Accel-Redirect', 'x-accel-buffering', 'X-ACCEL-Limit-Rate', 'X-Accel-Anything-New'] as $h) {
            yield $h => [$h];
        }
    }

    #[DataProvider('reservedHeaders')]
    public function testHeadersOfTheResponderAreRefused(string $name): void
    {
        $ctx = $this->ctx();
        try {
            $ctx->header($name, 'x');
            self::fail('InvalidArgumentException expected');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('cannot be set by a module', $e->getMessage());
            self::assertSame([], $ctx->headers());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function safeLinkHeaders(): iterable
    {
        yield 'preload image' => ['<https://e.test/a.webp>; rel="preload"; as="image"'];
        yield 'preload font, own path' => ['</fonts/a.woff2>; rel=preload; as=font; crossorigin'];
        yield 'preconnect' => ['<https://fonts.gstatic.com>; rel="preconnect"'];
        yield 'dns-prefetch' => ['<//cdn.e.test>; rel=dns-prefetch'];
        yield 'several' => ['<https://a.test>; rel="preconnect", </i.png>; rel="preload"; as="image"'];
    }

    #[DataProvider('safeLinkHeaders')]
    public function testLinkHeaderOnlyHints(string $value): void
    {
        $ctx = $this->ctx();
        $ctx->header('Link', $value);
        self::assertSame(['link' => $value], $ctx->headers());
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeLinkHeaders(): iterable
    {
        yield 'stylesheet (Firefox применяет)' => ['<https://evil.test/x.css>; rel="stylesheet"'];
        yield 'preload script' => ['</a.js>; rel="preload"; as="script"'];
        yield 'preload style' => ['</a.css>; rel=preload; as=style'];
        yield 'modulepreload' => ['</a.js>; rel="modulepreload"'];
        yield 'без rel' => ['<https://e.test/a>'];
        yield 'javascript:' => ['<javascript:alert(1)>; rel="preconnect"'];
        yield 'не URL в скобках' => ['https://e.test/a; rel="preconnect"'];
        yield 'одна из частей плохая' => ['<https://a.test>; rel="preconnect", <https://b.test/x.css>; rel="stylesheet"'];
    }

    #[DataProvider('unsafeLinkHeaders')]
    public function testUnsafeLinkHeaderIsRefused(string $value): void
    {
        $ctx = $this->ctx();
        try {
            $ctx->header('link', $value);
            self::fail('InvalidArgumentException expected');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Link header', $e->getMessage());
            self::assertSame([], $ctx->headers());
        }
    }

    // ---------------------------------------------------------------- body-start / body-end

    public function testBodySlotsAreJoinedByOrderStably(): void
    {
        $ctx = $this->ctx();
        self::assertSame(['start' => '', 'end' => ''], $ctx->bodySlots());
        $ctx->bodyStart('<b2>', 50);
        $ctx->bodyStart('<a>', 10);
        $ctx->bodyStart('<b3>', 50);
        $ctx->bodyStart('<z>', 99);
        $ctx->bodyEnd('<e1>');
        self::assertSame(['start' => "<a>\n<b2>\n<b3>\n<z>", 'end' => '<e1>'], $ctx->bodySlots(), 'по order; при равном — в порядке добавления');
    }

    public function testPieceWithSameKeyReplacesEarlierOne(): void
    {
        $ctx = $this->ctx();
        $ctx->bodyStart('<noscript>old</noscript>', 80, 'analytics');
        $ctx->bodyStart('<a>skip</a>', 10);
        $ctx->bodyStart('<noscript>new</noscript>', 5, 'analytics');
        $ctx->bodyStart('<i>free</i>', 90);
        self::assertSame("<noscript>new</noscript>\n<a>skip</a>\n<i>free</i>", $ctx->bodySlots()['start'], 'замена по ключу — с новым order; без ключа — не заменяются');
        $ctx->bodyEnd('x', 50, 'k');
        $ctx->bodyEnd('y', 50, 'k');
        self::assertSame('y', $ctx->bodySlots()['end']);
        $ctx->bodyEnd('same');
        $ctx->bodyEnd('same');
        self::assertSame("y\nsame\nsame", $ctx->bodySlots()['end'], 'одинаковый HTML без ключа — оба');
    }

    // ---------------------------------------------------------------- скрипты, зависимости, замечания, мешок

    public function testUseScriptValidatesModuleNameAndMergesConfig(): void
    {
        $ctx = $this->ctx();
        $ctx->useScript('components', ['sliders' => [['id' => 's1']], 'opts' => ['a' => 1]]);
        $ctx->useScript('components', ['sliders' => [['id' => 's2']], 'opts' => ['b' => 2]]);
        $ctx->useScript('events');
        self::assertSame(['components' => ['sliders' => [['id' => 's1'], ['id' => 's2']], 'opts' => ['a' => 1, 'b' => 2]], 'events' => []], $ctx->scripts());
        foreach (['Events', 'a/b', '../x', '1x', '', 'x_y', 'x.js'] as $bad) {
            try {
                $ctx->useScript($bad);
                self::fail("useScript('{$bad}') must fail");
            } catch (\InvalidArgumentException) {
                self::assertCount(2, $ctx->scripts());
            }
        }
    }

    public function testDependenciesStartFromStateAndAreUnique(): void
    {
        $state = new ComputedState([], [], [['type' => 'resource', 'id' => 'res_1', 'revision' => 3, 'context' => '/tree']], [Issues::info('trl_r', 'R.')]);
        $ctx = $this->ctx($state);
        $ctx->addDependency('resource', 'res_1', 3, '/tree');
        $ctx->addDependency('resource', 'res_1', 4, '/tree');
        $ctx->addDependency('resource', 'res_1', 3, '/seo');
        $ctx->addDependency('media', 'med_1');
        $ctx->addDependency('media', 'med_1');
        self::assertSame([
            ['type' => 'resource', 'id' => 'res_1', 'revision' => 3, 'context' => '/tree'],
            ['type' => 'resource', 'id' => 'res_1', 'revision' => 4, 'context' => '/tree'],
            ['type' => 'resource', 'id' => 'res_1', 'revision' => 3, 'context' => '/seo'],
            ['type' => 'media', 'id' => 'med_1', 'revision' => null, 'context' => ''],
        ], $ctx->dependencies(), 'повтор — тот же тип, id, ревизия и место');

        $ctx->addIssue(Issues::warning('trl_w', 'W.'));
        self::assertSame(['trl_r', 'trl_w'], array_column($ctx->issues(), 'code'), 'замечания разрешения + добавленные');
    }

    public function testBagAndOptions(): void
    {
        $ctx = new RenderContext(new ComputedState([]), new RenderOptions(RenderContext::PREVIEW, 'lnd_1'), new Container());
        self::assertSame('preview', $ctx->mode());
        self::assertTrue($ctx->isPreview());
        self::assertSame('lnd_1', $ctx->options->landingId);
        $ctx->put('lcp', ['id' => 'med_1']);
        $ctx->put('lcp', ['id' => 'med_2']);
        self::assertSame(['id' => 'med_2'], $ctx->get('lcp'));
        self::assertSame('d', $ctx->get('nope', 'd'));
        $ctx->put('zero', 0);
        self::assertSame(0, $ctx->get('zero', 'd'), '0 — значение, не отсутствие');
    }
}
