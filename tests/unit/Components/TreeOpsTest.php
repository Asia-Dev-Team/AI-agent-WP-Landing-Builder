<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Components\Ops\Params;
use AsiaDevTeam\LandingBuilder\Components\Ops\TreeOps;
use AsiaDevTeam\LandingBuilder\Components\Tree\IdFactory;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

#[CoversClass(TreeOps::class)]
#[CoversClass(IdFactory::class)]
#[CoversClass(Params::class)]
final class TreeOpsTest extends ComponentsTestCase
{
	private function base(): array
	{
		return $this->doc([
			['id' => 'main', 'type' => 'section', 'tag' => 'main', 'children' => ['hero', 'about', 'm']],
			['id' => 'hero', 'type' => 'section', 'parent' => 'main', 'anchor' => 'top', 'children' => ['h1', 'btn'], 'style' => ['base' => ['color' => 'red']]],
			['id' => 'h1', 'type' => 'heading', 'parent' => 'hero', 'props' => ['level' => 1], 'content' => ['text' => 'T']],
			['id' => 'btn', 'type' => 'button', 'parent' => 'hero', 'content' => ['text' => 'B'], 'props' => ['opens' => 'm'], 'attrs' => ['aria-describedby' => 'top']],
			['id' => 'about', 'type' => 'section', 'parent' => 'main', 'order' => 1],
			['id' => 'm', 'type' => 'modal', 'parent' => 'main'],
		], ['main']);
	}

	private function assertValid(array $doc): void
	{
		self::assertSame([], self::codes($this->validator()->validate($doc['tree'], $doc)));
	}

