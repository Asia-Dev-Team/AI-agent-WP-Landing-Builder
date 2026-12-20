<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\DependencyScanner;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Inheritance;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\LibraryExpander;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Run;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Tree;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Variables;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Sources\LiveSources;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Sources\ResolveSources;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Sources\SnapshotSources;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * The Resolver (ResolverInterface):
 * stored document → computed state, in this order:
 *  1. linked library components expanded (LibraryExpander);
 *  2. dependencies collected (DependencyScanner) — before anything is hidden;
 *  3. validity of the landing (`expiry`) and of nodes (`visibility.validity`) — hidden nodes removed;
 *  4. inheritance of `settings` and `tokens` (Inheritance) with sources;
 *  5. variables substituted everywhere except the places that must stay literal (Variables);
 *     nodes holding a value hidden by its validity are removed;
 *  6. computed `variables` maps and the `$computed` block:
 *     { mode, now, next_boundary, expiry, validity: [...], hidden_nodes: {...}, removed_nodes: {...}, pins: {...},
 *     resources: {...}, fixed: {...} } — removed_nodes: every node removed with a hidden one (its subtree included).
 *
 * WORKING reads current data (latest resource revisions unless pinned in `uses.resources.<id>.revision`);
 * VERSION reads only ResolveContext::$snapshot.
 * `$computed.next_boundary` — the nearest future validity boundary of the values in use (for the render cache key
 * and X-Accel-Expires); ResolveResult::nextBoundary() reads it.
 *
 * Extension points (WordPress filters):
 * - trl_resolve_no_substitution (list<string> $patterns) — JSON Pointer patterns ("*" = one segment) where
 *   placeholders stay literal; built in: /variables, /uses, /route, /meta, /expiry, /styles/custom_css,
 *   /tree/nodes/<any>/visibility/validity;
 * - trl_resolve_value_check (list<array> $issues, string $path, mixed $value, mixed $original, ?string $landingId) —
 *   re-check of a value that changed by substitution (e.g. a CSS property by the Style module); an issue of level
 *   "error" removes the value.
 */
final class Resolver implements ResolverInterface
{
	public const NO_SUBSTITUTION_FILTER = Hooks::RESOLVE_NO_SUBSTITUTION;
	public const VALUE_CHECK_FILTER = Hooks::RESOLVE_VALUE_CHECK;

	private const NO_SUBSTITUTION = ['/variables', '/uses', '/route', '/meta', '/expiry', '/format_version', '/$computed', '/styles/custom_css', '/tree/nodes/*/visibility/validity'];

	public const LANDING_EXPIRY_RULES = ['keep', 'unpublish_404', 'unpublish_410', 'redirect', 'publish_version'];

	public function __construct(
		private readonly InheritableRegistry $registry,
		private readonly Defaults $defaults,
		private readonly SchemaRegistry $schemas,
		private readonly ResourceRowsInterface $resources,
		private readonly LandingReaderInterface $landings,
		private readonly ?Container $c = null,
	) {
	}

	public function resolve(array $document, ResolveContext $ctx): ComputedState
	{
		return $this->run($document, $ctx)['state'];
	}

	/**
	 * Only the dependencies (expansion + scan, no substitution): for saving a working copy and for snapshots.
	 *
	 * @return array{dependencies: list<array>, issues: list<array>, used: array<string, array{revision:int, type:string, payload:mixed}>, sources: ResolveSources}
	 */
	public function dependencies(array $document, ResolveContext $ctx): array
	{
		$r = $this->run($document, $ctx, true);
		return ['dependencies' => $r['state']->dependencies, 'issues' => $r['state']->issues, 'used' => $r['sources']->used(), 'sources' => $r['sources']];
	}

	/**
	 * Explain one node: the full set of settings, tokens and variables visible there, each with its source.
	 *
	 * @return array{state: ComputedState, node: array{settings: array, tokens: array, variables: array}|null}
	 */
	public function explainNode(array $document, ResolveContext $ctx, string $nodeId): array
	{
		$r = $this->run($document, $ctx, false, $nodeId);
		return ['state' => $r['state'], 'node' => $r['node']];
	}

