<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;

/**
 * GET /expiry/report: expired data, data that ends soon (?days=), data that has not started yet,
 * the components and pages that depend on it, and conflicts between what is shown and the structured data.
 *
 * Validity sites: landing `expiry`; variables of the landing, of nodes and of `variables` resources; node
 * windows `visibility.validity` (also inside `component` resources); timed values {"$value", "$validity"}
 * anywhere. Working copies, published snapshots (what the site shows now) and shared resources.
 * Conflicts: filter `trl_expiry_conflicts` (list<array> $conflicts, array $landing, ComputedState $state) — the
 * SEO module compares the visible values with JSON-LD; without it the list is empty and `conflicts_checked` is false.
 */
final class ExpiryReport
{
	public const CONFLICTS_FILTER = Hooks::EXPIRY_CONFLICTS;

	private const MAX_LANDINGS = 2000;

	public function __construct(
		private readonly Resolver $resolver,
		private readonly LandingReaderInterface $landings,
		private readonly ResourceStore $resources,
		private readonly DependencyService $deps,
		private readonly Defaults $defaults,
	) {
	}

	/**
	 * @param array{days?:int, project?:?string, scope?:string, now?:?\DateTimeImmutable, landing?:?string} $o
	 *        scope: all (default) | working | published | resources
	 */
	public function report(array $o = []): array
	{
		$now = ($o['now'] ?? null) ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$days = (int) ($o['days'] ?? ($this->defaults->has('data.expiry_upcoming_days') ? $this->defaults->get('data.expiry_upcoming_days') : 7));
		$days = max(0, min(366, $days));
		$horizon = $now->modify("+{$days} days");
		$scope = (string) ($o['scope'] ?? 'all');
		$projectFilter = $o['project'] ?? null;
		$landingFilter = $o['landing'] ?? null;
		$tz = $this->defaults->has('data.timezone') ? (string) $this->defaults->get('data.timezone') : 'UTC';

		$items = ['expired' => [], 'upcoming' => [], 'pending' => []];
		$conflicts = [];
		$checkConflicts = has_filter(self::CONFLICTS_FILTER) && in_array($scope, ['all', 'working'], true);
		$projects = [];
		$truncated = false;
		$offset = 0;
		$count = 0;
		do {
			$page = $landingFilter !== null
				? array_values(array_filter([$this->landings->landing($landingFilter)]))
				: $this->landings->landings($projectFilter, 200, $offset);
			foreach ($page as $l) {
				if (++$count > self::MAX_LANDINGS) {
					$truncated = true;
					break 2;
				}
				$projects[$l['project_id']] = true;
				$base = ['landing_id' => $l['id'], 'landing_name' => $l['name']];
				if (in_array($scope, ['all', 'working'], true)) {
					$this->collect($this->sites($l['document']), $l['document'], $base + ['scope' => 'working'], $now, $horizon, $tz, $items);
				}
				if (in_array($scope, ['all', 'published'], true) && $l['published_version_id'] !== null) {
					$v = $this->landings->version($l['published_version_id']);
					$sdoc = is_array($v['snapshot']['document'] ?? null) ? $v['snapshot']['document'] : [];
					$stz = is_string($v['snapshot']['resolved_context']['timezone'] ?? null) ? $v['snapshot']['resolved_context']['timezone'] : $tz;
					$this->collect($this->sites($sdoc), $sdoc, $base + ['scope' => 'published', 'version_id' => $l['published_version_id']], $now, $horizon, $stz, $items);
					foreach ((array) ($v['snapshot']['resources'] ?? []) as $rid => $r) {
						if (is_array($r) && in_array($r['type'] ?? null, ['variables', 'component'], true)) {
							$this->collect($this->resourceSites($r['payload'] ?? null), $sdoc, $base + ['scope' => 'published', 'version_id' => $l['published_version_id'], 'resource_id' => (string) $rid, 'resource_revision' => $r['revision'] ?? null], $now, $horizon, $stz, $items);
						}
					}
				}
				if ($checkConflicts) {
					$state = $this->resolver->resolve($l['document'], new ResolveContext($l['id'], $l['project_id'], ResolveContext::WORKING, [], $now));
					foreach ((array) apply_filters(self::CONFLICTS_FILTER, [], $l, $state) as $c) {
						if (is_array($c)) {
							$conflicts[] = $c + ['landing_id' => $l['id']];
						}
					}
				}
			}
			$offset += 200;
		} while ($landingFilter === null && count($page) === 200);

		if (in_array($scope, ['all', 'resources'], true)) {
			$projectIds = $projectFilter !== null ? [$projectFilter] : array_keys($projects);
			foreach ($projectIds as $pid) {
				foreach (['variables', 'component'] as $type) {
					foreach ($this->resources->listByProject((string) $pid, $type) as $res) {
						$sites = $this->resourceSites($res['payload']);
						if ($sites === []) {
							continue;
						}
						$dependents = $this->deps->dependents('resource', $res['id']);
						$landingIds = array_values(array_unique(array_merge(
							array_column($dependents['working'], 'landing_id'),
							array_column(array_filter($dependents['published'], static fn (array $p): bool => $p['current']), 'landing_id'),
						)));
						$this->collect($sites, $res['payload'], ['scope' => 'resource', 'resource_id' => $res['id'], 'resource_key' => $res['key'], 'resource_type' => $type, 'project_id' => $pid, 'landings' => $landingIds], $now, $horizon, $tz, $items);
					}
				}
			}
		}
		foreach ($items as &$list) {
			usort($list, static fn (array $a, array $b): int => strcmp((string) ($a['to'] ?? $a['from'] ?? ''), (string) ($b['to'] ?? $b['from'] ?? '')));
		}
		unset($list);
		return [
			'now' => Validity::iso($now),
			'days' => $days,
			'horizon' => Validity::iso($horizon),
			'counts' => ['expired' => count($items['expired']), 'upcoming' => count($items['upcoming']), 'pending' => count($items['pending']), 'conflicts' => count($conflicts)],
			'expired' => $items['expired'],
			'upcoming' => $items['upcoming'],
			'pending' => $items['pending'],
			'conflicts' => $conflicts,
			'conflicts_checked' => $checkConflicts,
			'truncated' => $truncated,
		];
	}

