<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use AsiaDevTeam\LandingBuilder\Media\Derivatives;
use AsiaDevTeam\LandingBuilder\Media\Engine\ImagickEngine;
use AsiaDevTeam\LandingBuilder\Media\Jobs\CleanupJob;
use AsiaDevTeam\LandingBuilder\Media\Jobs\DerivativesJob;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\FakeEngine;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\FakeLibrary;
use AsiaDevTeam\LandingBuilder\Tests\Media\Fixture\MediaTestCase;

/**
 * Производные изображения: детерминированные имена, генерация в пределах бюджета, очередь
 * длительной операции, ошибки, блокировка, удаление; настоящий Imagick — AVIF/WebP/JPEG, кадрирование,
 * удаление метаданных, оригинал не меняется.
 */
#[CoversClass(Derivatives::class)]
#[CoversClass(ImagickEngine::class)]
#[CoversClass(DerivativesJob::class)]
#[CoversClass(CleanupJob::class)]
final class DerivativesTest extends MediaTestCase
{
    public function testSpecIsDeterministic(): void
    {
        $d = $this->derivatives();
        $a = $d->spec(10, 'fp1', [0, 0, 100, 50], 50, 25, 'image/webp', 80);
        self::assertSame($a, $d->spec(10, 'fp1', [0, 0, 100, 50], 50, 25, 'image/webp', 80));
        self::assertMatchesRegularExpression('#^trl/derivatives/10/[0-9a-f]{20}\.webp$#', $a['file']);
        self::assertSame($this->lib->base . '/' . $a['file'], $a['path']);
        self::assertSame('http://example.test/wp-content/uploads/' . $a['file'], $a['url']);
        foreach ([['fp2', [0, 0, 100, 50], 50, 'image/webp', 80], ['fp1', [1, 0, 99, 50], 50, 'image/webp', 80], ['fp1', [0, 0, 100, 50], 40, 'image/webp', 80], ['fp1', [0, 0, 100, 50], 50, 'image/avif', 80], ['fp1', [0, 0, 100, 50], 50, 'image/webp', 81]] as [$fp, $crop, $w, $mime, $q]) {
            self::assertNotSame($a['key'], $d->spec(10, $fp, $crop, $w, 25, $mime, $q)['key']);
        }
        self::assertSame(0, $d->spec(10, 'fp1', [0, 0, 1, 1], 1, 1, 'image/png', 50)['q'], 'PNG has no quality');
        $this->expectException(\InvalidArgumentException::class);
        $d->spec(10, 'fp1', [0, 0, 1, 1], 1, 1, 'image/gif', 50);
    }

    public function testSourceFingerprintChangesWithTheFile(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $d = $this->derivatives();
        $fp = $d->source($att)['fp'];
        file_put_contents($att['path'], FakeLibrary::image(301, 200));
        touch($att['path'], time() + 60);
        $d->forget(10);
        clearstatcache();
        self::assertNotSame($fp, $d->source($att)['fp']);
        self::assertFalse($d->source(['meta' => ['width' => 1, 'height' => 1]] + $this->lib->addImage(11, '2026/12/x.svg', 1, 1, 'image/svg+xml', false)));
    }

    public function testEnsureGeneratesWithinDeadlineOrQueues(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $d = $this->derivatives();
        $fp = $d->source($att)['fp'];
        $s1 = $d->spec(10, $fp, [0, 0, 300, 200], 150, 100, 'image/webp', 80);
        $s2 = $d->spec(10, $fp, [0, 0, 300, 200], 150, 100, 'image/avif', 60);
        self::assertSame([$s1['key'] => false], $d->ensure([$s1], null));
        self::assertSame('pending', $this->store->rows[10]['derivatives'][$s1['key']]['status']);
        self::assertSame(1, $this->jobEnsured);
        $have = $d->ensure([$s1, $s2], microtime(true) + 10);
        self::assertSame([$s1['key'] => true, $s2['key'] => true], $have);
        self::assertFileExists($s1['path']);
        self::assertSame('ready', $this->store->rows[10]['derivatives'][$s1['key']]['status']);
        self::assertSame(0, $this->store->rows[10]['pending']);
        self::assertSame('2026/12/a.jpg', $this->lib->atts[10]['file'], 'the attachment is not touched');
    }

    public function testFailureIsRecordedNotQueued(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $d = $this->derivatives([new FakeEngine(failWith: 'boom')]);
        $s = $d->spec(10, $d->source($att)['fp'], [0, 0, 300, 200], 100, 67, 'image/webp', 80);
        self::assertSame([$s['key'] => false], $d->ensure([$s], microtime(true) + 5));
        self::assertSame(['failed', 'boom'], [$this->store->rows[10]['derivatives'][$s['key']]['status'], $this->store->rows[10]['derivatives'][$s['key']]['error']]);
        self::assertSame(0, $this->jobEnsured);
    }

