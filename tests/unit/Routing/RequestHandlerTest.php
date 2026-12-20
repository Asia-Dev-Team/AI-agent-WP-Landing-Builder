<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use AsiaDevTeam\LandingBuilder\Core\Contracts\PageResponderInterface;
use AsiaDevTeam\LandingBuilder\Routing\Http\RequestHandler;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\EmittedResponse;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

final class RequestHandlerTest extends RoutingTestCase
{
	/** @var list<array{0: array, 1: bool}> */
	public static array $responded = [];

	protected function setUp(): void
	{
		parent::setUp();
		self::$responded = [];
	}

	private function withResponder(): void
	{
		$this->c->instance(PageResponderInterface::class, new class implements PageResponderInterface {
			public function respond(array $match, bool $headOnly): never
			{
				RequestHandlerTest::$responded[] = [$match, $headOnly];
				throw new EmittedResponse(200, ['X-From' => 'responder'], $headOnly ? '' : '<html>page</html>');
			}
		});
	}

	private function request(string $uri, string $method = 'GET'): EmittedResponse|bool
	{
		$_SERVER['REQUEST_URI'] = $uri;
		$_SERVER['REQUEST_METHOD'] = $method;
		parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
		try {
			$r = $this->c->get(RequestHandler::class)->handle(true);
			return $r === true;
		} catch (EmittedResponse $e) {
			return $e;
		}
	}

	public function testNotOursGoesToWordPress(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/promo/']);
		self::assertTrue($this->request('/some-post/'));
		self::assertTrue($this->request('/wp-json/ai-landing/v1/routes'));
		self::assertTrue($this->request('/promo/?rest_route=/x'));
		self::assertTrue($this->request('/a%2Fb/'));
		self::assertFalse($this->c->get(RequestHandler::class)->handle(false), 'someone answered before');
	}

	public function testLiveRouteGoesToTheResponder(): void
	{
		$this->withResponder();
		$a = self::landingId('a');
		$this->routes()->activate($a, ['path' => '/promo/'], ['version_id' => 'ver_x', 'indexable' => false]);
		$r = $this->request('/promo/?utm_source=x');
		self::assertSame(200, $r->status);
		[$match, $head] = self::$responded[0];
		self::assertFalse($head);
		self::assertSame('live', $match['type']);
		self::assertSame($a, $match['landing_id']);
		self::assertSame('https://site.example/promo/', $match['url']);
		self::assertSame('utm_source=x', $match['query']);
		self::assertSame('ver_x', $match['version_id']);
		self::assertFalse($match['indexable']);
		self::assertTrue($match['nginx_cache']);
		$this->request('/promo/', 'HEAD');
		self::assertTrue(self::$responded[1][1], 'HEAD is passed on');
	}

	public function testAnotherHostRedirectsToTheSiteHost(): void
	{
		$this->withResponder();
		$this->routes()->activate(self::landingId('a'), ['path' => '/promo/']);
		try {
			$_SERVER['HTTP_HOST'] = 'www.site.example';
			$r = $this->request('/promo/?utm_source=x');
			self::assertSame(301, $r->status);
			self::assertSame('https://site.example/promo/?utm_source=x', $r->headers['Location']);
			self::assertSame('0', $r->headers['X-Accel-Expires']);
			self::assertStringContainsString('no-store', $r->headers['Cache-Control']);
			self::assertSame([], self::$responded);
			$_SERVER['HTTP_HOST'] = 'Site.EXAMPLE.';
			self::assertSame(200, $this->request('/promo/')->status, 'case and the final dot do not matter');
			$_SERVER['HTTP_HOST'] = 'www.site.example';
			self::assertTrue($this->request('/some-post/'), 'not ours: WordPress decides');
		} finally {
			unset($_SERVER['HTTP_HOST']);
		}
		self::assertSame(200, $this->request('/promo/')->status, 'no Host (CLI): no check');
	}

	public function testNonCanonicalFormsRedirectWithTheQuery(): void
	{
		$this->withResponder();
		$this->routes()->activate(self::landingId('a'), ['path' => '/Туры/Promo/']);
		$canonical = '/%D0%A2%D1%83%D1%80%D1%8B/Promo/';
		foreach (['/туры/promo/', '/%d0%a2%d1%83%d1%80%d1%8b/Promo/', '/%D0%A2%D1%83%D1%80%D1%8B/Promo', '/%D0%A2%D1%83%D1%80%D1%8B//Promo/', "/Туры/Promo/"] as $uri) {
			$r = $this->request($uri . '?a=1&b=2');
			self::assertSame(301, $r->status, $uri);
			self::assertSame('https://site.example' . $canonical . '?a=1&b=2', $r->headers['Location']);
			self::assertSame('ai-agent-wp-landing-builder', $r->headers['X-Redirect-By']);
			self::assertSame('0', $r->headers['X-Accel-Expires']);
		}
		self::assertSame(200, $this->request($canonical)->status);
	}

