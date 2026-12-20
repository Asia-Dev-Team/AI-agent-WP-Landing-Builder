<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Links;

use AsiaDevTeam\LandingBuilder\Actions\Support\LandingInfo;
use AsiaDevTeam\LandingBuilder\Actions\Support\SharedResources;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;

/**
 * Lists of internal links that depend on other pages: children and siblings (links.parent), thematic
 * groups and collections (resource collection), results of the automatic linking rules (resource link_rule).
 * Membership comes from what the site shows: the published versions of the landings of the project (their
 * links.groups / links.parent), name and language from their records. A page fixes what it shows in its version
 * (SNAPSHOT_FIXED) — URLs are taken at output. Landings published in the same batch do not see each other yet
 * (their snapshots are built before the switch): GET /links/stale lists such pages.
 *
 * Item: {landing?: lnd_…, url?: string, anchor?: string, attrs?: array}.
 * Source keys of a "links" node: children, siblings, auto, breadcrumbs (chain of links.parent), group:<res_…>,
 * collection:<res_…> (parent and related come from the document itself).
 */
final class LinkSources
{
	public const COLLECTION = 'collection';
	public const RULE = 'link_rule';
	public const MAX_LANDINGS = 2000;

	/** @var array<string, array<string, array>> project => landing id => {id, name, lang, published_at, parent, groups} */
	private array $published = [];

	public function __construct(
		private readonly ?LandingStoreInterface $landings,
		private readonly ?VersionReaderInterface $versions,
		private readonly SharedResources $resources,
		private readonly LandingInfo $info,
	) {
	}

	public function reset(): void
	{
		$this->published = [];
	}

	/** Published landings of a project with the linking data of their published versions. @return array<string, array> */
	public function published(string $projectId): array
	{
		if (isset($this->published[$projectId])) {
			return $this->published[$projectId];
		}
		$out = [];
		if ($this->landings !== null) {
			$offset = 0;
			do {
				$page = $this->landings->query(['project_id' => $projectId, 'status' => 'published'], 200, $offset, ['id', 'name', 'lang', 'status', 'project_id', 'published_at', 'published_version_id']);
				foreach ($page['items'] as $l) {
					$this->info->remember($l);
					$links = $this->publishedLinks($l);
					$out[(string) $l['id']] = [
						'id' => (string) $l['id'],
						'name' => (string) ($l['name'] ?? ''),
						'lang' => strtolower((string) ($l['lang'] ?? '')),
						'published_at' => (string) ($l['published_at'] ?? ''),
						'parent' => is_string($links['parent'] ?? null) ? $links['parent'] : null,
						'groups' => array_values(array_filter((array) ($links['groups'] ?? []), 'is_string')),
					];
				}
				$offset += 200;
			} while ($offset < (int) $page['total'] && $offset < self::MAX_LANDINGS);
		}
		return $this->published[$projectId] = $out;
	}

	/** links section of the published version of a landing record. */
	private function publishedLinks(array $l): array
	{
		$vid = $l['published_version_id'] ?? null;
		if ($this->versions === null || !is_string($vid) || $vid === '') {
			return [];
		}
		$v = $this->versions->version($vid);
		$links = $v['snapshot']['document']['links'] ?? [];
		return is_array($links) ? $links : [];
	}

