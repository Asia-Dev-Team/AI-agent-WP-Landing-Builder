<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Media\ImageRenderer;
use AsiaDevTeam\LandingBuilder\Media\LcpHead;
use AsiaDevTeam\LandingBuilder\Media\MediaService;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaTestCase;

/**
 * Вывод изображения: <picture> с AVIF/WebP, srcset/sizes, width/height, lazy для
 * второстепенных, fetchpriority и preload для основного, alt на использование, источники по устройствам,
 * запасные варианты, пока производных нет.
 */
#[CoversClass(ImageRenderer::class)]
#[CoversClass(MediaService::class)]
#[CoversClass(LcpHead::class)]
final class ImageRendererTest extends MediaTestCase
{
    private function ctx(array $doc = []): RenderContext
    {
        return new RenderContext(new ComputedState($doc + ['tree' => ['root' => 'n', 'nodes' => []]]), new RenderOptions(), new Container());
    }

    private function html(array $ref, array $options = [], ?RenderContext $ctx = null): string
    {
        return $this->service()->imageHtml($ref, $options + ['path' => '/tree/nodes/hero/content/image'], $ctx ?? $this->ctx());
    }

    /** @return array<string, string> attributes of the first tag $tag */
    private static function attrs(string $html, string $tag): array
    {
        self::assertSame(1, preg_match('/<' . $tag . '([^>]*)>/', $html, $m), "no <{$tag}> in {$html}");
        preg_match_all('/([a-z-]+)="([^"]*)"/', $m[1], $all, PREG_SET_ORDER);
        $out = [];
        foreach ($all as $a) {
            $out[$a[1]] = html_entity_decode($a[2], ENT_QUOTES);
        }
        return $out;
    }

    public function testPictureWithModernFormatsAndSrcset(): void
    {
        $this->lib->addImage(10, '2026/12/beach.jpg', 2560, 1707);
        $html = $this->html(['attachment' => 10]);
        self::assertStringStartsWith('<picture>', $html);
        self::assertSame(2, preg_match_all('/<source /', $html));
        $avif = self::attrs($html, 'source type="image\/avif"');
        self::assertSame('auto, 100vw', $avif['sizes']);
        self::assertSame(['480w', '768w', '1080w', '1440w', '1920w'], array_map(static fn (string $c): string => explode(' ', trim($c))[1], explode(',', $avif['srcset'])));
        self::assertStringContainsString('/trl/derivatives/10/', $avif['srcset']);
        self::assertStringContainsString('.avif 480w', $avif['srcset']);
        self::assertMatchesRegularExpression('/<source type="image\/webp" srcset="[^"]+\.webp 480w/', $html);
        $img = self::attrs($html, 'img');
        self::assertSame(['1920', '1280'], [$img['width'], $img['height']]);
        self::assertStringEndsWith('.jpg', $img['src']);
        self::assertStringContainsString('.jpg 1920w', $img['srcset']);
        self::assertSame('lazy', $img['loading']);
        self::assertSame('async', $img['decoding']);
        self::assertSame('Alt of 10', $img['alt']);
        self::assertArrayNotHasKey('fetchpriority', $img);
        // 5 widths × (avif, webp, jpeg) made once
        self::assertCount(15, $this->engine->rendered);
        self::assertSame(1, $this->engine->calls);
        self::assertSame(15, count(array_filter($this->store->rows[10]['derivatives'], static fn (array $e): bool => $e['status'] === 'ready')));
    }

    public function testSecondRenderReusesFiles(): void
    {
        $this->lib->addImage(10, '2026/12/beach.jpg', 2560, 1707);
        $first = $this->html(['attachment' => 10]);
        $this->engine->rendered = [];
        self::assertSame($first, $this->html(['attachment' => 10]));
        self::assertSame([], $this->engine->rendered);
    }

