<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Integrations;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Adapter;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Clarity;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Ga4;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Gtm;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\MetaPixel;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\YandexMetrika;
use AsiaDevTeam\LandingBuilder\Integrations\Connections;
use AsiaDevTeam\LandingBuilder\Integrations\Events;
use AsiaDevTeam\LandingBuilder\Integrations\IntegrationsConfig;
use AsiaDevTeam\LandingBuilder\Integrations\IntegrationsModule;
use AsiaDevTeam\LandingBuilder\Integrations\IntegrationsSchemas;
use AsiaDevTeam\LandingBuilder\Integrations\IntegrationsValidator;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Actions\Support\ActionsTestCase;

/** Analytics connections and events: inheritance, two counters, no analytics, one event to several systems, duplicates, test mode. */
#[CoversClass(IntegrationsModule::class)]
#[CoversClass(IntegrationsSchemas::class)]
#[CoversClass(Connections::class)]
#[CoversClass(Events::class)]
#[CoversClass(IntegrationsConfig::class)]
#[CoversClass(IntegrationsValidator::class)]
#[CoversClass(Providers::class)]
#[CoversClass(Adapter::class)]
#[CoversClass(YandexMetrika::class)]
#[CoversClass(Ga4::class)]
#[CoversClass(Gtm::class)]
#[CoversClass(MetaPixel::class)]
#[CoversClass(Clarity::class)]
final class IntegrationsTest extends ActionsTestCase
{
	private const YM1 = 'res_00000000000000000000000031';
	private const YM2 = 'res_00000000000000000000000032';
	private const GA = 'res_00000000000000000000000033';
	private const CL = 'res_00000000000000000000000034';

	protected function setUp(): void
	{
		parent::setUp();
		$this->resources->add(self::YM1, 'integration', ['provider' => 'yandex_metrika', 'name' => 'Main', 'public_id' => '11111111', 'scope' => 'project', 'order' => 20]);
		$this->resources->add(self::YM2, 'integration', ['provider' => 'yandex_metrika', 'name' => 'Campaign', 'public_id' => '22222222', 'scope' => 'landing', 'init' => ['webvisor' => true]]);
		$this->resources->add(self::GA, 'integration', ['provider' => 'ga4', 'public_id' => 'G-ABC123DEF4', 'scope' => 'project', 'order' => 10, 'load' => ['trigger' => 'idle']]);
		$this->resources->add(self::CL, 'integration', ['provider' => 'clarity', 'public_id' => 'abcd12345e', 'scope' => 'project', 'status' => 'disabled']);
	}

	private function built(array $doc): array
	{
		$cfg = $this->c->get(IntegrationsConfig::class);
		return $cfg->build($doc, Connections::inherited($this->resources->listByProject('prj_1', 'integration')), fn (string $rid): mixed => ($this->resources->items[$rid]['type'] ?? null) === 'integration' ? $this->resources->items[$rid]['payload'] : null);
	}

	public function testRegistrationAndSchemas(): void
	{
		$doc = $this->c->get(Document::class);
		self::assertSame('integrations', $doc->sections()['integrations']['module']);
		self::assertSame('integrations', $doc->sections()['events']['module']);
		self::assertArrayHasKey('integration', $this->resources->defined);
		self::assertSame(['yandex_metrika', 'ga4', 'gtm', 'meta_pixel', 'clarity'], $this->c->get(Providers::class)->ids());
		$s = $this->c->get(SchemaRegistry::class);
		self::assertSame([], $s->validate('integrations-section', ['inherit' => true, 'disabled' => [self::GA], 'connections' => [self::YM2, ['id' => 'px', 'provider' => 'meta_pixel', 'public_id' => '123456789012345', 'load' => ['trigger' => 'consent', 'consent' => ['required' => true, 'category' => 'marketing']]]]]));
		self::assertSame([], $s->validate('events-section', ['evt_wa' => ['name' => 'whatsapp_click', 'type' => 'click', 'targets' => ['roles' => ['cta']], 'params' => ['place' => '{{node.id}}', 'src' => '{{visit.utm_source}}'], 'repeat' => ['mode' => 'every', 'interval_ms' => 2000],
			'recipients' => [['connection' => self::YM1, 'event_name' => 'wa'], ['connection' => 'px', 'event_name' => 'Contact', 'params_map' => ['src' => false]]]]]));
		self::assertNotSame([], $s->validate('events-section', ['e' => ['type' => 'hover']]));
		foreach ($this->c->get(Providers::class)->all() as $a) {
			self::assertTrue($a->validId($a->idExample()), $a->id());
			self::assertNotNull($a->describe()['public_id']['pattern']);
		}
	}