	/**
	 * The list of one source for a landing.
	 *
	 * @param callable(string, string): mixed $resource payload of a resource by id and type
	 * @return list<array>
	 */
	public function source(string $key, string $projectId, string $selfId, array $doc, callable $resource): array
	{
		$links = is_array($doc['links'] ?? null) ? $doc['links'] : [];
		$parent = is_string($links['parent'] ?? null) ? $links['parent'] : null;
		$all = $this->published($projectId);
		if ($key === 'children') {
			return self::items(array_filter($all, static fn (array $l): bool => $l['parent'] === $selfId && $l['id'] !== $selfId), 'name', null);
		}
		if ($key === 'siblings') {
			return $parent === null ? [] : self::items(array_filter($all, static fn (array $l): bool => $l['parent'] === $parent && $l['id'] !== $selfId), 'name', null);
		}
		if ($key === 'breadcrumbs') {
			return $this->chain($projectId, $selfId, $links, (string) ($this->info->get($selfId)['name'] ?? ($doc['meta']['name'] ?? '')));
		}
		if ($key === 'auto') {
			return $this->auto($projectId, $selfId, $doc, $resource);
		}
		if (str_starts_with($key, 'group:')) {
			$g = substr($key, 6);
			return self::items(array_filter($all, static fn (array $l): bool => in_array($g, $l['groups'], true) && $l['id'] !== $selfId), 'name', null);
		}
		if (str_starts_with($key, 'collection:')) {
			$rid = substr($key, 11);
			$payload = $resource($rid, self::COLLECTION);
			return is_array($payload) ? $this->members($rid, $payload, $projectId, $selfId) : [];
		}
		return [];
	}

	/** Breadcrumbs from the chain of links.parent (up to 10 levels), the page itself last. @return list<array> */
	public function chain(string $projectId, string $selfId, array $links, string $selfName): array
	{
		$all = $this->published($projectId);
		$out = [];
		$seen = [$selfId => true];
		$p = is_string($links['parent'] ?? null) ? $links['parent'] : null;
		while ($p !== null && !isset($seen[$p]) && count($out) < 10) {
			$seen[$p] = true;
			array_unshift($out, ['landing' => $p]);
			$p = $all[$p]['parent'] ?? null;
		}
		$out[] = ['landing' => $selfId, 'anchor' => $selfName];
		return $out;
	}

	/**
	 * Members of a collection: manual items (landings only when published, no repeats), then landings in it by
	 * links.groups or by its filter; the limit counts what is shown. @return list<array>
	 */
	public function members(string $rid, array $c, string $projectId, ?string $selfId): array
	{
		$all = $this->published($projectId);
		$out = [];
		$seen = $selfId !== null ? [$selfId => true] : [];
		foreach ((array) ($c['items'] ?? []) as $it) {
			if (!is_array($it)) {
				continue;
			}
			$l = $it['landing'] ?? null;
			if (is_string($l) && (isset($seen[$l]) || !isset($all[$l]))) {
				continue;
			}
			$out[] = array_intersect_key($it, ['landing' => 1, 'url' => 1, 'anchor' => 1, 'attrs' => 1]);
			if (is_string($l)) {
				$seen[$l] = true;
			}
		}
		$f = is_array($c['filter'] ?? null) ? $c['filter'] : null;
		$lang = isset($f['lang']) ? strtolower((string) $f['lang']) : null;
		$found = array_filter($all, static function (array $l) use ($rid, $f, $lang, $seen): bool {
			if (isset($seen[$l['id']])) {
				return false;
			}
			if (in_array($rid, $l['groups'], true)) {
				return true;
			}
			if ($f === null || $f === []) {
				return false;
			}
			if (isset($f['groups']) && array_intersect($f['groups'], $l['groups']) === []) {
				return false;
			}
			if (isset($f['parent']) && $l['parent'] !== $f['parent']) {
				return false;
			}
			return $lang === null || $l['lang'] === $lang || str_starts_with($l['lang'], $lang . '-');
		});
		$out = [...$out, ...self::items($found, (string) ($c['order'] ?? 'manual'), null)];
		$limit = is_int($c['limit'] ?? null) ? $c['limit'] : null;
		return $limit !== null ? array_slice($out, 0, $limit) : $out;
	}

