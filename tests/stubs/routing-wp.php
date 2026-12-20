<?php
/**
 * Заглушки WordPress для тестов модуля Routing (tests/unit/Routing): wp_parse_url, plugin_basename,
 * WP_Post. Объявляются, только если их ещё нет.
 */

declare(strict_types=1);

if (!function_exists('wp_parse_url')) {
    /** Как в WordPress: parse_url() (для URL без схемы WordPress делает то же самое в этих тестах). */
    function wp_parse_url($url, $component = -1)
    {
        return parse_url((string) $url, (int) $component);
    }
}

if (!function_exists('plugin_basename')) {
    function plugin_basename($file)
    {
        return basename(dirname((string) $file)) . '/' . basename((string) $file);
    }
}

if (!class_exists('WP_Post')) {
    /** Упрощённая запись WordPress: только поля, которые читает модуль. */
    final class WP_Post
    {
        public int $ID = 0;
        public string $post_type = 'post';
        public string $post_status = 'publish';
        public string $post_name = '';
        public string $post_title = '';
        public int $post_parent = 0;

        public function __construct(array $fields = [])
        {
            foreach ($fields as $k => $v) {
                $this->{$k} = $v;
            }
        }
    }
}

if (!function_exists('get_permalink')) {
    /** В тестах: $GLOBALS['trl_test_wp']['permalinks'][ID] или null. */
    function get_permalink($post = 0, $leavename = false)
    {
        $id = $post instanceof WP_Post ? $post->ID : (int) $post;
        return $GLOBALS['trl_test_wp']['permalinks'][$id] ?? false;
    }
}

if (!function_exists('wp_remote_request')) {
    /**
     * В тестах: запоминает запрос в $GLOBALS['trl_test_wp']['http'][] и отвечает кодом из
     * $GLOBALS['trl_test_wp']['http_status'] (по умолчанию 200).
     */
    function wp_remote_request($url, $args = [])
    {
        $GLOBALS['trl_test_wp']['http'][] = ['url' => (string) $url, 'args' => (array) $args];
        return ['response' => ['code' => (int) ($GLOBALS['trl_test_wp']['http_status'] ?? 200), 'message' => ''], 'body' => '', 'headers' => []];
    }
}

if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response)
    {
        return is_array($response) ? (int) ($response['response']['code'] ?? 0) : '';
    }
}
