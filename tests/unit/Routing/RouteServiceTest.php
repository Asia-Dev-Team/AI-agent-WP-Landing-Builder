<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Routing\RouteMap;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

final class RouteServiceTest extends RoutingTestCase
{
	public function testReserveCreatesMovesAndReleasesTheWorkingRoute(): void
	{
		$a = self::landingId('a');
		$v = $this->routes()->reserve($a, ['path' => '/Promo']);
		self::assertSame('working', $v['type']);
		self::assertSame('/Promo/', $v['path'], 'default policy: trailing slash');
		self::assertSame('https://site.example/Promo/', $v['url']);
		self::assertSame(404, $v['status_code']);

		$v2 = $this->routes()->reserve($a, ['path' => '/promo-2', 'trailing_slash' => 'never']);
		self::assertSame($v['id'], $v2['id'], 'the same reservation moves');
		self::assertSame('/promo-2', $v2['path']);
		self::assertCount(1, $this->store->rows);

		self::assertNull($this->routes()->reserve($a, []));
		self::assertSame([], $this->store->rows);
		self::assertSame(['route.reserve', 'route.reserve', 'route.release'], array_column($this->journal(), 'action'));
	}

	public function testReserveRefusesConflictsAndChangesNothing(): void
	{
		$this->probe->addPost('visa-run', 101);
		try {
			$this->routes()->reserve(self::landingId(), ['path' => '/visa-run/']);
			self::fail('no conflict');
		} catch (TrlException $e) {
			self::assertSame('trl_route_conflict', $e->errorCode);
			self::assertSame(409, $e->status());
			self::assertSame('wp_content', $e->errors[0]['reason']);
			self::assertSame('/route/path', $e->errors[0]['path']);
			self::assertSame('post:101', $e->errors[0]['entity_id']);
			self::assertSame(101, $e->extra['conflicts'][0]['object']['id']);
		}
		self::assertSame([], $this->store->rows);
		self::assertSame([], $this->journal());
	}

	public function testRaceOnTheSameAddressIsAConflict(): void
	{
		$b = self::landingId('b');
		// another landing took the address between the check and the insert
		$this->store->insert(['path' => '/promo/', 'path_hash' => \AsiaDevTeam\LandingBuilder\Routing\PathNormalizer::normalize('/promo/')->hash(), 'type' => 'working', 'landing_id' => $b, 'status_code' => 404]);
		$this->expectException(TrlException::class);
		$this->expectExceptionMessage('not available');
		$this->routes()->reserve(self::landingId('a'), ['path' => '/PROMO/']);
	}

	public function testActivateMovesWithRedirectFromThePreviousAddress(): void
	{
		$a = self::landingId('a');
		$r1 = $this->routes()->activate($a, ['path' => '/promo/'], ['indexable' => true, 'version_id' => 'ver_1']);
		self::assertSame('live', $r1['route']['type']);
		self::assertSame(['https://site.example/promo/'], $r1['purge_urls']);
		self::assertSame('https://site.example/promo/', $this->routes()->publicUrl($a));

		// the working copy moves to a new path, then it is published
		$this->routes()->reserve($a, ['path' => '/promo-2026/']);
		$r2 = $this->routes()->activate($a, ['path' => '/promo-2026/', 'redirect_from_previous' => 301]);
		self::assertSame('/promo-2026/', $r2['route']['path']);
		self::assertSame('redirect', $r2['previous']['type']);
		self::assertSame(['landing_id' => $a], $r2['previous']['target']);
		self::assertSame('https://site.example/promo-2026/', $r2['previous']['target_url']);
		self::assertEqualsCanonicalizing(['https://site.example/promo-2026/', 'https://site.example/promo/'], $r2['purge_urls']);
		$routes = $this->routes()->routesOf($a);
		self::assertNull($routes['working'], 'the reservation became the live route');
		self::assertCount(1, $routes['previous']);

		// moving back: the old redirect turns into the live route again, no chain appears
		$r3 = $this->routes()->activate($a, ['path' => '/promo/', 'redirect_from_previous' => 302]);
		self::assertSame('/promo/', $r3['route']['path']);
		self::assertSame(302, $r3['previous']['status_code']);
		self::assertCount(2, $this->store->rows);
	}

