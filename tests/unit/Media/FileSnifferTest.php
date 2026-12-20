<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Media\FileSniffer;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\FakeLibrary;

/** Тип файла по содержимому: каталог типов, проверка целостности картинок, подделки. */
#[CoversClass(FileSniffer::class)]
final class FileSnifferTest extends TestCase
{
    private static function ico(int $count = 1): string
    {
        $png = FakeLibrary::image(16, 16, 'image/png');
        $dir = pack('vvv', 0, 1, $count);
        $offset = 6 + 16 * $count;
        $data = '';
        for ($i = 0; $i < $count; $i++) {
            $dir .= pack('CCCCvvVV', 16, 16, 0, 0, 1, 32, strlen($png), $offset + strlen($data));
            $data .= $png;
        }
        return $dir . $data;
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function samples(): iterable
    {
        yield 'jpeg' => [FakeLibrary::image(20, 10, 'image/jpeg'), 'jpeg'];
        yield 'png' => [FakeLibrary::image(20, 10, 'image/png'), 'png'];
        yield 'gif' => [FakeLibrary::image(20, 10, 'image/gif'), 'gif'];
        yield 'webp' => [FakeLibrary::image(20, 10, 'image/webp'), 'webp'];
        yield 'avif brand' => ["\x00\x00\x00\x1Cftypavif\x00\x00\x00\x00avifmif1miaf" . str_repeat("\x00", 40), 'avif'];
        yield 'avif via mif1' => ["\x00\x00\x00\x18ftypmif1\x00\x00\x00\x00mif1avif" . str_repeat("\x00", 40), 'avif'];
        yield 'heic is not accepted' => ["\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic" . str_repeat("\x00", 40), null];
        yield 'mp4' => ["\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2" . str_repeat("\x00", 40), 'mp4'];
        yield 'quicktime is not accepted' => ["\x00\x00\x00\x14ftypqt  \x00\x00\x02\x00qt  " . str_repeat("\x00", 40), null];
        yield 'webm' => ["\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm" . str_repeat("\x00", 20), 'webm'];
        yield 'pdf' => ["%PDF-1.7\n%\xE2\xE3\xCF\xD3\n1 0 obj", 'pdf'];
        yield 'ico' => [self::ico(), 'ico'];
        yield 'ico with entry outside the file' => [substr(self::ico(), 0, 40), null];
        yield 'svg plain' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'svg'];
        yield 'svg with declaration, comment, BOM' => ["\xEF\xBB\xBF<?xml version=\"1.0\"?>\n<!-- x -->\n<svg viewBox=\"0 0 1 1\"></svg>", 'svg'];
        yield 'svg with doctype (rejected later)' => ['<!DOCTYPE svg [<!ENTITY a "b">]><svg/>', 'svg'];
        yield 'html is not svg' => ['<html><body><svg/></body></html>', null];
        yield 'php' => ["<?php echo 'x';", null];
        yield 'text' => ['hello world', null];
        yield 'empty' => ['', null];
        yield 'cur cursor' => ["\x00\x00\x02\x00\x01\x00" . str_repeat("\x00", 30), null];
    }

    #[DataProvider('samples')]
    public function testDetect(string $bytes, ?string $kind): void
    {
        self::assertSame($kind, FileSniffer::detect($bytes));
    }

    public function testDimensionsMatchKind(): void
    {
        self::assertSame([20, 10], FileSniffer::dimensions('jpeg', FakeLibrary::image(20, 10, 'image/jpeg')));
        self::assertSame([20, 10], FileSniffer::dimensions('png', FakeLibrary::image(20, 10, 'image/png')));
        self::assertSame([16, 16], FileSniffer::dimensions('ico', self::ico()));
        // PNG content declared as JPEG kind: refused
        self::assertNull(FileSniffer::dimensions('jpeg', FakeLibrary::image(20, 10, 'image/png')));
        // GIF header followed by a script (polyglot): the header gives dimensions, but it does not decode
        $poly = "GIF89a\x10\x00\x10\x00<?php system(\$_GET['c']); ?>";
        self::assertSame('gif', FileSniffer::detect($poly));
        self::assertSame([16, 16], FileSniffer::dimensions('gif', $poly));
        self::assertFalse(FileSniffer::decodes('gif', $poly, 16, 16));
        // truncated JPEG: does not decode
        $jpeg = FakeLibrary::image(200, 100, 'image/jpeg');
        self::assertTrue(FileSniffer::decodes('jpeg', $jpeg, 200, 100));
        self::assertFalse(FileSniffer::decodes('jpeg', substr($jpeg, 0, 300), 200, 100));
        self::assertFalse(FileSniffer::decodes('jpeg', $jpeg, 201, 100), 'size must match the header');
        self::assertNull(FileSniffer::dimensions('pdf', '%PDF-1.4'));
    }

    public function testAvifDimensionsFromIspe(): void
    {
        $bytes = "\x00\x00\x00\x1Cftypavif\x00\x00\x00\x00avifmif1miaf" . "\x00\x00\x00\x14ispe\x00\x00\x00\x00" . pack('NN', 640, 480);
        self::assertSame([640, 480], FileSniffer::dimensions('avif', $bytes));
    }

    public function testCatalog(): void
    {
        self::assertSame('image/svg+xml', FileSniffer::mime('svg'));
        self::assertSame(['jpg', 'jpeg', 'jpe'], FileSniffer::extensions('jpeg'));
        self::assertSame('icon', FileSniffer::group('ico'));
        self::assertSame('ico', FileSniffer::kindOfMime('image/vnd.microsoft.icon'));
        self::assertSame('', FileSniffer::kindOfMime('application/zip'));
        self::assertSame('other', FileSniffer::group(''));
    }
}