	public function testRedirectRoutes(): void
	{
		$a = self::landingId('a');
		$this->routes()->activate($a, ['path' => '/new/']);
		$this->routes()->createRedirect(['source' => '/old/', 'target' => ['landing_id' => $a]]);
		$this->routes()->createRedirect(['source' => '/ext/', 'target' => ['url' => 'https://example.com/x?y=1'], 'status' => 302]);
		$r = $this->request('/OLD?utm=1');
		self::assertSame(301, $r->status, 'redirect routes answer straight from any form of the source');
		self::assertSame('https://site.example/new/?utm=1', $r->headers['Location']);
		self::assertSame('public, max-age=3600', $r->headers['Cache-Control']);
		$r = $this->request('/ext/?z=2');
		self::assertSame(302, $r->status);
		self::assertSame('https://example.com/x?y=1&z=2', $r->headers['Location']);
		self::assertStringContainsString('no-store', $r->headers['Cache-Control']);
		self::assertSame('', $r->body);
	}

	public function testRedirectToAnUnpublishedLandingFollowsItsRetiredRoute(): void
	{
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->activate($a, ['path' => '/a/']);
		$this->routes()->activate($b, ['path' => '/b/']);
		$this->routes()->createRedirect(['source' => '/to-a/', 'target' => ['landing_id' => $a]]);
		$this->routes()->retire($a, 'redirect', ['landing_id' => $b]);
		$r = $this->request('/to-a/');
		self::assertSame(301, $r->status);
		self::assertSame('https://site.example/b/', $r->headers['Location'], 'one hop, no chain');
		$this->routes()->activate($a, ['path' => '/a/']);
		$this->routes()->retire($a, '410');
		self::assertSame(410, $this->request('/to-a/')->status);
	}

	public function testGoneNotFoundAndWorking(): void
	{
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->activate($b, ['path' => '/b/']);
		$this->routes()->activate($a, ['path' => '/a/']);
		$this->routes()->retire($a, '410', ['landing_id' => $b]);
		$r = $this->request('/a/');
		self::assertSame(410, $r->status);
		self::assertStringContainsString('href="https://site.example/b/"', $r->body);
		self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $r->body);
		self::assertSame('noindex, nofollow', $r->headers['X-Robots-Tag']);
		self::assertSame('<https://site.example/b/>; rel="alternate"', $r->headers['Link']);
		self::assertSame('0', $r->headers['X-Accel-Expires']);

		$this->routes()->activate($a, ['path' => '/a/']);
		$this->routes()->retire($a, '404');
		self::assertSame(404, $this->request('/a/')->status);

