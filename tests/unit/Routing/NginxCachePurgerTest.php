<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Routing\Cache\NginxCachePurger;
use AsiaDevTeam\LandingBuilder\Routing\Cache\PurgeConfig;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

final class NginxCachePurgerTest extends RoutingTestCase
{
	/** @var list<array{0:string, 1:string, 2:array, 3:float}> */
	private array $calls = [];

	private function purger(int|string|\Closure $answer = 200): NginxCachePurger
	{
		return new NginxCachePurger($this->c->get(Defaults::class), function (string $m, string $url, array $h, float $t) use ($answer): int|string {
			$this->calls[] = [$m, $url, $h, $t];
			return $answer instanceof \Closure ? $answer($m, $url) : $answer;
		});
	}

	public function testGetAndHeadThroughLocalNginxWithHost(): void
	{
		$report = $this->purger()->purge(['https://site.example/promo/', 'https://site.example/promo/']);
		self::assertSame([
			['GET', 'http://127.0.0.1/purge/promo/', ['Host' => 'site.example'], 3.0],
			['HEAD', 'http://127.0.0.1/purge/promo/', ['Host' => 'site.example'], 3.0],
		], $this->calls, 'once per URL, both cache keys');
		self::assertSame(['path' => '/promo/', 'purge_path' => '/purge/promo/', 'get' => ['status' => 200, 'result' => 'purged'], 'head' => ['status' => 200, 'result' => 'purged']], $report['https://site.example/promo/']);
	}

	public function testResults(): void
	{
		$report = $this->purger(static fn (string $m): int|string => $m === 'GET' ? 412 : 'cURL error 28: timeout')->purge(['https://site.example/a/']);
		self::assertSame('not_cached', $report['https://site.example/a/']['get']['result']);
		self::assertSame('error', $report['https://site.example/a/']['head']['result']);
		self::assertSame('cURL error 28: timeout', $report['https://site.example/a/']['head']['error']);
		$report = $this->purger(403)->purge(['https://site.example/b/']);
		self::assertSame(['status' => 403, 'result' => 'error'], $report['https://site.example/b/']['get']);
	}

	public function testEncodedPathsAreDoubleEncodedOrBypassed(): void
	{
		$url = 'https://site.example/%D0%BF%D1%80%D0%BE%D0%BC%D0%BE/';
		$report = $this->purger()->purge([$url]);
		self::assertSame('/purge/%25D0%25BF%25D1%2580%25D0%25BE%25D0%25BC%25D0%25BE/', $report[$url]['purge_path']);
		self::assertSame('http://127.0.0.1/purge/%25D0%25BF%25D1%2580%25D0%25BE%25D0%25BC%25D0%25BE/', $this->calls[0][1]);
		$this->setDefaults(['cache.encoded_paths' => 'bypass']);
		$this->calls = [];
		$report = $this->purger()->purge([$url]);
		self::assertSame('encoded_path_not_cached', $report[$url]['skipped']);
		self::assertSame([], $this->calls);
	}

	public function testSkips(): void
	{
		$report = $this->purger()->purge(['https://evil.example/x/', 'ftp://site.example/x/', 'not a url', 'https://site.example/q/?utm=1']);
		self::assertSame('foreign_host', $report['https://evil.example/x/']['skipped']);
		self::assertSame('not_a_url', $report['ftp://site.example/x/']['skipped']);
		self::assertSame('not_a_url', $report['not a url']['skipped']);
		self::assertSame('/purge/q/', $report['https://site.example/q/?utm=1']['purge_path'], 'query strings are never cached: the path is purged');
		$this->setDefaults(['cache.purge_enabled' => false]);
		self::assertSame(['skipped' => 'disabled'], $this->purger()->purge(['https://site.example/x/'])['https://site.example/x/']);
	}

	public function testPurgeBaseIsLockedAndLimited(): void
	{
		$this->setDefaults(['cache.purge_base' => 'http://evil.example']);   // ignored: locked
		$this->purger()->purge(['https://site.example/x/']);
		self::assertStringStartsWith('http://127.0.0.1/purge/', $this->calls[0][1]);
		self::assertTrue(PurgeConfig::allowed('http://127.0.0.1', 'site.example'));
		self::assertTrue(PurgeConfig::allowed('http://site.example', 'site.example'));
		self::assertFalse(PurgeConfig::allowed('http://10.0.0.1', 'site.example'));
		self::assertFalse(PurgeConfig::allowed('http://127.0.0.1/x', 'site.example'));
		self::assertFalse(PurgeConfig::allowed('http://u:p@127.0.0.1', 'site.example'));
		self::assertFalse(PurgeConfig::allowed('gopher://127.0.0.1', 'site.example'));
	}

	public function testDefaultsWithoutConfig(): void
	{
		$GLOBALS['trl_test_wp']['options']['siteurl'] = 'http://203.0.113.10:8080';
		self::assertSame('', PurgeConfig::defaultBase(), 'no TRL_CACHE_PURGE_BASE — no purge address');
		self::assertSame('203.0.113.10:8080', PurgeConfig::defaultHost());
		$GLOBALS['trl_test_wp']['options']['siteurl'] = 'https://site.example';
		self::assertSame('', PurgeConfig::defaultBase());
		self::assertSame('site.example', PurgeConfig::defaultHost());
	}

	public function testNoPurgeWithoutAddress(): void
	{
		$this->c->get(Defaults::class)->define('cache.purge_base', PurgeConfig::defaultBase(), ['type' => 'string', 'format' => 'uri'], 'test', 'routing', true);
		self::assertSame(['skipped' => 'purge_base_not_allowed'], $this->purger()->purge(['https://site.example/x/'])['https://site.example/x/']);
		self::assertSame([], $this->calls, 'no request is sent');
	}

	public function testRegisteredAsPurgerAndUsedAfterCommitOnly(): void
	{
		$purgers = $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Registry::class)->all(\AsiaDevTeam\LandingBuilder\Core\Registry::PURGERS);
		self::assertInstanceOf(NginxCachePurger::class, $purgers[0]);
		try {
			\AsiaDevTeam\LandingBuilder\Core\Tx::run(function (): void {
				$this->routes()->createRedirect(['source' => '/x/', 'target' => ['path' => '/y/']]);
				throw new \RuntimeException('rollback');
			});
		} catch (\RuntimeException) {
		}
		self::assertSame([], $this->purges(), 'a rolled-back change purges nothing');
	}
}
