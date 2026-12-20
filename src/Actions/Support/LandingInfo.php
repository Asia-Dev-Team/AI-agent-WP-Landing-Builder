<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;

/**
 * Other landings as links see them: status, project, name, language and the current public URL (null — none).
 * Read in batches (one query for many ids) and kept for the request; reset on changes (CACHE_RESET, saves,
 * publications). Used by the actions of a page, the "links" component and the link reports.
 *
 * Info: {id, status, project_id, name, lang, published_version_id, published_at, url: ?string} | null (no such landing).
 */
final class LandingInfo
{
	/** @var array<string, ?array> */
	private array $known = [];

	public function __construct(
		private readonly ?LandingStoreInterface $landings,
		private readonly ?RouteServiceInterface $routes,
	) {
	}

	public function reset(): void
	{
		$this->known = [];
	}

	/** Load many landings at once. @param list<string> $ids */
	public function prefetch(array $ids): void
	{
		$ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => is_string($id) && $id !== '' && !array_key_exists($id, $this->known))));
		if ($ids === [] || $this->landings === null) {
			return;
		}
		foreach (array_chunk($ids, 200) as $chunk) {
			$page = $this->landings->query(['ids' => $chunk], count($chunk), 0, ['id', 'status', 'project_id', 'name', 'lang', 'published_version_id', 'published_at']);
			foreach ($page['items'] as $l) {
				$this->remember($l);
			}
			foreach ($chunk as $id) {
				$this->known[$id] ??= null;
			}
		}
	}

	public function get(string $id): ?array
	{
		if (!array_key_exists($id, $this->known)) {
			$this->prefetch([$id]);
		}
		$info = $this->known[$id] ?? null;
		if ($info !== null && $info['url'] === false) {
			// the public URL only when it is needed
			$info['url'] = $info['status'] === 'published' && $this->routes !== null ? $this->routes->publicUrl($id) : null;
			$this->known[$id] = $info;
		}
		return $info;
	}

	/** Take a record already read (lists of landings). */
	public function remember(array $l): void
	{
		$id = (string) ($l['id'] ?? '');
		if ($id === '') {
			return;
		}
		$this->known[$id] = [
			'id' => $id,
			'status' => (string) ($l['status'] ?? ''),
			'project_id' => (string) ($l['project_id'] ?? ''),
			'name' => (string) ($l['name'] ?? ''),
			'lang' => (string) ($l['lang'] ?? ''),
			'published_version_id' => is_string($l['published_version_id'] ?? null) ? $l['published_version_id'] : null,
			'published_at' => is_string($l['published_at'] ?? null) ? $l['published_at'] : null,
			'url' => false,
		];
	}

	/** Problem of a link target: null — published; not_found | draft | unpublished | archived. */
	public function problem(string $id): ?string
	{
		$info = $this->get($id);
		if ($info === null) {
			return 'not_found';
		}
		return $info['status'] === 'published' ? null : ($info['status'] !== '' ? $info['status'] : 'unpublished');
	}
}