	public function testActivateWithoutRedirectFreesTheOldAddress(): void
	{
		$a = self::landingId('a');
		$this->routes()->activate($a, ['path' => '/one/']);
		$r = $this->routes()->activate($a, ['path' => '/two/', 'redirect_from_previous' => 'none']);
		self::assertTrue($r['previous']['deleted']);
		self::assertTrue($this->routes()->check('/one/', self::landingId('b'))['available']);
	}

	public function testActivateRechecksWordPressForANewAddressButNotForTheServedOne(): void
	{
		$a = self::landingId('a');
		$this->routes()->reserve($a, ['path' => '/news-x/']);
		$this->probe->addPost('news-x', 300);   // a post appeared after the reservation
		try {
			$this->routes()->activate($a, ['path' => '/news-x/']);
			self::fail('published over a WordPress post');
		} catch (TrlException $e) {
			self::assertSame('trl_route_conflict', $e->errorCode);
		}
		$b = self::landingId('b');
		$this->routes()->activate($b, ['path' => '/served/']);
		$this->probe->addPost('served', 301);
		$this->checker()->reset();
		$again = $this->routes()->activate($b, ['path' => '/served/']);
		self::assertSame('live', $again['route']['type'], 'the landing keeps answering on its address (§3.3)');
		$check = $this->routes()->check('/served/', $b);
		self::assertTrue($check['available']);
		self::assertTrue($check['warnings'][0]['after_publish'] ?? false);
	}

	public function testActivateRefusesAnAddressOfAnotherLanding(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/promo/']);
		$this->expectException(TrlException::class);
		$this->routes()->activate(self::landingId('b'), ['path' => '/Promo']);
	}

	public function testActivateNeedsAPath(): void
	{
		try {
			$this->routes()->activate(self::landingId('a'), []);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_invalid_path', $e->errorCode);
			self::assertSame('required', $e->errors[0]['reason']);
		}
	}

	public function testRetireBehaviours(): void
	{
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->activate($a, ['path' => '/a/']);
		$this->routes()->activate($b, ['path' => '/b/']);

		$r = $this->routes()->retire($a, '410', ['path' => '/b/']);
		self::assertSame('gone', $r['route']['type']);
		self::assertSame(410, $r['route']['status_code']);
		self::assertSame('https://site.example/b/', $r['route']['replacement_url']);
		self::assertSame(['https://site.example/a/'], $r['purge_urls']);
		self::assertNull($this->routes()->publicUrl($a));

		$this->routes()->activate($a, ['path' => '/a/']);
		$r = $this->routes()->retire($a, 'redirect', ['landing_id' => $b], 302);
		self::assertSame('redirect', $r['route']['type']);
		self::assertSame('https://site.example/b/', $r['route']['target_url']);
		self::assertSame(302, $r['route']['status_code']);

		self::assertSame(['route' => null, 'purge_urls' => []], $this->routes()->retire(self::landingId('z'), '404'), 'nothing published — nothing to do');
	}

	public function testRetireValidation(): void
	{
		$a = self::landingId('a');
		$this->routes()->activate($a, ['path' => '/a/']);
		foreach ([['x', null, 'trl_validation_failed'], ['redirect', null, 'trl_route_invalid_target'], ['redirect', ['landing_id' => $a], 'trl_route_redirect_loop'], ['redirect', ['path' => '/a/'], 'trl_route_redirect_loop']] as [$behavior, $target, $code]) {
			try {
				$this->routes()->retire($a, $behavior, $target);
				self::fail($behavior);
			} catch (TrlException $e) {
				self::assertSame($code, $e->errorCode, json_encode($target));
			}
		}
		self::assertSame('live', $this->routes()->routesOf($a)['live']['type'], 'refused retire changes nothing');
	}

