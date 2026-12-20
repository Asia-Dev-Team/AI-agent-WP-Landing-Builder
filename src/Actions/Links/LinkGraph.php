<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Links;

use AsiaDevTeam\LandingBuilder\Actions\ActionsSchemas;
use AsiaDevTeam\LandingBuilder\Actions\ActionsSnapshot;
use AsiaDevTeam\LandingBuilder\Actions\PageActions;
use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;

/**
 * Graph of internal links of the published versions (table trl_links): rewritten on publication (the publish
 * hook of the module — inside the publish transaction, only the module table), cleared when a landing is taken down
 * or deleted. Reports for the API: map, landings without incoming links, broken links (published graph or working
 * copies), pages whose fixed lists changed since publication, links of one landing; landings that link to a landing
 * (Hooks::REFERRING_LANDINGS — targeted cache invalidation).
 *
 * Edge kinds: manual (actions of nodes to landings, links.related), nav (parent, children, siblings, navigation
 * collections), catalog (groups, other collections), auto (linking rules), breadcrumb.
 */
final class LinkGraph
{
	/** Landings read by a report at most (more — "truncated": true). */
	public const MAX_LANDINGS = 5000;

	public function __construct(
		private readonly LinkStore $store,
		private readonly LinkSources $sources,
		private readonly LandingInfo $info,
		private readonly ActionsSnapshot $snapshot,
		private readonly ?LandingStoreInterface $landings,
		private readonly ?VersionReaderInterface $versions,
	) {
	}

	public function onPublish(array $landing, array $version): void
	{
		$snapshot = is_array($version['snapshot'] ?? null) ? $version['snapshot'] : [];
		$id = (string) $landing['id'];
		$doc = $snapshot === [] ? [] : $this->snapshot->computed(is_array($snapshot['document'] ?? null) ? $snapshot['document'] : [], $id, (string) ($landing['project_id'] ?? ''), $snapshot);
		$fixed = is_array($snapshot['fixed']['actions']['lists'] ?? null) ? $snapshot['fixed']['actions']['lists'] : [];
		$resources = is_array($snapshot['resources'] ?? null) ? $snapshot['resources'] : [];
		$this->store->replaceFrom($id, self::edges($doc, $fixed, static function (string $rid, string $type) use ($resources): mixed {
			return ($resources[$rid]['type'] ?? null) === $type ? ($resources[$rid]['payload'] ?? null) : null;
		}, $id));
	}

	public function forget(string $landingId): void
	{
		$this->store->deleteFrom($landingId);
	}

	/** Landings whose published pages link to the landing (Hooks::REFERRING_LANDINGS). @return list<string> */
	public function referring(string $landingId): array
	{
		return array_values(array_unique(array_diff(array_column($this->store->rows([$landingId], 'to_landing')['rows'], 'from'), [$landingId])));
	}

