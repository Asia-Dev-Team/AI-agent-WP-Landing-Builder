<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Data\Resolve;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Inheritance;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Resolver;
use AsiaDevTeam\LandingBuilder\Tests\Data\Resolve\Fixture\ResolveTestCase;

/** Inheritance constructor → project → landing → nodes: states, sources, levels. */
#[CoversClass(Inheritance::class)]
#[CoversClass(Resolver::class)]
#[CoversClass(InheritableRegistry::class)]
final class InheritanceTest extends ResolveTestCase
{
	private function tree(): array
	{
		return [
			'root' => ['id' => 'root', 'type' => 'section', 'children' => ['hero', 'faq']],
			'hero' => ['id' => 'hero', 'type' => 'section', 'children' => ['h1'], 'settings' => ['ui.theme' => 'dark']],
			'h1' => ['id' => 'h1', 'type' => 'heading', 'children' => []],
			'faq' => ['id' => 'faq', 'type' => 'section', 'children' => ['q1'], 'settings' => ['ui.radius' => ['$off' => true]]],
			'q1' => ['id' => 'q1', 'type' => 'text', 'children' => [], 'settings' => ['ui.radius' => 0]],
		];
	}

	public function testConstructorValueIsInheritedWithSource(): void
	{
		$s = $this->resolve(self::doc());
		self::assertSame('light', $s->doc['settings']['ui.theme']);
		self::assertSame(['level' => 'constructor', 'id' => null, 'state' => 'inherited'], $s->sources['/settings/ui.theme']);
		self::assertTrue($s->doc['settings']['seo.index']);
	}

	public function testDefaultsOverrideIsTheConstructorLevel(): void
	{
		$this->c->get(Defaults::class)->apply(['ui.theme' => 'dark']);
		$s = $this->resolve(self::doc());
		self::assertSame('dark', $s->doc['settings']['ui.theme']);
	}

	public function testProjectThenDesignResourceThenLanding(): void
	{
		$this->landings->addProject(self::PRJ, 'Пример', ['ui.radius' => 8, 'proj.only' => 'b']);
		$design = self::rid(1);
		$this->rows->seed($design, self::PRJ, 'design', ['settings' => ['ui.radius' => 12], 'tokens' => ['brand' => '#0a0']], 'main', 3);
		$doc = self::doc(['uses' => ['resources' => [$design => []]]]);

		$s = $this->resolve($doc);
		self::assertSame(12, $s->doc['settings']['ui.radius']);
		self::assertSame(['level' => 'project', 'id' => $design, 'state' => 'inherited', 'revision' => 3], $s->sources['/settings/ui.radius']);
		self::assertSame('b', $s->doc['settings']['proj.only']);
		self::assertSame(['level' => 'project', 'id' => self::PRJ, 'state' => 'inherited'], $s->sources['/settings/proj.only']);
		self::assertSame('#0a0', $s->doc['tokens']['brand']);

		$doc['settings'] = ['ui.radius' => 0];
		$s = $this->resolve($doc);
		self::assertSame(0, $s->doc['settings']['ui.radius'], 'zero is an own value');
		self::assertSame(['level' => 'landing', 'id' => self::LND, 'state' => 'own'], $s->sources['/settings/ui.radius']);
	}

	public function testExplicitDisableAndReset(): void
	{
		$this->landings->addProject(self::PRJ, 'Пример', ['ui.radius' => 8]);
		$s = $this->resolve(self::doc(['settings' => ['ui.radius' => ['$off' => true]]]));
		self::assertArrayHasKey('ui.radius', $s->doc['settings']);
		self::assertNull($s->doc['settings']['ui.radius']);
		self::assertSame(['level' => 'landing', 'id' => self::LND, 'state' => 'disabled'], $s->sources['/settings/ui.radius']);

		// reset = remove the key → inherited again
		$s = $this->resolve(self::doc(['settings' => []]));
		self::assertSame(8, $s->doc['settings']['ui.radius']);
		self::assertSame('inherited', $s->sources['/settings/ui.radius']['state']);
	}

	public function testNodesInheritDownTheTree(): void
	{
		$s = $this->resolve(self::doc(['settings' => ['ui.radius' => 6]], $this->tree()));
		$n = $s->doc['tree']['nodes'];
		self::assertSame('dark', $n['hero']['settings']['ui.theme']);
		self::assertSame('dark', $n['h1']['settings']['ui.theme'], 'child inherits from its section');
		self::assertSame(['level' => 'node', 'id' => 'hero', 'state' => 'inherited'], $s->sources['/tree/nodes/h1/settings/ui.theme']);
		self::assertSame(['level' => 'node', 'id' => 'hero', 'state' => 'own'], $s->sources['/tree/nodes/hero/settings/ui.theme']);
		self::assertSame('light', $n['faq']['settings']['ui.theme']);
		self::assertNull($n['faq']['settings']['ui.radius']);
		self::assertSame('disabled', $s->sources['/tree/nodes/faq/settings/ui.radius']['state']);
		self::assertSame(0, $n['q1']['settings']['ui.radius'], 'a lower own value re-enables');
		self::assertSame(6, $n['root']['settings']['ui.radius']);
		self::assertSame(['level' => 'landing', 'id' => self::LND, 'state' => 'inherited'], $s->sources['/tree/nodes/root/settings/ui.radius']);
		self::assertArrayNotHasKey('seo.index', $n['root']['settings'], 'landing-only keys are not on nodes');
	}