	/** Sources for a context: the snapshot in VERSION mode, live data otherwise. */
	public function sources(ResolveContext $ctx): ResolveSources
	{
		if ($ctx->mode === ResolveContext::VERSION && is_array($ctx->snapshot)) {
			return new SnapshotSources($ctx->snapshot, $this->registry);
		}
		$projectId = $ctx->projectId;
		if ($projectId === null && $ctx->landingId !== null) {
			$projectId = $this->landings->landing($ctx->landingId)['project_id'] ?? null;
		}
		$projects = $this->c !== null && $this->c->has(ProjectStoreInterface::class) ? $this->c->get(ProjectStoreInterface::class) : null;
		return new LiveSources($this->registry, $this->defaults, $this->resources, $this->landings, $projectId, $projects);
	}

	/** @return array{state: ComputedState, sources: ResolveSources, node: ?array} */
	private function run(array $doc, ResolveContext $ctx, bool $depsOnly = false, ?string $explainNode = null): array
	{
		$sources = $this->sources($ctx);
		$run = new Run(
			$sources,
			$ctx->now(),
			$ctx->landingId,
			$this->limit('data.variable_depth_limit', 32),
			$this->limit('data.library_depth_limit', 8),
			$this->limit('components.max_nodes', 5000),
		);
		if ($ctx->mode === ResolveContext::VERSION && !is_array($ctx->snapshot)) {
			$run->warning('trl_data_snapshot_missing', 'A version is resolved without its snapshot: current data and the pinned revisions are used.', null);
			foreach ($ctx->pins as $rid => $rev) {
				$run->pins[(string) $rid] = (int) $rev;
			}
		}
		foreach ((is_array($doc['uses']['resources'] ?? null) ? $doc['uses']['resources'] : []) as $rid => $entry) {
			if (is_array($entry) && isset($entry['revision']) && is_int($entry['revision'])) {
				$run->pins[(string) $rid] = $entry['revision'];
			}
		}

		// 1. linked components
		$nodes = is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [];
		$nodes = (new LibraryExpander())->expand($nodes, $run);
		$doc['tree'] = (is_array($doc['tree'] ?? null) ? $doc['tree'] : []);
		$doc['tree']['nodes'] = $nodes;

		// 2. dependencies
		$deps = (new DependencyScanner())->scan($doc, $run, $ctx->landingId);
		if ($depsOnly) {
			return ['state' => new ComputedState($doc, [], $deps, $run->issues), 'sources' => $sources, 'node' => null];
		}

		// 3. validity of the landing and of nodes
		$expiry = $this->landingExpiry($doc, $run);
		$root = is_string($doc['tree']['root'] ?? null) ? $doc['tree']['root'] : null;
		$validity = $this->nodeValidity($doc, $run);
		$doc = $this->removeHidden($doc, $root, $run);

		// 4. inheritance
		$tree = Tree::of($doc['tree']['nodes'], $root);
		$inheritance = new Inheritance($this->registry, $this->schemas);
		$inheritance->levels($doc, $run);
		$doc = $inheritance->apply($doc, $tree, $run);

		// 5. variables
		$vars = new Variables($run, $this->mediaLookup(), $this->valueCheck($ctx->landingId));
		$vars->define($inheritance->levels, $doc['tree']['nodes'], $tree);
		$vars->system($this->systemValues($doc, $ctx, $sources), $this->titleTemplate($doc));
		$patterns = apply_filters(self::NO_SUBSTITUTION_FILTER, self::NO_SUBSTITUTION);
		$vars->skip(is_array($patterns) ? array_values(array_filter($patterns, 'is_string')) : self::NO_SUBSTITUTION);
		$doc = $vars->substituteDocument($doc);
		if ($run->hide !== []) {
			$doc = $this->removeHidden($doc, $root, $run);
			$tree = Tree::of($doc['tree']['nodes'], $root);
		}

		// 6. computed variables and $computed
		$maps = $vars->computedMaps();
		$doc['variables'] = $maps['landing'];
		foreach ($doc['tree']['nodes'] as $id => $node) {
			if (is_array($node)) {
				$doc['tree']['nodes'][$id]['variables'] = $maps['nodes'][(string) $id] ?? [];
			}
		}
		$pins = [];
		foreach ($run->pins as $rid => $rev) {
			$pins[$rid] = $rev;
		}
		$used = [];
		foreach ($sources->used() as $rid => $u) {
			$used[$rid] = ['type' => $u['type'], 'revision' => $u['revision']];
		}
		$doc['$computed'] = [
			'mode' => $sources->mode(),
			'now' => Validity::iso($run->now),
			'next_boundary' => Validity::iso($run->next),
			'expiry' => $expiry,
			'validity' => [...$validity, ...$vars->statuses()],
			'hidden_nodes' => $run->hidden,
			'removed_nodes' => $run->removed,
			'pins' => $pins,
			'resources' => $used,
			'fixed' => $sources->fixed(),
		];

		$node = null;
		if ($explainNode !== null && isset($doc['tree']['nodes'][$explainNode])) {
			$settings = [];
			foreach ($inheritance->nodeSettings[$explainNode] ?? [] as $k => $e) {
				$settings[$k] = ['value' => $e['value'], 'source' => Inheritance::source($e, 'node', $explainNode)];
			}
			$node = ['settings' => $settings, 'tokens' => $inheritance->effectiveTokens($explainNode, $tree), 'variables' => $vars->effectiveAt($explainNode)];
		}
		ksort($run->sources);
		return ['state' => new ComputedState($doc, $run->sources, $deps, $run->issues), 'sources' => $sources, 'node' => $node];
	}