	/**
	 * Links a page shows to other landings: visible nodes only (a hidden node hides its subtree).
	 *
	 * @param array<string, list<array>> $lists fixed lists of the version (source key => items)
	 * @param callable(string, string): mixed $resource payload of a resource held by the version (id, type)
	 * @return list<array{to:string, node:string, anchor:?string, attrs:?array, kind:string}>
	 */
	public static function edges(array $doc, array $lists, callable $resource, string $selfId): array
	{
		$out = [];
		$add = static function (mixed $to, string $node, ?string $anchor, ?array $attrs, string $kind) use (&$out, $selfId): void {
			if (is_string($to) && $to !== '' && $to !== $selfId) {
				$out[$to . '|' . $node . '|' . $kind] = ['to' => $to, 'node' => $node, 'anchor' => $anchor, 'attrs' => $attrs, 'kind' => $kind];
			}
		};
		$actions = is_array($doc['actions'] ?? null) ? $doc['actions'] : [];
		$links = is_array($doc['links'] ?? null) ? $doc['links'] : [];
		$nodes = is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [];
		foreach (self::visible($nodes, is_string($doc['tree']['root'] ?? null) ? $doc['tree']['root'] : null) as $id) {
			$n = $nodes[$id];
			$text = is_string($n['content']['text'] ?? null) ? $n['content']['text'] : (is_string($n['name'] ?? null) ? $n['name'] : null);
			foreach (PageActions::ids($n['actions'] ?? []) as $aid) {
				$a = is_array($actions[$aid] ?? null) ? PageActions::expand($actions[$aid], static fn (string $rid): mixed => $resource($rid, 'action')) : null;
				if (($a['type'] ?? null) === 'internal' && is_string($a['landing'] ?? null)) {
					$attrs = array_filter(['rel' => $a['attrs']['rel'] ?? null, 'open' => $a['open'] ?? null, 'action' => $aid]);
					$add($a['landing'], $id, $text, $attrs, 'manual');
				}
			}
			if (($n['type'] ?? null) !== LinksType::TYPE) {
				continue;
			}
			$props = is_array($n['props'] ?? null) ? $n['props'] : [];
			$key = LinksType::sourceKey($props);
			$items = match (true) {
				$key === 'parent' => is_string($links['parent'] ?? null) ? [['landing' => $links['parent']]] : [],
				$key === 'related' => (array) ($links['related'] ?? []),
				$key === 'breadcrumbs' && !empty($doc['seo']['breadcrumbs']) => [],
				$key !== null => (array) ($lists[$key] ?? []),
				default => [],
			};
			$collection = $key !== null && str_starts_with($key, 'collection:') ? $resource(substr($key, 11), LinkSources::COLLECTION) : null;
			$kind = match (true) {
				$key === 'related' => 'manual',
				$key === 'auto' => 'auto',
				$key === 'breadcrumbs' => 'breadcrumb',
				in_array($key, ['parent', 'children', 'siblings'], true), ($collection['kind'] ?? null) === 'nav' => 'nav',
				default => 'catalog',
			};
			foreach (is_int($props['limit'] ?? null) ? array_slice($items, 0, $props['limit']) : $items as $it) {
				if (is_array($it)) {
					$add($it['landing'] ?? null, $id, is_string($it['anchor'] ?? null) ? $it['anchor'] : null, is_array($it['attrs'] ?? null) ? $it['attrs'] : null, $kind);
				}
			}
		}
		foreach ((array) ($doc['seo']['breadcrumbs'] ?? []) as $b) {
			if (is_array($b)) {
				$add($b['landing_id'] ?? null, '', is_string($b['name'] ?? null) ? $b['name'] : null, null, 'breadcrumb');
			}
		}
		return array_values($out);
	}

