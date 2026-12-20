<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

/**
 * JSON Pointer patterns with "*" for one segment, e.g. "/styles/custom_css", "/tree/nodes/{*}/variables".
 * Walk state: the list of patterns whose prefix matches the current path (narrows down fast).
 */
final class PathMatcher
{
	/** @var list<list<string>> */
	private array $patterns = [];

	/** @param list<string> $patterns */
	public function __construct(array $patterns)
	{
		foreach (array_unique($patterns) as $p) {
			if (!is_string($p) || $p === '' || $p[0] !== '/') {
				continue;
			}
			$this->patterns[] = array_map(static fn (string $s): string => str_replace(['~1', '~0'], ['/', '~'], $s), explode('/', substr($p, 1)));
		}
	}

	/** @return list<array{0:int, 1:int}> initial state: [pattern index, matched segments] */
	public function start(): array
	{
		$out = [];
		foreach (array_keys($this->patterns) as $i) {
			$out[] = [$i, 0];
		}
		return $out;
	}

	/**
	 * Step into a child.
	 *
	 * @param list<array{0:int, 1:int}> $state
	 * @return array{0: bool, 1: list<array{0:int, 1:int}>} [the child is matched (skip it), state for the child]
	 */
	public function step(array $state, string $segment): array
	{
		$next = [];
		foreach ($state as [$i, $n]) {
			$want = $this->patterns[$i][$n] ?? null;
			if ($want === null || ($want !== '*' && $want !== $segment)) {
				continue;
			}
			if ($n + 1 === count($this->patterns[$i])) {
				return [true, []];
			}
			$next[] = [$i, $n + 1];
		}
		return [false, $next];
	}

	/** Whole-path check. */
	public function matches(string $pointer): bool
	{
		$state = $this->start();
		if ($pointer === '') {
			return false;
		}
		foreach (explode('/', substr($pointer, 1)) as $seg) {
			[$hit, $state] = $this->step($state, str_replace(['~1', '~0'], ['/', '~'], $seg));
			if ($hit) {
				return true;
			}
			if ($state === []) {
				return false;
			}
		}
		return false;
	}
}
