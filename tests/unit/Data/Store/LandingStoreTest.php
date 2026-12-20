<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Store;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Tests\Data\Store\Support\StoreTestCase;

final class LandingStoreTest extends StoreTestCase
{
	// ---------------------------------------------------------------- create

	public function testCreateFullLandingInOneCall(): void
	{
		$p = $this->project();
		$saved = [];
		add_action('trl_landing_saved', static function (string $id, array $doc, int $rev) use (&$saved): void {
			$saved[] = [$id, $rev, $doc['meta']['name']];
		}, 10, 3);

		$l = $this->landing($p['id'], self::sampleDocument(), ['name' => 'Bike rental «VIP»', 'external_id' => 'ext-1']);

		self::assertTrue(Ids::isValid($l['id'], 'lnd'));
		self::assertSame('Bike rental «VIP» · ' . $l['id'], $l['title']);
		self::assertSame('draft', $l['status']);
		self::assertSame(1, $l['revision']);
		self::assertSame('ext-1', $l['external_id']);
		self::assertSame(['en', 'TH'], [$l['lang'], $l['region']]);
		self::assertSame('Bike rental «VIP»', $l['document']['meta']['name']);
		self::assertSame('/spring-sale/', $l['document']['route']['path']);
		self::assertSame([], $l['document']['expiry'], 'missing sections get their defaults');
		self::assertSame(['resources' => []], $l['document']['uses']);
		self::assertSame(1, $l['document']['format_version']);
		self::assertSame([[$l['id'], 1, 'Bike rental «VIP»']], $saved);
		self::assertSame(1, did_action('trl_landing_created'));
		$log = $this->audit('create');
		self::assertSame(['project', 'landing'], array_column($log, 'entity_type'));
		self::assertSame($l['id'], $log[1]['entity_id']);
		self::assertSame('1', $log[1]['revision_after']);
	}

