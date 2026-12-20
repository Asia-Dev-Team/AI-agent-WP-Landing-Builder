<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Storage;

/**
 * Persistence of shared resources: tables trl_resources (current state + prepared changes) and
 * trl_resource_revisions (history). The store (ResourceStore) holds all rules; this layer only reads
 * and writes rows.
 *
 * Row: { id, external_id, project_id, type, key, payload, revision, draft_payload, draft_base_revision,
 *        status, created_at, updated_at, created_by, updated_by } — `key` is the column `res_key`;
 *        payload/draft_payload are decoded JSON; dates 'Y-m-d H:i:s' UTC.
 * Revision row: { resource_id, revision, payload?, note, created_at, created_by }.
 */
interface ResourceRowsInterface
{
	public function find(string $id): ?array;

	/** Row locked until the end of the transaction (SELECT … FOR UPDATE; inside Tx::run). */
	public function lock(string $id): ?array;

	public function findByExternal(string $externalId): ?array;

	public function findByKey(string $projectId, string $type, string $key): ?array;

	/**
	 * @param array<string, mixed> $filters project_id, type, status (value or list)
	 * @return array{items: list<array>, total: int}
	 */
	public function list(array $filters, ?string $search, string $orderBy, string $order, int $limit, int $offset): array;

	/** Insert a row (id given; revision as given). */
	public function insert(array $row): void;

	/**
	 * Change columns of a row whose revision is still $expectedRevision. $bump — revision + 1 (a new content
	 * revision); without it the revision stays (prepared changes, i.e. the draft columns).
	 *
	 * @return array|null the row after the update; null — the revision has changed (or no such row)
	 */
	public function update(string $id, array $fields, int $expectedRevision, bool $bump): ?array;

	/** Delete the row and its history. */
	public function delete(string $id): void;

	public function insertRevision(string $id, int $revision, mixed $payload, ?string $note): void;

	public function revision(string $id, int $revision): ?array;

	/** @return array{items: list<array>, total: int} newest first */
	public function revisions(string $id, int $limit, int $offset, bool $withPayload): array;
}
