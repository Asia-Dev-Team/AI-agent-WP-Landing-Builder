<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Data module (A2). Self-contained snapshots of versions for Lifecycle.
 * Container id: SnapshotServiceInterface::class. (Signatures follow Data\Resolve\Snapshots.)
 */
interface SnapshotServiceInterface
{
	/**
	 * Everything a version needs to be rendered later without any other data:
	 * { snapshot_format, document, resources: {<id>: {revision, type, payload}}, resolved_context:
	 *   {defaults, project: {id, name, settings}, timezone}, fixed: {<module>: data}, deps: [...] }.
	 * Store it in trl_versions.snapshot; render with ResolveContext(mode: VERSION, snapshot: …).
	 */
	public function snapshot(string $landingId, array $document): array;

	/**
	 * Working-copy document that reproduces a version (POST /landings/{id}/restore): the
	 * snapshot document with every resource it holds pinned on that revision.
	 *
	 * @return array{document: array, pinned: array<string, int>, missing: list<string>}
	 */
	public function restoreDocument(array $snapshot): array;

	/** trl_dependencies rows of a published version (inside the publish transaction). */
	public function writeVersionDependencies(string $versionId, array $deps): void;

	/**
	 * Resources whose revision in the working copy differs from the published snapshot.
	 *
	 * @return array{published_version_id:?string, changes: list<array{id:string, type:?string, published_revision:?int, working_revision:?int, change:string}>}
	 */
	public function changedSincePublished(string $landingId, ?array $workingDocument = null): array;
}