	public function testInheritanceTwoCountersAndOrder(): void
	{
		$b = $this->built(self::doc(['integrations' => ['connections' => [self::YM2]]]));
		self::assertSame([self::GA, self::YM1, self::YM2], array_column($b['connections'], 'id'), 'project ones inherited, order by "order", disabled Clarity skipped');
		self::assertSame(['project', 'project', 'landing'], array_column($b['connections'], 'source'));
		self::assertSame(['11111111', '22222222'], array_values(array_column(array_filter($b['connections'], static fn (array $c): bool => $c['provider'] === 'yandex_metrika'), 'public_id')), 'two counters of one provider');
		self::assertSame('idle', $b['connections'][0]['trigger']);
		$off = $this->built(self::doc(['integrations' => ['inherit' => true, 'disabled' => [self::GA, self::YM1]]]));
		self::assertTrue($off['off']);
		self::assertTrue($this->built(self::doc(['integrations' => ['inherit' => false]]))['off'], 'no analytics');
		$dup = $this->built(self::doc(['integrations' => ['connections' => [['id' => 'again', 'provider' => 'yandex_metrika', 'public_id' => '11111111'], ['id' => 'bad', 'provider' => 'ga4', 'public_id' => 'UA-1']]]]));
		self::assertSame(['trl_integrations_duplicate', 'trl_integrations_public_id'], self::codes($dup['issues']));
	}

	public function testOneEventSeveralRecipientsAndChecks(): void
	{
		$doc = self::doc([
			'integrations' => ['connections' => [self::YM2]],
			'events' => [
				'evt_call' => ['type' => 'click', 'targets' => ['nodes' => ['n_btn', 'n_gone'], 'roles' => ['cta_main'], 'types' => ['sticky_bar']], 'params' => ['where' => '{{node.id}}'],
					'recipients' => [['connection' => self::YM1, 'event_name' => 'call'], ['connection' => self::GA, 'event_name' => 'generate_lead', 'params_map' => ['where' => 'placement']], ['connection' => self::CL]]],
				'evt_same' => ['type' => 'click', 'targets' => ['nodes' => ['n_btn', 'n_gone'], 'roles' => ['cta_main'], 'types' => ['sticky_bar']], 'recipients' => [['connection' => self::YM1, 'event_name' => 'call'], ['connection' => self::GA, 'event_name' => 'generate_lead']]],
				'evt_log' => ['type' => 'scroll', 'condition' => ['percent' => 75]],
				'evt_off' => ['type' => 'click', 'status' => 'disabled'],
			],
		], ['n_btn' => ['type' => 'button', 'name' => 'Call button', 'events' => ['evt_log']]]);
		$b = $this->built($doc);
		$call = $b['events'][0];
		self::assertSame('[data-trl-events~="evt_call"],.trl-n-n_btn,.trl-r-cta-main,.trl-c-sticky-bar', $call['sel']);
		self::assertSame([['c' => self::YM1, 'n' => 'call'], ['c' => self::GA, 'n' => 'generate_lead', 'map' => ['where' => 'placement']]], $call['to'], 'one event to two systems with their own names; Clarity is disabled');
		self::assertSame(['mode' => 'once_per_target', 'interval' => 1000], $call['repeat']);
		self::assertSame(['evt_call', 'evt_same', 'evt_log'], array_column($b['events'], 'id'));
		self::assertSame(['n_btn' => 'Call button'], $b['nodes']);
		$codes = self::codes($b['issues']);
		self::assertContains('trl_integrations_target_missing', $codes);
		self::assertContains('trl_integrations_recipient_off', $codes);
		self::assertContains('trl_integrations_duplicate_event', $codes);
		self::assertContains('trl_integrations_no_recipients', $codes);
	}

