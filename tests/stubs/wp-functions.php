<?php
/**
 * Заглушки функций WordPress для юнит-тестов (без WordPress и без базы).
 *
 * - Каждая функция объявляется, только если её ещё нет (`function_exists`).
 * - Поведение — упрощённая копия WordPress 7.x: то, на что опирается код плагина
 *   (экранирование, очистка, опции, кэш, хуки). Где упрощено — сказано в комментарии.
 * - Состояние (опции, транзиенты, кэш объектов, хуки, права) — в памяти,
 *   в $GLOBALS['trl_test_wp']; сброс между тестами — trl_tests_reset_wp_state().
 * - Новые заглушки: общие — сюда, по разделам; специфичные для модуля — отдельным
 *   файлом tests/stubs/<модуль>.php (bootstrap подключает все *.php из этой папки).
 */

declare(strict_types=1);

// ---------------------------------------------------------------- константы

foreach ([
    'MINUTE_IN_SECONDS' => 60,
    'HOUR_IN_SECONDS'   => 3600,
    'DAY_IN_SECONDS'    => 86400,
    'WEEK_IN_SECONDS'   => 604800,
    'MONTH_IN_SECONDS'  => 2592000,
    'YEAR_IN_SECONDS'   => 31536000,
    'OBJECT'            => 'OBJECT',
    'OBJECT_K'          => 'OBJECT_K',
    'ARRAY_A'           => 'ARRAY_A',
    'ARRAY_N'           => 'ARRAY_N',
] as $trl_name => $trl_value) {
    defined($trl_name) || define($trl_name, $trl_value);
}
unset($trl_name, $trl_value);

// ---------------------------------------------------------------- состояние в памяти

if (!function_exists('trl_tests_reset_wp_state')) {
    /** Сброс опций, транзиентов, кэша объектов, хуков, текущего пользователя и прав. */
    function trl_tests_reset_wp_state(): void
    {
        $GLOBALS['trl_test_wp'] = [
            'options'    => [
                'home'         => 'http://example.test',
                'siteurl'      => 'http://example.test',
                'blogname'     => 'Example Travel Test',
                'blog_charset' => 'UTF-8',
                'timezone_string' => 'UTC',
            ],
            'transients' => [],   // ключ => [значение, истекает (0 — никогда)]
            'cache'      => [],   // группа => [ключ => значение]
            'filters'    => [],   // хук => [приоритет => [id => [callback, accepted_args]]]
            'actions'    => [],   // хук => сколько раз вызван
            'user_id'    => 0,
            'caps'       => [],   // право => bool
        ];
    }
}
if (!isset($GLOBALS['trl_test_wp'])) {
    trl_tests_reset_wp_state();
}

// ---------------------------------------------------------------- экранирование

if (!function_exists('wp_check_invalid_utf8')) {
    function wp_check_invalid_utf8($text, $strip = false)
    {
        $text = (string) $text;
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        return $strip ? mb_convert_encoding($text, 'UTF-8', 'UTF-8') : '';
    }
}

if (!function_exists('esc_html')) {
    /** Как в WordPress: & < > " ' → сущности, без двойного кодирования; невалидный UTF-8 → ''. */
    function esc_html($text)
    {
        return htmlspecialchars(wp_check_invalid_utf8($text), ENT_QUOTES | ENT_HTML401, 'UTF-8', false);
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr($text)
    {
        return esc_html($text);
    }
}

if (!function_exists('esc_textarea')) {
    function esc_textarea($text)
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }
}

if (!function_exists('wp_allowed_protocols')) {
    function wp_allowed_protocols()
    {
        return ['http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed',
            'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn'];
    }
}

if (!function_exists('wp_kses_bad_protocol')) {
    /** Упрощённо: убирает недопустимую схему (`javascript:` и т. п.) в начале строки, повторно. */
    function wp_kses_bad_protocol($content, $allowed_protocols)
    {
        $content = (string) $content;
        for ($i = 0; $i < 6; $i++) {
            $probe = preg_replace('/[\x00-\x20]+/', '', html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!preg_match('/^([a-z][a-z0-9+.\-]*):/i', (string) $probe, $m)) {
                break;
            }
            if (in_array(strtolower($m[1]), array_map('strtolower', (array) $allowed_protocols), true)) {
                break;
            }
            $content = (string) substr((string) $probe, strlen($m[0]));
        }
        return $content;
    }
}

