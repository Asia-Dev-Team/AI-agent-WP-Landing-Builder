<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\Resolve\DependencyService;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResourceStore;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Shared resources: revisions, prepared changes, apply/rollback, dependents, delete, copy, export. */
#[CoversClass(ResourceStore::class)]
#[CoversClass(DependencyService::class)]
final class ResourceStoreTest extends ResolveTestCase
{
	private function vars(int $price): array
	{
		return ['variables' => ['price' => ['type' => 'number', 'value' => $price]]];
	}

	private function create(int $price = 3900, string $key = 'prices'): array
	{
		return $this->store()->create(['project_id' => self::PRJ, 'type' => 'variables', 'key' => $key, 'payload' => $this->vars($price)], false, 'first');
	}

	private static function fails(callable $fn): TrlException
	{
		try {
			$fn();
		} catch (TrlException $e) {
			return $e;
		}
		self::fail('TrlException expected');
	}

	public function testCreateGetHistory(): void
	{
		$changed = [];
		add_action('trl_resource_changed', static function (array $r, ?int $prev) use (&$changed): void {
			$changed[] = [$r['revision'], $prev];
		}, 10, 2);
		$r = $this->create();
		self::assertMatchesRegularExpression('/^res_[0-9a-z]{26}$/', $r['id']);
		self::assertSame(1, $r['revision']);
		self::assertSame('prices · ' . $r['id'], $r['title']);
		self::assertNull($r['draft']);
		self::assertSame($r, $this->store()->get($r['id']));
		self::assertSame([[1, null]], $changed);
		self::assertSame('first', $this->rows->revs[$r['id']][1]['note']);
		self::assertSame('resource.create', $this->db->journal()[0]['action']);
		self::assertSame($r['id'], $this->store()->find(self::PRJ, 'variables', 'prices')['id']);
		self::assertCount(1, $this->store()->listByProject(self::PRJ, 'variables'));
	}

	public function testCreateValidation(): void
	{
		$e = self::fails(fn () => $this->store()->create(['project_id' => self::PRJ, 'type' => 'nope', 'payload' => []]));
		self::assertSame('trl_data_unknown_resource_type', $e->errorCode);
		self::assertContains('variables', $e->errors[0]['allowed']);

		$e = self::fails(fn () => $this->store()->create(['project_id' => self::PRJ, 'type' => 'variables', 'payload' => ['variables' => ['x' => ['type' => 'money']]]]));
		self::assertSame('trl_validation_failed', $e->errorCode);
		self::assertStringStartsWith('/payload/variables/x', (string) $e->errors[0]['path']);

		$e = self::fails(fn () => $this->store()->create(['project_id' => 'prj_01000000000000000000000099', 'type' => 'variables', 'payload' => $this->vars(1)]));
		self::assertSame('/project_id', $e->errors[0]['path']);

		$this->create();
		$e = self::fails(fn () => $this->create(1));
		self::assertSame('trl_conflict', $e->errorCode);
		self::assertSame('/key', $e->errors[0]['path']);

		$dry = $this->store()->create(['project_id' => self::PRJ, 'type' => 'variables', 'payload' => $this->vars(1)], true);
		self::assertSame(1, $dry['revision']);
		self::assertCount(1, $this->rows->rows, 'dry run saves nothing');
	}