	public function testCreateMakesTheAnchorPostAfterCommit(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], [], ['name' => "O'Brien \\ Tour"]);

		self::assertNotNull($l['post_id']);
		$post = $this->posts()[$l['post_id']];
		self::assertSame('trl_landing', $post['post_type']);
		self::assertSame('draft', $post['post_status']);
		self::assertSame("O'Brien \\ Tour", $post['post_title'], 'slashes survive wp_unslash');
		self::assertSame($l['id'], $post['post_name']);
	}

	public function testPostIsNotWrittenInsideTheTransaction(): void
	{
		$p = $this->project();
		$id = Tx::run(function () use ($p): string {
			$l = $this->landing($p['id']);
			self::assertSame([], $this->posts(), 'no WordPress post before the commit');
			self::assertNull($l['post_id']);
			return $l['id'];
		});
		self::assertNotNull($this->landings()->get($id)['post_id']);
		self::assertCount(1, $this->posts());
	}

	public function testRolledBackCreationLeavesNothing(): void
	{
		$p = $this->project();
		try {
			Tx::run(function () use ($p): void {
				$this->landing($p['id']);
				throw new \RuntimeException('later operation failed');
			});
		} catch (\RuntimeException) {
		}
		self::assertSame(0, $this->landings()->query([])['total']);
		self::assertSame([], $this->posts());
		self::assertSame(['project'], array_column($this->audit('create'), 'entity_type'), 'the journal entry of the landing is rolled back too');
	}

	public function testPostFailureKeepsTheLanding(): void
	{
		$GLOBALS['trl_test_wp']['posts_fail'] = true;
		$p = $this->project();
		$l = $this->landing($p['id']);
		self::assertNull($l['post_id']);
		self::assertStringContainsString('cannot create its post', $this->errorLog());
		unset($GLOBALS['trl_test_wp']['posts_fail']);
		$l2 = $this->landings()->saveDocument($l['id'], $l['document'], 1, 'update', '', false);
		self::assertSame($l['revision'], $l2['revision'], 'unchanged document — no new revision');
	}

	public function testNewLandingMetaComesFromDefaults(): void
	{
		update_option(\AsiaDevTeam\LandingBuilder\Core\Defaults::OPTION, ['data.new_landing_meta' => ['lang' => 'th', 'region' => 'TH', 'dir' => 'ltr']]);
		$p = $this->project();
		$l = $this->landing($p['id'], ['meta' => ['lang' => 'en']]);
		self::assertSame('en', $l['document']['meta']['lang'], 'the agent value wins');
		self::assertSame('TH', $l['document']['meta']['region']);
		self::assertSame('ru_RU', $l['document']['meta']['locale'], 'section default for the rest');
	}

	public function testCreateNeedsAnExistingProject(): void
	{
		$e = $this->trl('trl_validation_failed', fn () => $this->landings()->create(['project_id' => Ids::new('prj'), 'name' => 'X']));
		self::assertSame(['/project_id'], self::paths($e));
		self::assertSame('not_found', $e->errors[0]['reason']);
	}

	public function testInvalidDocumentIsRejectedWithPathsIntoTheRequest(): void
	{
		$p = $this->project();
		$e = $this->trl('trl_validation_failed', fn () => $this->landing($p['id'], ['meta' => ['lang' => 'not a tag!', 'region' => 'th'], 'route' => ['path' => 'no-slash'], 'alien' => 1]));
		$paths = self::paths($e);
		self::assertContains('/document/meta/lang', $paths);
		self::assertContains('/document/meta/region', $paths);
		self::assertContains('/document/route/path', $paths);
		self::assertSame(0, $this->landings()->query([])['total']);
	}

	public function testModuleChecksBlockSavingAndSeeTheProject(): void
	{
		$p = $this->project();
		$seen = [];
		add_filter('trl_validate_document', static function (array $errors, array $doc, ?string $id, ?string $project) use (&$seen): array {
			$seen[] = [$id, $project];
			if (($doc['tree']['nodes']['root']['tag'] ?? null) === 'blink') {
				$errors[] = Errors::item('trl_components_bad_tag', 'Tag not allowed.', '/tree/nodes/root/tag', null, 'tag', ['main', 'section']);
			}
			return $errors;
		}, 10, 4);

		$e = $this->trl('trl_validation_failed', fn () => $this->landing($p['id'], ['tree' => ['root' => 'root', 'nodes' => ['root' => ['type' => 'section', 'tag' => 'blink']]]]));
		self::assertSame('trl_components_bad_tag', $e->errors[0]['code']);
		self::assertSame('/document/tree/nodes/root/tag', $e->errors[0]['path']);
		self::assertSame(['main', 'section'], $e->errors[0]['allowed']);
		self::assertSame($p['id'], $seen[0][1]);
		self::assertNull($seen[0][0], 'landing id is null while the landing is being created');
	}

	public function testDryRunCreatesNothing(): void
	{
		$p = $this->project();
		$l = $this->landings()->create(['project_id' => $p['id'], 'name' => 'Dry', 'document' => self::sampleDocument()], true);
		self::assertTrue($l['dry_run']);
		self::assertSame('draft', $l['status']);
		self::assertSame('Dry', $l['document']['meta']['name']);
		self::assertSame(0, $this->landings()->query([])['total']);
		self::assertSame([], $this->posts());
		self::assertCount(1, $this->audit(), 'only the project');
	}

	public function testDuplicateExternalIdIsAConflict(): void
	{
		$p = $this->project();
		$this->landing($p['id'], [], ['external_id' => 'x-1']);
		$e = $this->trl('trl_conflict', fn () => $this->landing($p['id'], [], ['external_id' => 'x-1']));
		self::assertSame('/external_id', $e->errors[0]['path']);
	}

	public function testNewerFormatIsRejected(): void
	{
		$p = $this->project();
		$e = $this->trl('trl_validation_failed', fn () => $this->landing($p['id'], ['format_version' => 99]));
		self::assertSame('format_too_new', $e->errors[0]['reason']);
	}

	// ---------------------------------------------------------------- save, patch

	public function testPutReplacesTheDocumentAndRenames(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$l2 = $this->landings()->save($l['id'], ['meta' => ['lang' => 'ru'], 'seo' => ['title' => 'New']], 1, 'replace', 'Replaced.', false, 'because', ['name' => 'Renamed']);

		self::assertSame(2, $l2['revision']);
		self::assertSame('Renamed', $l2['name']);
		self::assertSame('Renamed', $l2['document']['meta']['name']);
		self::assertSame(['title' => 'New'], $l2['document']['seo']);
		self::assertSame([], $l2['document']['route'], 'a section left out of PUT gets its default');
		self::assertSame(['ru', null], [$l2['lang'], $l2['region']]);
		self::assertSame('Renamed', $this->posts()[$l2['post_id']]['post_title']);
		$log = $this->audit('replace')[0];
		self::assertSame('because', $log['note']);
		self::assertSame(['1', '2'], [$log['revision_before'], $log['revision_after']]);
		self::assertContains('/name', array_column(json_decode((string) $log['diff'], true), 'path'));
	}

	public function testJsonPatchChangesOnePropertyByNodeIdAndKeepsTheRest(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$l2 = $this->landings()->patch($l['id'], [
			['op' => 'test', 'path' => '/tree/nodes/hero-title/content/text', 'value' => 'Bike rental'],
			['op' => 'replace', 'path' => '/tree/nodes/hero-title/content/text', 'value' => 'City bike rental'],
		], true, 1);

		self::assertSame(2, $l2['revision']);
		self::assertSame('City bike rental', $l2['document']['tree']['nodes']['hero-title']['content']['text']);
		$before = $l['document'];
		$before['tree']['nodes']['hero-title']['content']['text'] = 'City bike rental';
		self::assertEquals($before, $l2['document'], 'nothing else changed');
		$diff = json_decode((string) $this->audit('update')[0]['diff'], true);
		self::assertSame([['op' => 'replace', 'path' => '/document/tree/nodes/hero-title/content/text', 'old' => 'Bike rental', 'value' => 'City bike rental']], $diff);
	}

	public function testMergePatchNullResetsAnOverride(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], ['settings' => ['test.a' => 1, 'test.b' => 2]]);
		$l2 = $this->landings()->patch($l['id'], ['settings' => ['test.a' => null, 'test.c' => 3]], false, 1);
		self::assertSame(['test.b' => 2, 'test.c' => 3], $l2['document']['settings']);
	}

	public function testMetaNamePatchRenamesTheLanding(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$l2 = $this->landings()->patch($l['id'], [['op' => 'replace', 'path' => '/meta/name', 'value' => 'Via meta']], true, 1);
		self::assertSame('Via meta', $l2['name']);
		self::assertSame('Via meta · ' . $l['id'], $l2['title']);
		self::assertSame('Via meta', $this->posts()[$l['post_id']]['post_title']);
	}

	public function testStaleRevisionIsAConflictAndChangesNothing(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$this->landings()->patch($l['id'], ['seo' => ['title' => 'A']], false, 1);
		$e = $this->trl('trl_revision_conflict', fn () => $this->landings()->patch($l['id'], ['seo' => ['title' => 'B']], false, 1));
		self::assertSame(2, $e->extra['current_revision']);
		self::assertSame('A', $this->landings()->get($l['id'])['document']['seo']['title']);
	}

	public function testFailingPatchIsAtomic(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$e = $this->trl('trl_patch_failed', fn () => $this->landings()->patch($l['id'], [
			['op' => 'replace', 'path' => '/seo/title', 'value' => 'Changed'],
			['op' => 'remove', 'path' => '/tree/nodes/missing'],
		], true, 1));
		self::assertSame('/tree/nodes/missing', $e->errors[0]['path']);
		$now = $this->landings()->get($l['id']);
		self::assertSame(1, $now['revision']);
		self::assertSame('Bike rental', $now['document']['seo']['title']);
	}

	public function testUnchangedSaveKeepsTheRevision(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument());
		$l2 = $this->landings()->patch($l['id'], ['seo' => ['title' => 'Bike rental']], false, 1);
		self::assertSame(1, $l2['revision']);
		self::assertTrue($l2['unchanged']);
		self::assertSame([], $this->audit('update'));
	}

	public function testDryRunSaveReturnsTheWouldBeRecord(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$dry = $this->landings()->patch($l['id'], ['seo' => ['title' => 'Dry']], false, 1, true);
		self::assertTrue($dry['dry_run']);
		self::assertSame(2, $dry['revision']);
		self::assertSame('Dry', $dry['document']['seo']['title']);
		self::assertSame(1, $this->landings()->get($l['id'])['revision']);
	}

	public function testListenerFailureRollsTheSaveBack(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		add_action('trl_landing_saved', static function (): void {
			throw new \RuntimeException('dependencies failed');
		});
		try {
			$this->landings()->patch($l['id'], ['meta' => ['name' => 'Never']], false, 1);
			self::fail('exception expected');
		} catch (\RuntimeException) {
		}
		$now = $this->landings()->get($l['id']);
		self::assertSame([1, 'Landing'], [$now['revision'], $now['name']]);
		self::assertSame([], $this->audit('update'));
		self::assertSame('Landing', $this->posts()[$l['post_id']]['post_title']);
	}

	// ---------------------------------------------------------------- project isolation

	public function testResourcesMustBelongToTheLandingProject(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$res = $this->withResources();
		$res->add('res_01jf000000000000000000000a', $p['id']);
		$res->add('res_01jf000000000000000000000b', $q['id'], 'component');

		$ok = $this->landing($p['id'], ['uses' => ['resources' => ['res_01jf000000000000000000000a' => ['revision' => 1]]]]);
		self::assertSame(1, $ok['revision']);

		$e = $this->trl('trl_validation_failed', fn () => $this->landing($p['id'], [
			'uses' => ['resources' => ['res_01jf000000000000000000000b' => [], 'res_01jf00000000000000000000zz' => []]],
			'tree' => ['root' => 'root', 'nodes' => ['root' => ['type' => 'section', 'library' => ['ref' => 'res_01jf000000000000000000000b', 'mode' => 'linked']]]],
		]));
		$byCode = [];
		foreach ($e->errors as $item) {
			$byCode[$item['code']][] = $item['path'];
		}
		self::assertSame(['/document/uses/resources/res_01jf000000000000000000000b', '/document/tree/nodes/root/library/ref'], $byCode['trl_data_foreign_resource']);
		self::assertSame(['/document/uses/resources/res_01jf00000000000000000000zz'], $byCode['trl_data_resource_missing']);
	}

	public function testIsolationIsCheckedOnPatchToo(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$this->withResources()->add('res_01jf000000000000000000000b', $q['id']);
		$l = $this->landing($p['id']);
		$e = $this->trl('trl_validation_failed', fn () => $this->landings()->patch($l['id'], [['op' => 'add', 'path' => '/uses/resources/res_01jf000000000000000000000b', 'value' => []]], true, 1));
		self::assertSame('/uses/resources/res_01jf000000000000000000000b', $e->errors[0]['path']);
		self::assertSame('trl_data_foreign_resource', $e->errors[0]['code']);
	}

	public function testIsolationErrorsAreNotDuplicatedByModuleChecks(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$this->withResources()->add('res_01jf000000000000000000000b', $q['id'], 'design');
		add_filter('trl_validate_document', static function (array $errors): array {
			$errors[] = Errors::item('trl_validation_failed', 'Resource belongs to another project.', '/uses/resources/res_01jf000000000000000000000b', 'res_01jf000000000000000000000b', 'foreign_project');
			$errors[] = Errors::item('trl_validation_failed', 'Wrong type.', '/tree/nodes/root/library/ref', 'res_01jf000000000000000000000b', 'wrong_type');
			return $errors;
		});
		$e = $this->trl('trl_validation_failed', fn () => $this->landing($p['id'], [
			'uses' => ['resources' => ['res_01jf000000000000000000000b' => []]],
			'tree' => ['root' => 'root', 'nodes' => ['root' => ['type' => 'section', 'library' => ['ref' => 'res_01jf000000000000000000000b', 'mode' => 'linked']]]],
		]));
		$reasons = array_map(static fn (array $i): string => $i['path'] . ' ' . $i['reason'], $e->errors);
		self::assertSame([
			'/document/uses/resources/res_01jf000000000000000000000b foreign_project',
			'/document/tree/nodes/root/library/ref wrong_type',
			'/document/tree/nodes/root/library/ref foreign_project',
		], $reasons, 'the same problem once; a different problem at the same path is kept');
	}

	// ---------------------------------------------------------------- record fields

	public function testLifecycleFieldsChangeWithoutANewRevision(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$l2 = $this->landings()->updateRecord($l['id'], ['status' => 'published', 'published_version_id' => 'ver_01jf0000000000000000000000', 'published_at' => '2026-12-19T10:00:00+07:00', 'live_route_id' => 'rte_01jf0000000000000000000000'], 1, 'publish', 'Published.');

		self::assertSame(1, $l2['revision']);
		self::assertSame('published', $l2['status']);
		self::assertSame('2026-12-19T03:00:00Z', $l2['published_at']);
		self::assertSame('rte_01jf0000000000000000000000', $l2['live_route_id']);
		$log = $this->audit('publish')[0];
		self::assertSame(['1', '1'], [$log['revision_before'], $log['revision_after']]);

		$l3 = $this->landings()->updateRecord($l['id'], ['name' => 'By record'], null, 'rename', 'Renamed.');
		self::assertSame([2, 'By record', 'By record'], [$l3['revision'], $l3['name'], $l3['document']['meta']['name']]);

		$this->trl('trl_revision_conflict', fn () => $this->landings()->updateRecord($l['id'], ['status' => 'unpublished'], 1, 'unpublish', ''));
		$this->trl('trl_validation_failed', fn () => $this->landings()->updateRecord($l['id'], ['status' => 'live'], null, 'x', ''));
		$this->expectException(\InvalidArgumentException::class);
		$this->landings()->updateRecord($l['id'], ['state' => []], null, 'x', '');
	}

	// ---------------------------------------------------------------- delete

	public function testDeleteRemovesTheLandingItsVersionsAndPost(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$other = $this->landing($p['id'], [], ['name' => 'Other']);
		$this->db->tables['wp_trl_versions'] = [['id' => 'ver_a', 'landing_id' => $l['id']], ['id' => 'ver_b', 'landing_id' => $other['id']]];
		$this->db->tables['wp_trl_render_cache'] = [['version_id' => 'ver_a', 'variant' => 'x'], ['version_id' => 'ver_b', 'variant' => 'x']];
		$this->db->tables['wp_trl_dependencies'] = [
			['id' => '1', 'from_type' => 'landing', 'from_id' => $l['id'], 'to_type' => 'media', 'to_id' => '55'],
			['id' => '2', 'from_type' => 'version', 'from_id' => 'ver_a', 'to_type' => 'media', 'to_id' => '55'],
			['id' => '3', 'from_type' => 'landing', 'from_id' => $other['id'], 'to_type' => 'landing', 'to_id' => $l['id']],
		];
		$this->db->tables['wp_trl_preview_tokens'] = [['id' => 'tok_a', 'landing_id' => $l['id']]];
		$this->db->tables['wp_trl_links'] = [['id' => '1', 'from_landing' => $l['id'], 'to_landing' => $other['id']], ['id' => '2', 'from_landing' => $other['id'], 'to_landing' => $l['id']]];
		$events = [];
		add_action('trl_landing_deleting', static function (string $id) use (&$events): void { $events[] = "deleting {$id}"; });
		add_action('trl_landing_deleted', static function (string $id) use (&$events): void { $events[] = "deleted {$id}"; });

		$res = $this->landings()->delete($l['id'], 1, false, 'cleanup');

		self::assertSame(['id' => $l['id'], 'title' => 'Landing · ' . $l['id'], 'deleted' => true, 'versions' => 1], $res);
		self::assertFalse($this->landings()->exists($l['id']));
		self::assertSame(['ver_b'], array_column($this->db->tables['wp_trl_versions'], 'id'));
		self::assertSame(['ver_b'], array_column($this->db->tables['wp_trl_render_cache'], 'version_id'));
		self::assertSame(['3'], array_column($this->db->tables['wp_trl_dependencies'], 'id'));
		self::assertSame([], $this->db->tables['wp_trl_preview_tokens']);
		self::assertSame(['2'], array_column($this->db->tables['wp_trl_links'], 'id'));
		self::assertArrayNotHasKey($l['post_id'], $this->posts());
		self::assertArrayHasKey($other['post_id'], $this->posts());
		self::assertSame(["deleting {$l['id']}", "deleted {$l['id']}"], $events);
		self::assertSame('cleanup', $this->audit('delete')[0]['note']);
	}

	public function testPublishedLandingCannotBeDeleted(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		$this->landings()->updateRecord($l['id'], ['status' => 'published'], null, 'publish', '');
		$e = $this->trl('trl_conflict', fn () => $this->landings()->delete($l['id'], 1));
		self::assertSame('published', $e->errors[0]['reason']);
		self::assertTrue($this->landings()->exists($l['id']));
	}

	public function testDeleteDryRunAndStaleRevision(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id']);
		self::assertSame(['id' => $l['id'], 'title' => 'Landing · ' . $l['id'], 'deleted' => false, 'versions' => 0, 'dry_run' => true], $this->landings()->delete($l['id'], 1, true));
		$this->trl('trl_revision_conflict', fn () => $this->landings()->delete($l['id'], 7));
		self::assertTrue($this->landings()->exists($l['id']));
	}

	public function testCreateAndDeleteInOneTransactionLeaveNoPost(): void
	{
		$p = $this->project();
		Tx::run(function () use ($p): void {
			$l = $this->landing($p['id']);
			$this->landings()->delete($l['id'], 1);
		});
		self::assertSame([], $this->posts());
	}

	// ---------------------------------------------------------------- duplicate

	public function testDuplicateKeepsNodeIdsAndDropsRouteCanonicalExternalId(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], self::sampleDocument(), ['external_id' => 'ext-7', 'name' => 'Base']);
		$copy = $this->landings()->duplicate($l['id'], []);

		self::assertNotSame($l['id'], $copy['id']);
		self::assertSame('Base (copy)', $copy['name']);
		self::assertSame('draft', $copy['status']);
		self::assertNull($copy['external_id']);
		self::assertSame([], $copy['document']['route']);
		self::assertArrayNotHasKey('canonical', $copy['document']['seo']);
		self::assertSame(array_keys($l['document']['tree']['nodes']), array_keys($copy['document']['tree']['nodes']));
		self::assertSame($l['document']['integrations'], $copy['document']['integrations'], 'same project keeps connections');
		self::assertSame(['/route', '/seo/canonical', '/external_id'], array_column($copy['dropped'], 'path'));
		self::assertSame($l['id'], $copy['source_id']);
		self::assertSame('duplicate', $this->audit('duplicate')[0]['action']);
	}

	public function testDuplicateIntoAnotherProjectDropsForeignData(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$res = $this->withResources();
		$res->add('res_01jf000000000000000000000a', $p['id']);
		$doc = self::sampleDocument();
		$doc['uses'] = ['resources' => ['res_01jf000000000000000000000a' => []]];
		$l = $this->landing($p['id'], $doc);

		$copy = $this->landings()->duplicate($l['id'], ['project_id' => $q['id'], 'name' => 'Into B']);

		self::assertSame($q['id'], $copy['project_id']);
		self::assertSame([], $copy['document']['uses']['resources']);
		self::assertSame([], $copy['document']['integrations']['connections']);
		self::assertSame([], $copy['document']['events']['evt_cta']['recipients']);
		self::assertSame([], $copy['document']['links']);
		$reasons = array_column($copy['dropped'], 'reason', 'path');
		self::assertSame('foreign_resource', $reasons['/uses/resources/res_01jf000000000000000000000a']);
		self::assertSame('foreign_connections', $reasons['/integrations/connections']);
		self::assertSame('foreign_connections', $reasons['/events/evt_cta/recipients/1']);
		self::assertSame('foreign_links', $reasons['/links']);
	}

	// ---------------------------------------------------------------- reading

	public function testQueryForOtherModules(): void
	{
		$p = $this->project('A');
		$q = $this->project('B');
		$a = $this->landing($p['id'], ['meta' => ['lang' => 'ru']], ['name' => 'Alpha', 'external_id' => 'e-a']);
		$b = $this->landing($p['id'], ['meta' => ['lang' => 'en']], ['name' => 'Beta']);
		$c = $this->landing($q['id'], [], ['name' => 'Gamma', 'external_id' => 'e-c']);

		$res = $this->landings()->query(['project_id' => $p['id'], 'lang' => 'en']);
		self::assertSame(1, $res['total']);
		self::assertSame($b['id'], $res['items'][0]['id']);
		self::assertArrayNotHasKey('document', $res['items'][0], 'no document unless asked for');

		$res = $this->landings()->query(['ids' => [$a['id'], $c['id']]], 10, 0, ['name', 'document']);
		self::assertSame([$a['id'], $c['id']], array_column($res['items'], 'id'));
		self::assertSame(['id', 'title', 'name', 'document'], array_keys($res['items'][0]));

		self::assertSame([$c['id']], array_column($this->landings()->query(['external_ids' => ['e-c', 'nope']])['items'], 'id'));
		self::assertSame([$b['id']], array_column($this->landings()->query(['search' => 'bet'])['items'], 'id'));
		self::assertSame(3, $this->landings()->query(['status' => 'draft'])['total']);
		$this->expectException(\InvalidArgumentException::class);
		$this->landings()->query(['color' => 'red']);
	}

	public function testFindByPostIdAndExternal(): void
	{
		$p = $this->project();
		$l = $this->landing($p['id'], [], ['external_id' => 'ext-9']);
		self::assertSame($l['id'], $this->landings()->findByPostId((int) $l['post_id'])['id']);
		self::assertNull($this->landings()->findByPostId(99999));
		self::assertSame($l['id'], $this->landings()->findByExternal('ext-9')['id']);
		self::assertNull($this->landings()->findByExternal('nope'));
	}
}
