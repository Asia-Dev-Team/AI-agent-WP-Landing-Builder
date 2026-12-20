<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Seo;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Seo\Api\SeoController;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\Notifier;
use AsiaDevTeam\LandingBuilder\Seo\Indexing\RecrawlerLog;
use AsiaDevTeam\LandingBuilder\Seo\SeoModule;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;
use AsiaDevTeam\LandingBuilder\Tests\Seo\Support\SeoTestCase;

/** Search engine notifications through Recrawler's hooks: modes, throttling, status from its journal, the module journal. */
#[CoversClass(Notifier::class)]
#[CoversClass(RecrawlerLog::class)]
final class NotifierTest extends SeoTestCase
{
	/** @var list<array> rows the fake Recrawler writes */
	private array $rows = [];

	private RecrawlerLog $log;

	protected function setUp(): void
	{
		parent::setUp();
		$this->versions->add('ver_1', self::LANDING, ['document' => self::doc(['seo' => ['title' => 'T']]), 'resources' => []]);
		$builder = $this->c->get(SitemapBuilder::class);
		$this->landings->add(['id' => self::LANDING, 'status' => 'published', 'published_version_id' => 'ver_1', 'published_at' => '2026-12-10T08:00:00Z', 'post_id' => 42]);
		$GLOBALS['trl_test_wp']['posts'][42] = ['ID' => 42, 'post_type' => 'trl_landing', 'post_status' => 'draft'];
		$test = $this;
		$this->log = new class ($test) extends RecrawlerLog {
			private int $max = 100;

			public function __construct(private readonly NotifierTest $test)
			{
			}

			public function maxId(): int
			{
				return $this->max;
			}

			public function since(int $afterId): array
			{
				return $this->test->recrawlerRows();
			}
		};
		$this->c->instance(Notifier::class, new Notifier($this->landings, $builder, $this->c->get(Defaults::class), $this->log));
	}

	public function recrawlerRows(): array
	{
		return $this->rows;
	}

	private function notifier(): Notifier
	{
		return $this->c->get(Notifier::class);
	}

	public function testIndexingJobNotifiesAfterThePortionCommits(): void
	{
		$this->notifyMode('recrawler');
		$fired = 0;
		add_action('recrawler/post_added', static function () use (&$fired): void {
			$fired++;
		}, 10, 0);
		$job = new \AsiaDevTeam\LandingBuilder\Seo\Indexing\IndexingJob($this->c);
		$params = ['landing_ids' => [self::LANDING], 'sitemap' => false];
		$state = $job->start($params, 'job_1');
		\AsiaDevTeam\LandingBuilder\Core\Tx::run(function () use ($job, $params, &$state, &$fired): void {
			$state = $job->step($params, $state, microtime(true) + 5, 'job_1');
			self::assertSame(0, $fired, 'a slow Recrawler answer must not hold the transaction of the portion');
		});
		self::assertSame(1, $fired, 'notified once the portion is committed');
		self::assertSame(1, $state['i']);
	}

	public function testRecrawlerHooksStatusAndThrottle(): void
	{
		$fired = [];
		add_action('recrawler/post_added', static function (int $id, \WP_Post $post) use (&$fired): void {
			$fired[] = ['recrawler/post_added', $id, $post->ID];
		}, 10, 2);
		add_action('recrawler/post_updated', static function (int $id) use (&$fired): void {
			$fired[] = ['recrawler/post_updated', $id];
		}, 10, 1);
		add_action('mihdan_index_now/post_added', static function (int $id) use (&$fired): void {
			$fired[] = ['mihdan_index_now/post_added', $id];
		}, 10, 1);
		$this->rows = [
			['log_id' => 101, 'at' => '2026-12-20 00:00:01', 'engine' => 'yandex-index-now', 'level' => 'info', 'status_code' => 200, 'message' => self::URL . ' - OK'],
			['log_id' => 102, 'at' => '2026-12-20 00:00:02', 'engine' => 'bing-webmaster', 'level' => 'error', 'status_code' => 403, 'message' => 'Forbidden'],
			['log_id' => 103, 'at' => '2026-12-20 00:00:02', 'engine' => 'google-webmaster', 'level' => 'info', 'status_code' => 200, 'message' => 'http://example.test/other/ - OK'],
		];
		$r = $this->notifier()->notify(self::LANDING);
		self::assertSame([['recrawler/post_added', 42, 42], ['mihdan_index_now/post_added', 42]], $fired, 'first notification: post_added, with the CPT post');
		self::assertSame('partial', $r['status']);
		self::assertSame([101, 102], array_column($r['engines'], 'log_id'), 'a success of another page is not ours');

		$again = $this->notifier()->notify(self::LANDING);
		self::assertSame(['skipped', 'throttled'], [$again['status'], $again['reason']]);
		self::assertSame('throttled', $this->notifier()->pending(self::LANDING)['notify']);

		$status = $this->notifier()->status(self::LANDING);
		self::assertSame(['indexing.skip', 'indexing.notify'], array_column($status['items'], 'action'));
		self::assertSame('partial', $status['items'][1]['status']);
		self::assertSame(self::URL, $status['items'][1]['url']);
		self::assertSame('post_added', $status['items'][1]['hook']);
		self::assertSame(403, $status['items'][1]['engines'][1]['status_code']);
		self::assertTrue($status['recrawler']['listening']);

		$this->c->get(Defaults::class)->apply(['indexing.notify_interval' => 0]);
		$this->rows = [];
		$r = $this->notifier()->notify(self::LANDING);
		self::assertSame(['no_response', 'post_updated'], [$r['status'], $r['hook']], 'later: post_updated');
		self::assertSame(['recrawler/post_updated', 42], $fired[2]);
	}

