<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Ids;

/**
 * ID с префиксом и ULID: формат, сортировка, монотонность, ID узлов.
 */
#[CoversClass(Ids::class)]
final class IdsTest extends TestCase
{
    private const ULID = '[0-7][0-9a-hjkmnp-tv-z]{25}';

    protected function setUp(): void
    {
        Ids::resetState();
    }

    protected function tearDown(): void
    {
        Ids::resetState();
    }

    public function testNewHasPrefixAndLowerCaseUlid(): void
    {
        $id = Ids::new('lnd');
        self::assertMatchesRegularExpression('/^lnd_' . self::ULID . '$/D', $id);
        self::assertSame(30, strlen($id));
        self::assertSame($id, strtolower($id));
        self::assertTrue(Ids::isValid($id));
        self::assertTrue(Ids::isValid($id, 'lnd'));
        self::assertFalse(Ids::isValid($id, 'prj'));
    }

    public function testPrefixWithTrailingUnderscoreIsAccepted(): void
    {
        self::assertStringStartsWith('prj_', Ids::new('prj_'));
        self::assertStringStartsNotWith('prj__', Ids::new('prj_'));
        self::assertTrue(Ids::isValid(Ids::new('prj'), 'prj_'));
    }

    #[DataProvider('badPrefixes')]
    public function testInvalidPrefixIsRejected(string $prefix): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Ids::new($prefix);
    }

    /** @return iterable<string, array{string}> */
    public static function badPrefixes(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Lnd'];
        yield 'starts with a digit' => ['1ab'];
        yield 'dash' => ['a-b'];
        yield 'too long' => [str_repeat('a', 17)];
        yield 'double underscore' => ['a__'];
    }

    public function testTimeIsEncodedAsInTheUlidSpec(): void
    {
        // Пример из спецификации ULID: 1469918176385 → 01ARYZ6S41.
        self::assertSame('01aryz6s41', substr(Ids::ulid(1469918176385), 0, 10));
        Ids::resetState();
        self::assertSame('0000000000', substr(Ids::ulid(0), 0, 10));
        Ids::resetState();
        self::assertSame('7zzzzzzzzz', substr(Ids::ulid(0xFFFFFFFFFFFF), 0, 10));
    }

    public function testTimeOutOfRangeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Ids::ulid(0x1000000000000);
    }

    public function testTimeOfAnIdRoundTrips(): void
    {
        $before = (int) floor(microtime(true) * 1000);
        $id = Ids::new('ver');
        $after = (int) floor(microtime(true) * 1000);
        $ms = Ids::time($id);
        self::assertNotNull($ms);
        self::assertGreaterThanOrEqual($before, $ms);
        self::assertLessThanOrEqual($after, $ms);
        self::assertNull(Ids::time('not-an-id'));
    }

    public function testIdsSortInCreationOrderAndAreUnique(): void
    {
        $ids = [];
        for ($i = 0; $i < 2000; $i++) {
            $ids[] = Ids::new('res');
        }
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        self::assertSame($ids, $sorted);
        self::assertCount(2000, array_unique($ids));
    }

    public function testMonotonicWithinOneMillisecond(): void
    {
        $a = Ids::ulid(1700000000000);
        $b = Ids::ulid(1700000000000);
        $c = Ids::ulid(1700000000000);
        self::assertSame(substr($a, 0, 10), substr($b, 0, 10));
        self::assertLessThan(0, strcmp($a, $b));
        self::assertLessThan(0, strcmp($b, $c));
        self::assertSame(self::plusOne(substr($a, 10)), substr($b, 10), 'случайная часть +1');
    }

    public function testMonotonicWhenTheClockGoesBack(): void
    {
        $a = Ids::ulid(1700000002000);
        $b = Ids::ulid(1700000001000);
        self::assertSame(substr($a, 0, 10), substr($b, 0, 10), 'время не идёт назад');
        self::assertLessThan(0, strcmp($a, $b));
    }

    public function testRandomOverflowMovesToTheNextMillisecond(): void
    {
        $a = Ids::ulid(1700000000000);
        $hi = new \ReflectionProperty(Ids::class, 'randHi');
        $lo = new \ReflectionProperty(Ids::class, 'randLo');
        $hi->setValue(null, 0xFFFFFFFFFF);
        $lo->setValue(null, 0xFFFFFFFFFF);
        $b = Ids::ulid(1700000000000);
        self::assertSame(1700000000001, Ids::time('x_' . $b));
        self::assertLessThan(0, strcmp($a, $b));
    }

    public function testRandomPartCarriesBetweenHalves(): void
    {
        Ids::ulid(1700000000000);
        $hi = new \ReflectionProperty(Ids::class, 'randHi');
        $lo = new \ReflectionProperty(Ids::class, 'randLo');
        $hi->setValue(null, 5);
        $lo->setValue(null, 0xFFFFFFFFFF);
        $b = Ids::ulid(1700000000000);
        self::assertSame('0000000600000000', substr($b, 10));
    }

    #[DataProvider('validity')]
    public function testIsValid(string $id, ?string $prefix, bool $expected): void
    {
        self::assertSame($expected, Ids::isValid($id, $prefix));
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function validity(): iterable
    {
        $ulid = '01jfx3k4m5n6p7q8r9s0t1v2w3';
        yield 'any prefix' => ["lnd_{$ulid}", null, true];
        yield 'given prefix' => ["lnd_{$ulid}", 'lnd', true];
        yield 'other prefix' => ["lnd_{$ulid}", 'prj', false];
        yield 'upper case' => ['lnd_' . strtoupper($ulid), null, false];
        yield 'too short' => ['lnd_' . substr($ulid, 1), null, false];
        yield 'excluded letter i' => ['lnd_01jfx3k4m5n6p7q8r9s0t1v2wi', null, false];
        yield 'excluded letter u' => ['lnd_01jfx3k4m5n6p7q8r9s0t1v2wu', null, false];
        yield 'time overflow' => ["lnd_8{$ulid}", null, false];
        yield 'trailing newline' => ["lnd_{$ulid}\n", null, false];
        yield 'no prefix' => [$ulid, null, false];
        yield 'bad prefix argument' => ["lnd_{$ulid}", 'L-nd', false];
    }

    #[DataProvider('nodeIds')]
    public function testIsNodeId(string $id, bool $expected): void
    {
        self::assertSame($expected, Ids::isNodeId($id));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function nodeIds(): iterable
    {
        yield 'word' => ['hero', true];
        yield 'one letter' => ['a', true];
        yield 'dash and underscore' => ['cta-main_2', true];
        yield 'generated' => ['n_01jfx3k4m5n6p7q8r9s0t1v2w3', true];
        yield '64 chars' => [str_repeat('a', 64), true];
        yield '65 chars' => [str_repeat('a', 65), false];
        yield 'empty' => ['', false];
        yield 'upper case' => ['Hero', false];
        yield 'starts with a digit' => ['1hero', false];
        yield 'starts with a dash' => ['-hero', false];
        yield 'space' => ['he ro', false];
        yield 'non-ASCII' => ['héro', false];
        yield 'trailing newline' => ["hero\n", false];
    }

    public function testNewNode(): void
    {
        $id = Ids::newNode();
        self::assertMatchesRegularExpression('/^n_' . self::ULID . '$/D', $id);
        self::assertTrue(Ids::isNodeId($id));
        self::assertTrue(Ids::isValid($id, 'n'));
    }

    /** Crockford base32 string + 1 (for the 16-char random part, no overflow in the test). */
    private static function plusOne(string $s): string
    {
        $alphabet = '0123456789abcdefghjkmnpqrstvwxyz';
        $i = strlen($s) - 1;
        while ($i >= 0) {
            $d = strpos($alphabet, $s[$i]);
            if ($d < 31) {
                return substr($s, 0, $i) . $alphabet[$d + 1] . str_repeat('0', strlen($s) - $i - 1);
            }
            $i--;
        }
        return $s;
    }
}
