<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

/**
 * Read-only access to records the Resolver needs from other parts of the module: projects (settings and
 * name — the project level of inheritance), landings (document, project, published version) and versions
 * (snapshots). Writes go only through their owners (LandingStoreInterface, Lifecycle).
 */
interface LandingReaderInterface
{
	/** @return array{id:string, project_id:string, name:string, status:string, revision:int, published_version_id:?string, document:array}|null */
	public function landing(string $id): ?array;

	/** @return array{id:string, name:string, status:string, data:array}|null */
	public function project(string $id): ?array;

	/** @return array{id:string, landing_id:string, number:int, snapshot:array, deps:array, created_at:string}|null */
	public function version(string $id): ?array;

	/**
	 * Short records of landings (no document).
	 *
	 * @param list<string> $ids
	 * @return array<string, array{id:string, project_id:string, name:string, status:string, published_version_id:?string}>
	 */
	public function landingsMeta(array $ids): array;

	/**
	 * Short records of versions (no snapshot).
	 *
	 * @param list<string> $ids
	 * @return array<string, array{id:string, landing_id:string, number:int, created_at:string}>
	 */
	public function versionsMeta(array $ids): array;

	/** @return list<string> ids of the versions of a landing */
	public function versionIds(string $landingId): array;

	/**
	 * Landings with documents, for reports.
	 *
	 * @return list<array{id:string, project_id:string, name:string, status:string, revision:int, published_version_id:?string, document:array}>
	 */
	public function landings(?string $projectId, int $limit, int $offset): array;
}
