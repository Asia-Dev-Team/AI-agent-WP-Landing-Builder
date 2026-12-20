<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\DependencyScanner;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\LibraryExpander;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Linked library components: params, overrides, stable ids, nesting, pinned revisions. */
#[CoversClass(LibraryExpander::class)]
#[CoversClass(DependencyScanner::class)]
final class LibraryTest extends ResolveTestCase
{
	private string $card;

	protected function setUp(): void
	{
		parent::setUp();
		$this->card = self::rid(10);
		$v1 = $this->cardPayload('Заказать');
		$v2 = $this->cardPayload('Забронировать');
		$this->rows->seed($this->card, self::PRJ, 'component', $v2, 'card', 2, [1 => $v1]);
	}

	private function cardPayload(string $cta): array
	{
		return [
			'root' => 'card',
			'params' => ['title' => ['type' => 'string', 'required' => true], 'price' => ['type' => 'number', 'default' => 1000], 'img' => ['type' => 'image']],
			'nodes' => [
				'card' => ['id' => 'card', 'type' => 'group', 'children' => ['title', 'btn'], 'style' => ['base' => ['padding' => '16px']]],
				'title' => ['id' => 'title', 'type' => 'heading', 'parent' => 'card', 'children' => [], 'content' => ['text' => '{{param.title}} — {{param.price}} € ({{var.city}})', 'raw' => '\{{param.title}}']],
				'btn' => ['id' => 'btn', 'type' => 'button', 'parent' => 'card', 'children' => [], 'content' => ['label' => $cta, 'price' => ['$param' => 'price'], 'image' => ['$param' => 'img']]],
			],
		];
	}

