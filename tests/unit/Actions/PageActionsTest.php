<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Actions\ActionsModule;
use AsiaDevTeam\LandingBuilder\Actions\ActionsSchemas;
use AsiaDevTeam\LandingBuilder\Actions\ActionsValidator;
use AsiaDevTeam\LandingBuilder\Actions\PageActions;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Actions\UrlParams;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Actions\Support\ActionsTestCase;

/** Attributes of nodes for their actions, places of use, URL parameter rules, save checks, module registration. */
#[CoversClass(PageActions::class)]
#[CoversClass(UrlParams::class)]
#[CoversClass(SharedResources::class)]
#[CoversClass(LandingInfo::class)]
#[CoversClass(ActionsValidator::class)]
#[CoversClass(ActionsModule::class)]
#[CoversClass(ActionsSchemas::class)]
final class PageActionsTest extends ActionsTestCase
{
	private const SHARED = 'res_00000000000000000000000001';
	private const RULES = 'res_00000000000000000000000002';

	public function testRegistration(): void
	{
		$doc = $this->c->get(Document::class);
		self::assertSame('actions', $doc->sections()['actions']['module']);
		self::assertSame('actions', $doc->sections()['links']['module']);
		foreach (['action', 'url_params', 'collection', 'link_rule'] as $t) {
			self::assertArrayHasKey($t, $this->resources->defined, $t);
		}
		$s = $this->c->get(SchemaRegistry::class);
		self::assertSame([], $s->validate('actions-section', [
			'act_wa' => ['type' => 'messenger', 'messenger' => 'whatsapp', 'to' => '+15550100', 'message' => 'Hi', 'events' => ['evt_wa']],
			'act_book' => ['ref' => self::SHARED, 'utm' => ['campaign' => 'x']],
			'act_ext' => ['type' => 'external', 'url' => 'https://partner.example/?a={{visit.utm_source}}', 'url_params' => ['external' => true, 'hosts' => ['partner.example']]],
		]));
		self::assertNotSame([], $s->validate('actions-section', ['act' => ['url' => 'https://x.example/']]), 'type or ref is required');
		self::assertNotSame([], $s->validate('actions-section', ['act' => ['type' => 'external', 'secret_script' => 'x']]), 'unknown fields are refused');
		self::assertSame([], $s->validate('links-section', ['parent' => self::A, 'groups' => [self::RULES], 'related' => [['landing' => self::B, 'anchor' => 'Велопрокат'], ['url' => 'https://example.test/x/']], 'rules' => 'none']));
	}