	public function testModesAndSkips(): void
	{
		$r = $this->notifier()->notify(self::LANDING);
		self::assertSame('unavailable', $r['status'], 'Recrawler does not listen');

		$this->notifyMode('simulate');
		$this->c->get(Defaults::class)->apply(['indexing.notify_interval' => 0]);
		add_action('recrawler/post_updated', static function (): void {
			throw new \LogicException('simulate never fires hooks');
		});
		self::assertSame('simulated', $this->notifier()->notify(self::LANDING)['status']);

		$this->landings->items[self::LANDING]['status'] = 'unpublished';
		self::assertSame('not_published', $this->notifier()->notify(self::LANDING)['reason']);

		$this->notifyMode('off');
		self::assertSame('off', $this->notifier()->notify(self::LANDING)['reason']);
		self::assertSame(['notify' => 'off', 'status' => 'queued', 'sitemap' => 'queued', 'mode' => 'off'], $this->notifier()->pending(self::LANDING));
		$this->notifyMode('simulate');
		self::assertSame(['notify' => 'skipped', 'reason' => 'not_published'], array_intersect_key($this->notifier()->pending(self::LANDING), ['notify' => 1, 'reason' => 1]), 'a taken-down page is not announced');
	}

	public function testFlushAfterPublishAndStatusRoute(): void
	{
		$this->notifyMode('simulate');
		(new SeoModule())->boot($this->c);
		do_action(Hooks::INDEXING_FLUSH, [self::LANDING]);
		self::assertTrue($this->c->get(\AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapFiles::class)->contains(self::URL), 'the sitemap is rebuilt');
		$res = (new SeoController($this->c))->indexing(self::request('GET', '/ai-landing/v1/indexing/status', [], ['landing' => self::LANDING]));
		self::assertSame('simulated', $res['last']['status']);
		self::assertSame('simulate', $res['mode']);
		self::assertSame([], $res['jobs']);
	}

	public function testProviderFailureOutputAndLock(): void
	{
		$throw = true;
		$fired = [];
		add_action('recrawler/post_added', static function () use (&$throw, &$fired): void {
			$fired[] = 'post_added';
			if ($throw) {
				echo 'Deprecated: printed by the provider';
				throw new \RuntimeException('provider down');
			}
		});
		$r = $this->notifier()->notify(self::LANDING);
		self::assertSame('failed', $r['status'], 'recorded with the error');
		self::assertStringContainsString('RuntimeException', $r['summary']);
		self::assertSame('failed', $this->notifier()->status(self::LANDING)['last']['status']);
		self::assertStringContainsString('provider down', $this->errorLog());
		self::assertSame([], $this->db->locks ?? [], 'the lock is released');

		// the first real announcement after a failure is still post_added
		$this->c->get(Defaults::class)->apply(['indexing.notify_interval' => 0]);
		$throw = false;
		$this->rows = [['log_id' => 101, 'at' => '', 'engine' => 'yandex-index-now', 'level' => 'info', 'status_code' => 200, 'message' => self::URL . ' - OK']];
		self::assertSame('sent', $this->notifier()->notify(self::LANDING)['status']);
		self::assertSame(['post_added', 'post_added'], $fired);

		// another process notifying the same landing holds the lock: no second call
		$this->db->locksHeldElsewhere[] = 'trl_seo_notify_' . substr(md5(self::LANDING), 0, 16);
		$r = $this->notifier()->notify(self::LANDING);
		self::assertSame(['skipped', 'busy'], [$r['status'], $r['reason']]);
		self::assertCount(2, $fired);
	}

	public function testRecrawlerLogReader(): void
	{
		$db = trl_tests_wpdb();
		$db->on('/^SHOW TABLES LIKE/', 'wp_recrawler_log');
		$db->on('/^SELECT MAX\(log_id\)/', '7');
		$db->on('/^SELECT log_id, created_at/', [['log_id' => '8', 'created_at' => '2026-12-20 00:00:01', 'level' => 'INFO', 'search_engine' => 'yandex-index-now', 'status_code' => '200', 'message' => '<a href="http://example.test/bike-rental/">Велопрокат</a> - OK']]);
		$log = new RecrawlerLog();
		self::assertSame(7, $log->maxId());
		self::assertSame([['log_id' => 8, 'at' => '2026-12-20 00:00:01', 'engine' => 'yandex-index-now', 'level' => 'info', 'status_code' => 200, 'message' => 'http://example.test/bike-rental/ Велопрокат - OK']], $log->since(7, 0));
		$db = trl_tests_wpdb();
		self::assertSame([0, []], [(new RecrawlerLog())->maxId(), (new RecrawlerLog())->since(0, 0)], 'no Recrawler table — no rows');
	}
}
