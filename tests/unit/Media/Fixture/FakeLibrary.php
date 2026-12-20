<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media\Fixture;

use AsiaDevTeam\LandingBuilder\Media\LibraryInterface;

/**
 * Медиатека WordPress в памяти + настоящая временная папка uploads (файлы пишутся на диск).
 * sanitizeFileName() ведёт себя как ядро WordPress; пока фильтр cyr2lat не приостановлен
 * (withoutFilters), он «транслитерирует» кириллицу — так видно, что модуль его снимает.
 */
final class FakeLibrary implements LibraryInterface
{
    public string $base;

    public string $baseUrl = 'http://example.test/wp-content/uploads';

    /** @var array<int, array> */
    public array $atts = [];

    public int $nextId = 500;

    public bool $agent = true;

    /** @var array<string, array> url => ответ head() */
    public array $heads = [];

    /** @var list<string> */
    public array $headCalls = [];

    /** @var list<array> */
    public array $actions = [];

    /** @var list<int> */
    public array $primed = [];

    /** @var array<string, bool> */
    public array $editor = ['image/avif' => true, 'image/webp' => true, 'image/jpeg' => true, 'image/png' => true];

    public int $maxUpload = 20 * 1024 * 1024;

    public bool $cyr2latActive = true;

    /** @var list<string> */
    public array $suspendCalls = [];

    public function __construct()
    {
        $this->base = sys_get_temp_dir() . '/trl-media-test-' . bin2hex(random_bytes(5));
        mkdir($this->base . '/2026/12', 0777, true);
    }

    public function cleanup(): void
    {
        self::rmTree($this->base);
    }

