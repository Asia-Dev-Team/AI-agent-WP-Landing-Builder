<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Media\Uploader;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\FakeLibrary;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaTestCase;

/**
 * Загрузка и замена файлов (загрузка, имя файла до загрузки, привязка к проекту; безопасная
 * обработка SVG и медиа): тип по содержимому, имя без транслитерации cyr2lat, санитайзер SVG до записи,
 * ограничения, принадлежность модулю, журнал, проверка без сохранения.
 */
#[CoversClass(Uploader::class)]
final class UploaderTest extends MediaTestCase
{
    private function uploader(): Uploader
    {
        return new Uploader($this->lib, $this->store, $this->derivatives(), fn (): array => $this->settings(), fn (string $p): bool => $this->store->projectExists($p));
    }

    private static function code(callable $fn): array
    {
        try {
            $fn();
        } catch (TrlException $e) {
            return [$e->errorCode, $e->errors[0]['reason'] ?? null, $e->errors[0]['path'] ?? null, $e->status()];
        }
        self::fail('expected TrlException');
    }

    public function testUploadPngWithCyrillicNameAndProject(): void
    {
        $png = FakeLibrary::image(640, 480, 'image/png');
        $r = $this->uploader()->upload(['bytes' => $png, 'name' => 'upload.png'], ['filename' => 'Пляж Ката', 'project_id' => 'prj_a', 'alt' => 'Пляж', 'focal' => ['x' => 0.3, 'y' => 0.6], 'external_id' => 'ext-1', 'note' => 'n'], false);
        self::assertSame('created', $r['status']);
        $id = $r['id'];
        $att = $this->lib->atts[$id];
        self::assertSame('2026/12/Пляж-Ката.png', $att['file']);
        self::assertSame('Пляж-Ката.png', $r['info']['filename']);
        self::assertSame(['CyrToLat\\Main::sanitize_filename'], $r['info']['suspended_filters']);
        self::assertSame(['sanitize_file_name:CyrToLat\\'], $this->lib->suspendCalls);
        self::assertSame($png, file_get_contents($att['path']));
        self::assertSame(['image/png', 'Пляж Ката', 'Пляж', 640, 480], [$att['mime'], $att['title'], $att['alt'], $att['meta']['width'], $att['meta']['height']]);
        $row = $this->store->rows[$id];
        self::assertTrue($row['owned']);
        self::assertSame([hash('sha256', $png), 'upload.png', 'ext-1', [0.3, 0.6], 1], [$row['sha256'], $row['original_name'], $row['external_id'], $row['focal'], $row['revision']]);
        self::assertSame(['prj_a'], $this->store->bindings[$id]);
        $audit = $this->db->audit();
        self::assertSame(['media.upload', 'media', (string) $id, 'n'], [$audit[0]['action'], $audit[0]['entity_type'], $audit[0]['entity_id'], $audit[0]['note']]);
        // the same name again gets a suffix, never overwrites
        $r2 = $this->uploader()->upload(['bytes' => $png, 'name' => 'x.png'], ['filename' => 'Пляж Ката.png'], false);
        self::assertSame('2026/12/Пляж-Ката-1.png', $this->lib->atts[$r2['id']]['file']);
    }

    public function testTransliterationWhenPreserveIsOff(): void
    {
        $this->overrides['preserve_filename'] = false;
        $r = $this->uploader()->upload(['bytes' => FakeLibrary::image(10, 10, 'image/png'), 'name' => 'Фото.png'], [], false);
        self::assertSame('xxxx.png', $r['info']['filename']);
        self::assertSame([], $this->lib->suspendCalls);
    }

    public function testSvgIsSanitizedBeforeWriting(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 16" onload="alert(1)"><script>alert(1)</script><rect width="32" height="16"/></svg>';
        $r = $this->uploader()->upload(['bytes' => $svg, 'name' => 'logo.svg'], [], false);
        $att = $this->lib->atts[$r['id']];
        $stored = (string) file_get_contents($att['path']);
        self::assertStringNotContainsString('script', $stored);
        self::assertStringNotContainsString('onload', $stored);
        self::assertStringContainsString('<rect width="32" height="16"/>', $stored);
        self::assertSame(['image/svg+xml', 32, 16], [$att['mime'], $att['meta']['width'], $att['meta']['height']]);
        self::assertNotEmpty($r['info']['sanitized']);
        self::assertSame(hash('sha256', $stored), $this->store->rows[$r['id']]['sha256']);
    }

    public function testRejectedSvg(): void
    {
        self::assertSame(['trl_media_svg_rejected', 'doctype', '/file', 422], self::code(fn () => $this->uploader()->upload(['bytes' => '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>', 'name' => 'x.svg'], [], false)));
        self::assertSame([], glob($this->lib->base . '/2026/12/*'));
    }

