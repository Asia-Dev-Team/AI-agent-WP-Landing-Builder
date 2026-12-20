<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Data module (A2). The dependency graph (trl_dependencies) for checks before changing or deleting
 * shared things: resources, media, fonts, landings.
 * Container id: DependencyServiceInterface::class.
 */
interface DependencyServiceInterface
{
	/**
	 * Who depends on (to_type, to_id): working copies of landings and published versions.
	 *
	 * @return array{working: list<array{landing_id:string, context:string, revision:?int}>,
	 *               published: list<array{landing_id:string, version_id:string, current:bool, revision:?int}>}
	 */
	public function dependents(string $toType, string $toId): array;

	/**
	 * Throw trl_dependency_conflict (with the list of dependents) if a working copy or a *current*
	 * published version uses the object; old versions only give warnings (their snapshots are
	 * self-contained). Returns the warnings.
	 *
	 * @return list<array> Issues::warning() items
	 */
	public function assertDeletable(string $toType, string $toId): array;

	/** Remove the dependency rows of a source (from_type "landing" | "version", its id) — e.g. when a version is deleted. */
	public function forget(string $fromType, string $fromId): void;
}
