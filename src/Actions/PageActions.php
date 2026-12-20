<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions;

use AsiaDevTeam\LandingBuilder\Actions\Links\LinkGraph;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Actions\Types\ActionTypes;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\LibraryExpander;
use AsiaDevTeam\LandingBuilder\Data\Resolve\ResolveResult;

/**
 * Actions of the page being rendered: the filter Hooks::COMPONENT_ACTION_ATTRS — attributes of a node's
 * element for its actions (href of the first action that gives a link, target, rel, data-trl-* for the client
 * core) — and the client part of every place of use "<node>:<action>" in modules.events of the page config
 * (events of the action, URL parameter rules, URL templates with visit values, app links, consent, client steps).
 * Issues of building go to the render issues (path /actions/<id>/<field>, entity — the node).
 *
 * Visibility (show / hide / toggle, set_var): the client runs the actions of a node in their order on a click
 * (events.js → TRL.visibility); the node that a show / hide / toggle action of any node targets gets its element id
 * printed (the filter is asked for every node of a page with actions, so the order of rendering does not matter),
 * targets of persist actions are registered with the components toolkit for the head script (remembered states
 * applied before the first paint). Targets named from inside a linked library component are resolved to its
 * instance (LibraryExpander::resolveRef). Chains with client steps: a navigation action — only one and the last
 * (trl_actions_chain); every place of such a node carries "chain": true in the client config (the same decision as
 * here: by the types of node.actions).
 */
final class PageActions
{
	private const BAG = 'actions.page';

	/** The components toolkit (Hooks::COMPONENT_TYPES): element ids of nodes by its rule. */
	private ?object $kit = null;

	public function __construct(
		private readonly ActionBuilder $builder,
		private readonly UrlParams $params,
		private readonly SharedResources $resources,
		private readonly LandingInfo $landings,
		private readonly ?Defaults $defaults,
		private readonly ?ActionTypes $types = null,
	) {
	}

	public function useKit(object $kit): void
	{
		$this->kit = $kit;
	}

	/** Hooks::COMPONENT_ACTION_ATTRS. */
	public function attrs(array $attrs, array $node, RenderContext $ctx): array
	{
		$nodeId = (string) ($node['id'] ?? '');
		// the target of a show / hide / toggle action: the client finds its element by id
		if ($this->kit !== null && method_exists($this->kit, 'elementId') && isset($this->targets($ctx)[$nodeId])) {
			$this->kit->elementId($node, $ctx, true);
		}
		$ids = self::ids($node['actions'] ?? []);
		if ($ids === []) {
			return $attrs;
		}
		$page = $this->page($ctx);
		$chain = $this->chain($ctx, $nodeId, $ids);
		$hrefFrom = null;
		foreach ($ids as $id) {
			$built = $this->place($ctx, $node, $id);
			if ($built === null) {
				continue;
			}
			$r = $built['result'];
			foreach ($r['issues'] as $i) {
				$ctx->addIssue(Issues::make($i['level'], $i['code'], $i['message'], self::path($id, $i['field']), $nodeId));
			}
			$client = $r['client'];
			if ($r['href'] !== null) {
				if ($hrefFrom === null) {
					$hrefFrom = $id;
					$attrs['href'] = $r['href'];
					if ($r['target'] !== null) {
						$attrs['target'] = $r['target'];
					}
					if ($r['rel'] !== []) {
						$attrs['rel'] = implode(' ', $r['rel']);
					}
				} else {
					$ctx->addIssue(Issues::warning('trl_actions_duplicate_handler', "Node {$nodeId}: actions {$hrefFrom} and {$id} both give a link; only {$hrefFrom} is used.", '/tree/nodes/' . JsonPointer::escape($nodeId) . '/actions', $nodeId));
					unset($client['tpl'], $client['app']);
				}
			}
			foreach ($r['attrs'] as $k => $v) {
				if (isset($attrs[$k]) && $attrs[$k] !== $v) {
					// in a chain every consent action runs from the client config, in order
					if (!($chain && $k === 'data-trl-consent')) {
						$ctx->addIssue(Issues::warning('trl_actions_duplicate_handler', "Node {$nodeId}: action {$id} sets {$k} already set by another action; the first value is used.", '/tree/nodes/' . JsonPointer::escape($nodeId) . '/actions', $nodeId));
					}
					continue;
				}
				$attrs[$k] = $v;
			}
			if ((isset($client['vis']) || isset($client['set'])) && $this->kit !== null && method_exists($this->kit, 'clientVisibility')) {
				$t = is_array($r['vis_target'] ?? null) && $r['vis_target']['persist'] ? $r['vis_target'] : null;
				$this->kit->clientVisibility($ctx, $t['node'] ?? null, $t['el'] ?? null, $t !== null ? ['remember' => true] : []);
			}
			foreach ($r['behaviors'] as $b) {
				$ctx->useScript('components', ['behaviors' => [$b]]);
			}
			$kind = $client['kind'] ?? null;
			if (is_array($built['action']['url_params'] ?? null) && $built['action']['url_params'] !== []) {
				$client['fwd'] = $this->params->action($page['rules'], $built['action']['url_params']);
			}
			$needed = isset($client['events']) || isset($client['tpl']) || isset($client['app']) || isset($client['consent']) || isset($client['fwd']) || isset($client['vis']) || isset($client['set']);
			if ($needed || (($kind === 'internal' && $page['rules']['internal']) || ($kind === 'external' && $page['rules']['external']))) {
				$client['node'] = $nodeId;
				$client['action'] = $id;
				if ($chain) {
					// the client runs the consents of a chain from this config (in order), not from data-trl-consent —
					// also when a client step was not built (its target is hidden)
					$client['chain'] = true;
				}
				$ctx->useScript('events', ['actions' => [$nodeId . ':' . $id => $client]]);
				$this->useParams($ctx);
			}
		}
		return $attrs;
	}

