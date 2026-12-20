<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Seo\Api\SeoController;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Indexing;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\IndexingJob;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** Landings sitemap: physical files, index and parts, entries and exclusions, the long operation, the API. */
#[CoversClass(SitemapFiles::class)]
#[CoversClass(SitemapBuilder::class)]
#[CoversClass(Indexing::class)]
#[CoversClass(IndexingJob::class)]
#[CoversClass(SeoController::class)]
final class SitemapTest extends SeoTestCase
{
	private function files(): SitemapFiles
	{
		return $this->c->get(SitemapFiles::class);
	}

	/** A published landing whose version document is $doc. */
	private function publish(string $id, string $url, array $doc = [], string $status = 'published'): void
	{
		$this->routes->urls[$id] = $url;
		$this->versions->add('ver_' . $id, $id, ['document' => $doc + self::doc(['seo' => ['title' => 'T']]), 'resources' => []]);
		$this->landings->add(['id' => $id, 'status' => $status, 'published_version_id' => 'ver_' . $id, 'published_at' => '2026-12-10T08:00:00Z', 'post_id' => 10]);
	}

	public function testFilesSplitIntoIndexAndPartsAndBack(): void
	{
		$urls = array_map(static fn (int $i): string => SitemapFiles::urlXml("http://example.test/p{$i}/?a=1&b=2", '2026-12-01', [], []), range(1, 5));
		$r = $this->files()->write($urls, 2, 52428800);
		self::assertSame(['urls' => 5, 'parts' => 3], ['urls' => $r['urls'], 'parts' => $r['parts']]);
		$index = (string) file_get_contents($this->root . '/landings-sitemap.xml');
		self::assertStringContainsString('<sitemapindex', $index);
		self::assertStringContainsString('<loc>http://example.test/landings-sitemap-3.xml</loc>', $index);
		self::assertStringContainsString('<loc>http://example.test/p1/?a=1&amp;b=2</loc>', (string) file_get_contents($this->root . '/landings-sitemap-1.xml'), 'XML escaping');
		self::assertTrue($this->files()->contains('http://example.test/p5/?a=1&b=2'));
		$state = $this->files()->state();
		self::assertSame([true, true, 5, 3], [$state['exists'], $state['index'], $state['urls'], $state['parts']]);

		// by size: every file stays under the byte limit
		$r = $this->files()->write($urls, 50000, 10240 + 0);
		self::assertSame(1, $r['parts'], 'small enough for one file');
		self::assertFileDoesNotExist($this->root . '/landings-sitemap-1.xml', 'stale parts are removed');
		self::assertStringContainsString('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">', (string) file_get_contents($this->root . '/landings-sitemap.xml'));
		$big = array_map(static fn (int $i): string => SitemapFiles::urlXml('http://example.test/' . str_repeat('x', 3000) . $i . '/', null, [], []), range(1, 8));
		$r = $this->files()->write($big, 50000, 10240);
		self::assertGreaterThan(1, $r['parts']);
		foreach (glob($this->root . '/landings-sitemap-*.xml') as $f) {
			self::assertLessThanOrEqual(10240, filesize($f));
		}

		$r = $this->files()->write([], 50000, 52428800);
		self::assertSame(0, $r['urls'], 'an empty sitemap is still a valid file at the constant address');
		self::assertSame(['landings-sitemap.xml'], $this->files()->delete());
		self::assertSame(['exists' => false, 'urls' => 0], array_intersect_key($this->files()->state(), ['exists' => 1, 'urls' => 1]));
	}

