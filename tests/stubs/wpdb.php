<?php
/**
 * Заглушка $wpdb и dbDelta() для юнит-тестов: базы нет, запросы записываются, ответы задаёт тест.
 *
 *   $db = trl_tests_wpdb();                                   // новый TrlTestWpdb в $GLOBALS['wpdb']
 *   $db->on('/^SELECT \* FROM `wp_trl_projects`/', ['id' => 'prj_1']);   // ответ по регулярному выражению
 *   $db->on('/^UPDATE /', 0);                                 // число затронутых строк
 *   $db->on('/^INSERT /', false, "Duplicate entry 'x' for key 'wp_trl_projects.external_id'");  // ошибка
 *   $db->on('/^SELECT GET_LOCK/', fn (string $sql, array $m) => '1', '', 1);  // функцией, один раз
 *   $db->queries;                                             // выполненные SQL по порядку
 *   $db->prepared;                                            // вызовы prepare(): [шаблон, аргументы]
 *
 * - Правила проверяются в порядке добавления, срабатывает первое подходящее; $times — сколько раз
 *   (null — без ограничения). Ответ: значение или функция (string $sql, array $matches): mixed.
 * - Без правила: query() → 0, get_var()/get_row() → null, get_col()/get_results() → [].
 * - Ответ для get_row() — массив-строка, для get_results() — список строк (OBJECT — объекты),
 *   для get_var() — значение (строка-массив → первое поле), для get_col() — список значений.
 *   Числа возвращаются строками, как из MySQL.
 * - Каждый запрос задаёт last_error: ошибку правила или ''. query() с ошибкой → false.
 * - prepare() — как в WordPress 7: %s %d %f %F %i %% (и позиционные %1$s), аргументы списком или
 *   одним массивом; null → '' / 0. Число аргументов не совпало — \ArgumentCountError (WordPress
 *   промолчал бы, тест пусть падает).
 * - insert()/update()/delete() собирают SQL как WordPress (NULL — без кавычек) и идут через те же правила.
 * - dbDelta() записывает запросы в $wpdb->dbDeltaCalls и возвращает из $wpdb->dbDeltaResult записи
 *   своих таблиц (ключ — таблица или «таблица.колонка», как у WordPress). Как настоящий dbDelta(),
 *   который кончается запросом своей таблицы, задаёт last_error: $wpdb->dbDeltaErrors[таблица] или ''.
 */

declare(strict_types=1);