    public function testPriorityImage(): void
    {
        $this->lib->addImage(10, '2026/12/beach.jpg', 2560, 1707);
        $ctx = $this->ctx();
        $html = $this->html(['attachment' => 10, 'priority' => true, 'sizes' => '(min-width: 1024px) 60vw, 100vw'], [], $ctx);
        $img = self::attrs($html, 'img');
        self::assertSame('eager', $img['loading']);
        self::assertSame('high', $img['fetchpriority']);
        self::assertArrayNotHasKey('decoding', $img);
        self::assertSame('(min-width: 1024px) 60vw, 100vw', $img['sizes']);
        $preload = $ctx->get('lcp_image');
        self::assertCount(1, $preload);
        self::assertSame('image/avif', $preload[0]['type']);
        self::assertSame('(min-width: 1024px) 60vw, 100vw', $preload[0]['imagesizes']);
        self::assertStringEndsWith('.avif', $preload[0]['href']);
        $tags = (new LcpHead())->head($ctx->state, $ctx);
        self::assertCount(1, $tags);
        $link = $tags[0]->html();
        self::assertStringStartsWith('<link rel="preload"', $link);
        foreach (['as="image"', 'fetchpriority="high"', 'type="image/avif"', 'imagesrcset="', 'imagesizes="(min-width: 1024px) 60vw, 100vw"'] as $part) {
            self::assertStringContainsString($part, $link);
        }
    }

    public function testOnlyFirstPriorityImageIsPreloaded(): void
    {
        $this->lib->addImage(10, '2026/12/a.jpg', 800, 600);
        $this->lib->addImage(11, '2026/12/b.jpg', 800, 600);
        $ctx = $this->ctx();
        $this->html(['attachment' => 10, 'priority' => true], [], $ctx);
        $this->html(['attachment' => 11, 'priority' => true], [], $ctx);
        self::assertCount(1, $ctx->get('lcp_image'));
        self::assertContains('trl_media_priority_multiple', array_column($ctx->issues(), 'code'));
    }

    public function testVisitorRequestNeverGeneratesAndFallsBackToWordPressSizes(): void
    {
        $this->lib->agent = false;
        $this->lib->addImage(10, '2026/12/beach.jpg', 2560, 1707);
        $this->lib->atts[10]['meta']['sizes'] = [
            'medium_large' => ['file' => 'beach-768x512.jpg', 'width' => 768, 'height' => 512, 'mime-type' => 'image/jpeg'],
            '1536x1536' => ['file' => 'beach-1536x1024.jpg', 'width' => 1536, 'height' => 1024, 'mime-type' => 'image/jpeg'],
            'rpwe-thumbnail' => ['file' => 'beach-45x45.jpg', 'width' => 45, 'height' => 45, 'mime-type' => 'image/jpeg'],
        ];
        $ctx = $this->ctx();
        $html = $this->html(['attachment' => 10], [], $ctx);
        self::assertSame([], $this->engine->rendered, 'no image processing for visitors');
        self::assertStringStartsWith('<img ', $html, 'no <source> without derivatives');
        $img = self::attrs($html, 'img');
        self::assertSame('http://example.test/wp-content/uploads/2026/12/beach-768x512.jpg 768w, http://example.test/wp-content/uploads/2026/12/beach-1536x1024.jpg 1536w', $img['srcset']);
        self::assertSame(['1920', '1280'], [$img['width'], $img['height']]);
        self::assertContains('trl_media_derivatives_pending', array_column($ctx->issues(), 'code'));
        self::assertSame(15, $this->store->rows[10]['pending'], 'missing derivatives are queued');
        self::assertSame(1, $this->jobEnsured);
        // a second visitor render writes nothing new
        $this->html(['attachment' => 10], [], $this->ctx());
        self::assertSame(15, $this->store->rows[10]['pending']);
    }

    public function testCroppedFallbackUsesCssCrop(): void
    {
        $this->lib->agent = false;
        $this->lib->addImage(10, '2026/12/beach.jpg', 2560, 1707);
        $html = $this->html(['attachment' => 10, 'crop' => ['aspect' => '1:1'], 'focal' => ['x' => 0, 'y' => 0.5]]);
        $img = self::attrs($html, 'img');
        self::assertSame('http://example.test/wp-content/uploads/2026/12/beach.jpg', $img['src']);
        self::assertSame(['1707', '1707'], [$img['width'], $img['height']]);
        self::assertSame('object-fit:cover;object-position:0% 50%', $img['style']);
    }

