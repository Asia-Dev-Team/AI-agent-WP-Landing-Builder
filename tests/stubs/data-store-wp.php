<?php
/**
 * Заглушки записей WordPress для тестов модуля data (хранилище лендингов): WP_Post, get_post,
 * wp_insert_post, wp_update_post, wp_delete_post. Записи — в $GLOBALS['trl_test_wp']['posts']
 * (id => поля), следующий ID — 'posts_next' (с 100). 'posts_fail' = true — wp_insert_post не удаётся.
 * Данные приходят «со слешами», как в WordPress (wp_unslash при сохранении).
 */

declare(strict_types=1);

if (!class_exists('WP_Post')) {
    /**
     * Упрощённая запись WordPress. Совместима с заглушкой tests/stubs/routing-wp.php (те же поля и значения
     * по умолчанию; объявляется та, что загружена первой): любые поля из конструктора.
     */
    #[\AllowDynamicProperties]
    final class WP_Post
    {
        public int $ID = 0;
        public string $post_type = 'post';
        public string $post_status = 'publish';
        public string $post_name = '';
        public string $post_title = '';
        public int $post_parent = 0;
        public int $post_author = 0;

        public function __construct($post = [])
        {
            foreach ((array) $post as $k => $v) {
                $this->{$k} = $v;
            }
        }
    }
}

if (!function_exists('get_post')) {
    function get_post($post = null, $output = OBJECT, $filter = 'raw')
    {
        $id = $post instanceof WP_Post ? $post->ID : (int) $post;
        $data = $GLOBALS['trl_test_wp']['posts'][$id] ?? null;
        return $data === null ? null : new WP_Post($data);
    }
}

if (!function_exists('wp_insert_post')) {
    function wp_insert_post($postarr, $wp_error = false, $fire_after_hooks = true)
    {
        if (!empty($GLOBALS['trl_test_wp']['posts_fail'])) {
            return $wp_error ? new WP_Error('db_insert_error', 'Could not insert post into the database.') : 0;
        }
        $data = wp_unslash((array) $postarr);
        $id = (int) ($GLOBALS['trl_test_wp']['posts_next'] ?? 100);
        $GLOBALS['trl_test_wp']['posts_next'] = $id + 1;
        $GLOBALS['trl_test_wp']['posts'][$id] = [
            'ID' => $id,
            'post_type' => (string) ($data['post_type'] ?? 'post'),
            'post_title' => (string) ($data['post_title'] ?? ''),
            'post_status' => (string) ($data['post_status'] ?? 'draft'),
            'post_name' => (string) ($data['post_name'] ?? ''),
            'post_author' => get_current_user_id(),
        ];
        return $id;
    }
}

if (!function_exists('wp_update_post')) {
    function wp_update_post($postarr = [], $wp_error = false, $fire_after_hooks = true)
    {
        $data = wp_unslash((array) $postarr);
        $id = (int) ($data['ID'] ?? 0);
        if (!isset($GLOBALS['trl_test_wp']['posts'][$id])) {
            return $wp_error ? new WP_Error('invalid_post', 'Invalid post ID.') : 0;
        }
        unset($data['ID']);
        $GLOBALS['trl_test_wp']['posts'][$id] = array_merge($GLOBALS['trl_test_wp']['posts'][$id], array_map('strval', $data));
        return $id;
    }
}

if (!function_exists('wp_delete_post')) {
    function wp_delete_post($postid = 0, $force_delete = false)
    {
        $id = (int) $postid;
        $data = $GLOBALS['trl_test_wp']['posts'][$id] ?? null;
        if ($data === null) {
            return null;
        }
        unset($GLOBALS['trl_test_wp']['posts'][$id]);
        return new WP_Post($data);
    }
}