	/** Landing `expiry`: status, nearest boundary; the rule itself is applied by Routing and Lifecycle. */
	private function landingExpiry(array $doc, Run $run): array
	{
		$e = is_array($doc['expiry'] ?? null) ? $doc['expiry'] : [];
		$w = Validity::evaluate($e, $run->now, $run->input->timezone(), 'keep');
		foreach ($w['problems'] as $p) {
			$run->warning('trl_data_validity_invalid', $p['message'], '/expiry' . $p['path']);
		}
		$run->boundary($w['next']);
		$rule = is_string($e['on_expire'] ?? null) ? $e['on_expire'] : null;
		if ($w['status'] === Validity::EXPIRED) {
			$run->warning('trl_data_landing_expired', 'The landing is past its end date (expiry.to ' . Validity::iso($w['to']) . ')' . ($rule !== null && $rule !== 'keep' ? "; rule \"{$rule}\" applies to the published page." : '.'), '/expiry/to');
		} elseif ($w['status'] === Validity::PENDING) {
			$run->info('trl_data_landing_pending', 'The landing starts at ' . Validity::iso($w['from']) . '.', '/expiry/from');
		}
		return [
			'status' => $w['status'],
			'from' => Validity::iso($w['from']),
			'to' => Validity::iso($w['to']),
			'tz' => $w['tz'],
			'on_expire' => $rule,
			'replacement' => $e['replacement'] ?? null,
			'redirect_status' => $e['redirect_status'] ?? null,
			'next_boundary' => Validity::iso($w['next']),
		];
	}

	/**
	 * Node windows `visibility.validity` {from, to, tz, on_expire: hide (default) | keep | fallback, fallback: node id}:
	 * outside the window the node is hidden (keep — stays with a warning; fallback — the node `fallback` is shown
	 * instead: its `visibility.hidden` becomes false).
	 *
	 * @return list<array> statuses for $computed.validity
	 */
	private function nodeValidity(array &$doc, Run $run): array
	{
		$out = [];
		foreach ($doc['tree']['nodes'] as $id => $node) {
			$v = is_array($node) ? ($node['visibility']['validity'] ?? null) : null;
			if (!is_array($v) || $v === []) {
				continue;
			}
			$id = (string) $id;
			$path = '/tree/nodes/' . JsonPointer::escape($id) . '/visibility/validity';
			$w = Validity::evaluate($v, $run->now, $run->input->timezone(), Validity::HIDE);
			foreach ($w['problems'] as $p) {
				$run->warning('trl_data_validity_invalid', $p['message'], $path . $p['path']);
			}
			$run->boundary($w['next']);
			$applied = 'shown';
			if ($w['status'] !== Validity::ACTIVE) {
				$when = $w['status'] === Validity::PENDING ? 'not started yet' : 'expired';
				if ($w['rule'] === Validity::KEEP) {
					$applied = 'kept';
					if ($w['status'] === Validity::EXPIRED) {
						$run->warning('trl_data_node_expired', "Node {$id} is expired (to " . Validity::iso($w['to']) . ') and still shown (rule "keep").', $path);
					}
				} else {
					$applied = 'hidden';
					$run->hide[$id] = true;
					$run->hidden[$id] = ['reason' => 'validity_' . $w['status'], 'path' => $path];
					$run->info('trl_data_node_hidden', "Node {$id} is {$when}: hidden.", $path);
					if ($w['rule'] === Validity::FALLBACK) {
						$fb = $w['fallback'];
						if (is_string($fb) && is_array($doc['tree']['nodes'][$fb] ?? null)) {
							$applied = 'fallback';
							$doc['tree']['nodes'][$fb]['visibility'] = (is_array($doc['tree']['nodes'][$fb]['visibility'] ?? null) ? $doc['tree']['nodes'][$fb]['visibility'] : []);
							$doc['tree']['nodes'][$fb]['visibility']['hidden'] = false;
						} else {
							$run->error('trl_data_fallback_missing', "Node {$id} is {$when} and its rule is \"fallback\", but the fallback node does not exist.", $path . '/fallback');
						}
					}
				}
			}
			$out[] = [
				'kind' => 'node', 'name' => null, 'node_id' => $id, 'path' => $path, 'entity_id' => $run->landingId, 'origin' => null,
				'status' => $w['status'], 'rule' => $w['rule'], 'applied' => $applied,
				'from' => Validity::iso($w['from']), 'to' => Validity::iso($w['to']), 'tz' => $w['tz'],
			];
		}
		return $out;
	}