	public function testAttrsHrefTargetRelAndPlaces(): void
	{
		$this->landing(self::A, 'Bike rental');
		$this->resources->add(self::SHARED, 'action', ['type' => 'internal', 'landing' => self::A, 'events' => ['evt_book']]);
		$doc = self::doc(['actions' => [
			'act_book' => ['ref' => self::SHARED, 'utm' => ['source' => 'landing']],
			'act_ext' => ['type' => 'external', 'url' => 'https://partner.example/', 'attrs' => ['rel' => ['sponsored']]],
		], 'events' => ['evt_book' => ['type' => 'click']]], [
			'n_btn' => ['type' => 'button', 'actions' => ['act_book', 'act_ext']],
			'n_link' => ['type' => 'link', 'actions' => ['act_ext']],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		$attrs = $pa->attrs([], $doc['tree']['nodes']['n_btn'], $ctx);
		self::assertSame('http://example.test/bike-rental/?utm_source=landing', $attrs['href'], 'shared action expanded, target URL at output');
		self::assertArrayNotHasKey('target', $attrs);
		self::assertContains('trl_actions_duplicate_handler', self::codes($ctx->issues()), 'two links on one element');
		$ext = $pa->attrs([], $doc['tree']['nodes']['n_link'], $ctx);
		self::assertSame(['href' => 'https://partner.example/', 'target' => '_blank', 'rel' => 'sponsored'], $ext);
		$cfg = $ctx->scripts()['events'];
		self::assertSame(['evt_book'], $cfg['actions']['n_btn:act_book']['events'], 'place "<node>:<action>" with its events');
		self::assertSame('n_btn', $cfg['actions']['n_btn:act_book']['node']);
		self::assertTrue($cfg['params']['internal']);
		self::assertContains('_wpnonce', $cfg['params']['deny']);
		self::assertSame(1, count(array_keys($cfg['params']['allow'], 'utm_*', true)), 'page rules once');
		self::assertArrayNotHasKey('n_link:act_ext', $cfg['actions'], 'external links get nothing from the client unless rules pass parameters to them');
	}

	public function testUrlParamRules(): void
	{
		$this->resources->add(self::RULES, 'url_params', ['allow' => ['utm_*', 'promo'], 'external' => true, 'hosts' => ['*.partner.example'], 'deny' => ['utm_term']]);
		$p = $this->c->get(UrlParams::class);
		$res = fn (string $rid): mixed => $this->resources->items[$rid]['payload'] ?? null;
		$page = $p->page(['ref' => self::RULES, 'mode' => 'replace'], $res);
		self::assertSame(['utm_*', 'promo'], $page['allow']);
		self::assertTrue($page['external']);
		self::assertSame('replace', $page['mode']);
		self::assertContains('utm_term', $page['deny'], 'denied by the resource');
		self::assertContains('*email*', $page['deny'], 'personal data never kept');
		self::assertContains('trl_*', $page['deny'], 'service parameters never kept');
		$action = $p->action($page, ['external' => false, 'deny' => ['promo']]);
		self::assertFalse($action['external']);
		self::assertContains('promo', $action['deny']);
		self::assertContains('utm_term', $action['deny'], 'deny lists add up');
		self::assertSame(UrlParams::BASE['allow'], $p->page(null, $res)['allow']);
		$masks = $p->page(['allow' => ['*', 'utm_*', 'user_email', 'Client_Phone']], $res);
		self::assertSame(['utm_*', 'user_email', 'Client_Phone'], $masks['allow'], 'a bare "*" is never allowed');
		foreach (['*email*', '*phone*', '*token*', '*pass*', '*secret*', '*session*', '*auth*', '*login*', '*_name', 'user[*'] as $mask) {
			self::assertContains($mask, $masks['deny'], $mask . ' — personal data are denied by masks, whatever is allowed');
		}
	}

	public function testDocumentChecks(): void
	{
		$this->landing(self::A, 'Bike rental');
		$this->landing(self::C, 'Foreign', 'published', [], 'prj_2');
		$this->resources->add(self::RULES, 'url_params', []);
		$v = $this->c->get(ActionsValidator::class);
		$errors = $v->document([
			'actions' => [
				'a1' => ['type' => 'internal', 'landing' => self::C],
				'a2' => ['ref' => self::RULES],
				'a3' => ['type' => 'teleport'],
				'a4' => ['type' => 'external'],
				'a5' => ['type' => 'internal', 'landing' => self::A],
			],
			'links' => ['parent' => 'lnd_0000000000000000000000000z', 'groups' => [self::RULES]],
		], 'prj_1', self::SELF);
		$by = [];
		foreach ($errors as $e) {
			$by[$e['path']] = $e['reason'];
		}
		self::assertSame(['/actions/a1/landing' => 'foreign_project', '/actions/a2/ref' => 'wrong_type', '/actions/a3/type' => 'unknown_type', '/actions/a4/url' => 'required', '/links/parent' => 'not_found', '/links/groups/0' => 'wrong_type'], $by);
		self::assertSame('trl_actions_invalid', $errors[0]['code']);
	}

	public function testFilterAndSnapshotHooks(): void
	{
		(new ActionsModule())->boot($this->c);
		$this->landing(self::A, 'Bike rental');
		$this->landings->add(self::SELF, 'Self', 'draft');
		$doc = self::doc(['actions' => ['act' => ['type' => 'internal', 'landing' => self::A]]], ['n_btn' => ['type' => 'button', 'actions' => ['act']]]);
		$attrs = apply_filters(Hooks::COMPONENT_ACTION_ATTRS, [], $doc['tree']['nodes']['n_btn'], $this->ctx($doc, RenderContext::PREVIEW));
		self::assertSame('http://example.test/bike-rental/', $attrs['href']);
		$fixed = apply_filters(Hooks::SNAPSHOT_FIXED, [], self::SELF, $doc, []);
		self::assertSame([], $fixed['actions']['lists']);
		self::assertSame(UrlParams::BASE['allow'], $fixed['actions']['url_params']['allow'], 'rules of the page fixed in the version');
	}

	public function testLandingLookupsAreBatchedAndForgottenOnChanges(): void
	{
		(new ActionsModule())->boot($this->c);
		$this->landing(self::A, 'Bike rental');
		$this->landing(self::B, 'Tour');
		$info = $this->c->get(LandingInfo::class);
		$before = $this->landings->queries;
		$info->prefetch([self::A, self::B, self::C]);
		self::assertSame('Bike rental', $info->get(self::A)['name']);
		self::assertSame('Tour', $info->get(self::B)['name']);
		self::assertNull($info->get(self::C));
		self::assertSame($before + 1, $this->landings->queries, 'one query for many landings');
		$this->landings->items[self::A]['status'] = 'unpublished';
		self::assertNull($info->problem(self::A), 'kept for the request');
		foreach ([Hooks::LANDING_SAVED, Hooks::RESOURCE_CHANGED, Hooks::CACHE_RESET] as $hook) {
			$this->landings->items[self::A]['status'] = $hook === Hooks::CACHE_RESET ? 'archived' : 'unpublished';
			do_action($hook, self::A, [], 2);
			self::assertSame($this->landings->items[self::A]['status'], $info->problem(self::A), $hook);
		}
	}
}
