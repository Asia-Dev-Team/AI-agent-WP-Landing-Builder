<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Cache;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\RenderCacheStore;

/**
 * Which published pages a change touches, and their render cache (targeted invalidation, updating
 * the cache of dependent pages; what is mixed in at output time: language
 * alternates, URLs of linked landings, validity).
 *
 * - a landing is published / taken down / moves: pages that link to it (dependents of the landing, and dynamic links
 *   of groups, collections and rules — Hooks::REFERRING_LANDINGS) and the other published members of its language
 *   group (Hooks::LANG_ALTERNATES);
 * - a language group changes or is deleted: its members (old and new) — Routing purges their nginx cache;
 * - an attachment gets derivatives or a new file: published pages that use it;
 * - a landing is deleted: pages that linked to it and its language neighbours.
 * Inside a transaction a failure propagates (the operation rolls back); outside it is logged — the cache is
 * an accelerator and the page renders again on the next request.
 */
final class Invalidator
{
	public function __construct(
		private readonly Container $c,
		private readonly RenderCacheStore $cache,
		private readonly Purger $purger,
	) {
	}

	/**
	 * Published pages (other than the landing itself) whose output depends on the landing's publication.
	 *
	 * @return array{landings: list<string>, versions: list<string>, urls: list<string>}
	 */
	public function affectedBy(string $landingId): array
	{
		$ids = array_diff(array_unique([...$this->dependentLandings('landing', $landingId), ...$this->alternates($landingId), ...$this->referring($landingId)]), [$landingId]);
		return $this->published(array_values($ids));
	}

	/** Landings whose published pages link to the landing through dynamic targets (Hooks::REFERRING_LANDINGS). @return list<string> */
	private function referring(string $landingId): array
	{
		$ids = $this->guard(static fn (): mixed => apply_filters(Hooks::REFERRING_LANDINGS, [], $landingId), []);
		return array_values(array_unique(array_filter(is_array($ids) ? $ids : [], 'is_string')));
	}

	/** Drop the render cache of these versions. */
	public function forget(array $versionIds): int
	{
		return $this->guard(fn (): int => $this->cache->forget($versionIds), 0);
	}

	/**
	 * Media hooks (Hooks::MEDIA_DERIVATIVES_READY, MEDIA_CHANGED): pages rendered before the derivatives were
	 * ready (fallbacks) or with the old file URL.
	 *
	 * @param list<int|string> $attachmentIds
	 */
	public function onMedia(array $attachmentIds): array
	{
		$ids = [];
		foreach ($attachmentIds as $att) {
			array_push($ids, ...$this->dependentLandings('media', (string) $att));
		}
		return $this->refresh(array_values(array_unique($ids)));
	}

	/** Hooks::RESOURCE_CHANGED — a language group: members of the old and the new revision (Routing purges nginx). */
	public function onResourceChanged(mixed $resource, mixed $previousRevision = null): array
	{
		if (!is_array($resource) || ($resource['type'] ?? '') !== 'lang_group') {
			return [];
		}
		$members = array_column((array) ($resource['payload']['members'] ?? []), 'landing_id');
		if (is_int($previousRevision) && $previousRevision > 0 && isset($resource['id']) && $this->c->has(ResourceStoreInterface::class)) {
			$old = $this->guard(fn (): array => $this->c->get(ResourceStoreInterface::class)->get((string) $resource['id'], $previousRevision), []);
			array_push($members, ...array_column((array) ($old['payload']['members'] ?? []), 'landing_id'));
		}
		return $this->refresh(array_values(array_unique(array_filter($members, 'is_string'))), false);
	}

	/** Hooks::RESOURCE_DELETED — a language group. */
	public function onResourceDeleted(mixed $resource): array
	{
		if (!is_array($resource) || ($resource['type'] ?? '') !== 'lang_group') {
			return [];
		}
		return $this->refresh(array_values(array_filter(array_column((array) ($resource['payload']['members'] ?? []), 'landing_id'), 'is_string')), false);
	}

	/** Hooks::LANDING_DELETING — pages that link to the deleted landing and its language neighbours. */
	public function onLandingDeleting(mixed $landingId): array
	{
		if (!is_string($landingId)) {
			return [];
		}
		return $this->refresh($this->affectedBy($landingId)['landings']);
	}

	/**
	 * Drop the render cache of the landings' published versions and purge their URLs (after commit when
	 * inside a transaction). $purge = false — only the render cache (another module purges nginx itself).
	 *
	 * @param list<string> $landingIds
	 */
	public function refresh(array $landingIds, bool $purge = true): array
	{
		$p = $this->published($landingIds);
		if ($p['versions'] !== []) {
			$this->forget($p['versions']);
		}
		if ($purge && $p['urls'] !== []) {
			$p['purge'] = $this->purger->purge($p['urls']);
		}
		return $p;
	}

	/**
	 * Published landings among the ids, their published versions and public URLs.
	 *
	 * @param list<string> $ids
	 * @return array{landings: list<string>, versions: list<string>, urls: list<string>}
	 */
	public function published(array $ids): array
	{
		$out = ['landings' => [], 'versions' => [], 'urls' => []];
		$ids = array_values(array_unique(array_filter($ids, 'is_string')));
		if ($ids === []) {
			return $out;
		}
		$routes = $this->c->get(RouteServiceInterface::class);
		return $this->guard(function () use ($ids, $routes, $out): array {
			foreach (array_chunk($ids, 100) as $chunk) {
				foreach ($this->c->get(LandingStoreInterface::class)->query(['ids' => $chunk, 'status' => 'published'], 100, 0, ['id', 'published_version_id'])['items'] as $rec) {
					$out['landings'][] = (string) $rec['id'];
					if (is_string($rec['published_version_id'] ?? null) && $rec['published_version_id'] !== '') {
						$out['versions'][] = $rec['published_version_id'];
					}
					$url = $routes->publicUrl((string) $rec['id']);
					if (is_string($url) && $url !== '') {
						$out['urls'][] = $url;
					}
				}
			}
			return $out;
		}, $out);
	}

	/** Landings whose current published version depends on the object. @return list<string> */
	private function dependentLandings(string $type, string $id): array
	{
		$d = $this->guard(fn (): array => $this->c->get(DependencyServiceInterface::class)->dependents($type, $id), []);
		$ids = [];
		foreach ((array) ($d['published'] ?? []) as $p) {
			if (!empty($p['current']) && is_string($p['landing_id'] ?? null)) {
				$ids[$p['landing_id']] = true;
			}
		}
		return array_keys($ids);
	}

	/** Published members of the landing's language group (Routing). @return list<string> */
	private function alternates(string $landingId): array
	{
		$alt = $this->guard(static fn (): mixed => apply_filters(Hooks::LANG_ALTERNATES, [], $landingId, ['indexable_only' => false]), []);
		return array_values(array_unique(array_filter(array_column(is_array($alt) ? $alt : [], 'landing_id'), 'is_string')));
	}

	/**
	 * @template T
	 * @param callable(): T $fn
	 * @param T $fallback
	 * @return T
	 */
	private function guard(callable $fn, mixed $fallback): mixed
	{
		if (Tx::active()) {
			return $fn();
		}
		try {
			return $fn();
		} catch (\Throwable $e) {
			error_log('[ai-agent-wp-landing-builder] cache invalidation: ' . $e::class . ': ' . $e->getMessage());
			return $fallback;
		}
	}
}
