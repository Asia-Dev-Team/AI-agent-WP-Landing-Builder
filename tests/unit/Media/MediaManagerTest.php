<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Media\Checker;
use AsiaDevTeam\LandingBuilder\Media\ImageRenderer;
use AsiaDevTeam\LandingBuilder\Media\MediaManager;
use AsiaDevTeam\LandingBuilder\Media\Uploader;
use AsiaDevTeam\LandingBuilder\Media\UsageFinder;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\FakeLibrary;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaTestCase;

/**
 * Операции API медиа: правка полей только своих и не используемых сайтом вложений, точка фокуса и
 * external_id — у любых; безопасное удаление; привязка к проектам; использование; проверка; производные.
 */
#[CoversClass(MediaManager::class)]
#[CoversClass(UsageFinder::class)]
#[CoversClass(Checker::class)]
final class MediaManagerTest extends MediaTestCase
{
    /** @var list<array> */
    private array $jobs = [];

    private function manager(): MediaManager
    {
        $d = $this->derivatives();
        $svc = $this->service($d);
        $settings = fn (): array => $this->settings();
        $usage = new UsageFinder($this->store, static fn () => null, $settings);
        $exists = fn (string $p): bool => $this->store->projectExists($p);
        return new MediaManager(
            $this->lib, $this->store, $svc, $d, new ImageRenderer($d, $settings),
            new Uploader($this->lib, $this->store, $d, $settings, $exists),
            $usage, new Checker($this->lib, $d, $settings), $this->schemas,
            static fn () => null,
            function (string $type, array $params): array {
                $this->jobs[] = [$type, $params];
                return ['id' => 'job_1', 'type' => $type];
            },
            static fn (): ?array => ['id' => 'job_d'],
            $exists,
            $settings,
        );
    }

    private function owned(int $w = 300, int $h = 200): int
    {
        return $this->manager()->upload(['bytes' => FakeLibrary::image($w, $h, 'image/png'), 'name' => 'card.png'], [], false)['id'];
    }

    private static function code(callable $fn): array
    {
        try {
            $fn();
        } catch (TrlException $e) {
            return [$e->errorCode, $e->errors[0]['reason'] ?? null];
        }
        self::fail('expected TrlException');
    }

    public function testEntity(): void
    {
        $id = $this->owned();
        $e = $this->manager()->entity($id);
        self::assertSame([$id, 'card · ' . $id, 1, 'image', 'image/png', true, 300, 200], [$e['id'], $e['title'], $e['revision'], $e['kind'], $e['mime'], $e['owned'], $e['width'], $e['height']]);
        self::assertSame(['alt' => '', 'title' => 'card', 'caption' => '', 'description' => ''], $e['fields']);
        self::assertSame(['landings' => 0, 'versions' => 0], $e['usage']);
        self::assertSame([], $e['derivatives']);
        self::assertTrue($e['local_file']);
        self::assertSame(['trl_media_not_found', null], self::code(fn () => $this->manager()->entity(404)));
    }

    public function testPatchOwnedFields(): void
    {
        $id = $this->owned();
        $e = $this->manager()->patch($id, ['alt' => 'Новый alt', 'caption' => 'c', 'focal' => ['x' => 0.1, 'y' => 0.9]], false, 1, false, 'why');
        self::assertSame(['Новый alt', 'c'], [$this->lib->atts[$id]['alt'], $this->lib->atts[$id]['caption']]);
        self::assertSame(['Новый alt', 'c', 2], [$e['fields']['alt'], $e['fields']['caption'], $e['revision']]);
        self::assertSame(['x' => 0.1, 'y' => 0.9], $e['focal']);
        $audit = $this->db->audit();
        self::assertSame(['media.update', 1, 2, 'why'], [$audit[1]['action'], $audit[1]['revision_before'], $audit[1]['revision_after'], $audit[1]['note']]);
        // JSON Patch
        $this->manager()->patch($id, [['op' => 'replace', 'path' => '/title', 'value' => 'T2'], ['op' => 'remove', 'path' => '/focal']], true, 2, false, null);
        self::assertSame(['T2', null], [$this->lib->atts[$id]['title'], $this->store->rows[$id]['focal']]);
        // stale revision
        self::assertSame('trl_revision_conflict', self::code(fn () => $this->manager()->patch($id, ['alt' => 'x'], false, 1, false, null))[0]);
        // dry run changes nothing
        $dry = $this->manager()->patch($id, ['alt' => 'dry'], false, 3, true, null);
        self::assertSame(['dry', true], [$dry['fields']['alt'], $dry['dry_run']]);
        self::assertSame('Новый alt', $this->lib->atts[$id]['alt']);
        // schema
        self::assertSame(['trl_validation_failed', 'additionalProperties'], self::code(fn () => $this->manager()->patch($id, ['url' => 'x'], false, 3, false, null)));
    }

