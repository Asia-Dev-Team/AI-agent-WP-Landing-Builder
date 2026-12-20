<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle;

use AsiaDevTeam\LandingBuilder\Api\Jobs;
use AsiaDevTeam\LandingBuilder\Lifecycle\Expiry\ExpiryRunner;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\LifecycleTestCase;

final class BatchExpiryTest extends LifecycleTestCase
{
	/** Run portions of a job until it finishes. */
	private function finish(string $jobId): array
	{
		$jobs = $this->c->get(Jobs::class);
		for ($i = 0; $i < 20; $i++) {
			$job = $jobs->step($jobId);
			if (!in_array($job['status'], ['queued', 'running'], true)) {
				return $job;
			}
		}
		self::fail('job did not finish');
	}

	public function testBatchPublishThenBatchRollback(): void
	{
		$this->landings->add('lnd_a', self::doc('/a/'));
		$this->landings->add('lnd_b', self::doc('/b/'));
		$va = $this->c->get(Publisher::class)->publish('lnd_a')['version']['id'];   // a: published before the batch
		$doc = $this->landings->get('lnd_a')['document'] + ['seo' => ['title' => 'new']];
		$this->landings->saveDocument('lnd_a', $doc, 1, 'update', 'edit');

		$res = $this->dispatch('POST', '/publish/batch', [], [], ['items' => [['landing_id' => 'lnd_a'], ['landing_id' => 'lnd_b']], 'note' => 'spring']);
		self::assertSame(202, $res->get_status());
		$batch = $res->get_data()['batch_id'];
		self::assertSame('draft', $this->landings->get('lnd_b')['status'], 'nothing switches before the job runs');
		$job = $this->finish($batch);
		self::assertSame('done', $job['status'], (string) json_encode([$job['error'], $job['errors']]));
		self::assertTrue($job['result']['switched']);
		self::assertSame('published', $this->landings->get('lnd_b')['status']);
		self::assertNotSame($va, $this->landings->get('lnd_a')['published_version_id']);
		self::assertSame(2, $job['result']['purge']['urls']);
		self::assertCount(2, $this->routes->applied[1], 'phase (b): both landings switched in one call');

		$rb = $this->dispatch('POST', '/rollback/batch', [], [], ['batch_id' => $batch]);
		self::assertSame(202, $rb->get_status());
		$job = $this->finish($rb->get_data()['batch_id']);
		self::assertSame('done', $job['status']);
		self::assertSame($va, $this->landings->get('lnd_a')['published_version_id'], 'a is back on its previous version');
		self::assertSame('unpublished', $this->landings->get('lnd_b')['status'], 'b was not published before the batch');
	}

	public function testABlockedItemFailsTheBatchAndNothingSwitches(): void
	{
		$this->landings->add('lnd_a', self::doc('/a/'));
		$this->landings->add('lnd_b', self::doc('/taken/'));
		$this->routes->taken = ['/taken/'];
		$batch = $this->dispatch('POST', '/publish/batch', [], [], ['items' => [['landing_id' => 'lnd_a'], ['landing_id' => 'lnd_b']]])->get_data()['batch_id'];
		$job = $this->finish($batch);
		self::assertSame('failed', $job['status']);
		self::assertFalse($job['result']['switched']);
		self::assertSame('/items/1/route/path', $job['errors'][0]['path']);
		self::assertSame('draft', $this->landings->get('lnd_a')['status']);
		self::assertSame([], $this->routes->applied);
	}

	public function testBatchDryRunChecksEveryItem(): void
	{
		$this->landings->add('lnd_a', self::doc('/a/'));
		$this->landings->add('lnd_b', self::doc('/taken/'));
		$this->routes->taken = ['/taken/'];
		$r = $this->dispatch('POST', '/publish/batch', [], ['dry_run' => '1'], ['items' => [['landing_id' => 'lnd_a'], ['landing_id' => 'lnd_b']]])->get_data();
		self::assertTrue($r['dry_run']);
		self::assertTrue($r['items'][0]['publishable']);
		self::assertFalse($r['items'][1]['publishable']);
		self::assertSame([], $this->table('jobs'));
	}

