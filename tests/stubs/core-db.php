<?php
/**
 * Заглушка $wpdb с данными в памяти для тестов ядра (Tx, Idempotency, Jobs, Audit, Batch):
 * понимает то подмножество SQL, которое пишет ядро, и хранит строки таблиц в массивах.
 * Независима от tests/stubs/wpdb.php (там — правила-ответы без данных): другое имя класса,
 * тест сам кладёт объект в $GLOBALS['wpdb'].
 *
 *   $db = new TrlCoreTestDb();  $GLOBALS['wpdb'] = $db;
 *   $db->tables['wp_trl_jobs'];         // строки таблицы: список [колонка => string|null]
 *   $db->queries;                       // выполненные SQL по порядку
 *   $db->failOn('/^UPDATE/', 'boom');   // запрос, подходящий под регулярное выражение, — ошибка (false)
 *   $db->before('/^UPDATE/', fn (string $sql) => ...);  // вызвать функцию перед запросом (гонки)
 *   $db->deadlockOn('/^UPDATE/');       // deadlock: запрос — false, вся транзакция откачена, дальше autocommit
 *   $db->lockWaitTimeoutOn('/^UPDATE/');// lock wait timeout: запрос — false, транзакция продолжается
 *   $db->reconnect();                   // обрыв и переподключение: откат транзакции, новый CONNECTION_ID, autocommit
 *   $db->external("UPDATE …");          // запись, уже закоммиченная другим соединением: откат её не вернёт
 *
 * SQL: START TRANSACTION | BEGIN | COMMIT | ROLLBACK (снимок таблиц: откат возвращает его);
 * Каждый запрос сначала проходит фильтр WordPress "query" (как в wpdb::query()); SELECT f() неизвестной функции — ошибка.
 *   SAVEPOINT x | ROLLBACK TO [SAVEPOINT] x | RELEASE SAVEPOINT x (снимки внутри транзакции, как у Core\Tx;
 *   неизвестная точка — ошибка, как в MySQL); SELECT CONNECTION_ID() → $connectionId (тест может сменить —
 *   «переподключение»); SELECT GET_LOCK('имя', n) / RELEASE_LOCK('имя') — именованные блокировки этого
 *   соединения со счётчиком (как в MySQL 8); имя из $locksHeldElsewhere занято другим: GET_LOCK → '0';
 *   SELECT * | COUNT(*) | col, … FROM t [WHERE …] [ORDER BY col [ASC|DESC], …] [LIMIT n [OFFSET m]] [FOR UPDATE];
 *   INSERT [IGNORE] | REPLACE INTO t (cols) VALUES (…); UPDATE t SET col = expr, … [WHERE …];
 *   DELETE FROM t [WHERE …] [LIMIT n] (первые n подходящих строк в порядке таблицы).
 *   WHERE: AND, OR, NOT, скобки, = != <> < > <= >=, IS [NOT] NULL, [NOT] IN (…); значения — колонки,
 *   строки, числа, NULL, IF(cond, a, b), GREATEST(a, …), a + b, a - b. NULL — трёхзначная логика MySQL. Сравнение — числовое, если
 *   обе стороны числа, иначе строковое (даты 'Y-m-d H:i:s' сравниваются верно).
 * - Значения хранятся строками (NULL — null) и так же возвращаются — как из MySQL.
 * - Уникальные ключи — $keys (таблица => колонки, каждая уникальна); по умолчанию — 'id', если есть.
 *   Дубликат: INSERT → ошибка (false), INSERT IGNORE → 0 строк, REPLACE → замена.
 * - UPDATE возвращает число изменённых строк (как mysqli без CLIENT_FOUND_ROWS); присваивания —
 *   слева направо (как в MySQL).
 * - prepare() — как в WordPress: %s %d %f %F %i %% и %1$s; аргументы списком или одним массивом.
 */

declare(strict_types=1);

