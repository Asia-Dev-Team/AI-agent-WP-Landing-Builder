<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Actions\ActionsModule;
use AsiaDevTeam\LandingBuilder\Components\Api\ComponentsController;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Render\ComponentsHead;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeSchema;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

/**
 * Client visibility of nodes rendered with the actions module: visibility.initial / when in the HTML, element ids of
 * targets whatever the order of rendering, aria wiring of toggles, the head script and its config (blocking only when
 * nodes are decided before the first paint), documents without the new fields rendered as before.
 */
#[CoversClass(Kit::class)]
#[CoversClass(ComponentsHead::class)]
#[CoversClass(TreeSchema::class)]
final class ClientVisibilityTest extends ComponentsTestCase
{
	protected function registerNeighbours(Container $c): void
	{
		$m = new ActionsModule();
		$m->register($c);
		$m->boot($c);
	}

	public function testNodeSchemaOfVisibility(): void
	{
		$s = $this->c->get(SchemaRegistry::class);
		$node = static fn (array $visibility): array => ['id' => 'promo', 'type' => 'section', 'visibility' => $visibility];
		self::assertSame([], $s->validate('node', $node(['initial' => 'hidden', 'when' => [
			['consent' => 'not_saved'],
			['consent' => 'granted', 'category' => 'marketing'],
			['var' => 'promo_seen', 'op' => 'absent'],
			['var' => 'step', 'op' => 'eq', 'value' => 2],
			['var' => 'lang', 'op' => 'ne', 'value' => 'en'],
		], 'bp' => ['md' => false]])));
		foreach ([
			'unknown initial state' => ['initial' => 'collapsed'],
			'empty list of conditions' => ['when' => []],
			'unknown consent state' => ['when' => [['consent' => 'maybe']]],
			'consent and variable in one condition' => ['when' => [['consent' => 'granted', 'var' => 'x', 'op' => 'exists']]],
			'eq needs a value' => ['when' => [['var' => 'x', 'op' => 'eq']]],
			'variable needs op' => ['when' => [['var' => 'x', 'value' => '1']]],
			'variable name by the rule' => ['when' => [['var' => 'x y', 'op' => 'exists']]],
			'category by the rule' => ['when' => [['consent' => 'granted', 'category' => 'Ads!']]],
			'no selectors or code' => ['when' => [['selector' => '#x']]],
			'value length' => ['when' => [['var' => 'x', 'op' => 'eq', 'value' => str_repeat('a', 501)]]],
		] as $why => $visibility) {
			self::assertNotSame([], $s->validate('node', $node($visibility)), $why);
		}
		$registry = (new ComponentsController($this->c))->registry(new \WP_REST_Request('GET', '/ai-landing/v1/registry/components'));
		self::assertSame(TreeSchema::condition(), $registry['visibility']['condition_schema'], 'GET /registry/components describes the conditions');
		self::assertSame(['hidden', 'bp', 'validity', 'initial', 'when', 'actions', 'condition_schema'], array_keys($registry['visibility']));
		self::assertSame([], $s->validate('component-registry', json_decode((string) json_encode($registry), true)));
	}

	public function testInitialStateConditionsAndActionTargetsInTheHtml(): void
	{
		$doc = $this->doc([
			['id' => 'banner', 'type' => 'section', 'tag' => 'aside', 'children' => ['note'], 'visibility' => ['initial' => 'hidden', 'when' => [['consent' => 'not_saved', 'category' => 'all']]]],
			['id' => 'note', 'type' => 'text', 'parent' => 'banner', 'content' => ['text' => 'Cookies']],
			['id' => 'ok', 'type' => 'button', 'content' => ['text' => 'OK'], 'actions' => ['grant', 'close']],
			['id' => 'more_btn', 'type' => 'button', 'content' => ['text' => 'More'], 'actions' => ['more']],
			['id' => 'details', 'type' => 'text', 'content' => ['text' => 'Details'], 'visibility' => ['initial' => 'hidden']],
			['id' => 'plain', 'type' => 'text', 'content' => ['text' => 'Plain']],
		], null, ['actions' => [
			'grant' => ['type' => 'consent', 'consent' => ['grant' => ['all']]],
			'close' => ['type' => 'hide', 'target' => 'banner', 'persist' => true],
			'more' => ['type' => 'toggle', 'target' => 'details'],
		]]);
		[$html, $ctx] = $this->renderBody($doc);
		self::assertSame([], self::issues($ctx), json_encode($ctx->issues()) ?: '');
		// the banner is rendered before the button that hides it: its id is printed anyway
		self::assertSame(1, preg_match('#<aside id="trl-banner" class="trl-n-banner trl-c-section"[^>]* hidden>#', $html), $html);
		self::assertSame(1, preg_match('#<button [^>]*class="trl-n-ok trl-c-button trl-button"[^>]*data-trl-actions="grant close"[^>]*data-trl-consent="grant:all"#', $html), $html);
		self::assertSame(1, preg_match('#<button [^>]*class="trl-n-more_btn [^"]*"[^>]*aria-controls="trl-details"[^>]*aria-expanded="false"#', $html), 'toggle: aria-controls and aria-expanded: ' . $html);
		self::assertSame(1, preg_match('#<p id="trl-details" class="trl-n-details trl-c-text"[^>]* hidden>#', $html), $html);
		self::assertSame(1, preg_match('#<p class="trl-n-plain trl-c-text">#', $html), 'nodes nobody targets keep their markup');

		$events = $ctx->scripts()['events']['actions'];
		self::assertSame(['op' => 'hide', 'node' => 'banner', 'el' => 'trl-banner', 'persist' => true], $events['ok:close']['vis']);
		self::assertSame(['op' => 'toggle', 'node' => 'details', 'el' => 'trl-details'], $events['more_btn:more']['vis']);

		$tags = $this->tags($ctx);
		$config = json_decode((string) $tags['visibility-config']->content, true);
		self::assertSame(['project' => self::PROJECT, 'nodes' => ['banner' => ['el' => 'trl-banner', 'when' => [['consent' => 'not_saved', 'category' => 'all']], 'remember' => true]]], $config, 'conditions and the remembered state of the persist target');
		$script = $tags['visibility-script']->html();
		self::assertMatchesRegularExpression('#^<script src="/wp-content/plugins/ai-agent-wp-landing-builder/assets/js/visibility\.js\?v=[0-9a-f]{10}"></script>$#', $script, 'blocking: nodes are decided before the first paint; a path from the site root');
		self::assertLessThan($tags['visibility-script']->order, $tags['visibility-config']->order, 'the config comes before the script');
		self::assertStringStartsWith('<script type="application/json" id="trl-visibility">', $tags['visibility-config']->html());
	}