if (!function_exists('esc_url')) {
    /**
     * Упрощённая копия WordPress: пробелы → %20, чистка символов, `http://` для адреса без схемы,
     * пустая строка для недопустимой схемы; в контексте display & → &#038;, ' → &#039;.
     */
    function esc_url($url, $protocols = null, $_context = 'display')
    {
        $url = trim((string) $url);
        if ($url === '') {
            return '';
        }
        $url = str_replace(' ', '%20', $url);
        $url = (string) preg_replace('|[^a-z0-9\-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', $url);
        if ($url === '') {
            return '';
        }
        if (!str_contains($url, ':') && !in_array($url[0], ['/', '#', '?'], true)
            && !preg_match('/^[a-z0-9\-]+?\.php/i', $url)) {
            $url = 'http://' . $url;
        }
        if ($url[0] !== '/' && $url[0] !== '#' && $url[0] !== '?') {
            $protocols ??= wp_allowed_protocols();
            if (wp_kses_bad_protocol($url, $protocols) !== $url) {
                return '';
            }
        }
        if ($_context === 'display') {
            $url = (string) preg_replace('/&(?!#?[a-z0-9]+;)/i', '&#038;', $url);
            $url = str_replace(['&amp;', "'"], ['&#038;', '&#039;'], $url);
        }
        return $url;
    }
}

if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url, $protocols = null)
    {
        return esc_url($url, $protocols, 'db');
    }
}

if (!function_exists('sanitize_url')) {
    function sanitize_url($url, $protocols = null)
    {
        return esc_url($url, $protocols, 'db');
    }
}

if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value, $flags = 0, $depth = 512)
    {
        return json_encode($value, (int) $flags, (int) $depth);
    }
}

// ---------------------------------------------------------------- перевод (возвращает исходный текст)

if (!function_exists('__')) {
    function __($text, $domain = 'default')
    {
        return (string) $text;
    }
}
if (!function_exists('_e')) {
    function _e($text, $domain = 'default'): void
    {
        echo (string) $text;
    }
}
if (!function_exists('_x')) {
    function _x($text, $context, $domain = 'default')
    {
        return (string) $text;
    }
}
if (!function_exists('_n')) {
    function _n($single, $plural, $number, $domain = 'default')
    {
        return (int) $number === 1 ? (string) $single : (string) $plural;
    }
}
if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = 'default')
    {
        return esc_html($text);
    }
}
if (!function_exists('esc_attr__')) {
    function esc_attr__($text, $domain = 'default')
    {
        return esc_attr($text);
    }
}
if (!function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default'): void
    {
        echo esc_html($text);
    }
}
if (!function_exists('esc_attr_e')) {
    function esc_attr_e($text, $domain = 'default'): void
    {
        echo esc_attr($text);
    }
}

// ---------------------------------------------------------------- очистка

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags($text, $remove_breaks = false)
    {
        $text = (string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text);
        $text = strip_tags($text);
        if ($remove_breaks) {
            $text = (string) preg_replace('/[\r\n\t ]+/', ' ', $text);
        }
        return trim($text);
    }
}

if (!function_exists('_trl_tests_sanitize_text')) {
    /** Как _sanitize_text_fields() WordPress: теги, переводы строк (по выбору), %XX, крайние пробелы. */
    function _trl_tests_sanitize_text($str, bool $keep_newlines)
    {
        if (is_object($str) || is_array($str)) {
            return '';
        }
        $filtered = wp_check_invalid_utf8((string) $str);
        if (str_contains($filtered, '<')) {
            // wp_pre_kses_less_than(): «<» без закрывающей «>» — текст, а не тег.
            $filtered = (string) preg_replace_callback('%<[^>]*?((?=<)|>|$)%',
                static fn (array $m): string => str_contains($m[0], '>') ? $m[0] : esc_html($m[0]), $filtered);
            $filtered = wp_strip_all_tags($filtered, false);
            $filtered = str_replace("<\n", "&lt;\n", $filtered);
        }
        if (!$keep_newlines) {
            $filtered = (string) preg_replace('/[\r\n\t ]+/', ' ', $filtered);
        }
        $filtered = trim($filtered);
        $found = false;
        while (preg_match('/%[a-f0-9]{2}/i', $filtered, $match)) {
            $filtered = str_replace($match[0], '', $filtered);
            $found = true;
        }
        if ($found) {
            $filtered = trim((string) preg_replace('/ +/', ' ', $filtered));
        }
        return $filtered;
    }
}

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str)
    {
        return _trl_tests_sanitize_text($str, false);
    }
}