    public static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) && !is_link($p) ? self::rmTree($p) : unlink($p);
        }
        rmdir($dir);
    }

    /** Добавить вложение-картинку; файл создаётся GD (настоящий JPEG/PNG нужного размера). */
    public function addImage(int $id, string $rel, int $w, int $h, string $mime = 'image/jpeg', bool $file = true, array $extra = []): array
    {
        $path = $this->base . '/' . $rel;
        if ($file) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, self::image($w, $h, $mime));
        }
        $this->atts[$id] = $extra + [
            'id' => $id,
            'mime' => $mime,
            'title' => 'Image ' . $id,
            'caption' => '',
            'description' => '',
            'alt' => 'Alt of ' . $id,
            'file' => $rel,
            'path' => $path,
            'url' => $this->baseUrl . '/' . $rel,
            'meta' => ['width' => $w, 'height' => $h, 'file' => $rel, 'sizes' => []],
            'original_path' => null,
            'date_gmt' => '2026-12-01 10:00:00',
            'modified_gmt' => '2026-12-01 10:00:00',
            'parent' => 0,
        ];
        return $this->atts[$id];
    }

    /** Настоящая картинка (GD): градиент, чтобы кодеры не схлопывали её. */
    public static function image(int $w, int $h, string $mime = 'image/jpeg'): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($x = 0; $x < $w; $x += 8) {
            imagefilledrectangle($im, $x, 0, $x + 7, $h - 1, (int) imagecolorallocate($im, intdiv($x * 255, max(1, $w)), 120, 200));
        }
        ob_start();
        match ($mime) {
            'image/png' => imagepng($im),
            'image/gif' => imagegif($im),
            'image/webp' => imagewebp($im),
            default => imagejpeg($im, null, 90),
        };
        return (string) ob_get_clean();
    }

    public function get(int $id): ?array
    {
        return $this->atts[$id] ?? null;
    }

    public function prime(array $ids): void
    {
        array_push($this->primed, ...$ids);
    }

    public function uploads(): array
    {
        return ['basedir' => $this->base, 'baseurl' => $this->baseUrl, 'path' => $this->base . '/2026/12', 'url' => $this->baseUrl . '/2026/12', 'subdir' => '/2026/12'];
    }

    public function sanitizeFileName(string $name): string
    {
        if ($this->cyr2latActive) {
            $name = (string) preg_replace('/[^\x00-\x7F]/u', 'x', $name);
        }
        $name = str_replace(['?', '[', ']', '/', '\\', '=', '<', '>', ':', ';', ',', "'", '"', '&', '$', '#', '*', '(', ')', '|', '~', '`', '!', '{', '}', '%', '+'], '', $name);
        $name = (string) preg_replace('/[\r\n\t -]+/', '-', $name);
        return trim($name, '.-_');
    }

    public function uniqueFileName(string $dir, string $name): string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $candidate = $name;
        for ($i = 1; file_exists($dir . '/' . $candidate); $i++) {
            $candidate = $base . '-' . $i . ($ext !== '' ? '.' . $ext : '');
        }
        return $candidate;
    }

    public function withoutFilters(string $hook, array $classPrefixes, callable $fn): array
    {
        $this->suspendCalls[] = $hook . ':' . implode(',', $classPrefixes);
        $prev = $this->cyr2latActive;
        $this->cyr2latActive = false;
        try {
            return [$fn(), ['CyrToLat\\Main::sanitize_filename']];
        } finally {
            $this->cyr2latActive = $prev;
        }
    }

    public function insert(string $absPath, array $data): int
    {
        $id = $this->nextId++;
        $rel = ltrim(substr($absPath, strlen($this->base)), '/');
        $this->atts[$id] = [
            'id' => $id,
            'mime' => $data['mime'],
            'title' => $data['title'],
            'caption' => $data['caption'] ?? '',
            'description' => $data['description'] ?? '',
            'alt' => '',
            'file' => $rel,
            'path' => $absPath,
            'url' => $this->baseUrl . '/' . $rel,
            'meta' => [],
            'original_path' => null,
            'date_gmt' => gmdate('Y-m-d H:i:s'),
            'modified_gmt' => gmdate('Y-m-d H:i:s'),
            'parent' => 0,
        ];
        return $id;
    }

    public function generateMeta(int $id, string $absPath, array $extra = [], bool $wpSizes = true): array
    {
        $meta = [];
        if ($wpSizes) {
            $info = @getimagesize($absPath);
            if (is_array($info)) {
                $meta = ['width' => $info[0], 'height' => $info[1], 'sizes' => []];
            }
        }
        $meta = $meta + $extra + ['file' => ltrim(substr($absPath, strlen($this->base)), '/'), 'filesize' => (int) filesize($absPath)];
        $this->atts[$id]['meta'] = $meta;
        return $meta;
    }

    public function updateFields(int $id, array $fields): void
    {
        foreach ($fields as $k => $v) {
            $this->atts[$id][$k] = (string) $v;
        }
    }

    public function setFile(int $id, string $absPath, string $mime): void
    {
        $rel = ltrim(substr($absPath, strlen($this->base)), '/');
        $this->atts[$id]['path'] = $absPath;
        $this->atts[$id]['file'] = $rel;
        $this->atts[$id]['url'] = $this->baseUrl . '/' . $rel;
        $this->atts[$id]['mime'] = $mime;
    }

    public function delete(int $id): bool
    {
        if (!isset($this->atts[$id])) {
            return false;
        }
        if (is_file($this->atts[$id]['path'])) {
            unlink($this->atts[$id]['path']);
        }
        unset($this->atts[$id]);
        return true;
    }

    public function deleteFiles(int $id, array $meta, string $absFile): void
    {
        if (is_file($absFile)) {
            unlink($absFile);
        }
    }

    public function head(string $url, int $timeout): array
    {
        $this->headCalls[] = $url;
        return $this->heads[$url] ?? ['status' => 200, 'content_type' => 'image/jpeg', 'length' => null, 'error' => null, 'elapsed_ms' => 3];
    }

    public function maxUploadSize(): int
    {
        return $this->maxUpload;
    }

    public function editorSupports(string $mime): bool
    {
        return $this->editor[$mime] ?? false;
    }

    public function isAgentContext(): bool
    {
        return $this->agent;
    }

    public function action(string $hook, mixed ...$args): void
    {
        $this->actions[] = [$hook, $args];
    }
}