	public function testReplacePatchAndConflicts(): void
	{
		$r = $this->create();
		$u = $this->store()->replace($r['id'], ['payload' => $this->vars(4000)], 1, false, 'price up');
		self::assertSame(2, $u['revision']);
		self::assertSame(4000, $u['payload']['variables']['price']['value']);
		self::assertSame(3900, $this->store()->get($r['id'], 1)['payload']['variables']['price']['value']);

		$same = $this->store()->replace($r['id'], ['payload' => $this->vars(4000)], 2);
		self::assertSame(2, $same['revision']);
		self::assertTrue($same['unchanged']);

		$e = self::fails(fn () => $this->store()->replace($r['id'], ['payload' => $this->vars(1)], 1));
		self::assertSame('trl_revision_conflict', $e->errorCode);
		self::assertSame(2, $e->extra['current_revision']);

		$p = $this->store()->patch($r['id'], [['op' => 'replace', 'path' => '/payload/variables/price/value', 'value' => 4100]], true, 2);
		self::assertSame(3, $p['revision']);
		$m = $this->store()->patch($r['id'], ['key' => 'tariffs', 'payload' => ['variables' => ['old' => ['type' => 'string', 'value' => 'x']]]], false, 3);
		self::assertSame('tariffs', $m['key']);
		self::assertSame(['old', 'price'], array_keys($this->sorted($m['payload']['variables'])));

		$e = self::fails(fn () => $this->store()->patch($r['id'], ['type' => 'design'], false, 4));
		self::assertSame('/type', $e->errors[0]['path']);
		$e = self::fails(fn () => $this->store()->replace($r['id'], ['payload' => $this->vars(1), 'type' => 'design'], 4));
		self::assertSame('immutable', $e->errors[0]['reason']);

		$revs = $this->store()->revisions($r['id'], 10, 0, false);
		self::assertSame(4, $revs['total']);
		self::assertSame([4, 3, 2, 1], array_column($revs['items'], 'revision'));
	}

	public function testDraftDiffApply(): void
	{
		$r = $this->create();
		$d = $this->store()->setDraft($r['id'], $this->vars(4500), 1, false, 'new season');
		self::assertSame(1, $d['base_revision']);
		self::assertFalse($d['stale']);
		self::assertSame([['op' => 'replace', 'path' => '/variables/price/value', 'old' => 3900, 'value' => 4500]], $d['changes']);
		self::assertSame(1, $this->store()->get($r['id'])['revision'], 'a draft does not change the revision');

		$d = $this->store()->patchDraft($r['id'], ['variables' => ['child' => ['type' => 'number', 'value' => 2000]]], false, 1);
		self::assertSame(4500, $d['payload']['variables']['price']['value'], 'patch goes over the existing draft');

		$diff = $this->store()->diff($r['id']);
		self::assertSame(['revision' => 1], $diff['from']);
		self::assertTrue($diff['to']['draft']);
		self::assertCount(2, $diff['changes']);

		$a = $this->store()->apply($r['id'], 1, ['note' => 'go']);
		self::assertSame([1, 2], [$a['previous_revision'], $a['revision']]);
		self::assertNull($a['resource']['draft']);
		self::assertSame(2000, $this->store()->get($r['id'])['payload']['variables']['child']['value']);
		self::assertSame('go', $this->rows->revs[$r['id']][2]['note']);
		self::assertSame(['revision' => 1], $this->store()->diff($r['id'], 1, 2)['from']);

		$e = self::fails(fn () => $this->store()->apply($r['id'], 2));
		self::assertSame('trl_data_no_draft', $e->errorCode);
	}

	public function testStaleDraftIsAConflict(): void
	{
		$r = $this->create();
		$this->store()->setDraft($r['id'], $this->vars(4500), 1);
		$this->store()->replace($r['id'], ['payload' => $this->vars(3950)], 1);
		self::assertTrue($this->store()->get($r['id'])['draft']['stale']);
		$e = self::fails(fn () => $this->store()->apply($r['id'], 2));
		self::assertSame('trl_revision_conflict', $e->errorCode);
		self::assertSame('draft_stale', $e->errors[0]['reason']);
		$e = self::fails(fn () => $this->store()->patchDraft($r['id'], ['x' => 1], false, 2));
		self::assertSame('draft_stale', $e->errors[0]['reason']);
		// a new full draft is based on the current revision
		$this->store()->setDraft($r['id'], $this->vars(4600), 2);
		self::assertSame(3, $this->store()->apply($r['id'], 2)['revision']);
		$this->store()->setDraft($r['id'], $this->vars(1), 3);
		self::assertNull($this->store()->discardDraft($r['id'], 3)['draft']);
	}