	/** Page URL parameter rules into the client config, once (useScript() concatenates lists of a repeated config). */
	public function useParams(RenderContext $ctx): void
	{
		if ($ctx->get(self::BAG . '.params') !== true) {
			$ctx->put(self::BAG . '.params', true);
			$ctx->useScript('events', ['params' => $this->page($ctx)['rules']]);
		}
	}

	/** The page passes visit parameters to some links. */
	public function forwards(RenderContext $ctx): bool
	{
		$r = $this->page($ctx)['rules'];
		return $r['internal'] || $r['external'];
	}

	/**
	 * Build one place of use; null — the action is not defined (Components reports it).
	 *
	 * @return array{action: array, result: array}|null
	 */
	public function place(RenderContext $ctx, array $node, string $id): ?array
	{
		$action = $this->action($ctx, $id);
		if ($action === null) {
			return null;
		}
		$nodeId = (string) ($node['id'] ?? '');
		$place = [
			'node.id' => $nodeId,
			'node.name' => (string) ($node['name'] ?? ''),
			'node.type' => (string) ($node['type'] ?? ''),
			'node.role' => (string) ($node['role'] ?? ''),
			'node.tag' => (string) ($node['tag'] ?? ''),
			'action.id' => $id,
			'action.name' => (string) ($action['name'] ?? ''),
			'action.type' => (string) ($action['type'] ?? ''),
			'placement' => $nodeId . ':' . $id,
		];
		return ['action' => $action, 'result' => $this->builder->build($action, $this->page($ctx)['bc']->at($place))];
	}

	/** The action of the page by id, a shared one expanded ({ref} + overrides); null — not defined or its shared action is missing. */
	public function action(RenderContext $ctx, string $id): ?array
	{
		$entry = $ctx->state->doc['actions'][$id] ?? null;
		if (!is_array($entry)) {
			return null;
		}
		$a = $this->expanded($ctx, $id);
		if ($a === null) {
			$ctx->addIssue(Issues::error('trl_actions_missing_resource', "Action {$id}: the shared action {$entry['ref']} does not exist, is not an action or belongs to another project.", self::path($id, 'ref')));
		}
		return $a;
	}

	/**
	 * A document entry with its shared action expanded (fields of the entry override it); null — the shared action is missing.
	 *
	 * @param callable(string): mixed $resource
	 */
	public static function expand(array $entry, callable $resource): ?array
	{
		if (!is_string($entry['ref'] ?? null)) {
			return $entry;
		}
		$payload = $resource($entry['ref']);
		if (!is_array($payload)) {
			return null;
		}
		$own = $entry;
		unset($own['ref']);
		return array_replace($payload, $own);
	}

	/** @return array{bc: BuildContext, rules: array} */
	private function page(RenderContext $ctx): array
	{
		$p = $ctx->get(self::BAG);
		if (is_array($p)) {
			return $p;
		}
		$doc = $ctx->state->doc;
		$fixed = ResolveResult::fixed($ctx->state, 'actions');
		$setting = $doc['settings'][UrlParams::SETTING] ?? null;
		$res = fn (string $rid): mixed => $this->resources->payload($ctx, $rid, 'url_params');
		if (is_array($fixed['url_params'] ?? null)) {
			$rules = $fixed['url_params'];
		} else {
			if (is_array($setting) && is_string($setting['ref'] ?? null) && $res($setting['ref']) === null) {
				$ctx->addIssue(Issues::warning('trl_actions_missing_resource', "URL parameter rules name {$setting['ref']}, which is not a url_params resource of the project: the base rules are used.", '/settings/' . JsonPointer::escape(UrlParams::SETTING) . '/ref'));
			}
			$rules = $this->params->page($setting, $res);
		}
		// one query for every landing the page may link to
		$ids = array_column(LinkGraph::workingTargets($doc), 'to');
		foreach (is_array($fixed['lists'] ?? null) ? $fixed['lists'] : [] as $items) {
			foreach ((array) $items as $it) {
				if (is_string($it['landing'] ?? null)) {
					$ids[] = $it['landing'];
				}
			}
		}
		$this->landings->prefetch($ids);
		$bc = new BuildContext(
			is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [],
			fn (string $id): ?array => $this->landings->get($id),
			$ctx->options->projectId,
			$this->kit !== null ? fn (array $node, bool $require): ?string => $this->kit->elementId($node, $ctx, $require) : null,
			[],
			$this->buildDefaults(),
			ResolveResult::removedNodes($ctx->state),
		);
		$p = ['bc' => $bc, 'rules' => $rules];
		$ctx->put(self::BAG, $p);
		return $p;
	}

