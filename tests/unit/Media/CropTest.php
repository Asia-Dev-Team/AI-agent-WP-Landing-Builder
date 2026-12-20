<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Media\Crop;

/** Кадрирование: прямоугольник, соотношение сторон вокруг точки фокуса, края. */
#[CoversClass(Crop::class)]
final class CropTest extends TestCase
{
    public function testNoCropIsFull(): void
    {
        $r = Crop::rect(1600, 900, null, null);
        self::assertSame([0, 0, 1600, 900], $r);
        self::assertTrue(Crop::isFull($r, 1600, 900));
    }

    public function testAspectCentred(): void
    {
        self::assertSame([350, 0, 900, 900], Crop::rect(1600, 900, ['aspect' => '1:1'], null));
        self::assertSame([0, 0, 1600, 900], Crop::rect(1600, 900, ['aspect' => '16:9'], null));
        self::assertSame([0, 150, 1600, 600], Crop::rect(1600, 900, ['aspect' => '8:3'], null));
    }

    public function testAspectFollowsFocalAndStopsAtEdges(): void
    {
        self::assertSame([0, 0, 900, 900], Crop::rect(1600, 900, ['aspect' => '1:1'], [0.0, 0.5]));
        self::assertSame([700, 0, 900, 900], Crop::rect(1600, 900, ['aspect' => '1:1'], [1.0, 0.5]));
        self::assertSame([150, 0, 900, 900], Crop::rect(1600, 900, ['aspect' => '1:1'], [0.375, 0.2]));
    }

    public function testRectThenAspect(): void
    {
        // right half, then square inside it, focal at the far right
        self::assertSame([800, 50, 800, 800], Crop::rect(1600, 900, ['rect' => ['x' => 0.5, 'y' => 0, 'width' => 0.5, 'height' => 1], 'aspect' => '1:1'], [0.9, 0.5]));
        // rect clamped to the image
        self::assertSame([800, 0, 800, 900], Crop::rect(1600, 900, ['rect' => ['x' => 0.5, 'y' => 0, 'width' => 0.9, 'height' => 1]], null));
    }

    public function testBadAspectIgnored(): void
    {
        self::assertSame([0, 0, 100, 50], Crop::rect(100, 50, ['aspect' => '0:1'], null));
        self::assertSame([0, 0, 100, 50], Crop::rect(100, 50, ['aspect' => 'wide'], null));
    }

    public function testHeightAndObjectPosition(): void
    {
        self::assertSame(480, Crop::heightFor(480, [350, 0, 900, 900]));
        self::assertSame(270, Crop::heightFor(480, [0, 0, 1600, 900]));
        self::assertSame([50.0, 50.0], Crop::objectPosition([350, 0, 900, 900], 1600, 900));
        self::assertSame([0.0, 50.0], Crop::objectPosition([0, 0, 900, 900], 1600, 900));
        self::assertSame([100.0, 50.0], Crop::objectPosition([700, 0, 900, 900], 1600, 900));
    }
}
