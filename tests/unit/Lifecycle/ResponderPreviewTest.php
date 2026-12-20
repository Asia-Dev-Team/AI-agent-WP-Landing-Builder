<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle;

use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PageResponder;
use AsiaDevTeam\LandingBuilder\Lifecycle\Http\PreviewHandler;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\PreviewTokenStore;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\LifecycleTestCase;
use AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support\Sent;

final class ResponderPreviewTest extends LifecycleTestCase
{
	private function serve(array $match, bool $head = false): Sent
	{
		try {
			$this->c->get(PageResponder::class)->respond($match, $head);
		} catch (Sent $s) {
			return $s;
		}
		self::fail('no response');
	}

	private function publish(array $doc): string
	{
		$this->landings->add('lnd_a', $doc);
		return $this->c->get(Publisher::class)->publish('lnd_a')['version']['id'];
	}

	private static function match(string $v, array $extra = []): array
	{
		return $extra + ['route_id' => 'rte_1', 'landing_id' => 'lnd_a', 'version_id' => $v, 'url' => 'http://example.test/promo/', 'nginx_cache' => true, 'indexable' => true, 'expires_at' => null];
	}

	public function testMissThenHitWithCachingHeaders(): void
	{
		$v = $this->publish(self::doc());
		$first = $this->serve(self::match($v));
		self::assertSame('MISS', $first->headers['X-TRL-Cache']);
		self::assertSame('no-cache', $first->headers['Cache-Control']);
		self::assertSame('3600', $first->headers['X-Accel-Expires']);
		self::assertSame('text/html; charset=UTF-8', $first->headers['Content-Type']);
		self::assertStringContainsString('trl;desc="miss"', $first->headers['Server-Timing']);
		self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $first->headers['ETag']);
		$second = $this->serve(self::match($v));
		self::assertSame('HIT', $second->headers['X-TRL-Cache']);
		self::assertSame($first->headers['ETag'], $second->headers['ETag']);
		self::assertSame($first->body, $second->body);
	}

	public function testConditionalRequestAndHead(): void
	{
		$v = $this->publish(self::doc());
		$etag = $this->serve(self::match($v))->headers['ETag'];
		$_SERVER['HTTP_IF_NONE_MATCH'] = 'W/' . $etag;
		self::assertSame(304, $this->serve(self::match($v))->status);
		unset($_SERVER['HTTP_IF_NONE_MATCH']);
		$head = $this->serve(self::match($v), true);
		self::assertSame(200, $head->status);
		self::assertSame('', $head->body);
		self::assertArrayHasKey('ETag', $head->headers);
	}

	public function testNginxTtlNeverPastBoundariesAndOffForUncacheableRoutes(): void
	{
		$v = $this->publish(self::doc());
		$r = $this->c->get(PageResponder::class);
		$now = 1_800_000_000;
		self::assertSame(600, $r->ttl(self::match($v, ['expires_at' => $now + 600]), null, $now));
		self::assertSame(120, $r->ttl(self::match($v, ['expires_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 600)]), $now + 120, $now));
		self::assertSame(0, $r->ttl(self::match($v, ['nginx_cache' => false]), null, $now));
		self::assertSame(0, $r->ttl(self::match($v, ['expires_at' => $now - 5]), null, $now));
		self::assertSame(3600, $r->ttl(self::match($v), null, $now));
	}

	public function testStaleVariantsAreRenderedAgain(): void
	{
		$soon = time() + 60;
		$v = $this->publish(self::doc('/promo/', ['$computed' => ['next_boundary' => gmdate('Y-m-d\TH:i:s\Z', $soon)]]));
		$r = $this->c->get(PageResponder::class);
		$page = $r->page('lnd_a', $v, 'http://example.test/promo/', time());
		self::assertSame($soon, $page['envelope']['valid_until']);
		self::assertSame('HIT', $r->page('lnd_a', $v, 'http://example.test/promo/', time())['state']);
		self::assertSame('MISS', $r->page('lnd_a', $v, 'http://example.test/promo/', $soon)['state'], 'past the validity boundary');
		self::assertLessThanOrEqual(60, (int) $this->serve(self::match($v))->headers['X-Accel-Expires']);

		// a landing it links to moved: the stored variant is stale
		self::assertFalse($r->fresh(['v' => 1, 'valid_until' => null, 'links' => ['lnd_other' => 'http://example.test/old/']], time()));
		$this->routes->live['lnd_other'] = '/old/';
		self::assertTrue($r->fresh(['v' => 1, 'valid_until' => null, 'links' => ['lnd_other' => 'http://example.test/old/']], time()));

		// another public URL — another variant
		self::assertNotSame($r->variant($v, 'http://example.test/promo/'), $r->variant($v, 'http://example.test/other/'));

		// live defaults changed (PATCH /defaults): another variant, the page is rendered again
		$before = $r->variant($v, 'http://example.test/promo/');
		update_option(\AsiaDevTeam\LandingBuilder\Core\Defaults::REVISION_OPTION, 7);
		self::assertNotSame($before, $r->variant($v, 'http://example.test/promo/'));
		self::assertSame('MISS', $r->page('lnd_a', $v, 'http://example.test/promo/', time())['state']);
	}

	public function testModuleVersionChangesWithThisOutput(): void
	{
		$main = (string) file_get_contents(TRL_TESTS_PLUGIN_DIR . '/ai-agent-wp-landing-builder.php');
		self::assertSame(1, preg_match("/const TRL_VERSION = '([^']+)';/", $main, $m));
		self::assertTrue(version_compare($m[1], '0.3.0', '>='), 'the render cache variant depends on TRL_VERSION');
		self::assertStringContainsString(' * Version: ' . $m[1] . "\n", $main, 'plugin header and constant agree');
	}

	public function testNotIndexableRouteGetsNoindex(): void
	{
		$v = $this->publish(self::doc());
		self::assertSame('noindex', $this->serve(self::match($v, ['indexable' => false]))->headers['X-Robots-Tag']);
	}

	private function preview(string $token, string $method = 'GET'): Sent
	{
		$_GET = [PreviewTokenStore::PARAM => $token];
		$_SERVER['REQUEST_URI'] = '/?trl_preview=' . $token;
		$_SERVER['REQUEST_METHOD'] = $method;
		try {
			$this->c->get(PreviewHandler::class)->handle(true);
		} catch (Sent $s) {
			return $s;
		}
		self::fail('no response');
	}

	public function testPreviewLinkLifecycle(): void
	{
		$this->landings->add('lnd_a', self::doc('/promo/', ['meta' => ['name' => 'Draft', 'lang' => 'de']]));
		$res = $this->dispatch('POST', '/landings/lnd_a/preview-links', [], [], ['ttl' => 3600, 'note' => 'for the owner']);
		self::assertSame(201, $res->get_status());
		$link = $res->get_data();
		self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $link['token']);
		self::assertSame('http://example.test/?trl_preview=' . $link['token'], $link['url']);
		self::assertSame(hash('sha256', $link['token']), $this->table('preview_tokens')[0]['token_hash']);
		self::assertStringNotContainsString($link['token'], (string) json_encode($this->table('preview_tokens')));

		$page = $this->preview($link['token']);
		self::assertSame(200, $page->status);
		self::assertSame('private, no-store, max-age=0', $page->headers['Cache-Control']);
		self::assertSame('0', $page->headers['X-Accel-Expires']);
		self::assertStringStartsWith('noindex', $page->headers['X-Robots-Tag']);
		self::assertSame('no-referrer', $page->headers['Referrer-Policy']);
		self::assertMatchesRegularExpression('#<head>\s*<meta charset="utf-8">\s*<meta name="referrer" content="no-referrer">#', $page->body);
		self::assertStringContainsString('lang="de"', $page->body);

		$list = $this->dispatch('GET', '/landings/lnd_a/preview-links')->get_data();
		self::assertSame('active', $list[0]['status']);
		self::assertArrayNotHasKey('token', $list[0]);

		$del = $this->dispatch('DELETE', '/landings/lnd_a/preview-links/' . $link['id'], ['X-Agent-Confirm' => $link['id']]);
		self::assertSame('revoked', $del->get_data()['status']);
		self::assertSame(410, $this->preview($link['token'])->status);
		self::assertSame(404, $this->preview(str_repeat('a', 43))->status);
		self::assertSame(405, $this->preview($link['token'], 'POST')->status);
		self::assertContains('preview.revoke', array_column($this->table('log'), 'action'));
	}

	public function testPreviewOfAVersionAndExpiry(): void
	{
		$v = $this->publish(self::doc('/promo/', ['meta' => ['name' => 'V1', 'lang' => 'ru']]));
		$doc = $this->landings->get('lnd_a')['document'];
		$doc['meta']['lang'] = 'en';
		$this->landings->saveDocument('lnd_a', $doc, 1, 'update', 'edit');
		$made = $this->c->get(PreviewTokenStore::class)->create('lnd_a', $v, 60, null, time());
		self::assertStringContainsString('lang="ru"', $this->preview($made['token'])->body, 'the version, not the working copy');
		self::assertSame('ver', explode('_', $this->preview($made['token'])->headers['X-TRL-Preview'])[0]);
		$old = $this->c->get(PreviewTokenStore::class)->create('lnd_a', null, 60, null, time() - 120);
		self::assertSame(410, $this->preview($old['token'])->status);
		self::assertSame('expired', $this->c->get(PreviewTokenStore::class)->link($old['record']['id'], 'lnd_a', time())['status']);
		$bad = $this->dispatch('POST', '/landings/lnd_a/preview-links', [], [], ['ttl' => 10]);
		self::assertSame('trl_validation_failed', self::code($bad));
	}

	public function testNoTokenLeavesTheRequestToOthers(): void
	{
		self::assertTrue($this->c->get(PreviewHandler::class)->handle(true));
		self::assertFalse($this->c->get(PreviewHandler::class)->handle(false));
	}

	/** A <head> contributor that fails while $fail is set (a broken module). */
	private function breakRendering(): \stdClass
	{
		$flag = new \stdClass();
		$flag->fail = true;
		$this->c->get(\AsiaDevTeam\LandingBuilder\Core\Registry::class)->add(\AsiaDevTeam\LandingBuilder\Core\Registry::HEAD, new class ($flag) implements \AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface {
			public function __construct(private readonly \stdClass $flag)
			{
			}

			public function head(\AsiaDevTeam\LandingBuilder\Core\Render\ComputedState $state, \AsiaDevTeam\LandingBuilder\Core\Render\RenderContext $ctx): array
			{
				if ($this->flag->fail) {
					throw new \RuntimeException('module broke');
				}
				return [];
			}
		});
		$flag->fail = false;
		return $flag;
	}

	public function testARenderFailureServesTheStoredCopyOrFails(): void
	{
		$flag = $this->breakRendering();
		$v = $this->publish(self::doc());
		$this->serve(self::match($v));
		$flag->fail = true;
		$stale = $this->serve(self::match($v, ['url' => 'http://example.test/moved/']));
		self::assertSame(200, $stale->status);
		self::assertSame('STALE', $stale->headers['X-TRL-Cache']);
		self::assertSame('0', $stale->headers['X-Accel-Expires']);
		self::assertStringContainsString('module broke', $this->errorLog());
		$this->db->tables['wp_trl_render_cache'] = [];
		$this->expectException(\RuntimeException::class);
		$this->serve(self::match($v));
	}

	public function testPreviewFailureIsA503WithProtectiveHeaders(): void
	{
		$flag = $this->breakRendering();
		$this->landings->add('lnd_a', self::doc());
		$made = $this->c->get(PreviewTokenStore::class)->create('lnd_a', null, 600, null, time());
		$flag->fail = true;
		$page = $this->preview($made['token']);
		self::assertSame(503, $page->status);
		self::assertSame('private, no-store, max-age=0', $page->headers['Cache-Control']);
		self::assertStringStartsWith('noindex', $page->headers['X-Robots-Tag']);
		self::assertSame('no-referrer', $page->headers['Referrer-Policy']);
	}

	public function testPreviewLinkTokenIsNeverStoredByIdempotency(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$a = $this->dispatch('POST', '/landings/lnd_a/preview-links', ['Idempotency-Key' => 'k-1'], [], [])->get_data();
		$b = $this->dispatch('POST', '/landings/lnd_a/preview-links', ['Idempotency-Key' => 'k-1'], [], [])->get_data();
		self::assertNotSame($a['token'], $b['token'], 'a repeat makes a new link');
		self::assertSame([], $this->table('idempotency'));
		self::assertStringNotContainsString($a['token'], (string) json_encode($this->db->tables));
	}

	public function testPreviewLinkIsNotAvailableInsideBatch(): void
	{
		$this->landings->add('lnd_a', self::doc());
		$match = $this->c->get(\AsiaDevTeam\LandingBuilder\Api\Routes::class)->match('POST', '/landings/lnd_a/preview-links');
		self::assertFalse($match[0]['batch'], 'a batch answer is kept by Idempotency-Key with the token');
		$res = $this->dispatch('POST', '/batch', ['Idempotency-Key' => 'k-2'], [], ['operations' => [['method' => 'POST', 'path' => '/landings/lnd_a/preview-links', 'body' => []]]]);
		self::assertSame('trl_batch_failed', $res->get_data()['code'] ?? null);
		self::assertSame('trl_not_found', $res->get_data()['data']['results'][0]['body']['code'] ?? null, 'no route in a batch');
		self::assertStringNotContainsString('"token"', (string) json_encode($this->db->tables));
	}
}
