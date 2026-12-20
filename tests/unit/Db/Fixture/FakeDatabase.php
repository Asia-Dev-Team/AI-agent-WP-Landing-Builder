<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Db\Fixture;

use AsiaDevTeam\LandingBuilder\Db\Schema;

/**
 * Teaches the $wpdb stub to answer SHOW TABLES / SHOW [FULL] COLUMNS / SHOW INDEX as MySQL 8.4 would
 * for tables created from Schema (integer display width dropped, except tinyint(1); Collation — the
 * declared binary one or the table default for text, NULL for other types; Extra — STORED GENERATED,
 * auto_increment).
 */
final class FakeDatabase
{
    /**
     * @param list<string>                      $missingTables short names of tables that do not exist
     * @param callable(string, array): array|null $alterColumns  (short table name, columns rows) => rows
     * @param callable(string, array): array|null $alterIndexes  (short table name, index rows) => rows
     */
    public static function install(
        \TrlTestWpdb $db,
        Schema $schema,
        array $missingTables = [],
        ?callable $alterColumns = null,
        ?callable $alterIndexes = null,
    ): void {
        $byFull = array_flip($schema->tables());
        $exists = static fn (string $full): bool => isset($byFull[$full]) && !in_array($byFull[$full], $missingTables, true);

        $db->on("/^SHOW TABLES LIKE '(.+)'$/", static function (string $sql, array $m) use ($exists): ?string {
            $name = str_replace('\\', '', stripslashes($m[1]));
            return $exists($name) ? $name : null;
        });
        $db->on('/^SHOW (?:FULL )?COLUMNS FROM `([^`]+)`$/', static function (string $sql, array $m) use ($db, $schema, $byFull, $exists, $alterColumns): array {
            if (!$exists($m[1])) {
                return [];
            }
            $rows = [];
            foreach ($schema->definition($byFull[$m[1]])['columns'] as $column => $def) {
                $type = Schema::columnType($def);
                if ($type !== 'tinyint(1)') {
                    $type = (string) preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type);
                }
                $text = preg_match('/^(var)?char\(|text$/', $type) === 1;
                $extra = trim((Schema::isGenerated($def) ? 'STORED GENERATED' : '') . ' ' . (stripos($def, 'auto_increment') !== false ? 'auto_increment' : ''));
                $rows[] = [
                    'Field' => $column,
                    'Type' => $type,
                    'Collation' => Schema::binaryCollation($def) ?? ($text ? $db->collate : null),
                    'Null' => Schema::isNullable($def) ? 'YES' : 'NO',
                    'Key' => '',
                    'Default' => null,
                    'Extra' => $extra,
                ];
            }
            return $alterColumns ? $alterColumns($byFull[$m[1]], $rows) : $rows;
        });
        $db->on('/^SHOW INDEX FROM `([^`]+)`$/', static function (string $sql, array $m) use ($schema, $byFull, $exists, $alterIndexes): array {
            if (!$exists($m[1])) {
                return [];
            }
            $def = $schema->definition($byFull[$m[1]]);
            $keys = [['PRIMARY', 0, $def['primary']]];
            foreach ($def['unique'] as $name => $columns) {
                $keys[] = [$name, 0, $columns];
            }
            foreach ($def['keys'] as $name => $columns) {
                $keys[] = [$name, 1, $columns];
            }
            $rows = [];
            foreach ($keys as [$name, $nonUnique, $columns]) {
                foreach ($columns as $i => $column) {
                    $rows[] = ['Table' => $m[1], 'Non_unique' => $nonUnique, 'Key_name' => $name, 'Seq_in_index' => $i + 1, 'Column_name' => $column];
                }
            }
            return $alterIndexes ? $alterIndexes($byFull[$m[1]], $rows) : $rows;
        });
    }
}
