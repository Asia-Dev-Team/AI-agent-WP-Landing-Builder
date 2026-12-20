<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeSchema;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

/** Without neighbour modules node fields are plain objects. */
#[CoversClass(TreeSchema::class)]
final class SchemaTest extends ComponentsTestCase
{
	private function schemas(): SchemaRegistry
	{
		return $this->c->get(SchemaRegistry::class);
	}

	public function testTreeSectionIsDeclaredWithDefault(): void
	{
		$doc = $this->c->get(Document::class);
		self::assertTrue($doc->hasSection('tree'));
		self::assertSame(['root' => 'root', 'nodes' => ['root' => ['id' => 'root', 'type' => 'page']]], $doc->skeleton()['tree']);
		self::assertSame([], $this->schemas()->validate(Document::SCHEMA_NAME, $doc->skeleton()));
	}

	public function testNodeFieldsFallBackToObjects(): void
	{
		$node = $this->schemas()->get('node');
		self::assertSame('object', $node['properties']['style']['type']);
		self::assertSame('object', $node['properties']['settings']['type']);
		self::assertSame(['ref', 'mode'], $node['properties']['library']['required']);
		self::assertSame('object', $node['$defs']['image']['properties']['content']['properties']['media']['type']);
	}

	public function testTypeSpecificValidation(): void
	{
		$tree = ['root' => 'root', 'nodes' => [
			'root' => ['id' => 'root', 'type' => 'page', 'children' => ['h']],
			'h' => ['id' => 'h', 'type' => 'heading', 'parent' => 'root', 'tag' => 'div', 'props' => ['level' => 9], 'content' => ['text' => 'x', 'extra' => 1], 'attrs' => ['onclick' => 'x', 'tabindex' => 3, 'data-trl-x' => '1'], 'classes' => ['trl-x'], 'junk' => true],
		]];
		$paths = array_column($this->schemas()->validate('tree', $tree, '/tree'), 'path');
		foreach (['/tree/nodes/h/tag', '/tree/nodes/h/props/level', '/tree/nodes/h/content/extra', '/tree/nodes/h/attrs/tabindex', '/tree/nodes/h/classes/0', '/tree/nodes/h/junk'] as $want) {
			self::assertContains($want, $paths, $want);
		}
		self::assertNotSame([], array_filter($paths, static fn (string $p): bool => str_starts_with($p, '/tree/nodes/h/attrs')), 'on* and data-trl-* rejected by propertyNames');
	}

	public function testLinksUseSafeUrl(): void
	{
		$tree = ['root' => 'root', 'nodes' => [
			'root' => ['id' => 'root', 'type' => 'page', 'children' => ['a', 'b']],
			'a' => ['id' => 'a', 'type' => 'link', 'content' => ['href' => 'java&#115;cript:alert(1)']],
			'b' => ['id' => 'b', 'type' => 'button', 'content' => ['href' => '/ok/']],
		]];
		self::assertSame(['/tree/nodes/a/content/href'], array_column($this->schemas()->validate('tree', $tree, '/tree'), 'path'));
	}

	public function testComponentResourceSchema(): void
	{
		self::assertSame([], $this->schemas()->validate('component-resource', ['root' => 'x', 'nodes' => ['x' => ['id' => 'x', 'type' => 'group']], 'params' => ['t' => ['type' => 'string', 'default' => 'a']]]));
		self::assertNotSame([], $this->schemas()->validate('component-resource', ['root' => 'x', 'nodes' => ['x' => ['id' => 'x', 'type' => 'nope']]]));
		self::assertSame(['schema' => ['$ref' => 'urn:trl:schema:component-resource'], 'module' => 'components', 'description' => $this->resources->types()['component']['description']], $this->resources->types()['component']);
	}
}
