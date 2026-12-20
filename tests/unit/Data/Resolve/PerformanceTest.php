<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversNothing;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** The Resolver stays fast on a large page (render cache misses, previews, saves). */
#[CoversNothing]
final class PerformanceTest extends ResolveTestCase
{
	public function testLargeDocumentResolvesQuickly(): void
	{
		$card = self::rid(1);
		$this->rows->seed($card, self::PRJ, 'component', [
			'root' => 'c',
			'params' => ['t' => ['default' => 'x']],
			'nodes' => [
				'c' => ['id' => 'c', 'type' => 'group', 'children' => ['h', 'p']],
				'h' => ['id' => 'h', 'type' => 'heading', 'children' => [], 'content' => ['text' => '{{param.t}} {{var.v1}}']],
				'p' => ['id' => 'p', 'type' => 'text', 'children' => [], 'content' => ['text' => '{{var.v2}} — {{project.name}}']],
			],
		]);
		$vars = [];
		for ($i = 0; $i < 60; $i++) {
			// chains of 10 (well under the depth limit of 32)
			$vars["v{$i}"] = ['type' => 'string', 'value' => "value {$i}" . ($i % 10 < 9 ? ' {{var.v' . ($i + 1) . '}}' : ''), 'validity' => ['to' => '2027-06-01']];
		}
		$vars['v60'] = ['type' => 'string', 'value' => 'end'];
		$nodes = ['root' => ['id' => 'root', 'type' => 'section', 'children' => [], 'settings' => ['ui.theme' => 'dark'], 'tokens' => ['a' => '1px']]];
		for ($s = 0; $s < 50; $s++) {
			$sid = "s{$s}";
			$nodes['root']['children'][] = $sid;
			$nodes[$sid] = ['id' => $sid, 'type' => 'section', 'children' => [], 'variables' => ['local' => ['type' => 'number', 'value' => $s]], 'settings' => ['ui.radius' => $s]];
			for ($k = 0; $k < 8; $k++) {
				$id = "s{$s}n{$k}";
				$nodes[$sid]['children'][] = $id;
				$nodes[$id] = $k === 0
					? ['id' => $id, 'type' => 'group', 'children' => [], 'library' => ['ref' => $card, 'mode' => 'linked', 'params' => ['t' => "card {$s}"]]]
					: ['id' => $id, 'type' => 'text', 'children' => [], 'content' => ['text' => "{{var.v{$k}}} / {{var.local}} / {{page.title}}", 'n' => ['$var' => 'local'], 'img' => ['attachment' => 100 + $k]], 'style' => ['base' => ['padding' => '8px', 'color' => '{{var.v60}}']]];
			}
		}
		$doc = self::doc(['variables' => $vars], $nodes);
		$this->resolve($doc);   // warm-up (autoload)
		$t = microtime(true);
		$state = $this->resolve($doc);
		$ms = (microtime(true) - $t) * 1000;
		self::assertCount(1 + 50 + 50 * 8 + 50 * 2, $state->doc['tree']['nodes']);
		self::assertStringStartsWith('card 7 value 1 value 2', $state->doc['tree']['nodes']['s7n0__h']['content']['text']);
		self::assertSame([], array_values(array_filter($state->issues, static fn (array $i): bool => $i['level'] === 'error')));
		self::assertLessThan(1000, $ms, sprintf('resolve of %d nodes took %.0f ms', count($state->doc['tree']['nodes']), $ms));
		$t = microtime(true);
		$this->resolver()->dependencies($doc, new \AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext(self::LND, self::PRJ));
		self::assertLessThan(500, (microtime(true) - $t) * 1000, 'dependency scan on save');
	}
}