	/** @return list<string> */
	private static function childrenOf(array $doc, string $id): array
	{
		return $doc['tree']['nodes'][$id]['children'] ?? [];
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

	public function testCreateNestedSubtreeWithDerivedIds(): void
	{
		$doc = $this->base();
		$r = $this->ops()->create($doc, ['parent' => 'main', 'index' => 1, 'node' => ['type' => 'section', 'name' => 'Блок', 'children' => [
			['type' => 'heading', 'props' => ['level' => 2], 'content' => ['text' => 'A']],
			['type' => 'text', 'content' => ['text' => 'B']],
			['type' => 'text', 'content' => ['text' => 'C']],
		]]]);
		self::assertSame('section', $r['id']);
		self::assertSame(['section', 'section-heading', 'section-text', 'section-text-2'], $r['created']);
		self::assertSame(['hero', 'section', 'about', 'm'], self::childrenOf($r['doc'], 'main'));
		self::assertSame(2, $r['doc']['tree']['nodes']['about']['order'], 'order mirrors are kept in sync');
		self::assertSame('section', $r['doc']['tree']['nodes']['section-text-2']['parent']);
		$this->assertValid($r['doc']);
		foreach (['hero', 'h1', 'btn'] as $id) {
			self::assertSame($doc['tree']['nodes'][$id], $r['doc']['tree']['nodes'][$id], "unrelated node {$id} unchanged");
		}
	}

	public function testCreateErrors(): void
	{
		$doc = $this->base();
		$e = $this->err(fn () => $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'text', 'id' => 'hero']]));
		self::assertSame('trl_components_id_conflict', $e->errors[0]['code']);
		self::assertSame('/node/id', $e->errors[0]['path']);
		$e = $this->err(fn () => $this->ops()->create($doc, ['parent' => 'nope', 'node' => ['type' => 'text']]));
		self::assertSame('/parent', $e->errors[0]['path']);
		$e = $this->err(fn () => $this->ops()->create($doc, ['parent' => 'h1', 'node' => ['type' => 'zzz', 'bogus' => 1]]));
		self::assertSame(['trl_components_unknown_type@/node/type'], self::codes($e->errors));
		$e = $this->err(fn () => $this->ops()->create($doc, ['node' => ['type' => 'faq', 'params' => ['items' => []]]]));
		self::assertSame('/node/params/items', $e->errors[0]['path']);
		$e = $this->err(fn () => $this->ops()->create($doc, ['parent' => 'main', 'node' => ['type' => 'text', 'params' => []]]));
		self::assertSame('/node/params', $e->errors[0]['path']);
	}

	public function testCompositeExpansionKeepsTypeAndRoles(): void
	{
		$r = $this->ops()->create($this->base(), ['parent' => 'main', 'node' => ['type' => 'faq', 'id' => 'faq', 'params' => ['title' => 'FAQ', 'items' => [['question' => 'Q', 'answer' => 'A']]]]]);
		$n = $r['doc']['tree']['nodes'];
		self::assertSame('faq', $n['faq']['type']);
		self::assertSame(['faq-title', 'faq-item'], $n['faq']['children']);
		self::assertSame(['item', 'summary', 'question', 'answer'], [$n['faq-item']['role'], $n['faq-item-summary']['role'], $n['faq-item-summary-question']['role'], $n['faq-item-answer']['role']]);
		self::assertSame('details', $n['faq-item']['tag']);
		$this->assertValid($r['doc']);
	}

	public function testNestedCompositeInsideComposite(): void
	{
		$r = $this->ops()->create($this->base(), ['parent' => 'root', 'index' => 0, 'node' => ['type' => 'header', 'id' => 'hd', 'params' => ['logo' => ['text' => 'TR'], 'menu' => [['text' => 'A', 'href' => '#a']], 'cta' => ['text' => 'Go', 'href' => '#go']]]]);
		$n = $r['doc']['tree']['nodes'];
		self::assertSame('nav', $n['hd-inner-nav']['type']);
		self::assertSame('nav', $n['hd-inner-nav']['role']);
		self::assertSame('toggle', $n['hd-inner-nav-toggle']['role']);
		$this->assertValid($r['doc']);
	}

	public function testReplace(): void
	{
		$doc = $this->base();
		$r = $this->ops()->replace($doc, 'hero', ['type' => 'section', 'tag' => 'header', 'children' => ['btn', 'h1']]);
		self::assertSame(['btn', 'h1'], self::childrenOf($r['doc'], 'hero'));
		self::assertSame('header', $r['doc']['tree']['nodes']['hero']['tag']);
		self::assertArrayNotHasKey('style', $r['doc']['tree']['nodes']['hero'], 'full replacement drops unsent fields');
		self::assertArrayNotHasKey('anchor', $r['doc']['tree']['nodes']['hero']);
		self::assertSame('main', $r['doc']['tree']['nodes']['hero']['parent']);
		$r = $this->ops()->replace($doc, 'hero', ['type' => 'section']);
		self::assertSame(['h1', 'btn'], self::childrenOf($r['doc'], 'hero'), 'children kept when absent');
		$r = $this->ops()->replace($doc, 'hero', ['type' => 'section', 'children' => [['type' => 'text', 'content' => ['text' => 'new']]]]);
		self::assertSame(['hero-text'], self::childrenOf($r['doc'], 'hero'));
		self::assertSame(['h1', 'btn'], $r['deleted']);
		self::assertArrayNotHasKey('h1', $r['doc']['tree']['nodes']);
		$e = $this->err(fn () => $this->ops()->replace($doc, 'hero', ['type' => 'section', 'children' => ['h1']]));
		self::assertSame('children_mismatch', $e->errors[0]['reason']);
		$e = $this->err(fn () => $this->ops()->replace($doc, 'hero', ['id' => 'other', 'type' => 'section']));
		self::assertSame('immutable', $e->errors[0]['reason']);
	}

	public function testPatch(): void
	{
		$doc = $this->base();
		$r = $this->ops()->patch($doc, 'h1', [['op' => 'replace', 'path' => '/content/text', 'value' => 'New']], true);
		self::assertSame('New', $r['doc']['tree']['nodes']['h1']['content']['text']);
		$r = $this->ops()->patch($doc, 'hero', ['style' => null, 'name' => 'Hero'], false);
		self::assertArrayNotHasKey('style', $r['doc']['tree']['nodes']['hero']);
		self::assertSame('Hero', $r['doc']['tree']['nodes']['hero']['name']);
		$r = $this->ops()->patch($doc, 'hero', [['op' => 'move', 'from' => '/children/1', 'path' => '/children/0']], true);
		self::assertSame(['btn', 'h1'], self::childrenOf($r['doc'], 'hero'));
		self::assertSame('use_move', $this->err(fn () => $this->ops()->patch($doc, 'h1', ['parent' => 'main'], false))->errors[0]['reason']);
		self::assertSame('children_mismatch', $this->err(fn () => $this->ops()->patch($doc, 'hero', [['op' => 'remove', 'path' => '/children/0']], true))->errors[0]['reason']);
		self::assertSame('trl_patch_failed', $this->err(fn () => $this->ops()->patch($doc, 'h1', [['op' => 'test', 'path' => '/content/text', 'value' => 'X']], true))->errorCode);
		self::assertSame('trl_components_node_not_found', $this->err(fn () => $this->ops()->patch($doc, 'ghost', [], false))->errorCode);
	}

	public function testMove(): void
	{
		$doc = $this->base();
		$r = $this->ops()->move($doc, 'btn', 'about', null);
		self::assertSame(['h1'], self::childrenOf($r['doc'], 'hero'));
		self::assertSame(['btn'], self::childrenOf($r['doc'], 'about'));
		self::assertSame('about', $r['doc']['tree']['nodes']['btn']['parent']);
		$r = $this->ops()->move($doc, 'about', null, 0);
		self::assertSame(['about', 'hero', 'm'], self::childrenOf($r['doc'], 'main'));
		self::assertSame(0, $r['doc']['tree']['nodes']['about']['order']);
		self::assertSame('cycle', $this->err(fn () => $this->ops()->move($doc, 'hero', 'h1', null))->errors[0]['reason'] ?? null);
		self::assertSame('root_locked', $this->err(fn () => $this->ops()->move($doc, 'root', 'main', null))->errors[0]['reason']);
	}

	public function testDuplicateRemapsIdsAnchorsAndReferences(): void
	{
		$doc = $this->base();
		$doc['tree']['nodes']['m']['parent'] = 'hero';
		$doc['tree']['nodes']['hero']['children'][] = 'm';
		$doc['tree']['nodes']['main']['children'] = ['hero', 'about'];
		$r = $this->ops()->duplicate($doc, 'hero');
		self::assertSame('hero-2', $r['id']);
		self::assertSame(['hero', 'hero-2', 'about'], self::childrenOf($r['doc'], 'main'));
		$n = $r['doc']['tree']['nodes'];
		self::assertSame(['h1-2', 'btn-2', 'm-2'], $n['hero-2']['children']);
		self::assertSame('top-2', $n['hero-2']['anchor']);
		self::assertSame('m-2', $n['btn-2']['props']['opens']);
		self::assertSame('top-2', $n['btn-2']['attrs']['aria-describedby']);
		self::assertSame(['hero' => 'hero-2', 'h1' => 'h1-2', 'btn' => 'btn-2', 'm' => 'm-2'], $r['id_map']);
		$this->assertValid($r['doc']);
	}

	public function testDeleteGroupUngroup(): void
	{
		$doc = $this->base();
		$r = $this->ops()->delete($doc, 'hero');
		self::assertSame(['hero', 'h1', 'btn'], $r['deleted']);
		self::assertSame(['about', 'm'], self::childrenOf($r['doc'], 'main'));
		self::assertSame(0, $r['doc']['tree']['nodes']['about']['order']);
		self::assertSame('root_locked', $this->err(fn () => $this->ops()->delete($doc, 'root'))->errors[0]['reason']);

		$r = $this->ops()->group($doc, ['about', 'hero'], ['type' => 'container', 'name' => 'Обёртка']);
		self::assertSame('container', $r['id']);
		self::assertSame(['container', 'm'], self::childrenOf($r['doc'], 'main'));
		self::assertSame(['hero', 'about'], self::childrenOf($r['doc'], 'container'), 'document order kept');
		self::assertSame('container', $r['doc']['tree']['nodes']['container']['type']);
		$this->assertValid($r['doc']);
		self::assertSame('not_siblings', $this->err(fn () => $this->ops()->group($doc, ['hero', 'h1'], null))->errors[0]['reason']);
		self::assertSame('not_container', $this->err(fn () => $this->ops()->group($doc, ['hero'], ['type' => 'image']))->errors[0]['reason']);

		$u = $this->ops()->ungroup($r['doc'], 'container');
		self::assertSame(['hero', 'about', 'm'], self::childrenOf($u['doc'], 'main'));
		self::assertArrayNotHasKey('container', $u['doc']['tree']['nodes']);
		$this->assertValid($u['doc']);

	}

	public function testCopyIntoAnotherDocument(): void
	{
		$src = $this->base();
		$src['tree']['nodes']['btn']['actions'] = ['act_wa', 'act_x'];
		$src['actions'] = ['act_wa' => ['type' => 'url']];
		$target = $this->doc([['id' => 'hero', 'type' => 'section', 'anchor' => 'top']], ['hero']);
		$target['actions'] = [];
		$r = $this->ops()->copyInto($src, 'hero', $target, 'root', 0, true);
		self::assertSame('hero-2', $r['id']);
		self::assertSame(['hero-2', 'hero'], self::childrenOf($r['doc'], 'root'));
		self::assertSame('top-2', $r['doc']['tree']['nodes']['hero-2']['anchor']);
		self::assertSame(['act_wa' => ['type' => 'url']], $r['doc']['actions']);
		self::assertSame(['trl_components_missing_reference@/actions/act_x'], self::codes($r['warnings']));
	}

	/** show / hide / toggle actions of copied nodes that target a copied node: re-pointed when copied now, else a warning. */
	public function testVisibilityTargetsOfCopiedNodes(): void
	{
		$src = $this->base();
		$src['tree']['nodes']['btn']['actions'] = ['more', 'go_away', 'shared'];
		$src['actions'] = [
			'more' => ['type' => 'toggle', 'target' => 'h1'],
			'go_away' => ['type' => 'hide', 'target' => 'about'],
			'shared' => ['ref' => 'res_01aaaaaaaaaaaaaaaaaaaaaaaa'],
		];
		// same landing: the actions stay shared with the original
		$r = $this->ops()->duplicate($src, 'hero');
		self::assertSame('h1', $r['doc']['actions']['more']['target'], 'a shared action is not changed');
		self::assertSame(['trl_components_action_target_shared@/actions/more/target'], self::codes($r['warnings']), 'the target outside the copy and the shared resource are fine');
		self::assertStringContainsString('copied as "h1-2"', $r['warnings'][0]['message']);

		// another landing, actions copied now (copy_refs): re-pointed to the copy (h1 is taken there → h1-2)
		$target = $this->doc([['id' => 'h1', 'type' => 'heading', 'props' => ['level' => 1], 'content' => ['text' => 'X']], ['id' => 'about', 'type' => 'section']], ['h1', 'about']);
		$target['actions'] = [];
		$r = $this->ops()->copyInto($src, 'hero', $target, 'root', 0, true);
		self::assertSame('h1-2', $r['doc']['tree']['nodes']['hero']['children'][0]);
		self::assertSame(['type' => 'toggle', 'target' => 'h1-2'], $r['doc']['actions']['more'], 'the copied action follows the copied node');
		self::assertSame('about', $r['doc']['actions']['go_away']['target'], 'targets outside the copied subtree are kept');
		self::assertSame([], self::codes($r['warnings']));

		// another landing that already has the action: it is not changed — a warning
		$target['actions'] = ['more' => ['type' => 'toggle', 'target' => 'h1'], 'go_away' => ['type' => 'hide', 'target' => 'about'], 'shared' => ['ref' => 'res_01aaaaaaaaaaaaaaaaaaaaaaaa']];
		$r = $this->ops()->copyInto($src, 'hero', $target, 'root', 0, true);
		self::assertSame('h1', $r['doc']['actions']['more']['target']);
		self::assertSame(['trl_components_action_target_shared@/actions/more/target'], self::codes($r['warnings']));
	}

	public function testLibraryPayloadCopyAndLinked(): void
	{
		$doc = $this->base();
		$doc['tree']['nodes']['h1']['content']['text'] = '{{param.title}} — {{var.price}}';
		$payload = $this->ops()->payload($doc, ['hero'], ['title' => 'Hero block', 'params' => ['title' => ['type' => 'string', 'required' => true]]], self::LANDING);
		self::assertSame('hero', $payload['root']);
		self::assertArrayNotHasKey('parent', $payload['nodes']['hero']);
		self::assertSame(['hero', 'h1', 'btn'], array_keys($payload['nodes']));
		self::assertSame('Hero block', $payload['title']);

		$group = $this->ops()->payload($doc, ['about', 'hero'], [], self::LANDING);
		self::assertSame('group', $group['root']);
		self::assertSame(['hero', 'about'], $group['nodes']['group']['children']);

		$resource = ['id' => 'res_01aaaaaaaaaaaaaaaaaaaaaaaa', 'payload' => $payload];
		$e = $this->err(fn () => $this->ops()->insertCopy($doc, $resource, ['parent' => 'main']));
		self::assertSame('param_missing', $e->errors[0]['reason']);
		$r = $this->ops()->insertCopy($doc, $resource, ['parent' => 'main', 'params' => ['title' => 'Пример', 'extra' => 1]]);
		self::assertSame('hero-2', $r['id']);
		self::assertSame('Пример — {{var.price}}', $r['doc']['tree']['nodes']['h1-2']['content']['text']);
		self::assertSame(['ref' => 'res_01aaaaaaaaaaaaaaaaaaaaaaaa', 'mode' => 'copy'], $r['doc']['tree']['nodes']['hero-2']['library']);
		self::assertSame(['trl_components_unknown_param@/params/extra'], self::codes($r['warnings']));
		$this->assertValid($r['doc']);

		$l = $this->ops()->insertLinked($doc, $resource, ['parent' => 'main', 'id' => 'promo', 'params' => ['title' => 'X'], 'pin_revision' => 2]);
		self::assertSame(['id' => 'promo', 'type' => 'section', 'parent' => 'main', 'library' => ['ref' => 'res_01aaaaaaaaaaaaaaaaaaaaaaaa', 'mode' => 'linked', 'params' => ['title' => 'X']]], $l['doc']['tree']['nodes']['promo']);
		self::assertSame(['revision' => 2], $l['doc']['uses']['resources']['res_01aaaaaaaaaaaaaaaaaaaaaaaa']);
		$this->assertValid($l['doc']);

		$w = $this->ops()->replaceWithInstance($doc, ['hero'], $resource);
		self::assertSame('hero', $w['id']);
		self::assertSame('linked', $w['doc']['tree']['nodes']['hero']['library']['mode']);
		self::assertSame(['h1', 'btn'], $w['deleted']);
		self::assertSame(['hero', 'about', 'm'], self::childrenOf($w['doc'], 'main'));
	}

	public function testParamsSubstitution(): void
	{
		$v = Params::values(['a' => ['default' => 1], 'b' => ['required' => true], 'c' => []], ['c' => ['x' => 'y'], 'z' => 1]);
		self::assertSame(['a' => 1, 'c' => ['x' => 'y']], $v['values']);
		self::assertSame(['b'], $v['missing']);
		self::assertSame(['z'], $v['unknown']);
		$out = Params::apply(['t' => '{{ param.c.x }}/{{param.a}}/\{{param.a}}/{{var.v}}', 'n' => ['$param' => 'a'], 'l' => [['$param' => 'c']]], $v['values']);
		self::assertSame(['t' => 'y/1/\{{param.a}}/{{var.v}}', 'n' => 1, 'l' => [['x' => 'y']]], $out);
	}

	public function testIdFactory(): void
	{
		$f = new IdFactory(['hero', 'hero-2']);
		self::assertSame('hero-3', $f->make('hero'));
		self::assertSame('n-1abc', $f->make('1abc'));
		self::assertSame('faq-item-question', $f->make('faq-item-question'));
		self::assertMatchesRegularExpression('/^n_[0-9a-z]{26}$/', $f->make(str_repeat('a', 70)));
		self::assertMatchesRegularExpression('/^n_[0-9a-z]{26}$/', $f->make('n_01aaaaaaaaaaaaaaaaaaaaaaaa'));
		self::assertFalse($f->claim('hero'));
		self::assertFalse($f->claim('Bad'));
	}

	public function testListAndPresent(): void
	{
		$doc = $this->base();
		self::assertSame(['h1'], array_column($this->ops()->list($doc, ['type' => 'heading']), 'id'));
		self::assertSame(['h1', 'btn'], array_column($this->ops()->list($doc, ['ancestor' => 'hero']), 'id'));
		self::assertSame(['btn'], array_column($this->ops()->list($doc, ['search' => 'btn']), 'id'));
		$p = $this->ops()->present($doc, 'btn', true);
		self::assertSame(['hero', 1, 3, ['root', 'main', 'hero']], [$p['parent'], $p['order'], $p['depth'], $p['path']]);
		self::assertSame([], $p['subtree']);
	}
}