	/** Ids of the nodes that are shown: from the root, a hidden node skips its subtree. @return list<string> */
	private static function visible(array $nodes, ?string $root): array
	{
		if ($root === null || !isset($nodes[$root])) {
			return array_keys(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['visibility']['hidden'] ?? false) !== true));
		}
		$out = [];
		$stack = [$root];
		$seen = [];
		while ($stack !== []) {
			$id = array_pop($stack);
			$n = $nodes[$id] ?? null;
			if (!is_array($n) || isset($seen[$id]) || ($n['visibility']['hidden'] ?? false) === true) {
				continue;
			}
			$seen[$id] = true;
			$out[] = (string) $id;
			foreach (array_reverse(array_values(array_filter((array) ($n['children'] ?? []), 'is_string'))) as $c) {
				$stack[] = $c;
			}
		}
		return $out;
	}

	/**
	 * Landings a working copy refers to (actions — shared ones expanded, links, seo breadcrumbs).
	 *
	 * @param (callable(string): mixed)|null $actionResource payload of a shared action
	 * @return list<array{to:string, path:string}>
	 */
	public static function workingTargets(array $doc, ?callable $actionResource = null): array
	{
		$out = [];
		$walk = static function (mixed $v, string $path) use (&$walk, &$out): void {
			if (is_string($v) && preg_match('/' . ActionsSchemas::LND_ID . '/D', $v) === 1) {
				$out[] = ['to' => $v, 'path' => $path];
			} elseif (is_array($v)) {
				foreach ($v as $k => $item) {
					$walk($item, $path . '/' . JsonPointer::escape((string) $k));
				}
			}
		};
		foreach (['actions', 'links', 'seo'] as $section) {
			$walk($doc[$section] ?? null, '/' . $section);
		}
		if ($actionResource !== null) {
			foreach (is_array($doc['actions'] ?? null) ? $doc['actions'] : [] as $id => $a) {
				if (is_array($a) && is_string($a['ref'] ?? null) && !isset($a['landing'])) {
					$p = $actionResource($a['ref']);
					if (is_array($p) && is_string($p['landing'] ?? null)) {
						$out[] = ['to' => $p['landing'], 'path' => '/actions/' . JsonPointer::escape((string) $id) . '/ref'];
					}
				}
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------ reports

	/** @return array{landings: list<array>, edges: list<array>, truncated: bool} */
	public function map(?string $projectId): array
	{
		[$published, $cut] = $this->publishedLandings($projectId, true);
		$rows = $this->store->rows(array_keys($published));
		return ['landings' => array_values($published), 'edges' => $rows['rows'], 'truncated' => $cut || $rows['truncated']];
	}

	/** Published landings no other published landing links to. @return array{items: list<array>, truncated: bool} */
	public function orphans(?string $projectId): array
	{
		[$published, $cut] = $this->publishedLandings($projectId, true);
		$rows = $this->store->rows(array_keys($published), 'to_landing');
		$incoming = [];
		foreach ($rows['rows'] as $r) {
			if ($r['from'] !== $r['to'] && isset($published[$r['from']])) {
				$incoming[$r['to']] = true;
			}
		}
		return ['items' => array_values(array_filter($published, static fn (array $l): bool => !isset($incoming[$l['id']]))), 'truncated' => $cut || $rows['truncated']];
	}

	/**
	 * Broken links: to landings that do not exist or are not published.
	 *
	 * @param (callable(string): mixed)|null $actionResource payload of a shared action (working copies)
	 * @return array{items: list<array{from:string, to:string, node:?string, path:?string, kind:?string, reason:string}>, truncated: bool}
	 */
	public function broken(string $scope, ?string $projectId, ?callable $actionResource = null): array
	{
		$out = [];
		if ($scope === 'working') {
			$cut = $this->eachLanding($projectId, null, true, function (array $l) use (&$out, $actionResource): void {
				$targets = self::workingTargets(is_array($l['document'] ?? null) ? $l['document'] : [], $actionResource);
				$this->info->prefetch(array_column($targets, 'to'));
				foreach ($targets as $t) {
					$reason = $this->info->problem($t['to']);
					if ($reason !== null) {
						$out[] = ['from' => (string) $l['id'], 'to' => $t['to'], 'node' => null, 'path' => $t['path'], 'kind' => null, 'reason' => $reason];
					}
				}
			});
			return ['items' => $out, 'truncated' => $cut];
		}
		[$published, $cut] = $this->publishedLandings($projectId, false);
		$rows = $this->store->rows(array_keys($published));
		$this->info->prefetch(array_column($rows['rows'], 'to'));
		foreach ($rows['rows'] as $r) {
			$reason = $this->info->problem($r['to']);
			if ($reason !== null) {
				$out[] = ['from' => $r['from'], 'to' => $r['to'], 'node' => $r['node'], 'path' => null, 'kind' => $r['kind'], 'reason' => $reason];
			}
		}
		return ['items' => $out, 'truncated' => $cut || $rows['truncated']];
	}

	/**
	 * Published pages whose fixed lists (collections, groups, children, rules) differ from what they would show now.
	 *
	 * @return array{items: list<array{landing_id:string, version_id:string, changed:list<array{source:string, published:int, now:int}>}>, truncated: bool}
	 */
	public function stale(?string $projectId): array
	{
		$out = [];
		if ($this->versions === null) {
			return ['items' => [], 'truncated' => false];
		}
		$cut = $this->eachLanding($projectId, 'published', false, function (array $l) use (&$out): void {
			$vid = (string) ($l['published_version_id'] ?? '');
			if ($vid === '') {
				return;
			}
			$snap = $this->versions->version($vid)['snapshot'] ?? [];
			$fixed = is_array($snap['fixed']['actions']['lists'] ?? null) ? $snap['fixed']['actions']['lists'] : [];
			if ($fixed === []) {
				return;
			}
			$id = (string) $l['id'];
			$project = (string) $l['project_id'];
			$computed = $this->snapshot->computed(is_array($snap['document'] ?? null) ? $snap['document'] : [], $id, $project, $snap);
			$now = $this->snapshot->lists($id, $project, $computed);
			$changed = [];
			foreach ($fixed as $key => $items) {
				if (self::targets((array) $items) !== self::targets((array) ($now[$key] ?? []))) {
					$changed[] = ['source' => (string) $key, 'published' => count((array) $items), 'now' => count((array) ($now[$key] ?? []))];
				}
			}
			if ($changed !== []) {
				$out[] = ['landing_id' => $id, 'version_id' => $vid, 'changed' => $changed];
			}
		});
		return ['items' => $out, 'truncated' => $cut];
	}

	/** Incoming and outgoing links of a landing; working-copy targets; breadcrumbs from the parent chain. */
	public function ofLanding(array $landing, ?callable $actionResource = null): array
	{
		$id = (string) $landing['id'];
		$doc = is_array($landing['document'] ?? null) ? $landing['document'] : [];
		$links = is_array($doc['links'] ?? null) ? $doc['links'] : [];
		$targets = self::workingTargets($doc, $actionResource);
		$this->info->prefetch(array_column($targets, 'to'));
		$working = [];
		foreach ($targets as $t) {
			$working[] = $t + ['problem' => $this->info->problem($t['to'])];
		}
		$crumbs = [];
		foreach ($this->sources->chain((string) $landing['project_id'], $id, $links, (string) ($landing['name'] ?? '')) as $c) {
			$crumbs[] = ['name' => $c['anchor'] ?? (string) ($this->info->get($c['landing'])['name'] ?? ''), 'landing_id' => $c['landing']];
		}
		return [
			'landing_id' => $id,
			'incoming' => $this->store->rows([$id], 'to_landing')['rows'],
			'outgoing' => $this->store->rows([$id])['rows'],
			'working' => $working,
			'parent' => $links['parent'] ?? null,
			'groups' => $links['groups'] ?? [],
			'breadcrumbs' => $crumbs,
		];
	}

	/**
	 * Published landings of a project (or all), with public URLs when asked.
	 *
	 * @return array{0: array<string, array{id:string, name:string, project_id:string, url:?string}>, 1: bool}
	 */
	private function publishedLandings(?string $projectId, bool $withUrl): array
	{
		$out = [];
		$cut = $this->eachLanding($projectId, 'published', false, function (array $l) use (&$out, $withUrl): void {
			$this->info->remember($l);
			$id = (string) $l['id'];
			$out[$id] = ['id' => $id, 'name' => (string) ($l['name'] ?? ''), 'project_id' => (string) ($l['project_id'] ?? '')] + ($withUrl ? ['url' => $this->info->get($id)['url'] ?? null] : []);
		});
		return [$out, $cut];
	}

	/**
	 * Walk the landings page by page (documents only when asked); true — stopped at MAX_LANDINGS.
	 *
	 * @param callable(array): void $fn
	 */
	public function eachLanding(?string $projectId, ?string $status, bool $withDocument, callable $fn): bool
	{
		if ($this->landings === null) {
			return false;
		}
		$filters = array_filter(['project_id' => $projectId, 'status' => $status], static fn (mixed $v): bool => $v !== null);
		$cols = ['id', 'name', 'project_id', 'status', 'lang', 'published_version_id', 'published_at'];
		if ($withDocument) {
			$cols[] = 'document';
		}
		$offset = 0;
		$per = $withDocument ? 50 : 200;
		do {
			$page = $this->landings->query($filters, $per, $offset, $cols);
			foreach ($page['items'] as $l) {
				$fn($l);
			}
			$offset += $per;
		} while ($offset < (int) $page['total'] && $offset < self::MAX_LANDINGS);
		return (int) $page['total'] > self::MAX_LANDINGS;
	}

	/** @param list<mixed> $items @return list<string> */
	private static function targets(array $items): array
	{
		return array_values(array_map(static fn (mixed $i): string => is_array($i) ? (string) ($i['landing'] ?? ($i['url'] ?? '')) . '|' . (string) ($i['anchor'] ?? '') : '', $items));
	}
}
