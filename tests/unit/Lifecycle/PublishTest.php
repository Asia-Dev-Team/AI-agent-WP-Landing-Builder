<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle;

use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PageResponder;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\RenderCacheStore;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\LifecycleTestCase;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\Sent;

final class PublishTest extends LifecycleTestCase
{
	private function publisher(): Publisher
	{
		return $this->c->get(Publisher::class);
	}

	public function testPublishCreatesVersionSwitchesRoutesCallsHooksAndPurges(): void
	{
		$this->landings->add('lnd_a', self::doc('/promo/', ['expiry' => ['to' => '2030-01-01T00:00:00Z', 'on_expire' => '410']]));
		$r = $this->publisher()->publish('lnd_a', ['note' => 'first']);

		self::assertSame('published', $r['status']);
		self::assertSame(1, $r['version']['number']);
		self::assertTrue($r['version']['created']);
		self::assertSame('http://example.test/promo/', $r['url']);
		self::assertSame('queued', $r['indexing']['status']);
		self::assertSame('done', $r['cache']['purge']['status']);
		self::assertContains('http://example.test/promo/', $this->purger->all());
		$rec = $this->landings->get('lnd_a');
		self::assertSame($r['version']['id'], $rec['published_version_id']);
		// route meta for the request handler: indexable, expiry of the version, version id
		$meta = $this->routes->meta['lnd_a'];
		self::assertTrue($meta['indexable']);
		self::assertSame('410', $meta['expiry']['on_expire']);
		self::assertSame($r['version']['id'], $meta['version_id']);
		self::assertSame([['publish', 'lnd_a', $r['version']['id'], 'http://example.test/promo/']], $this->hook->calls);
		self::assertSame($r['version']['id'], $this->snapshots->written[0][0]);
		$actions = array_column($this->table('log'), 'action');
		self::assertContains('version.create', $actions);
		self::assertContains('publish', $actions);
		self::assertSame('first', $this->table('versions')[0]['note']);
	}

	public function testRepublishingAnUnchangedWorkingCopyReusesTheVersion(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$first = $this->publisher()->publish('lnd_a');
		$again = $this->publisher()->publish('lnd_a');
		self::assertFalse($again['version']['created']);
		self::assertSame($first['version']['id'], $again['version']['id']);
		self::assertCount(1, $this->table('versions'));
	}

	public function testBlockingErrorsStopPublishingAndChangeNothing(): void
	{
		$this->landings->add('lnd_a', self::doc('/taken/'));
		$this->routes->taken = ['/taken/'];
		try {
			$this->publisher()->publish('lnd_a');
			self::fail('expected trl_publish_blocked');
		} catch (TrlException $e) {
			self::assertSame('trl_publish_blocked', $e->errorCode);
			self::assertSame('/route/path', $e->errors[0]['path']);
			self::assertSame('trl_route_conflict', $e->errors[0]['code']);
		}
		self::assertSame('draft', $this->landings->get('lnd_a')['status']);
		self::assertSame([], $this->table('versions'));
		self::assertSame([], $this->routes->applied);
		self::assertSame([], $this->hook->calls);
	}

	public function testMissingPathBlocks(): void
	{
		$this->landings->add('lnd_a', ['format_version' => 1, 'meta' => ['lang' => 'ru']]);
		self::assertTrlError('trl_publish_blocked', fn () => $this->publisher()->publish('lnd_a'));
	}

	public function testDryRunWritesNothing(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$r = $this->publisher()->publish('lnd_a', ['dry_run' => true]);
		self::assertTrue($r['dry_run']);
		self::assertTrue($r['publishable']);
		self::assertTrue($r['version']['created']);
		self::assertSame([], $this->table('versions'));
		self::assertSame('draft', $this->landings->get('lnd_a')['status']);
	}

	public function testStaleIfMatchIsAConflict(): void
	{
		$this->landings->add('lnd_a', self::doc());
		self::assertTrlError('trl_revision_conflict', fn () => $this->publisher()->publish('lnd_a', ['expected_revision' => 5]));
	}

