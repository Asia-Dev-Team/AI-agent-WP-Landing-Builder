<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Routing;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Routing\Lang\LangGroups;
use AsiaDevTeam\LandingBuilder\Routing\RoutingModule;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\FakeLandingStore;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\FakeResourceStore;
use AsiaDevTeam\LandingBuilder\Tests\Routing\Support\RoutingTestCase;

final class LangGroupsTest extends RoutingTestCase
{
	private FakeLandingStore $landings;
	private FakeResourceStore $resources;
	private string $ru;
	private string $en;
	private string $th;

	protected function setUp(): void
	{
		parent::setUp();
		$this->landings = new FakeLandingStore();
		$this->resources = new FakeResourceStore();
		$this->c->instance(LandingStoreInterface::class, $this->landings);
		$this->c->instance(ResourceStoreInterface::class, $this->resources);
		(new RoutingModule())->boot($this->c);
		$this->ru = self::landingId('ru');
		$this->en = self::landingId('en');
		$this->th = self::landingId('th');
		foreach ([$this->ru, $this->en, $this->th] as $id) {
			$this->landings->add($id);
		}
		$this->landings->add(self::landingId('other'), 'prj_2');
	}

	private function lg(): LangGroups
	{
		return $this->c->get(LangGroups::class);
	}

	private function members(): array
	{
		return [
			['landing_id' => $this->ru, 'lang' => 'ru', 'x_default' => true],
			['landing_id' => $this->en, 'lang' => 'EN', 'region' => 'th'],
			['landing_id' => $this->th, 'lang' => 'th'],
		];
	}

	public function testCreateAndView(): void
	{
		$res = $this->lg()->create(['project_id' => 'prj_1', 'name' => 'Visa', 'members' => $this->members()], false, 'group');
		self::assertSame('lang_group', $res['type']);
		$v = $this->lg()->view($res);
		self::assertSame('Visa · ' . $res['id'], $v['title']);
		self::assertSame([], $v['issues']);
		self::assertSame('en-TH', $v['state'][1]['hreflang']);
		self::assertFalse($v['state'][0]['published']);
		self::assertSame($res['id'], $this->lg()->groupOf($this->en)['id']);
	}

	public function testValidation(): void
	{
		$cases = [
			[[['landing_id' => $this->ru, 'lang' => 'ru'], ['landing_id' => $this->ru, 'lang' => 'en']], 'duplicate_landing'],
			[[['landing_id' => $this->ru, 'lang' => 'ru'], ['landing_id' => $this->en, 'lang' => 'RU']], 'duplicate_hreflang'],
			[[['landing_id' => $this->ru, 'lang' => 'ru', 'x_default' => true], ['landing_id' => $this->en, 'lang' => 'en', 'x_default' => true]], 'several_x_default'],
			[[['landing_id' => self::landingId('zz'), 'lang' => 'ru']], 'landing_not_found'],
			[[['landing_id' => self::landingId('other'), 'lang' => 'ru']], 'other_project'],
			[[['landing_id' => $this->ru, 'lang' => 'russian']], 'pattern'],
			[[], 'minItems'],
		];
		foreach ($cases as [$members, $reason]) {
			try {
				$this->lg()->create(['project_id' => 'prj_1', 'members' => $members], false, null);
				self::fail($reason);
			} catch (TrlException $e) {
				self::assertContains($reason, array_column($e->errors, 'reason'), json_encode($e->errors));
			}
		}
		self::assertSame([], $this->resources->res, 'nothing created');

		$this->lg()->create(['project_id' => 'prj_1', 'members' => [['landing_id' => $this->ru, 'lang' => 'ru']]], false, null);
		try {
			$this->lg()->create(['project_id' => 'prj_1', 'members' => [['landing_id' => $this->ru, 'lang' => 'ru']]], false, null);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_route_lang_group_conflict', $e->errorCode);
			self::assertSame(409, $e->status());
		}
		try {
			$this->lg()->create(['members' => []], false, null);
			self::fail();
		} catch (TrlException $e) {
			self::assertSame('trl_validation_failed', $e->errorCode);
		}
	}

	public function testDirectResourceWritesAreValidatedThroughTheHook(): void
	{
		$this->expectException(TrlException::class);
		$this->resources->create(['project_id' => 'prj_1', 'type' => 'lang_group', 'payload' => ['members' => [['landing_id' => self::landingId('other'), 'lang' => 'ru']]]]);
	}

	public function testAlternatesOnlyPublishedIndexable(): void
	{
		$this->lg()->create(['project_id' => 'prj_1', 'members' => $this->members()], false, null);
		self::assertSame([], $this->lg()->alternates($this->ru), 'nothing published');
		$this->routes()->activate($this->ru, ['path' => '/visa/']);
		$this->routes()->activate($this->en, ['path' => '/en/visa/']);
		$this->routes()->activate($this->th, ['path' => '/visa-th/'], ['indexable' => false]);

		$alt = $this->lg()->alternates($this->en);
		self::assertSame(['ru', 'en-TH', 'x-default'], array_column($alt, 'hreflang'));
		self::assertSame('https://site.example/visa/', $alt[2]['url']);
		self::assertTrue($alt[1]['current']);
		self::assertSame($alt, apply_filters('trl_lang_alternates', [], $this->en, ['indexable_only' => true]), 'other modules read it through the filter');

		$all = $this->lg()->alternates($this->en, false);
		self::assertSame(['ru', 'en-TH', 'th', 'x-default'], array_column($all, 'hreflang'), 'the language switcher sees published noindex versions');
		self::assertSame([], $this->lg()->alternates($this->th), 'a noindex page has no hreflang');

		$this->routes()->retire($this->ru, '410');
		self::assertSame(['en-TH'], array_column($this->lg()->alternates($this->en), 'hreflang'), 'unpublished members (and their x-default) drop out');
	}

