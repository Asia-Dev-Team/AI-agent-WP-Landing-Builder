<?php
/**
 * Заглушки WordPress для тестов ядра ai-agent-wp-landing-builder (tests/unit/Core/Framework, tests/unit/Api):
 * константы плагина, REST API (WP_REST_Request, WP_REST_Response, rest_* функции, сервер),
 * пользователи и роли (WP_User, WP_Role, wp_get_current_user, get_role, wp_roles), cron.
 *
 * - Всё объявляется, только если ещё не объявлено (другие заглушки могут дать своё).
 * - Состояние — в $GLOBALS['trl_test_wp'] (сбрасывается trl_tests_reset_wp_state()):
 *     'rest_routes' — вызовы register_rest_route(), 'users' — id => WP_User,
 *     'roles' — имя => WP_Role, 'cron' — [hook, timestamp, args], 'server_routes' — вызовы
 *     WP_REST_Server::register_route(), 'uploads' — ['basedir', 'baseurl'] для wp_upload_dir() (нет — ошибка).
 * - Поведение — упрощённая копия WordPress 7.x; где упрощено — сказано в комментарии.
 */

declare(strict_types=1);

// ---------------------------------------------------------------- константы плагина (как в ai-agent-wp-landing-builder.php)

foreach ([
    'TRL_VERSION'        => '0.1.0',
    'TRL_API_VERSION'    => '1',
    'TRL_FORMAT_VERSION' => 1,
    'TRL_DB_VERSION'     => 1,
    'TRL_FILE'           => TRL_TESTS_PLUGIN_DIR . '/ai-agent-wp-landing-builder.php',
    'TRL_DIR'            => TRL_TESTS_PLUGIN_DIR . '/',
    'TRL_URL'            => 'http://example.test/wp-content/plugins/ai-agent-wp-landing-builder/',
] as $trl_name => $trl_value) {
    defined($trl_name) || define($trl_name, $trl_value);
}
unset($trl_name, $trl_value);

// ---------------------------------------------------------------- REST: ответ