if (!class_exists('TrlTestWpdb')) {
    final class TrlTestWpdb
    {
        public string $prefix = 'wp_';
        public string $base_prefix = 'wp_';
        public string $options = 'wp_options';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $charset = 'utf8mb4';
        public string $collate = 'utf8mb4_unicode_520_ci';
        public string $last_error = '';
        public ?string $last_query = null;
        public int $insert_id = 0;
        public int $rows_affected = 0;
        public int $num_rows = 0;

        /** @var list<string> */
        public array $queries = [];

        /** @var list<array{0: string, 1: list<mixed>}> */
        public array $prepared = [];

        /** @var list<string|array> */
        public array $dbDeltaCalls = [];

        /** @var array<string, string> */
        public array $dbDeltaResult = [];

        /** @var array<string, string> полное имя таблицы => ошибка, которую оставит dbDelta() */
        public array $dbDeltaErrors = [];

        private bool $suppress = false;

        /** @var list<array{regex: string, result: mixed, error: string, times: ?int}> */
        private array $rules = [];

        /** Ответ на запросы, подходящие под $regex (см. описание файла). */
        public function on(string $regex, mixed $result, string $error = '', ?int $times = null): static
        {
            $this->rules[] = ['regex' => $regex, 'result' => $result, 'error' => $error, 'times' => $times];
            return $this;
        }

        public function clearRules(): void
        {
            $this->rules = [];
        }

        /** @return list<string> выполненные SQL, подходящие под $regex */
        public function queriesMatching(string $regex): array
        {
            return array_values(array_filter($this->queries, static fn (string $q): bool => preg_match($regex, $q) === 1));
        }

        public function prepare($query, ...$args)
        {
            if (count($args) === 1 && is_array($args[0])) {
                $args = $args[0];
            }
            $args = array_values($args);
            $this->prepared[] = [(string) $query, $args];
            $query = (string) $query;
            $next = 0;
            $used = 0;
            $sql = preg_replace_callback('/%(?:(\d+)\$)?([sdfFi%])/', function (array $m) use ($args, $query, &$next, &$used): string {
                if ($m[2] === '%') {
                    return '%';
                }
                if ($m[1] !== '') {
                    $index = (int) $m[1] - 1;
                } else {
                    $index = $next++;
                }
                if (!array_key_exists($index, $args)) {
                    throw new \ArgumentCountError("wpdb::prepare(): no argument for placeholder {$m[0]} in: {$query}");
                }
                $used = max($used, $index + 1);
                $v = $args[$index];
                return match ($m[2]) {
                    'd' => (string) (int) $v,
                    'f', 'F' => sprintf('%F', (float) $v),
                    'i' => '`' . str_replace('`', '``', (string) $v) . '`',
                    default => "'" . addslashes((string) $v) . "'",
                };
            }, $query);
            if ($used !== count($args)) {
                throw new \ArgumentCountError('wpdb::prepare(): ' . count($args) . " arguments for {$used} placeholders in: {$query}");
            }
            return $sql;
        }

        public function esc_like($text)
        {
            return addcslashes((string) $text, '_%\\');
        }

        public function _real_escape($data)
        {
            return addslashes((string) $data);
        }

        public function _escape($data)
        {
            return is_array($data) ? array_map([$this, '_escape'], $data) : $this->_real_escape($data);
        }

        public function get_charset_collate()
        {
            return "DEFAULT CHARACTER SET {$this->charset} COLLATE {$this->collate}";
        }

        public function suppress_errors($suppress = true)
        {
            $old = $this->suppress;
            $this->suppress = (bool) $suppress;
            return $old;
        }

        public function db_version()
        {
            return '8.4.13';
        }

        public function db_server_info()
        {
            return '8.4.13-test';
        }

        public function query($query)
        {
            [$result] = $this->run((string) $query);
            if ($result === false) {
                return false;
            }
            if (is_array($result)) {
                $this->num_rows = count($result);
                return $this->num_rows;
            }
            if ($result === null || $result === true) {
                return $result === true ? true : 0;
            }
            $this->rows_affected = (int) $result;
            return (int) $result;
        }

        public function get_var($query = null, $x = 0, $y = 0)
        {
            [$result] = $this->run((string) $query);
            if (is_array($result)) {
                $row = array_is_list($result) ? ($result[$y] ?? null) : $result;
                if (is_array($row)) {
                    $values = array_values($row);
                    $result = $values[$x] ?? null;
                } elseif (array_is_list($result)) {
                    $result = $row;
                }
            }
            return self::scalar($result === false ? null : $result);
        }

        public function get_row($query = null, $output = OBJECT, $y = 0)
        {
            [$result] = $this->run((string) $query);
            if (!is_array($result) || $result === []) {
                return null;
            }
            $row = array_is_list($result) ? ($result[$y] ?? null) : $result;
            if (!is_array($row)) {
                return null;
            }
            return self::shape($row, $output);
        }

        public function get_col($query = null, $x = 0)
        {
            [$result] = $this->run((string) $query);
            if (!is_array($result)) {
                return [];
            }
            return array_map(static function ($v) use ($x) {
                if (is_array($v)) {
                    $v = array_values($v)[$x] ?? null;
                }
                return self::scalar($v);
            }, array_values($result));
        }

        public function get_results($query = null, $output = OBJECT)
        {
            [$result] = $this->run((string) $query);
            if ($result === false) {
                return null;
            }
            if (!is_array($result)) {
                return [];
            }
            return array_map(static fn (array $row) => self::shape($row, $output), array_values($result));
        }

        public function insert($table, $data, $format = null)
        {
            return $this->writeRow('INSERT', (string) $table, (array) $data);
        }

        public function replace($table, $data, $format = null)
        {
            return $this->writeRow('REPLACE', (string) $table, (array) $data);
        }

        public function update($table, $data, $where, $format = null, $where_format = null)
        {
            $sets = [];
            foreach ((array) $data as $k => $v) {
                $sets[] = "`{$k}` = " . self::literal($v);
            }
            return $this->query("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE ' . self::conditions((array) $where));
        }

        public function delete($table, $where, $where_format = null)
        {
            return $this->query("DELETE FROM `{$table}` WHERE " . self::conditions((array) $where));
        }

        /** @return array{0: mixed, 1: bool} ответ и было ли подходящее правило */
        private function run(string $sql): array
        {
            $this->queries[] = $sql;
            $this->last_query = $sql;
            $this->last_error = '';
            $this->rows_affected = 0;
            $this->num_rows = 0;
            foreach ($this->rules as $i => $rule) {
                if (preg_match($rule['regex'], $sql, $m) !== 1) {
                    continue;
                }
                if ($rule['times'] !== null) {
                    if (--$this->rules[$i]['times'] <= 0) {
                        unset($this->rules[$i]);
                    }
                }
                $result = $rule['result'] instanceof \Closure ? ($rule['result'])($sql, $m) : $rule['result'];
                $this->last_error = $rule['error'];
                return [$rule['error'] !== '' ? false : $result, true];
            }
            return [null, false];
        }

        /** Без правила — успех: 1 строка. */
        private function writeRow(string $verb, string $table, array $data): int|false
        {
            $values = array_map([self::class, 'literal'], array_values($data));
            [$result, $matched] = $this->run("{$verb} INTO `{$table}` (`" . implode('`, `', array_keys($data)) . '`) VALUES (' . implode(', ', $values) . ')');
            if ($result === false) {
                return false;
            }
            return $this->rows_affected = $matched ? (int) $result : 1;
        }

        private static function literal(mixed $v): string
        {
            if ($v === null) {
                return 'NULL';
            }
            if (is_int($v) || is_float($v)) {
                return (string) $v;
            }
            return "'" . addslashes((string) $v) . "'";
        }

        private static function conditions(array $where): string
        {
            $parts = [];
            foreach ($where as $k => $v) {
                $parts[] = $v === null ? "`{$k}` IS NULL" : "`{$k}` = " . self::literal($v);
            }
            return implode(' AND ', $parts);
        }

        private static function scalar(mixed $v): mixed
        {
            if (is_int($v) || is_float($v)) {
                return (string) $v;
            }
            if (is_bool($v)) {
                return $v ? '1' : '0';
            }
            return $v;
        }

        private static function shape(array $row, $output): array|object
        {
            $row = array_map([self::class, 'scalar'], $row);
            return match ($output) {
                ARRAY_A => $row,
                ARRAY_N => array_values($row),
                default => (object) $row,
            };
        }
    }
}

if (!class_exists('wpdb')) {
    class_alias('TrlTestWpdb', 'wpdb');
}

if (!function_exists('trl_tests_wpdb')) {
    /** Новый TrlTestWpdb в $GLOBALS['wpdb']. */
    function trl_tests_wpdb(): TrlTestWpdb
    {
        return $GLOBALS['wpdb'] = new TrlTestWpdb();
    }
}

if (!function_exists('dbDelta')) {
    /** Записывает запросы в $wpdb->dbDeltaCalls; ответ и last_error — по таблицам запроса (см. выше). */
    function dbDelta($queries = '', $execute = true)
    {
        $db = $GLOBALS['wpdb'];
        if (!$db instanceof TrlTestWpdb) {
            return [];
        }
        $db->dbDeltaCalls[] = $queries;
        $tables = [];
        foreach ((array) $queries as $query) {
            if (preg_match('/^\s*CREATE TABLE\s+`?([^\s`(]+)/i', (string) $query, $m) === 1) {
                $tables[] = $m[1];
            }
        }
        $db->last_error = '';
        foreach ($tables as $table) {
            if (isset($db->dbDeltaErrors[$table])) {
                $db->last_error = $db->dbDeltaErrors[$table];
            }
        }
        return array_filter(
            $db->dbDeltaResult,
            static function (string $key) use ($tables): bool {
                foreach ($tables as $table) {
                    if ($key === $table || str_starts_with($key, $table . '.')) {
                        return true;
                    }
                }
                return false;
            },
            ARRAY_FILTER_USE_KEY,
        );
    }
}
