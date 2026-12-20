<?php
/**
 * Заглушки WordPress для тестов модуля admin (дашборд «Landings»): адреса админки, nonce, wp_die (исключение),
 * переадресация (запоминается), даты, пользователи, меню, загрузка переводов.
 */

declare(strict_types=1);

if (!class_exists('TrlTestsWpDie')) {
    /** wp_die() в тестах: исключение с текстом и кодом ответа. */
    final class TrlTestsWpDie extends \RuntimeException
    {
    }
}

if (!function_exists('admin_url')) {
    function admin_url($path = '', $scheme = 'admin')
    {
        return 'http://example.test/wp-admin/' . ltrim((string) $path, '/');
    }
}

if (!function_exists('wp_create_nonce')) {
    /** Упрощено: nonce зависит от действия и пользователя, без срока. */
    function wp_create_nonce($action = -1)
    {
        return substr(hash('sha256', 'nonce|' . $action . '|' . get_current_user_id()), 0, 10);
    }
}

if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action = -1)
    {
        return is_string($nonce) && $nonce !== '' && hash_equals(wp_create_nonce($action), $nonce) ? 1 : false;
    }
}

if (!function_exists('wp_die')) {
    /** Код ответа — из $args['response'] (как в WordPress), по умолчанию 500. */
    function wp_die($message = '', $title = '', $args = [])
    {
        $code = is_array($args) && isset($args['response']) ? (int) $args['response'] : (is_int($args) ? $args : 500);
        throw new TrlTestsWpDie((string) $message, $code);
    }
}

if (!function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($location, $status = 302, $x_redirect_by = 'WordPress')
    {
        $GLOBALS['trl_test_wp']['redirect'] = [(string) $location, (int) $status];
        return true;
    }
}

if (!function_exists('wp_date')) {
    /** Упрощено: часовой пояс сайта — UTC. */
    function wp_date($format, $timestamp = null, $timezone = null)
    {
        return gmdate((string) $format, $timestamp ?? time());
    }
}

if (!function_exists('get_userdata')) {
    /**
     * Пользователи из $GLOBALS['trl_test_wp']['users'] (trl_tests_set_user); упрощено — объект с ID, user_login и
     * display_name (= $GLOBALS['trl_test_wp']['display_names'][ID] или логин).
     */
    function get_userdata($user_id)
    {
        $u = $GLOBALS['trl_test_wp']['users'][(int) $user_id] ?? null;
        if ($u === null) {
            return false;
        }
        return (object) ['ID' => $u->ID, 'user_login' => $u->user_login, 'display_name' => $GLOBALS['trl_test_wp']['display_names'][$u->ID] ?? $u->user_login];
    }
}

if (!function_exists('add_menu_page')) {
    function add_menu_page($page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon_url = '', $position = null)
    {
        $GLOBALS['trl_test_wp']['menu'][$menu_slug] = compact('page_title', 'menu_title', 'capability', 'icon_url');
        return 'toplevel_page_' . $menu_slug;
    }
}

if (!function_exists('load_plugin_textdomain')) {
    function load_plugin_textdomain($domain, $deprecated = false, $plugin_rel_path = false)
    {
        $GLOBALS['trl_test_wp']['textdomains'][$domain] = $plugin_rel_path;
        return true;
    }
}