	public function testScriptsConfigNoscriptAndTestMode(): void
	{
		$doc = self::doc(['integrations' => ['connections' => [['id' => 'gtm', 'provider' => 'gtm', 'public_id' => 'GTM-ABC1234']]]]);
		$ctx = $this->ctx($doc, RenderContext::PUBLIC);
		$this->c->get(IntegrationsConfig::class)->scripts($ctx->state, $ctx);
		$cfg = $ctx->scripts()['events'];
		self::assertSame([self::GA, self::YM1, 'gtm'], array_column($cfg['connections'], 'id'));
		self::assertArrayNotHasKey('test', $cfg);
		self::assertSame(['trigger', 'delay_ms', 'consent'], array_keys(array_intersect_key($cfg['connections'][2], ['trigger' => 1, 'delay_ms' => 1, 'consent' => 1])));
		$slots = $ctx->bodySlots()['start'];
		self::assertStringContainsString('https://www.googletagmanager.com/ns.html?id=GTM-ABC1234', $slots);
		self::assertStringContainsString('https://mc.yandex.ru/watch/11111111', $slots);
		self::assertStringNotContainsString('G-ABC123DEF4', $slots, 'GA4 has no noscript; idle trigger anyway');

		$preview = $this->ctx($doc, RenderContext::PREVIEW);
		$this->c->get(IntegrationsConfig::class)->scripts($preview->state, $preview);
		self::assertTrue($preview->scripts()['events']['test'], 'preview: test mode');
		self::assertSame('', $preview->bodySlots()['start'], 'no noscript hits from a preview');

		$none = $this->ctx(self::doc(['integrations' => ['inherit' => false]]));
		$this->c->get(IntegrationsConfig::class)->scripts($none->state, $none);
		self::assertArrayNotHasKey('events', $none->scripts(), 'no analytics: the events module is not loaded');

		$snapshot = ['document' => $doc, 'resources' => [], 'fixed' => ['integrations' => ['inherited' => [['id' => self::YM1, 'payload' => $this->resources->items[self::YM1]['payload']]]]]];
		$doc['$computed'] = ['fixed' => $snapshot['fixed']];
		$ver = $this->ctx($doc, RenderContext::PUBLIC, $snapshot);
		$this->c->get(IntegrationsConfig::class)->scripts($ver->state, $ver);
		self::assertSame([self::YM1, 'gtm'], array_column($ver->scripts()['events']['connections'], 'id'), 'a version inherits what it fixed');
	}

	public function testSaveChecks(): void
	{
		$this->resources->add('res_00000000000000000000000039', 'collection', [], 'prj_1');
		$v = $this->c->get(IntegrationsValidator::class);
		$errors = $v->document([
			'integrations' => ['disabled' => ['res_00000000000000000000000039'], 'connections' => [
				['id' => 'a', 'provider' => 'nope', 'public_id' => '1'],
				['id' => 'b', 'provider' => 'yandex_metrika', 'public_id' => 'x', 'init' => ['webvisor' => 'yes', 'evil' => 1]],
				['id' => 'b', 'provider' => 'clarity', 'public_id' => 'abcd12345e'],
			]],
			'events' => ['e' => ['type' => 'click', 'recipients' => [['connection' => 'b'], ['connection' => 'zz'], ['connection' => 'res_0000000000000000000000003z']]]],
		], 'prj_1');
		$paths = array_column($errors, 'path');
		self::assertSame(['/integrations/disabled/0', '/integrations/connections/0/provider', '/integrations/connections/1/public_id'], array_slice($paths, 0, 3));
		self::assertContains('/integrations/connections/2/id', $paths);
		self::assertContains('/events/e/recipients/1/connection', $paths);
		self::assertContains('/events/e/recipients/2/connection', $paths);
		self::assertNotContains('/events/e/recipients/0/connection', $paths);
		self::assertGreaterThanOrEqual(2, count(array_filter($paths, static fn (string $p): bool => str_starts_with($p, '/integrations/connections/1/init'))), 'init by the adapter schema');
	}