	public function testRetiredAddressRedirectsWhenPublishedElsewhere(): void
	{
		$a = self::landingId('a');
		$this->routes()->activate($a, ['path' => '/old-offer/']);
		$this->routes()->retire($a, '410');
		$r = $this->routes()->activate($a, ['path' => '/new-offer/']);
		self::assertSame('redirect', $r['previous']['type'], 'the address left on unpublish follows redirect_from_previous');
		self::assertSame('/old-offer/', $r['previous']['path']);
	}

	public function testReleaseOnDelete(): void
	{
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->activate($a, ['path' => '/a1/']);
		$this->routes()->activate($a, ['path' => '/a2/']);   // /a1/ redirects to a
		$this->routes()->retire($a, '404');                   // /a2/ notfound
		$this->routes()->reserve($a, ['path' => '/a3/']);    // draft path
		$this->routes()->activate($b, ['path' => '/b/']);
		$agent = $this->routes()->createRedirect(['source' => '/to-a/', 'target' => ['landing_id' => $a]]);
		$gone = $this->routes()->retire($b, '410', ['landing_id' => $a]);

		$res = $this->routes()->release($a);
		$byPath = [];
		foreach ($this->store->rows as $r) {
			$byPath[$r['path']] = $r;
		}
		self::assertArrayNotHasKey('/a3/', $byPath, 'reservation dropped');
		self::assertSame('gone', $byPath['/a1/']['type'], 'old redirect to the deleted landing → 410');
		self::assertNull($byPath['/a1/']['landing_id']);
		self::assertSame('notfound', $byPath['/a2/']['type'], 'retired address keeps its answer');
		self::assertNull($byPath['/a2/']['landing_id']);
		self::assertSame('gone', $byPath['/to-a/']['type'], 'agent redirect to the deleted landing → 410');
		self::assertNull($byPath['/b/']['target']['replacement'], 'replacement pointing to it removed');
		self::assertContains($agent['id'], $res['changed']);
		self::assertSame($gone['route']['id'], $byPath['/b/']['id']);
	}

	public function testApplyPublicationIsAllOrNothing(): void
	{
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->activate(self::landingId('c'), ['path' => '/taken/']);
		$before = $this->store->rows;
		try {
			$this->routes()->applyPublication([
				['landing_id' => $a, 'action' => 'publish', 'route' => ['path' => '/a/']],
				['landing_id' => $b, 'action' => 'publish', 'route' => ['path' => '/taken/']],
			]);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_conflict', $e->errorCode);
		}
		self::assertSame($before, $this->store->rows, 'rolled back');
		$ok = $this->routes()->applyPublication([
			['landing_id' => $a, 'action' => 'publish', 'route' => ['path' => '/a/']],
			['landing_id' => $b, 'action' => 'publish', 'route' => ['path' => '/b/']],
			['landing_id' => self::landingId('c'), 'action' => 'unpublish', 'behavior' => '410'],
		]);
		self::assertCount(3, $ok['results']);
		self::assertEqualsCanonicalizing(['https://site.example/a/', 'https://site.example/b/', 'https://site.example/taken/'], $ok['purge_urls']);
	}

