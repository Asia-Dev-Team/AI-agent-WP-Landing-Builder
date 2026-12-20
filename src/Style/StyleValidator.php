<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;

/**
 * Recommendations about the look of a computed landing for /validate: risks of
 * horizontal overflow on small screens (fixed widths at the mobile base, 100vw), animations with
 * reduced-motion handling switched off, an entrance animation that starts hidden on the main (LCP)
 * image or its ancestor. Never blocking, never changes data. Errors of CSS values,
 * selectors and fonts come from the compiler itself (it runs inside the same validation render).
 */
final class StyleValidator implements ValidatorContributorInterface
{
	private const MOBILE_PX = 400;

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		$issues = [];
		$animated = false;
		foreach ((array) ($state->doc['tree']['nodes'] ?? []) as $id => $node) {
			$base = $node['style']['base'] ?? null;
			if (!is_array($base)) {
				continue;
			}
			$p = '/tree/nodes/' . JsonPointer::escape((string) $id) . '/style/base';
			foreach (['width', 'min-width', 'inline-size', 'min-inline-size', 'flex-basis'] as $prop) {
				$v = $base[$prop] ?? null;
				if (is_string($v) && preg_match('/^\s*(\d+(?:\.\d+)?)px\s*$/', $v, $m) && (float) $m[1] > self::MOBILE_PX && !isset($base['max-width'])) {
					$issues[] = Issues::warning('trl_style_overflow_risk', "{$prop}: {$v} at the mobile base may overflow small screens horizontally: use max-width, %, min(100%, {$v}) or set it in a breakpoint (bp).", $p . '/' . $prop);
				}
				if (is_string($v) && preg_match('/(^|[^a-z])100vw/', $v)) {
					$issues[] = Issues::warning('trl_style_overflow_risk', "{$prop}: 100vw includes the scrollbar width and causes horizontal scrolling on desktops: use 100%.", $p . '/' . $prop);
				}
			}
			if (isset($base['animation']) || isset($base['animation-name'])) {
				$animated = true;
			}
		}
		$styles = is_array($state->doc['styles'] ?? null) ? $state->doc['styles'] : [];
		array_push($issues, ...$this->lcpHidden($state, $ctx, $styles));
		if ($animated && ($styles['reduced_motion'] ?? null) === 'none' && !str_contains((string) ($styles['custom_css'] ?? ''), 'prefers-reduced-motion')) {
			$issues[] = Issues::warning('trl_style_reduced_motion', 'Animations are used and the automatic prefers-reduced-motion handling is off (styles.reduced_motion = "none"): add media queries for (prefers-reduced-motion: reduce).', '/styles/reduced_motion');
		}
		return $issues;
	}

	/**
	 * The main image — the first visible image node with priority (the one the media module gives
	 * fetchpriority=high and the preload) — or one of its ancestors runs an animation whose first
	 * keyframe hides it (opacity 0, visibility hidden): the browser records no LCP while it is hidden.
	 *
	 * @return list<array>
	 */
	private function lcpHidden(ComputedState $state, RenderContext $ctx, array $styles): array
	{
		$nodes = is_array($state->doc['tree']['nodes'] ?? null) ? $state->doc['tree']['nodes'] : [];
		$root = $state->rootId();
		$chain = $root !== null ? self::priorityChain($nodes, $root, []) : null;
		if ($chain === null) {
			return [];
		}
		$hidden = [];
		$frames = [];
		if ($ctx->hasService(ResourceSource::class)) {
			foreach ($ctx->service(ResourceSource::class)->used($state, $ctx, ['design'])['items'] as $d) {
				foreach ((array) ($d['payload']['keyframes'] ?? []) as $name => $set) {
					$frames[(string) $name] = $set;
				}
			}
		}
		foreach ((array) ($styles['keyframes'] ?? []) as $name => $set) {
			$frames[(string) $name] = $set;
		}
		foreach ($frames as $name => $set) {
			if (is_array($set) && self::startsHidden($set)) {
				$hidden[$name] = true;
			}
		}
		if ($hidden === []) {
			return [];
		}
		$image = end($chain);
		foreach ($chain as $id) {
			$style = $nodes[$id]['style'] ?? null;
			if (!is_array($style)) {
				continue;
			}
			$blocks = ['/style/base' => $style['base'] ?? null];
			foreach ((array) ($style['bp'] ?? []) as $bp => $sub) {
				$blocks['/style/bp/' . JsonPointer::escape((string) $bp) . '/base'] = is_array($sub) ? ($sub['base'] ?? null) : null;
			}
			foreach ((array) ($style['media'] ?? []) as $k => $m) {
				$blocks['/style/media/' . $k . '/base'] = is_array($m) ? ($m['base'] ?? null) : null;
			}
			foreach ($blocks as $suffix => $decls) {
				foreach (['animation', 'animation-name'] as $prop) {
					$names = is_array($decls) && is_string($decls[$prop] ?? null) ? self::animationNames($decls[$prop], $hidden) : [];
					if ($names !== []) {
						$who = $id === $image ? 'The main (priority) image' : "Node {$id}, an ancestor of the main (priority) image {$image},";
						return [Issues::warning('trl_style_lcp_hidden', "{$who} starts the animation \"{$names[0]}\" hidden (opacity 0 / visibility hidden): the browser records no LCP while the image is hidden. Do not animate the first screen in, or start from a visible state.", '/tree/nodes/' . JsonPointer::escape($id) . $suffix . '/' . $prop, $id)];
					}
				}
			}
		}
		return [];
	}

	/**
	 * Path from the root to the first visible image with priority (document order), null if none.
	 *
	 * @return list<string>|null
	 */
	private static function priorityChain(array $nodes, string $id, array $path): ?array
	{
		$n = $nodes[$id] ?? null;
		if (!is_array($n) || in_array($id, $path, true) || ($n['visibility']['hidden'] ?? false) === true) {
			return null;
		}
		$path[] = $id;
		if (($n['type'] ?? null) === 'image') {
			$props = is_array($n['props'] ?? null) ? $n['props'] : [];
			$priority = array_key_exists('priority', $props) ? $props['priority'] : ($n['content']['media']['priority'] ?? false);
			if ($priority === true) {
				return $path;
			}
		}
		foreach ((array) ($n['children'] ?? []) as $c) {
			if (is_string($c) && ($found = self::priorityChain($nodes, $c, $path)) !== null) {
				return $found;
			}
		}
		return null;
	}

	/** The first keyframe (from / 0%) has opacity 0 or visibility hidden. */
	private static function startsHidden(array $frames): bool
	{
		foreach ($frames as $stop => $decls) {
			$stops = array_map('trim', explode(',', strtolower((string) $stop)));
			if (!is_array($decls) || (!in_array('from', $stops, true) && !in_array('0%', $stops, true))) {
				continue;
			}
			$opacity = $decls['opacity'] ?? null;
			if ((is_int($opacity) || is_float($opacity)) && (float) $opacity === 0.0) {
				return true;
			}
			if (is_string($opacity) && preg_match('/^\s*0*\.?0*%?\s*$/', $opacity) === 1 && trim($opacity) !== '') {
				return true;
			}
			if (is_string($decls['visibility'] ?? null) && strtolower(trim($decls['visibility'])) === 'hidden') {
				return true;
			}
		}
		return false;
	}

	/**
	 * Names of the given keyframes used by an animation / animation-name value.
	 *
	 * @param array<string, true> $known
	 * @return list<string>
	 */
	private static function animationNames(string $value, array $known): array
	{
		$out = [];
		foreach (preg_split('/[\s,]+/', trim($value)) ?: [] as $token) {
			if (isset($known[$token])) {
				$out[] = $token;
			}
		}
		return $out;
	}
}
