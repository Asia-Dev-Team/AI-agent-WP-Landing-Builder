<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Components\Validate\ComponentsValidator;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

#[CoversClass(ComponentsValidator::class)]
final class ValidatorContributorTest extends ComponentsTestCase
{
	private function check(array $doc): array
	{
		$state = new ComputedState($doc);
		$ctx = new RenderContext($state, new RenderOptions(RenderContext::API, self::LANDING), $this->c);
		$out = [];
		foreach ((new ComponentsValidator($this->c))->validate($state, $ctx) as $i) {
			$out[] = $i['level'] . ':' . $i['code'];
		}
		sort($out);
		return $out;
	}

	public function testAccessibilityAndStructureFindings(): void
	{
		$doc = $this->doc([
			['id' => 'a', 'type' => 'section', 'children' => ['h1', 'h1b', 'h4', 'img', 'btn', 'lnk', 'v', 'r']],
			['id' => 'h1', 'type' => 'heading', 'parent' => 'a', 'props' => ['level' => 1], 'content' => ['text' => 'A']],
			['id' => 'h1b', 'type' => 'heading', 'parent' => 'a', 'props' => ['level' => 1], 'content' => ['text' => 'B']],
			['id' => 'h4', 'type' => 'heading', 'parent' => 'a', 'props' => ['level' => 4], 'content' => ['text' => 'C']],
			['id' => 'img', 'type' => 'image', 'parent' => 'a', 'content' => ['media' => ['attachment' => 102]]],
			['id' => 'btn', 'type' => 'button', 'parent' => 'a'],
			['id' => 'lnk', 'type' => 'link', 'parent' => 'a', 'content' => ['href' => '#nowhere'], 'actions' => ['act_x']],
			['id' => 'v', 'type' => 'video', 'parent' => 'a', 'content' => ['url' => 'https://youtu.be/aqz-KE-bpKQ']],
			['id' => 'r', 'type' => 'rich_text', 'parent' => 'a', 'content' => ['html' => '<p>x<font>f</font></p>']],
		], ['a']);
		$doc['actions'] = ['act_y' => []];
		$found = $this->check($doc);
		foreach (['warning:trl_components_multiple_h1', 'info:trl_components_heading_skipped', 'warning:trl_components_missing_alt', 'warning:trl_components_empty_name', 'warning:trl_components_button_without_action', 'warning:trl_components_broken_anchor', 'warning:trl_components_unknown_action', 'warning:trl_components_missing_title', 'warning:trl_components_html_removed', 'warning:trl_components_no_main'] as $want) {
			self::assertContains($want, $found, $want);
		}
		self::assertNotContains('error:trl_components_invalid_tree', $found);
	}

	public function testHeadingPolicyAndCleanPage(): void
	{
		$doc = $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['h']],
			['id' => 'h', 'type' => 'heading', 'parent' => 'main', 'props' => ['level' => 1], 'content' => ['text' => 'T'], 'anchor' => 'top'],
		], ['main']);
		self::assertSame([], $this->check($doc));
		$doc['tree']['nodes']['h']['props']['level'] = 2;
		self::assertSame(['warning:trl_components_missing_h1'], $this->check($doc));
		$doc['settings'] = ['components.heading_checks' => ['missing_h1' => 'error']];
		self::assertSame(['error:trl_components_missing_h1'], $this->check($doc));
	}

	public function testButtonsDrivenByTheirCompositeNeedNoAction(): void
	{
		$doc = $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['h', 'own']],
			['id' => 'h', 'type' => 'heading', 'parent' => 'main', 'props' => ['level' => 1], 'content' => ['text' => 'T']],
			['id' => 'own', 'type' => 'button', 'parent' => 'main', 'content' => ['text' => 'Ничего']],
		], ['main']);
		$ops = $this->ops();
		$r = $ops->create($doc, ['parent' => 'main', 'node' => ['type' => 'tabs', 'id' => 'prices', 'params' => ['label' => 'Тарифы', 'tabs' => [['title' => 'Седан', 'content' => 'A'], ['title' => 'Минивэн', 'content' => 'B']]]]]);
		$r = $ops->create($r['doc'], ['parent' => 'main', 'node' => ['type' => 'slider', 'id' => 'fleet', 'params' => ['label' => 'Автопарк', 'slides' => [['text' => '1'], ['text' => '2']]]]]);
		$r = $ops->create($r['doc'], ['parent' => 'main', 'node' => ['type' => 'modal', 'id' => 'booking', 'params' => ['title' => 'Как заказать', 'text' => 'x']]]);
		$r = $ops->create($r['doc'], ['parent' => 'root', 'index' => 0, 'node' => ['type' => 'nav', 'id' => 'nv', 'params' => ['label' => 'Меню', 'items' => [['text' => 'Цены', 'href' => '#trl-x']], 'collapse_below' => 'lg']]]);
		$state = new ComputedState($r['doc']);
		$issues = (new ComponentsValidator($this->c))->validate($state, new RenderContext($state, new RenderOptions(RenderContext::API, self::LANDING), $this->c));
		$noAction = array_values(array_filter($issues, static fn (array $i): bool => $i['code'] === 'trl_components_button_without_action'));
		// only the agent's own button without href/opens/copy/actions — not tabs, prev/next, close, menu toggle
		self::assertSame(['own'], array_column($noAction, 'entity_id'));
	}

	public function testCompositeHeadingsAreCheckedAtTheirRenderedLevel(): void
	{
		$doc = $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['h']],
			['id' => 'h', 'type' => 'heading', 'parent' => 'main', 'props' => ['level' => 1], 'content' => ['text' => 'T'], 'anchor' => 'top'],
		], ['main']);
		$r = $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'features', 'id' => 'f', 'params' => ['items' => [['title' => 'Встреча 24/7']]]]]);
		self::assertSame([], $this->check($r['doc']), 'features items under the H1 are rendered as H2: no skipped level');
		// an agent's own heading outside composites keeps its level and is still reported
		$r['doc']['tree']['nodes']['main']['children'][] = 'h4';
		$r['doc']['tree']['nodes']['h4'] = ['id' => 'h4', 'type' => 'heading', 'parent' => 'main', 'props' => ['level' => 4], 'content' => ['text' => 'X']];
		self::assertSame(['info:trl_components_heading_skipped'], $this->check($r['doc']));
	}

	public function testIntegrityErrorsOfTheComputedTreeBlock(): void
	{
		$doc = $this->doc([['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['x']], ['id' => 'x', 'type' => 'zzz', 'parent' => 'main']], ['main']);
		self::assertContains('error:trl_components_unknown_type', $this->check($doc));
	}
}