    public function testLockedFolderIsSkippedAndQueued(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $d = $this->derivatives();
        $s = $d->spec(10, $d->source($att)['fp'], [0, 0, 300, 200], 100, 67, 'image/webp', 80);
        mkdir(dirname($s['path']), 0777, true);
        $other = fopen(dirname($s['path']) . '/.lock', 'c');
        self::assertTrue(flock($other, LOCK_EX));
        try {
            self::assertSame([$s['key'] => false], $d->ensure([$s], microtime(true) + 5));
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
        self::assertSame([], $this->engine->rendered);
        self::assertSame('pending', $this->store->rows[10]['derivatives'][$s['key']]['status']);
    }

    public function testQueueIsProcessedByTheJob(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $d = $this->derivatives();
        $fp = $d->source($att)['fp'];
        $good = $d->spec(10, $fp, [0, 0, 300, 200], 120, 80, 'image/webp', 80);
        $stale = $d->spec(10, 'oldfp', [0, 0, 300, 200], 120, 80, 'image/avif', 60);
        $d->ensure([$good, $stale], null);
        self::assertSame(2, $this->store->pendingTotal());
        $job = new DerivativesJob($d, $this->store, $this->lib);
        $state = $job->start([], 'job_test');
        self::assertSame(2, $state['total']);
        $state = $job->step([], $state, microtime(true) + 5, 'job_test');
        self::assertTrue($state['finished']);
        self::assertFalse($state['failed']);
        self::assertSame(1, $state['result']['generated']);
        self::assertFileExists($good['path']);
        self::assertArrayNotHasKey($stale['key'], $this->store->rows[10]['derivatives'], 'stale request dropped');
        self::assertSame([['trl_media_derivatives_ready', [[10]]]], $this->lib->actions);
    }

    public function testDeleteAllAndCleanupJob(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $att2 = $this->lib->addImage(11, '2026/12/b.jpg', 300, 200);
        $d = $this->derivatives();
        $s10 = $d->spec(10, $d->source($att)['fp'], [0, 0, 300, 200], 100, 67, 'image/webp', 80);
        $s11 = $d->spec(11, $d->source($att2)['fp'], [0, 0, 300, 200], 100, 67, 'image/webp', 80);
        $d->ensure([$s10, $s11], microtime(true) + 5);
        $this->store->deps[] = ['from_type' => 'landing', 'from_id' => 'lnd_1', 'to_id' => 11, 'context' => '/tree'];

        $job = new CleanupJob($d, $this->store, $this->lib);
        $report = $job->step(['report_only' => true], $job->start([], 'j'), microtime(true) + 5, 'j');
        self::assertSame([10], $report['result']['removed_attachments']);
        self::assertFileExists($s10['path'], 'report only');

        $done = $job->step([], $job->start([], 'j'), microtime(true) + 5, 'j');
        self::assertSame(1, $done['result']['files_removed']);
        self::assertFileDoesNotExist($s10['path']);
        self::assertDirectoryDoesNotExist(dirname($s10['path']));
        self::assertFileExists($s11['path'], 'used attachment kept');
        self::assertSame([], $this->store->rows[10]['derivatives']);
        self::assertSame(0, $d->deleteAll(999));
    }

    public function testListFor(): void
    {
        $att = $this->lib->addImage(10, '2026/12/a.jpg', 300, 200);
        $d = $this->derivatives();
        $s = $d->spec(10, $d->source($att)['fp'], [0, 0, 300, 200], 100, 67, 'image/webp', 80);
        $d->ensure([$s], microtime(true) + 5);
        $list = $d->listFor($att, $this->store->rows[10]['derivatives']);
        self::assertCount(1, $list);
        self::assertSame([100, 67, 'image/webp', 'ready', true, false], [$list[0]['width'], $list[0]['height'], $list[0]['mime'], $list[0]['status'], $list[0]['exists'], $list[0]['stale']]);
        self::assertSame($s['url'], $list[0]['url']);
    }

    public function testBudgetByContext(): void
    {
        $d = $this->derivatives();
        self::assertNotNull($d->requestDeadline());
        $this->lib->agent = false;
        self::assertNull($this->derivatives()->requestDeadline(), 'visitors: no generation by default');
        $this->overrides['public_generate_seconds'] = 2;
        self::assertNotNull($this->derivatives()->requestDeadline());
    }

    #[RequiresPhpExtension('imagick')]
    public function testImagickMakesRealDerivatives(): void
    {
        $src = new \Imagick();
        $src->newPseudoImage(1200, 800, 'gradient:red-blue');
        $src->setImageFormat('JPEG');
        $src->commentImage('SECRET-CAMERA-DATA');
        $path = $this->lib->base . '/2026/12/real.jpg';
        file_put_contents($path, $src->getImageBlob());
        $before = hash_file('sha256', $path);
        $att = $this->lib->addImage(40, '2026/12/real.jpg', 1200, 800, 'image/jpeg', false);
        $engine = new ImagickEngine();
        $d = $this->derivatives([$engine]);
        $fp = $d->source($att)['fp'];
        $specs = [];
        foreach (['image/avif', 'image/webp', 'image/jpeg', 'image/png'] as $mime) {
            if ($engine->supports($mime)) {
                $specs[$mime] = $d->spec(40, $fp, [200, 0, 800, 800], 400, 400, $mime, 70);
            }
        }
        self::assertArrayHasKey('image/webp', $specs);
        $have = $d->ensure(array_values($specs), microtime(true) + 30);
        foreach ($specs as $mime => $s) {
            self::assertTrue($have[$s['key']], $mime);
            $info = getimagesize($s['path']);
            self::assertSame([400, 400], [$info[0], $info[1]], $mime);
            if ($mime !== 'image/avif' || defined('IMAGETYPE_AVIF')) {
                self::assertSame($mime, $info['mime']);
            }
            self::assertStringNotContainsString('SECRET-CAMERA-DATA', (string) file_get_contents($s['path']), $mime . ': metadata stripped');
        }
        self::assertSame($before, hash_file('sha256', $path), 'the original file is unchanged');
    }
}