if (!class_exists('WP_HTTP_Response')) {
    class WP_HTTP_Response
    {
        public $data;
        public $headers;
        public $status;

        public function __construct($data = null, $status = 200, $headers = [])
        {
            $this->set_data($data);
            $this->set_status($status);
            $this->set_headers($headers);
        }

        public function get_headers()
        {
            return $this->headers;
        }

        public function set_headers($headers): void
        {
            $this->headers = (array) $headers;
        }

        /** Как в WordPress: без канонизации имени; $replace = false дописывает через «, ». */
        public function header($key, $value, $replace = true): void
        {
            if ($replace || !isset($this->headers[$key])) {
                $this->headers[$key] = $value;
            } else {
                $this->headers[$key] .= ', ' . $value;
            }
        }

        public function get_status()
        {
            return $this->status;
        }

        public function set_status($code): void
        {
            $this->status = (int) $code;
        }

        public function get_data()
        {
            return $this->data;
        }

        public function set_data($data): void
        {
            $this->data = $data;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    /** Без ссылок (_links) и встраивания; is_error()/as_error() — как в WordPress. */
    class WP_REST_Response extends WP_HTTP_Response
    {
        protected $links = [];
        protected $matched_route = '';
        protected $matched_handler = null;

        public function get_links()
        {
            return $this->links;
        }

        public function add_link($rel, $href, $attributes = []): void
        {
            $this->links[$rel][] = ['href' => $href, 'attributes' => $attributes];
        }

        public function get_matched_route()
        {
            return $this->matched_route;
        }

        public function set_matched_route($route): void
        {
            $this->matched_route = $route;
        }

        public function is_error()
        {
            return $this->get_status() >= 400;
        }

        public function as_error()
        {
            if (!$this->is_error()) {
                return null;
            }
            $data = $this->get_data();
            $error = new WP_Error();
            if (is_array($data) && isset($data['code'], $data['message'])) {
                $error->add($data['code'], $data['message'], $data['data'] ?? '');
            } else {
                $error->add((string) $this->get_status(), '', ['status' => $this->get_status()]);
            }
            return $error;
        }
    }
}

// ---------------------------------------------------------------- REST: запрос

if (!class_exists('WP_REST_Request')) {
    /**
     * Как WP_REST_Request WordPress 7: заголовки канонизируются (нижний регистр, «-» → «_»),
     * get_param() ищет по порядку JSON-тело (при JSON Content-Type) → POST (тело форм) → GET → URL → defaults.
     * Упрощено: тело форм не разбирается из сырого тела (только set_body_params()).
     */
    class WP_REST_Request implements ArrayAccess
    {
        protected $method = '';
        protected $params = ['URL' => [], 'GET' => [], 'POST' => [], 'FILES' => [], 'JSON' => null, 'defaults' => []];
        protected $headers = [];
        protected $body = null;
        protected $route;
        protected $attributes = [];
        protected $parsed_json = false;

        public function __construct($method = '', $route = '', $attributes = [])
        {
            $this->set_method($method);
            $this->set_route($route);
            $this->set_attributes($attributes);
        }

        public function get_method()
        {
            return $this->method;
        }

        public function set_method($method): void
        {
            $this->method = strtoupper((string) $method);
        }

        public static function canonicalize_header_name($key)
        {
            return str_replace('-', '_', strtolower((string) $key));
        }

        public function get_headers()
        {
            return $this->headers;
        }

        public function get_header($key)
        {
            $key = static::canonicalize_header_name($key);
            return isset($this->headers[$key]) ? implode(',', $this->headers[$key]) : null;
        }

        public function get_header_as_array($key)
        {
            return $this->headers[static::canonicalize_header_name($key)] ?? null;
        }

        public function set_header($key, $value): void
        {
            $this->headers[static::canonicalize_header_name($key)] = (array) $value;
        }

        public function add_header($key, $value): void
        {
            $key = static::canonicalize_header_name($key);
            $this->headers[$key] = array_merge($this->headers[$key] ?? [], (array) $value);
        }

        public function remove_header($key): void
        {
            unset($this->headers[static::canonicalize_header_name($key)]);
        }

        public function set_headers($headers, $override = true): void
        {
            if ($override) {
                $this->headers = [];
            }
            foreach ($headers as $key => $value) {
                $this->set_header($key, $value);
            }
        }

        public function get_content_type()
        {
            $value = $this->get_header('Content-Type');
            if ($value === null || $value === '') {
                return null;
            }
            $parameters = '';
            if (str_contains($value, ';')) {
                [$value, $parameters] = explode(';', $value, 2);
            }
            $value = strtolower(trim($value));
            if (!str_contains($value, '/')) {
                return null;
            }
            [$type, $subtype] = explode('/', $value, 2);
            return ['value' => $value, 'type' => $type, 'subtype' => $subtype, 'parameters' => trim($parameters)];
        }

        /** Как wp_is_json_media_type(): application/json и application/*+json. */
        public function is_json_content_type()
        {
            $ct = $this->get_content_type();
            return $ct !== null
                && preg_match('/(^|\s|,)application\/([\w!#\$&-\^\.\+]+\+)?json(\+oembed)?($|\s|;|,)/i', $ct['value']) === 1;
        }

        protected function get_parameter_order()
        {
            $order = [];
            if ($this->is_json_content_type()) {
                $order[] = 'JSON';
            }
            $this->parse_json_params();
            if (in_array($this->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $order[] = 'POST';
            }
            $order[] = 'GET';
            $order[] = 'URL';
            $order[] = 'defaults';
            return $order;
        }

        public function get_param($key)
        {
            foreach ($this->get_parameter_order() as $type) {
                if (is_array($this->params[$type]) && array_key_exists($key, $this->params[$type])) {
                    return $this->params[$type][$key];
                }
            }
            return null;
        }

        public function has_param($key)
        {
            foreach ($this->get_parameter_order() as $type) {
                if (is_array($this->params[$type]) && array_key_exists($key, $this->params[$type])) {
                    return true;
                }
            }
            return false;
        }

        public function set_param($key, $value): void
        {
            $order = $this->get_parameter_order();
            $this->params[$order[0]][$key] = $value;
        }

        public function get_params()
        {
            $params = [];
            foreach (array_reverse($this->get_parameter_order()) as $type) {
                foreach ((array) $this->params[$type] as $k => $v) {
                    $params[$k] = $v;
                }
            }
            return $params;
        }

        public function get_url_params()
        {
            return $this->params['URL'];
        }

        public function set_url_params($params): void
        {
            $this->params['URL'] = $params;
        }

        public function get_query_params()
        {
            return $this->params['GET'];
        }

        public function set_query_params($params): void
        {
            $this->params['GET'] = $params;
        }

        public function get_body_params()
        {
            return $this->params['POST'];
        }

        public function set_body_params($params): void
        {
            $this->params['POST'] = $params;
        }

        public function get_default_params()
        {
            return $this->params['defaults'];
        }

        public function get_file_params()
        {
            return $this->params['FILES'];
        }

        public function set_file_params($params): void
        {
            $this->params['FILES'] = $params;
        }

        /**
         * Как в WordPress: сначала обязательные аргументы (attributes.args[*].required) — rest_missing_callback_param,
         * потом validate_callback каждого присланного — rest_invalid_param (data.params: имя => сообщение).
         */
        public function has_valid_params()
        {
            $args = is_array($this->attributes['args'] ?? null) ? $this->attributes['args'] : [];
            $required = [];
            foreach ($args as $key => $arg) {
                if (isset($arg['required']) && $arg['required'] === true && $this->get_param($key) === null) {
                    $required[] = $key;
                }
            }
            if ($required !== []) {
                return new WP_Error('rest_missing_callback_param', sprintf('Missing parameter(s): %s', implode(', ', $required)), ['status' => 400, 'params' => $required]);
            }
            $invalid = [];
            $details = [];
            foreach ($args as $key => $arg) {
                $param = $this->get_param($key);
                if ($param !== null && !empty($arg['validate_callback'])) {
                    $check = call_user_func($arg['validate_callback'], $param, $this, $key);
                    if ($check === false) {
                        $invalid[$key] = 'Invalid parameter.';
                    }
                    if (is_wp_error($check)) {
                        $invalid[$key] = implode(' ', $check->get_error_messages());
                        $details[$key] = rest_convert_error_to_response($check)->get_data();
                    }
                }
            }
            if ($invalid !== []) {
                return new WP_Error('rest_invalid_param', sprintf('Invalid parameter(s): %s', implode(', ', array_keys($invalid))), ['status' => 400, 'params' => $invalid, 'details' => $details]);
            }
            return true;
        }

        /**
         * Как в WordPress: sanitize_callback каждого присланного аргумента (по всем источникам); без него, но с type —
         * rest_parse_request_arg (здесь упрощённо: integer, number, boolean, string). Ошибка — rest_invalid_param.
         */
        public function sanitize_params()
        {
            $args = is_array($this->attributes['args'] ?? null) ? $this->attributes['args'] : [];
            if ($args === []) {
                return true;
            }
            $invalid = [];
            $details = [];
            foreach ($this->get_parameter_order() as $type) {
                if (empty($this->params[$type]) || !is_array($this->params[$type])) {
                    continue;
                }
                foreach ($this->params[$type] as $key => $value) {
                    if (!isset($args[$key]) || !is_array($args[$key])) {
                        continue;
                    }
                    $paramArgs = $args[$key];
                    if (!array_key_exists('sanitize_callback', $paramArgs) && !empty($paramArgs['type'])) {
                        $paramArgs['sanitize_callback'] = 'rest_parse_request_arg';
                    }
                    if (empty($paramArgs['sanitize_callback'])) {
                        continue;
                    }
                    $sanitized = call_user_func($paramArgs['sanitize_callback'], $value, $this, $key);
                    if (is_wp_error($sanitized)) {
                        $invalid[$key] = implode(' ', $sanitized->get_error_messages());
                        $details[$key] = rest_convert_error_to_response($sanitized)->get_data();
                    } else {
                        $this->params[$type][$key] = $sanitized;
                    }
                }
            }
            if ($invalid !== []) {
                return new WP_Error('rest_invalid_param', sprintf('Invalid parameter(s): %s', implode(', ', array_keys($invalid))), ['status' => 400, 'params' => $invalid, 'details' => $details]);
            }
            return true;
        }

        public function set_default_params($params): void
        {
            $this->params['defaults'] = $params;
        }

        public function get_body()
        {
            return $this->body;
        }

        public function set_body($data): void
        {
            $this->body = $data;
            $this->parsed_json = false;
            $this->params['JSON'] = null;
        }

        public function get_json_params()
        {
            $this->parse_json_params();
            return $this->params['JSON'];
        }

        /** Как в WordPress: разбирается только при JSON Content-Type; ошибка разбора — WP_Error (здесь — молча null). */
        protected function parse_json_params()
        {
            if ($this->parsed_json) {
                return true;
            }
            $this->parsed_json = true;
            if (!$this->is_json_content_type()) {
                return true;
            }
            $body = $this->get_body();
            if ($body === null || $body === '') {
                return true;
            }
            $params = json_decode((string) $body, true);
            if ($params === null && json_last_error() !== JSON_ERROR_NONE) {
                return false;
            }
            $this->params['JSON'] = $params;
            return true;
        }

        public function get_route()
        {
            return $this->route;
        }

        public function set_route($route): void
        {
            $this->route = $route;
        }

        public function get_attributes()
        {
            return $this->attributes;
        }

        public function set_attributes($attributes): void
        {
            $this->attributes = $attributes;
        }

        public function offsetExists($offset): bool
        {
            return $this->has_param($offset);
        }

        public function offsetGet($offset): mixed
        {
            return $this->get_param($offset);
        }

        public function offsetSet($offset, $value): void
        {
            $this->set_param($offset, $value);
        }

        public function offsetUnset($offset): void
        {
            foreach ($this->get_parameter_order() as $type) {
                unset($this->params[$type][$offset]);
            }
        }
    }
}

// ---------------------------------------------------------------- REST: сервер и функции

if (!class_exists('WP_REST_Server')) {
    /** Только то, что нужно ядру: response_to_data() (без _links/_embedded, если ссылок нет). */
    class WP_REST_Server
    {
        public const READABLE = 'GET';
        public const CREATABLE = 'POST';
        public const EDITABLE = 'POST, PUT, PATCH';
        public const DELETABLE = 'DELETE';
        public const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';

        public function response_to_data($response, $embed)
        {
            $data = $response->get_data();
            $links = method_exists($response, 'get_links') ? $response->get_links() : [];
            if (!empty($links) && is_array($data)) {
                $data['_links'] = $links;
            }
            return $data;
        }

        /** Записывает вызов в $GLOBALS['trl_test_wp']['server_routes']: [namespace, route, args, override]. */
        public function register_route($route_namespace, $route, $route_args, $override = false): void
        {
            $GLOBALS['trl_test_wp']['server_routes'][] = [
                'namespace' => $route_namespace,
                'route'     => $route,
                'args'      => $route_args,
                'override'  => $override,
            ];
        }
    }
}

if (!function_exists('rest_parse_request_arg')) {
    /** Упрощённо: проверка и приведение по type (integer, number, boolean, string) и enum аргумента маршрута. */
    function rest_parse_request_arg($value, $request, $param)
    {
        $arg = $request->get_attributes()['args'][$param] ?? [];
        $type = $arg['type'] ?? null;
        $bad = static fn (string $t) => new WP_Error('rest_invalid_type', "{$param} is not of type {$t}.", ['param' => $param]);
        if ($type === 'integer') {
            if (!is_numeric($value) || (string) (int) $value !== (string) $value && !is_int($value)) {
                return $bad('integer');
            }
            $value = (int) $value;
        } elseif ($type === 'number') {
            if (!is_numeric($value)) {
                return $bad('number');
            }
            $value = $value + 0;
        } elseif ($type === 'boolean') {
            $map = ['1' => true, 'true' => true, '0' => false, 'false' => false, '' => false];
            $key = is_bool($value) ? ($value ? 'true' : 'false') : strtolower((string) (is_scalar($value) ? $value : 'x'));
            if (!array_key_exists($key, $map)) {
                return $bad('boolean');
            }
            $value = $map[$key];
        } elseif ($type === 'string') {
            if (!is_string($value)) {
                return $bad('string');
            }
        }
        if (isset($arg['enum']) && is_array($arg['enum']) && !in_array($value, $arg['enum'], true)) {
            return new WP_Error('rest_not_in_enum', "{$param} is not one of " . implode(', ', $arg['enum']) . '.', ['param' => $param]);
        }
        return $value;
    }
}

// ---------------------------------------------------------------- uploads

if (!function_exists('wp_upload_dir')) {
    /**
     * Папка загрузок из $GLOBALS['trl_test_wp']['uploads'] = ['basedir' => …, 'baseurl' => …]; не задана —
     * ответ с error (как WordPress, когда папка недоступна для записи).
     */
    function wp_upload_dir($time = null, $create_dir = true, $refresh_cache = false)
    {
        $u = $GLOBALS['trl_test_wp']['uploads'] ?? null;
        if (!is_array($u) || empty($u['basedir']) || empty($u['baseurl'])) {
            return ['path' => '', 'url' => '', 'subdir' => '', 'basedir' => '', 'baseurl' => '', 'error' => 'Unable to create directory uploads. Is its parent directory writable by the server?'];
        }
        return ['path' => $u['basedir'], 'url' => $u['baseurl'], 'subdir' => '', 'basedir' => $u['basedir'], 'baseurl' => $u['baseurl'], 'error' => false];
    }
}

if (!function_exists('wp_mkdir_p')) {
    /** Как в WordPress: создать папку со всеми родителями; true, если она уже есть. */
    function wp_mkdir_p($target)
    {
        $target = rtrim(str_replace('//', '/', (string) $target), '/');
        if ($target === '') {
            $target = '/';
        }
        if (file_exists($target)) {
            return is_dir($target);
        }
        return @mkdir($target, 0755, true) || is_dir($target);
    }
}

if (!function_exists('rest_get_server')) {
    function rest_get_server()
    {
        return $GLOBALS['wp_rest_server'] ??= new WP_REST_Server();
    }
}

if (!function_exists('rest_ensure_response')) {
    /** Как в WordPress: WP_Error — как есть, WP_REST_Response — как есть, WP_HTTP_Response — копия, иначе — новый ответ 200. */
    function rest_ensure_response($response)
    {
        if (is_wp_error($response)) {
            return $response;
        }
        if ($response instanceof WP_REST_Response) {
            return $response;
        }
        if ($response instanceof WP_HTTP_Response) {
            return new WP_REST_Response($response->get_data(), $response->get_status(), $response->get_headers());
        }
        return new WP_REST_Response($response);
    }
}

if (!function_exists('rest_convert_error_to_response')) {
    /**
     * Как в WordPress: статус — из data.status (последний найденный), по умолчанию 500; тело —
     * { code, message, data } первой ошибки, остальные — в additional_errors.
     * Упрощено: у заглушки WP_Error по одному набору данных на код (нет additional_data).
     */
    function rest_convert_error_to_response($error)
    {
        $status = 500;
        $errors = [];
        foreach ($error->get_error_codes() as $code) {
            $data = $error->get_error_data($code);
            if (is_array($data) && isset($data['status'])) {
                $status = (int) $data['status'];
            }
            foreach ($error->get_error_messages($code) as $message) {
                $errors[] = ['code' => $code, 'message' => $message, 'data' => $data];
            }
        }
        $body = $errors[0] ?? ['code' => '', 'message' => '', 'data' => null];
        if (count($errors) > 1) {
            array_shift($errors);
            $body['additional_errors'] = $errors;
        }
        return new WP_REST_Response($body, $status);
    }
}

if (!function_exists('register_rest_route')) {
    /** Записывает вызов в $GLOBALS['trl_test_wp']['rest_routes']: [namespace, route, args, override]. */
    function register_rest_route($route_namespace, $route, $args = [], $override = false)
    {
        $GLOBALS['trl_test_wp']['rest_routes'][] = [
            'namespace' => $route_namespace,
            'route'     => $route,
            'args'      => $args,
            'override'  => $override,
        ];
        return true;
    }
}

if (!function_exists('rest_get_url_prefix')) {
    function rest_get_url_prefix()
    {
        return 'wp-json';
    }
}

if (!function_exists('rest_url')) {
    /** Как get_rest_url() с постоянными ссылками: home/wp-json/<путь без ведущего «/»>. */
    function rest_url($path = '', $scheme = 'rest')
    {
        return trailingslashit(home_url(rest_get_url_prefix())) . ltrim((string) $path, '/');
    }
}

if (!function_exists('rest_authorization_required_code')) {
    function rest_authorization_required_code()
    {
        return is_user_logged_in() ? 403 : 401;
    }
}

// ---------------------------------------------------------------- пользователи и роли

if (!class_exists('WP_Role')) {
    class WP_Role
    {
        public $name;
        public $capabilities;

        public function __construct($role, $capabilities)
        {
            $this->name = $role;
            $this->capabilities = $capabilities;
        }

        public function add_cap($cap, $grant = true): void
        {
            $this->capabilities[$cap] = $grant;
        }

        public function remove_cap($cap): void
        {
            unset($this->capabilities[$cap]);
        }

        public function has_cap($cap)
        {
            return !empty($this->capabilities[$cap]);
        }
    }
}

if (!class_exists('WP_User')) {
    /**
     * Пользователь: ID, user_login, roles, allcaps. has_cap() — как в WordPress: allcaps пропускаются через
     * фильтр user_has_cap ($allcaps, $caps, $args, $user); упрощено — без map_meta_cap ($caps = [$cap]).
     * allcaps — права ролей из $GLOBALS['trl_test_wp']['roles'] (или заданные в конструкторе) + имена ролей.
     */
    class WP_User
    {
        public $ID = 0;
        public $user_login = '';
        public $roles = [];
        public $caps = [];
        public $allcaps = [];
        public $data;

        public function __construct($id = 0, $login = '', array $roles = [], ?array $allcaps = null)
        {
            $this->ID = (int) $id;
            $this->user_login = (string) $login;
            $this->roles = array_values($roles);
            $this->data = (object) ['ID' => $this->ID, 'user_login' => $this->user_login];
            foreach ($this->roles as $role) {
                $this->caps[$role] = true;
            }
            if ($allcaps === null) {
                $allcaps = [];
                foreach ($this->roles as $role) {
                    $r = get_role($role);
                    if ($r) {
                        $allcaps = array_merge($allcaps, (array) $r->capabilities);
                    }
                }
            }
            $this->allcaps = array_merge($allcaps, $this->caps);
        }

        public function exists()
        {
            return $this->ID > 0;
        }

        public function has_cap($cap, ...$args)
        {
            $caps = [$cap];
            $capabilities = apply_filters('user_has_cap', $this->allcaps, $caps, array_merge([$cap, $this->ID], $args), $this);
            $capabilities['exist'] = true;
            foreach ($caps as $c) {
                if (empty($capabilities[$c])) {
                    return false;
                }
            }
            return true;
        }
    }
}

if (!function_exists('trl_tests_set_user')) {
    /** Сделать пользователя текущим (и запомнить в списке пользователей); null — выйти. */
    function trl_tests_set_user(?WP_User $user): void
    {
        if ($user === null) {
            $GLOBALS['trl_test_wp']['user_id'] = 0;
            return;
        }
        $GLOBALS['trl_test_wp']['users'][$user->ID] = $user;
        $GLOBALS['trl_test_wp']['user_id'] = $user->ID;
    }
}

if (!function_exists('wp_get_current_user')) {
    /** Текущий пользователь из $GLOBALS['trl_test_wp']['users'] или пустой WP_User (ID 0). */
    function wp_get_current_user()
    {
        $id = get_current_user_id();
        return $GLOBALS['trl_test_wp']['users'][$id] ?? new WP_User($id);
    }
}

if (!function_exists('get_role')) {
    function get_role($role)
    {
        return $GLOBALS['trl_test_wp']['roles'][(string) $role] ?? null;
    }
}

if (!function_exists('add_role')) {
    function add_role($role, $display_name, $capabilities = [])
    {
        if (isset($GLOBALS['trl_test_wp']['roles'][$role])) {
            return null;
        }
        return $GLOBALS['trl_test_wp']['roles'][$role] = new WP_Role($role, $capabilities);
    }
}

if (!function_exists('remove_role')) {
    function remove_role($role): void
    {
        unset($GLOBALS['trl_test_wp']['roles'][$role]);
    }
}

if (!function_exists('wp_roles')) {
    /** Объект с ролями: roles (имя => [name, capabilities]), role_objects, get_role(), is_role(). */
    function wp_roles()
    {
        $objects = $GLOBALS['trl_test_wp']['roles'] ?? [];
        return new class ($objects) {
            public array $roles = [];

            public function __construct(public array $role_objects)
            {
                foreach ($role_objects as $name => $r) {
                    $this->roles[$name] = ['name' => $name, 'capabilities' => $r->capabilities];
                }
            }

            public function get_role($role)
            {
                return $this->role_objects[$role] ?? null;
            }

            public function is_role($role)
            {
                return isset($this->role_objects[$role]);
            }
        };
    }
}

// ---------------------------------------------------------------- cron (в памяти)

if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = [])
    {
        $next = false;
        foreach ($GLOBALS['trl_test_wp']['cron'] ?? [] as $e) {
            if ($e['hook'] === $hook && $e['args'] === $args && ($next === false || $e['timestamp'] < $next)) {
                $next = $e['timestamp'];
            }
        }
        return $next;
    }
}

if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = [], $wp_error = false)
    {
        $GLOBALS['trl_test_wp']['cron'][] = ['hook' => $hook, 'timestamp' => (int) $timestamp, 'args' => $args];
        return true;
    }
}

if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook($hook, $args = [], $wp_error = false)
    {
        $before = count($GLOBALS['trl_test_wp']['cron'] ?? []);
        $GLOBALS['trl_test_wp']['cron'] = array_values(array_filter(
            $GLOBALS['trl_test_wp']['cron'] ?? [],
            static fn (array $e): bool => $e['hook'] !== $hook
        ));
        return $before - count($GLOBALS['trl_test_wp']['cron']);
    }
}