if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field($str)
    {
        return _trl_tests_sanitize_text($str, true);
    }
}

if (!function_exists('sanitize_key')) {
    function sanitize_key($key)
    {
        return is_scalar($key) ? (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)) : '';
    }
}

if (!function_exists('absint')) {
    function absint($maybeint)
    {
        return abs((int) $maybeint);
    }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
    }
}

if (!function_exists('wp_slash')) {
    function wp_slash($value)
    {
        return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
    }
}

// ---------------------------------------------------------------- kses (упрощённо)

if (!function_exists('wp_kses_allowed_html')) {
    /**
     * Упрощённо: 'post' — частые теги текста с глобальными атрибутами (class, id, title, lang, dir, role,
     * aria-*, data-*), 'strip' и прочие строки — ничего; массив возвращается как есть.
     */
    function wp_kses_allowed_html($context = '')
    {
        if (is_array($context)) {
            return $context;
        }
        if ($context !== 'post') {
            return [];
        }
        $global = ['class' => true, 'id' => true, 'title' => true, 'lang' => true, 'dir' => true, 'role' => true,
            'aria-*' => true, 'data-*' => true];
        $tags = [
            'a'          => ['href' => true, 'target' => true, 'rel' => true, 'hreflang' => true, 'download' => true],
            'img'        => ['src' => true, 'alt' => true, 'width' => true, 'height' => true, 'loading' => true,
                'decoding' => true, 'srcset' => true, 'sizes' => true],
            'blockquote' => ['cite' => true],
            'q'          => ['cite' => true],
            'time'       => ['datetime' => true],
            'ol'         => ['start' => true, 'reversed' => true, 'type' => true],
            'td'         => ['colspan' => true, 'rowspan' => true],
            'th'         => ['colspan' => true, 'rowspan' => true, 'scope' => true],
        ];
        foreach (['p', 'br', 'hr', 'b', 'strong', 'i', 'em', 'u', 's', 'del', 'ins', 'mark', 'small', 'sub', 'sup',
            'span', 'div', 'ul', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'abbr',
            'cite', 'figure', 'figcaption', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'caption'] as $tag) {
            $tags[$tag] = [];
        }
        foreach ($tags as $tag => $attrs) {
            $tags[$tag] = $attrs + $global;
        }
        return $tags;
    }
}