    public function testTypeChecks(): void
    {
        self::assertSame(['trl_media_unsupported_type', 'unknown_type', '/file', 415], self::code(fn () => $this->uploader()->upload(['bytes' => "<?php echo 1;", 'name' => 'x.jpg'], [], false)));
        self::assertSame(['trl_media_invalid_file', 'undecodable', '/file', 422], self::code(fn () => $this->uploader()->upload(['bytes' => "GIF89a\x10\x00\x10\x00<?php system(\$_GET['c']); ?>", 'name' => 'x.gif'], [], false)));
        $this->overrides['upload_types'] = ['jpeg', 'png'];
        self::assertSame(['trl_media_unsupported_type', 'type_disabled', '/file', 415], self::code(fn () => $this->uploader()->upload(['bytes' => '%PDF-1.4 x', 'name' => 'a.pdf'], [], false)));
        self::assertSame(['trl_media_bad_filename', 'extension_mismatch', '/filename', 422], self::code(fn () => $this->uploader()->upload(['bytes' => FakeLibrary::image(10, 10, 'image/png'), 'name' => 'x'], ['filename' => 'photo.jpg'], false)));
        self::assertSame(['trl_media_no_file', 'empty', '/file', 400], self::code(fn () => $this->uploader()->upload(['bytes' => '', 'name' => 'x.gif'], [], false)));
    }

    public function testLimits(): void
    {
        $this->lib->maxUpload = 1000;
        self::assertSame(['trl_media_too_large', 'bytes', '/file', 413], self::code(fn () => $this->uploader()->upload(['bytes' => FakeLibrary::image(400, 400, 'image/png'), 'name' => 'x.png'], [], false)));
        $this->lib->maxUpload = 20 * 1024 * 1024;
        $this->overrides['max_pixels'] = 100;
        self::assertSame(['trl_media_too_large', 'pixels', '/file', 413], self::code(fn () => $this->uploader()->upload(['bytes' => FakeLibrary::image(20, 20, 'image/png'), 'name' => 'x.png'], [], false)));
    }

    public function testProjectExternalIdDedupeAndDryRun(): void
    {
        $png = FakeLibrary::image(30, 30, 'image/png');
        self::assertSame(['trl_validation_failed', 'project_not_found', '/project_id', 422], self::code(fn () => $this->uploader()->upload(['bytes' => $png, 'name' => 'a.png'], ['project_id' => 'prj_zzz'], false)));
        $dry = $this->uploader()->upload(['bytes' => $png, 'name' => 'a.png'], ['project_id' => 'prj_a'], true);
        self::assertSame(['dry_run', null, 'a.png'], [$dry['status'], $dry['id'], $dry['info']['requested_filename']]);
        self::assertSame([], $this->lib->atts);
        self::assertSame([], glob($this->lib->base . '/2026/12/*'));

        self::assertSame(['trl_validation_failed', 'static_extension', '/external_id', 422], self::code(fn () => $this->uploader()->upload(['bytes' => $png, 'name' => 'a.png'], ['external_id' => 'logo.png'], false)), 'nginx answers …/by-external/logo.png itself');
        $first = $this->uploader()->upload(['bytes' => $png, 'name' => 'a.png'], ['external_id' => 'ext-9'], false);
        self::assertSame(['trl_conflict', 'duplicate', '/external_id', 409], self::code(fn () => $this->uploader()->upload(['bytes' => $png, 'name' => 'b.png'], ['external_id' => 'ext-9'], false)));
        $again = $this->uploader()->upload(['bytes' => $png, 'name' => 'b.png'], ['dedupe' => true, 'project_id' => 'prj_b'], false);
        self::assertSame(['deduplicated', $first['id']], [$again['status'], $again['id']]);
        self::assertSame(['prj_b'], $this->store->bindings[$first['id']]);
        self::assertCount(1, glob($this->lib->base . '/2026/12/*'));
    }

    public function testReplace(): void
    {
        $r = $this->uploader()->upload(['bytes' => FakeLibrary::image(100, 50, 'image/png'), 'name' => 'card.png'], [], false);
        $id = $r['id'];
        $oldPath = $this->lib->atts[$id]['path'];
        $new = FakeLibrary::image(200, 100, 'image/jpeg');
        $res = $this->uploader()->replace($this->lib->atts[$id], ['bytes' => $new, 'name' => 'new.jpg'], [], false);
        self::assertSame('replaced', $res['status']);
        $att = $this->lib->atts[$id];
        self::assertSame(['2026/12/card.jpg', 'image/jpeg', 200], [$att['file'], $att['mime'], $att['meta']['width']]);
        self::assertSame(hash('sha256', $new), $this->store->rows[$id]['sha256']);
        self::assertSame(2, $this->store->rows[$id]['revision']);
        self::assertFileExists($oldPath, 'old files stay unless delete_old');
        self::assertSame('media.replace', $this->db->audit()[1]['action']);

        $res = $this->uploader()->replace($this->lib->atts[$id], ['bytes' => FakeLibrary::image(20, 10, 'image/webp'), 'name' => ''], ['filename' => 'v3', 'delete_old' => true], false);
        self::assertSame('2026/12/v3.webp', $this->lib->atts[$id]['file']);
        self::assertTrue($res['info']['old_files_deleted']);
        self::assertFileDoesNotExist($this->lib->base . '/2026/12/card.jpg');

        self::assertSame(['trl_validation_failed', 'kind_mismatch', '/file', 422], self::code(fn () => $this->uploader()->replace($this->lib->atts[$id], ['bytes' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'name' => 'x.svg'], [], false)));
        $dry = $this->uploader()->replace($this->lib->atts[$id], ['bytes' => FakeLibrary::image(20, 10, 'image/png'), 'name' => ''], [], true);
        self::assertSame('dry_run', $dry['status']);
        self::assertSame('2026/12/v3.webp', $this->lib->atts[$id]['file']);
    }
}
