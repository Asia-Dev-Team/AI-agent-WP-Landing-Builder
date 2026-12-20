<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Media\FileName;

/** Имя файла, заданное агентом: кириллица сохраняется, расширение — по содержимому. */
#[CoversClass(FileName::class)]
final class FileNameTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function good(): iterable
    {
        yield 'cyrillic kept' => ['Пляж Ката.jpg', 'jpeg', 'Пляж Ката.jpg'];
        yield 'extension appended' => ['hero', 'png', 'hero.png'];
        yield 'jpeg alias kept, lower case' => ['photo.JPEG', 'jpeg', 'photo.jpeg'];
        yield 'path stripped' => ['../../etc/passwd/../x.svg', 'svg', 'x.svg'];
        yield 'windows path stripped' => ['C:\\Users\\a\\icon.ico', 'ico', 'icon.ico'];
        yield 'control chars removed' => ["ba\x00d\x1F.png", 'png', 'bad.png'];
        yield 'leading dots removed' => ['...hidden.webp', 'webp', 'hidden.webp'];
        yield 'NFC normalisation' => ["e\u{0301}te.jpg", 'jpeg', "\u{00E9}te.jpg"];
        yield 'double extension stays in the name' => ['shell.php.jpg', 'jpeg', 'shell.php.jpg'];
        yield 'dot-name becomes a name' => ['.jpg', 'jpeg', 'jpg.jpg'];
    }

    #[DataProvider('good')]
    public function testPrepare(string $in, string $kind, string $out): void
    {
        self::assertSame($out, FileName::prepare($in, $kind));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function bad(): iterable
    {
        yield 'empty' => ['   ', 'jpeg', 'empty'];
        yield 'extension of another type' => ['photo.png', 'jpeg', 'extension_mismatch'];
        yield 'php extension' => ['x.php', 'jpeg', 'extension_mismatch'];
        yield 'too long' => [str_repeat('я', 181) . '.jpg', 'jpeg', 'too_long'];
    }

    #[DataProvider('bad')]
    public function testRejected(string $in, string $kind, string $reason): void
    {
        try {
            FileName::prepare($in, $kind);
            self::fail('expected trl_media_bad_filename');
        } catch (TrlException $e) {
            self::assertSame('trl_media_bad_filename', $e->errorCode);
            self::assertSame($reason, $e->errors[0]['reason']);
            self::assertSame('/filename', $e->errors[0]['path']);
        }
    }

    public function testContentDisposition(): void
    {
        self::assertSame('Пляж.jpg', FileName::fromContentDisposition("attachment; filename*=UTF-8''%D0%9F%D0%BB%D1%8F%D0%B6.jpg"));
        self::assertSame('a "b".png', FileName::fromContentDisposition('attachment; filename="a \\"b\\".png"'));
        self::assertSame('plain.gif', FileName::fromContentDisposition('attachment; filename=plain.gif'));
        self::assertSame('', FileName::fromContentDisposition('inline'));
    }
}
