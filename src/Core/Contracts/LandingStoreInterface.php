<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Data module (A1). Storage of landings (working copy). Other modules change a landing only through
 * this interface, so validation, revisions, dependencies and the journal stay in one place.
 * Container id: LandingStoreInterface::class. (Signatures follow the implementation Data\LandingStore;
 * whoever changes one changes both.)
 *
 * Landing record: { id, title, external_id, project_id, post_id, name, lang, region, status, revision,
 *   published_version_id, live_route_id, working_route_id, created_at, updated_at, published_at,
 *   created_by, updated_by, document (the working copy: landing document, current format_version) }
 *
 * Revisions: only the document, name and external_id change the revision (the agent's If-Match).
 * Lifecycle fields — status, published_version_id, live_route_id, working_route_id, published_at,
 * post_id — are written by Lifecycle and Routing without a new revision (updateRecord with null).
 */
interface LandingStoreInterface
{
	/** @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_not_found */
	public function get(string $id): array;

	public function exists(string $id): bool;

	/** By external ID of the agent, or null. */
	public function findByExternal(string $externalId): ?array;

	/** By the id of its CPT anchor post (post_type_link, Recrawler), or null. */
	public function findByPostId(int $postId): ?array;

	/**
	 * Select landings (for sitemap, linking, batch operations, reports).
	 * $filters: project_id, status, lang, region, ids (list), external_ids (list), search (name/external id).
	 * $columns: record fields to return (document is heavy — ask for it only when needed).
	 *
	 * @return array{items: list<array>, total: int}
	 */
	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array;

	/**
	 * Replace the working-copy document after validation (document schema + every module validator
	 * that applies on save), with optimistic concurrency: $expectedRevision must equal the stored one
	 * (else trl_revision_conflict). Updates revision, dependencies of the working copy, journal entry
	 * ($action, $summary, field diff). Runs in a transaction. $dryRun — validate and return the would-be
	 * record without saving.
	 *
	 * @return array the updated landing record
	 */
	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array;

	/**
	 * Update record fields that are not part of the document — status, published_version_id,
	 * live_route_id, working_route_id, published_at, post_id (Lifecycle, Routing) and name, external_id.
	 * Lifecycle fields never change the revision; name/external_id do. $expectedRevision — the same
	 * concurrency rule as saveDocument; null — internal update without a revision check (still journaled).
	 */
	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array;

	/**
	 * New landing (draft) with a full document: {project_id, name, external_id?, document?}. Used by the
	 * API and by Lifecycle (import, from a template). $basePath — where the document sits in the request,
	 * for error paths.
	 */
	public function create(array $input, bool $dryRun = false, ?string $note = null, string $action = 'create', string $summary = '', string $basePath = '/document'): array;

	/**
	 * Delete a landing that is not published, with its versions, render cache, preview links and
	 * dependency rows (fires trl_landing_deleting / trl_landing_deleted inside the transaction).
	 */
	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array;

	/** Copy as a new draft (node IDs kept; external_id, route and canonical not copied). */
	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array;
}
