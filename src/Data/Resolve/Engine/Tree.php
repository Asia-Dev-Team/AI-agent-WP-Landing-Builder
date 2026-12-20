<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

/**
 * Parent links of the tree for inheritance: from the root down by `children` (the order of rendering);
 * nodes not reachable from the root use their `parent` field, else hang off the landing.
 */
final class Tree
{
	/** @var array<string, ?string> node id => parent id (null — the landing level) */
	public array $parent = [];

	/** @var list<string> node ids, every parent before its children */
	public array $order = [];

	/** @var array<string, list<string>> node id => child ids (by the parent links above) */
	public array $children = [];

	/** @param array<string, mixed> $nodes */
	public static function of(array $nodes, ?string $root): self
	{
		$t = new self();
		if ($root !== null && is_array($nodes[$root] ?? null)) {
			$queue = [$root];
			$t->parent[$root] = null;
			while ($queue !== []) {
				$id = array_shift($queue);
				$t->order[] = $id;
				foreach ((array) ($nodes[$id]['children'] ?? []) as $child) {
					if (is_string($child) && is_array($nodes[$child] ?? null) && !array_key_exists($child, $t->parent)) {
						$t->parent[$child] = $id;
						$queue[] = $child;
					}
				}
			}
		}
		// Unreachable nodes: by their parent field, parents first; cycles and missing parents → landing.
		$rest = [];
		foreach ($nodes as $id => $n) {
			$id = (string) $id;
			if (is_array($n) && !array_key_exists($id, $t->parent)) {
				$rest[] = $id;
			}
		}
		while ($rest !== []) {
			$next = [];
			foreach ($rest as $id) {
				$p = $nodes[$id]['parent'] ?? null;
				if (!is_string($p) || $p === $id || !is_array($nodes[$p] ?? null)) {
					$t->parent[$id] = null;
					$t->order[] = $id;
				} elseif (array_key_exists($p, $t->parent)) {
					$t->parent[$id] = $p;
					$t->order[] = $id;
				} else {
					$next[] = $id;
				}
			}
			if (count($next) === count($rest)) {
				foreach ($next as $id) {   // a cycle of parent fields
					$t->parent[$id] = null;
					$t->order[] = $id;
				}
				break;
			}
			$rest = $next;
		}
		foreach ($t->order as $id) {
			$p = $t->parent[$id];
			if ($p !== null) {
				$t->children[$p][] = $id;
			}
		}
		return $t;
	}

	/** @return list<string> ancestors from the nearest parent up to the top */
	public function ancestors(string $id): array
	{
		$out = [];
		$p = $this->parent[$id] ?? null;
		while ($p !== null && count($out) < 100000) {
			$out[] = $p;
			$p = $this->parent[$p] ?? null;
		}
		return $out;
	}

	/** @return list<string> the node and all its descendants */
	public function subtree(string $id): array
	{
		$out = [];
		$stack = [$id];
		$seen = [];
		while ($stack !== []) {
			$n = array_pop($stack);
			if (isset($seen[$n])) {
				continue;
			}
			$seen[$n] = true;
			$out[] = $n;
			foreach ($this->children[$n] ?? [] as $c) {
				$stack[] = $c;
			}
		}
		return $out;
	}
}