if (!function_exists('wp_kses')) {
    /**
     * Упрощённо: комментарии удаляются; недопустимый тег удаляется, его текст остаётся (как в WordPress);
     * у допустимого остаются только разрешённые атрибуты (`aria-*`, `data-*` — шаблоном), значения
     * в двойных кавычках и экранированы; у href/src/cite/action/formaction/poster/srcset — проверка схемы;
     * «<» и «>» вне тегов → сущности. Нормализация сущностей и вложенности не выполняется.
     */
    function wp_kses($content, $allowed_html, $allowed_protocols = [])
    {
        $content = wp_check_invalid_utf8((string) $content);
        $allowed = wp_kses_allowed_html($allowed_html);
        $protocols = $allowed_protocols ?: wp_allowed_protocols();
        $allowed = array_change_key_case($allowed, CASE_LOWER);
        $content = (string) preg_replace('/<!--.*?(-->|$)/s', '', $content);

        return (string) preg_replace_callback('%<[^>]*(>|$)|>%', static function (array $m) use ($allowed, $protocols): string {
            $tag = $m[0];
            if ($tag === '>') {
                return '&gt;';
            }
            if (!preg_match('%^<(/?)([a-z][a-z0-9\-]*)(\s[^>]*?)?(/?)\s*>?$%is', $tag, $t)) {
                return esc_html($tag); // не тег («a < b», «<3», «<!doctype>») — текст
            }
            $closing = $t[1];
            $name = $t[2];
            $attr_str = $t[3] ?? '';
            $self = $t[4] ?? '';
            $name = strtolower($name);
            if (!isset($allowed[$name]) || $allowed[$name] === false) {
                return '';
            }
            if ($closing === '/') {
                return '</' . $name . '>';
            }
            $rules = is_array($allowed[$name]) ? array_change_key_case($allowed[$name], CASE_LOWER) : [];
            $out = '';
            preg_match_all('/([a-z_:][a-z0-9_:.\-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/i', $attr_str, $attrs, PREG_SET_ORDER);
            foreach ($attrs as $a) {
                $an = strtolower($a[1]);
                $ok = !empty($rules[$an])
                    || (str_starts_with($an, 'aria-') && !empty($rules['aria-*']))
                    || (str_starts_with($an, 'data-') && !empty($rules['data-*']));
                if (!$ok) {
                    continue;
                }
                $has_value = isset($a[2]) || isset($a[3]) || isset($a[4]);
                $value = ($a[2] ?? '') . ($a[3] ?? '') . ($a[4] ?? '');
                if (in_array($an, ['href', 'src', 'cite', 'action', 'formaction', 'poster', 'srcset', 'background'], true)) {
                    $value = wp_kses_bad_protocol($value, $protocols);
                }
                $out .= $has_value ? ' ' . $an . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_HTML401, 'UTF-8', false) . '"' : ' ' . $an;
            }
            return '<' . $name . $out . ($self === '/' ? ' /' : '') . '>';
        }, $content);
    }
}

if (!function_exists('wp_kses_post')) {
    function wp_kses_post($data)
    {
        return wp_kses($data, 'post');
    }
}

// ---------------------------------------------------------------- опции и транзиенты (в памяти)

if (!function_exists('get_option')) {
    function get_option($option, $default_value = false)
    {
        $o = &$GLOBALS['trl_test_wp']['options'];
        return array_key_exists((string) $option, $o) ? $o[(string) $option] : $default_value;
    }
}

if (!function_exists('update_option')) {
    /** Как в WordPress: false, если значение не изменилось. */
    function update_option($option, $value, $autoload = null)
    {
        $o = &$GLOBALS['trl_test_wp']['options'];
        $option = (string) $option;
        if (array_key_exists($option, $o) && ($o[$option] === $value || serialize($o[$option]) === serialize($value))) {
            return false;
        }
        $o[$option] = $value;
        return true;
    }
}

if (!function_exists('add_option')) {
    function add_option($option, $value = '', $deprecated = '', $autoload = null)
    {
        $o = &$GLOBALS['trl_test_wp']['options'];
        if (array_key_exists((string) $option, $o)) {
            return false;
        }
        $o[(string) $option] = $value;
        return true;
    }
}

if (!function_exists('delete_option')) {
    function delete_option($option)
    {
        $o = &$GLOBALS['trl_test_wp']['options'];
        if (!array_key_exists((string) $option, $o)) {
            return false;
        }
        unset($o[(string) $option]);
        return true;
    }
}

if (!function_exists('set_transient')) {
    function set_transient($transient, $value, $expiration = 0)
    {
        $GLOBALS['trl_test_wp']['transients'][(string) $transient] = [$value, $expiration > 0 ? time() + (int) $expiration : 0];
        return true;
    }
}

if (!function_exists('get_transient')) {
    function get_transient($transient)
    {
        $t = $GLOBALS['trl_test_wp']['transients'][(string) $transient] ?? null;
        if ($t === null || ($t[1] !== 0 && $t[1] < time())) {
            return false;
        }
        return $t[0];
    }
}

if (!function_exists('delete_transient')) {
    function delete_transient($transient)
    {
        $exists = isset($GLOBALS['trl_test_wp']['transients'][(string) $transient]);
        unset($GLOBALS['trl_test_wp']['transients'][(string) $transient]);
        return $exists;
    }
}

// ---------------------------------------------------------------- кэш объектов (в памяти, без срока жизни)

if (!function_exists('wp_cache_get')) {
    function wp_cache_get($key, $group = '', $force = false, &$found = null)
    {
        $g = $GLOBALS['trl_test_wp']['cache'][$group ?: 'default'] ?? [];
        $found = array_key_exists((string) $key, $g);
        if (!$found) {
            return false;
        }
        return is_object($g[(string) $key]) ? clone $g[(string) $key] : $g[(string) $key];
    }
}