    public function testCroppedDerivatives(): void
    {
        $this->lib->addImage(10, '2026/12/beach.jpg', 2000, 1000);
        $html = $this->html(['attachment' => 10, 'crop' => ['aspect' => '1:1'], 'widths' => [400, 800]]);
        $img = self::attrs($html, 'img');
        self::assertSame(['1000', '1000'], [$img['width'], $img['height']]);
        $sizes = array_map(static fn (array $o): string => $o['w'] . 'x' . $o['h'], $this->engine->rendered);
        self::assertContains('400x400', $sizes);
        self::assertContains('1000x1000', $sizes);
        self::assertSame([500, 0, 1000, 1000], $this->engine->rendered[0]['crop']);
        self::assertArrayNotHasKey('style', $img);
    }

    public function testAltRules(): void
    {
        $this->lib->addImage(10, '2026/12/a.jpg', 800, 600);
        self::assertSame('', self::attrs($this->html(['attachment' => 10, 'decorative' => true, 'alt' => 'ignored']), 'img')['alt']);
        self::assertSame('Своё "описание" <b>', self::attrs($this->html(['attachment' => 10, 'alt' => 'Своё "описание" <b>']), 'img')['alt']);
        $html = $this->html(['attachment' => 10, 'alt' => '"><script>alert(1)</script>', 'title' => 'T']);
        self::assertStringNotContainsString('<script>', $html);
        self::assertSame('T', self::attrs($html, 'img')['title']);
    }

    public function testExplicitFormatAndOriginal(): void
    {
        $this->lib->addImage(10, '2026/12/a.png', 1000, 500, 'image/png');
        $webp = $this->html(['attachment' => 10, 'format' => 'webp']);
        self::assertStringStartsWith('<img ', $webp);
        self::assertStringContainsString('.webp 1000w', self::attrs($webp, 'img')['srcset']);
        $this->engine->rendered = [];
        $orig = $this->html(['attachment' => 10, 'format' => 'original']);
        self::assertSame([], $this->engine->rendered);
        self::assertSame('http://example.test/wp-content/uploads/2026/12/a.png', self::attrs($orig, 'img')['src']);
    }

    public function testPngFallbackKeepsPng(): void
    {
        $this->lib->addImage(10, '2026/12/logo.png', 600, 300, 'image/png');
        $html = $this->html(['attachment' => 10]);
        $img = self::attrs($html, 'img');
        self::assertStringContainsString('.png 480w', $img['srcset']);
        self::assertStringContainsString('http://example.test/wp-content/uploads/2026/12/logo.png 600w', $img['srcset'], 'the original is the largest candidate');
    }

    public function testArtDirectionSources(): void
    {
        $this->lib->addImage(10, '2026/12/wide.jpg', 2400, 1000);
        $this->lib->addImage(12, '2026/12/tall.jpg', 900, 1600);
        $ctx = $this->ctx();
        $html = $this->html(['attachment' => 10, 'priority' => true, 'sources' => [['max_viewport' => 767, 'attachment' => 12, 'crop' => ['aspect' => '3:4']]]], [], $ctx);
        $s = self::attrs($html, 'source media="\(max-width: 767px\)" type="image\/avif"');
        self::assertSame(['900', '1200'], [$s['width'], $s['height']]);
        self::assertStringContainsString('/trl/derivatives/12/', $s['srcset']);
        self::assertMatchesRegularExpression('/<source media="\(max-width: 767px\)" type="image\/jpeg"/', $html);
        self::assertSame('(max-width: 767px)', $ctx->get('lcp_image')[0]['media']);
        self::assertSame(['10', '12'], array_values(array_unique(array_column($ctx->dependencies(), 'id'))));
    }

    public function testSvgAndGifAreServedAsIs(): void
    {
        $this->lib->addImage(20, '2026/12/icon.svg', 1, 1, 'image/svg+xml', false, ['meta' => ['width' => 24, 'height' => 24]]);
        $html = $this->html(['attachment' => 20]);
        self::assertSame('<img src="http://example.test/wp-content/uploads/2026/12/icon.svg" width="24" height="24" alt="Alt of 20" loading="lazy" decoding="async">', $html);
        $this->lib->addImage(21, '2026/12/anim.gif', 300, 200, 'image/gif');
        self::assertStringStartsWith('<img src="http://example.test/wp-content/uploads/2026/12/anim.gif" width="300" height="200"', $this->html(['attachment' => 21]));
        self::assertSame([], $this->engine->rendered);
    }

