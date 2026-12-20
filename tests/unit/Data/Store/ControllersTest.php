<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store;

use AsiaDevTeam\LandingBuilder\Api\Batch;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support\StoreTestCase;

/** Маршруты /projects, /landings, /templates через обработчики, как их вызовет REST-сервер. */
final class ControllersTest extends StoreTestCase
{
	public function testLocationIsTheAgentAddress(): void
	{
		$this->c->get(\AsiaDevTeam\LandingBuilder\Core\Defaults::class)->define(\AsiaDevTeam\LandingBuilder\Api\Controller::AGENT_BASE_URL_KEY, 'https://door.example/agent/api/', ['type' => 'string'], 'test', 'describe', true);
		$r = $this->dispatch('POST', '/projects', [], [], ['name' => 'Example']);
		self::assertSame('https://door.example/agent/api/projects/' . self::json($r)['id'], $r->get_headers()['Location'], 'describe.agent_base_url, not rest_url()');
	}

	public function testCreateProjectAndLandingOverHttp(): void
	{
		$r = $this->dispatch('POST', '/projects', [], [], ['name' => 'Example', 'note' => 'start']);
		self::assertSame(201, $r->get_status());
		$p = self::json($r);
		self::assertSame('"1"', $r->get_headers()['ETag']);
		self::assertSame('http://example.test/wp-json/ai-landing/v1/projects/' . $p['id'], $r->get_headers()['Location']);
		self::assertSame('start', $this->audit('create')[0]['note']);
		self::assertSame('{"settings":{},"publish":{}}', json_encode($r->get_data()['data']), 'empty objects come out as {}');

		$r = $this->dispatch('POST', '/landings', [], [], ['project_id' => $p['id'], 'name' => 'Bike rental', 'document' => self::sampleDocument()]);
		self::assertSame(201, $r->get_status(), json_encode($r->get_data()));
		$l = self::json($r);
		self::assertSame('Bike rental · ' . $l['id'], $l['title']);
		self::assertSame('{}', json_encode($r->get_data()['document']['expiry']));

		$r = $this->dispatch('GET', '/landings/' . $l['id']);
		self::assertSame([200, '"1"'], [$r->get_status(), $r->get_headers()['ETag']]);
		self::assertSame('Bike rental', self::json($r)['document']['tree']['nodes']['hero-title']['content']['text']);
	}

	public function testDryRunAndRepeatedCreation(): void
	{
		$p = $this->project();
		$body = ['project_id' => $p['id'], 'name' => 'Once', 'document' => self::sampleDocument()];

		$r = $this->dispatch('POST', '/landings', [], ['dry_run' => '1'], $body);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertSame('1', $r->get_headers()['X-TRL-Dry-Run'] ?? null);
		self::assertTrue(self::json($r)['dry_run']);
		self::assertSame(0, $this->landings()->query([])['total']);
		self::assertSame([], $this->posts());

		$first = $this->dispatch('POST', '/landings', ['Idempotency-Key' => 'k-1'], [], $body);
		$again = $this->dispatch('POST', '/landings', ['Idempotency-Key' => 'k-1'], [], $body);
		self::assertSame([201, 201], [$first->get_status(), $again->get_status()], json_encode($again->get_data()));
		self::assertSame(self::json($first)['id'], self::json($again)['id']);
		self::assertSame(1, $this->landings()->query([])['total'], 'a repeated request creates nothing new');
		$other = $this->dispatch('POST', '/landings', ['Idempotency-Key' => 'k-1'], [], ['name' => 'Different'] + $body);
		self::assertSame('trl_idempotency_mismatch', self::json($other)['code']);
	}

	public function testValidationErrorsPointIntoTheRequest(): void
	{
		$p = $this->project();
		$r = $this->dispatch('POST', '/landings', [], [], ['project_id' => $p['id'], 'name' => 'X', 'document' => ['meta' => ['lang' => '??']]]);
		self::assertSame(422, $r->get_status());
		$d = self::json($r);
		self::assertSame('trl_validation_failed', $d['code']);
		self::assertSame('/document/meta/lang', $d['data']['errors'][0]['path']);
	}

