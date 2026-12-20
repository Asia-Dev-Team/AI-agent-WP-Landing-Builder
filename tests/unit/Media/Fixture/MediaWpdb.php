<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media\Fixture;

/**
 * $wpdb для тестов модуля медиа: SQL не исполняет (данные модуля — в MemoryMetaStore), но принимает
 * транзакции ядра (START TRANSACTION, SAVEPOINT, COMMIT…) и записывает журнал (insert в trl_log).
 */
final class MediaWpdb
{
    public string $prefix = 'wp_';
    public string $base_prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $options = 'wp_options';
    public string $termmeta = 'wp_termmeta';
    public string $charset = 'utf8mb4';
    public string $last_error = '';
    public int $insert_id = 0;

    /** @var list<string> */
    public array $queries = [];

    /** @var list<array{0: string, 1: array}> */
    public array $inserts = [];

    /** @var array<string, mixed> regex => ответ get_var/get_col/get_results */
    public array $answers = [];

    public function prepare($query, ...$args)
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return (string) preg_replace_callback('/%[sdf]/', static function (array $m) use ($args, &$i): string {
            $v = $args[$i++] ?? '';
            return $m[0] === '%s' ? "'" . addslashes((string) $v) . "'" : (string) (0 + $v);
        }, (string) $query);
    }

    public function get_charset_collate()
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
    }

    public function esc_like($text)
    {
        return addcslashes((string) $text, '_%\\');
    }

    public function query($query)
    {
        $this->queries[] = (string) $query;
        return 1;
    }

    private function answer(string $query): mixed
    {
        $this->queries[] = $query;
        foreach ($this->answers as $re => $v) {
            if (preg_match($re, $query) === 1) {
                return $v;
            }
        }
        return null;
    }

    public function get_var($query = null)
    {
        if (str_contains((string) $query, 'CONNECTION_ID()')) {
            return '1';
        }
        return $this->answer((string) $query);
    }

    public function get_col($query = null)
    {
        return (array) ($this->answer((string) $query) ?? []);
    }

    public function get_results($query = null, $output = null)
    {
        return (array) ($this->answer((string) $query) ?? []);
    }

    public function get_row($query = null, $output = null)
    {
        $v = $this->answer((string) $query);
        return is_array($v) ? $v : null;
    }

    public function insert($table, $data, $format = null)
    {
        $this->inserts[] = [(string) $table, (array) $data];
        return 1;
    }

    /** @return list<array> строки журнала trl_log */
    public function audit(): array
    {
        return array_values(array_map(static fn (array $i): array => $i[1], array_filter($this->inserts, static fn (array $i): bool => $i[0] === 'wp_trl_log')));
    }
}
