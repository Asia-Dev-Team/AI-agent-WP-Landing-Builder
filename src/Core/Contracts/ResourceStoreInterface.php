<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Data module (A2). (Signatures follow the implementation Data\Resolve\ResourceStore; whoever changes one
 * changes both.) Shared project objects with revisions: variables, design (tokens and
 * style sets), component (library), collection (thematic groups, catalogs), entity (JSON-LD entity
 * registry), integration (analytics connections), action (shared actions), font, link_rule,
 * lang_group. Changing a resource never changes published pages: versions pin revisions.
 * Container id: ResourceStoreInterface::class.
 *
 * Resource record: { id, external_id, project_id, type, key, revision, payload, draft (prepared
 *   changes or null), status, created_at, updated_at }
 */
interface ResourceStoreInterface
{
	/** Current revision, or a given revision from history. @throws TrlException trl_not_found */
	public function get(string $id, ?int $revision = null): array;

	/** By project, type and key (stable identifier inside the project), or null. */
	public function find(string $projectId, string $type, string $key): ?array;

	/** @return list<array> resources of a project (optionally of one type) */
	public function listByProject(string $projectId, ?string $type = null): array;

	/**
	 * List with filters (project_id, type, status, key, external_id…), search, sort and paging.
	 *
	 * @return array{items: list<array>, total: int}
	 */
	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array;

	/** Register a resource type: its payload JSON Schema and owner module (called in register()). */
	public function defineType(string $type, array $payloadSchema, string $module, string $description): void;

	/** @return array<string, array{schema:array, module:string, description:string}> */
	public function types(): array;

	/** By external ID of the agent. @throws TrlException trl_not_found */
	public function byExternal(string $externalId): array;

	/**
	 * Create (revision 1): {project_id, type, payload, key?, external_id?, status?}. The payload is
	 * validated against the schema of the type (defineType). Modules that own a resource type (fonts,
	 * entities, actions, integrations, language groups…) write through these methods, never into the table.
	 */
	public function create(array $input, bool $dryRun = false, ?string $note = null): array;

	/** Full replacement: payload (required), key, external_id, status (kept when absent). */
	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array;

	/** Partial change of {key, external_id, status, payload}: JSON Patch or JSON Merge Patch. */
	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array;

	/**
	 * Delete; refused while a working copy, a currently published version or another resource of the
	 * project uses it (old versions — warnings). The caller checked X-Agent-Confirm.
	 *
	 * @return array{id:string, title:string, deleted:bool, warnings:list<array>}
	 */
	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array;

	/**
	 * Who uses the resource: working copies, version snapshots, other resources of the project.
	 *
	 * @return array{resource_id:string, revision:int, working:list<array>, versions:list<array>, resources:list<array>}
	 */
	public function dependents(string $id): array;

	/** Copy all resources of a project into another one (project duplicate); references between the copies are redirected. */
	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array;
}