	public function testPatchNeedsIfMatchAndDetectsConflicts(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$path = '/landings/' . $l['id'];

		$r = $this->dispatch('PATCH', $path, [], [], ['seo' => ['title' => 'A']]);
		self::assertSame([428, 'trl_precondition_required'], [$r->get_status(), self::json($r)['code']]);

		$r = $this->dispatch('PATCH', $path, ['If-Match' => '"1"', 'Content-Type' => 'application/json-patch+json'], ['note' => 'title'], [['op' => 'replace', 'path' => '/seo/title', 'value' => 'A']]);
		self::assertSame([200, '"2"'], [$r->get_status(), $r->get_headers()['ETag']]);
		self::assertSame('A', self::json($r)['document']['seo']['title']);
		self::assertSame('title', $this->audit('update')[0]['note']);

		$r = $this->dispatch('PATCH', $path, ['If-Match' => 'W/"1"'], [], ['seo' => ['title' => 'B']]);
		self::assertSame(409, $r->get_status());
		self::assertSame(2, self::json($r)['data']['current_revision']);

		$r = $this->dispatch('PATCH', $path, ['If-Match' => '2', 'Content-Type' => 'application/json-patch+json'], [], ['seo' => []]);
		self::assertSame([400, 'trl_bad_request'], [$r->get_status(), self::json($r)['code']]);
	}

	public function testBodyCannotReplaceTheIdFromThePath(): void
	{
		$p = $this->project();
		$a = $this->landing($p['id'], [], ['name' => 'A']);
		$b = $this->landing($p['id'], [], ['name' => 'B']);
		$r = $this->dispatch('PUT', '/landings/' . $a['id'], ['If-Match' => '1'], ['id' => $b['id']], ['document' => ['meta' => ['lang' => 'ru', 'name' => 'A2']]]);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertSame([$a['id'], 'A2'], [self::json($r)['id'], self::json($r)['name']]);
		self::assertSame('B', $this->landings()->get($b['id'])['name']);
	}

	public function testEveryLandingAnswerHasEmptyMapsAsObjects(): void
	{
		// stored JSON decodes {} as [] (an unchanged save, dry_run, restore): the answer has them as GET does
		$p = $this->project();
		$a = $this->landing($p['id'], [], ['name' => 'A']);
		$entity = $this->landings()->get($a['id']);
		foreach (['events', 'expiry', 'integrations', 'variables', 'actions'] as $k) {
			$entity['document'][$k] = [];
		}
		$ctl = new class($this->c) extends \AsiaDevTeam\LandingBuilder\Api\Controller {
			public function register(): void
			{
			}

			public function answer(array $e): \WP_REST_Response
			{
				return $this->respondEntity($e);
			}
		};
		$json = (string) json_encode($ctl->answer($entity)->get_data());
		self::assertStringContainsString('"events":{}', $json);
		self::assertStringNotContainsString('"events":[]', $json);
		self::assertStringContainsString('"actions":{}', $json);
	}

	public function testDeleteNeedsConfirmation(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$path = '/landings/' . $l['id'];
		$r = $this->dispatch('DELETE', $path, ['If-Match' => '1'], ['id' => $l['id']]);
		self::assertSame([400, 'trl_confirm_required'], [$r->get_status(), self::json($r)['code']]);
		$r = $this->dispatch('DELETE', $path, ['If-Match' => '1', 'X-Agent-Confirm' => $l['id']], ['id' => $l['id'], 'dry_run' => '1']);
		self::assertTrue(self::json($r)['dry_run']);
		$r = $this->dispatch('DELETE', $path, ['If-Match' => '1', 'X-Agent-Confirm' => $l['id']], ['id' => $l['id']]);
		self::assertSame(['id' => $l['id'], 'title' => 'Landing · ' . $l['id'], 'deleted' => true, 'versions' => 0], self::json($r));
		self::assertSame(404, $this->dispatch('GET', $path)->get_status());
	}