	public function testRedirectCrudLoopsAndChains(): void
	{
		$r = $this->routes()->createRedirect(['source' => '/old-a/', 'target' => ['path' => '/new-a/'], 'status' => 301, 'note' => 'move']);
		self::assertSame(1, $r['revision']);
		self::assertSame('/old-a/ → /new-a/ · ' . $r['id'], $r['title']);
		self::assertSame('https://site.example/new-a/', $r['target_url']);
		self::assertSame(['GET http://127.0.0.1/purge/old-a/', 'HEAD http://127.0.0.1/purge/old-a/'], $this->purges(), 'source purged after commit');

		// loop: /new-a/ → /old-a/
		try {
			$this->routes()->createRedirect(['source' => '/new-a/', 'target' => ['path' => '/old-a/']]);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_redirect_loop', $e->errorCode);
			self::assertSame(['/new-a/', '/old-a/', '/new-a/'], $e->extra['chain']);
		}
		// self loop
		$this->expectLoop(['source' => '/self/', 'target' => ['url' => 'https://site.example/SELF']]);
		// chain forward: /x/ → /old-a/ (→ /new-a/)
		try {
			$this->routes()->createRedirect(['source' => '/x/', 'target' => ['path' => '/old-a/']]);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_redirect_chain', $e->errorCode);
			self::assertSame(['/x/', '/old-a/', '/new-a/'], $e->extra['chain']);
		}
		// chain backward: /new-a/ → /final/ while /old-a/ → /new-a/
		try {
			$this->routes()->createRedirect(['source' => '/new-a/', 'target' => ['path' => '/final/']]);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_redirect_chain', $e->errorCode);
			self::assertSame(['/old-a/', '/new-a/', '/final/'], $e->extra['chain']);
		}
		// chains allowed by the default → accepted
		$this->setDefaults(['routing.allow_redirect_chains' => true]);
		$chain = $this->routes()->createRedirect(['source' => '/x/', 'target' => ['path' => '/old-a/']]);
		self::assertSame('redirect', $this->store->rows[$chain['id']]['type']);

		// update with revision check, source change frees the old address
		$u = $this->routes()->updateRedirect($r['id'], ['source' => '/old-b/', 'target' => ['url' => 'https://example.com/x?y=1'], 'status' => 302], 1);
		self::assertSame(2, $u['revision']);
		self::assertSame('https://example.com/x?y=1', $u['target_url']);
		try {
			$this->routes()->updateRedirect($r['id'], ['source' => '/old-b/', 'target' => ['path' => '/z/']], 1);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_revision_conflict', $e->errorCode);
			self::assertSame(2, $e->extra['current_revision']);
		}
		$this->routes()->deleteRedirect($r['id'], 'cleanup');
		self::assertArrayNotHasKey($r['id'], $this->store->rows);
		self::assertContains('redirect.delete', array_column($this->journal(), 'action'));
		self::assertSame('cleanup', array_column($this->journal(), 'note', 'action')['redirect.delete']);
	}

	public function testRedirectValidationAndDryRun(): void
	{
		$cases = [
			[[], 'trl_validation_failed'],
			[['source' => '/a/', 'target' => ['path' => '/b/'], 'status' => 307], 'trl_validation_failed'],
			[['source' => '/a/', 'target' => ['path' => '/b/', 'url' => 'https://x.test/']], 'trl_route_invalid_target'],
			[['source' => '/a/', 'target' => ['url' => 'javascript:alert(1)']], 'trl_route_invalid_target'],
			[['source' => '/a/', 'target' => ['url' => 'https://user:pw@x.test/']], 'trl_route_invalid_target'],
			[['source' => '/a/', 'target' => ['landing_id' => 'nope']], 'trl_route_invalid_target'],
			[['source' => 'a', 'target' => ['path' => '/b/']], 'trl_route_invalid_path'],
			[['source' => '/wp-admin/x/', 'target' => ['path' => '/b/']], 'trl_route_conflict'],
			[['source' => '/a/', 'target' => ['path' => '/b/'], 'extra' => 1], 'trl_validation_failed'],
		];
		foreach ($cases as [$input, $code]) {
			try {
				$this->routes()->createRedirect($input);
				self::fail(json_encode($input));
			} catch (TrlException $e) {
				self::assertSame($code, $e->errorCode, json_encode($input));
			}
		}
		$dry = $this->routes()->createRedirect(['source' => '/a/', 'target' => ['path' => '/b/']], true);
		self::assertTrue($dry['dry_run']);
		self::assertSame([], $this->store->rows);
		self::assertSame([], $this->purges());
	}

