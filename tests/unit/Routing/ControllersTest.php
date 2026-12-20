<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

/** The REST routes of the module through the core controller (permissions, If-Match, confirm, dry run). */
final class ControllersTest extends RoutingTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['trl_test_wp']['caps']['trl_manage'] = true;
		foreach ($this->c->get(Registry::class)->all(Registry::CONTROLLERS) as $controller) {
			$controller->register();
		}
	}

	private function call(string $method, string $path, ?array $body = null, array $headers = [], string $contentType = 'application/json'): \WP_REST_Response
	{
		$query = [];
		if (str_contains($path, '?')) {
			[$path, $qs] = explode('?', $path, 2);
			parse_str($qs, $query);
		}
		$match = $this->c->get(Routes::class)->match($method, $path);
		self::assertNotNull($match, "no route {$method} {$path}");
		[$route, $params] = $match;
		$req = new \WP_REST_Request($method, '/ai-landing/v1' . $path);
		$req->set_url_params($params);
		$req->set_query_params($query);
		foreach ($headers as $k => $v) {
			$req->set_header($k, $v);
		}
		if ($body !== null) {
			$req->set_header('Content-Type', $contentType);
			$req->set_body((string) json_encode($body));
		}
		$allowed = ($route['permission'])($req);
		if ($allowed !== true) {
			return rest_convert_error_to_response($allowed);
		}
		$res = ($route['callback'])($req);
		return $res instanceof \WP_Error ? rest_convert_error_to_response($res) : rest_ensure_response($res);
	}

	private static function code(\WP_REST_Response $r): ?string
	{
		$d = $r->get_data();
		return is_array($d) ? ($d['code'] ?? null) : null;
	}

	public function testRoutesAreRegisteredWithTheCoreRules(): void
	{
		$templates = array_map(static fn (array $r): string => implode(',', $r['methods']) . ' ' . $r['template'], $this->c->get(Routes::class)->all());
		foreach (['GET /routes/check', 'GET /routes/conflicts', 'GET /routes', 'DELETE /routes/{id}', 'GET /redirects', 'POST /redirects', 'PATCH /redirects/{id}', 'DELETE /redirects/{id}', 'GET /lang-groups', 'POST /lang-groups', 'GET /lang-groups/alternates', 'DELETE /lang-groups/{id}', 'GET /routes/by-landing/{landing_id}'] as $t) {
			self::assertContains($t, $templates);
		}
	}

	public function testPermission(): void
	{
		$GLOBALS['trl_test_wp']['caps'] = [];
		self::assertSame('trl_forbidden', self::code($this->call('GET', '/routes/check?path=/a/')));
	}

	public function testCheck(): void
	{
		$r = $this->call('GET', '/routes/check?path=/Promo&trailing_slash=never');
		self::assertSame(200, $r->get_status());
		self::assertSame('https://site.example/Promo', $r->get_data()['url']);
		self::assertTrue($r->get_data()['available']);
		self::assertSame('trl_validation_failed', self::code($this->call('GET', '/routes/check')));
		self::assertSame('trl_route_invalid_path', self::code($this->call('GET', '/routes/check?path=/a/../b/')));
		$c = $this->call('GET', '/routes/check?path=/wp-admin/x/');
		self::assertFalse($c->get_data()['available']);
		self::assertSame('system', $c->get_data()['conflicts'][0]['reason']);
	}

	public function testRedirectLifecycleOverRest(): void
	{
		$dry = $this->call('POST', '/redirects?dry_run=1', ['source' => '/old/', 'target' => ['path' => '/new/']]);
		self::assertSame(200, $dry->get_status());
		self::assertSame('1', $dry->get_headers()['X-TRL-Dry-Run'] ?? null);
		self::assertSame([], $this->store->rows);

		$created = $this->call('POST', '/redirects', ['source' => '/old/', 'target' => ['path' => '/new/'], 'note' => 'n']);
		self::assertSame(201, $created->get_status());
		$id = $created->get_data()['id'];
		self::assertSame('"1"', $created->get_headers()['ETag']);
		self::assertStringContainsString($id, $created->get_data()['title']);

		self::assertSame('trl_precondition_required', self::code($this->call('PUT', "/redirects/{$id}", ['source' => '/old/', 'target' => ['path' => '/n2/']])));
		self::assertSame('trl_revision_conflict', self::code($this->call('PUT', "/redirects/{$id}", ['source' => '/old/', 'target' => ['path' => '/n2/']], ['If-Match' => '"7"'])));
		$put = $this->call('PUT', "/redirects/{$id}", ['source' => '/old/', 'target' => ['path' => '/n2/']], ['If-Match' => '"1"']);
		self::assertSame(2, $put->get_data()['revision']);

		$patch = $this->call('PATCH', "/redirects/{$id}", ['status' => 302], ['If-Match' => '2']);
		self::assertSame(302, $patch->get_data()['status']);
		self::assertSame('/n2/', $patch->get_data()['target']['path']);
		$jp = $this->call('PATCH', "/redirects/{$id}", [['op' => 'replace', 'path' => '/target', 'value' => ['url' => 'https://example.com/']]], ['If-Match' => '3'], 'application/json-patch+json');
		self::assertSame('https://example.com/', $jp->get_data()['target_url']);

		$list = $this->call('GET', '/redirects?status=302');
		self::assertSame(1, (int) $list->get_headers()['X-WP-Total']);
		self::assertSame('trl_validation_failed', self::code($this->call('GET', '/redirects?status=307')));
		self::assertSame(1, (int) $this->call('GET', '/routes?type=redirect')->get_headers()['X-WP-Total']);

		self::assertSame('trl_confirm_required', self::code($this->call('DELETE', "/redirects/{$id}")));
		$del = $this->call('DELETE', "/redirects/{$id}", null, ['X-Agent-Confirm' => $id]);
		self::assertTrue($del->get_data()['deleted']);
		self::assertSame('trl_not_found', self::code($this->call('GET', "/redirects/{$id}")));
	}

	public function testRoutesOfALandingAndProtection(): void
	{
		$a = self::landingId('a');
		$live = $this->routes()->activate($a, ['path' => '/a/']);
		$by = $this->call('GET', "/routes/by-landing/{$a}");
		self::assertSame('https://site.example/a/', $by->get_data()['live']['url']);
		$id = $live['route']['id'];
		self::assertSame('/a/', $this->call('GET', "/routes/{$id}")->get_data()['path']);
		$r = $this->call('DELETE', "/routes/{$id}", null, ['X-Agent-Confirm' => $id]);
		self::assertSame(409, $r->get_status());
		self::assertSame('trl_route_protected', self::code($r));
		self::assertSame('trl_validation_failed', self::code($this->call('GET', '/routes?type=bogus')));
	}

	public function testLangGroupRoutesNeedTheDataModule(): void
	{
		self::assertSame('trl_validation_failed', self::code($this->call('GET', '/lang-groups/alternates')));
		$r = $this->call('GET', '/lang-groups/alternates?landing_id=' . self::landingId('a'));
		self::assertSame([], $r->get_data()['alternates']);
	}
}
