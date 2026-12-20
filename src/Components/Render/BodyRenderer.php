<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

use AsiaDevTeam\LandingBuilder\Components\ComponentRegistry;
use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\BodyRendererInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Renders the component tree of the computed state into the page body: the tree
 * from the root; the skip link to <main> goes to the start of <body> (RenderContext::bodyStart). Hidden nodes (visibility.hidden) are not printed.
 * Collects the client behaviors the page uses and requests the "components" client module with
 * their list ($ctx->useScript('components', {behaviors, i18n})); the base CSS of the used parts goes
 * to <head> through ComponentsHead.
 */
final class BodyRenderer implements BodyRendererInterface
{
	public const MAX_DEPTH = 64;

	/** RenderContext bag key: list of node ids that produced an element (read by the style module). */
	public const RENDERED_NODES = 'rendered_nodes';

	public function __construct(private readonly ComponentRegistry $registry, private readonly Kit $kit)
	{
	}

	public function render(ComputedState $state, RenderContext $ctx): string
	{
		$rs = RenderState::reset($ctx);
		$root = $state->rootId();
		if ($root === null || $state->node($root) === null) {
			$ctx->addIssue(Issues::error('trl_components_invalid_tree', 'The tree has no root node; the page body is empty.', '/tree/root'));
			return '';
		}
		self::mainIds($state, $this->kit, $ctx);
		$body = $this->renderNode($root, $ctx);
		// the style module emits CSS only for nodes that are on the page (StyleCompiler::RENDERED_NODES)
		$ctx->put(self::RENDERED_NODES, array_keys($rs->rendered));
		$skip = $this->skipLink($state, $ctx);
		if ($skip !== '') {
			$ctx->bodyStart($skip, 10, 'skip-link');
		}
		if ($rs->behaviors !== []) {
			$behaviors = array_keys($rs->behaviors);
			sort($behaviors);
			$strings = $this->kit->settings->strings($state->doc);
			$ctx->useScript('components', [
				'behaviors' => $behaviors,
				'i18n' => array_intersect_key($strings, array_flip(['close', 'prev', 'next', 'slide_of', 'go_to_slide', 'pause', 'play', 'copied', 'copy_failed', 'menu', 'submenu'])),
			]);
		}
		return $body;
	}

	public function renderNode(string $nodeId, RenderContext $ctx): string
	{
		$rs = RenderState::of($ctx);
		$node = $ctx->node($nodeId);
		if ($node === null) {
			$ctx->addIssue(Issues::error('trl_components_node_missing', "Node {$nodeId} is referenced but does not exist.", '/tree/nodes', $nodeId));
			return '';
		}
		if (($node['visibility']['hidden'] ?? false) === true) {
			return '';
		}
		if (isset($rs->visiting[$nodeId])) {
			$ctx->addIssue(Issues::error('trl_components_cycle', "Cycle in the tree at node {$nodeId}.", Kit::nodePath($nodeId, '/children'), $nodeId));
			return '';
		}
		if ($rs->depth >= self::MAX_DEPTH) {
			$ctx->addIssue(Issues::error('trl_components_too_deep', 'The tree is deeper than ' . self::MAX_DEPTH . ' levels; deeper nodes are not rendered.', Kit::nodePath($nodeId), $nodeId));
			return '';
		}
		$type = $this->registry->get((string) ($node['type'] ?? ''));
		if ($type === null) {
			$ctx->addIssue(Issues::error('trl_components_unknown_type', 'Unknown component type "' . (string) ($node['type'] ?? '') . '".', Kit::nodePath($nodeId, '/type'), $nodeId));
			return '';
		}
		$rs->visiting[$nodeId] = true;
		$rs->depth++;
		try {
			return $type->render($node, $ctx);
		} finally {
			$rs->depth--;
			unset($rs->visiting[$nodeId]);
		}
	}

	/** The skip link → the first visible <main> (its anchor or a generated id). */
	private function skipLink(ComputedState $state, RenderContext $ctx): string
	{
		$nodes = (array) ($state->doc['tree']['nodes'] ?? []);
		foreach (\AsiaDevTeam\LandingBuilder\Components\Tree\Tree::descendants($nodes, (string) $state->rootId()) as $id) {
			$n = $nodes[$id];
			if (($n['tag'] ?? null) !== 'main' || ($n['visibility']['hidden'] ?? false) === true) {
				continue;
			}
			$target = $this->kit->elementId($n, $ctx, true);
			$this->kit->useFeature($ctx, 'core');
			return '<a class="trl-skip-link" href="#' . Html::attr($target) . '">' . Html::text($this->kit->settings->t($state->doc, 'skip_link')) . '</a>';
		}
		return '';
	}

	/** Called before rendering: the main element always gets an id (skip link target). */
	public static function mainIds(ComputedState $state, Kit $kit, RenderContext $ctx): void
	{
		$nodes = (array) ($state->doc['tree']['nodes'] ?? []);
		foreach ($nodes as $n) {
			if (is_array($n) && ($n['tag'] ?? null) === 'main') {
				$kit->elementId($n, $ctx, true);
			}
		}
	}
}