	public function testDeleteRouteProtectsLiveAndWorking(): void
	{
		$a = self::landingId('a');
		$live = $this->routes()->activate($a, ['path' => '/a/']);
		try {
			$this->routes()->deleteRoute($live['route']['id']);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_protected', $e->errorCode);
		}
		$gone = $this->routes()->retire($a, '410');
		$this->routes()->deleteRoute($gone['route']['id']);
		self::assertTrue($this->routes()->check('/a/', self::landingId('b'))['available'], 'freed');
	}

	public function testRouteMapFollowsCommitsNotRollbacks(): void
	{
		$map = $this->c->get(RouteMap::class);
		self::assertNull($map->lookup('/promo'));
		$this->routes()->activate(self::landingId('a'), ['path' => '/promo/']);
		self::assertSame('live', $map->lookup('/promo')['type']);
		$version = get_option(RouteMap::OPTION);
		try {
			Tx::run(function (): void {
				$this->routes()->activate(self::landingId('b'), ['path' => '/other/']);
				throw new \RuntimeException('boom');
			});
		} catch (\RuntimeException) {
		}
		self::assertSame($version, get_option(RouteMap::OPTION), 'rollback keeps the map version');
		self::assertNull($map->lookup('/other'));
	}

	public function testRouteMapIsBuiltOncePerTransaction(): void
	{
		// rows written behind the map's back show whether it is read again
		$store = $this->store;
		$store->insert(['path' => '/a/', 'path_hash' => 'h1', 'type' => 'live', 'landing_id' => self::landingId('a')]);
		$map = new RouteMap($store);
		Tx::run(function () use ($map, $store): void {
			self::assertSame('/a/', $map->liveOf(self::landingId('a'))['path']);
			$store->insert(['path' => '/b/', 'path_hash' => 'h2', 'type' => 'live', 'landing_id' => self::landingId('b')]);
			self::assertNull($map->liveOf(self::landingId('b')), 'the map of this transaction is kept');
			$map->invalidate();
			self::assertSame('/b/', $map->liveOf(self::landingId('b'))['path'], 'rebuilt after a change of routes');
			$store->insert(['path' => '/c/', 'path_hash' => 'h3', 'type' => 'live', 'landing_id' => self::landingId('c')]);
		});
		try {
			Tx::run(function () use ($map, $store): void {
				self::assertSame('/c/', $map->liveOf(self::landingId('c'))['path'], 'a new transaction reads the table again');
				$store->insert(['path' => '/d/', 'path_hash' => 'h4', 'type' => 'live', 'landing_id' => self::landingId('d')]);
				throw new \RuntimeException('boom');
			});
		} catch (\RuntimeException) {
		}
		$store->insert(['path' => '/e/', 'path_hash' => 'h5', 'type' => 'live', 'landing_id' => self::landingId('e')]);
		Tx::run(function () use ($map): void {
			self::assertSame('/e/', $map->liveOf(self::landingId('e'))['path'], 'not the copy of a rolled-back transaction');
		});
	}

	public function testNormalizeAndCheckContract(): void
	{
		self::assertSame('/Visa/%D1%80%D1%83/', $this->routes()->normalize('/Visa/ру'));
		$c = $this->routes()->check('/en/visa');
		self::assertSame('https://site.example/en/visa/', $c['url']);
		self::assertTrue($c['available']);
		self::assertTrue($c['nginx_cache']);
	}

	private function expectLoop(array $input): void
	{
		try {
			$this->routes()->createRedirect($input);
			self::fail('no loop');
		} catch (TrlException $e) {
			self::assertSame('trl_route_redirect_loop', $e->errorCode);
		}
	}
}
