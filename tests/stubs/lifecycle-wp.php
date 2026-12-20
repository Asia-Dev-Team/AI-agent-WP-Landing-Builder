<?php
/**
 * Заглушки WordPress для тестов модуля Lifecycle: путь файла вложения (get_attached_file) — из
 * $GLOBALS['trl_test_attached_files'][id] (тест кладёт туда временный файл); скачивание по адресу
 * (wp_safe_remote_get) — тело из $GLOBALS['trl_test_remote'][url] (нет адреса — 404), запросы — в
 * $GLOBALS['trl_test_remote_log'][] (адрес и аргументы).
 */

declare(strict_types=1);

if (!function_exists('get_attached_file')) {
    function get_attached_file($attachment_id, $unfiltered = false)
    {
        return $GLOBALS['trl_test_attached_files'][(int) $attachment_id] ?? false;
    }
}

if (!function_exists('wp_safe_remote_get')) {
    function wp_safe_remote_get($url, $args = [])
    {
        $GLOBALS['trl_test_remote_log'][] = ['url' => (string) $url, 'args' => (array) $args];
        $body = $GLOBALS['trl_test_remote'][(string) $url] ?? null;
        return ['response' => ['code' => $body === null ? 404 : 200, 'message' => ''], 'body' => (string) $body, 'headers' => []];
    }
}

if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response)
    {
        return is_array($response) ? (string) ($response['body'] ?? '') : '';
    }
}