	/**
	 * Validity sites of a landing document.
	 *
	 * @return list<array{kind:string, path:string, validity:array, name?:string, node_id?:string, landing_rule?:bool}>
	 */
	public function sites(array $doc): array
	{
		$out = [];
		$e = is_array($doc['expiry'] ?? null) ? $doc['expiry'] : [];
		if (($e['from'] ?? null) !== null || ($e['to'] ?? null) !== null) {
			$out[] = ['kind' => 'landing', 'path' => '/expiry', 'validity' => $e, 'landing_rule' => true];
		}
		foreach (is_array($doc['variables'] ?? null) ? $doc['variables'] : [] as $name => $def) {
			if (is_array($def['validity'] ?? null) && $def['validity'] !== []) {
				$out[] = ['kind' => 'variable', 'name' => (string) $name, 'path' => '/variables/' . JsonPointer::escape((string) $name) . '/validity', 'validity' => $def['validity']];
			}
		}
		foreach (is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [] as $id => $node) {
			if (!is_array($node)) {
				continue;
			}
			$prefix = '/tree/nodes/' . JsonPointer::escape((string) $id);
			foreach (is_array($node['variables'] ?? null) ? $node['variables'] : [] as $name => $def) {
				if (is_array($def['validity'] ?? null) && $def['validity'] !== []) {
					$out[] = ['kind' => 'variable', 'name' => (string) $name, 'node_id' => (string) $id, 'path' => $prefix . '/variables/' . JsonPointer::escape((string) $name) . '/validity', 'validity' => $def['validity']];
				}
			}
			$v = $node['visibility']['validity'] ?? null;
			if (is_array($v) && $v !== []) {
				$out[] = ['kind' => 'node', 'node_id' => (string) $id, 'path' => $prefix . '/visibility/validity', 'validity' => $v];
			}
		}
		$this->timed($doc, '', $out, ['variables' => true, 'expiry' => true, 'uses' => true]);
		return $out;
	}

	/** Sites in a resource payload (variables, component nodes, timed values). */
	public function resourceSites(mixed $payload): array
	{
		if (!is_array($payload)) {
			return [];
		}
		$out = [];
		foreach (is_array($payload['variables'] ?? null) ? $payload['variables'] : [] as $name => $def) {
			if (is_array($def['validity'] ?? null) && $def['validity'] !== []) {
				$out[] = ['kind' => 'variable', 'name' => (string) $name, 'path' => '/payload/variables/' . JsonPointer::escape((string) $name) . '/validity', 'validity' => $def['validity']];
			}
		}
		foreach (is_array($payload['nodes'] ?? null) ? $payload['nodes'] : [] as $id => $node) {
			$v = is_array($node) ? ($node['visibility']['validity'] ?? null) : null;
			if (is_array($v) && $v !== []) {
				$out[] = ['kind' => 'node', 'node_id' => (string) $id, 'path' => '/payload/nodes/' . JsonPointer::escape((string) $id) . '/visibility/validity', 'validity' => $v];
			}
		}
		$this->timed($payload, '/payload', $out, ['variables' => true]);
		return $out;
	}