	public function testActionsAloneGetTheDeferredRuntime(): void
	{
		$doc = $this->doc([
			['id' => 'btn', 'type' => 'button', 'content' => ['text' => 'Step 2'], 'actions' => ['step']],
		], null, ['actions' => ['step' => ['type' => 'set_var', 'var' => ['name' => 'step', 'value' => 2]]]]);
		[, $ctx] = $this->renderBody($doc);
		$tags = $this->tags($ctx);
		self::assertSame('{"project":"' . self::PROJECT . '","nodes":{}}', $tags['visibility-config']->content);
		self::assertStringContainsString(' defer></script>', $tags['visibility-script']->html());
		self::assertSame(['name' => 'step', 'value' => 2], $ctx->scripts()['events']['actions']['btn:step']['set']);
	}

	public function testTheScriptIsLinkedByAPathOfTheSiteWhateverHostTheUploadsHave(): void
	{
		$dir = sys_get_temp_dir() . '/trl-vis-' . bin2hex(random_bytes(4));
		mkdir($dir);
		$GLOBALS['trl_test_wp']['uploads'] = ['basedir' => $dir, 'baseurl' => 'https://cdn.example.com/media'];
		try {
			$doc = $this->doc([['id' => 'b', 'type' => 'text', 'content' => ['text' => 'B'], 'visibility' => ['when' => [['var' => 'x', 'op' => 'exists']]]]]);
			[, $ctx] = $this->renderBody($doc, RenderContext::PUBLIC);
			$html = $this->tags($ctx)['visibility-script']->html();
			self::assertMatchesRegularExpression('#^<script src="/media/trl/js/[0-9a-f]{20}\.js"></script>$#', $html, 'the uploads copy on another host (CDN): kept by <head>, linked from the site root');
			self::assertSame([], self::issues($ctx));
		} finally {
			foreach (glob($dir . '/trl/js/{,.}*', GLOB_BRACE) ?: [] as $f) {
				if (is_file($f)) {
					unlink($f);
				}
			}
			rmdir($dir . '/trl/js');
			rmdir($dir . '/trl');
			rmdir($dir);
		}
		$root = new \ReflectionMethod(ComponentsHead::class, 'rootRelative');
		self::assertSame('/wp-content/plugins/ai-agent-wp-landing-builder/assets/js/visibility.js?v=abc', $root->invoke(null, 'http://other.example:8080/wp-content/plugins/ai-agent-wp-landing-builder/assets/js/visibility.js?v=abc'));
		self::assertNull($root->invoke(null, 'https://cdn.example.com'), 'no path — the error trl_components_visibility_script, no script');
		self::assertNull($root->invoke(null, 'https://cdn.example.com/'));
	}

	public function testInitialVisibleOverridesTheOwnHiddenAttribute(): void
	{
		$doc = $this->doc([
			['id' => 'a', 'type' => 'text', 'content' => ['text' => 'A'], 'attrs' => ['hidden' => true], 'visibility' => ['initial' => 'visible']],
			['id' => 'b', 'type' => 'text', 'content' => ['text' => 'B'], 'attrs' => ['hidden' => 'until-found']],
		]);
		[$html] = $this->renderBody($doc);
		self::assertSame(1, preg_match('#<p class="trl-n-a trl-c-text">A</p>#', $html), $html);
		self::assertStringContainsString('hidden="until-found"', $html, 'the own attribute is kept without visibility.initial');
	}

	public function testDocumentsWithoutTheNewFieldsRenderAsBefore(): void
	{
		$doc = $this->doc([
			['id' => 'title', 'type' => 'heading', 'props' => ['level' => 1], 'content' => ['text' => 'T']],
			['id' => 'cta', 'type' => 'button', 'content' => ['text' => 'Copy'], 'props' => ['copy' => 'x']],
		]);
		[$html, $ctx] = $this->renderBody($doc);
		self::assertStringNotContainsString(' id="', $html);
		self::assertArrayNotHasKey('visibility-config', $this->tags($ctx));
		self::assertArrayNotHasKey('visibility-script', $this->tags($ctx));
	}

	/** @return array<string, HeadTag> head tags of the components module by key */
	private function tags(RenderContext $ctx): array
	{
		$out = [];
		foreach ((new ComponentsHead($this->kit()))->head($ctx->state, $ctx) as $t) {
			$out[(string) $t->key] = $t;
		}
		return $out;
	}
}