	public function testWorkingCopyEditsDoNotChangeThePublicPageUntilPublished(): void
	{
		$this->landings->add('lnd_a', self::doc('/promo/', ['meta' => ['name' => 'Old', 'lang' => 'ru']]));
		$v1 = $this->publisher()->publish('lnd_a')['version']['id'];
		$doc = $this->landings->get('lnd_a')['document'];
		$doc['meta']['lang'] = 'en';
		$this->landings->saveDocument('lnd_a', $doc, 1, 'update', 'edit');
		$html = $this->c->get(PageResponder::class)->page('lnd_a', $v1, 'http://example.test/promo/', time())['html'];
		self::assertStringContainsString('<html lang="ru"', $html);
		$v2 = $this->publisher()->publish('lnd_a')['version'];
		self::assertSame(2, $v2['number']);
		$html = $this->c->get(PageResponder::class)->page('lnd_a', $v2['id'], 'http://example.test/promo/', time())['html'];
		self::assertStringContainsString('<html lang="en"', $html);
	}

	public function testRollbackPublishesAnEarlierVersionAndDropsTheOldRenderCache(): void
	{
		$this->landings->add('lnd_a', self::doc('/a/'));
		$v1 = $this->publisher()->publish('lnd_a')['version']['id'];
		$doc = $this->landings->get('lnd_a')['document'];
		$doc['route']['path'] = '/b/';
		$this->landings->saveDocument('lnd_a', $doc, 1, 'update', 'move');
		$v2 = $this->publisher()->publish('lnd_a')['version']['id'];
		$this->c->get(PageResponder::class)->page('lnd_a', $v2, 'http://example.test/b/', time());
		self::assertCount(1, $this->table('render_cache'));

		self::assertSame($v1, $this->publisher()->previousVersion('lnd_a')['id']);
		$r = $this->publisher()->publish('lnd_a', ['version' => $v1, 'action' => 'rollback']);
		self::assertSame($v1, $r['version']['id']);
		self::assertFalse($r['version']['created']);
		self::assertSame($v2, $r['previous_version_id']);
		self::assertSame('http://example.test/a/', $r['url']);
		self::assertSame([], $this->table('render_cache'));
		self::assertContains('http://example.test/b/', $this->purger->all());
	}

	public function testUnpublishWithBehaviorAndHooks(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$this->publisher()->publish('lnd_a');
		$r = $this->publisher()->unpublish('lnd_a', ['behavior' => 'redirect', 'target' => '/other/', 'status' => 302, 'note' => 'season over']);
		self::assertSame('unpublished', $r['status']);
		self::assertSame('redirect', $r['route']['type']);
		self::assertNull($this->landings->get('lnd_a')['published_version_id']);
		self::assertSame(['unpublish', 'lnd_a', 'redirect', 'http://example.test/promo/', 'http://example.test/other/'], $this->hook->calls[1]);
		self::assertSame('redirect', $this->routes->applied[1][0]['behavior']);
		self::assertSame(302, $this->routes->applied[1][0]['status']);
	}

	public function testUnpublishInputAndState(): void
	{
		$this->landings->add('lnd_a', self::doc());
		try {
			$this->publisher()->unpublish('lnd_a', ['behavior' => '404']);
			self::fail('not published');
		} catch (TrlException $e) {
			self::assertSame('trl_lifecycle_not_published', $e->errorCode);
		}
		foreach ([[['behavior' => '500'], '/behavior'], [['behavior' => 'redirect'], '/target'], [['behavior' => 'redirect', 'target' => '/x/', 'status' => 307], '/status']] as [$in, $path]) {
			try {
				Publisher::unpublishInput($in, 'lnd_a');
				self::fail($path);
			} catch (TrlException $e) {
				self::assertSame($path, $e->errors[0]['path']);
			}
		}
	}

	public function testPublicationInvalidatesLanguageNeighboursAndDependentPages(): void
	{
		$this->landings->add('lnd_ru', self::doc('/ru/'));
		$this->landings->add('lnd_en', self::doc('/en/'));
		$this->landings->add('lnd_hub', self::doc('/hub/'));
		$this->resources->add(['id' => 'res_group', 'type' => 'lang_group', 'payload' => ['members' => [['landing_id' => 'lnd_ru', 'lang' => 'ru'], ['landing_id' => 'lnd_en', 'lang' => 'en']]]]);
		$ru = $this->publisher()->publish('lnd_ru')['version']['id'];
		$hub = $this->publisher()->publish('lnd_hub')['version']['id'];
		$cache = $this->c->get(PageResponder::class);
		$cache->page('lnd_ru', $ru, 'http://example.test/ru/', time());
		$cache->page('lnd_hub', $hub, 'http://example.test/hub/', time());
		$this->deps->published['landing:lnd_en'] = ['lnd_hub'];
		// Routing's language alternates: the published members of the group
		add_filter(\AsiaDevTeam\LandingBuilder\Core\Hooks::LANG_ALTERNATES, fn (mixed $v, string $id): array => in_array($id, ['lnd_ru', 'lnd_en'], true)
			? array_map(static fn (string $l): array => ['landing_id' => $l], array_values(array_filter(['lnd_ru', 'lnd_en'], fn (string $l): bool => $this->landings->get($l)['status'] === 'published')))
			: [], 10, 2);
		$this->purger->calls = [];

		$r = $this->publisher()->publish('lnd_en');
		self::assertEqualsCanonicalizing(['lnd_ru', 'lnd_hub'], $r['cache']['affected_landings']);
		self::assertSame([], $this->table('render_cache'));
		self::assertEqualsCanonicalizing(['http://example.test/en/', 'http://example.test/ru/', 'http://example.test/hub/'], $this->purger->all());
	}