	public function testLevelsAndUnknownKeys(): void
	{
		$tree = $this->tree();
		$tree['h1']['settings'] = ['seo.index' => false, 'nope.key' => 1];
		$s = $this->resolve(self::doc(['settings' => ['proj.only' => 'x']], $tree));
		self::assertSame('a', $s->doc['settings']['proj.only'], 'landing override of a project-only key is ignored');
		$codes = self::codes($s, 'warning');
		self::assertContains('trl_data_setting_level', $codes);
		self::assertContains('trl_data_unknown_setting', $codes);
		self::assertSame('/tree/nodes/h1/settings/nope.key', self::issue($s, 'trl_data_unknown_setting')['path']);
	}

	public function testInvalidValueFallsBackToTheLevelAbove(): void
	{
		$s = $this->resolve(self::doc(['settings' => ['ui.theme' => 'purple']]));
		self::assertSame('light', $s->doc['settings']['ui.theme']);
		self::assertContains('trl_data_setting_invalid', self::codes($s));
	}

	public function testLandingPathAlias(): void
	{
		$s = $this->resolve(self::doc(['indexing' => ['index' => false]]));
		self::assertFalse($s->doc['settings']['seo.index']);
		self::assertSame('own', $s->sources['/settings/seo.index']['state']);
	}

	public function testTokensLandingFullNodeOwnOnly(): void
	{
		$this->c->get(Defaults::class)->apply(['data.tokens' => ['text' => '#111', 'space' => '8px']]);
		$tree = $this->tree();
		$tree['hero']['tokens'] = ['text' => '#fff', 'space' => ['$off' => true]];
		$s = $this->resolve(self::doc(['tokens' => ['accent' => 'red']], $tree));
		self::assertSame(['accent' => 'red', 'space' => '8px', 'text' => '#111'], $this->sorted($s->doc['tokens']));
		self::assertSame(['text' => '#fff', 'space' => null], $s->doc['tree']['nodes']['hero']['tokens']);
		self::assertSame([], $s->doc['tree']['nodes']['h1']['tokens']);
		self::assertSame('disabled', $s->sources['/tree/nodes/hero/tokens/space']['state']);

		$x = $this->resolver()->explainNode(self::doc(['tokens' => ['accent' => 'red']], $tree), new \AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext(self::LND, self::PRJ), 'h1');
		self::assertSame('#fff', $x['node']['tokens']['text']['value']);
		self::assertSame(['level' => 'node', 'id' => 'hero', 'state' => 'inherited'], $x['node']['tokens']['text']['source']);
		self::assertSame('red', $x['node']['tokens']['accent']['value']);
		self::assertSame('dark', $x['node']['settings']['ui.theme']['value']);
	}

	public function testTokenGroupsInheritPerToken(): void
	{
		$design = self::rid(2);
		$this->rows->seed($design, self::PRJ, 'design', ['tokens' => ['color' => ['primary' => '#06f', 'text' => '#111']]]);
		$s = $this->resolve(self::doc(['uses' => ['resources' => [$design => []]], 'tokens' => ['color' => ['primary' => '#f00']]]));
		self::assertSame('#f00', $s->doc['tokens']['color-primary']);
		self::assertSame('#111', $s->doc['tokens']['color-text'], 'a group at a lower level overrides only its own tokens');
		self::assertSame('inherited', $s->sources['/tokens/color-text']['state']);
		self::assertSame([], $this->c->get(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class)->validate('tokens-map', ['color' => ['primary' => '#06f', 'off' => ['$off' => true]], 'Space_M' => 8, 'x' => '{{var.c}}']));
	}

	public function testRegistryDescribesAndDefinesDefaults(): void
	{
		$reg = $this->c->get(InheritableRegistry::class);
		self::assertTrue($this->c->get(Defaults::class)->has('ui.theme'));
		self::assertSame(['project', 'landing'], $reg->get('seo.index')['levels']);
		$keys = array_column($reg->describe(), 'key');
		self::assertContains('ui.radius', $keys);
		self::assertContains('ui.theme', $reg->keysFor('node'));
		self::assertNotContains('seo.index', $reg->keysFor('node'));
		$this->expectException(\InvalidArgumentException::class);
		$reg->declare('bad', 1, [], 'x', 'test');
	}

	private function sorted(array $a): array
	{
		ksort($a);
		return $a;
	}
}
