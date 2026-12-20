<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Components\Api\ComponentsController;
use AsiaDevTeam\LandingBuilder\Components\Ops\ComponentService;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

#[CoversClass(ComponentsController::class)]
#[CoversClass(ComponentService::class)]
final class ControllerTest extends ComponentsTestCase
{
	private ComponentsController $api;

	protected function setUp(): void
	{
		parent::setUp();
		$this->api = new ComponentsController($this->c);
		$this->addLanding(self::LANDING, self::PROJECT, $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['hero']],
			['id' => 'hero', 'type' => 'section', 'parent' => 'main', 'children' => ['h1']],
			['id' => 'h1', 'type' => 'heading', 'parent' => 'hero', 'props' => ['level' => 1], 'content' => ['text' => 'T']],
		], ['main']));
		$this->addLanding(self::LANDING2, self::PROJECT, $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main']], ['main']), 7);
		$this->addLanding(self::LANDING3, self::PROJECT2, $this->doc(), 1);
	}

	private function err(callable $fn): TrlException
	{
		try {
			$fn();
		} catch (TrlException $e) {
			return $e;
		}
		self::fail('TrlException expected');
	}

	private static function rev(int $r): array
	{
		return ['If-Match' => '"' . $r . '"'];
	}

	public function testRoutesAreRegistered(): void
	{
		$this->api->register();
		$routes = $this->c->get(Routes::class)->all();
		$sig = array_map(static fn (array $r): string => implode(',', $r['methods']) . ' ' . $r['template'], $routes);
		foreach (['GET /landings/{landing}/components', 'POST /landings/{landing}/components', 'POST /landings/{landing}/components/batch', 'POST /landings/{landing}/components/group', 'GET /landings/{landing}/components/{id}', 'PUT /landings/{landing}/components/{id}', 'PATCH /landings/{landing}/components/{id}', 'DELETE /landings/{landing}/components/{id}', 'POST /landings/{landing}/components/{id}/move', 'POST /landings/{landing}/components/{id}/duplicate', 'POST /landings/{landing}/components/{id}/copy-to', 'POST /landings/{landing}/components/{id}/move-to', 'POST /landings/{landing}/components/{id}/ungroup', 'POST /landings/{landing}/components/{id}/save-to-library', 'GET /registry/components'] as $want) {
			self::assertContains($want, $sig);
		}
		self::assertNotNull($this->c->get(Routes::class)->match('DELETE', '/landings/' . self::LANDING . '/components/hero'));
	}

	public function testCreateRevisionsAndResponse(): void
	{
		$p = ['landing' => self::LANDING];
		$body = ['parent' => 'hero', 'node' => ['type' => 'text', 'id' => 'sub', 'content' => ['text' => 'Подзаголовок']], 'note' => 'Добавил'];
		self::assertSame('trl_precondition_required', $this->err(fn () => $this->api->create(self::request('POST', $p, $body)))->errorCode);
		self::assertSame('trl_revision_conflict', $this->err(fn () => $this->api->create(self::request('POST', $p, $body, self::rev(2))))->errorCode);

		$dry = $this->api->create(self::request('POST', $p, $body, self::rev(3), ['dry_run' => '1']));
		self::assertTrue($dry->get_data()['dry_run']);
		self::assertSame(3, $this->store->get(self::LANDING)['revision'], 'dry run saves nothing');

		$r = $this->api->create(self::request('POST', $p, $body, self::rev(3)));
		self::assertSame(201, $r->get_status());
		self::assertSame('"4"', $r->get_headers()['ETag']);
		$d = $r->get_data();
		self::assertSame(['sub', 'text · sub', self::LANDING, 4, ['sub']], [$d['id'], $d['title'], $d['landing_id'], $d['revision'], $d['created']]);
		self::assertSame(['hero', 1], [$d['node']['parent'], $d['node']['order']]);
		$last = end($this->store->saves);
		self::assertSame(['component.create', 'Created component sub', 'Добавил'], [$last['action'], $last['summary'], $last['note']]);
	}

	public function testDocumentChecksOfTheStoreReachTheAgent(): void
	{
		$e = $this->err(fn () => $this->api->create(self::request('POST', ['landing' => self::LANDING], ['parent' => 'hero', 'node' => ['type' => 'html', 'id' => 'x', 'content' => ['html' => '<img src=/a.png onerror=alert(1)>']]], self::rev(3))));
		self::assertSame('trl_validation_failed', $e->errorCode);
		self::assertSame('/tree/nodes/x/content/html', $e->errors[0]['path']);
		self::assertSame('trl_components_unsafe_content', $e->errors[0]['code']);
		$e = $this->err(fn () => $this->api->create(self::request('POST', ['landing' => self::LANDING], ['parent' => 'hero', 'node' => ['type' => 'link', 'id' => 'l', 'content' => ['href' => 'javascript:alert(1)']]], self::rev(3))));
		self::assertSame('/tree/nodes/l/content/href', $e->errors[0]['path'], 'schema format safe-url');
	}

	public function testGetListPatchSetDelete(): void
	{
		$p = ['landing' => self::LANDING, 'id' => 'hero'];
		$g = $this->api->get(self::request('GET', $p, null, [], ['subtree' => '1']));
		self::assertSame(['hero', 'section · hero', 3], [$g->get_data()['id'], $g->get_data()['title'], $g->get_data()['revision']]);
		self::assertSame('h1', $g->get_data()['subtree'][0]['id']);

		$l = $this->api->list(self::request('GET', ['landing' => self::LANDING], null, [], ['type' => 'heading,section', 'per_page' => '1']));
		self::assertSame('3', (string) $l->get_headers()['X-WP-Total']);
		self::assertCount(1, $l->get_data());

		$r = $this->api->patch(self::request('PATCH', ['landing' => self::LANDING, 'id' => 'h1'], [['op' => 'replace', 'path' => '/content/text', 'value' => 'Новый']], self::rev(3) + ['Content-Type' => 'application/json-patch+json']));
		self::assertSame('Новый', $r->get_data()['node']['content']['text']);
		$r = $this->api->patch(self::request('PATCH', ['landing' => self::LANDING, 'id' => 'h1'], ['name' => 'Главный', 'note' => 'n'], self::rev(4)));
		self::assertSame('Главный · h1', $r->get_data()['title']);
		$r = $this->api->patch(self::request('PATCH', ['landing' => self::LANDING, 'id' => 'h1'], [['op' => 'add', 'path' => '/visibility', 'value' => ['bp' => ['md' => false]]]], self::rev(5) + ['Content-Type' => 'application/json-patch+json']));
		self::assertSame(['bp' => ['md' => false]], $r->get_data()['node']['visibility'], 'visibility through PATCH');
		$r = $this->api->delete(self::request('DELETE', $p, null, self::rev(6) + ['X-Agent-Confirm' => 'hero'], ['id' => 'hero']));
		self::assertSame(['hero', 'h1'], $r->get_data()['deleted']);
		self::assertArrayNotHasKey('hero', $this->store->get(self::LANDING)['document']['tree']['nodes']);
	}

	public function testMoveDuplicateGroupUngroup(): void
	{
		$l = ['landing' => self::LANDING];
		$r = $this->api->duplicate(self::request('POST', $l + ['id' => 'hero'], [], self::rev(3)));
		self::assertSame(['hero-2', 201], [$r->get_data()['id'], $r->get_status()]);
		$r = $this->api->move(self::request('POST', $l + ['id' => 'hero-2'], ['index' => 0], self::rev(4)));
		self::assertSame(0, $r->get_data()['node']['order']);
		$r = $this->api->group(self::request('POST', $l, ['nodes' => ['hero', 'hero-2']], self::rev(5)));
		self::assertSame('group', $r->get_data()['id']);
		$r = $this->api->ungroup(self::request('POST', $l + ['id' => 'group'], [], self::rev(6)));
		self::assertSame(['group'], $r->get_data()['deleted']);
	}

	public function testBatchIsAtomic(): void
	{
		$l = ['landing' => self::LANDING];
		$ops = ['operations' => [
			['op' => 'create', 'parent' => 'hero', 'node' => ['type' => 'text', 'id' => 'p1', 'content' => ['text' => 'a']]],
			['op' => 'patch', 'id' => 'p1', 'patch' => [['op' => 'replace', 'path' => '/content/text', 'value' => 'b']]],
			['op' => 'move', 'id' => 'p1', 'parent' => 'main', 'index' => 0],
			['op' => 'delete', 'id' => 'h1', 'confirm' => 'h1'],
		]];
		$r = $this->api->batch(self::request('POST', $l, $ops, self::rev(3)));
		self::assertSame(4, $r->get_data()['revision'], 'one save for the whole batch');
		self::assertSame(['create', 'patch', 'move', 'delete'], array_column($r->get_data()['results'], 'op'));
		$nodes = $this->store->get(self::LANDING)['document']['tree']['nodes'];
		self::assertSame('b', $nodes['p1']['content']['text']);
		self::assertSame(['p1', 'hero'], $nodes['main']['children']);

		$bad = ['operations' => [
			['op' => 'create', 'parent' => 'hero', 'node' => ['type' => 'text', 'id' => 'p2']],
			['op' => 'delete', 'id' => 'hero'],
		]];
		$e = $this->err(fn () => $this->api->batch(self::request('POST', $l, $bad, self::rev(4))));
		self::assertSame('trl_confirm_required', $e->errorCode);
		self::assertSame('/operations/1/confirm', $e->errors[0]['path']);
		self::assertArrayNotHasKey('p2', $this->store->get(self::LANDING)['document']['tree']['nodes'], 'nothing applied');
		$e = $this->err(fn () => $this->api->batch(self::request('POST', $l, ['operations' => [['op' => 'create', 'node' => ['type' => 'zzz']]]], self::rev(4))));
		self::assertSame('/operations/0/node/type', $e->errors[0]['path']);
	}

	public function testCopyToAndMoveTo(): void
	{
		$p = ['landing' => self::LANDING, 'id' => 'hero'];
		$e = $this->err(fn () => $this->api->copyTo(self::request('POST', $p, ['landing' => self::LANDING3, 'target_revision' => 1])));
		self::assertSame('trl_components_cross_project', $e->errorCode);
		$e = $this->err(fn () => $this->api->copyTo(self::request('POST', $p, ['landing' => self::LANDING2])));
		self::assertSame('trl_precondition_required', $e->errorCode);
		$e = $this->err(fn () => $this->api->copyTo(self::request('POST', $p, ['landing' => self::LANDING2, 'target_revision' => 6])));
		self::assertSame('trl_revision_conflict', $e->errorCode);

		$r = $this->api->copyTo(self::request('POST', $p, ['landing' => self::LANDING2, 'target_revision' => 7, 'parent' => 'main']));
		self::assertSame([self::LANDING2, 8, 'hero'], [$r->get_data()['landing_id'], $r->get_data()['revision'], $r->get_data()['id']]);
		self::assertSame(3, $this->store->get(self::LANDING)['revision'], 'source unchanged by a copy');
		self::assertSame(['hero'], $this->store->get(self::LANDING2)['document']['tree']['nodes']['main']['children']);

		$r = $this->api->moveTo(self::request('POST', $p, ['landing' => self::LANDING2, 'target_revision' => 8, 'parent' => 'main'], self::rev(3)));
		self::assertSame('hero-2', $r->get_data()['id'], 'new ids in the target');
		self::assertSame([self::LANDING, 4, true], [$r->get_data()['source']['landing_id'], $r->get_data()['source']['revision'], $r->get_data()['source']['moved']]);
		self::assertArrayNotHasKey('hero', $this->store->get(self::LANDING)['document']['tree']['nodes']);
	}

	public function testLibrarySaveInsertAndRegistry(): void
	{
		$p = ['landing' => self::LANDING, 'id' => 'hero'];
		$r = $this->api->saveToLibrary(self::request('POST', $p, ['title' => 'Первый экран', 'key' => 'hero', 'params' => ['title' => ['type' => 'string', 'default' => 'T']]]));
		$res = $r->get_data()['resource'];
		self::assertSame([201, 'component', self::PROJECT, 'hero'], [$r->get_status(), $res['type'], $res['project_id'], $res['payload']['root']]);
		self::assertSame('Первый экран · ' . $res['id'], $r->get_data()['title']);
		self::assertSame(3, $this->store->get(self::LANDING)['revision'], 'saving to the library does not change the landing');

		$l = ['landing' => self::LANDING2];
		$r = $this->api->create(self::request('POST', $l, ['parent' => 'main', 'from_library' => ['ref' => $res['id'], 'mode' => 'copy']], self::rev(7)));
		self::assertSame(['hero', 'h1'], $r->get_data()['created']);
		self::assertSame('copy', $r->get_data()['node']['library']['mode']);
		$r = $this->api->create(self::request('POST', $l, ['parent' => 'main', 'from_library' => ['ref' => $res['id'], 'mode' => 'linked', 'id' => 'promo']], self::rev(8)));
		self::assertSame('linked', $r->get_data()['node']['library']['mode']);

		$e = $this->err(fn () => $this->api->create(self::request('POST', ['landing' => self::LANDING3], ['from_library' => ['ref' => $res['id']]], self::rev(1))));
		self::assertSame('trl_components_cross_project', $e->errorCode);

		$r = $this->api->saveToLibrary(self::request('POST', $p, ['replace_with_instance' => true], self::rev(3)));
		self::assertSame(['hero', 4, ['h1']], [$r->get_data()['instance'], $r->get_data()['revision'], $r->get_data()['deleted']]);
		self::assertSame('linked', $this->store->get(self::LANDING)['document']['tree']['nodes']['hero']['library']['mode']);

		$reg = $this->api->registry(self::request('GET', [], null, [], ['project' => self::PROJECT]));
		self::assertCount(45, $reg['types']);
		self::assertCount(2, $reg['custom']);
		self::assertSame('Первый экран', $reg['custom'][0]['title']);
		self::assertSame(['http', 'https', 'mailto', 'tel'], $reg['link_protocols']);
		self::assertCount(21, $this->api->registry(self::request('GET', [], null, [], ['category' => 'composite']))['types']);
	}

	public function testRegistryKeepsEmptyMapsAsJsonObjects(): void
	{
		$json = (string) wp_json_encode($this->api->registry(self::request('GET')));
		foreach (['properties', 'patternProperties', '$defs', 'roles'] as $map) {
			self::assertStringNotContainsString('"' . $map . '":[]', $json, $map);
		}
		$types = array_column(json_decode($json)->types, null, 'id');
		self::assertEquals(new \stdClass(), $types['page']->content->properties, 'no content fields: {}');
		self::assertEquals(new \stdClass(), $types['page']->props->properties, 'no props: {}');
		self::assertEquals(new \stdClass(), $types['lang_switcher']->roles, 'no roles: {}');
		self::assertSame(['media'], $types['image']->content->required, 'filled schemas are unchanged');
		self::assertObjectHasProperty('media', $types['image']->content->properties);
		self::assertObjectHasProperty('title', $types['cta']->roles);
	}

	public function testBrokenLibraryPayloadIsRefused(): void
	{
		$id = $this->resources->put(self::PROJECT, ['root' => 'x', 'nodes' => []]);
		$e = $this->err(fn () => $this->api->create(self::request('POST', ['landing' => self::LANDING], ['from_library' => ['ref' => $id]], self::rev(3))));
		self::assertSame('trl_components_library_invalid', $e->errorCode);
		$errors = apply_filters(\AsiaDevTeam\LandingBuilder\Core\Hooks::VALIDATE_RESOURCE, [], 'component', ['root' => 'a', 'nodes' => ['a' => ['id' => 'a', 'type' => 'group', 'children' => ['b']]]], self::PROJECT, null);
		self::assertSame(['trl_components_invalid_tree@/payload/nodes/a/children/0'], self::codes($errors));
	}
}
