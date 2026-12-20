<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Validate;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Render\HeadingOutline;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Tree\Tree;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Checks of the computed tree for /validate and publishing: integrity (the same
 * rules as on save, on the computed state — linked components expanded), heading structure (one
 * main H1, no skipped levels; policy components.heading_checks), landmarks (one <main>), accessible
 * names and alternative texts, broken in-page anchors, actions/events that do not exist, content
 * removed from safe HTML/SVG on output. Recommendations never change data.
 */
final class ComponentsValidator implements ValidatorContributorInterface
{
	public function __construct(private readonly Container $c)
	{
	}

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		$kit = $this->c->get(Kit::class);
		$doc = $state->doc;
		$nodes = is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [];
		$root = $state->rootId();
		$issues = [];
		if ($root === null || !isset($nodes[$root])) {
			return [Issues::error('trl_components_invalid_tree', 'The tree has no root node.', '/tree/root')];
		}
		foreach ($this->c->get(TreeValidator::class)->validate(['root' => $root, 'nodes' => $this->stored($nodes)], $doc, '/tree', false, true) as $e) {
			$issues[] = Issues::make(Issues::ERROR, (string) $e['code'], (string) $e['message'], $e['path'] ?? null, $e['entity_id'] ?? null, true, ['reason' => $e['reason'] ?? null, 'allowed' => $e['allowed'] ?? null]);
		}

		$visible = $this->visible($nodes, $root);
		// effective levels: headings of composites follow the context, as rendered
		$headings = array_map(static fn (array $h): array => [$h['level'], $h['id'], $h['path']], HeadingOutline::headings($kit, $nodes, $root));
		$driven = $this->behaviorDriven($kit, $nodes, $visible);
		$mains = [];
		$htmlIds = [];
		foreach ($visible as $id) {
			$n = $nodes[$id];
			$path = Kit::nodePath($id);
			$type = $kit->registry->get((string) ($n['type'] ?? ''));
			if ($type instanceof AbstractType) {
				foreach ($type->inspect($n, $path, $ctx) as $i) {
					if (!(isset($driven[$id]) && ($i['code'] ?? null) === 'trl_components_button_without_action')) {
						$issues[] = $i;
					}
				}
				if ($type->renderedTag($n) === 'main' || ($n['tag'] ?? null) === 'main') {
					$mains[] = $id;
				}
			}
			foreach ([$n['anchor'] ?? null, $n['attrs']['id'] ?? null] as $h) {
				if (is_string($h) && $h !== '') {
					$htmlIds[$h] = true;
				}
			}
			$html = $n['content']['html'] ?? null;
			if (is_string($html) && $html !== '') {
				$clean = $kit->html->clean($html, HtmlSanitizer::FLOW);
				if (preg_match_all('/\sid="([^"]+)"/', $clean, $m) > 0) {
					foreach ($m[1] as $h) {
						$htmlIds[html_entity_decode($h, ENT_QUOTES | ENT_HTML5, 'UTF-8')] = true;
					}
				}
			}
			foreach (['actions', 'events'] as $section) {
				if (!is_array($doc[$section] ?? null)) {
					continue;
				}
				foreach (Kit::idList($n[$section] ?? []) as $ref) {
					if (!array_key_exists($ref, $doc[$section])) {
						$issues[] = Issues::warning('trl_components_unknown_' . rtrim($section, 's'), ucfirst(rtrim($section, 's')) . " \"{$ref}\" is not defined in the landing (section {$section}); unless it comes from a shared resource, nothing will happen.", $path . '/' . $section, $id);
					}
				}
			}
			if (($n['type'] ?? null) === 'link' && $kit->plain(is_array($n['content'] ?? null) ? $n['content'] : []) === '' && Tree::childIds($nodes, $id) === [] && !isset($n['attrs']['aria-label'])) {
				$issues[] = Issues::warning('trl_components_empty_name', 'Link has no text, no children and no aria-label: screen readers announce only the address.', $path, $id);
			}
		}

		// anchors: href="#x" must point at an element of the page
		foreach ($visible as $id) {
			$href = $nodes[$id]['content']['href'] ?? null;
			if (is_string($href) && str_starts_with($href, '#') && strlen($href) > 1) {
				$target = rawurldecode(substr($href, 1));
				if (!isset($htmlIds[$target]) && !str_starts_with($target, 'trl-')) {
					$issues[] = Issues::warning('trl_components_broken_anchor', "Anchor link to \"#{$target}\": no element with this anchor on the page.", Kit::nodePath($id, '/content/href'), $id);
				}
			}
		}