	public function testEntriesOnlyPublishedIndexableCanonical(): void
	{
		add_filter(Hooks::LANG_ALTERNATES, static fn (array $v, string $id): array => $id === 'lnd_00000000000000000000000010' ? [
			['landing_id' => $id, 'hreflang' => 'ru', 'url' => 'http://example.test/ok/'],
			['landing_id' => 'lnd_x', 'hreflang' => 'en', 'url' => 'http://example.test/en/ok/'],
		] : [], 10, 2);
		$this->publish('lnd_00000000000000000000000010', 'http://example.test/ok/', ['seo' => ['title' => 'T', 'og' => ['image' => ['attachment' => 7]], 'modified_at' => '2026-12-15T10:00:00+07:00']] + self::doc([], ['n_img' => ['type' => 'image', 'content' => ['media' => ['attachment' => 8]]]]));
		$this->publish('lnd_00000000000000000000000011', 'http://example.test/noindex/', self::doc(['seo' => ['title' => 'T']], [], ['seo.index' => false]));
		$this->publish('lnd_00000000000000000000000012', 'http://example.test/excluded/', self::doc(['seo' => ['title' => 'T']], [], ['seo.sitemap' => false]));
		$this->publish('lnd_00000000000000000000000013', 'http://example.test/copy/', self::doc(['seo' => ['title' => 'T', 'canonical' => '/ok/']]));
		$this->publish('lnd_00000000000000000000000014', 'http://example.test/draft/', [], 'draft');
		$this->publish('lnd_00000000000000000000000015', 'http://example.test/expired/', self::doc(['seo' => ['title' => 'T'], '$computed' => ['expiry' => ['to' => '2026-01-01T00:00:00+00:00', 'on_expire' => '410']]]));
		$this->publish('lnd_00000000000000000000000016', 'http://example.test/kept/', self::doc(['seo' => ['title' => 'T'], '$computed' => ['expiry' => ['to' => '2026-01-01T00:00:00+00:00', 'on_expire' => 'keep']]]));
		$this->publish('lnd_00000000000000000000000017', 'http://example.test/later/', self::doc(['seo' => ['title' => 'T'], '$computed' => ['expiry' => ['from' => '2099-01-01T00:00:00+00:00']]]));
		$b = $this->c->get(SitemapBuilder::class);
		$reasons = [];
		foreach ($this->landings->items as $id => $l) {
			$reasons[substr($id, -2)] = $b->entry($l)['reason'];
		}
		self::assertSame(['10' => 'included', '11' => 'noindex', '12' => 'excluded', '13' => 'canonical_elsewhere', '14' => 'not_published', '15' => 'expired', '16' => 'included', '17' => 'not_started'], $reasons);
		$e = $b->entry($this->landings->items['lnd_00000000000000000000000010']);
		self::assertSame('2026-12-15T10:00:00+07:00', $e['lastmod'], 'the later of seo.modified_at and the publication time');
		$reads = $this->versions->reads;
		$b->entry($this->landings->items['lnd_00000000000000000000000010']);
		self::assertSame($reads, $this->versions->reads, 'what a version decides is computed once');
		self::assertSame('<url><loc>http://example.test/ok/</loc><lastmod>2026-12-15T10:00:00+07:00</lastmod><xhtml:link rel="alternate" hreflang="ru" href="http://example.test/ok/"/><xhtml:link rel="alternate" hreflang="en" href="http://example.test/en/ok/"/><image:image><image:loc>http://example.test/uploads/7-1200.jpg</image:loc></image:image><image:image><image:loc>http://example.test/uploads/8-2000.jpg</image:loc></image:image></url>', $e['xml']);
		self::assertContains([8, ['format' => 'original']], $this->media->calls, 'page images: the original files');
		self::assertSame('2026-12-10T08:00:00+00:00', $b->entry($this->landings->items['lnd_00000000000000000000000016'])['lastmod']);
		unset($this->routes->urls['lnd_00000000000000000000000016']);
		self::assertSame('no_route', $b->entry($this->landings->items['lnd_00000000000000000000000016'])['reason']);

		$r = $this->c->get(Indexing::class)->rebuild();
		self::assertNull($r['job']);
		self::assertSame(1, $r['result']['urls']);
	}

