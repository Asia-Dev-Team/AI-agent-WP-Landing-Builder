<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Actions\ActionBuilder;
use AsiaDevTeam\LandingBuilder\Actions\ActionsSchemas;
use AsiaDevTeam\LandingBuilder\Actions\Api\ActionsController;
use AsiaDevTeam\LandingBuilder\Actions\BuildContext;
use AsiaDevTeam\LandingBuilder\Actions\PageActions;
use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Actions\Support\ActionsTestCase;

/**
 * Visibility of components by actions: show / hide / toggle (target node, persist), set_var, chains of actions on one
 * click, targets inside linked library components (instance ids), registration of targets for the head script.
 */
#[CoversClass(ActionBuilder::class)]
#[CoversClass(BuildContext::class)]
#[CoversClass(PageActions::class)]
#[CoversClass(ActionTypes::class)]
#[CoversClass(ActionsSchemas::class)]
#[CoversClass(ActionsController::class)]
final class VisibilityActionsTest extends ActionsTestCase
{
	/** Fake of the components toolkit: element ids by its rule, forced ids and client visibility recorded. */
	private object $kit;

	protected function setUp(): void
	{
		parent::setUp();
		$this->kit = new class () {
			/** @var array<string, true> */
			public array $forced = [];

			/** @var list<array> */
			public array $visibility = [];

			public function elementId(array $node, RenderContext $ctx, bool $require = false): ?string
			{
				if (is_string($node['anchor'] ?? null)) {
					return $node['anchor'];
				}
				if ($require) {
					$this->forced[(string) $node['id']] = true;
				}
				return isset($this->forced[(string) $node['id']]) ? 'trl-' . $node['id'] : null;
			}

			public function clientVisibility(RenderContext $ctx, ?string $nodeId = null, ?string $elementId = null, array $entry = []): void
			{
				$this->visibility[] = [$nodeId, $elementId, $entry];
			}
		};
		$this->c->get(PageActions::class)->useKit($this->kit);
	}

	public function testSchemasOfTheNewTypes(): void
	{
		$s = $this->c->get(SchemaRegistry::class);
		self::assertSame([], $s->validate('actions-section', [
			'show' => ['type' => 'show', 'target' => 'promo', 'persist' => true],
			'hide' => ['type' => 'hide', 'target' => 'consent_banner'],
			'toggle' => ['type' => 'toggle', 'target' => 'faq-more'],
			'seen' => ['type' => 'set_var', 'var' => ['name' => 'promo_seen', 'value' => true], 'persist' => true],
			'step' => ['type' => 'set_var', 'var' => ['name' => 'step', 'value' => 2]],
			'shared' => ['ref' => 'res_00000000000000000000000001', 'target' => 'promo'],
			'full_instance_id' => ['type' => 'hide', 'target' => 'n_01jgx7vb2p8d4f6h9k1m3q5s7v__n_01jgx7vc6r8t0w2y4a6c8e0g2j__banner_text'],
			'longest' => ['type' => 'hide', 'target' => 'a' . str_repeat('b', 199)],
		]));
		foreach ([
			'a selector is not a node id' => ['type' => 'hide', 'target' => '#promo'],
			'no code in targets' => ['type' => 'hide', 'target' => 'promo); alert(1'],
			'target length' => ['type' => 'hide', 'target' => 'a' . str_repeat('b', 200)],
			'target starts with a letter' => ['type' => 'hide', 'target' => '__promo'],
			'persist is a boolean' => ['type' => 'show', 'target' => 'promo', 'persist' => 'yes'],
			'variable name by the rule' => ['type' => 'set_var', 'var' => ['name' => '1x', 'value' => 'a']],
			'variable value is a scalar' => ['type' => 'set_var', 'var' => ['name' => 'x', 'value' => ['a' => 1]]],
			'variable value length' => ['type' => 'set_var', 'var' => ['name' => 'x', 'value' => str_repeat('a', 501)]],
			'variable needs a value' => ['type' => 'set_var', 'var' => ['name' => 'x']],
			'no other fields in var' => ['type' => 'set_var', 'var' => ['name' => 'x', 'value' => 1, 'script' => 'x']],
		] as $why => $action) {
			self::assertNotSame([], $s->validate('action', $action), $why);
		}
		$types = $this->c->get(ActionTypes::class);
		foreach (['show', 'hide', 'toggle'] as $t) {
			self::assertSame(['target'], $types->missing(['type' => $t]), $t);
		}
		self::assertSame(['var'], $types->missing(['type' => 'set_var']));
		$described = array_column($types->describe(), null, 'id');
		foreach (ActionTypes::CLIENT_STEPS as $t) {
			self::assertFalse($described[$t]['produces_link'], $t);
			self::assertTrue($described[$t]['builtin'], $t);
		}
		$registry = (new ActionsController($this->c))->registry();
		self::assertSame(ActionTypes::CLIENT_STEPS, $registry['client_steps']);
		self::assertStringContainsString('trl_vis:<project_id>', $registry['client_storage']['visibility']);
		self::assertStringContainsString('trl_var:<project_id>', $registry['client_storage']['variables']);
		self::assertStringContainsString('trl_consent:<project_id>', $registry['client_storage']['consent'], 'consent decisions are kept per project');
		self::assertStringContainsString('only one', $registry['chains']);
		foreach (['trl_actions_chain', 'trl_actions_target_node', 'trl_actions_target_hidden'] as $code) {
			self::assertArrayHasKey($code, Errors::catalog(), $code);
		}
	}