	public function testApplyPinsOthersAndUnpinsSelected(): void
	{
		$r = $this->create();
		$rid = $r['id'];
		foreach ([self::LND, self::LND2] as $lid) {
			$this->landings->addLanding($lid, self::PRJ, self::doc(['uses' => ['resources' => [$rid => []]]]));
			$this->landings->saveDocument($lid, $this->landings->get($lid)['document'], 1, 'landing.update', 'seed');
		}
		$lnd3 = 'lnd_01000000000000000000000003';
		$this->landings->addLanding($lnd3, self::PRJ, self::doc(['uses' => ['resources' => [$rid => ['revision' => 1]]]]));
		$this->landings->saveDocument($lnd3, $this->landings->get($lnd3)['document'], 1, 'landing.update', 'seed');
		$deps = $this->store()->dependents($rid);
		self::assertCount(3, $deps['working']);
		self::assertSame(1, array_values(array_filter($deps['working'], static fn (array $w): bool => $w['landing_id'] === $lnd3))[0]['pinned_revision']);

		$this->store()->setDraft($rid, $this->vars(5000), 1);
		$dry = $this->store()->apply($rid, 1, ['landings' => [self::LND, $lnd3], 'pin_others' => true], true);
		self::assertSame([self::LND2], $dry['pinned']);
		self::assertSame(1, $this->store()->get($rid)['revision'], 'dry run changes nothing');

		$a = $this->store()->apply($rid, 1, ['landings' => [self::LND, $lnd3, 'lnd_01000000000000000000000009'], 'pin_others' => true]);
		self::assertSame([self::LND2], $a['pinned']);
		self::assertSame([$lnd3], $a['unpinned']);
		self::assertEqualsCanonicalizing([self::LND, $lnd3], $a['follows']);
		self::assertSame(['lnd_01000000000000000000000009'], $a['ignored']);
		self::assertSame(['revision' => 1], $this->landings->get(self::LND2)['document']['uses']['resources'][$rid]);
		self::assertSame([], (array) $this->landings->get($lnd3)['document']['uses']['resources'][$rid]);
		// the pinned landing keeps the old value, the selected one gets the new
		$s2 = $this->resolver()->resolve($this->landings->get(self::LND2)['document'] + ['seo' => ['title' => 't']], new \AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext(self::LND2, self::PRJ));
		self::assertSame(3900, $s2->doc['variables']['price']);
		$s1 = $this->resolver()->resolve($this->landings->get(self::LND)['document'], new \AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext(self::LND, self::PRJ));
		self::assertSame(5000, $s1->doc['variables']['price']);
	}

	public function testRollbackMakesANewRevision(): void
	{
		$r = $this->create();
		$this->store()->replace($r['id'], ['payload' => $this->vars(4000)], 1);
		$b = $this->store()->rollback($r['id'], 1, 2, false, 'oops');
		self::assertSame(3, $b['revision']);
		self::assertSame(3900, $b['payload']['variables']['price']['value']);
		self::assertStringContainsString('Rollback to revision 1', (string) $this->rows->revs[$r['id']][3]['note']);
		$e = self::fails(fn () => $this->store()->rollback($r['id'], 9, 3));
		self::assertSame('revision_not_found', $e->errors[0]['reason']);
	}

