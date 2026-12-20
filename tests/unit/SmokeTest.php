<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Окружение юнит-тестов: PHP сервера, константы, автозагрузчик, заглушки WordPress.
 */
#[CoversNothing]
final class SmokeTest extends TestCase
{
    protected function setUp(): void
    {
        trl_tests_reset_wp_state();
    }

    public function testPhpIsAtLeast85(): void
    {
        self::assertGreaterThanOrEqual(80500, PHP_VERSION_ID, 'PHP ' . PHP_VERSION);
    }

    public function testPluginFilesWillNotExit(): void
    {
        self::assertTrue(defined('ABSPATH'));
        self::assertTrue(defined('TRL_TESTING'));
    }

    public function testAutoloaderMapsBothNamespaces(): void
    {
        self::assertSame(
            TRL_TESTS_PLUGIN_DIR . '/src/Core/Plugin.php',
            (string) trl_tests_class_file('AsiaDevTeam\\LandingBuilder\\Core\\Plugin')
        );
        self::assertStringEndsWith(
            '/tests/unit/Db/FooTest.php',
            (string) trl_tests_class_file('AsiaDevTeam\\LandingBuilder\\Tests\\Db\\FooTest')
        );
        self::assertNull(trl_tests_class_file('Other\\Vendor\\Thing'));
    }

    public function testEscapingStubs(): void
    {
        self::assertSame('&lt;b&gt;&quot;x&quot; &amp; &#039;y&#039;&lt;/b&gt;', esc_html('<b>"x" & \'y\'</b>'));
        self::assertSame('&amp;', esc_attr('&amp;'), 'без двойного кодирования');
        self::assertSame('', esc_url('javascript:alert(1)'));
        self::assertSame('https://example.test/?a=1&#038;b=2', esc_url('https://example.test/?a=1&b=2'));
        self::assertSame('https://example.test/?a=1&b=2', esc_url_raw('https://example.test/?a=1&b=2'));
        self::assertSame('{"a":"\u0444"}', wp_json_encode(['a' => 'ф']));
        self::assertSame('Привет мир', sanitize_text_field("  <b>Привет</b>\n\tмир  "));
        self::assertSame(5, absint('-5'));
    }

    public function testKsesKeepsAllowedAndStripsTheRest(): void
    {
        $html = '<p class="x" onclick="evil()">Hi <a href="javascript:alert(1)" title="t">l</a><script>s()</script></p>';
        self::assertSame('<p class="x">Hi <a href="alert(1)" title="t">l</a>s()</p>', wp_kses_post($html));
        self::assertSame('a &lt; b', wp_kses('a < b', []));
    }

    public function testOptionsAndHooksLiveInMemory(): void
    {
        self::assertFalse(get_option('trl_missing'));
        self::assertTrue(update_option('trl_x', ['a' => 1]));
        self::assertFalse(update_option('trl_x', ['a' => 1]), 'не изменилось — false');
        self::assertSame(['a' => 1], get_option('trl_x'));

        add_filter('trl_test', static fn (string $v, string $s): string => $v . $s, 20, 2);
        add_filter('trl_test', static fn (string $v): string => strtoupper($v));
        self::assertSame('Ab', apply_filters('trl_test', 'a', 'b'), 'приоритет 10, потом 20');

        trl_tests_reset_wp_state();
        self::assertFalse(get_option('trl_x'));
        self::assertSame('a', apply_filters('trl_test', 'a', 'b'));
    }
}
