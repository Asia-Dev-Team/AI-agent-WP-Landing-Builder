<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

/**
 * Loops and chains of redirects. A redirect S → T is checked against the active routes:
 * - loop: following T comes back to S (also S → S);
 * - chain forward: T is itself a redirect (S → T → U…);
 * - chain backward: some redirect X already leads to S (X → S → T).
 * Targets of kind landing_id resolve to the current live route of the landing; a URL of this site
 * resolves to its path. External URLs and unpublished landings end the walk.
 */
final class RedirectGraph
{
	private const MAX_HOPS = 25;

	/** @var array<string, array> path hash => active route */
	private array $byHash = [];

	/** @var array<string, string> landing id => path hash of its live route */
	private array $live = [];

	/**
	 * @param list<array> $activeRoutes rows of the active routes (without the route being changed)
	 * @param string $siteHost host[:port] of the site (URLs of this host are internal)
	 */
	public function __construct(array $activeRoutes, private readonly string $siteHost)
	{
		foreach ($activeRoutes as $r) {
			$this->byHash[(string) $r['path_hash']] = $r;
			if ($r['type'] === 'live' && $r['landing_id'] !== null) {
				$this->live[(string) $r['landing_id']] = (string) $r['path_hash'];
			}
		}
	}

	/**
	 * @param array $to RedirectTarget
	 * @return array{loop: ?list<string>, chain: ?list<string>} the offending sequence of addresses, or nulls
	 */
	public function check(NormalizedPath $source, array $to): array
	{
		$src = $source->hash();
		$first = $this->resolve($to);
		$seq = [$source->display, $first['label']];
		if ($first['hash'] === $src) {
			return ['loop' => $seq, 'chain' => null];
		}
		$visited = [$src => true];
		$cur = $first['hash'];
		$hops = 0;
		while ($cur !== null && isset($this->byHash[$cur]) && $this->byHash[$cur]['type'] === 'redirect' && $hops++ < self::MAX_HOPS) {
			$visited[$cur] = true;
			$next = $this->resolve((array) ($this->byHash[$cur]['target']['to'] ?? []));
			$seq[] = $next['label'];
			if ($next['hash'] !== null && isset($visited[$next['hash']])) {
				return ['loop' => $seq, 'chain' => null];
			}
			$cur = $next['hash'];
		}
		if (count($seq) > 2) {
			return ['loop' => null, 'chain' => $seq];
		}
		foreach ($this->byHash as $r) {
			if ($r['type'] !== 'redirect') {
				continue;
			}
			$t = $this->resolve((array) ($r['target']['to'] ?? []));
			if ($t['hash'] === $src) {
				return ['loop' => null, 'chain' => [self::display((string) $r['path']), $source->display, $first['label']]];
			}
		}
		return ['loop' => null, 'chain' => null];
	}

	/** @return array{hash: ?string, label: string} */
	public function resolve(array $to): array
	{
		if (isset($to['landing_id'])) {
			$h = $this->live[(string) $to['landing_id']] ?? null;
			return ['hash' => $h, 'label' => $h !== null ? self::display((string) $this->byHash[$h]['path']) : 'landing ' . $to['landing_id'] . ' (not published)'];
		}
		if (isset($to['path'])) {
			$p = PathNormalizer::parseRequest((string) $to['path']);
			return ['hash' => $p?->hash(), 'label' => $p?->display ?? (string) $to['path']];
		}
		if (isset($to['url'])) {
			$url = (string) $to['url'];
			$parts = parse_url($url);
			$host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
			if ($host !== '' && $host === strtolower($this->siteHost)) {
				$p = PathNormalizer::parseRequest((string) ($parts['path'] ?? '/'));
				return ['hash' => $p?->hash(), 'label' => $url];
			}
			return ['hash' => null, 'label' => $url];
		}
		return ['hash' => null, 'label' => '?'];
	}

	private static function display(string $canonical): string
	{
		return PathNormalizer::parseRequest($canonical)?->display ?? $canonical;
	}
}
