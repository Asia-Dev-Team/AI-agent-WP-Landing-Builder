<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Api\ComputedController;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Api\ResourcesController;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** REST flows of /resources and /landings/{id}/computed|dependencies, /expiry/report, /settings/inheritable. */
#[CoversClass(ResourcesController::class)]
#[CoversClass(ComputedController::class)]
final class ControllersTest extends ResolveTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		foreach ($this->c->get(Registry::class)->all(Registry::CONTROLLERS) as $controller) {
			if ($controller instanceof ResourcesController || $controller instanceof ComputedController) {
				$controller->register();
			}
		}
	}

	/** @return array{0:int, 1:mixed, 2:array} status, data, headers */
	private function call(string $method, string $path, mixed $body = null, array $headers = [], array $query = []): array
	{
		$match = $this->c->get(Routes::class)->match($method, $path);
		self::assertNotNull($match, "{$method} {$path} is routed");
		[$route, $params] = $match;
		$r = new \WP_REST_Request($method, '/ai-landing/v1' . $path);
		$r->set_url_params($params);
		$r->set_query_params($query);
		foreach ($headers as $k => $v) {
			$r->set_header($k, $v);
		}
		if ($body !== null) {
			$r->set_body(is_string($body) ? $body : (string) json_encode($body));
			$r->set_header('Content-Type', $headers['Content-Type'] ?? 'application/json');
		}
		$res = ($route['callback'])($r);
		if ($res instanceof \WP_Error) {
			$d = $res->get_error_data();
			return [(int) $d['status'], ['code' => $res->get_error_code(), 'data' => $d], []];
		}
		return [$res->get_status(), $res->get_data(), $res->get_headers()];
	}

	public function testLocationIsTheAgentAddress(): void
	{
		$this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class)->define(\AsiaDevTeam\LandingBuilder\Api\Controller::AGENT_BASE_URL_KEY, 'https://door.example/api', ['type' => 'string'], 'test', 'describe', true);
		[$st, $r, $h] = $this->call('POST', '/resources', ['project_id' => self::PRJ, 'type' => 'variables', 'key' => 'prices', 'payload' => ['variables' => []]]);
		self::assertSame(201, $st);
		self::assertSame('https://door.example/api/resources/' . $r['id'], $h['Location'], 'the address for the agent (describe.agent_base_url)');
	}

	public function testResourceLifecycleThroughTheApi(): void
	{
		[$st, $r, $h] = $this->call('POST', '/resources', ['project_id' => self::PRJ, 'type' => 'variables', 'key' => 'prices', 'payload' => ['variables' => ['price' => ['type' => 'number', 'value' => 3900]]], 'note' => 'init']);
		self::assertSame(201, $st);
		self::assertSame('"1"', $h['ETag']);
		self::assertStringEndsWith('/ai-landing/v1/resources/' . $r['id'], $h['Location']);
		$id = $r['id'];
		self::assertSame('prices · ' . $id, $r['title']);

		[$st, $e] = $this->call('PUT', "/resources/{$id}", ['payload' => ['variables' => []]]);
		self::assertSame(428, $st, 'If-Match is required');
		self::assertSame('trl_precondition_required', $e['code']);

		[$st, $e] = $this->call('PUT', "/resources/{$id}", ['payload' => ['variables' => []]], ['If-Match' => '"5"']);
		self::assertSame(409, $st);

		[$st, $r] = $this->call('PATCH', "/resources/{$id}", [['op' => 'replace', 'path' => '/payload/variables/price/value', 'value' => 4000]], ['If-Match' => '1', 'Content-Type' => 'application/json-patch+json'], ['note' => 'up']);
		self::assertSame([200, 2], [$st, $r['revision']]);
		self::assertSame('up', $this->rows->revs[$id][2]['note']);

		[$st, $r] = $this->call('PATCH', "/resources/{$id}", ['payload' => ['variables' => ['price' => ['value' => 4100]]], 'note' => 'merge'], ['If-Match' => '2']);
		self::assertSame(4100, $r['payload']['variables']['price']['value']);
		self::assertSame('merge', $this->rows->revs[$id][3]['note']);

		[$st, $d] = $this->call('PUT', "/resources/{$id}/draft", ['payload' => ['variables' => ['price' => ['type' => 'number', 'value' => 5000]]]], ['If-Match' => '3']);
		self::assertSame(200, $st);
		self::assertSame(3, $d['base_revision']);
		[, $diff] = $this->call('GET', "/resources/{$id}/diff");
		self::assertSame('/variables/price/value', $diff['changes'][0]['path']);

		[$st, $dry, $h] = $this->call('POST', "/resources/{$id}/apply", ['note' => 'season'], ['If-Match' => '3'], ['dry_run' => '1']);
		self::assertSame(200, $st);
		self::assertSame('1', $h['X-TRL-Dry-Run']);
		self::assertSame(3, $this->store()->get($id)['revision'], 'dry run left nothing');

		[$st, $a] = $this->call('POST', "/resources/{$id}/apply", ['note' => 'season'], ['If-Match' => '3']);
		self::assertSame([200, 4], [$st, $a['revision']]);

		[$st, $b] = $this->call('POST', "/resources/{$id}/rollback", ['revision' => 1], ['If-Match' => '4']);
		self::assertSame([200, 5, 3900], [$st, $b['revision'], $b['payload']['variables']['price']['value']]);

		[$st, $list, $h] = $this->call('GET', '/resources', null, [], ['project' => self::PRJ, 'type' => 'variables,design', 'summary' => '1']);
		self::assertSame(['1', $id], [(string) $h['X-WP-Total'], $list[0]['id']]);
		self::assertArrayNotHasKey('payload', $list[0]);

		[, $revs, $h] = $this->call('GET', "/resources/{$id}/revisions", null, [], ['per_page' => '2']);
		self::assertSame([5, 4], array_column($revs, 'revision'));
		self::assertSame('5', (string) $h['X-WP-Total']);

		[, $old] = $this->call('GET', "/resources/{$id}", null, [], ['revision' => '2']);
		self::assertSame([2, 5], [$old['revision'], $old['current_revision']]);

		[, $x] = $this->call('GET', "/resources/{$id}/export", null, [], ['history' => '1']);
		[$st, $imp] = $this->call('POST', '/resources/import', ['project_id' => self::PRJ2, 'data' => $x, 'keep_history' => true]);
		self::assertSame([201, 5], [$st, $imp['revision']]);

		[$st, $dup] = $this->call('POST', "/resources/{$id}/duplicate", ['key' => 'prices-2']);
		self::assertSame([201, 'prices-2'], [$st, $dup['key']]);

		[$st, $e] = $this->call('DELETE', "/resources/{$id}", null, ['If-Match' => '5'], ['id' => $id]);
		self::assertSame(400, $st, 'X-Agent-Confirm is required');
		[$st, $del] = $this->call('DELETE', "/resources/{$id}", null, ['If-Match' => '5', 'X-Agent-Confirm' => $id], ['id' => $id]);
		self::assertSame([200, true], [$st, $del['deleted']]);
		[$st] = $this->call('GET', "/resources/{$id}");
		self::assertSame(404, $st);
	}

	public function testTypesByExternalAndValidation(): void
	{
		[, $types] = $this->call('GET', '/resources/types');
		self::assertContains('variables', array_column($types, 'type'));
		[$st, $e] = $this->call('POST', '/resources', ['project_id' => self::PRJ, 'type' => 'variables', 'payload' => ['variables' => ['x' => ['type' => 'nope']]]]);
		self::assertSame(422, $st);
		self::assertStringStartsWith('/payload/variables/x', $e['data']['errors'][0]['path']);
		[$st, $r] = $this->call('POST', '/resources', ['project_id' => self::PRJ, 'type' => 'variables', 'external_id' => 'ext/1', 'payload' => ['variables' => []]]);
		self::assertSame(201, $st);
		[$st, $got] = $this->call('GET', '/resources/by-external/' . rawurlencode('ext/1'));
		self::assertSame([200, $r['id']], [$st, $got['id']]);
		[$st, $e] = $this->call('PUT', "/resources/{$r['id']}/draft", ['nope' => 1], ['If-Match' => '1']);
		self::assertSame([422, '/payload'], [$st, $e['data']['errors'][0]['path']]);
		[$st, $e] = $this->call('GET', "/resources/{$r['id']}/draft");
		self::assertSame([409, 'trl_data_no_draft'], [$st, $e['code']]);
	}

	public function testComputedDependenciesExpiryInheritable(): void
	{
		$vres = self::rid(1);
		$this->rows->seed($vres, self::PRJ, 'variables', ['variables' => ['price' => ['type' => 'number', 'value' => 3900]]], 'prices');
		$doc = self::doc(['uses' => ['resources' => [$vres => []]], 'variables' => ['label' => ['type' => 'string', 'value' => '{{var.price}} €', 'validity' => ['to' => '2026-12-30T00:00:00Z']]]], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['t'], 'settings' => ['ui.theme' => 'dark']],
			't' => ['id' => 't', 'type' => 'text', 'children' => [], 'content' => ['text' => '{{var.label}}']],
		]);
		$this->landings->addLanding(self::LND, self::PRJ, $doc, 'Велопрокат');

		[$st, $c] = $this->call('GET', '/landings/' . self::LND . '/computed', null, [], ['explain' => '1', 'at' => '2026-12-19T12:00:00Z']);
		self::assertSame(200, $st);
		self::assertSame('Велопрокат · ' . self::LND, $c['title']);
		self::assertSame('3900 €', $c['computed']['tree']['nodes']['t']['content']['text']);
		self::assertArrayNotHasKey('$computed', $c['computed']);
		self::assertSame('2026-12-30T00:00:00Z', $c['next_boundary']);
		self::assertSame(['level' => 'project', 'id' => $vres, 'state' => 'inherited', 'revision' => 1], $c['sources']['/variables/price']);
		self::assertFalse($c['blocking']);

		[$st, $n] = $this->call('GET', '/landings/' . self::LND . '/computed', null, [], ['node' => 't']);
		self::assertSame('dark', $n['node']['settings']['ui.theme']['value']);
		self::assertSame('inherited', $n['node']['settings']['ui.theme']['source']['state']);
		[$st] = $this->call('GET', '/landings/' . self::LND . '/computed', null, [], ['node' => 'ghost']);
		self::assertSame(404, $st);
		[$st] = $this->call('GET', '/landings/' . self::LND . '/computed', null, [], ['at' => 'soon']);
		self::assertSame(422, $st);

		[$st, $d] = $this->call('GET', '/landings/' . self::LND . '/dependencies');
		self::assertSame(200, $st);
		self::assertSame($vres, $d['working']['resources'][0]['id']);
		self::assertSame([1, 1, false], [$d['working']['resources'][0]['revision_used'], $d['working']['resources'][0]['latest_revision'], $d['working']['resources'][0]['pinned']]);
		self::assertNull($d['published']);

		[$st, $rep] = $this->call('GET', '/expiry/report', null, [], ['days' => '30', 'at' => '2026-12-19T12:00:00Z', 'scope' => 'working']);
		self::assertSame(200, $st);
		self::assertSame('label', $rep['upcoming'][0]['name']);
		[$st] = $this->call('GET', '/expiry/report', null, [], ['scope' => 'everything']);
		self::assertSame(422, $st);

		[, $inh] = $this->call('GET', '/settings/inheritable');
		self::assertContains('ui.theme', array_column($inh['settings'], 'key'));
		self::assertSame('UTC', $inh['timezone']);
	}

	public function testVersionComputed(): void
	{
		$doc = self::doc(['variables' => ['x' => ['type' => 'string', 'value' => 'v1']], 'seo' => ['title' => '{{var.x}}']]);
		$this->landings->addLanding(self::LND, self::PRJ, $doc);
		$snap = $this->c->get(\AsiaDevTeam\LandingBuilder\Data\Resolve\Snapshots::class)->snapshot(self::LND, $doc);
		$this->landings->addVersion(self::vid(1), self::LND, 1, $snap);
		$doc['variables']['x']['value'] = 'v2';
		$this->landings->addLanding(self::LND, self::PRJ, $doc, 'L', self::vid(1));
		[, $c] = $this->call('GET', '/landings/' . self::LND . '/computed', null, [], ['version' => self::vid(1)]);
		self::assertSame(['version', 'v1'], [$c['mode'], $c['computed']['seo']['title']]);
		[, $w] = $this->call('GET', '/landings/' . self::LND . '/computed');
		self::assertSame('v2', $w['computed']['seo']['title']);
		[$st] = $this->call('GET', '/landings/' . self::LND . '/computed', null, [], ['version' => self::vid(9)]);
		self::assertSame(404, $st);
	}
}
