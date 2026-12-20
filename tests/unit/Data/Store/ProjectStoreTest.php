<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support\StoreTestCase;

final class ProjectStoreTest extends StoreTestCase
{
	public function testCreate(): void
	{
		$p = $this->projects()->create(['name' => '  Spring sale ', 'external_id' => 'ext-p1', 'data' => ['publish' => ['domain' => 'site.example']], 'note' => 'first']);

		self::assertTrue(Ids::isValid($p['id'], 'prj'));
		self::assertSame('Spring sale · ' . $p['id'], $p['title']);
		self::assertSame('Spring sale', $p['name']);
		self::assertSame('active', $p['status']);
		self::assertSame(['settings' => [], 'publish' => ['domain' => 'site.example']], $p['data']);
		self::assertSame(['landings' => 0, 'templates' => 0, 'resources' => 0, 'media' => 0], $p['counts']);
		self::assertSame(1, $p['revision']);
		self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $p['created_at']);
		self::assertSame(7, $p['created_by']);
		$row = $this->db->tables['wp_trl_projects'][0];
		self::assertSame('{"settings":{},"publish":{"domain":"site.example"}}', $row['data'], 'empty objects stored as {}');
		$log = $this->audit('create')[0];
		self::assertSame(['project', $p['id'], 'first', 'ai-agent'], [$log['entity_type'], $log['entity_id'], $log['note'], $log['actor_login']]);
		self::assertSame(1, did_action('trl_project_saved'));
	}

	public function testCreateValidation(): void
	{
		$e = $this->trl('trl_validation_failed', fn () => $this->projects()->create(['name' => '   ', 'status' => 'gone', 'extra' => 1]));
		$paths = self::paths($e);
		self::assertContains('/name', $paths);
		self::assertContains('/status', $paths);
		self::assertSame([], $this->db->tables['wp_trl_projects'] ?? []);
	}

	public function testDryRunAndExternalConflict(): void
	{
		$dry = $this->projects()->create(['name' => 'Dry'], true);
		self::assertTrue($dry['dry_run']);
		self::assertSame([], $this->db->tables['wp_trl_projects'] ?? []);
		$this->project('A', ['external_id' => 'x']);
		$e = $this->trl('trl_conflict', fn () => $this->projects()->create(['name' => 'B', 'external_id' => 'x'], true));
		self::assertSame('/external_id', $e->errors[0]['path']);
	}

	public function testReplaceAndRevisionConflict(): void
	{
		$p = $this->project('A', ['external_id' => 'keep', 'status' => 'archived', 'data' => ['publish' => ['x' => 1]]]);
		$p2 = $this->projects()->replace($p['id'], ['name' => 'B'], 1);
		self::assertSame([2, 'B', 'active', 'keep'], [$p2['revision'], $p2['name'], $p2['status'], $p2['external_id']], 'PUT: status default, external_id kept when absent');
		self::assertSame(['settings' => [], 'publish' => []], $p2['data']);

		$e = $this->trl('trl_revision_conflict', fn () => $this->projects()->replace($p['id'], ['name' => 'C'], 1));
		self::assertSame(2, $e->extra['current_revision']);
		self::assertSame('B', $this->projects()->get($p['id'])['name']);
		self::assertSame(['/name', '/status', '/data/publish/x'], array_column(Json::decode((string) $this->audit('update')[0]['diff']), 'path'));
	}

	public function testPatchMergeAndJsonPatch(): void
	{
		$p = $this->project('A', ['data' => ['settings' => ['test.a' => 1], 'publish' => ['a' => 1, 'b' => 2]]]);
		$p2 = $this->projects()->patch($p['id'], ['data' => ['publish' => ['a' => null, 'c' => 3]], 'external_id' => 'e1'], false, 1);
		self::assertArrayNotHasKey('a', $p2['data']['publish'], 'null removes the key');
		self::assertSame(['b' => 2, 'c' => 3], $p2['data']['publish']);
		self::assertSame(['test.a' => 1], $p2['data']['settings']);
		self::assertSame('e1', $p2['external_id']);

		$p3 = $this->projects()->patch($p['id'], [['op' => 'replace', 'path' => '/data/settings/test.a', 'value' => 5], ['op' => 'replace', 'path' => '/status', 'value' => 'archived']], true, 2);
		self::assertSame([3, 'archived', ['test.a' => 5]], [$p3['revision'], $p3['status'], $p3['data']['settings']]);

		$p4 = $this->projects()->patch($p['id'], ['external_id' => null], false, 3);
		self::assertNull($p4['external_id']);

		$e = $this->trl('trl_validation_failed', fn () => $this->projects()->patch($p['id'], ['status' => 'x'], false, 4));
		self::assertSame('/status', $e->errors[0]['path']);
		$this->trl('trl_patch_failed', fn () => $this->projects()->patch($p['id'], [['op' => 'remove', 'path' => '/nope']], true, 4));
		self::assertSame(4, $this->projects()->get($p['id'])['revision']);

		$same = $this->projects()->patch($p['id'], ['name' => 'A'], false, 4);
		self::assertTrue($same['unchanged']);
		self::assertSame(4, $same['revision']);
	}

	public function testSettingsForTheResolver(): void
	{
		$p = $this->project('A', ['data' => ['settings' => ['test.b' => 2]]]);
		$store = $this->c->get(ProjectStoreInterface::class);
		self::assertSame($this->projects(), $store);
		self::assertSame(['test.b' => 2], $store->settings($p['id']));
		self::assertSame([], $store->settings(Ids::new('prj')));
		self::assertTrue($store->exists($p['id']));
		self::assertFalse($store->exists(Ids::new('prj')));
		$this->trl('trl_not_found', fn () => $store->get(Ids::new('prj')));
	}

	public function testListSearchAndFilters(): void
	{
		$this->project('Alpha');
		$b = $this->project('Beta', ['status' => 'archived', 'external_id' => 'ext-b']);
		$this->project('Gamma');
		self::assertSame(['Beta'], array_column($this->projects()->list(['status' => 'archived'], null, null, null, 20, 0)['items'], 'name'));
		self::assertSame(['Gamma'], array_column($this->projects()->list([], 'GA', 'name', 'asc', 20, 0)['items'], 'name'), 'search ignores case');
		self::assertSame($b['id'], $this->projects()->findByExternal('ext-b')['id']);
		$page = $this->projects()->list([], null, 'name', 'desc', 2, 0);
		self::assertSame([3, ['Gamma', 'Beta']], [$page['total'], array_column($page['items'], 'name')]);
	}

	public function testDeleteOnlyEmptyProject(): void
	{
		$p = $this->project('A');
		$l = $this->landing($p['id']);
		$this->db->tables['wp_trl_resources'] = [['id' => 'res_1', 'project_id' => $p['id'], 'type' => 'design', 'res_key' => 'main']];
		$e = $this->trl('trl_dependency_conflict', fn () => $this->projects()->delete($p['id'], 1));
		self::assertSame(['has_landings', 'has_resources'], array_column($e->errors, 'reason'));
		self::assertSame([['type' => 'landing', 'id' => $l['id'], 'name' => 'Landing'], ['type' => 'resource', 'id' => 'res_1', 'name' => 'design main']], $e->extra['dependents']);

		$this->landings()->delete($l['id'], 1);
		$this->db->tables['wp_trl_resources'] = [];
		$this->db->tables['wp_trl_media_projects'] = [['attachment_id' => '55', 'project_id' => $p['id'], 'created_at' => '2026-01-01 00:00:00'], ['attachment_id' => '55', 'project_id' => 'prj_other', 'created_at' => '2026-01-01 00:00:00']];
		self::assertSame(['id' => $p['id'], 'title' => 'A · ' . $p['id'], 'deleted' => false, 'dry_run' => true], $this->projects()->delete($p['id'], 1, true));
		$res = $this->projects()->delete($p['id'], 1, false, 'empty');
		self::assertTrue($res['deleted']);
		self::assertFalse($this->projects()->exists($p['id']));
		self::assertSame(['prj_other'], array_column($this->db->tables['wp_trl_media_projects'], 'project_id'));
		self::assertSame(1, did_action('trl_project_deleted'));
	}

	public function testDuplicateWithResourcesTemplatesAndMedia(): void
	{
		$p = $this->project('Source', ['external_id' => 'ext-src', 'data' => ['publish' => ['x' => 1]]]);
		$q = $this->project('Other');
		$res = $this->withResources();
		$res->add('res_01jf000000000000000000000a', $p['id'], 'design');
		$res->add('res_01jf000000000000000000000b', $p['id'], 'variables');
		$res->add('res_01jf000000000000000000000c', $q['id']);
		$this->db->tables['wp_trl_media_projects'] = [['attachment_id' => '55', 'project_id' => $p['id'], 'created_at' => '2026-01-01 00:00:00']];
		$t = $this->templates()->create(['name' => 'T', 'project_id' => $p['id'], 'parts' => ['structure'], 'payload' => ['document' => ['uses' => ['resources' => ['res_01jf000000000000000000000a' => []]]]]]);

		$copy = $this->projects()->duplicate($p['id'], ['include' => ['resources', 'templates', 'media'], 'note' => 'season']);

		self::assertSame('Source (copy)', $copy['name']);
		self::assertNull($copy['external_id']);
		self::assertSame(['x' => 1], $copy['data']['publish']);
		self::assertSame([[$p['id'], $copy['id'], 'season']], $res->copies, 'resources are copied by the resource store');
		$map = $copy['copied']['resources'];
		self::assertSame(['res_01jf000000000000000000000a' => 'res_01jg000000000000000000000a', 'res_01jf000000000000000000000b' => 'res_01jg000000000000000000000b'], $map);
		$newT = $copy['copied']['templates'][$t['id']];
		$tCopy = $this->templates()->get($newT);
		self::assertSame($copy['id'], $tCopy['project_id']);
		self::assertSame(['res_01jg000000000000000000000a'], array_keys($tCopy['payload']['document']['uses']['resources']), 'template references re-pointed to the copies');
		self::assertSame(1, $copy['copied']['media']);
		self::assertSame([$p['id'], $copy['id']], array_column($this->db->tables['wp_trl_media_projects'], 'project_id'));
		self::assertSame(['landings' => 0, 'templates' => 1], array_intersect_key($copy['counts'], ['landings' => 0, 'templates' => 0]));
		self::assertSame('season', $this->audit('duplicate')[0]['note']);
	}

	public function testDuplicateWithoutAResourceStoreCopiesNoResources(): void
	{
		$p = $this->project('Source');
		$c = new \AsiaDevTeam\LandingBuilder\Core\Container();
		$copier = new \AsiaDevTeam\LandingBuilder\Data\ResourceCopier($c);
		self::assertSame([], $copier->copyResources($p['id'], 'prj_x'));
	}

	public function testDuplicateDryRun(): void
	{
		$p = $this->project('Source');
		$dry = $this->projects()->duplicate($p['id'], ['include' => ['templates']], true);
		self::assertTrue($dry['dry_run']);
		self::assertSame(['templates' => 0], $dry['would_copy']);
		self::assertCount(1, $this->db->tables['wp_trl_projects']);
	}
}
