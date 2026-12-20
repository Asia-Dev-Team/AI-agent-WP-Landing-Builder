<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Tree\Tree;
use AsiaDevTeam\LandingBuilder\Components\Types\Base\HeadingType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Heading outline of a page: visible headings in document order with their effective
 * levels — the same for the render (HeadingType) and /validate (ComponentsValidator).
 *
 * Headings of composite components (nodes with a role inside a composite) take their level from the
 * context: never deeper than one level below their parent heading — the component's own title when
 * it has one, otherwise the heading before the component (items of a "features" without a title
 * right after the H1 are H2, under an H2 title — H3). The parent of a heading is the nearest heading
 * above with a smaller stored level, so sibling items share one level. A shallower stored level is
 * kept. Headings the agent placed outside composites keep their level (a skipped level there is
 * reported by /validate).
 */
final class HeadingOutline
{
	/**
	 * @return list<array{level:int, id:string, path:string, node:bool}> node — a heading node (false:
	 *         a heading inside content.html of the node)
	 */
	public static function headings(Kit $kit, array $nodes, string $root): array
	{
		$out = [];
		$stack = []; // open outline: list<array{0: stored level, 1: effective level}>, effective strictly increasing
		$push = static function (int $stored, bool $slot) use (&$stack): int {
			while ($stack !== [] && $stack[count($stack) - 1][0] >= $stored) {
				array_pop($stack);
			}
			$parent = $stack === [] ? null : $stack[count($stack) - 1][1];
			$level = $slot && $parent !== null ? min($stored, $parent + 1) : $stored;
			$stack[] = [$stored, $level];
			return $level;
		};
		$walk = function (string $id, array $seen, bool $inComposite) use (&$walk, &$out, $push, $kit, $nodes): void {
			$n = $nodes[$id] ?? null;
			if (isset($seen[$id]) || !is_array($n) || ($n['visibility']['hidden'] ?? false) === true) {
				return;
			}
			$path = Kit::nodePath($id);
			$type = $kit->registry->get((string) ($n['type'] ?? ''));
			if ($type instanceof HeadingType) {
				$slot = $inComposite && is_string($n['role'] ?? null) && $n['role'] !== '';
				$out[] = ['level' => $push($type->level($n), $slot), 'id' => $id, 'path' => $path, 'node' => true];
			}
			$html = $n['content']['html'] ?? null;
			if (is_string($html) && $html !== '' && preg_match_all('/<h([1-6])\b/', $kit->html->clean($html, HtmlSanitizer::FLOW), $m) > 0) {
				foreach ($m[1] as $lvl) {
					$out[] = ['level' => $push((int) $lvl, false), 'id' => $id, 'path' => $path . '/content/html', 'node' => false];
				}
			}
			$inComposite = $inComposite || $kit->registry->isComposite((string) ($n['type'] ?? ''));
			foreach (Tree::childIds($nodes, $id) as $c) {
				$walk($c, $seen + [$id => true], $inComposite);
			}
		};
		$walk($root, [], false);
		return $out;
	}

	/**
	 * Effective levels of the heading nodes of the page being rendered (computed once per render).
	 *
	 * @return array<string, int>
	 */
	public static function levels(Kit $kit, RenderContext $ctx): array
	{
		$state = $kit->state($ctx);
		if (!is_array($state->vars['heading_levels'] ?? null)) {
			$nodes = is_array($ctx->state->doc['tree']['nodes'] ?? null) ? $ctx->state->doc['tree']['nodes'] : [];
			$root = $ctx->state->rootId();
			$levels = [];
			if ($root !== null && isset($nodes[$root])) {
				foreach (self::headings($kit, $nodes, $root) as $h) {
					if ($h['node'] && !isset($levels[$h['id']])) {
						$levels[$h['id']] = $h['level'];
					}
				}
			}
			$state->vars['heading_levels'] = $levels;
		}
		return $state->vars['heading_levels'];
	}
}
