<?php
/**
 * Заглушки WordPress для тестов модуля SEO: тип окружения (wp_get_environment_type) — из
 * $GLOBALS['trl_test_wp']['environment'], по умолчанию production.
 */

declare(strict_types=1);

if (!function_exists('wp_get_environment_type')) {
    function wp_get_environment_type()
    {
        return $GLOBALS['trl_test_wp']['environment'] ?? 'production';
    }
}