	public function testExpiredMembersDropOut(): void
	{
		$this->lg()->create(['project_id' => 'prj_1', 'members' => $this->members()], false, null);
		$this->routes()->activate($this->ru, ['path' => '/visa/'], ['expiry' => ['to' => 1000, 'on_expire' => '410']]);
		$this->routes()->activate($this->en, ['path' => '/en/visa/']);
		self::assertSame(['en-TH'], array_column($this->lg()->alternates($this->en), 'hreflang'));
	}

	public function testPublishingPurgesTheOtherMembers(): void
	{
		$this->lg()->create(['project_id' => 'prj_1', 'members' => $this->members()], false, null);
		$this->routes()->activate($this->en, ['path' => '/en/visa/']);
		$r = $this->routes()->activate($this->ru, ['path' => '/visa/']);
		self::assertEqualsCanonicalizing(['https://site.example/visa/', 'https://site.example/en/visa/'], $r['purge_urls']);
		$r = $this->routes()->retire($this->ru, '404');
		self::assertEqualsCanonicalizing(['https://site.example/visa/', 'https://site.example/en/visa/'], $r['purge_urls']);
	}

	public function testChangesPurgeOldAndNewMembers(): void
	{
		$this->routes()->activate($this->ru, ['path' => '/visa/']);
		$this->routes()->activate($this->en, ['path' => '/en/visa/']);
		$this->routes()->activate($this->th, ['path' => '/th/visa/']);
		$GLOBALS['trl_test_wp']['http'] = [];
		$g = $this->lg()->create(['project_id' => 'prj_1', 'members' => array_slice($this->members(), 0, 2)], false, null);
		self::assertEqualsCanonicalizing(['/purge/visa/', '/purge/en/visa/'], array_values(array_unique(array_map(static fn (string $p): string => substr($p, strpos($p, '/purge')), $this->purges()))));

		$GLOBALS['trl_test_wp']['http'] = [];
		$p = $this->lg()->patch($g['id'], ['members' => [['landing_id' => $this->ru, 'lang' => 'ru'], ['landing_id' => $this->th, 'lang' => 'th']]], false, 1, false, null);
		self::assertSame(2, $p['revision']);
		self::assertEqualsCanonicalizing(['/purge/visa/', '/purge/en/visa/', '/purge/th/visa/'], array_values(array_unique(array_map(static fn (string $p): string => substr($p, strpos($p, '/purge')), $this->purges()))), 'old and new members');

		$GLOBALS['trl_test_wp']['http'] = [];
		$this->lg()->delete($g['id'], null, false);
		self::assertCount(4, $this->purges(), 'two remaining members, GET and HEAD');
		self::assertNull($this->lg()->groupOf($this->ru));
	}

	public function testPatchJsonPatchAndRevisionConflict(): void
	{
		$g = $this->lg()->create(['project_id' => 'prj_1', 'name' => 'A', 'members' => $this->members()], false, null);
		$p = $this->lg()->patch($g['id'], [['op' => 'replace', 'path' => '/name', 'value' => 'B'], ['op' => 'remove', 'path' => '/members/2']], true, 1, false, null);
		self::assertSame('B', $p['payload']['name']);
		self::assertCount(2, $p['payload']['members']);
		$this->expectException(TrlException::class);
		$this->lg()->replace($g['id'], ['members' => $this->members()], 1, false, null);
	}

	public function testNotALangGroup(): void
	{
		$this->resources->res['res_x'] = ['id' => 'res_x', 'type' => 'variables', 'project_id' => 'prj_1', 'payload' => [], 'external_id' => 'ext-x', 'revision' => 1];
		foreach ([fn () => $this->lg()->get('res_x'), fn () => $this->lg()->byExternal('ext-x')] as $call) {
			try {
				$call();
				self::fail();
			} catch (TrlException $e) {
				self::assertSame('trl_not_found', $e->errorCode);
			}
		}
	}

	public function testPointersOfTheLandingRecordFollowTheRoutes(): void
	{
		$this->routes()->reserve($this->ru, ['path' => '/visa/']);
		$working = $this->landings->landings[$this->ru]['working_route_id'];
		self::assertNotNull($working);
		$this->routes()->activate($this->ru, ['path' => '/visa/']);
		self::assertSame($working, $this->landings->landings[$this->ru]['live_route_id'], 'the reservation became the live route');
		self::assertNull($this->landings->landings[$this->ru]['working_route_id']);
		$this->routes()->retire($this->ru, '410');
		self::assertNull($this->landings->landings[$this->ru]['live_route_id']);
		self::assertSame('route.pointers', $this->landings->updates[0][2]);
	}
}
