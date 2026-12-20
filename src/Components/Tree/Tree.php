<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Tree;

/**
 * Pure helpers over the "nodes" map of a tree (id => node). "children" lists are the source of the
 * order; "parent" mirrors them.
 */
final class Tree
{
	/** @return list<string> */
	public static function childIds(array $nodes, string $id): array
	{
		$c = $nodes[$id]['children'] ?? [];
		return is_array($c) ? array_values(array_filter($c, static fn ($x): bool => is_string($x) && isset($nodes[$x]))) : [];
	}

	/** @return array<string, string> child id => parent id (first listing wins) */
	public static function parentMap(array $nodes): array
	{
		$map = [];
		foreach ($nodes as $id => $n) {
			foreach ((is_array($n['children'] ?? null) ? $n['children'] : []) as $c) {
				if (is_string($c) && !isset($map[$c])) {
					$map[$c] = (string) $id;
				}
			}
		}
		return $map;
	}

	/** @return list<string> descendants in document order (pre-order), without $id; cycle-safe */
	public static function descendants(array $nodes, string $id): array
	{
		$out = [];
		$seen = [$id => true];
		$stack = array_reverse(self::childIds($nodes, $id));
		while ($stack !== []) {
			$cur = array_pop($stack);
			if (isset($seen[$cur])) {
				continue;
			}
			$seen[$cur] = true;
			$out[] = $cur;
			foreach (array_reverse(self::childIds($nodes, $cur)) as $c) {
				$stack[] = $c;
			}
		}
		return $out;
	}

	/** @return list<string> ancestors from the parent up to the root */
	public static function ancestors(array $nodes, string $id, ?array $parentMap = null): array
	{
		$parentMap ??= self::parentMap($nodes);
		$out = [];
		$seen = [$id => true];
		$cur = $id;
		while (isset($parentMap[$cur]) && !isset($seen[$parentMap[$cur]])) {
			$cur = $parentMap[$cur];
			$seen[$cur] = true;
			$out[] = $cur;
		}
		return $out;
	}

	/**
	 * Role-bearing members of a composite in document order. The walk stops at nested composite
	 * roots (their inner roles belong to them); a nested composite root with a role is a member.
	 *
	 * @param callable(string $type): bool $isComposite
	 * @return list<array{id:string, role:string, within:string}> within — role of the nearest member ancestor, "root" at the top
	 */
	public static function members(array $nodes, string $rootId, callable $isComposite): array
	{
		$out = [];
		$walk = function (string $id, string $within, array $seen) use (&$walk, &$out, $nodes, $isComposite): void {
			foreach (self::childIds($nodes, $id) as $c) {
				if (isset($seen[$c])) {
					continue;
				}
				$n = $nodes[$c];
				$role = is_string($n['role'] ?? null) && $n['role'] !== '' ? $n['role'] : null;
				if ($role !== null) {
					$out[] = ['id' => $c, 'role' => $role, 'within' => $within];
				}
				if ($isComposite((string) ($n['type'] ?? '')) || (is_array($n['library'] ?? null) && ($n['library']['mode'] ?? '') === 'linked')) {
					continue;
				}
				$walk($c, $role ?? $within, $seen + [$c => true]);
			}
		};
		$walk($rootId, 'root', [$rootId => true]);
		return $out;
	}

	/** Index of a child in its parent's list, null if not listed. */
	public static function indexOf(array $nodes, string $parentId, string $childId): ?int
	{
		$i = array_search($childId, self::childIds($nodes, $parentId), true);
		return $i === false ? null : (int) $i;
	}

	/** Plain text of a subtree (headings, text, rich text) for search and accessible names. */
	public static function text(array $nodes, string $id, int $limit = 2000): string
	{
		$parts = [];
		foreach ([$id, ...self::descendants($nodes, $id)] as $nid) {
			$c = $nodes[$nid]['content'] ?? [];
			if (!is_array($c)) {
				continue;
			}
			foreach (['text', 'html', 'label', 'title', 'alt', 'question', 'answer', 'caption'] as $k) {
				if (is_string($c[$k] ?? null) && $c[$k] !== '') {
					$parts[] = $k === 'html' ? strip_tags($c[$k]) : $c[$k];
				}
			}
			if (mb_strlen(implode(' ', $parts)) > $limit) {
				break;
			}
		}
		return mb_substr(trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(implode(' ', $parts), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), 0, $limit);
	}
}