	public function testExpiryRulesAreApplied(): void
	{
		$now = 1_900_000_000;
		self::assertNull(ExpiryRunner::due(['to' => $now + 10, 'on_expire' => '410'], $now, null));
		self::assertSame(['action' => 'unpublish', 'behavior' => '410', 'target' => null], ExpiryRunner::due(['to' => $now, 'on_expire' => '410'], $now, null));
		self::assertNull(ExpiryRunner::due(['to' => $now, 'on_expire' => 'keep'], $now, null));
		self::assertNull(ExpiryRunner::due(['to' => $now, 'on_expire' => 'version', 'replacement' => ['version_id' => 'ver_1']], $now, 'ver_1'));

		$this->landings->add('lnd_a', self::doc('/a/'));
		$this->landings->add('lnd_b', self::doc('/b/'));
		$p = $this->c->get(Publisher::class);
		$p->publish('lnd_a');
		$vb1 = $p->publish('lnd_b')['version']['id'];
		$doc = $this->landings->get('lnd_b')['document'] + ['seo' => ['title' => 'x']];
		$this->landings->saveDocument('lnd_b', $doc, 1, 'update', 'edit');
		$p->publish('lnd_b');
		$this->routes->meta['lnd_a']['expiry'] = ['from' => null, 'to' => $now - 1, 'on_expire' => '410', 'replacement' => null, 'status' => 302];
		$this->routes->meta['lnd_b']['expiry'] = ['from' => null, 'to' => $now - 1, 'on_expire' => 'version', 'replacement' => ['version_id' => $vb1], 'status' => 302];

		$dry = $this->c->get(ExpiryRunner::class)->run($now, true);
		self::assertCount(2, $dry['actions']);
		self::assertSame('published', $this->landings->get('lnd_a')['status']);

		$run = $this->dispatch('POST', '/expiry/run', [], [], ['now' => gmdate('Y-m-d\TH:i:s\Z', $now)])->get_data();
		self::assertSame([], $run['errors']);
		self::assertSame('unpublished', $this->landings->get('lnd_a')['status']);
		self::assertSame($vb1, $this->landings->get('lnd_b')['published_version_id']);
		$actions = array_column($this->table('log'), 'action');
		self::assertContains('expiry.unpublish', $actions);
		self::assertContains('expiry.publish', $actions);
	}

	public function testExpiryRunSharesTheWorkAfterTheAnswer(): void
	{
		$now = 1_900_000_000;
		$this->landings->add('lnd_a', self::doc('/a/'));
		$this->landings->add('lnd_b', self::doc('/b/'));
		$p = $this->c->get(Publisher::class);
		$p->publish('lnd_a');
		$p->publish('lnd_b');
		$this->routes->meta['lnd_a']['expiry'] = ['from' => null, 'to' => $now - 1, 'on_expire' => '410', 'replacement' => null, 'status' => 302];
		$this->routes->meta['lnd_b']['expiry'] = ['from' => null, 'to' => $now - 1, 'on_expire' => '404', 'replacement' => null, 'status' => 302];
		self::assertCount(2, $this->c->get(ExpiryRunner::class)->run($now)['actions']);
		$flushes = [];
		add_action(\AsiaDevTeam\LandingBuilder\Core\Hooks::INDEXING_FLUSH, static function (array $ids) use (&$flushes): void {
			$flushes[] = $ids;
		});
		$this->purger->calls = [];
		$t = microtime(true);
		do_action('shutdown');
		self::assertCount(1, $flushes, 'one sitemap rebuild for all switches of the request');
		self::assertEqualsCanonicalizing(['lnd_a', 'lnd_b'], $flushes[0]);
		self::assertCount(1, $this->purger->calls, 'one repeated purge of the union of the URLs');
		self::assertLessThan(4.0, microtime(true) - $t, 'one pause, not one per landing');
	}
}