	public function testLongOperationInPortions(): void
	{
		$this->c->get(Defaults::class)->apply(['sitemap.sync_limit' => 0]);
		$this->notifyMode('simulate');
		for ($i = 20; $i < 50; $i++) {
			$this->publish('lnd_000000000000000000000000' . $i, "http://example.test/p{$i}/");
		}
		$res = $this->c->get(Indexing::class)->rebuild();
		self::assertNull($res['result']);
		$jobs = $this->c->get(Jobs::class);
		$job = $res['job'];
		self::assertSame(IndexingJob::TYPE, $job['type']);
		for ($n = 0; $n < 10 && !in_array($job['status'], ['done', 'failed'], true); $n++) {
			$job = $jobs->step($job['id']);
		}
		self::assertSame('done', $job['status'], json_encode($job));
		self::assertSame(30, $job['result']['sitemap']['urls']);
		self::assertSame(30, $this->files()->state()['urls']);
		self::assertSame([], glob($this->root . '/work/*/*') ?: [], 'temporary portions removed');

		// flush with many landings → one long operation (notifications, then the sitemap)
		$job = $this->c->get(Indexing::class)->flush(['lnd_00000000000000000000000020', 'lnd_00000000000000000000000021']);
		self::assertSame(['lnd_00000000000000000000000020', 'lnd_00000000000000000000000021'], $job['params']['landing_ids']);

		// a portion that cannot be written fails the operation: nothing is reported done that was not
		$job = $this->c->get(Indexing::class)->rebuild()['job'];
		if (!is_dir($this->root . '/work/chunks')) {
			mkdir($this->root . '/work/chunks', 0755, true);
		}
		chmod($this->root . '/work/chunks', 0555);
		try {
			$job = $jobs->step($job['id']);
		} finally {
			chmod($this->root . '/work/chunks', 0755);
		}
		self::assertSame('failed', $job['status'], json_encode($job));
		self::assertStringContainsString('seo.indexing', $this->errorLog());
	}

	public function testConcurrentRebuildMarksDirtyAndTheHolderBuildsAgain(): void
	{
		$this->publish('lnd_00000000000000000000000010', 'http://example.test/ok/');
		$files = $this->files();
		$other = new SitemapFiles($this->root, $this->root . '/work', 'http://example.test/');
		$rounds = 0;
		$r = $files->rebuild(function () use ($other, &$rounds): iterable {
			$rounds++;
			if ($rounds === 1) {
				// a publication meanwhile: the second rebuild finds the lock taken
				self::assertNull($other->rebuild(static fn (): iterable => [], 50000, 52428800));
			}
			return $this->c->get(SitemapBuilder::class)->all();
		}, 50000, 52428800);
		self::assertSame(2, $rounds, 'the holder built once more');
		self::assertSame(1, $r['urls']);
		self::assertFileDoesNotExist($this->root . '/work/.dirty');
	}

	public function testApi(): void
	{
		$this->publish('lnd_00000000000000000000000010', 'http://example.test/ok/');
		$this->publish('lnd_00000000000000000000000011', 'http://example.test/noindex/', self::doc(['seo' => ['title' => 'T']], [], ['seo.index' => false]));
		$ctl = new SeoController($this->c);
		$res = $ctl->rebuild(self::request('POST', '/ai-landing/v1/sitemap'));
		self::assertSame(200, $res->get_status());
		self::assertSame(['id' => 'landings-sitemap', 'status' => 'rebuilt', 'urls' => 1], array_intersect_key($res->get_data(), ['id' => 1, 'status' => 1, 'urls' => 1]));
		self::assertSame('sitemap.rebuild', \AsiaDevTeam\LandingBuilder\Core\Audit::query('sitemap', 'landings-sitemap', 0, 1)['items'][0]['action']);

		$state = $ctl->state(self::request('GET', '/ai-landing/v1/sitemap'));
		self::assertSame(['url' => 'http://example.test/landings-sitemap.xml', 'exists' => true, 'urls' => 1, 'published_landings' => 2], array_intersect_key($state, ['url' => 1, 'exists' => 1, 'urls' => 1, 'published_landings' => 1]));

		$c = $ctl->check(self::request('GET', '/ai-landing/v1/sitemap/check', [], ['url' => '/ok/?utm_source=x']));
		self::assertSame(['url' => 'http://example.test/ok/', 'in_sitemap' => true, 'landing_id' => 'lnd_00000000000000000000000010', 'expected' => true, 'reason' => 'included', 'stale' => false], array_intersect_key($c, array_flip(['url', 'in_sitemap', 'landing_id', 'expected', 'reason', 'stale'])));
		$c = $ctl->check(self::request('GET', '/ai-landing/v1/sitemap/check', [], ['url' => 'http://example.test/noindex/']));
		self::assertSame([false, false, 'noindex'], [$c['in_sitemap'], $c['expected'], $c['reason']]);
		$c = $ctl->check(self::request('GET', '/ai-landing/v1/sitemap/check', [], ['url' => '/nothing/']));
		self::assertSame('not_a_landing', $c['reason']);
		$this->expectException(\AsiaDevTeam\LandingBuilder\Core\TrlException::class);
		$ctl->check(self::request('GET', '/ai-landing/v1/sitemap/check', [], ['url' => 'https://other.example/ok/']));
	}
}