		$this->routes()->reserve(self::landingId('c'), ['path' => '/draft-path/']);
		$r = $this->request('/draft-path/');
		self::assertSame(404, $r->status, 'a reserved path never reaches WordPress slug guessing');
		self::assertSame('noindex, nofollow', $r->headers['X-Robots-Tag']);
		$head = $this->request('/draft-path/', 'HEAD');
		self::assertSame('', $head->body);
	}

	public function testReplacementUrlCannotInjectLinkParameters(): void
	{
		$a = self::landingId('a');
		$this->routes()->activate($a, ['path' => '/a/']);
		try {
			$this->routes()->retire($a, '410', ['url' => 'https://example.org/x>;rel="stylesheet"']);
			self::fail('<, > and " are refused in a target URL');
		} catch (\AsiaDevTeam\LandingBuilder\Core\TrlException $e) {
			self::assertSame('trl_route_invalid_target', $e->errors[0]['code']);
		}
		$this->routes()->retire($a, '410', ['url' => 'https://example.org/x']);
		// a value stored before the check: still encoded in the header
		foreach ($this->store->rows as $id => $r) {
			if ($r['type'] === 'gone') {
				$this->store->rows[$id]['target']['replacement']['url'] = 'https://example.org/x>;rel="stylesheet"';
			}
		}
		$this->c->get(\AsiaDevTeam\LandingBuilder\Routing\RouteMap::class)->invalidate();
		$r = $this->request('/a/');
		self::assertSame(410, $r->status);
		self::assertSame('<https://example.org/x%3E;rel=%22stylesheet%22>; rel="alternate"', $r->headers['Link']);
	}

	public function testMethodsOtherThanGetHead(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/a/']);
		$r = $this->request('/a/', 'POST');
		self::assertSame(405, $r->status);
		self::assertSame('GET, HEAD', $r->headers['Allow']);
		self::assertSame(204, $this->request('/a/', 'OPTIONS')->status);
	}

	public function testNoResponderIs503(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/a/']);
		$r = $this->request('/a/');
		self::assertSame(503, $r->status);
		self::assertSame('120', $r->headers['Retry-After']);
	}

	public function testExpiryIsAppliedAtRequestTime(): void
	{
		$this->withResponder();
		$now = 1_800_000_000;   // clock of the test handler
		$a = self::landingId('a');
		$b = self::landingId('b');
		$this->routes()->activate($b, ['path' => '/b/']);

		$this->routes()->activate($a, ['path' => '/a/'], ['expiry' => ['from' => $now + 60, 'to' => null]]);
		self::assertSame(404, $this->request('/a/')->status, 'not yet valid');

		$this->routes()->activate($a, ['path' => '/a/'], ['expiry' => ['from' => null, 'to' => $now + 600, 'on_expire' => '410']]);
		$this->request('/a/');
		self::assertSame($now + 600, self::$responded[0][0]['expires_at'], 'nginx must not cache past the boundary');

		$this->routes()->activate($a, ['path' => '/a/'], ['expiry' => ['to' => '2026-01-01T00:00:00+07:00', 'on_expire' => 'unpublish_410']]);
		self::assertSame(410, $this->request('/a/')->status);

		$this->routes()->activate($a, ['path' => '/a/'], ['expiry' => ['to' => '2026-01-01 00:00:00', 'tz' => 'Asia/Jakarta', 'on_expire' => 'redirect', 'replacement' => ['landing_id' => $b]]]);
		$r = $this->request('/a/?x=1');
		self::assertSame(302, $r->status);
		self::assertSame('https://site.example/b/?x=1', $r->headers['Location']);

		$this->routes()->activate($a, ['path' => '/a/'], ['version_id' => 'ver_new', 'expiry' => ['to' => $now - 1, 'on_expire' => 'version', 'replacement' => 'ver_old']]);
		self::$responded = [];
		$this->request('/a/');
		self::assertSame('ver_old', self::$responded[0][0]['version_id']);
		self::assertTrue(self::$responded[0][0]['expired']);

		$this->routes()->activate($a, ['path' => '/a/'], ['expiry' => ['to' => $now - 1, 'on_expire' => 'keep']]);
		self::$responded = [];
		self::assertSame(200, $this->request('/a/')->status);
	}

	public function testEncodedPathsAndBypass(): void
	{
		$this->withResponder();
		$this->routes()->activate(self::landingId('a'), ['path' => '/промо/']);
		$this->request('/%D0%BF%D1%80%D0%BE%D0%BC%D0%BE/');
		self::assertTrue(self::$responded[0][0]['nginx_cache']);
		$this->setDefaults(['cache.encoded_paths' => 'bypass']);
		$this->request('/%D0%BF%D1%80%D0%BE%D0%BC%D0%BE/');
		self::assertFalse(self::$responded[1][0]['nginx_cache']);
	}

	public function testRouteMapIsTheOnlyLookup(): void
	{
		$this->routes()->activate(self::landingId('a'), ['path' => '/a/']);
		$this->request('/unrelated/');   // loads and caches the map
		$this->store->rows = [];          // the table is not read again while the map is cached
		self::assertSame(503, $this->request('/a/')->status);
	}

	public function testBrokenStorageNeverTakesTheSiteDown(): void
	{
		$this->c->set(\AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore::class, static fn () => new class extends \AsiaDevTeam\LandingBuilder\Tests\Routing\Support\FailingStore {});
		$this->c->set(\AsiaDevTeam\LandingBuilder\Routing\RouteMap::class, fn ($c) => new \AsiaDevTeam\LandingBuilder\Routing\RouteMap(static fn () => $c->get(\AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore::class)));
		$this->c->set(RequestHandler::class, static fn ($c) => new RequestHandler($c->get(\AsiaDevTeam\LandingBuilder\Routing\RouteMap::class), $c, $c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class), new \AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RecordingEmitter()));
		$_SERVER['REQUEST_URI'] = '/any/';
		$log = ini_get('error_log');
		ini_set('error_log', '/dev/null');
		try {
			self::assertTrue($this->c->get(RequestHandler::class)->handle(true));
		} finally {
			ini_set('error_log', (string) $log);
		}
	}

	public function testFailingResponderIs503(): void
	{
		$this->c->instance(PageResponderInterface::class, new class implements PageResponderInterface {
			public function respond(array $match, bool $headOnly): never
			{
				throw new \RuntimeException('render failed');
			}
		});
		$this->routes()->activate(self::landingId('a'), ['path' => '/a/']);
		$log = ini_get('error_log');
		ini_set('error_log', '/dev/null');
		try {
			$r = $this->request('/a/');
		} finally {
			ini_set('error_log', (string) $log);
		}
		self::assertSame(503, $r->status);
	}
}