	public function testDeleteRules(): void
	{
		$r = $this->create();
		$rid = $r['id'];
		$svc = $this->c->get(DependencyService::class);
		$svc->writeWorking(self::LND, [['type' => 'resource', 'id' => $rid, 'revision' => 1, 'context' => '/uses/resources/' . $rid]]);
		$this->landings->addLanding(self::LND, self::PRJ, self::doc());
		$e = self::fails(fn () => $this->store()->delete($rid, 1));
		self::assertSame('trl_dependency_conflict', $e->errorCode);
		self::assertSame('working_copy', $e->errors[0]['reason']);
		self::assertSame(self::LND, $e->errors[0]['entity_id']);

		// published version that is current blocks, an old one warns
		$svc->forget('landing', self::LND);
		$svc->writeVersion(self::vid(1), [['type' => 'resource', 'id' => $rid, 'revision' => 1, 'context' => '/uses']]);
		$svc->writeVersion(self::vid(2), [['type' => 'resource', 'id' => $rid, 'revision' => 1, 'context' => '/uses']]);
		$this->landings->addVersion(self::vid(1), self::LND, 1, []);
		$this->landings->addVersion(self::vid(2), self::LND, 2, []);
		$this->landings->addLanding(self::LND, self::PRJ, self::doc(), 'L', self::vid(2));
		$e = self::fails(fn () => $this->store()->delete($rid, 1));
		self::assertSame(['published_version'], array_column($e->errors, 'reason'));

		$this->landings->addLanding(self::LND, self::PRJ, self::doc(), 'L', self::vid(9));
		$dry = $this->store()->delete($rid, 1, true);
		self::assertFalse($dry['deleted']);
		self::assertCount(2, $dry['warnings']);
		$d = $this->store()->delete($rid, 1);
		self::assertTrue($d['deleted']);
		self::assertArrayNotHasKey($rid, $this->rows->rows);
		self::assertArrayNotHasKey($rid, $this->rows->revs);
	}

	public function testResourceReferencedByAnotherResourceCannotBeDeleted(): void
	{
		$inner = $this->store()->create(['project_id' => self::PRJ, 'type' => 'component', 'payload' => ['root' => 'a', 'nodes' => ['a' => ['id' => 'a']]]]);
		$this->store()->create(['project_id' => self::PRJ, 'type' => 'component', 'payload' => ['root' => 'b', 'nodes' => ['b' => ['id' => 'b', 'library' => ['ref' => $inner['id'], 'mode' => 'linked']]]]]);
		$e = self::fails(fn () => $this->store()->delete($inner['id'], 1));
		self::assertSame('resource', $e->errors[0]['reason']);
	}

	public function testDuplicateExportImport(): void
	{
		$r = $this->create();
		$this->store()->replace($r['id'], ['payload' => $this->vars(4000), 'external_id' => 'ext-77'], 1);
		$copy = $this->store()->duplicate($r['id']);
		self::assertSame('prices-copy', $copy['key']);
		self::assertNull($copy['external_id']);
		self::assertSame(1, $copy['revision']);
		self::assertSame(4000, $copy['payload']['variables']['price']['value']);
		self::assertSame('prices-copy-2', $this->store()->duplicate($r['id'])['key']);
		self::assertSame(self::PRJ2, $this->store()->duplicate($r['id'], ['project_id' => self::PRJ2])['project_id']);
		self::assertSame($r['id'], $this->store()->byExternal('ext-77')['id']);

		$x = $this->store()->export($r['id'], true);
		self::assertSame(1, $x['resource_format']);
		self::assertSame([1, 2], array_column($x['revisions'], 'revision'));
		$i = $this->store()->import(['project_id' => self::PRJ2, 'data' => $x]);
		self::assertSame(['prices-copy', 1, null], [$i['key'], $i['revision'], $i['external_id']], 'the duplicate above took "prices" in that project');
		$h = $this->store()->import(['project_id' => self::PRJ2, 'data' => $x, 'keep_history' => true, 'key' => 'with-history']);
		self::assertSame(2, $h['revision']);
		self::assertSame(3900, $this->store()->get($h['id'], 1)['payload']['variables']['price']['value']);
		$e = self::fails(fn () => $this->store()->import(['project_id' => self::PRJ2, 'data' => ['resource_format' => 2, 'resource' => ['type' => 'variables', 'payload' => []]]]));
		self::assertSame('trl_validation_failed', $e->errorCode);
	}