		$policy = $this->policy($kit, $doc);
		$h1 = count(array_filter($headings, static fn (array $h): bool => $h[0] === 1));
		if ($h1 === 0) {
			$issues = [...$issues, ...self::level($policy['missing_h1'], 'trl_components_missing_h1', 'The page has no H1 (one main heading is expected).', '/tree', null)];
		} elseif ($h1 > 1) {
			$ids = array_map(static fn (array $h): string => $h[1], array_filter($headings, static fn (array $h): bool => $h[0] === 1));
			$issues = [...$issues, ...self::level($policy['multiple_h1'], 'trl_components_multiple_h1', 'The page has ' . $h1 . ' H1 headings (' . implode(', ', array_unique($ids)) . '); one main H1 is expected.', '/tree', null)];
		}
		$prev = 0;
		foreach ($headings as [$lvl, $id, $path]) {
			if ($prev > 0 && $lvl > $prev + 1) {
				$issues = [...$issues, ...self::level($policy['skipped_level'], 'trl_components_heading_skipped', "Heading level jumps from H{$prev} to H{$lvl}.", $path, $id)];
			}
			$prev = $lvl;
		}
		if ($mains === []) {
			$issues[] = Issues::warning('trl_components_no_main', 'No visible node with tag "main": add a main landmark (the skip link targets it).', '/tree', null);
		} elseif (count($mains) > 1) {
			$issues[] = Issues::warning('trl_components_multiple_main', 'More than one visible <main>: ' . implode(', ', $mains) . '.', Kit::nodePath($mains[1], '/tag'), $mains[1]);
		}
		return $issues;
	}

	/**
	 * Inner nodes whose behavior the composite itself provides (tab buttons, slider prev/next, modal
	 * close, menu toggle): they need no href or actions.
	 *
	 * @param list<string> $visible
	 * @return array<string, true>
	 */
	private function behaviorDriven(Kit $kit, array $nodes, array $visible): array
	{
		$out = [];
		foreach ($visible as $id) {
			$type = $kit->registry->get((string) ($nodes[$id]['type'] ?? ''));
			if (!$type instanceof AbstractComposite || $type->behaviorRoles() === []) {
				continue;
			}
			foreach (Tree::members($nodes, $id, static fn (string $t): bool => $kit->registry->isComposite($t)) as $m) {
				if (in_array($m['role'], $type->behaviorRoles(), true)) {
					$out[$m['id']] = true;
				}
			}
		}
		return $out;
	}

	/** Computed nodes without fields the resolver adds (the integrity check is about the stored shape). */
	private function stored(array $nodes): array
	{
		foreach ($nodes as $id => $n) {
			if (is_array($n)) {
				unset($nodes[$id]['$origin']);
			}
		}
		return $nodes;
	}

	/** @return list<string> visible node ids in document order (hidden subtrees skipped) */
	private function visible(array $nodes, string $root): array
	{
		$out = [];
		$walk = function (string $id, array $seen) use (&$walk, &$out, $nodes): void {
			if (isset($seen[$id]) || !is_array($nodes[$id] ?? null) || ($nodes[$id]['visibility']['hidden'] ?? false) === true) {
				return;
			}
			$out[] = $id;
			foreach (Tree::childIds($nodes, $id) as $c) {
				$walk($c, $seen + [$id => true]);
			}
		};
		$walk($root, []);
		return $out;
	}

	/** @return array{multiple_h1:string, missing_h1:string, skipped_level:string} */
	private function policy(Kit $kit, array $doc): array
	{
		$p = $kit->settings->get($doc, 'components.heading_checks', []);
		$p = is_array($p) ? $p : [];
		$ok = static fn ($v, string $d): string => in_array($v, ['error', 'warning', 'info', 'off'], true) ? $v : $d;
		return ['multiple_h1' => $ok($p['multiple_h1'] ?? null, 'warning'), 'missing_h1' => $ok($p['missing_h1'] ?? null, 'warning'), 'skipped_level' => $ok($p['skipped_level'] ?? null, 'info')];
	}

	/** @return list<array> */
	private static function level(string $level, string $code, string $message, ?string $path, ?string $id): array
	{
		return match ($level) {
			'error' => [Issues::error($code, $message, $path, $id)],
			'warning' => [Issues::warning($code, $message, $path, $id)],
			'info' => [Issues::info($code, $message, $path, $id)],
			default => [],
		};
	}
}