if (!function_exists('wp_cache_set')) {
    function wp_cache_set($key, $data, $group = '', $expire = 0)
    {
        $GLOBALS['trl_test_wp']['cache'][$group ?: 'default'][(string) $key] = is_object($data) ? clone $data : $data;
        return true;
    }
}

if (!function_exists('wp_cache_add')) {
    function wp_cache_add($key, $data, $group = '', $expire = 0)
    {
        if (array_key_exists((string) $key, $GLOBALS['trl_test_wp']['cache'][$group ?: 'default'] ?? [])) {
            return false;
        }
        return wp_cache_set($key, $data, $group, $expire);
    }
}

if (!function_exists('wp_cache_delete')) {
    function wp_cache_delete($key, $group = '')
    {
        $exists = array_key_exists((string) $key, $GLOBALS['trl_test_wp']['cache'][$group ?: 'default'] ?? []);
        unset($GLOBALS['trl_test_wp']['cache'][$group ?: 'default'][(string) $key]);
        return $exists;
    }
}

if (!function_exists('wp_cache_flush')) {
    function wp_cache_flush()
    {
        $GLOBALS['trl_test_wp']['cache'] = [];
        return true;
    }
}

// ---------------------------------------------------------------- хуки

if (!function_exists('_trl_tests_callback_id')) {
    function _trl_tests_callback_id($callback): string
    {
        if (is_string($callback)) {
            return $callback;
        }
        if (is_object($callback)) {
            return 'o' . spl_object_id($callback);
        }
        if (is_array($callback) && isset($callback[0], $callback[1])) {
            return (is_object($callback[0]) ? 'o' . spl_object_id($callback[0]) : (string) $callback[0]) . '::' . $callback[1];
        }
        return serialize($callback);
    }
}

if (!function_exists('add_filter')) {
    function add_filter($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        $GLOBALS['trl_test_wp']['filters'][$hook_name][(int) $priority][_trl_tests_callback_id($callback)] = [$callback, (int) $accepted_args];
        return true;
    }
}

if (!function_exists('add_action')) {
    function add_action($hook_name, $callback, $priority = 10, $accepted_args = 1)
    {
        return add_filter($hook_name, $callback, $priority, $accepted_args);
    }
}

if (!function_exists('remove_filter')) {
    function remove_filter($hook_name, $callback, $priority = 10)
    {
        $id = _trl_tests_callback_id($callback);
        $exists = isset($GLOBALS['trl_test_wp']['filters'][$hook_name][(int) $priority][$id]);
        unset($GLOBALS['trl_test_wp']['filters'][$hook_name][(int) $priority][$id]);
        return $exists;
    }
}

if (!function_exists('remove_action')) {
    function remove_action($hook_name, $callback, $priority = 10)
    {
        return remove_filter($hook_name, $callback, $priority);
    }
}

if (!function_exists('has_filter')) {
    /** Без callback — есть ли обработчики; с callback — его приоритет или false. */
    function has_filter($hook_name, $callback = false)
    {
        $byPriority = $GLOBALS['trl_test_wp']['filters'][$hook_name] ?? [];
        if ($callback === false) {
            foreach ($byPriority as $callbacks) {
                if ($callbacks) {
                    return true;
                }
            }
            return false;
        }
        $id = _trl_tests_callback_id($callback);
        foreach ($byPriority as $priority => $callbacks) {
            if (isset($callbacks[$id])) {
                return $priority;
            }
        }
        return false;
    }
}

if (!function_exists('has_action')) {
    function has_action($hook_name, $callback = false)
    {
        return has_filter($hook_name, $callback);
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters($hook_name, $value, ...$args)
    {
        $byPriority = $GLOBALS['trl_test_wp']['filters'][$hook_name] ?? [];
        ksort($byPriority);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as [$callback, $accepted]) {
                $value = $callback(...array_slice([$value, ...$args], 0, $accepted));
            }
        }
        return $value;
    }
}

