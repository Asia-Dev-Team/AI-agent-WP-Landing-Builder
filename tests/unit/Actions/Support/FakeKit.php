<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Actions\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ComponentTypeInterface;
use AsiaDevTeam\LandingBuilder\Core\Html;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Fake of the components toolkit for the "links" type: element() like Kit (classes trl-n-/trl-c-/trl-r-, anchor,
 * data-trl-node / data-trl-events), tag() and elementId(). Calls are recorded: the type must build its element here.
 */
final class FakeKit
{
	/** @var list<array> */
	public array $calls = [];

	public function tag(array $node, ComponentTypeInterface $type): string
	{
		$tag = is_string($node['tag'] ?? null) ? $node['tag'] : '';
		return in_array($tag, $type->describe()['tags'], true) ? $tag : (string) $type->describe()['default_tag'];
	}

	public function elementId(array $node, RenderContext $ctx, bool $require = false): ?string
	{
		return is_string($node['anchor'] ?? null) ? $node['anchor'] : ($require ? 'trl-' . $node['id'] : null);
	}

	public function element(array $node, RenderContext $ctx, string $tag, string $inner, array $typeAttrs = [], array $extraClasses = []): string
	{
		$this->calls[] = ['node' => $node['id'] ?? null, 'tag' => $tag];
		$a = ['class' => trim('trl-n-' . $node['id'] . ' trl-c-' . $node['type'] . (isset($node['role']) ? ' trl-r-' . $node['role'] : ''))];
		if (($node['events'] ?? []) !== []) {
			$a['data-trl-node'] = $node['id'];
			$a['data-trl-events'] = implode(' ', $node['events']);
		}
		$s = '';
		foreach ($a + $typeAttrs as $k => $v) {
			$s .= ' ' . $k . '="' . Html::esc((string) $v) . '"';
		}
		return '<' . $tag . $s . '>' . $inner . '</' . $tag . '>';
	}
}
