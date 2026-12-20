<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Shared resources as a page sees them: a version reads only the copies its snapshot holds;
 * a working copy reads the store at the revision it pins (uses.resources) or the latest one, only of its project.
 * A missing resource is null; any other failure of the store propagates (a publication must not silently lose data).
 * Used by the actions and integrations modules (both module F).
 */
final class SharedResources
{
	public function __construct(private readonly ?ResourceStoreInterface $store)
	{
	}

	/**
	 * @param array|null $snapshot version snapshot (VERSION render) or null
	 * @param array<string, int> $pins resource id => revision (working copy)
	 * @param string|null $projectId the resource must belong to it (working copy)
	 * @return array{id:string, type:string, project_id:?string, payload:mixed}|null
	 */
	public function get(string $id, ?array $snapshot = null, array $pins = [], ?string $projectId = null): ?array
	{
		if (is_array($snapshot)) {
			$r = $snapshot['resources'][$id] ?? null;
			return is_array($r) ? ['id' => $id, 'type' => (string) ($r['type'] ?? ''), 'project_id' => null, 'payload' => $r['payload'] ?? null] : null;
		}
		if ($this->store === null) {
			return null;
		}
		try {
			$r = $this->store->get($id, isset($pins[$id]) ? (int) $pins[$id] : null);
		} catch (TrlException $e) {
			if ($e->errorCode === 'trl_not_found') {
				return null;
			}
			throw $e;
		}
		if ($projectId !== null && ($r['project_id'] ?? null) !== $projectId) {
			return null;
		}
		return ['id' => $id, 'type' => (string) ($r['type'] ?? ''), 'project_id' => $r['project_id'] ?? null, 'payload' => $r['payload'] ?? null];
	}

	/** Payload of a resource of a type for a render, or null. */
	public function payload(RenderContext $ctx, string $id, string $type): mixed
	{
		$r = $this->get($id, $ctx->options->snapshot, self::pins($ctx), $ctx->options->projectId);
		return $r !== null && $r['type'] === $type ? $r['payload'] : null;
	}

	/** @return array<string, int> */
	public static function pins(RenderContext $ctx): array
	{
		$p = $ctx->state->doc['$computed']['pins'] ?? [];
		return is_array($p) ? $p : [];
	}

	/** Resources of a project of a type (live), [] without a store. @return list<array> */
	public function ofProject(string $projectId, string $type): array
	{
		return $this->store === null ? [] : $this->store->listByProject($projectId, $type);
	}
}