	public function testShowHideToggleAndSetVarBuildClientSteps(): void
	{
		$doc = self::doc(['actions' => [
			'a_show' => ['type' => 'show', 'target' => 'promo', 'persist' => true],
			'a_hide' => ['type' => 'hide', 'target' => 'promo'],
			'a_toggle' => ['type' => 'toggle', 'target' => 'more'],
			'a_var' => ['type' => 'set_var', 'var' => ['name' => 'promo_seen', 'value' => 1], 'persist' => true],
		]], [
			'promo' => ['type' => 'section'],
			'more' => ['type' => 'text', 'anchor' => 'more-text', 'visibility' => ['initial' => 'hidden']],
			'b_show' => ['type' => 'button', 'actions' => ['a_show', 'a_var']],
			'b_hide' => ['type' => 'button', 'actions' => ['a_hide']],
			'b_toggle' => ['type' => 'button', 'actions' => ['a_toggle']],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		self::assertSame([], $pa->attrs([], $doc['tree']['nodes']['b_show'], $ctx), 'no link, no attributes');
		self::assertSame([], $pa->attrs([], $doc['tree']['nodes']['b_hide'], $ctx));
		$toggle = $pa->attrs([], $doc['tree']['nodes']['b_toggle'], $ctx);
		self::assertSame(['aria-controls' => 'more-text', 'aria-expanded' => 'false'], $toggle, 'toggle: aria wiring, the target is hidden in the server HTML');
		$places = $ctx->scripts()['events']['actions'];
		self::assertSame(['op' => 'show', 'node' => 'promo', 'el' => 'trl-promo', 'persist' => true], $places['b_show:a_show']['vis']);
		self::assertSame(['name' => 'promo_seen', 'value' => 1, 'persist' => true], $places['b_show:a_var']['set']);
		self::assertSame(['op' => 'hide', 'node' => 'promo', 'el' => 'trl-promo'], $places['b_hide:a_hide']['vis'], 'no persist — nothing remembered');
		self::assertSame(['op' => 'toggle', 'node' => 'more', 'el' => 'more-text'], $places['b_toggle:a_toggle']['vis']);
		self::assertSame([['promo', 'trl-promo', ['remember' => true]], [null, null, []], [null, null, []], [null, null, []]], $this->kit->visibility, 'persist targets are registered for the head script; the others only need the runtime');
		self::assertSame([], self::codes($ctx->issues()));
	}

	public function testTargetsGetTheirElementIdWhateverTheOrderOfRendering(): void
	{
		$doc = self::doc(['actions' => ['a_hide' => ['type' => 'hide', 'target' => 'banner']]], [
			'banner' => ['type' => 'section'],
			'other' => ['type' => 'text'],
			'btn' => ['type' => 'button', 'actions' => ['a_hide']],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		// the target is rendered before the button that names it
		self::assertSame([], $pa->attrs([], $doc['tree']['nodes']['banner'], $ctx));
		self::assertArrayHasKey('banner', $this->kit->forced, 'the id of the target is printed');
		$pa->attrs([], $doc['tree']['nodes']['other'], $ctx);
		self::assertArrayNotHasKey('other', $this->kit->forced, 'other nodes keep their markup');
		$pa->attrs([], $doc['tree']['nodes']['btn'], $ctx);
		self::assertSame('trl-banner', $ctx->scripts()['events']['actions']['btn:a_hide']['vis']['el']);
	}

	public function testChains(): void
	{
		$this->landing(self::A, 'Transfer');
		$doc = self::doc(['actions' => [
			'grant' => ['type' => 'consent', 'consent' => ['grant' => ['all']]],
			'deny' => ['type' => 'consent', 'consent' => ['deny' => ['analytics']]],
			'hide' => ['type' => 'hide', 'target' => 'banner'],
			'show' => ['type' => 'show', 'target' => 'banner'],
			'var' => ['type' => 'set_var', 'var' => ['name' => 'x', 'value' => 'y']],
			'go' => ['type' => 'internal', 'landing' => self::A],
			'call' => ['type' => 'phone', 'to' => '+66812345678'],
		]], [
			'banner' => ['type' => 'section'],
			'ok' => ['type' => 'button', 'actions' => ['grant', 'hide']],
			'two_consents' => ['type' => 'button', 'actions' => ['grant', 'deny', 'hide']],
			'show_var_go' => ['type' => 'button', 'actions' => ['show', 'var', 'go']],
			'go_first' => ['type' => 'button', 'actions' => ['go', 'hide']],
			'two_links' => ['type' => 'button', 'actions' => ['hide', 'go', 'call']],
			'legacy' => ['type' => 'button', 'actions' => ['go', 'call']],
		]);
		$pa = $this->c->get(PageActions::class);
		$run = function (string $node) use ($pa, $doc): array {
			$ctx = $this->ctx($doc);
			$attrs = $pa->attrs([], $doc['tree']['nodes'][$node], $ctx);
			return [$attrs, $ctx];
		};
		[$attrs, $ctx] = $run('ok');
		self::assertSame('grant:all', $attrs['data-trl-consent'], 'consent attribute kept for the page without the chain runtime');
		self::assertSame([], self::codes($ctx->issues()), 'consent + hide');
		$places = $ctx->scripts()['events']['actions'];
		self::assertSame(['ok:grant', 'ok:hide'], array_keys($places), 'places in the order of node.actions');
		self::assertSame(['grant' => ['all'], 'deny' => []], $places['ok:grant']['consent']);

		[, $ctx] = $run('two_consents');
		self::assertSame([], self::codes($ctx->issues()), 'in a chain both consents run from the config: no duplicate warning');

		[$attrs, $ctx] = $run('show_var_go');
		self::assertSame([], self::codes($ctx->issues()), 'show + set_var + the navigation action last');
		self::assertSame('http://example.test/transfer/', $attrs['href']);

		[, $ctx] = $run('go_first');
		$chain = array_values(array_filter($ctx->issues(), static fn (array $i): bool => $i['code'] === 'trl_actions_chain'));
		self::assertCount(1, $chain);
		self::assertSame(['error', '/tree/nodes/go_first/actions', 'go_first'], [$chain[0]['level'], $chain[0]['path'], $chain[0]['entity_id']]);
		self::assertStringContainsString('must be the last', $chain[0]['message']);

		[, $ctx] = $run('two_links');
		$chain = array_values(array_filter($ctx->issues(), static fn (array $i): bool => $i['code'] === 'trl_actions_chain'));
		self::assertCount(1, $chain);
		self::assertStringContainsString('only one navigation action', $chain[0]['message']);

		[, $ctx] = $run('legacy');
		self::assertNotContains('trl_actions_chain', self::codes($ctx->issues()), 'lists without client steps keep the old rule (first link wins, warning)');
		self::assertContains('trl_actions_duplicate_handler', self::codes($ctx->issues()));
	}

	public function testTargetsInsideLinkedLibraryComponents(): void
	{
		// computed nodes as the resolver expands two instances (c1, c2) of one component {banner (root), btn}
		$origin = static fn (string $instance, string $node): array => ['instance' => $instance, 'resource' => 'res_00000000000000000000000009', 'revision' => 1, 'node' => $node];
		$doc = self::doc(['actions' => [
			'close' => ['type' => 'hide', 'target' => 'banner', 'persist' => true],
			'close_text' => ['type' => 'hide', 'target' => 'text'],
			'close_other' => ['type' => 'hide', 'target' => 'c2__text'],
			'lost' => ['type' => 'hide', 'target' => 'nowhere'],
			'expired' => ['type' => 'hide', 'target' => 'old_promo'],
			'gone' => ['type' => 'show', 'target' => 'hidden_one'],
		], '$computed' => ['removed_nodes' => ['old_promo' => 'old_promo']]], [
			'c1' => ['type' => 'section', 'children' => ['c1__text', 'c1__btn'], '$origin' => $origin('c1', 'banner')],
			'c1__text' => ['type' => 'text', 'parent' => 'c1', '$origin' => $origin('c1', 'text')],
			'c1__btn' => ['type' => 'button', 'parent' => 'c1', 'actions' => ['close', 'close_text', 'close_other'], '$origin' => $origin('c1', 'btn')],
			'c2' => ['type' => 'section', 'children' => ['c2__text', 'c2__btn'], '$origin' => $origin('c2', 'banner')],
			'c2__text' => ['type' => 'text', 'parent' => 'c2', '$origin' => $origin('c2', 'text')],
			'c2__btn' => ['type' => 'button', 'parent' => 'c2', 'actions' => ['close', 'close_text'], '$origin' => $origin('c2', 'btn')],
			'page_btn' => ['type' => 'button', 'actions' => ['lost', 'expired', 'gone']],
			'hidden_one' => ['type' => 'text', 'visibility' => ['hidden' => true]],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		foreach (['c1', 'c1__text', 'c1__btn', 'c2', 'c2__text', 'c2__btn', 'page_btn'] as $id) {
			$pa->attrs([], $doc['tree']['nodes'][$id], $ctx);
		}
		$places = $ctx->scripts()['events']['actions'];
		self::assertSame(['op' => 'hide', 'node' => 'c1', 'el' => 'trl-c1', 'persist' => true], $places['c1__btn:close']['vis'], 'the root of the component is the instance itself');
		self::assertSame('c2', $places['c2__btn:close']['vis']['node'], 'the same action in another instance — its own banner');
		self::assertSame('c1__text', $places['c1__btn:close_text']['vis']['node'], 'a node of the component — "<instance>__<id>"');
		self::assertSame('c2__text', $places['c2__btn:close_text']['vis']['node']);
		self::assertSame('c2__text', $places['c1__btn:close_other']['vis']['node'], 'a node of another instance — by its full id');
		foreach (['c1', 'c2', 'c1__text', 'c2__text'] as $id) {
			self::assertArrayHasKey($id, $this->kit->forced, $id);
		}
		self::assertContains(['c1', 'trl-c1', ['remember' => true]], $this->kit->visibility);
		self::assertContains(['c2', 'trl-c2', ['remember' => true]], $this->kit->visibility);
		$by = [];
		foreach ($ctx->issues() as $i) {
			$by[$i['path']] = [$i['level'], $i['code']];
		}
		self::assertSame(['error', 'trl_actions_target_node'], $by['/actions/lost/target'], 'unknown target — an error of the check');
		self::assertSame(['warning', 'trl_actions_target_hidden'], $by['/actions/expired/target'], 'removed by its validity window');
		self::assertSame(['warning', 'trl_actions_target_hidden'], $by['/actions/gone/target'], 'not rendered (visibility.hidden)');
		self::assertArrayNotHasKey('page_btn:lost', $places);
	}

	public function testTargetsRemovedFromThePageAreWarningsNotErrors(): void
	{
		$origin = static fn (string $instance, string $node): array => ['instance' => $instance, 'resource' => 'res_00000000000000000000000009', 'revision' => 1, 'node' => $node];
		$doc = self::doc(['actions' => [
			'details' => ['type' => 'toggle', 'target' => 'promo_details'],
			'note' => ['type' => 'hide', 'target' => 'note'],
			'other_instance' => ['type' => 'hide', 'target' => 'promo2'],
		], '$computed' => ['removed_nodes' => [
			// a section with a validity window that has not started, with its subtree; a node of instance c1 hidden by a value; a node of instance c9
			'promo' => 'promo', 'promo_box' => 'promo', 'promo_details' => 'promo', 'c1__note' => 'c1__note', 'c9__promo2' => 'c9__promo2',
		]]], [
			'hero_btn' => ['type' => 'button', 'actions' => ['details']],
			'note' => ['type' => 'text'],
			'c1' => ['type' => 'section', 'children' => ['c1__btn'], '$origin' => $origin('c1', 'box')],
			'c1__btn' => ['type' => 'button', 'parent' => 'c1', 'actions' => ['note'], '$origin' => $origin('c1', 'btn')],
			'c2' => ['type' => 'section', 'children' => ['c2__btn'], '$origin' => $origin('c2', 'box')],
			'c2__btn' => ['type' => 'button', 'parent' => 'c2', 'actions' => ['other_instance'], '$origin' => $origin('c2', 'btn')],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		foreach (['note', 'hero_btn', 'c1__btn', 'c2__btn'] as $id) {
			$pa->attrs([], $doc['tree']['nodes'][$id], $ctx);
		}
		$by = [];
		foreach ($ctx->issues() as $i) {
			$by[$i['path'] . ' ' . $i['entity_id']] = [$i['level'], $i['code'], $i['message']];
		}
		self::assertSame(['warning', 'trl_actions_target_hidden'], array_slice($by['/actions/details/target hero_btn'], 0, 2), 'a descendant of a node hidden by its window — a warning, publication is not blocked');
		self::assertStringContainsString('with node promo', $by['/actions/details/target hero_btn'][2]);
		self::assertSame(['warning', 'trl_actions_target_hidden'], array_slice($by['/actions/note/target c1__btn'], 0, 2), 'the node of the component hidden in this instance: not the landing node "note"');
		self::assertArrayNotHasKey('note', $this->kit->forced, 'the landing node with the same id is left alone');
		self::assertSame(['error', 'trl_actions_target_node'], array_slice($by['/actions/other_instance/target c2__btn'], 0, 2), 'a hidden node of another instance with a similar id does not turn the error into a warning');
		self::assertArrayNotHasKey('events', $ctx->scripts(), 'no client steps');
	}

	public function testAChainStaysAChainWhenItsStepIsNotBuilt(): void
	{
		$doc = self::doc(['actions' => [
			'grant_a' => ['type' => 'consent', 'consent' => ['grant' => ['analytics']]],
			'grant_m' => ['type' => 'consent', 'consent' => ['grant' => ['marketing']]],
			'hide' => ['type' => 'hide', 'target' => 'banner'],
		], '$computed' => ['removed_nodes' => ['banner' => 'banner']]], [
			'btn' => ['type' => 'button', 'actions' => ['grant_a', 'grant_m', 'hide']],
			'legacy' => ['type' => 'button', 'actions' => ['grant_a', 'grant_m']],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		$pa->attrs([], $doc['tree']['nodes']['btn'], $ctx);
		$places = $ctx->scripts()['events']['actions'];
		self::assertTrue($places['btn:grant_a']['chain'] ?? false, 'the client runs both consents from the config');
		self::assertTrue($places['btn:grant_m']['chain'] ?? false);
		self::assertArrayNotHasKey('btn:hide', $places, 'the step itself is not built');
		self::assertSame(['trl_actions_target_hidden'], self::codes($ctx->issues()), 'no duplicate warning about data-trl-consent');

		$ctx = $this->ctx($doc);
		$pa->attrs([], $doc['tree']['nodes']['legacy'], $ctx);
		self::assertArrayNotHasKey('chain', $ctx->scripts()['events']['actions']['legacy:grant_a'], 'lists without client steps — as before');
		self::assertContains('trl_actions_duplicate_handler', self::codes($ctx->issues()));
	}

	public function testToggleFollowsTheServerStateOfTheTarget(): void
	{
		$doc = self::doc(['actions' => [
			't1' => ['type' => 'toggle', 'target' => 'open_one'],
			't2' => ['type' => 'toggle', 'target' => 'agent_hidden'],
			't3' => ['type' => 'toggle', 'target' => 'forced_visible'],
		]], [
			'open_one' => ['type' => 'text', 'visibility' => ['when' => [['var' => 'x', 'op' => 'exists']]]],
			'agent_hidden' => ['type' => 'text', 'attrs' => ['hidden' => 'until-found']],
			'forced_visible' => ['type' => 'text', 'attrs' => ['hidden' => true], 'visibility' => ['initial' => 'visible']],
			'b1' => ['type' => 'button', 'actions' => ['t1']],
			'b2' => ['type' => 'button', 'actions' => ['t2']],
			'b3' => ['type' => 'button', 'actions' => ['t3']],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		self::assertSame('true', $pa->attrs([], $doc['tree']['nodes']['b1'], $ctx)['aria-expanded']);
		self::assertSame('false', $pa->attrs([], $doc['tree']['nodes']['b2'], $ctx)['aria-expanded']);
		self::assertSame('true', $pa->attrs([], $doc['tree']['nodes']['b3'], $ctx)['aria-expanded'], 'visibility.initial wins over attrs.hidden');
	}

	public function testDocumentsWithoutTheNewTypesAreUntouched(): void
	{
		$this->landing(self::A, 'Transfer');
		$doc = self::doc(['actions' => ['go' => ['type' => 'internal', 'landing' => self::A]]], [
			'text' => ['type' => 'text'],
			'btn' => ['type' => 'button', 'actions' => ['go']],
		]);
		$ctx = $this->ctx($doc);
		$pa = $this->c->get(PageActions::class);
		self::assertSame([], $pa->attrs([], $doc['tree']['nodes']['text'], $ctx));
		self::assertSame(['href' => 'http://example.test/transfer/'], $pa->attrs([], $doc['tree']['nodes']['btn'], $ctx));
		self::assertSame([], $this->kit->forced);
		self::assertSame([], $this->kit->visibility);
	}
}