	/** @param array<string, true> $skipTop */
	private function timed(mixed $v, string $path, array &$out, array $skipTop): void
	{
		if (!is_array($v)) {
			return;
		}
		if (array_key_exists('$validity', $v) && array_key_exists('$value', $v) && is_array($v['$validity'])) {
			$out[] = ['kind' => 'value', 'path' => $path . '/$validity', 'validity' => $v['$validity']];
		}
		foreach ($v as $k => $item) {
			if (($path === '' || $path === '/payload') && isset($skipTop[(string) $k])) {
				continue;
			}
			$this->timed($item, $path . '/' . JsonPointer::escape((string) $k), $out, $skipTop);
		}
	}

	/** @param array{expired: list<array>, upcoming: list<array>, pending: list<array>} $items */
	private function collect(array $sites, array $doc, array $base, \DateTimeImmutable $now, \DateTimeImmutable $horizon, string $tz, array &$items): void
	{
		$refs = null;
		foreach ($sites as $site) {
			$landing = !empty($site['landing_rule']);
			$w = Validity::evaluate($site['validity'], $now, $tz, $landing ? 'keep' : ($site['kind'] === 'node' ? Validity::HIDE : Validity::KEEP));
			$group = match (true) {
				$w['status'] === Validity::EXPIRED => 'expired',
				$w['status'] === Validity::PENDING => 'pending',
				$w['to'] !== null && $w['to'] <= $horizon => 'upcoming',
				default => null,
			};
			if ($group === null) {
				continue;
			}
			$item = $base + [
				'kind' => $site['kind'],
				'status' => $w['status'],
				'path' => $site['path'],
				'name' => $site['name'] ?? null,
				'node_id' => $site['node_id'] ?? null,
				'from' => Validity::iso($w['from']),
				'to' => Validity::iso($w['to']),
				'tz' => $w['tz'],
				'on_expire' => $w['rule'],
				'has_fallback' => $w['has_fallback'],
				'days_left' => $w['to'] !== null ? round(($w['to']->getTimestamp() - $now->getTimestamp()) / 86400, 2) : null,
			];
			if ($landing) {
				$item['replacement'] = $site['validity']['replacement'] ?? null;
			}
			if ($site['kind'] === 'variable') {
				$refs ??= self::variableUses($doc);
				$item['used_by'] = $refs[$site['name']] ?? ['nodes' => [], 'sections' => []];
			} elseif ($site['kind'] === 'node') {
				$item['used_by'] = ['nodes' => [$site['node_id']], 'sections' => []];
			}
			$items[$group][] = $item;
		}
	}

	/**
	 * Where variables are used in a document or payload: name => {nodes: [ids], sections: [top-level sections]}.
	 *
	 * @return array<string, array{nodes: list<string>, sections: list<string>}>
	 */
	public static function variableUses(array $doc): array
	{
		$out = [];
		$scan = static function (mixed $v) : array {
			$json = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			preg_match_all('/\{\{\s*var\.([A-Za-z_][A-Za-z0-9_]*)|"\$var":"([A-Za-z_][A-Za-z0-9_]*)/', $json, $m);
			return array_values(array_unique(array_filter([...$m[1], ...$m[2]], static fn (string $s): bool => $s !== '')));
		};
		$nodes = is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : (is_array($doc['nodes'] ?? null) ? $doc['nodes'] : []);
		foreach ($nodes as $id => $node) {
			if (!is_array($node)) {
				continue;
			}
			unset($node['variables']);
			foreach ($scan($node) as $name) {
				$out[$name]['nodes'][] = (string) $id;
			}
		}
		foreach ($doc as $section => $v) {
			if (in_array($section, ['tree', 'nodes', 'variables', 'uses', 'expiry'], true)) {
				continue;
			}
			foreach ($scan($v) as $name) {
				$out[$name]['sections'][] = (string) $section;
			}
		}
		foreach ($out as &$o) {
			$o += ['nodes' => [], 'sections' => []];
		}
		return $out;
	}
}
