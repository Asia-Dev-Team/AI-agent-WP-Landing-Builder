<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Data module (A1). Read access to projects for other modules (Resolver: project-level settings,
 * Style/SEO: project data, Lifecycle: publish defaults). Changes go through A1's own API.
 * Container id: ProjectStoreInterface::class.
 *
 * Project record: { id, external_id, name, status, data: { settings, publish, … }, revision, created_at, updated_at }
 */
interface ProjectStoreInterface
{
	/** @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_not_found */
	public function get(string $id): array;

	public function exists(string $id): bool;

	/** Project-level overrides of inheritable settings (data.settings), [] if none. */
	public function settings(string $projectId): array;

	/** By external ID of the agent, or null. */
	public function findByExternal(string $externalId): ?array;

	/** New project {name, external_id?, status?, data?} (import of a project bundle). */
	public function create(array $input, bool $dryRun = false, ?string $note = null): array;
}
