<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Schema\FormatRegistry;

/**
 * Встроенные форматы JSON Schema и регистрация своих.
 */
#[CoversClass(FormatRegistry::class)]
final class FormatRegistryTest extends TestCase
{
    #[DataProvider('formats')]
    public function testBuiltInFormat(string $format, string $value, bool $expected): void
    {
        self::assertSame($expected, (new FormatRegistry())->check($format, $value), "{$format}: " . var_export($value, true));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function formats(): iterable
    {
        $cases = [
            'date-time' => [
                ['2026-12-19T10:00:00Z', true], ['2026-12-19t10:00:00.123+07:00', true], ['2016-12-31T23:59:60Z', true], ['2016-12-31T16:59:60-07:00', true],
                ['2026-12-19 10:00:00Z', false], ['2026-02-30T10:00:00Z', false], ['2026-12-19T24:00:00Z', false], ['2026-12-19T10:00:00', false],
                ['2026-12-19T10:00:60Z', false], ['2026-12-19T10:00:00+25:00', false], ["2026-12-19T10:00:00Z\n", false],
            ],
            'date' => [['2024-02-29', true], ['2023-02-29', false], ['2026-1-01', false], ['2026-13-01', false], ['20261219', false]],
            'time' => [['10:00:00Z', true], ['23:59:59.5+07:00', true], ['10:00', false], ['10:00:00', false], ['25:00:00Z', false]],
            'uri' => [
                ['https://site.example/a?b=1#c', true], ['mailto:info@site.example', true], ['urn:trl:schema:x', true], ['tel:+15550100', true],
                ['/relative/path', false], ['http://a b', false], ['https://пример.рф/', false], ['https://x/%zz', false], ['', false],
            ],
            'uri-reference' => [['/relative/path', true], ['#frag', true], ['', true], ['../a', true], ['https://x.y', true], ['a b', false], ['%zz', false], ['пример', false]],
            'email' => [['info@site.example', true], ['a.b+c@sub.example.co', true], ['no-at', false], ['a@', false], ['@b.c', false], ['a b@c.d', false]],
            'uuid' => [['123e4567-e89b-12d3-a456-426614174000', true], ['123E4567-E89B-12D3-A456-426614174000', true], ['123e4567e89b12d3a456426614174000', false], ['123e4567-e89b-12d3-a456-42661417400g', false]],
            'regex' => [['^[a-z]+$', true], ['\\d+', true], ['(?<name>x)', true], ['(', false], ['[a-', false], ['\\', false]],
            'hostname' => [
                ['site.example', true], ['a', true], ['xn--e1afmkfd.xn--p1ai', true], ['my-host', true],
                ['-a.com', false], ['a-.com', false], ['a..b', false], [str_repeat('a', 64) . '.com', false], ['a_b.com', false], ['пример.рф', false], ['', false], ['trailing.dot.', false],
            ],
            'ipv4' => [['198.51.100.10', true], ['0.0.0.0', true], ['256.1.1.1', false], ['01.2.3.4', false], ['1.2.3', false], ['::1', false]],
            'ipv6' => [['::1', true], ['2001:db8::1', true], ['::ffff:1.2.3.4', true], ['1.2.3.4', false], ['2001:db8:::1', false], ['fe80::1%eth0', false], ['gggg::1', false]],
            'json-pointer' => [['', true], ['/a/b~0', true], ['a', false], ['/~2', false]],
            'safe-url' => [
                ['https://site.example/a?b=1#c', true], ['http://x.test', true], ['HTTPS://X.TEST/', true], ['mailto:info@site.example', true],
                ['tel:+15550100', true], ['/path/page', true], ['#anchor', true], ['?q=1', true], ['page/sub', true], ['./a', true], ['../a', true],
                ['//cdn.example.com/x.js', true], [' /padded ', true], ["https://x.test/\n", true], ['/a:b', true], ['/a?x=1:2', true],
                ['https://x.test/?a=1&b=2', true], ['https://x.test/?a=1&amp;b=2', true], ['/q?x=&#106;', true], ['https://пример.рф/', true],
                ['', false], ['   ', false], ['javascript:alert(1)', false], ['JavaScript:alert(1)', false], [' javascript:alert(1)', false],
                ['vbscript:msgbox(1)', false], ['data:text/html,<script>alert(1)</script>', false], ['file:///etc/passwd', false],
                ['ftp://x.test', false], ['blob:https://x.test/1', false], ['a:b', false], ['https:', false], ['https:foo', false],
                ['https:///x', false], ['http:// x.test', false], ['mailto:', false], ['tel:', false],
                ["java\nscript:alert(1)", false], ["java\tscript:alert(1)", false], ["\x01javascript:alert(1)", false], ["/path\x00", false],
                ["/a\x7F", false], ["/a\u{0085}", false], ['java script:alert(1)', false], ["\u{00A0}javascript:alert(1)", false],
                ['%6Aavascript:alert(1)', false], ['&#106;avascript:alert(1)', false], ['&#x6A;avascript:alert(1)', false],
                ['&#0000106avascript:alert(1)', false], ['javascript&colon;alert(1)', false], ['java&Tab;script:alert(1)', false],
                ['&amp;#106;avascript:alert(1)', false], ['/x&#10;y', false], ["\xFF", false],
            ],
        ];
        foreach ($cases as $format => $list) {
            foreach ($list as [$value, $expected]) {
                yield "{$format} " . var_export($value, true) => [$format, $value, $expected];
            }
        }
    }

    public function testRegisterHasCheckNames(): void
    {
        $r = new FormatRegistry();
        self::assertTrue($r->has('date-time'));
        self::assertFalse($r->has('color'));
        self::assertTrue($r->check('color', 'anything'), 'неизвестный формат проходит');

        $r->register('color', static fn (string $v): bool => preg_match('/^#[0-9a-f]{6}$/D', $v) === 1);
        self::assertTrue($r->has('color'));
        self::assertTrue($r->check('color', '#ff00aa'));
        self::assertFalse($r->check('color', 'red'));

        $r->register('date', static fn (string $v): bool => $v === 'today');
        self::assertTrue($r->check('date', 'today'), 'замена встроенного');

        self::assertContains('color', $r->names());
        self::assertSame(['color', 'date', 'date-time', 'email', 'hostname', 'ipv4', 'ipv6', 'json-pointer', 'regex', 'safe-url', 'time', 'uri', 'uri-reference', 'uuid'], $r->names());
        self::assertFalse((new FormatRegistry())->has('color'), 'реестры независимы');
    }

    public function testEmptyNameIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new FormatRegistry())->register('', static fn (string $v): bool => true);
    }

    public function testDefaultsIsOneSharedInstance(): void
    {
        self::assertSame(FormatRegistry::defaults(), FormatRegistry::defaults());
        self::assertTrue(FormatRegistry::defaults()->has('uuid'));
    }

    public function testDescribe(): void
    {
        $r = new FormatRegistry();
        $d = $r->describe();
        self::assertSame($r->names(), array_keys($d));
        foreach ($d as $name => $text) {
            self::assertNotSame('', $text, "описание встроенного формата {$name}");
        }
        self::assertStringContainsString('javascript:', $d['safe-url']);
        self::assertStringContainsString('safe-url', $d['uri'], 'uri отсылает к safe-url для ссылок');

        $r->register('color', static fn (string $v): bool => true, 'CSS color.');
        $r->register('bare', static fn (string $v): bool => true);
        self::assertSame('CSS color.', $r->describe()['color']);
        self::assertSame('', $r->describe()['bare']);
    }

    public function testResetDropsTheSharedRegistry(): void
    {
        $shared = new \ReflectionProperty(FormatRegistry::class, 'shared');
        $before = FormatRegistry::defaults();
        try {
            $before->register('trl-test-reset', static fn (string $v): bool => false);
            FormatRegistry::reset();
            $after = FormatRegistry::defaults();
            self::assertNotSame($before, $after);
            self::assertFalse($after->has('trl-test-reset'), 'после reset() — только встроенные форматы');
            self::assertTrue($after->has('safe-url'));
        } finally {
            $shared->setValue(null, $before); // остальным тестам — прежний общий реестр
        }
    }
}
