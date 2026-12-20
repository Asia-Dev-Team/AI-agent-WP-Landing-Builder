<?php
/**
 * Загрузка юнит-тестов плагина ai-agent-wp-landing-builder (phpunit.xml.dist → tools/test.sh).
 *
 * Без WordPress: константы, которые проверяют файлы плагина, автозагрузчик PSR-4
 * и заглушки функций WordPress из tests/stubs/ (сначала wp-functions.php, потом
 * остальные *.php по алфавиту — свои заглушки модуль кладёт отдельным файлом).
 */

declare(strict_types=1);

define('TRL_TESTS_ROOT', dirname(__DIR__));
define('TRL_TESTS_PLUGIN_DIR', TRL_TESTS_ROOT);   // the plugin is the repository root

// Файлы плагина начинаются с `defined('ABSPATH') || exit;` — без константы тесты молча завершатся.
defined('ABSPATH') || define('ABSPATH', TRL_TESTS_ROOT . '/tests/.wordpress/');
defined('WPINC') || define('WPINC', 'wp-includes');
defined('TRL_TESTING') || define('TRL_TESTING', true);

/**
 * Путь к файлу класса по PSR-4 или null, если класс не из пространств имён плагина и тестов.
 */
function trl_tests_class_file(string $class): ?string
{
    static $map = [
        'AsiaDevTeam\\LandingBuilder\\Tests\\' => TRL_TESTS_ROOT . '/tests/unit/',
        'AsiaDevTeam\\LandingBuilder\\'        => TRL_TESTS_PLUGIN_DIR . '/src/',
    ];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            return $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    }
    return null;
}

spl_autoload_register(static function (string $class): void {
    $file = trl_tests_class_file($class);
    if ($file !== null && is_file($file)) {
        require $file;
    }
});

require_once TRL_TESTS_PLUGIN_DIR . '/vendor-prefixed/autoload.php';
require __DIR__ . '/stubs/wp-functions.php';
$trl_stub_files = glob(__DIR__ . '/stubs/*.php') ?: [];
sort($trl_stub_files);
foreach ($trl_stub_files as $trl_stub_file) {
    if (basename($trl_stub_file) !== 'wp-functions.php') {
        require_once $trl_stub_file;
    }
}
unset($trl_stub_files, $trl_stub_file);
