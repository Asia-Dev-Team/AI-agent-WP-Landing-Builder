<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Shared resources a landing uses for its look (fonts, design sets): the entries of uses.resources
 * of the computed document.
 *
 * Revision: a published version reads only its self-contained snapshot (ResolveContext::$snapshot →
 * resources.<id>.payload, never the tables); a working copy reads the pinned revision
 * (uses.resources.<id>.revision, or the version pins) or the latest one through ResourceStoreInterface
 * (data module). Resources of another project are ignored (project isolation).
 */
final class ResourceSource
{
	public function __construct(private readonly Container $c)
	{
	}

	/**
	 * @param list<string> $types
	 * @return array{items: list<array{id:string, type:string, key:?string, revision:?int, payload:array, project_id:?string}>, issues: list<array>}
	 */
	public function used(ComputedState $state, RenderContext $ctx, array $types): array
	{
		$uses = $state->doc['uses']['resources'] ?? [];
		if (!is_array($uses) || $uses === []) {
			return ['items' => [], 'issues' => []];
		}
		$snapshot = $ctx->options->snapshot;
		$items = [];
		$issues = [];
		foreach ($uses as $id => $use) {
			$id = (string) $id;
			$pin = is_array($use) && isset($use['revision']) && is_int($use['revision']) ? $use['revision'] : ($ctx->options->pins[$id] ?? null);
			if (is_array($snapshot)) {
				$res = $snapshot['resources'][$id] ?? null;
				if (!is_array($res)) {
					continue; // not a resource the snapshot pinned (e.g. variables resolved already)
				}
				$res += ['id' => $id];
			} else {
				try {
					$res = $this->load($id, is_int($pin) ? $pin : null);
				} catch (TrlException) {
					$issues[] = ['path' => '/uses/resources/' . $id, 'message' => "Resource {$id} not found (revision " . ($pin ?? 'latest') . ').'];
					continue;
				}
				if ($res === null) {
					continue;
				}
			}
			$type = (string) ($res['type'] ?? '');
			if (!in_array($type, $types, true)) {
				continue;
			}
			$project = isset($res['project_id']) ? (string) $res['project_id'] : null;
			if ($project !== null && $ctx->options->projectId !== null && $project !== $ctx->options->projectId) {
				$issues[] = ['path' => '/uses/resources/' . $id, 'message' => "Resource {$id} belongs to another project and is ignored."];
				continue;
			}
			$items[] = [
				'id' => $id,
				'type' => $type,
				'key' => isset($res['key']) ? (string) $res['key'] : (isset($res['res_key']) ? (string) $res['res_key'] : null),
				'revision' => isset($res['revision']) ? (int) $res['revision'] : null,
				'payload' => is_array($res['payload'] ?? null) ? $res['payload'] : [],
				'project_id' => $project,
			];
		}
		return ['items' => $items, 'issues' => $issues];
	}

	/** @throws TrlException */
	private function load(string $id, ?int $revision): ?array
	{
		return $this->c->has(ResourceStoreInterface::class) ? $this->c->get(ResourceStoreInterface::class)->get($id, $revision) : null;
	}
}