	public function testOrderSelectorsPageViewsAndModes(): void
	{
		// an own connection with a smaller order wins over the inherited one with the same id / single provider
		$b = $this->built(self::doc(['integrations' => ['inherit' => false, 'connections' => [
			['id' => 'late', 'provider' => 'clarity', 'public_id' => 'aaaa11111b', 'order' => 200],
			['id' => 'early', 'provider' => 'clarity', 'public_id' => 'bbbb22222c', 'order' => 5],
			['id' => 'ga', 'provider' => 'ga4', 'public_id' => 'G-ABC123DEF4'],
		]], 'events' => [
			'pv' => ['type' => 'page_view', 'recipients' => [['connection' => 'ga'], ['connection' => 'ga']]],
			'bad"]' => ['type' => 'click', 'recipients' => [['connection' => 'ga']]],
			'clk' => ['type' => 'click', 'targets' => ['roles' => ['cta"],a'], 'types' => ['sticky_bar']], 'recipients' => [['connection' => 'ga']]],
		]]));
		self::assertSame(['early', 'ga'], array_column($b['connections'], 'id'), 'order decides before one-per-page');
		self::assertSame(['pv', 'clk'], array_column($b['events'], 'id'), 'an id unsafe for a selector is not used');
		self::assertArrayNotHasKey('sel', $b['events'][0], 'page_view has no targets');
		self::assertSame('[data-trl-events~="clk"],.trl-c-sticky-bar', $b['events'][1]['sel'], 'unsafe role dropped');
		$codes = self::codes($b['issues']);
		self::assertContains('trl_integrations_duplicate_pageview', $codes, 'GA4 counts the view itself and gets page_view');
		self::assertContains('trl_integrations_duplicate_event', $codes, 'the same recipient twice');
		self::assertSame([], array_values(array_filter(self::codes($this->built(self::doc(['integrations' => ['inherit' => false, 'connections' => [['id' => 'ga', 'provider' => 'ga4', 'public_id' => 'G-ABC123DEF4', 'init' => ['send_page_view' => false]]]], 'events' => ['pv' => ['type' => 'page_view', 'recipients' => [['connection' => 'ga']]]]]))['issues']), static fn (string $c): bool => $c === 'trl_integrations_duplicate_pageview')), 'automatic hit off — no warning');

		// API render: test mode; events without connections: no script
		$api = $this->ctx(self::doc(['integrations' => ['connections' => [self::YM2]]]), RenderContext::API);
		$this->c->get(IntegrationsConfig::class)->scripts($api->state, $api);
		self::assertTrue($api->scripts()['events']['test']);
		self::assertSame('', $api->bodySlots()['start'], 'noscript only on the public page');
		$none = $this->ctx(self::doc(['integrations' => ['inherit' => false], 'events' => ['e' => ['type' => 'click']]]));
		$this->c->get(IntegrationsConfig::class)->scripts($none->state, $none);
		self::assertArrayNotHasKey('events', $none->scripts());

		// adapter files: the plugin file with ?v= without uploads, a minified hashed copy with them
		self::assertMatchesRegularExpression('#^http://example\.test/wp-content/plugins/ai-agent-wp-landing-builder/assets/js/integrations/yandex-metrika\.js\?v=[0-9a-f]{10}$#', (new YandexMetrika())->script());
		$dir = sys_get_temp_dir() . '/trl-int-' . bin2hex(random_bytes(4));
		mkdir($dir);
		$GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $dir, 'baseurl' => 'http://example.test/uploads'];
		try {
			self::assertMatchesRegularExpression('#^http://example\.test/uploads/trl/js/[0-9a-f]{20}\.js$#', (string) (new MetaPixel())->script());
		} finally {
			array_map('unlink', glob($dir . '/trl/js/*') ?: []);
			@unlink($dir . '/trl/js/.lock');
			@rmdir($dir . '/trl/js');
			@rmdir($dir . '/trl');
			@rmdir($dir);
		}
	}

	public function testPublicVersionCarriesNoscriptOfFixedProjectConnections(): void
	{
		$doc = self::doc(['events' => ['go' => ['type' => 'click', 'recipients' => [['connection' => self::YM1], ['connection' => self::YM2]]]]]);
		$ym2 = ['provider' => 'yandex_metrika', 'public_id' => '22222222', 'scope' => 'project', 'load' => ['trigger' => 'idle']];
		$fixed = ['integrations' => ['inherited' => [['id' => self::YM1, 'payload' => $this->resources->items[self::YM1]['payload']], ['id' => self::YM2, 'payload' => $ym2]]]];
		$snapshot = ['document' => $doc, 'resources' => [], 'fixed' => $fixed];
		$doc['$computed'] = ['fixed' => $fixed];
		$ctx = $this->ctx($doc, RenderContext::PUBLIC, $snapshot);
		$this->c->get(IntegrationsConfig::class)->scripts($ctx->state, $ctx);
		$start = $ctx->bodySlots()['start'];
		self::assertStringContainsString('https://mc.yandex.ru/watch/11111111', $start);
		self::assertStringContainsString('https://mc.yandex.ru/watch/22222222', $start, 'the idle trigger does not matter without scripts');
		self::assertSame(2, substr_count($start, '<noscript>'));
		self::assertArrayNotHasKey('test', $ctx->scripts()['events']);
		$consent = $this->ctx(self::doc(['integrations' => ['inherit' => false, 'connections' => [['id' => 'ym', 'provider' => 'yandex_metrika', 'public_id' => '33333333', 'load' => ['consent' => ['required' => true]]]]]]), RenderContext::PUBLIC);
		$this->c->get(IntegrationsConfig::class)->scripts($consent->state, $consent);
		self::assertSame('', $consent->bodySlots()['start'], 'waiting for consent: no pixel');
	}
}