    public function testMissingAndNonImage(): void
    {
        $ctx = $this->ctx();
        self::assertSame('', $this->html(['attachment' => 999], [], $ctx));
        $issue = $ctx->issues()[0];
        self::assertSame(['error', 'trl_media_missing', '/tree/nodes/hero/content/image/attachment', true], [$issue['level'], $issue['code'], $issue['path'], $issue['blocking']]);
        self::assertSame([['type' => 'media', 'id' => '999', 'revision' => null, 'context' => '/tree/nodes/hero/content/image']], $ctx->dependencies());

        $this->lib->addImage(30, '2026/12/doc.pdf', 1, 1, 'application/pdf', false);
        $ctx = $this->ctx();
        self::assertSame('', $this->html(['attachment' => 30], [], $ctx));
        self::assertSame('trl_media_not_image', $ctx->issues()[0]['code']);
    }

    public function testFileNotOnDiskUsesOriginal(): void
    {
        $this->lib->addImage(10, '2026/12/remote.jpg', 1200, 800, 'image/jpeg', false);
        $html = $this->html(['attachment' => 10]);
        self::assertSame([], $this->engine->rendered);
        self::assertSame('http://example.test/wp-content/uploads/2026/12/remote.jpg', self::attrs($html, 'img')['src']);
    }

    public function testOptionsAttributesAreFiltered(): void
    {
        $this->lib->addImage(10, '2026/12/a.jpg', 400, 300);
        $img = self::attrs($this->html(['attachment' => 10], ['class' => 'trl-img bad"class ok-2', 'attrs' => ['data-trl-node' => 'hero', 'onclick' => 'x', 'id' => 'pic', 'style' => 'x', 'aria-hidden' => 'true']]), 'img');
        self::assertSame('trl-img ok-2', $img['class']);
        self::assertSame(['hero', 'pic', 'true'], [$img['data-trl-node'], $img['id'], $img['aria-hidden']]);
        self::assertArrayNotHasKey('onclick', $img);
        self::assertArrayNotHasKey('style', $img);
    }

    public function testCyrillicFileNameIsEncodedInSrcset(): void
    {
        $this->lib->agent = false;
        $this->lib->addImage(10, '2026/12/пляж ката.jpg', 1000, 500);
        $this->lib->atts[10]['meta']['sizes'] = ['medium_large' => ['file' => 'пляж ката-768x384.jpg', 'width' => 768, 'height' => 384, 'mime-type' => 'image/jpeg']];
        $img = self::attrs($this->html(['attachment' => 10]), 'img');
        self::assertStringContainsString('%D0%BF%D0%BB%D1%8F%D0%B6%20%D0%BA%D0%B0%D1%82%D0%B0-768x384.jpg 768w', $img['srcset']);
        self::assertStringNotContainsString(' ката', $img['srcset']);
    }

    public function testImageUrlForSocialNetworks(): void
    {
        $this->lib->addImage(10, '2026/12/beach.jpg', 2560, 1707);
        $this->store->ensure(10);
        $this->store->rows[10]['focal'] = [0.25, 0.5];
        $u = $this->service()->imageUrl(['attachment' => 10, 'alt' => 'OG'], ['width' => 1200, 'height' => 630, 'format' => 'jpeg']);
        self::assertTrue($u['derivative']);
        self::assertSame([1200, 630, 'image/jpeg', 'OG'], [$u['width'], $u['height'], $u['mime'], $u['alt']]);
        self::assertStringStartsWith('http://example.test/wp-content/uploads/trl/derivatives/10/', $u['url']);
        self::assertSame(0, $this->engine->rendered[0]['crop'][0], 'crop follows the focal point');
        $orig = $this->service()->imageUrl(10, ['format' => 'original']);
        self::assertSame(['http://example.test/wp-content/uploads/2026/12/beach.jpg', 2560, false], [$orig['url'], $orig['width'], $orig['derivative']]);
        self::assertNull($this->service()->imageUrl(404));
    }
}