    public function testForeignAttachmentFieldsAreProtected(): void
    {
        $this->lib->addImage(10, '2026/12/site.jpg', 300, 200);
        self::assertSame(['trl_media_not_owned', 'not_owned'], self::code(fn () => $this->manager()->patch(10, ['alt' => 'x'], false, 0, false, null)));
        self::assertSame(['trl_validation_failed', 'static_extension'], array_slice(self::code(fn () => $this->manager()->patch(10, ['external_id' => 'site.jpg'], false, 0, false, null)), 0, 2));
        $e = $this->manager()->patch(10, ['focal' => ['x' => 0.5, 'y' => 0.2], 'external_id' => 'ext-10'], false, 0, false, null);
        self::assertSame([['x' => 0.5, 'y' => 0.2], 'ext-10', 1], [$e['focal'], $e['external_id'], $e['revision']]);
        self::assertSame('Alt of 10', $this->lib->atts[10]['alt']);
        self::assertSame(10, $this->manager()->byExternal('ext-10')['id']);
    }

    public function testFieldsOfOwnedAttachmentUsedBySiteAreProtected(): void
    {
        $id = $this->owned();
        $this->db->answers["/meta_key = '_thumbnail_id'/"] = ['77'];
        [$code, $reason] = self::code(fn () => $this->manager()->patch($id, ['alt' => 'x'], false, 1, false, null));
        self::assertSame(['trl_dependency_conflict', 'used_by_site'], [$code, $reason]);
    }

    public function testDelete(): void
    {
        $this->lib->addImage(10, '2026/12/site.jpg', 300, 200);
        self::assertSame(['trl_media_not_owned', 'not_owned'], self::code(fn () => $this->manager()->delete(10, false, null)));

        $id = $this->owned();
        $this->store->deps[] = ['from_type' => 'landing', 'from_id' => 'lnd_1', 'to_id' => $id, 'context' => '/tree/nodes/hero/content/image'];
        try {
            $this->manager()->delete($id, false, null);
            self::fail('expected conflict');
        } catch (TrlException $e) {
            self::assertSame('trl_dependency_conflict', $e->errorCode);
            self::assertSame(['/tree/nodes/hero/content/image', 'lnd_1', 'working_copy'], [$e->errors[0]['path'], $e->errors[0]['entity_id'], $e->errors[0]['reason']]);
        }
        $this->store->deps = [];
        $path = $this->lib->atts[$id]['path'];
        $dry = $this->manager()->delete($id, true, null);
        self::assertSame([false, true], [$dry['deleted'], $dry['deletable']]);
        self::assertFileExists($path);
        // derivatives exist, then go with the attachment
        $this->manager()->makeDerivatives($id, ['variants' => [['width' => 100, 'format' => 'webp']]], false);
        $res = $this->manager()->delete($id, false, 'cleanup');
        self::assertSame([true, 1, $id], [$res['deleted'], $res['derivatives_deleted'], $res['id']]);
        self::assertFileDoesNotExist($path);
        self::assertArrayNotHasKey($id, $this->store->rows);
        self::assertSame('media.delete', $this->db->audit()[count($this->db->audit()) - 1]['action']);
    }