	public function testVersionStoreNumbersAndLookups(): void
	{
		$store = $this->c->get(VersionStore::class);
		$this->landings->add('lnd_a', self::doc());
		$this->landings->add('lnd_b', self::doc('/b/'));
		$v1 = $this->publisher()->publish('lnd_a')['version'];
		$doc = $this->landings->get('lnd_a')['document'] + ['seo' => ['title' => 'T']];
		$this->landings->saveDocument('lnd_a', $doc, 1, 'update', 'edit');
		$v2 = $this->publisher()->publish('lnd_a')['version'];
		self::assertSame([1, 2], [$v1['number'], $v2['number']]);
		self::assertSame($v1['id'], $store->ofLanding('lnd_a', 1, false)['id']);
		self::assertSame($v2['id'], $store->ofLanding('lnd_a', '2', false)['id']);
		self::assertSame($v2['id'], $store->latest('lnd_a')['id']);
		self::assertSame($v1['id'], $store->before('lnd_a', 2)['id']);
		self::assertSame(2, $store->versions('lnd_a', 10, 0)['total']);
		self::assertSame(VersionStore::checksum($store->version($v2['id'])['snapshot']), $v2['checksum']);
		self::assertTrlError('trl_not_found', static fn () => $store->ofLanding('lnd_b', $v1['id']));
	}

	public function testResponderServesThePublishedVersion(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$v = $this->publisher()->publish('lnd_a')['version']['id'];
		try {
			$this->c->get(PageResponder::class)->respond(['route_id' => 'rte_1', 'landing_id' => 'lnd_a', 'version_id' => $v, 'url' => 'http://example.test/promo/', 'nginx_cache' => true, 'indexable' => true, 'expires_at' => null], false);
		} catch (Sent $s) {
			self::assertSame(200, $s->status);
			self::assertStringContainsString('trl-l-lnd_a', $s->body);
			self::assertCount(1, $this->c->get(RenderCacheStore::class)->variants($v));
			return;
		}
		self::fail('no response');
	}

	public function testAFailingHookRollsEverythingBack(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$this->hook->fail = true;
		self::assertTrlError('trl_internal', fn () => $this->publisher()->publish('lnd_a'));
		self::assertSame('draft', $this->landings->get('lnd_a')['status']);
		self::assertNull($this->landings->get('lnd_a')['published_version_id']);
		self::assertSame([], $this->table('versions'), 'the version is rolled back with the switch');
		self::assertSame([], $this->routes->live, 'the route switch is rolled back');
		self::assertNotContains('publish', array_column($this->table('log'), 'action'));
		self::assertSame([], $this->purger->calls, 'nothing is purged');
	}

	public function testAFailingDependencyLookupInsideTheTransactionFailsThePublication(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$this->deps->fail = true;
		self::assertTrlError('trl_internal', fn () => $this->publisher()->publish('lnd_a'));
		self::assertSame('draft', $this->landings->get('lnd_a')['status']);
		// outside a transaction the cache invalidation only logs
		$res = $this->c->get(\AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Invalidator::class)->onMedia([12]);
		self::assertSame([], $res['landings']);
		self::assertStringContainsString('dependents failed', $this->errorLog());
	}

	public function testStaleIfMatchUnderTheLock(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$this->publisher()->publish('lnd_a');
		self::assertTrlError('trl_revision_conflict', fn () => $this->publisher()->unpublish('lnd_a', ['behavior' => '404', 'expected_revision' => 9]));
		self::assertSame('published', $this->landings->get('lnd_a')['status']);
	}
}
