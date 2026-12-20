<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Media\MediaRef;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/** Схема ссылки на медиа (urn:trl:schema:media-ref) и разбор ссылок в документе. */
#[CoversClass(MediaRef::class)]
final class MediaRefTest extends TestCase
{
    private function registry(): SchemaRegistry
    {
        $r = new SchemaRegistry();
        MediaRef::register($r);
        $r->add('holder', ['type' => 'object', 'properties' => ['image' => ['$ref' => 'urn:trl:schema:media-ref']]]);
        return $r;
    }

    /** @return iterable<string, array{array}> */
    public static function valid(): iterable
    {
        yield 'minimal' => [['attachment' => 12]];
        yield 'full' => [[
            'attachment' => 12, 'alt' => 'Пляж', 'title' => 't', 'decorative' => false, 'focal' => ['x' => 0.3, 'y' => 1],
            'crop' => ['aspect' => '1.91:1', 'rect' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.9]], 'quality' => 70,
            'format' => 'auto', 'widths' => [480, 960], 'max_width' => 1200, 'sizes' => '(min-width: 1024px) calc(50vw - 2rem), 100vw',
            'loading' => 'eager', 'decoding' => 'async', 'priority' => true, 'fit' => 'cover',
            'sources' => [['max_viewport' => 767, 'attachment' => 13, 'crop' => ['aspect' => '1:1']], ['media' => '(orientation: portrait)']],
        ]];
        yield 'variable' => [['$var' => 'hero_image']];
        yield 'parameter' => [['$param' => 'image']];
    }

    #[DataProvider('valid')]
    public function testValid(array $ref): void
    {
        self::assertSame([], $this->registry()->validate('holder', ['image' => $ref]));
    }

    /** @return iterable<string, array{array}> */
    public static function invalid(): iterable
    {
        yield 'no attachment' => [['alt' => 'x']];
        yield 'attachment string' => [['attachment' => '12']];
        yield 'attachment zero' => [['attachment' => 0]];
        yield 'unknown key' => [['attachment' => 1, 'onload' => 'x']];
        yield 'sizes with quote' => [['attachment' => 1, 'sizes' => '100vw" onerror="x']];
        yield 'sizes with angle bracket' => [['attachment' => 1, 'sizes' => '<b>']];
        yield 'focal out of range' => [['attachment' => 1, 'focal' => ['x' => 1.5, 'y' => 0]]];
        yield 'bad format' => [['attachment' => 1, 'format' => 'bmp']];
        yield 'bad aspect' => [['attachment' => 1, 'crop' => ['aspect' => '16x9']]];
        yield 'empty crop' => [['attachment' => 1, 'crop' => []]];
        yield 'source without condition' => [['attachment' => 1, 'sources' => [['attachment' => 2]]]];
        yield 'source media injection' => [['attachment' => 1, 'sources' => [['media' => '(min-width: 1px)"><script>']]]];
        yield 'var with extra key' => [['$var' => 'x', 'alt' => 'y']];
    }

    #[DataProvider('invalid')]
    public function testInvalid(array $ref): void
    {
        self::assertNotSame([], $this->registry()->validate('holder', ['image' => $ref]));
    }

    public function testCollectFindsRefsWithPaths(): void
    {
        $doc = [
            'tree' => ['nodes' => ['n/1' => ['content' => ['image' => ['attachment' => 5, 'sources' => [['attachment' => 6, 'max_viewport' => 600]]]]]]],
            'seo' => ['og' => ['image' => ['attachment' => 7]]],
            'variables' => ['hero' => ['value' => ['attachment' => 8]]],
            'other' => ['attachment' => 'x'],
        ];
        $found = MediaRef::collect($doc);
        self::assertSame(['/tree/nodes/n~11/content/image', '/seo/og/image', '/variables/hero/value'], array_column($found, 'path'));
        self::assertSame([5, 6], MediaRef::attachments($found[0]['ref']));
    }

    public function testSourceMedia(): void
    {
        self::assertSame('(max-width: 767px)', MediaRef::sourceMedia(['max_viewport' => 767]));
        self::assertSame('(orientation: portrait) and (min-width: 768px)', MediaRef::sourceMedia(['media' => '(orientation: portrait)', 'min_viewport' => 768]));
        self::assertSame('((min-width: 1px), (orientation: portrait)) and (max-width: 9px)', MediaRef::sourceMedia(['media' => '(min-width: 1px), (orientation: portrait)', 'max_viewport' => 9]));
        self::assertNull(MediaRef::sourceMedia(['media' => '"><x']));
        self::assertNull(MediaRef::sourceMedia([]));
    }

    public function testHelpers(): void
    {
        self::assertEqualsWithDelta(16 / 9, MediaRef::aspect('16:9'), 1e-9);
        self::assertNull(MediaRef::aspect('16:0'));
        self::assertSame('50vw', MediaRef::sizes(' 50vw '));
        self::assertNull(MediaRef::sizes('a;b'));
        self::assertSame([0.2, 0.8], MediaRef::focal(['x' => 0.2, 'y' => 0.8]));
        self::assertNull(MediaRef::focal(['x' => 2, 'y' => 0]));
        self::assertTrue(MediaRef::isRef(['attachment' => 3]));
        self::assertFalse(MediaRef::isRef([['attachment' => 3]]));
    }
}
