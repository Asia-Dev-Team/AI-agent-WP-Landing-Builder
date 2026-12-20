<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Variables;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Resolver;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResolveResult;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Validity windows of variables, values, nodes and the landing; nearest boundary. */
#[CoversClass(Resolver::class)]
#[CoversClass(Variables::class)]
#[CoversClass(ResolveResult::class)]
final class ResolveValidityTest extends ResolveTestCase
{
	private function priceDoc(array $validity): array
	{
		$nodes = [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['card', 'other']],
			'card' => ['id' => 'card', 'type' => 'group', 'children' => ['price']],
			'price' => ['id' => 'price', 'type' => 'text', 'children' => [], 'content' => ['text' => 'от {{var.price}} €']],
			'other' => ['id' => 'other', 'type' => 'text', 'children' => [], 'content' => ['text' => 'ok']],
		];
		return self::doc([
			'variables' => ['price' => ['type' => 'number', 'value' => 3900, 'validity' => $validity + ['tz' => 'Asia/Jakarta']]],
			'jsonld' => ['offers' => ['price' => ['$var' => 'price'], 'name' => 'Bike rental']],
		], $nodes);
	}

	public function testActiveValueAndNextBoundary(): void
	{
		$s = $this->resolve($this->priceDoc(['from' => '2026-12-01', 'to' => '2026-12-31', 'on_expire' => 'hide']));
		self::assertSame('от 3900 €', $s->doc['tree']['nodes']['price']['content']['text']);
		self::assertSame(3900, $s->doc['jsonld']['offers']['price']);
		self::assertSame('2026-12-31T17:00:00Z', ResolveResult::nextBoundary($s));
		$st = array_values(array_filter($s->doc['$computed']['validity'], static fn (array $v): bool => ($v['name'] ?? null) === 'price'))[0];
		self::assertSame(['active', 'value', true], [$st['status'], $st['applied'], $st['used']]);
	}

	public function testExpiredKeepWarns(): void
	{
		$s = $this->resolve($this->priceDoc(['to' => '2026-12-10', 'on_expire' => 'keep']));
		self::assertSame('от 3900 €', $s->doc['tree']['nodes']['price']['content']['text']);
		self::assertContains('trl_data_value_expired', self::codes($s, 'warning'));
		self::assertNull(ResolveResult::nextBoundary($s));
	}

	public function testExpiredFallback(): void
	{
		$s = $this->resolve($this->priceDoc(['to' => '2026-12-10', 'on_expire' => 'fallback', 'fallback' => 4200]));
		self::assertSame('от 4200 €', $s->doc['tree']['nodes']['price']['content']['text']);
		self::assertSame(4200, $s->doc['jsonld']['offers']['price']);

		$s = $this->resolve($this->priceDoc(['to' => '2026-12-10', 'on_expire' => 'fallback']));
		self::assertContains('trl_data_fallback_missing', self::codes($s, 'error'));
	}

	public function testExpiredHideRemovesTheNodeAndTheKey(): void
	{
		$s = $this->resolve($this->priceDoc(['to' => '2026-12-10', 'on_expire' => 'hide']));
		$nodes = $s->doc['tree']['nodes'];
		self::assertArrayNotHasKey('price', $nodes, 'the node holding the hidden value is removed');
		self::assertSame([], $nodes['card']['children']);
		self::assertArrayHasKey('other', $nodes);
		self::assertArrayNotHasKey('price', $s->doc['jsonld']['offers'], 'outside the tree the key is removed');
		self::assertSame('Bike rental', $s->doc['jsonld']['offers']['name']);
		self::assertSame('hidden_value', $s->doc['$computed']['hidden_nodes']['price']['reason']);
		self::assertSame([], self::codes($s, 'error'));
	}

	public function testRemovedNodesListWholeSubtrees(): void
	{
		$doc = self::doc([], [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['promo', 'hero']],
			'promo' => ['id' => 'promo', 'type' => 'section', 'children' => ['promo_box'], 'visibility' => ['validity' => ['from' => '2026-12-25', 'tz' => 'Asia/Jakarta']]],
			'promo_box' => ['id' => 'promo_box', 'type' => 'group', 'children' => ['promo_details']],
			'promo_details' => ['id' => 'promo_details', 'type' => 'text', 'children' => []],
			'hero' => ['id' => 'hero', 'type' => 'text', 'children' => []],
		]);
		$s = $this->resolve($doc);
		$removed = ResolveResult::removedNodes($s);
		ksort($removed);
		self::assertSame(['promo' => 'promo', 'promo_box' => 'promo', 'promo_details' => 'promo'], $removed, 'a window that has not started: the node with its subtree');
		self::assertSame(['promo'], array_keys(ResolveResult::hiddenNodes($s)), 'hidden_nodes keep the hidden node only');
		self::assertArrayHasKey('hero', $s->doc['tree']['nodes']);

		$s = $this->resolve($this->priceDoc(['to' => '2026-12-10', 'on_expire' => 'hide']));
		self::assertSame(['price' => 'price'], ResolveResult::removedNodes($s), 'a node holding a hidden value');
		self::assertSame([], ResolveResult::removedNodes($this->resolve($this->priceDoc(['from' => '2026-12-01']))));
	}

	public function testPendingUsesTheRuleAndBoundaryIsTheStart(): void
	{
		$s = $this->resolve($this->priceDoc(['from' => '2026-12-25', 'on_expire' => 'fallback', 'fallback' => 4500]));
		self::assertSame('от 4500 €', $s->doc['tree']['nodes']['price']['content']['text']);
		self::assertSame('2026-12-24T17:00:00Z', ResolveResult::nextBoundary($s));
		self::assertSame('от 3900 €', $this->resolve($this->priceDoc(['from' => '2026-12-25', 'on_expire' => 'fallback', 'fallback' => 4500]), '2026-12-26T00:00:00Z')->doc['tree']['nodes']['price']['content']['text']);
	}

	public function testHiddenInsideStringVariableHidesItsUsers(): void
	{
		$doc = $this->priceDoc(['to' => '2026-12-10', 'on_expire' => 'hide']);
		$doc['variables']['label'] = ['type' => 'string', 'value' => 'Цена {{var.price}}'];
		$doc['tree']['nodes']['other']['content']['text'] = '{{var.label}}';
		$s = $this->resolve($doc);
		self::assertArrayNotHasKey('other', $s->doc['tree']['nodes']);
	}

	public function testNodeValidityHideKeepFallback(): void
	{
		$nodes = [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['promo', 'regular', 'old']],
			'promo' => ['id' => 'promo', 'type' => 'banner', 'children' => ['promo-t'], 'visibility' => ['validity' => ['to' => '2026-12-18T00:00:00Z', 'on_expire' => 'fallback', 'fallback' => 'regular']]],
			'promo-t' => ['id' => 'promo-t', 'type' => 'text', 'children' => []],
			'regular' => ['id' => 'regular', 'type' => 'banner', 'children' => [], 'visibility' => ['hidden' => true]],
			'old' => ['id' => 'old', 'type' => 'text', 'children' => [], 'visibility' => ['validity' => ['to' => '2026-12-18T00:00:00Z']]],
		];
		$s = $this->resolve(self::doc([], $nodes));
		$n = $s->doc['tree']['nodes'];
		self::assertArrayNotHasKey('promo', $n);
		self::assertArrayNotHasKey('promo-t', $n, 'subtree goes with it');
		self::assertArrayNotHasKey('old', $n, 'default rule for nodes is hide');
		self::assertFalse($n['regular']['visibility']['hidden']);
		self::assertSame(['regular'], $n['root']['children']);

		$nodes['old']['visibility']['validity']['on_expire'] = 'keep';
		$s = $this->resolve(self::doc([], $nodes));
		self::assertArrayHasKey('old', $s->doc['tree']['nodes']);
		self::assertContains('trl_data_node_expired', self::codes($s, 'warning'));

		$s = $this->resolve(self::doc([], $nodes), '2026-12-10T00:00:00Z');
		self::assertArrayHasKey('promo', $s->doc['tree']['nodes']);
		self::assertTrue($s->doc['tree']['nodes']['regular']['visibility']['hidden']);
		self::assertSame('2026-12-18T00:00:00Z', ResolveResult::nextBoundary($s));
	}

	public function testTimedValueAnywhere(): void
	{
		$doc = self::doc(['jsonld' => ['offer' => ['price' => ['$value' => 100, '$validity' => ['to' => '2026-12-20T00:00:00Z', 'on_expire' => 'fallback', 'fallback' => 120]], 'old' => ['$value' => 'x', '$validity' => ['to' => '2026-12-01T00:00:00Z', 'on_expire' => 'hide']]]]]);
		$s = $this->resolve($doc);
		self::assertSame(100, $s->doc['jsonld']['offer']['price']);
		self::assertArrayNotHasKey('old', $s->doc['jsonld']['offer']);
		self::assertSame('2026-12-20T00:00:00Z', ResolveResult::nextBoundary($s));
		self::assertSame(120, $this->resolve($doc, '2026-12-21T00:00:00Z')->doc['jsonld']['offer']['price']);
	}

	public function testLandingExpiry(): void
	{
		$doc = self::doc(['expiry' => ['to' => '2026-12-31', 'tz' => 'Asia/Jakarta', 'on_expire' => 'redirect', 'replacement' => '/new/']]);
		$s = $this->resolve($doc);
		self::assertSame('active', $s->doc['$computed']['expiry']['status']);
		self::assertSame('2026-12-31T17:00:00Z', ResolveResult::nextBoundary($s));
		$s = $this->resolve($doc, '2027-01-05T00:00:00Z');
		self::assertSame('expired', $s->doc['$computed']['expiry']['status']);
		self::assertSame('redirect', $s->doc['$computed']['expiry']['on_expire']);
		self::assertContains('trl_data_landing_expired', self::codes($s, 'warning'));
	}

	public function testInvalidWindowIsAWarningAndIgnored(): void
	{
		$s = $this->resolve($this->priceDoc(['to' => 'never', 'on_expire' => 'hide']));
		self::assertSame('от 3900 €', $s->doc['tree']['nodes']['price']['content']['text']);
		self::assertContains('trl_data_validity_invalid', self::codes($s, 'warning'));
	}
}