	/** Remove the nodes marked to hide with their subtrees, and their ids from parents' children. */
	private function removeHidden(array $doc, ?string $root, Run $run): array
	{
		if ($run->hide === []) {
			return $doc;
		}
		$nodes = $doc['tree']['nodes'];
		$tree = Tree::of($nodes, $root);
		$remove = [];
		foreach (array_keys($run->hide) as $id) {
			if (isset($nodes[$id])) {
				foreach ($tree->subtree((string) $id) as $n) {
					$remove[$n] = true;
					$run->removed[$n] ??= (string) $id;
				}
			}
		}
		$run->hide = [];
		if ($root !== null && isset($remove[$root])) {
			$run->warning('trl_data_root_hidden', 'The root node is hidden by a validity rule: the page has no content.', '/tree/root');
		}
		foreach (array_keys($remove) as $id) {
			unset($nodes[$id]);
		}
		foreach ($nodes as $id => $node) {
			if (is_array($node) && is_array($node['children'] ?? null)) {
				$nodes[$id]['children'] = array_values(array_filter($node['children'], static fn (mixed $c): bool => !is_string($c) || !isset($remove[$c])));
			}
		}
		$doc['tree']['nodes'] = $nodes;
		return $doc;
	}

	/** page.* and project.* */
	private function systemValues(array $doc, ResolveContext $ctx, ResolveSources $sources): array
	{
		$path = is_string($doc['route']['path'] ?? null) ? $doc['route']['path'] : '';
		if ($path !== '' && $this->c !== null && $this->c->has(RouteServiceInterface::class)) {
			try {
				$path = $this->c->get(RouteServiceInterface::class)->normalize($path);
			} catch (\Throwable) {
				// keep the stored path
			}
		}
		$meta = is_array($doc['meta'] ?? null) ? $doc['meta'] : [];
		$project = $sources->project();
		return [
			'page.url' => $path !== '' ? home_url($path) : '',
			'page.path' => $path,
			'page.lang' => (string) ($meta['lang'] ?? ''),
			'page.region' => (string) ($meta['region'] ?? ''),
			'page.locale' => (string) ($meta['locale'] ?? ''),
			'page.id' => (string) ($ctx->landingId ?? ''),
			'project.name' => (string) ($project['name'] ?? ''),
			'project.id' => (string) ($project['id'] ?? ($ctx->projectId ?? '')),
		];
	}

	private function titleTemplate(array $doc): ?string
	{
		$t = $doc['seo']['title'] ?? null;
		if (is_string($t) && $t !== '') {
			return $t;
		}
		$n = $doc['meta']['name'] ?? null;
		return is_string($n) ? $n : null;
	}

	private function mediaLookup(): ?callable
	{
		if ($this->c === null || !$this->c->has(MediaServiceInterface::class)) {
			return null;
		}
		$media = $this->c->get(MediaServiceInterface::class);
		return static fn (array $ref): ?array => $media->attachment((int) $ref['attachment']);
	}

	private function valueCheck(?string $landingId): ?callable
	{
		if (!has_filter(self::VALUE_CHECK_FILTER)) {
			return null;
		}
		return static function (string $path, mixed $value, mixed $original) use ($landingId): array {
			$r = apply_filters(self::VALUE_CHECK_FILTER, [], $path, $value, $original, $landingId);
			return is_array($r) ? array_values(array_filter($r, 'is_array')) : [];
		};
	}

	private function limit(string $key, int $fallback): int
	{
		return $this->defaults->has($key) ? max(1, (int) $this->defaults->get($key)) : $fallback;
	}
}
