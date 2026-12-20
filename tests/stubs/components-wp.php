<?php
/**
 * Заглушки вложений WordPress для тестов модуля components (вывод картинок и видео без модуля медиа):
 * wp_get_attachment_image_src, wp_get_attachment_url, get_post_mime_type, get_post_meta.
 * Данные — $GLOBALS['trl_test_wp']['attachments'][id] = {url, width, height, mime, alt};
 * мета записей — $GLOBALS['trl_test_wp']['post_meta'][id][key].
 */

declare(strict_types=1);

if (!function_exists('wp_get_attachment_image_src')) {
    function wp_get_attachment_image_src($attachment_id, $size = 'thumbnail', $icon = false)
    {
        $a = $GLOBALS['trl_test_wp']['attachments'][(int) $attachment_id] ?? null;
        return is_array($a) ? [(string) $a['url'], (int) ($a['width'] ?? 0), (int) ($a['height'] ?? 0), false] : false;
    }
}

if (!function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url($attachment_id = 0)
    {
        $a = $GLOBALS['trl_test_wp']['attachments'][(int) $attachment_id] ?? null;
        return is_array($a) ? (string) $a['url'] : false;
    }
}

if (!function_exists('get_post_mime_type')) {
    function get_post_mime_type($post = null)
    {
        $a = $GLOBALS['trl_test_wp']['attachments'][(int) $post] ?? null;
        return is_array($a) ? (string) ($a['mime'] ?? '') : false;
    }
}

if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $key = '', $single = false)
    {
        if ($key === '_wp_attachment_image_alt' && isset($GLOBALS['trl_test_wp']['attachments'][(int) $post_id]['alt'])) {
            $v = $GLOBALS['trl_test_wp']['attachments'][(int) $post_id]['alt'];
        } else {
            $v = $GLOBALS['trl_test_wp']['post_meta'][(int) $post_id][$key] ?? '';
        }
        return $single ? $v : [$v];
    }
}