	public function testCopyToProjectRepointsReferences(): void
	{
		$inner = $this->store()->create(['project_id' => self::PRJ, 'type' => 'component', 'key' => 'btn', 'payload' => ['root' => 'a', 'nodes' => ['a' => ['id' => 'a']]]]);
		$outer = $this->store()->create(['project_id' => self::PRJ, 'type' => 'component', 'key' => 'card', 'external_id' => 'ext-card', 'payload' => ['root' => 'b', 'nodes' => ['b' => ['id' => 'b', 'library' => ['ref' => $inner['id'], 'mode' => 'linked']]]]]);
		$map = $this->store()->copyToProject(self::PRJ, self::PRJ2);
		self::assertSame([$inner['id'], $outer['id']], array_keys($map));
		$copy = $this->store()->get($map[$outer['id']]);
		self::assertSame([self::PRJ2, 'card', null, 1], [$copy['project_id'], $copy['key'], $copy['external_id'], $copy['revision']]);
		self::assertSame($map[$inner['id']], $copy['payload']['nodes']['b']['library']['ref']);
		self::assertSame([], $this->store()->copyToProject('prj_01000000000000000000000077', self::PRJ2));
	}

	public function testOwnerModuleValidatesPayloadThroughTheHook(): void
	{
		$seen = [];
		add_filter(\AsiaDevTeam\LandingBuilder\Core\Hooks::VALIDATE_RESOURCE, static function (array $errors, string $type, mixed $payload, ?string $projectId, ?string $id) use (&$seen): array {
			$seen[] = [$type, $projectId, $id];
			if (isset($payload['variables']['bad'])) {
				$errors[] = \AsiaDevTeam\LandingBuilder\Core\Errors::item('trl_validation_failed', 'No "bad" allowed.', '/variables/bad', null, 'owner_rule');
			}
			return $errors;
		}, 10, 5);
		$r = $this->create();
		self::assertSame(['variables', self::PRJ, null], $seen[0]);
		$e = self::fails(fn () => $this->store()->replace($r['id'], ['payload' => ['variables' => ['bad' => ['type' => 'string', 'value' => 'x']]]], 1));
		self::assertSame(['trl_validation_failed', '/payload/variables/bad', 'owner_rule', $r['id']], [$e->errorCode, $e->errors[0]['path'], $e->errors[0]['reason'], $e->errors[0]['entity_id']]);
		$e = self::fails(fn () => $this->store()->setDraft($r['id'], ['variables' => ['bad' => ['type' => 'string', 'value' => 'x']]], 1));
		self::assertSame('/payload/variables/bad', $e->errors[0]['path']);
		self::assertSame([self::PRJ, $r['id']], array_slice(end($seen), 1));
		self::assertSame(1, $this->store()->get($r['id'])['revision']);
	}

	public function testContractsAreBound(): void
	{
		self::assertSame($this->c->get(\AsiaDevTeam\LandingBuilder\Data\Resolve\Snapshots::class), $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface::class));
		self::assertSame($this->store(), $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface::class));
		self::assertSame($this->c->get(DependencyService::class), $this->c->get(\AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface::class));
	}

	public function testSearch(): void
	{
		$this->create(1, 'a-prices');
		$this->create(2, 'b-prices');
		$this->store()->create(['project_id' => self::PRJ2, 'type' => 'variables', 'key' => 'c', 'payload' => $this->vars(3)]);
		$res = $this->store()->search(['project_id' => self::PRJ], 'prices', 'key', 'asc', 10, 0, false);
		self::assertSame(2, $res['total']);
		self::assertSame(['a-prices', 'b-prices'], array_column($res['items'], 'key'));
		self::assertArrayNotHasKey('payload', $res['items'][0]);
		$e = self::fails(fn () => $this->store()->search([], null, 'payload', null, 10, 0));
		self::assertSame('not_sortable', $e->errors[0]['reason']);
	}

	private function sorted(array $a): array
	{
		ksort($a);
		return $a;
	}
}