    public function testDeleteNeedsScanWhenManyPostsChanged(): void
    {
        $id = $this->owned();
        $this->db->answers['/SELECT COUNT\(\*\) FROM wp_posts/'] = '999999';
        self::assertSame(['trl_media_scan_required', 'scan_required'], self::code(fn () => $this->manager()->delete($id, false, null)));
        // a fresh full scan counts
        $this->store->rows[$id]['usage_scan'] = ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'file' => $this->lib->atts[$id]['file'], 'found' => []];
        self::assertTrue($this->manager()->delete($id, true, null)['deletable']);
        $this->store->rows[$id]['usage_scan']['found'] = [['id' => 5, 'type' => 'post']];
        self::assertSame(['trl_dependency_conflict', 'used_by_site'], self::code(fn () => $this->manager()->delete($id, true, null)));
    }

    public function testUsageReportAndDeepScan(): void
    {
        $id = $this->owned();
        $this->store->deps[] = ['from_type' => 'landing', 'from_id' => 'lnd_1', 'to_id' => $id, 'context' => '/seo/og/image'];
        $u = $this->manager()->usageReport($id, true);
        self::assertSame('lnd_1', $u['builder']['working'][0]['landing_id']);
        self::assertSame(['/seo/og/image'], $u['builder']['working'][0]['contexts']);
        self::assertFalse($u['deletable']);
        self::assertTrue($u['site']['complete']);
        self::assertSame([['media.usage-scan', ['attachments' => [$id]]]], $this->jobs);
    }

    public function testProjects(): void
    {
        $id = $this->owned();
        $b = $this->manager()->bind($id, 'prj_a', null);
        self::assertSame([true, ['prj_a']], [$b['changed'], $b['projects']]);
        self::assertFalse($this->manager()->bind($id, 'prj_a', null)['changed']);
        self::assertSame(['trl_validation_failed', 'project_not_found'], self::code(fn () => $this->manager()->bind($id, 'prj_x', null)));
        $u = $this->manager()->unbind($id, 'prj_a', null);
        self::assertSame(['prj_a', []], [$u['id'], $u['projects']]);
        self::assertSame(['trl_not_found', 'not_bound'], self::code(fn () => $this->manager()->unbind($id, 'prj_a', null)));
    }

    public function testCheck(): void
    {
        $id = $this->owned();
        $c = $this->manager()->check($id);
        self::assertTrue($c['ok']);
        self::assertTrue($c['file']['sha256_matches']);
        self::assertSame(200, $c['url']['status']);
        file_put_contents($this->lib->atts[$id]['path'], 'changed');
        $this->lib->heads[$this->lib->atts[$id]['url']] = ['status' => 404, 'content_type' => 'text/html', 'length' => null, 'error' => null, 'elapsed_ms' => 2];
        $c = $this->manager()->check($id);
        self::assertFalse($c['ok']);
        self::assertSame(['content_changed', 'url_unavailable'], $c['problems']);
        unlink($this->lib->atts[$id]['path']);
        self::assertSame(['file_missing', 'url_unavailable'], $this->manager()->check($id)['problems']);
        self::assertNull($this->manager()->check($id, false)['url']['ok']);
    }

    public function testMakeDerivatives(): void
    {
        $id = $this->owned(1000, 500);
        $r = $this->manager()->makeDerivatives($id, ['variants' => [['width' => 400, 'height' => 400, 'format' => 'jpeg', 'quality' => 70], ['width' => 500]], 'budget_seconds' => 10], false);
        self::assertSame(0, $r['pending']);
        $dims = array_map(static fn (array $d): string => $d['width'] . 'x' . $d['height'] . ' ' . $d['mime'], $r['derivatives']);
        self::assertSame(['400x400 image/jpeg', '500x250 image/avif', '500x250 image/webp', '500x250 image/png'], $dims);
        $forRef = $this->manager()->makeDerivatives($id, ['for_ref' => ['crop' => ['aspect' => '1:1'], 'widths' => [200]]], true);
        self::assertTrue($forRef['dry_run']);
        self::assertContains('200x200 image/avif', array_map(static fn (array $d): string => $d['width'] . 'x' . $d['height'] . ' ' . $d['mime'], $forRef['derivatives']));
        self::assertSame(['trl_validation_failed', 'enum'], self::code(fn () => $this->manager()->makeDerivatives($id, ['variants' => [['format' => 'gif']]], false)));
        $this->engine->formats = ['image/webp', 'image/jpeg', 'image/png'];   // a server without AVIF
        self::assertSame(['trl_media_format_unsupported', 'format_unsupported'], self::code(fn () => $this->manager()->makeDerivatives($id, ['variants' => [['format' => 'avif']]], false)));
        $auto = $this->manager()->makeDerivatives($id, ['variants' => [['width' => 300]]], true);
        self::assertSame(['image/webp', 'image/png'], array_column($auto['derivatives'], 'mime'), 'auto skips formats the server cannot write');
    }

    public function testMakeDerivativesRefusals(): void
    {
        $this->lib->addImage(10, '2026/12/remote.jpg', 300, 200, 'image/jpeg', false);
        self::assertSame(['trl_media_file_missing', 'file_missing'], self::code(fn () => $this->manager()->makeDerivatives(10, ['variants' => [['width' => 10]]], false)));
        $this->lib->addImage(11, '2026/12/i.svg', 1, 1, 'image/svg+xml', false);
        self::assertSame(['trl_media_not_image', 'not_raster'], self::code(fn () => $this->manager()->makeDerivatives(11, [], false)));
    }

    public function testReplaceOnlyOwnedAndReportsAffected(): void
    {
        $this->lib->addImage(10, '2026/12/site.jpg', 300, 200);
        self::assertSame(['trl_media_not_owned', 'not_owned'], self::code(fn () => $this->manager()->replace(10, ['bytes' => FakeLibrary::image(10, 10), 'name' => 'a.jpg'], [], false)));
        $id = $this->owned();
        $this->store->deps[] = ['from_type' => 'landing', 'from_id' => 'lnd_7', 'to_id' => $id, 'context' => '/tree'];
        $r = $this->manager()->replace($id, ['bytes' => FakeLibrary::image(60, 30, 'image/png'), 'name' => 'z.png'], [], false);
        self::assertSame('replaced', $r['status']);
        self::assertSame('lnd_7', $r['affected']['working'][0]['landing_id']);
        self::assertSame('trl_media_changed', $this->lib->actions[0][0]);
        self::assertSame(60, $r['width']);
    }

    public function testFormats(): void
    {
        $f = $this->manager()->formats();
        self::assertSame(['avif' => true, 'webp' => true, 'jpeg' => true, 'png' => true], $f['derivative_formats']);
        self::assertSame(['avif', 'webp'], $f['picture_formats']);
        self::assertSame(20 * 1024 * 1024, $f['max_upload_bytes']);
        self::assertContains('svg', array_column($f['uploads'], 'kind'));
    }
}