if (!function_exists('do_action')) {
    function do_action($hook_name, ...$args): void
    {
        $GLOBALS['trl_test_wp']['actions'][$hook_name] = ($GLOBALS['trl_test_wp']['actions'][$hook_name] ?? 0) + 1;
        $byPriority = $GLOBALS['trl_test_wp']['filters'][$hook_name] ?? [];
        ksort($byPriority);
        foreach ($byPriority as $callbacks) {
            foreach ($callbacks as [$callback, $accepted]) {
                $callback(...array_slice($args, 0, $accepted));
            }
        }
    }
}

if (!function_exists('did_action')) {
    function did_action($hook_name)
    {
        return $GLOBALS['trl_test_wp']['actions'][$hook_name] ?? 0;
    }
}

// ---------------------------------------------------------------- ошибки

if (!class_exists('WP_Error')) {
    /** Минимальный WP_Error: коды, сообщения, данные. */
    class WP_Error
    {
        public array $errors = [];
        public array $error_data = [];

        public function __construct($code = '', $message = '', $data = '')
        {
            if ($code !== '' && $code !== null) {
                $this->add($code, $message, $data);
            }
        }

        public function add($code, $message, $data = ''): void
        {
            $this->errors[$code][] = $message;
            if ($data !== '' && $data !== null) {
                $this->error_data[$code] = $data;
            }
        }

        public function get_error_codes(): array
        {
            return array_keys($this->errors);
        }

        public function get_error_code()
        {
            return $this->get_error_codes()[0] ?? '';
        }

        public function get_error_messages($code = ''): array
        {
            if ($code === '') {
                return array_merge(...array_values($this->errors ?: [[]]));
            }
            return $this->errors[$code] ?? [];
        }

        public function get_error_message($code = ''): string
        {
            $code = $code === '' ? $this->get_error_code() : $code;
            return (string) ($this->errors[$code][0] ?? '');
        }

        public function get_error_data($code = '')
        {
            $code = $code === '' ? $this->get_error_code() : $code;
            return $this->error_data[$code] ?? null;
        }

        public function has_errors(): bool
        {
            return $this->errors !== [];
        }
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}

// ---------------------------------------------------------------- разное

if (!function_exists('wp_parse_args')) {
    function wp_parse_args($args, $defaults = [])
    {
        if (is_object($args)) {
            $parsed = get_object_vars($args);
        } elseif (is_array($args)) {
            $parsed = $args;
        } else {
            parse_str((string) $args, $parsed);
        }
        return is_array($defaults) && $defaults ? array_merge($defaults, $parsed) : $parsed;
    }
}

if (!function_exists('trailingslashit')) {
    function trailingslashit($value)
    {
        return untrailingslashit($value) . '/';
    }
}

if (!function_exists('untrailingslashit')) {
    function untrailingslashit($value)
    {
        return rtrim((string) $value, '/\\');
    }
}

if (!function_exists('home_url')) {
    /** Как в WordPress: опция home + путь; home_url() — без «/» на конце. */
    function home_url($path = '', $scheme = null)
    {
        $url = (string) get_option('home');
        return $path !== '' && is_string($path) ? $url . '/' . ltrim($path, '/') : $url;
    }
}

if (!function_exists('site_url')) {
    function site_url($path = '', $scheme = null)
    {
        $url = (string) get_option('siteurl');
        return $path !== '' && is_string($path) ? $url . '/' . ltrim($path, '/') : $url;
    }
}

if (!function_exists('current_time')) {
    /** Время сайта — UTC (опция timezone_string в тестах не учитывается). */
    function current_time($type, $gmt = 0)
    {
        return match ($type) {
            'mysql'            => gmdate('Y-m-d H:i:s'),
            'timestamp', 'U'   => time(),
            default            => gmdate((string) $type),
        };
    }
}

if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4()
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}

if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return (int) $GLOBALS['trl_test_wp']['user_id'];
    }
}

if (!function_exists('is_user_logged_in')) {
    function is_user_logged_in()
    {
        return get_current_user_id() > 0;
    }
}

if (!function_exists('current_user_can')) {
    /** Права задаются в тесте: $GLOBALS['trl_test_wp']['caps']['trl_manage'] = true. */
    function current_user_can($capability, ...$args)
    {
        return !empty($GLOBALS['trl_test_wp']['caps'][$capability]);
    }
}

if (!function_exists('is_admin')) {
    function is_admin()
    {
        return false;
    }
}