	public function testListsFiltersAndPaging(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$this->landing($p['id'], ['meta' => ['lang' => 'ru']], ['name' => 'One']);
		$this->landing($p['id'], ['meta' => ['lang' => 'en']], ['name' => 'Two', 'external_id' => 'ext/2']);
		$this->landing($q['id'], [], ['name' => 'Three']);

		$r = $this->dispatch('GET', '/landings', [], ['project' => $p['id'], 'orderby' => 'name', 'order' => 'asc', 'per_page' => '1']);
		self::assertSame(['2', '2'], [(string) $r->get_headers()['X-WP-Total'], (string) $r->get_headers()['X-WP-TotalPages']]);
		self::assertSame(['One'], array_column(self::json($r), 'name'));
		self::assertArrayNotHasKey('document', self::json($r)[0]);

		$r = $this->dispatch('GET', '/landings', [], ['lang' => 'en,ru', 'include' => 'document', 'search' => 'tw']);
		self::assertSame(['Two'], array_column(self::json($r), 'name'));
		self::assertArrayHasKey('document', self::json($r)[0]);

		$r = $this->dispatch('GET', '/landings', [], ['status' => 'live']);
		self::assertSame([422, '/status'], [$r->get_status(), self::json($r)['data']['errors'][0]['path']]);

		$r = $this->dispatch('GET', '/landings', [], ['orderby' => 'color']);
		self::assertSame(422, $r->get_status());

		$r = $this->dispatch('GET', '/landings/by-external/ext%2F2');
		self::assertSame('Two', self::json($r)['name']);
		$r = $this->dispatch('GET', '/landings', [], ['external_id' => 'ext/2']);
		self::assertSame(['Two'], array_column(self::json($r), 'name'));
		self::assertSame(404, $this->dispatch('GET', '/landings/by-external/none')->get_status());

		$r = $this->dispatch('GET', '/projects', [], ['status' => 'active', 'orderby' => 'name', 'order' => 'desc']);
		self::assertSame(['B', 'A'], array_column(self::json($r), 'name'));
	}

	public function testTemplatesRoutes(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$r = $this->dispatch('POST', '/templates', [], [], ['from_landing' => $l['id'], 'name' => 'T', 'parts' => ['structure', 'content', 'media'], 'external_id' => 'tpl-x']);
		self::assertSame(201, $r->get_status(), json_encode($r->get_data()));
		$t = self::json($r);

		$r = $this->dispatch('POST', '/landings/from-template', [], [], ['template_id' => $t['id'], 'project_id' => $p['id'], 'name' => 'From T']);
		self::assertSame(201, $r->get_status(), json_encode($r->get_data()));
		self::assertSame('From T', self::json($r)['name']);
		self::assertSame([], self::json($r)['dropped']);

		$export = self::json($this->dispatch('GET', '/templates/' . $t['id'] . '/export'));
		self::assertSame(1, $export['template_format']);
		$r = $this->dispatch('POST', '/templates/import', [], ['dry_run' => '1'], $export + ['external_id' => null]);
		self::assertSame(200, $r->get_status(), json_encode($r->get_data()));
		self::assertTrue(self::json($r)['dry_run']);

		self::assertSame($t['id'], self::json($this->dispatch('GET', '/templates/by-external/tpl-x'))['id']);
		$r = $this->dispatch('GET', '/templates', [], ['project' => 'shared']);
		self::assertSame([], self::json($r));

		$r = $this->dispatch('PATCH', '/templates/' . $t['id'], ['If-Match' => '1'], [], ['name' => 'T2']);
		self::assertSame(['T2', 2], [self::json($r)['name'], self::json($r)['revision']]);
		$r = $this->dispatch('POST', '/templates/' . $t['id'] . '/duplicate', [], [], []);
		self::assertSame('T2 (copy)', self::json($r)['name']);
		$r = $this->dispatch('DELETE', '/templates/' . $t['id'], ['If-Match' => '2', 'X-Agent-Confirm' => $t['id']], ['id' => $t['id']]);
		self::assertTrue(self::json($r)['deleted']);
	}