	/**
	 * Results of the active linking rules of the project that apply to the landing (links.rules "none" — off).
	 *
	 * @param callable(string, string): mixed $resource
	 * @return list<array>
	 */
	public function auto(string $projectId, string $selfId, array $doc, callable $resource): array
	{
		$links = is_array($doc['links'] ?? null) ? $doc['links'] : [];
		if (($links['rules'] ?? 'all') === 'none') {
			return [];
		}
		$groups = array_values(array_filter((array) ($links['groups'] ?? []), 'is_string'));
		$parent = is_string($links['parent'] ?? null) ? $links['parent'] : null;
		$lang = strtolower((string) ($this->info->get($selfId)['lang'] ?? ($doc['meta']['lang'] ?? '')));
		$all = $this->published($projectId);
		$out = [];
		$seen = [$selfId => true];
		foreach ($this->resources->ofProject($projectId, self::RULE) as $rule) {
			$p = is_array($rule['payload'] ?? null) ? $rule['payload'] : [];
			if (($p['status'] ?? 'active') !== 'active' || !self::applies($p['applies_to'] ?? null, $selfId, $groups, $lang)) {
				continue;
			}
			$targets = match ($p['target'] ?? '') {
				'same_group' => array_filter($all, static fn (array $l): bool => array_intersect($groups, $l['groups']) !== []),
				'children' => array_filter($all, static fn (array $l): bool => $l['parent'] === $selfId),
				'parent' => $parent !== null && isset($all[$parent]) ? [$parent => $all[$parent]] : [],
				'siblings' => $parent === null ? [] : array_filter($all, static fn (array $l): bool => $l['parent'] === $parent),
				'collection' => is_string($p['collection'] ?? null) && is_array($c = $resource($p['collection'], self::COLLECTION))
					? array_filter(array_map(static fn (array $i): ?array => is_string($i['landing'] ?? null) ? ($all[$i['landing']] ?? null) : null, $this->members($p['collection'], $c, $projectId, $selfId)))
					: [],
				default => [],
			};
			$targets = array_filter($targets, static fn (array $l): bool => !isset($seen[$l['id']]));
			$items = array_slice(self::items($targets, (string) ($p['order'] ?? 'name'), is_array($p['attrs'] ?? null) ? $p['attrs'] : null), 0, is_int($p['limit'] ?? null) ? $p['limit'] : 5);
			foreach ($items as $it) {
				$seen[$it['landing']] = true;
				$out[] = $it + ['rule' => (string) ($rule['id'] ?? '')];
			}
		}
		return $out;
	}

	private static function applies(mixed $a, string $selfId, array $groups, string $lang): bool
	{
		if (!is_array($a) || $a === []) {
			return true;
		}
		$want = isset($a['lang']) ? strtolower((string) $a['lang']) : null;
		if ($want !== null && $lang !== $want && !str_starts_with($lang, $want . '-')) {
			return false;
		}
		$byGroup = isset($a['groups']) && array_intersect((array) $a['groups'], $groups) !== [];
		$byId = isset($a['landings']) && in_array($selfId, (array) $a['landings'], true);
		return (!isset($a['groups']) && !isset($a['landings'])) || $byGroup || $byId;
	}

	/** @param array<string, array> $landings @return list<array> */
	private static function items(array $landings, string $order, ?array $attrs): array
	{
		$list = array_values($landings);
		if ($order === 'name') {
			usort($list, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['name']), mb_strtolower($b['name'])) ?: strcmp($a['id'], $b['id']));
		} elseif ($order === 'published_desc' || $order === 'published_asc') {
			usort($list, static fn (array $a, array $b): int => ($order === 'published_desc' ? strcmp($b['published_at'], $a['published_at']) : strcmp($a['published_at'], $b['published_at'])) ?: strcmp($a['id'], $b['id']));
		}
		return array_map(static fn (array $l): array => ['landing' => $l['id']] + ($attrs !== null ? ['attrs' => $attrs] : []), $list);
	}

	/**
	 * Source keys of the "links" nodes of a document that depend on other pages (fixed in a version).
	 *
	 * @return list<string>
	 */
	public static function usedSources(array $doc): array
	{
		$keys = [];
		foreach ((array) ($doc['tree']['nodes'] ?? []) as $n) {
			if (!is_array($n) || ($n['type'] ?? null) !== LinksType::TYPE) {
				continue;
			}
			$key = LinksType::sourceKey(is_array($n['props'] ?? null) ? $n['props'] : []);
			if ($key !== null && !in_array($key, ['parent', 'related'], true)) {
				$keys[$key] = true;
			}
		}
		return array_keys($keys);
	}
}
