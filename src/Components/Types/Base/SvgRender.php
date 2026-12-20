<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Sanitize\SvgRejected;

/** Inline SVG of a node through the SVG sanitizer, with the node's attributes on the root <svg>. */
final class SvgRender
{
	public static function render(Kit $kit, string $svg, array $node, RenderContext $ctx, ?string $label): string
	{
		$attrs = $kit->attrs($node, $ctx, [], ['trl-svg']);
		$attrs += $label !== null && $label !== '' ? ['role' => 'img', 'aria-label' => $label] : ['aria-hidden' => 'true', 'focusable' => 'false'];
		$root = [];
		foreach ($attrs as $k => $v) {
			if ($v !== null && $v !== false) {
				$root[$k] = $v === true ? true : (string) $v;
			}
		}
		try {
			return $kit->svg->inline($svg, Html::cssId((string) ($node['id'] ?? '')), $root)['svg'];
		} catch (SvgRejected $e) {
			$kit->issue($ctx, Issues::error('trl_components_invalid_svg', 'SVG was not rendered: ' . $e->reason . '.', Kit::nodePath((string) ($node['id'] ?? ''), '/content/svg'), (string) ($node['id'] ?? '')));
			return '';
		}
	}

	/** @return list<array> Errors::item() */
	public static function check(Kit $kit, mixed $svg, string $path, string $nodeId): array
	{
		if (!is_string($svg) || trim($svg) === '') {
			return [];
		}
		try {
			$r = $kit->svg->inline($svg, 'x');
		} catch (SvgRejected $e) {
			$dangerous = in_array($e->reason, ['doctype', 'processing_instruction'], true);
			return [Errors::item($dangerous ? 'trl_components_unsafe_content' : 'trl_components_invalid_svg', "SVG rejected: {$e->reason}.", $path, $nodeId, $e->reason)];
		}
		$out = [];
		foreach ($r['removed'] as $rm) {
			if ($rm['dangerous']) {
				$out[] = Errors::item('trl_components_unsafe_content', "Unsafe SVG: {$rm['what']}. Scripts, event handlers, foreignObject, animate/set, external references are not allowed.", $path, $nodeId, 'unsafe_svg');
			}
		}
		return $out;
	}

	/** @return list<array> Issues::make() */
	public static function inspect(Kit $kit, mixed $svg, string $path, string $nodeId): array
	{
		if (!is_string($svg) || trim($svg) === '') {
			return [];
		}
		try {
			$removed = $kit->svg->inline($svg, 'x')['removed'];
		} catch (SvgRejected) {
			return [];
		}
		$out = [];
		foreach ($removed as $rm) {
			if (!$rm['dangerous']) {
				$out[] = Issues::warning('trl_components_svg_removed', "Removed from SVG on output: {$rm['what']}.", $path, $nodeId);
			}
		}
		return $out;
	}
}