	public function testProjectRoutes(): void
	{
		$p = self::json($this->dispatch('POST', '/projects', [], [], ['name' => 'P', 'external_id' => 'ext-p']));
		self::assertSame($p['id'], self::json($this->dispatch('GET', '/projects/by-external/ext-p'))['id']);
		$r = $this->dispatch('PATCH', '/projects/' . $p['id'], ['If-Match' => '1'], [], ['data' => ['publish' => ['x' => 1]], 'note' => 'pub']);
		self::assertSame(['x' => 1], self::json($r)['data']['publish']);
		self::assertSame('pub', $this->audit('update')[0]['note']);
		$r = $this->dispatch('PUT', '/projects/' . $p['id'], ['If-Match' => '2'], [], ['name' => 'P2', 'status' => 'archived']);
		self::assertSame(['P2', 'archived', 'ext-p'], [self::json($r)['name'], self::json($r)['status'], self::json($r)['external_id']]);
		$r = $this->dispatch('POST', '/projects/' . $p['id'] . '/duplicate', [], ['include' => 'templates,media'], ['name' => 'Copy']);
		self::assertSame(201, $r->get_status());
		self::assertSame(['templates' => [], 'media' => 0], self::json($r)['copied']);
		$r = $this->dispatch('DELETE', '/projects/' . $p['id'], ['If-Match' => '3', 'X-Agent-Confirm' => $p['id']], ['id' => $p['id']]);
		self::assertTrue(self::json($r)['deleted']);
	}

	public function testWithoutTheCapabilityEverythingIsForbidden(): void
	{
		$GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = false;
		$r = $this->dispatch('GET', '/projects');
		self::assertSame('trl_forbidden', self::json($r)['code']);
	}

	public function testAtomicBatchCreatesAProjectAndALandingOrNothing(): void
	{
		$this->dispatch('GET', '/projects');   // registers the routes
		$batch = $this->c->get(Batch::class);
		$ok = $batch->handle(['operations' => [
			['id' => 'p', 'method' => 'POST', 'path' => '/projects', 'body' => ['name' => 'Batch']],
			['id' => 'l', 'method' => 'POST', 'path' => '/landings', 'body' => ['project_id' => '${p:/id}', 'name' => 'L1']],
			['id' => 'e', 'method' => 'PATCH', 'path' => '/landings/${l:/id}', 'headers' => ['If-Match' => '${l:/revision}'], 'content_type' => 'application/json-patch+json', 'body' => [['op' => 'add', 'path' => '/seo/title', 'value' => 'T']]],
		]]);
		self::assertSame(200, $ok->get_status(), json_encode($ok->get_data()));
		$results = $ok->get_data()['results'];
		self::assertSame([201, 201, 200], array_column($results, 'status'));
		$landing = $this->landings()->get($results[1]['body']['id']);
		self::assertSame([2, 'T'], [$landing['revision'], $landing['document']['seo']['title']]);
		self::assertNotNull($landing['post_id'], 'the post is created after the batch commits');

		try {
			$batch->handle(['operations' => [
				['id' => 'p', 'method' => 'POST', 'path' => '/projects', 'body' => ['name' => 'Rolled back']],
				['id' => 'l', 'method' => 'POST', 'path' => '/landings', 'body' => ['project_id' => '${p:/id}', 'name' => 'L2']],
				['id' => 'x', 'method' => 'POST', 'path' => '/landings', 'body' => ['project_id' => '${p:/id}', 'name' => '']],
			]]);
			self::fail('batch must fail');
		} catch (TrlException $e) {
			self::assertSame('trl_batch_failed', $e->errorCode);
		}
		self::assertSame(['Batch'], array_column($this->projects()->list([], null, null, null, 20, 0)['items'], 'name'));
		self::assertSame(1, $this->landings()->query([])['total']);
		self::assertCount(1, $this->posts(), 'no post of the rolled-back landing');
	}
}