if (!class_exists('TrlCoreTestDb')) {
    final class TrlCoreTestDb
    {
        public string $prefix = 'wp_';
        public string $base_prefix = 'wp_';
        public string $last_error = '';
        public ?string $last_query = null;
        public int $insert_id = 0;
        public int $rows_affected = 0;
        public int $num_rows = 0;

        /** @var list<string> */
        public array $queries = [];

        /** @var array<string, list<array<string, ?string>>> */
        public array $tables = [];

        /** @var array<string, list<string>> */
        public array $keys = [
            'wp_trl_idempotency' => ['key_hash'],
            'wp_trl_jobs'        => ['id'],
            'wp_trl_log'         => ['id'],
        ];

        public const DEADLOCK = 'Deadlock found when trying to get lock; try restarting transaction';

        public const LOCK_WAIT_TIMEOUT = 'Lock wait timeout exceeded; try restarting transaction';

        /** Ответ на SELECT CONNECTION_ID(). */
        public string $connectionId = '1';

        /** @var array<string, int> именованные блокировки этого соединения (GET_LOCK) => сколько раз взяты */
        public array $locks = [];

        /** @var list<string> блокировки, которые держит «другое соединение»: GET_LOCK вернёт '0' */
        public array $locksHeldElsewhere = [];

        /** @var array<string, list<array<string, ?string>>>|null */
        private ?array $snapshot = null;

        /** @var array<string, array<string, list<array<string, ?string>>>> точка сохранения => снимок таблиц */
        private array $savepoints = [];

        /** @var list<array{regex:string, error:string, times:?int}> */
        private array $failures = [];

        /** @var list<array{regex:string, fn:\Closure, times:?int}> */
        private array $hooks = [];

        /** @var list<array{0:string, 1:mixed}> */
        private array $tokens = [];

        private int $pos = 0;

        public function failOn(string $regex, string $error = 'Injected failure', ?int $times = null): void
        {
            $this->failures[] = ['regex' => $regex, 'error' => $error, 'times' => $times];
        }

        /**
         * Deadlock на запросе (ошибка 1213): запрос не выполняется (false, last_error «Deadlock found…»), InnoDB
         * откатывает всю транзакцию вместе с точками сохранения; дальше соединение работает в autocommit.
         */
        public function deadlockOn(string $regex, ?int $times = 1): void
        {
            $this->failures[] = ['regex' => $regex, 'error' => self::DEADLOCK, 'times' => $times, 'abort' => true];
        }

        /** Lock wait timeout на запросе (ошибка 1205): откатывается только этот запрос, транзакция продолжается. */
        public function lockWaitTimeoutOn(string $regex, ?int $times = 1): void
        {
            $this->failures[] = ['regex' => $regex, 'error' => self::LOCK_WAIT_TIMEOUT, 'times' => $times];
        }

        /**
         * Обрыв соединения и переподключение wpdb: сервер откатывает незафиксированную транзакцию, точки
         * сохранения теряются, CONNECTION_ID() — другой, дальнейшие запросы — в autocommit.
         */
        public function reconnect(): void
        {
            $this->abortTransaction();
            $this->connectionId = (string) ((int) $this->connectionId + 1);
        }

        private function abortTransaction(): void
        {
            if ($this->snapshot !== null) {
                $this->tables = $this->snapshot;
            }
            $this->snapshot = null;
            $this->savepoints = [];
        }

        public function before(string $regex, \Closure $fn, ?int $times = null): void
        {
            $this->hooks[] = ['regex' => $regex, 'fn' => $fn, 'times' => $times];
        }

        public function inTransaction(): bool
        {
            return $this->snapshot !== null;
        }

        /** @return list<string> */
        public function queriesMatching(string $regex): array
        {
            return array_values(array_filter($this->queries, static fn (string $q): bool => preg_match($regex, $q) === 1));
        }

        /** @return list<array<string, ?string>> */
        public function rows(string $table): array
        {
            return $this->tables[$table] ?? [];
        }

        // ------------------------------------------------------------ API wpdb

        public function prepare($query, ...$args)
        {
            if (count($args) === 1 && is_array($args[0])) {
                $args = $args[0];
            }
            $args = array_values($args);
            $query = (string) $query;
            $next = 0;
            $used = 0;
            $sql = preg_replace_callback('/%(?:(\d+)\$)?([sdfFi%])/', function (array $m) use ($args, $query, &$next, &$used): string {
                if ($m[2] === '%') {
                    return '%';
                }
                $index = $m[1] !== '' ? (int) $m[1] - 1 : $next++;
                if (!array_key_exists($index, $args)) {
                    throw new \ArgumentCountError("prepare(): no argument for {$m[0]} in: {$query}");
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
                throw new \ArgumentCountError('prepare(): ' . count($args) . " arguments for {$used} placeholders in: {$query}");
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

        public function query($query)
        {
            $r = $this->exec((string) $query);
            if ($r === false) {
                return false;
            }
            if ($r['type'] === 'select') {
                return $this->num_rows = count($r['rows']);
            }
            if ($r['type'] === 'write') {
                return $this->rows_affected = $r['affected'];
            }
            return true;
        }

        public function get_var($query = null, $x = 0, $y = 0)
        {
            $rows = $this->selectRows((string) $query);
            $row = $rows[$y] ?? null;
            if ($row === null) {
                return null;
            }
            return array_values($row)[$x] ?? null;
        }

        public function get_row($query = null, $output = OBJECT, $y = 0)
        {
            $rows = $this->selectRows((string) $query);
            $row = $rows[$y] ?? null;
            return $row === null ? null : self::shape($row, $output);
        }

        public function get_col($query = null, $x = 0)
        {
            return array_map(static fn (array $row) => array_values($row)[$x] ?? null, $this->selectRows((string) $query));
        }

        public function get_results($query = null, $output = OBJECT)
        {
            $r = $this->exec((string) $query);
            if ($r === false) {
                return null;
            }
            return array_map(static fn (array $row) => self::shape($row, $output), $r['rows'] ?? []);
        }

        public function insert($table, $data, $format = null)
        {
            return $this->query($this->buildInsert('INSERT', (string) $table, (array) $data));
        }

        public function replace($table, $data, $format = null)
        {
            return $this->query($this->buildInsert('REPLACE', (string) $table, (array) $data));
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

        // ------------------------------------------------------------ выполнение

        /** @return list<array<string, ?string>> */
        private function selectRows(string $sql): array
        {
            $r = $this->exec($sql);
            return $r === false ? [] : ($r['rows'] ?? []);
        }

        /** @return array{type:string, rows?:list<array>, affected?:int}|false */
        private function exec(string $sql): array|false
        {
            // как wpdb::query(): фильтр "query" (Core\Tx подменяет им запросы сломанной транзакции)
            if (function_exists('apply_filters')) {
                $sql = (string) apply_filters('query', $sql);
            }
            foreach ($this->hooks as $i => $h) {
                if (preg_match($h['regex'], $sql) === 1) {
                    if ($h['times'] !== null && --$this->hooks[$i]['times'] <= 0) {
                        unset($this->hooks[$i]);
                    }
                    ($h['fn'])($sql, $this);
                }
            }
            $this->queries[] = $sql;
            $this->last_query = $sql;
            $this->last_error = '';
            $this->rows_affected = 0;
            $this->num_rows = 0;
            foreach ($this->failures as $i => $f) {
                if (preg_match($f['regex'], $sql) === 1) {
                    if ($f['times'] !== null && --$this->failures[$i]['times'] <= 0) {
                        unset($this->failures[$i]);
                    }
                    $this->last_error = $f['error'];
                    if (!empty($f['abort'])) {
                        $this->abortTransaction();
                    }
                    return false;
                }
            }
            return $this->run($sql);
        }

        /**
         * Изменение, которое «другое соединение» уже закоммитило: применяется к текущим таблицам и ко всем снимкам
         * (START TRANSACTION, точки сохранения) — откат этого соединения его не вернёт. Фильтры, сбои и хуки не
         * действуют, в $queries не попадает.
         */
        public function external(string $sql): void
        {
            [$snapshot, $savepoints, $tokens, $pos] = [$this->snapshot, $this->savepoints, $this->tokens, $this->pos];
            $apply = function (array $tables) use ($sql): array {
                $this->snapshot = null;
                $this->savepoints = [];
                $this->tables = $tables;
                if ($this->run($sql) === false) {
                    throw new \LogicException("TrlCoreTestDb: external SQL failed: {$sql}");
                }
                return $this->tables;
            };
            $tables = $apply($this->tables);
            $snapshot = $snapshot === null ? null : $apply($snapshot);
            $savepoints = array_map($apply, $savepoints);
            [$this->tables, $this->snapshot, $this->savepoints, $this->tokens, $this->pos] = [$tables, $snapshot, $savepoints, $tokens, $pos];
        }

        /** @return array{type:string, rows?:list<array>, affected?:int}|false */
        private function run(string $sql): array|false
        {
            if (preg_match('/^\s*SELECT\s+CONNECTION_ID\(\)\s*;?\s*$/i', $sql) === 1) {
                return ['type' => 'select', 'rows' => [['CONNECTION_ID()' => $this->connectionId]]];
            }
            if (preg_match('/^\s*SELECT\s+(\w+)\(\)\s*;?\s*$/i', $sql, $m) === 1) {   // неизвестная функция — ошибка, как в MySQL
                $this->last_error = "FUNCTION {$m[1]} does not exist";
                return false;
            }
            if (preg_match("/^\\s*SELECT\\s+(GET_LOCK|RELEASE_LOCK)\\('((?:[^'\\\\]|\\\\.)*)'(?:,\\s*-?\\d+)?\\)\\s*;?\\s*$/i", $sql, $m) === 1) {
                $fn = strtoupper($m[1]);
                return ['type' => 'select', 'rows' => [["{$fn}()" => $this->namedLock($fn, stripslashes($m[2]))]]];
            }
            if (preg_match('/^\s*(SAVEPOINT|RELEASE\s+SAVEPOINT|ROLLBACK\s+TO(?:\s+SAVEPOINT)?)\s+`?(\w+)`?\s*;?\s*$/i', $sql, $m) === 1) {
                return $this->savepoint(strtoupper((string) preg_replace('/\s+/', ' ', $m[1])), $m[2]);
            }
            $this->tokens = self::tokenize($sql);
            $this->pos = 0;
            $kw = $this->peekKeyword();
            $result = match ($kw) {
                'START' => $this->txStart(true),
                'BEGIN' => $this->txStart(false),
                'COMMIT' => $this->txCommit(),
                'ROLLBACK' => $this->txRollback(),
                'SELECT' => $this->select(),
                'INSERT', 'REPLACE' => $this->insertStmt(),
                'UPDATE' => $this->updateStmt(),
                'DELETE' => $this->deleteStmt(),
                default => throw new \LogicException("TrlCoreTestDb: unsupported SQL: {$sql}"),
            };
            if ($result !== false && $this->pos < count($this->tokens) && $this->tokens[$this->pos] !== ['p', ';']) {
                throw new \LogicException("TrlCoreTestDb: unparsed tail at token {$this->pos} in: {$sql}");
            }
            return $result;
        }

        private function txStart(bool $two): array
        {
            $this->pos += $two ? 2 : 1;
            $this->snapshot ??= $this->tables;
            return ['type' => 'tx'];
        }

        private function txCommit(): array
        {
            $this->pos++;
            $this->snapshot = null;
            $this->savepoints = [];
            return ['type' => 'tx'];
        }

        private function txRollback(): array
        {
            $this->pos++;
            if ($this->snapshot !== null) {
                $this->tables = $this->snapshot;
            }
            $this->snapshot = null;
            $this->savepoints = [];
            return ['type' => 'tx'];
        }

        /** GET_LOCK → '1' | '0' (занята другим); RELEASE_LOCK → '1' | '0' (чужая) | null (никем не взята). */
        private function namedLock(string $fn, string $name): ?string
        {
            $elsewhere = in_array($name, $this->locksHeldElsewhere, true);
            if ($fn === 'GET_LOCK') {
                if ($elsewhere) {
                    return '0';
                }
                $this->locks[$name] = ($this->locks[$name] ?? 0) + 1;
                return '1';
            }
            if (isset($this->locks[$name])) {
                if (--$this->locks[$name] <= 0) {
                    unset($this->locks[$name]);
                }
                return '1';
            }
            return $elsewhere ? '0' : null;
        }

        /** SAVEPOINT / ROLLBACK TO [SAVEPOINT] / RELEASE SAVEPOINT, как в InnoDB. */
        private function savepoint(string $op, string $name): array|false
        {
            if ($op === 'SAVEPOINT') {
                if ($this->snapshot !== null) {   // вне транзакции (autocommit) точка сразу теряется
                    unset($this->savepoints[$name]);
                    $this->savepoints[$name] = $this->tables;
                }
                return ['type' => 'tx'];
            }
            if (!array_key_exists($name, $this->savepoints)) {
                $this->last_error = "SAVEPOINT {$name} does not exist";
                return false;
            }
            $names = array_keys($this->savepoints);
            $later = array_slice($names, (int) array_search($name, $names, true) + 1);
            foreach ($later as $n) {   // точки после этой исчезают в обоих случаях
                unset($this->savepoints[$n]);
            }
            if ($op === 'RELEASE SAVEPOINT') {
                unset($this->savepoints[$name]);
            } else {
                $this->tables = $this->savepoints[$name];   // сама точка остаётся
            }
            return ['type' => 'tx'];
        }

        private function select(): array
        {
            $this->expectKeyword('SELECT');
            $cols = [];
            $count = false;
            if ($this->acceptPunct('*')) {
                $cols = null;
            } elseif ($this->peekKeyword() === 'COUNT') {
                $this->pos++;
                $this->expectPunct('(');
                $this->expectPunct('*');
                $this->expectPunct(')');
                $count = true;
            } else {
                do {
                    $cols[] = $this->identifier();
                } while ($this->acceptPunct(','));
            }
            $this->expectKeyword('FROM');
            $table = $this->identifier();
            $where = $this->optionalWhere();
            $order = [];
            if ($this->acceptKeyword('ORDER')) {
                $this->expectKeyword('BY');
                do {
                    $col = $this->identifier();
                    $dir = 'ASC';
                    if ($this->acceptKeyword('DESC')) {
                        $dir = 'DESC';
                    } else {
                        $this->acceptKeyword('ASC');
                    }
                    $order[] = [$col, $dir];
                } while ($this->acceptPunct(','));
            }
            $limit = null;
            $offset = 0;
            if ($this->acceptKeyword('LIMIT')) {
                $limit = (int) $this->number();
                if ($this->acceptKeyword('OFFSET')) {
                    $offset = (int) $this->number();
                }
            }
            if ($this->acceptKeyword('FOR')) {
                $this->expectKeyword('UPDATE'); // блокировок нет: тесты однопоточные
            }
            $rows = array_values(array_filter($this->tables[$table] ?? [], static fn (array $r): bool => $where === null || $where($r) === true));
            if ($order !== []) {
                usort($rows, static function (array $a, array $b) use ($order): int {
                    foreach ($order as [$col, $dir]) {
                        $c = self::compare($a[$col] ?? null, $b[$col] ?? null) ?? (($a[$col] ?? null) === null ? -1 : 1);
                        if ($c !== 0) {
                            return $dir === 'DESC' ? -$c : $c;
                        }
                    }
                    return 0;
                });
            }
            if ($count) {
                return ['type' => 'select', 'rows' => [['COUNT(*)' => (string) count($rows)]]];
            }
            $rows = array_slice($rows, $offset, $limit);
            if ($cols !== null) {
                $rows = array_map(static function (array $r) use ($cols): array {
                    $out = [];
                    foreach ($cols as $c) {
                        $out[$c] = $r[$c] ?? null;
                    }
                    return $out;
                }, $rows);
            }
            return ['type' => 'select', 'rows' => $rows];
        }

        private function insertStmt(): array|false
        {
            $verb = $this->peekKeyword();
            $this->pos++;
            $ignore = $this->acceptKeyword('IGNORE');
            $this->expectKeyword('INTO');
            $table = $this->identifier();
            $this->expectPunct('(');
            $cols = [];
            do {
                $cols[] = $this->identifier();
            } while ($this->acceptPunct(','));
            $this->expectPunct(')');
            $this->expectKeyword('VALUES');
            $this->expectPunct('(');
            $vals = [];
            do {
                $vals[] = $this->operand()([]);
            } while ($this->acceptPunct(','));
            $this->expectPunct(')');
            if (count($cols) !== count($vals)) {
                throw new \LogicException('TrlCoreTestDb: column count does not match value count');
            }
            $row = array_combine($cols, array_map([self::class, 'normalize'], $vals));
            $this->tables[$table] ??= [];
            $keys = $this->keys[$table] ?? (array_key_exists('id', $row) ? ['id'] : []);
            foreach ($this->tables[$table] as $i => $existing) {
                foreach ($keys as $k) {
                    if (isset($row[$k]) && ($existing[$k] ?? null) === $row[$k]) {
                        if ($verb === 'REPLACE') {
                            unset($this->tables[$table][$i]);
                            continue 2;
                        }
                        if ($ignore) {
                            return ['type' => 'write', 'affected' => 0];
                        }
                        $this->last_error = "Duplicate entry '{$row[$k]}' for key '{$table}.{$k}'";
                        return false;
                    }
                }
            }
            $this->tables[$table] = array_values($this->tables[$table]);
            $this->tables[$table][] = $row;
            return ['type' => 'write', 'affected' => 1];
        }

        private function updateStmt(): array
        {
            $this->expectKeyword('UPDATE');
            $table = $this->identifier();
            $this->expectKeyword('SET');
            $sets = [];
            do {
                $col = $this->identifier();
                $this->expectPunct('=');
                $sets[] = [$col, $this->arith()];
            } while ($this->acceptPunct(','));
            $where = $this->optionalWhere();
            $affected = 0;
            foreach ($this->tables[$table] ?? [] as $i => $row) {
                if ($where !== null && $where($row) !== true) {
                    continue;
                }
                $new = $row;
                foreach ($sets as [$col, $expr]) {
                    $new[$col] = self::normalize($expr($new));
                }
                if ($new !== $row) {
                    $this->tables[$table][$i] = $new;
                    $affected++;
                }
            }
            return ['type' => 'write', 'affected' => $affected];
        }

        private function deleteStmt(): array
        {
            $this->expectKeyword('DELETE');
            $this->expectKeyword('FROM');
            $table = $this->identifier();
            $where = $this->optionalWhere();
            $limit = $this->acceptKeyword('LIMIT') ? (int) $this->number() : null;   // строки — в порядке таблицы
            $kept = [];
            $deleted = 0;
            foreach ($this->tables[$table] ?? [] as $r) {
                if (($where === null || $where($r) === true) && ($limit === null || $deleted < $limit)) {
                    $deleted++;
                    continue;
                }
                $kept[] = $r;
            }
            $this->tables[$table] = $kept;
            return ['type' => 'write', 'affected' => $deleted];
        }

        // ------------------------------------------------------------ выражения

        private function optionalWhere(): ?\Closure
        {
            return $this->acceptKeyword('WHERE') ? $this->expr() : null;
        }

        private function expr(): \Closure
        {
            $left = $this->andExpr();
            while ($this->acceptKeyword('OR')) {
                $right = $this->andExpr();
                $l = $left;
                $left = static function (array $row) use ($l, $right): ?bool {
                    $a = $l($row);
                    $b = $right($row);
                    if ($a === true || $b === true) {
                        return true;
                    }
                    return ($a === null || $b === null) ? null : false;
                };
            }
            return $left;
        }

        private function andExpr(): \Closure
        {
            $left = $this->notExpr();
            while ($this->acceptKeyword('AND')) {
                $right = $this->notExpr();
                $l = $left;
                $left = static function (array $row) use ($l, $right): ?bool {
                    $a = $l($row);
                    $b = $right($row);
                    if ($a === false || $b === false) {
                        return false;
                    }
                    return ($a === null || $b === null) ? null : true;
                };
            }
            return $left;
        }

        private function notExpr(): \Closure
        {
            if ($this->acceptKeyword('NOT')) {
                $inner = $this->notExpr();
                return static function (array $row) use ($inner): ?bool {
                    $v = $inner($row);
                    return $v === null ? null : !$v;
                };
            }
            return $this->predicate();
        }

        private function predicate(): \Closure
        {
            if ($this->peekPunct('(')) {
                $save = $this->pos;
                $this->pos++;
                try {
                    $inner = $this->expr();
                    if ($this->acceptPunct(')') && !$this->peekComparison()) {
                        return $inner;
                    }
                } catch (\LogicException) {
                    // не условие в скобках, а значение: «(1) = 1»
                }
                $this->pos = $save;
            }
            $left = $this->arith();
            if ($this->acceptKeyword('IS')) {
                $not = $this->acceptKeyword('NOT');
                $this->expectKeyword('NULL');
                return static fn (array $row): bool => ($left($row) === null) !== $not;
            }
            $not = $this->acceptKeyword('NOT');
            if ($this->acceptKeyword('IN')) {
                $this->expectPunct('(');
                $list = [];
                do {
                    $list[] = $this->operand();
                } while ($this->acceptPunct(','));
                $this->expectPunct(')');
                return static function (array $row) use ($left, $list, $not): ?bool {
                    $v = $left($row);
                    if ($v === null) {
                        return null;
                    }
                    foreach ($list as $item) {
                        if (self::compare($v, $item($row)) === 0) {
                            return !$not;
                        }
                    }
                    return $not;
                };
            }
            if ($not) {
                throw new \LogicException('TrlCoreTestDb: NOT without IN');
            }
            $op = $this->comparison();
            $right = $this->arith();
            return static function (array $row) use ($left, $right, $op): ?bool {
                $c = self::compare($left($row), $right($row));
                if ($c === null) {
                    return null;
                }
                return match ($op) {
                    '=' => $c === 0,
                    '!=', '<>' => $c !== 0,
                    '<' => $c < 0,
                    '>' => $c > 0,
                    '<=' => $c <= 0,
                    '>=' => $c >= 0,
                };
            };
        }

        /** operand [(+|-) operand …]: целочисленная арифметика (attempts = attempts + 1); NULL в ней — NULL. */
        private function arith(): \Closure
        {
            $left = $this->operand();
            while ($this->peekPunct('+') || $this->peekPunct('-')) {
                $op = $this->tokens[$this->pos++][1];
                $right = $this->operand();
                $l = $left;
                $left = static function (array $row) use ($l, $right, $op): mixed {
                    $a = $l($row);
                    $b = $right($row);
                    if ($a === null || $b === null) {
                        return null;
                    }
                    return $op === '+' ? (int) $a + (int) $b : (int) $a - (int) $b;
                };
            }
            return $left;
        }

        private function operand(): \Closure
        {
            [$type, $value] = $this->tokens[$this->pos] ?? ['eof', null];
            if ($type === 's' || $type === 'n') {
                $this->pos++;
                return static fn (array $row): mixed => $value;
            }
            if ($type === 'p' && $value === '(') {
                $this->pos++;
                $inner = $this->operand();
                $this->expectPunct(')');
                return $inner;
            }
            if ($type === 'i' || $type === 'q') {
                $upper = strtoupper((string) $value);
                if ($type === 'i' && $upper === 'NULL') {
                    $this->pos++;
                    return static fn (array $row): mixed => null;
                }
                if ($type === 'i' && $upper === 'GREATEST' && $this->peekPunct('(', 1)) {
                    $this->pos += 2;
                    $args = [];
                    do {
                        $args[] = $this->arith();
                    } while ($this->acceptPunct(','));
                    $this->expectPunct(')');
                    return static function (array $row) use ($args): mixed {   // как в MySQL: любой NULL — NULL
                        $best = null;
                        foreach ($args as $a) {
                            $v = $a($row);
                            if ($v === null) {
                                return null;
                            }
                            if ($best === null || self::compare($v, $best) > 0) {
                                $best = $v;
                            }
                        }
                        return $best;
                    };
                }
                if ($type === 'i' && $upper === 'IF' && $this->peekPunct('(', 1)) {
                    $this->pos += 2;
                    $cond = $this->expr();
                    $this->expectPunct(',');
                    $a = $this->operand();
                    $this->expectPunct(',');
                    $b = $this->operand();
                    $this->expectPunct(')');
                    return static fn (array $row): mixed => $cond($row) === true ? $a($row) : $b($row);
                }
                $this->pos++;
                $col = (string) $value;
                return static fn (array $row): mixed => $row[$col] ?? null;
            }
            throw new \LogicException('TrlCoreTestDb: unexpected token ' . json_encode($this->tokens[$this->pos] ?? null));
        }

        private function comparison(): string
        {
            [$type, $value] = $this->tokens[$this->pos] ?? ['eof', null];
            if ($type === 'p' && in_array($value, ['=', '!=', '<>', '<', '>', '<=', '>='], true)) {
                $this->pos++;
                return $value;
            }
            throw new \LogicException('TrlCoreTestDb: expected comparison, got ' . json_encode($this->tokens[$this->pos] ?? null));
        }

        private function peekComparison(): bool
        {
            [$type, $value] = $this->tokens[$this->pos] ?? ['eof', null];
            return ($type === 'p' && in_array($value, ['=', '!=', '<>', '<', '>', '<=', '>='], true))
                || ($type === 'i' && in_array(strtoupper((string) $value), ['IS', 'IN'], true));
        }

        /** Сравнение по правилам MySQL (упрощённо): null — неизвестно; числа — как числа; иначе — строки. */
        private static function compare(mixed $a, mixed $b): ?int
        {
            if ($a === null || $b === null) {
                return null;
            }
            if (is_numeric($a) && is_numeric($b)) {
                return (float) $a <=> (float) $b;
            }
            return strcmp((string) $a, (string) $b) <=> 0;
        }

        // ------------------------------------------------------------ лексер и разбор

        /** @return list<array{0:string, 1:mixed}> типы: i — слово, q — `имя`, s — строка, n — число, p — знак */
        private static function tokenize(string $sql): array
        {
            $tokens = [];
            $len = strlen($sql);
            $i = 0;
            while ($i < $len) {
                $ch = $sql[$i];
                if (ctype_space($ch)) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    $s = '';
                    $i++;
                    while ($i < $len) {
                        $c = $sql[$i];
                        if ($c === '\\' && $i + 1 < $len) {
                            $n = $sql[$i + 1];
                            $s .= match ($n) { '0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1a", 'b' => "\x08", default => $n };
                            $i += 2;
                            continue;
                        }
                        if ($c === "'") {
                            if ($i + 1 < $len && $sql[$i + 1] === "'") {
                                $s .= "'";
                                $i += 2;
                                continue;
                            }
                            break;
                        }
                        $s .= $c;
                        $i++;
                    }
                    if ($i >= $len) {
                        throw new \LogicException("TrlCoreTestDb: unterminated string in: {$sql}");
                    }
                    $i++;
                    $tokens[] = ['s', $s];
                    continue;
                }
                if ($ch === '`') {
                    $end = strpos($sql, '`', $i + 1);
                    if ($end === false) {
                        throw new \LogicException("TrlCoreTestDb: unterminated identifier in: {$sql}");
                    }
                    $tokens[] = ['q', substr($sql, $i + 1, $end - $i - 1)];
                    $i = $end + 1;
                    continue;
                }
                if (preg_match('/\G-?\d+(\.\d+)?/', $sql, $m, 0, $i) && ($ch !== '-' || self::numberAllowed($tokens))) {
                    $tokens[] = ['n', $m[0]];
                    $i += strlen($m[0]);
                    continue;
                }
                if (preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $sql, $m, 0, $i)) {
                    $tokens[] = ['i', $m[0]];
                    $i += strlen($m[0]);
                    continue;
                }
                if (preg_match('/\G(<=|>=|<>|!=|[=<>(),*;+-])/', $sql, $m, 0, $i)) {
                    $tokens[] = ['p', $m[0]];
                    $i += strlen($m[0]);
                    continue;
                }
                throw new \LogicException("TrlCoreTestDb: unexpected character '{$ch}' in: {$sql}");
            }
            return $tokens;
        }

        private static function numberAllowed(array $tokens): bool
        {
            $last = end($tokens);
            return $last === false || $last[0] === 'p' || ($last[0] === 'i' && in_array(strtoupper((string) $last[1]), ['AND', 'OR', 'NOT', 'IN', 'VALUES', 'LIMIT', 'OFFSET', 'WHERE', 'SET'], true));
        }

        private function peekKeyword(int $ahead = 0): ?string
        {
            $t = $this->tokens[$this->pos + $ahead] ?? null;
            return $t !== null && $t[0] === 'i' ? strtoupper((string) $t[1]) : null;
        }

        private function acceptKeyword(string $kw): bool
        {
            if ($this->peekKeyword() === $kw) {
                $this->pos++;
                return true;
            }
            return false;
        }

        private function expectKeyword(string $kw): void
        {
            if (!$this->acceptKeyword($kw)) {
                throw new \LogicException("TrlCoreTestDb: expected {$kw}, got " . json_encode($this->tokens[$this->pos] ?? null));
            }
        }

        private function peekPunct(string $p, int $ahead = 0): bool
        {
            return ($this->tokens[$this->pos + $ahead] ?? null) === ['p', $p];
        }

        private function acceptPunct(string $p): bool
        {
            if ($this->peekPunct($p)) {
                $this->pos++;
                return true;
            }
            return false;
        }

        private function expectPunct(string $p): void
        {
            if (!$this->acceptPunct($p)) {
                throw new \LogicException("TrlCoreTestDb: expected '{$p}', got " . json_encode($this->tokens[$this->pos] ?? null));
            }
        }

        private function identifier(): string
        {
            $t = $this->tokens[$this->pos] ?? null;
            if ($t === null || ($t[0] !== 'i' && $t[0] !== 'q')) {
                throw new \LogicException('TrlCoreTestDb: expected identifier, got ' . json_encode($t));
            }
            $this->pos++;
            return (string) $t[1];
        }

        private function number(): string
        {
            $t = $this->tokens[$this->pos] ?? null;
            if ($t === null || $t[0] !== 'n') {
                throw new \LogicException('TrlCoreTestDb: expected number, got ' . json_encode($t));
            }
            $this->pos++;
            return (string) $t[1];
        }

        // ------------------------------------------------------------ значения

        private function buildInsert(string $verb, string $table, array $data): string
        {
            return "{$verb} INTO `{$table}` (`" . implode('`, `', array_keys($data)) . '`) VALUES ('
                . implode(', ', array_map([self::class, 'literal'], array_values($data))) . ')';
        }

        private static function literal(mixed $v): string
        {
            if ($v === null) {
                return 'NULL';
            }
            if (is_bool($v)) {
                return $v ? '1' : '0';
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

        private static function normalize(mixed $v): ?string
        {
            return $v === null ? null : (string) $v;
        }

        private static function shape(array $row, $output): array|object
        {
            return match ($output) {
                ARRAY_A => $row,
                ARRAY_N => array_values($row),
                default => (object) $row,
            };
        }
    }
}
