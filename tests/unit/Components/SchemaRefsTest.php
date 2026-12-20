<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeSchema;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Components\Support\ComponentsTestCase;

/** With neighbour schemas registered (stubs), node fields reference them. */
#[CoversClass(TreeSchema::class)]
final class SchemaRefsTest extends ComponentsTestCase
{
	protected function registerNeighbours(Container $c): void
	{
		$s = $c->get(SchemaRegistry::class);
		$s->add('settings-map', ['type' => 'object', 'properties' => ['components.video_facade' => ['type' => 'boolean']], 'additionalProperties' => false]);
		$s->add('tokens-map', ['type' => 'object']);
		$s->add('variables-map', ['type' => 'object']);
		$s->add('validity', ['type' => 'object']);
		$s->add('library-link', TreeSchema::library());
		$s->add('node-style', ['type' => 'object', 'properties' => ['base' => ['type' => 'object']], 'additionalProperties' => false]);
		$s->add('media-ref', ['type' => 'object', 'required' => ['attachment'], 'properties' => ['attachment' => ['type' => 'integer'], 'alt' => ['type' => 'string']], 'additionalProperties' => false]);
	}

	public function testReferencesArePickedUp(): void
	{
		$node = $this->c->get(SchemaRegistry::class)->get('node');
		self::assertSame(['$ref' => 'urn:trl:schema:node-style'], $node['properties']['style']);
		self::assertSame(['$ref' => 'urn:trl:schema:settings-map'], $node['properties']['settings']);
		self::assertSame(['$ref' => 'urn:trl:schema:library-link'], $node['properties']['library']);
		self::assertSame(['$ref' => 'urn:trl:schema:media-ref'], $node['$defs']['image']['properties']['content']['properties']['media']);
	}

	public function testReferencedSchemasValidate(): void
	{
		$tree = ['root' => 'root', 'nodes' => [
			'root' => ['id' => 'root', 'type' => 'page', 'children' => ['i']],
			'i' => ['id' => 'i', 'type' => 'image', 'parent' => 'root', 'content' => ['media' => ['attachment' => 1, 'bogus' => 1]], 'style' => ['color' => 'red'], 'settings' => ['components.video_facade' => 'no']],
		]];
		$paths = array_column($this->c->get(SchemaRegistry::class)->validate('tree', $tree, '/tree'), 'path');
		self::assertContains('/tree/nodes/i/content/media/bogus', $paths);
		self::assertContains('/tree/nodes/i/style/color', $paths);
		self::assertContains('/tree/nodes/i/settings/components.video_facade', $paths);
	}
}