	private function landing(array $library, array $instance = []): array
	{
		return self::doc(['variables' => ['city' => ['type' => 'string', 'value' => 'Пример']]], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['offer']],
			'offer' => array_replace(['id' => 'offer', 'type' => 'group', 'parent' => 'root', 'order' => 0, 'children' => [], 'library' => ['ref' => $this->card, 'mode' => 'linked'] + $library], $instance),
		]);
	}

	public function testExpansionWithParamsAndStableIds(): void
	{
		$s = $this->resolve($this->landing(['params' => ['title' => 'Велопрокат', 'img' => ['attachment' => 31]]]));
		$n = $s->doc['tree']['nodes'];
		self::assertSame(['offer__title', 'offer__btn'], $n['offer']['children']);
		self::assertSame('group', $n['offer']['type']);
		self::assertSame('root', $n['offer']['parent']);
		self::assertSame('16px', $n['offer']['style']['base']['padding']);
		self::assertSame('offer', $n['offer__title']['parent']);
		self::assertSame('Велопрокат — 1000 € (Пример)', $n['offer__title']['content']['text'], 'params, then variables of the landing');
		self::assertSame('{{param.title}}', $n['offer__title']['content']['raw'], 'escaped literal');
		self::assertSame(1000, $n['offer__btn']['content']['price'], 'typed param keeps the number');
		self::assertSame(['attachment' => 31], $n['offer__btn']['content']['image']);
		self::assertSame('Забронировать', $n['offer__btn']['content']['label'], 'latest revision');
		self::assertSame(['instance' => 'offer', 'resource' => $this->card, 'revision' => 2, 'node' => 'btn'], $n['offer__btn']['$origin']);
		self::assertSame([], self::codes($s, 'error'));

		$res = array_values(array_filter($s->dependencies, fn (array $d): bool => $d['id'] === $this->card));
		self::assertSame(['resource', 2, false], [$res[0]['type'], $res[0]['revision'], $res[0]['pinned']]);
		self::assertSame('/tree/nodes/offer/library/ref', $res[0]['context']);
		$media = array_values(array_filter($s->dependencies, static fn (array $d): bool => $d['type'] === 'media'));
		self::assertSame('31', $media[0]['id']);
	}

	public function testOverridesAndInstanceFields(): void
	{
		$s = $this->resolve($this->landing(
			['params' => ['title' => 'T'], 'overrides' => ['btn' => ['content' => ['label' => 'Позвонить']], 'ghost' => ['x' => 1]]],
			['style' => ['base' => ['margin' => '0 auto']], 'anchor' => 'offer', 'children' => ['stray']],
		));
		$n = $s->doc['tree']['nodes'];
		self::assertSame('Позвонить', $n['offer__btn']['content']['label']);
		self::assertSame(['padding' => '16px', 'margin' => '0 auto'], $n['offer']['style']['base']);
		self::assertSame('offer', $n['offer']['anchor']);
		$w = self::codes($s, 'warning');
		self::assertContains('trl_data_override_unknown', $w);
		self::assertContains('trl_data_library_children', $w);
	}

	public function testPinnedRevision(): void
	{
		$doc = $this->landing(['params' => ['title' => 'T']]);
		$doc['uses']['resources'][$this->card] = ['revision' => 1];
		$s = $this->resolve($doc);
		self::assertSame('Заказать', $s->doc['tree']['nodes']['offer__btn']['content']['label']);
		$dep = array_values(array_filter($s->dependencies, fn (array $d): bool => $d['id'] === $this->card))[0];
		self::assertSame([1, true], [$dep['revision'], $dep['pinned']]);
		self::assertSame([$this->card => 1], $s->doc['$computed']['pins']);
	}

	public function testMissingRequiredParamAndMissingResource(): void
	{
		$s = $this->resolve($this->landing([]));
		$i = self::issue($s, 'trl_data_param_missing');
		self::assertSame('/tree/nodes/offer/library/params/title', $i['path']);

		$doc = $this->landing(['params' => ['title' => 'x']]);
		$doc['tree']['nodes']['offer']['library']['ref'] = self::rid(99);
		$s = $this->resolve($doc);
		self::assertContains('trl_data_library_missing', self::codes($s, 'error'));

		$doc['uses']['resources'][$this->card] = ['revision' => 7];
		$doc['tree']['nodes']['offer']['library']['ref'] = $this->card;
		self::assertContains('trl_data_library_missing', self::codes($this->resolve($doc), 'error'));
	}

	public function testWrongTypeIsAnError(): void
	{
		$vres = self::rid(11);
		$this->rows->seed($vres, self::PRJ, 'variables', ['variables' => []]);
		$doc = $this->landing([]);
		$doc['tree']['nodes']['offer']['library']['ref'] = $vres;
		self::assertContains('trl_data_library_type', self::codes($this->resolve($doc), 'error'));
	}

	public function testNestedComponentsAndCycles(): void
	{
		$outer = self::rid(12);
		$this->rows->seed($outer, self::PRJ, 'component', [
			'root' => 'box',
			'params' => ['name' => ['default' => 'X']],
			'nodes' => [
				'box' => ['id' => 'box', 'type' => 'section', 'children' => ['inner']],
				'inner' => ['id' => 'inner', 'type' => 'group', 'parent' => 'box', 'children' => [], 'library' => ['ref' => $this->card, 'mode' => 'linked', 'params' => ['title' => 'Inner {{param.name}}']]],
			],
		], 'box');
		$doc = self::doc(['variables' => ['city' => ['type' => 'string', 'value' => 'C']]], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['b']],
			'b' => ['id' => 'b', 'type' => 'section', 'parent' => 'root', 'children' => [], 'library' => ['ref' => $outer, 'mode' => 'linked', 'params' => ['name' => 'Y'], 'overrides' => ['inner__btn' => ['content' => ['label' => 'OK']]]]],
		]);
		$s = $this->resolve($doc);
		$n = $s->doc['tree']['nodes'];
		self::assertSame(['b__inner'], $n['b']['children']);
		self::assertSame(['b__inner__title', 'b__inner__btn'], $n['b__inner']['children']);
		self::assertSame('Inner Y — 1000 € (C)', $n['b__inner__title']['content']['text']);
		self::assertSame('OK', $n['b__inner__btn']['content']['label'], 'outer override reaches a nested node by its local id');

		// a component that contains itself
		$self = self::rid(13);
		$this->rows->seed($self, self::PRJ, 'component', ['root' => 'r', 'nodes' => ['r' => ['id' => 'r', 'type' => 'group', 'children' => ['me']], 'me' => ['id' => 'me', 'type' => 'group', 'children' => [], 'library' => ['ref' => $self, 'mode' => 'linked']]]]);
		$doc['tree']['nodes']['b']['library'] = ['ref' => $self, 'mode' => 'linked'];
		self::assertContains('trl_data_library_cycle', self::codes($this->resolve($doc), 'error'));
	}

	public function testExpandedNodesAreLimited(): void
	{
		// 4 levels of 20 linked instances: 20^3 = 8000 nodes > components.max_nodes (5000)
		$ref = null;
		for ($level = 4; $level >= 1; $level--) {
			$id = self::rid(40 + $level);
			$nodes = ['r' => ['id' => 'r', 'type' => 'group', 'children' => []]];
			if ($ref !== null) {
				for ($k = 0; $k < 20; $k++) {
					$nodes['r']['children'][] = "c{$k}";
					$nodes["c{$k}"] = ['id' => "c{$k}", 'type' => 'group', 'parent' => 'r', 'children' => [], 'library' => ['ref' => $ref, 'mode' => 'linked']];
				}
			}
			$this->rows->seed($id, self::PRJ, 'component', ['root' => 'r', 'nodes' => $nodes], 'lvl' . $level);
			$ref = $id;
		}
		$doc = self::doc([], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['b']],
			'b' => ['id' => 'b', 'type' => 'group', 'parent' => 'root', 'children' => [], 'library' => ['ref' => $ref, 'mode' => 'linked']],
		]);
		$s = $this->resolve($doc);
		self::assertContains('trl_data_library_node_limit', self::codes($s, 'error'));
		self::assertLessThanOrEqual(5000, count($s->doc['tree']['nodes']));
	}

	public function testCopyModeIsLeftAsIs(): void
	{
		$doc = $this->landing([]);
		$doc['tree']['nodes']['offer']['library']['mode'] = 'copy';
		$s = $this->resolve($doc);
		self::assertSame([], $s->doc['tree']['nodes']['offer']['children']);
		self::assertArrayNotHasKey('offer__btn', $s->doc['tree']['nodes']);
	}

	public function testScannerFindsFontsLandingsAndResourceIdsInPayloads(): void
	{
		$font = self::rid(20);
		$coll = self::rid(21);
		$this->rows->seed($font, self::PRJ, 'font', ['family' => 'Inter']);
		$this->rows->seed($coll, self::PRJ, 'collection', ['items' => [self::LND2], 'cover' => ['attachment' => 77]]);
		$doc = self::doc(['tokens' => ['font' => $font], 'links' => ['related' => [self::LND2, self::LND], 'collection' => $coll]]);
		$s = $this->resolve($doc);
		$types = [];
		foreach ($s->dependencies as $d) {
			$types[$d['type'] . ':' . $d['id']] ??= $d['context'];
		}
		self::assertSame('/tokens/font', $types['font:' . $font]);
		self::assertSame('/links/related/0', $types['landing:' . self::LND2]);
		self::assertArrayNotHasKey('landing:' . self::LND, $types, 'not the landing itself');
		self::assertArrayHasKey('resource:' . $coll, $types);
		self::assertArrayHasKey('media:77', $types, 'media inside a referenced resource');
	}
}