	/** Builder defaults: open mode per type, map provider, rule for unpublished targets. */
	private function buildDefaults(): array
	{
		$get = fn (string $k, mixed $f): mixed => $this->defaults !== null && $this->defaults->has($k) ? $this->defaults->get($k) : $f;
		return [
			'open' => (array) $get('actions.open', []),
			'map_provider' => (string) $get('actions.map_provider', 'google'),
			'if_unpublished' => (string) $get('actions.if_unpublished', 'fallback'),
		];
	}

	/**
	 * Nodes of the page that show / hide / toggle actions of its nodes target (resolved from each node), once per render.
	 *
	 * @return array<string, true>
	 */
	private function targets(RenderContext $ctx): array
	{
		$t = $ctx->get(self::BAG . '.targets');
		if (is_array($t)) {
			return $t;
		}
		$t = [];
		$nodes = is_array($ctx->state->doc['tree']['nodes'] ?? null) ? $ctx->state->doc['tree']['nodes'] : [];
		$removed = ResolveResult::removedNodes($ctx->state);
		foreach ($nodes as $nid => $n) {
			foreach (self::ids(is_array($n) ? ($n['actions'] ?? []) : []) as $aid) {
				$a = $this->expanded($ctx, $aid);
				if (is_array($a) && in_array($a['type'] ?? null, ['show', 'hide', 'toggle'], true) && is_string($a['target'] ?? null)) {
					$id = LibraryExpander::resolveRef($nodes, (string) $nid, $a['target'], $removed);
					if ($id !== null && !array_key_exists($id, $removed)) {
						$t[$id] = true;
					}
				}
			}
		}
		$ctx->put(self::BAG . '.targets', $t);
		return $t;
	}

	/**
	 * A node whose actions include client steps (show / hide / toggle / set_var) runs them as a chain: a navigation
	 * action (its type gives a link) may be only one and the last — the page is left after it (trl_actions_chain).
	 *
	 * @param list<string> $ids
	 */
	private function chain(RenderContext $ctx, string $nodeId, array $ids): bool
	{
		$types = [];
		foreach ($ids as $id) {
			$a = $this->expanded($ctx, $id);
			$types[$id] = is_array($a) && is_string($a['type'] ?? null) ? $a['type'] : '';
		}
		if (array_intersect($types, ActionTypes::CLIENT_STEPS) === []) {
			return false;
		}
		$links = array_keys(array_filter($types, fn (string $type): bool => ($this->types?->get($type)['link'] ?? false) === true));
		$path = '/tree/nodes/' . JsonPointer::escape($nodeId) . '/actions';
		if (count($links) > 1) {
			$ctx->addIssue(Issues::error('trl_actions_chain', "Node {$nodeId}: actions " . implode(', ', $links) . ' all lead to an address; a chain with show / hide / toggle / set_var may have only one navigation action, the last one.', $path, $nodeId));
		} elseif ($links !== [] && $links[0] !== array_key_last($types)) {
			$ctx->addIssue(Issues::error('trl_actions_chain', "Node {$nodeId}: the navigation action {$links[0]} must be the last in node.actions — the actions after it would not run once the page is left.", $path, $nodeId));
		}
		return true;
	}

	/** An action of the page expanded (shared action), quietly (action() reports a missing shared action); memoized per render. */
	private function expanded(RenderContext $ctx, string $id): ?array
	{
		$memo = $ctx->get(self::BAG . '.expanded');
		$memo = is_array($memo) ? $memo : [];
		if (!array_key_exists($id, $memo)) {
			$entry = $ctx->state->doc['actions'][$id] ?? null;
			$memo[$id] = is_array($entry) ? self::expand($entry, fn (string $rid): mixed => $this->resources->payload($ctx, $rid, 'action')) : null;
			$ctx->put(self::BAG . '.expanded', $memo);
		}
		return $memo[$id];
	}

	/** @return list<string> */
	public static function ids(mixed $list): array
	{
		return is_array($list) ? array_values(array_filter($list, static fn (mixed $v): bool => is_string($v) && $v !== '')) : [];
	}

	private static function path(string $id, ?string $field): string
	{
		return '/actions/' . JsonPointer::escape($id) . ($field !== null && $field !== '' ? '/' . JsonPointer::escape($field) : '');
	}
}
