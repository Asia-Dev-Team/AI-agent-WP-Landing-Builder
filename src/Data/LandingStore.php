<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Landings: records (trl_landings) and their working copies — the landing document. The only writer of landings: other modules change a landing through
 * LandingStoreInterface, so validation, revisions, the journal and events stay in one place.
 *
 * Record (get()): id, title, external_id, project_id, post_id, name, lang, region, status, revision,
 * published_version_id, live_route_id, working_route_id, created_at, updated_at, published_at
 * (ISO 8601 UTC), created_by, updated_by, document (arrays; empty objects come as []).
 *
 * Saving a document: format upgrade and default sections → meta.name mirrors the record name →
 * validation (schema landing-document, then the blocking checks of the modules —
 * apply_filters(Hooks::VALIDATE_DOCUMENT, [], $document, $landingId, $projectId) — then project isolation of
 * shared resources) → one transaction: row update with the revision check, journal entry with the field
 * diff, do_action(Hooks::LANDING_SAVED, $id, $document, $revision) → after commit: CPT post (name).
 * meta.lang / meta.region are copied to the record columns lang / region.
 *
 * Revisions: every change of the working copy (document, name, external_id) adds one; lifecycle fields
 * (status, published version, routes, publication date, post) change through updateRecord() without a new
 * revision.
 */
final class LandingStore implements LandingStoreInterface
{
	public const STATUSES = ['draft', 'published', 'unpublished', 'archived'];

	/** updateRecord(): lifecycle fields, no new revision. */
	public const SYSTEM_FIELDS = ['status', 'published_version_id', 'live_route_id', 'working_route_id', 'published_at', 'post_id'];

	/** updateRecord(): working-copy fields, a new revision (name is mirrored into meta.name). */
	public const RECORD_FIELDS = ['name', 'external_id'];

	public function __construct(private readonly Container $c)
	{
	}

	public function repository(): LandingRepository
	{
		return $this->c->get(LandingRepository::class);
	}

	// ---------------------------------------------------------------- reading

	/** @throws TrlException trl_not_found */
	public function get(string $id): array
	{
		return $this->present($this->repository()->get($id));
	}

	public function exists(string $id): bool
	{
		return $this->repository()->find($id) !== null;
	}

	public function findByExternal(string $externalId): ?array
	{
		$row = $this->repository()->findByExternal($externalId);
		return $row === null ? null : $this->present($row);
	}

	/** The landing anchored to a trl_landing post (post_type_link, Recrawler), or null. */
	public function findByPostId(int $postId): ?array
	{
		$row = $this->repository()->findByPostId($postId);
		return $row === null ? null : $this->present($row);
	}

	/**
	 * @param array<string, mixed> $filters repository filters (project_id, status, lang, region, external_id…)
	 * @return array{items: list<array>, total: int}
	 */
	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withDocument = false): array
	{
		$res = $this->repository()->list($filters, $search, $orderBy, $order, $limit, $offset, $withDocument ? null : LandingRepository::LIST_COLUMNS);
		return ['items' => array_map(fn (array $row): array => $this->present($row, $withDocument), $res['items']), 'total' => $res['total']];
	}

	/**
	 * LandingStoreInterface: select landings for other modules (sitemap, links, batch operations, reports),
	 * oldest first.
	 *
	 * @param array<string, mixed> $filters project_id, status, lang, region (a value or a list), ids, external_ids
	 *                                      (lists), search (substring of name or external ID)
	 * @param list<string>|null    $columns record fields to return (id and title always); null — every field but
	 *                                      the document; the document only when "document" is asked for
	 * @return array{items: list<array>, total: int}
	 */
	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array
	{
		$map = ['project_id' => 'project_id', 'status' => 'status', 'lang' => 'lang', 'region' => 'region', 'ids' => 'id', 'external_ids' => 'external_id'];
		$where = [];
		$search = null;
		foreach ($filters as $key => $value) {
			if ($key === 'search') {
				$search = is_string($value) && $value !== '' ? $value : null;
				continue;
			}
			if (!isset($map[$key])) {
				throw new \InvalidArgumentException("LandingStore::query(): unknown filter {$key}; allowed: search, " . implode(', ', array_keys($map)) . '.');
			}
			$where[$map[$key]] = is_array($value) ? array_values($value) : $value;
		}
		$withDocument = $columns !== null && in_array('document', $columns, true);
		$res = $this->list($where, $search, 'created_at', 'asc', max(1, min(1000, $limit)), max(0, $offset), $withDocument);
		if ($columns !== null) {
			$keep = array_flip([...$columns, 'id', 'title']);
			$res['items'] = array_map(static fn (array $item): array => array_intersect_key($item, $keep), $res['items']);
		}
		return $res;
	}

	/** Database row → record. */
	public function present(array $row, bool $withDocument = true): array
	{
		$out = [
			'id' => (string) $row['id'],
			'title' => Present::title((string) ($row['name'] ?? ''), (string) $row['id']),
			'external_id' => Present::nullableString($row['external_id'] ?? null),
			'project_id' => (string) ($row['project_id'] ?? ''),
			'post_id' => Present::nullableInt($row['post_id'] ?? null),
			'name' => (string) ($row['name'] ?? ''),
			'lang' => (string) ($row['lang'] ?? ''),
			'region' => Present::nullableString($row['region'] ?? null),
			'status' => (string) ($row['status'] ?? 'draft'),
			'revision' => (int) ($row['revision'] ?? 1),
			'published_version_id' => Present::nullableString($row['published_version_id'] ?? null),
			'live_route_id' => Present::nullableString($row['live_route_id'] ?? null),
			'working_route_id' => Present::nullableString($row['working_route_id'] ?? null),
			'created_at' => Present::date($row['created_at'] ?? null),
			'updated_at' => Present::date($row['updated_at'] ?? null),
			'published_at' => Present::date($row['published_at'] ?? null),
			'created_by' => (int) ($row['created_by'] ?? 0),
			'updated_by' => (int) ($row['updated_by'] ?? 0),
		];
		if ($withDocument) {
			$out['document'] = $this->stateOf($row);
		}
		return $out;
	}

	// ---------------------------------------------------------------- creating

	/**
	 * New landing (draft) with a full document in one call.
	 *
	 * @param array{project_id?: mixed, name?: mixed, external_id?: mixed, document?: mixed, note?: mixed} $input
	 * @param string $basePath where the document sits in the request (error paths), "/document" for POST /landings
	 */
	public function create(array $input, bool $dryRun = false, ?string $note = null, string $action = 'create', string $summary = '', string $basePath = '/document'): array
	{
		$input = self::plain($input);
		$this->assertValid('landing-create', $input);
		$note ??= isset($input['note']) && is_string($input['note']) ? $input['note'] : null;
		$projectId = (string) $input['project_id'];
		if ($this->projects()->find($projectId) === null) {
			throw TrlException::of('trl_validation_failed', "Project {$projectId} does not exist.", '/project_id', $projectId, 'not_found');
		}
		$name = trim((string) $input['name']);
		$externalId = isset($input['external_id']) ? (string) $input['external_id'] : null;
		$this->assertExternalFree($externalId, null);

		$document = $this->newDocument(is_array($input['document'] ?? null) ? $input['document'] : []);
		$document = $this->withName($document, $name);
		$this->validateDocument($document, null, $projectId, $basePath);   // null: the landing is being created (Hooks::VALIDATE_DOCUMENT)
		$id = Ids::new('lnd');

		$row = [
			'id' => $id,
			'external_id' => $externalId,
			'project_id' => $projectId,
			'name' => $name,
			'lang' => self::metaString($document, 'lang'),
			'region' => self::metaString($document, 'region'),
			'status' => 'draft',
		];
		if ($dryRun) {
			$now = gmdate('Y-m-d H:i:s');
			return $this->present($row + ['state' => $document, 'revision' => 1, 'post_id' => null, 'created_at' => $now, 'updated_at' => $now, 'created_by' => get_current_user_id(), 'updated_by' => get_current_user_id()]) + ['dry_run' => true];
		}

		Tx::run(function () use ($row, $document, $id, $projectId, $name, $note, $action, $summary): void {
			$this->projects()->lockForUpdate($projectId);   // a concurrent deletion of the project waits
			$this->repository()->insert($row + ['state' => $this->forStorage($document)]);
			Audit::record($action, 'landing', $id, null, 1, $summary !== '' ? $summary : "Created landing «{$name}» in project {$projectId}.", null, $note);
			do_action(Hooks::LANDING_CREATED, $id, $this->get($id));
			do_action(Hooks::LANDING_SAVED, $id, $document, 1);
			$post = new LandingPost($this->repository());
			Tx::afterCommit(static fn () => $post->sync($id));
		});
		return $this->get($id);
	}

	/**
	 * A new document: the agent's sections over the defaults of every declared section; meta keys the agent
	 * did not give come from data.new_landing_meta.
	 */
	public function newDocument(array $document): array
	{
		$meta = array_key_exists('meta', $document) ? $document['meta'] : [];
		$document = $this->upgrade($document);
		if (is_array($meta) && (array_is_list($meta) === false || $meta === [])) {
			$newMeta = $this->defaults()->get('data.new_landing_meta');
			$document['meta'] = $meta + (is_array($newMeta) ? $newMeta : []) + DataSchemas::META_DEFAULT;
		}
		return $document;
	}

	// ---------------------------------------------------------------- saving

	/** LandingStoreInterface: replace the working-copy document. */
	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array
	{
		return $this->save($id, $document, $expectedRevision, $action, $summary, $dryRun, $note);
	}

	/**
	 * Save the working copy: a new document (null — keep the current one) and/or record fields
	 * (name, external_id).
	 *
	 * @param array{name?: string, external_id?: ?string} $record
	 * @param string $basePath where the document sits in the request (error paths)
	 */
	public function save(string $id, ?array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null, array $record = [], string $basePath = ''): array
	{
		$document = $document === null ? null : self::plain($document);
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$old = $this->stateOf($current);
		$document = $document === null ? $old : $this->upgrade($document);

		if (array_key_exists('name', $record)) {
			$name = trim((string) $record['name']);
		} elseif (is_array($document['meta'] ?? null) && is_string($document['meta']['name'] ?? null) && trim($document['meta']['name']) !== '') {
			$name = trim($document['meta']['name']);
		} else {
			$name = (string) $current['name'];
		}
		if ($name === '' || mb_strlen($name) > 255) {
			throw TrlException::of('trl_validation_failed', 'The name must be 1 to 255 characters.', array_key_exists('name', $record) ? '/name' : $basePath . '/meta/name', $id, 'invalid_name');
		}
		$document = $this->withName($document, $name);
		$externalId = array_key_exists('external_id', $record) ? ($record['external_id'] === null ? null : (string) $record['external_id']) : Present::nullableString($current['external_id']);

		$this->validateDocument($document, $id, (string) $current['project_id'], $basePath);
		if ($externalId !== Present::nullableString($current['external_id'])) {
			$this->assertExternalFree($externalId, $id);
		}

		$diff = JsonDiff::diff(
			['name' => (string) $current['name'], 'external_id' => Present::nullableString($current['external_id']), 'document' => $old],
			['name' => $name, 'external_id' => $externalId, 'document' => $document],
		);
		if ($diff === []) {
			return $this->present($current) + ['unchanged' => true] + ($dryRun ? ['dry_run' => true] : []);
		}

		$fields = [
			'name' => $name,
			'lang' => self::metaString($document, 'lang'),
			'region' => self::metaString($document, 'region'),
		];
		if ($externalId !== Present::nullableString($current['external_id'])) {
			$fields['external_id'] = $externalId;
		}
		if ($dryRun) {
			return $this->present(array_merge($current, $fields, ['state' => $document, 'revision' => $expectedRevision + 1, 'updated_at' => gmdate('Y-m-d H:i:s'), 'updated_by' => get_current_user_id()])) + ['dry_run' => true];
		}

		$renamed = $name !== (string) $current['name'];
		Tx::run(function () use ($id, $fields, $document, $expectedRevision, $action, $summary, $diff, $note, $name, $renamed): void {
			$row = $this->repository()->update($id, $fields + ['state' => $this->forStorage($document)], $expectedRevision);
			Audit::record($action, 'landing', $id, $expectedRevision, (int) $row['revision'], $summary !== '' ? $summary : "Updated landing «{$name}».", $diff, $note);
			do_action(Hooks::LANDING_SAVED, $id, $document, (int) $row['revision']);
			if ($renamed) {
				$post = new LandingPost($this->repository());
				Tx::afterCommit(static fn () => $post->sync($id));
			}
		});
		return $this->get($id);
	}

	/**
	 * Change part of the document: JSON Patch (list of operations) or JSON Merge Patch (object). A patch is
	 * applied whole or not at all.
	 */
	public function patch(string $id, array $patch, bool $jsonPatch, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$document = $this->stateOf($current);
		$document = $jsonPatch ? JsonPatch::apply($document, $patch) : JsonPatch::merge($document, $patch);
		$summary = $jsonPatch ? 'JSON Patch: ' . count($patch) . ' operation(s).' : 'JSON Merge Patch of the document.';
		return $this->save($id, $document, $expectedRevision, 'update', $summary, $dryRun, $note);
	}

	/**
	 * LandingStoreInterface: record fields outside the document. Lifecycle fields (SYSTEM_FIELDS) change
	 * without a new revision; name and external_id are working-copy changes (new revision). With
	 * $expectedRevision the revision must still be that one.
	 */
	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array
	{
		$unknown = array_diff(array_keys($fields), [...self::SYSTEM_FIELDS, ...self::RECORD_FIELDS]);
		if ($unknown !== []) {
			throw new \InvalidArgumentException('LandingStore::updateRecord(): unknown fields ' . implode(', ', $unknown) . '.');
		}
		if (array_key_exists('status', $fields) && !in_array($fields['status'], self::STATUSES, true)) {
			throw TrlException::of('trl_validation_failed', 'Unknown landing status.', '/status', $id, 'enum', self::STATUSES);
		}
		return Tx::run(function () use ($id, $fields, $expectedRevision, $action, $summary): array {
			$current = $this->repository()->lockForUpdate($id);
			if ($expectedRevision !== null) {
				$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
			}
			$record = array_intersect_key($fields, array_flip(self::RECORD_FIELDS));
			$system = array_intersect_key($fields, array_flip(self::SYSTEM_FIELDS));
			if ($record !== []) {
				$this->save($id, null, (int) $current['revision'], $action, $summary, false, null, $record);
				$current = $this->repository()->get($id);
			}
			if ($system !== []) {
				$before = array_intersect_key($this->present($current, false), $system);
				$row = $this->repository()->updateSystem($id, $system, (int) $current['revision']);
				$diff = JsonDiff::diff($before, array_intersect_key($this->present($row, false), $system));
				if ($diff !== []) {
					Audit::record($action, 'landing', $id, (int) $row['revision'], (int) $row['revision'], $summary, $diff);
				}
			}
			return $this->get($id);
		});
	}

	// ---------------------------------------------------------------- deleting

	/**
	 * Delete a landing with its versions, render cache, preview links and dependency rows; the CPT post is
	 * deleted after the commit (media attachments stay). A published landing must be unpublished first.
	 * Public routes (redirects, 410) are kept — the routing module releases the reservation on
	 * trl_landing_deleted.
	 */
	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$this->assertNotPublished($current);
		$result = ['id' => $id, 'title' => Present::title((string) $current['name'], $id), 'deleted' => !$dryRun];
		if ($dryRun) {
			return $result + ['versions' => count($this->versionIds($id)), 'dry_run' => true];
		}
		$postId = Present::nullableInt($current['post_id']);
		$versions = Tx::run(function () use ($id, $expectedRevision, $note, $postId): int {
			$locked = $this->repository()->lockForUpdate($id);
			$this->assertNotPublished($locked);
			do_action(Hooks::LANDING_DELETING, $id, $this->present($locked, false));
			$versions = $this->cascade($id);
			if (!$this->repository()->delete($id, $expectedRevision)) {
				throw TrlException::notFound('Landing', $id);
			}
			Audit::record('delete', 'landing', $id, $expectedRevision, null, "Deleted landing «{$locked['name']}» of project {$locked['project_id']} ({$versions} version(s)).", null, $note);
			do_action(Hooks::LANDING_DELETED, $id);
			$post = new LandingPost($this->repository());
			Tx::afterCommit(static fn () => $post->delete($postId));
			return $versions;
		});
		return $result + ['versions' => $versions];
	}

	// ---------------------------------------------------------------- copying

	/**
	 * Copy of a landing as a new draft. Node IDs are kept; external_id, the public path (route) and
	 * canonical are not copied. Into another project: references to resources of other projects,
	 * analytics connections and links are dropped.
	 */
	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('landing-duplicate', $input);
		$note ??= isset($input['note']) && is_string($input['note']) ? $input['note'] : null;
		$source = $this->repository()->get($id);
		$sourceProject = (string) $source['project_id'];
		$target = isset($input['project_id']) ? (string) $input['project_id'] : $sourceProject;
		if ($target !== $sourceProject && $this->projects()->find($target) === null) {
			throw TrlException::of('trl_validation_failed', "Project {$target} does not exist.", '/project_id', $target, 'not_found');
		}
		$document = $this->stateOf($source);
		$dropped = [];
		$document = $this->dropNeverCopied($document, $dropped);
		if ($source['external_id'] !== null && $source['external_id'] !== '' && !array_key_exists('external_id', $input)) {
			$dropped[] = ['path' => '/external_id', 'reason' => 'never_copied'];
		}
		if ($target !== $sourceProject) {
			$document = $this->transplant($document, $target, $dropped);
		}
		$name = isset($input['name']) ? trim((string) $input['name']) : mb_substr((string) $source['name'] . (string) $this->defaults()->get('data.copy_suffix'), 0, 255);
		$created = $this->create(
			['project_id' => $target, 'name' => $name, 'external_id' => $input['external_id'] ?? null, 'document' => $document],
			$dryRun,
			$note,
			'duplicate',
			"Copy of landing {$id} «{$source['name']}».",
			'',
		);
		return $created + ['source_id' => $id, 'dropped' => $dropped];
	}

	/** Remove what is never copied to another landing: the public path and canonical. */
	public function dropNeverCopied(array $document, array &$dropped): array
	{
		$doc = $this->c->get(Document::class);
		if ($doc->hasSection('route') && array_key_exists('route', $document)) {
			$default = $doc->skeleton()['route'];
			if (!Json::equals($document['route'], $default)) {
				$document['route'] = $default;
				$dropped[] = ['path' => '/route', 'reason' => 'never_copied'];
			}
		}
		if (is_array($document['seo'] ?? null) && array_key_exists('canonical', $document['seo'])) {
			if ($document['seo']['canonical'] !== null) {
				$dropped[] = ['path' => '/seo/canonical', 'reason' => 'never_copied'];
			}
			unset($document['seo']['canonical']);
		}
		return $document;
	}

	/**
	 * Data moving into another project: drop references to resources that are not the target project's,
	 * analytics connections (and event recipients that used them) and links to other landings.
	 */
	public function transplant(array $document, string $targetProject, array &$dropped): array
	{
		$document = (new ProjectIsolation($this->c))->clean($document, $targetProject, $dropped);
		$document = self::dropConnections($document, $dropped);
		$doc = $this->c->get(Document::class);
		if ($doc->hasSection('links') && array_key_exists('links', $document)) {
			$default = $doc->skeleton()['links'];
			if (!Json::equals($document['links'], $default)) {
				$document['links'] = $default;
				$dropped[] = ['path' => '/links', 'reason' => 'foreign_links'];
			}
		}
		return $document;
	}

	/** Drop integrations.connections and the event recipients that point to them. */
	public static function dropConnections(array $document, array &$dropped): array
	{
		$connections = is_array($document['integrations'] ?? null) ? ($document['integrations']['connections'] ?? null) : null;
		if (!is_array($connections) || $connections === []) {
			return $document;
		}
		$ids = [];
		foreach ($connections as $key => $connection) {
			if (is_array($connection) && isset($connection['id']) && is_scalar($connection['id'])) {
				$ids[] = (string) $connection['id'];
			} elseif (is_string($key)) {
				$ids[] = $key;
			}
		}
		$document['integrations']['connections'] = [];
		$dropped[] = ['path' => '/integrations/connections', 'reason' => 'foreign_connections', 'ids' => $ids];
		if (is_array($document['events'] ?? null)) {
			foreach ($document['events'] as $eventKey => $event) {
				if (!is_array($event) || !is_array($event['recipients'] ?? null)) {
					continue;
				}
				$kept = [];
				foreach ($event['recipients'] as $i => $recipient) {
					$connection = is_array($recipient) ? ($recipient['connection'] ?? null) : null;
					if (is_string($connection) && in_array($connection, $ids, true)) {
						$dropped[] = ['path' => '/events/' . JsonPointer::escape((string) $eventKey) . '/recipients/' . $i, 'reason' => 'foreign_connections', 'entity_id' => $connection];
						continue;
					}
					$kept[] = $recipient;
				}
				$document['events'][$eventKey]['recipients'] = $kept;
			}
		}
		return $document;
	}

	// ---------------------------------------------------------------- validation

	/**
	 * Blocking checks of a document: schema landing-document, module checks (Hooks::VALIDATE_DOCUMENT) and
	 * project isolation of shared resources. $landingId — null while the landing is being created.
	 *
	 * @throws TrlException trl_validation_failed with every problem (paths prefixed with $basePath)
	 */
	public function validateDocument(array $document, ?string $landingId, ?string $projectId, string $basePath = ''): void
	{
		$errors = $this->schemas()->validate(Document::SCHEMA_NAME, $document, $basePath, $landingId);
		if ($errors === []) {
			// Module checks see only documents that passed the schema.
			$more = apply_filters(Hooks::VALIDATE_DOCUMENT, [], $document, $landingId, $projectId);
			foreach (is_array($more) ? $more : [] as $e) {
				if (is_array($e) && isset($e['code']) && is_string($e['code'])) {
					$errors[] = self::rebase($e, $basePath, $landingId);
				}
			}
			if ($projectId !== null) {
				// The resolve part checks the same references once the landing exists: one report per path and kind.
				$reported = [];
				foreach ($errors as $e) {
					$kind = self::referenceProblem($e);
					if ($kind !== null && is_string($e['path'] ?? null)) {
						$reported[$e['path'] . '|' . $kind] = true;
					}
				}
				foreach ((new ProjectIsolation($this->c))->errors($document, $projectId, $basePath, $landingId) as $e) {
					if (!isset($reported[$e['path'] . '|' . self::referenceProblem($e)])) {
						$errors[] = $e;
					}
				}
			}
		}
		if ($errors !== []) {
			throw TrlException::validation($errors, 'The landing document is invalid: ' . count($errors) . ' problem(s).');
		}
	}

	/** Document of a row: upgraded to the current format, every declared section present. */
	public function stateOf(array $row): array
	{
		return $this->upgrade(is_array($row['state'] ?? null) ? $row['state'] : []);
	}

	/** Document as stored and output: empty objects as {} by the schema. */
	public function forStorage(array $document): mixed
	{
		return $this->schemas()->normalize(Document::SCHEMA_NAME, $document);
	}

	// ---------------------------------------------------------------- internals

	private function upgrade(array $document): array
	{
		if (!array_key_exists('format_version', $document)) {
			$document = ['format_version' => TRL_FORMAT_VERSION] + $document;
		}
		return $this->c->get(Document::class)->upgrade($document);
	}

	private function withName(array $document, string $name): array
	{
		if (array_key_exists('meta', $document) && is_array($document['meta']) && ($document['meta'] === [] || !array_is_list($document['meta']))) {
			$document['meta'] = ['name' => $name] + $document['meta'];
		}
		return $document;
	}

	/** "missing" / "foreign" for errors about a shared-resource reference, null for anything else. */
	private static function referenceProblem(array $e): ?string
	{
		$code = (string) ($e['code'] ?? '');
		$reason = (string) ($e['reason'] ?? '');
		if (in_array($code, ['trl_data_foreign_resource', 'trl_data_resource_foreign'], true) || $reason === 'foreign_project') {
			return 'foreign';
		}
		if ($code === 'trl_data_resource_missing' || in_array($reason, ['not_found', 'resource_not_found'], true)) {
			return 'missing';
		}
		return null;
	}

	private static function metaString(array $document, string $key): string
	{
		$meta = $document['meta'] ?? null;
		return is_array($meta) && is_string($meta[$key] ?? null) ? $meta[$key] : '';
	}

	private static function rebase(array $e, string $basePath, ?string $landingId): array
	{
		$path = isset($e['path']) && is_string($e['path']) ? $basePath . $e['path'] : ($basePath !== '' ? $basePath : null);
		return Errors::item(
			(string) $e['code'],
			isset($e['message']) && is_string($e['message']) ? $e['message'] : null,
			$path,
			isset($e['entity_id']) && is_string($e['entity_id']) ? $e['entity_id'] : $landingId,
			isset($e['reason']) && is_string($e['reason']) ? $e['reason'] : null,
			isset($e['allowed']) && is_array($e['allowed']) ? $e['allowed'] : null,
			isset($e['retryable']) ? (bool) $e['retryable'] : null,
		);
	}

	/**
	 * Documents are plain arrays inside the module, as the API decodes them; a PHP caller may pass objects
	 * (stdClass for {}): one JSON round trip at the entry, so no check below meets an object.
	 */
	private static function plain(array $value): array
	{
		$hasObject = false;
		array_walk_recursive($value, static function (mixed $v) use (&$hasObject): void {
			$hasObject = $hasObject || is_object($v);
		});
		return $hasObject ? (array) json_decode((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true) : $value;
	}

	private function assertValid(string $schema, array $input): void
	{
		$errors = $this->schemas()->validate($schema, $input);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
	}

	private function assertRevision(string $id, int $current, int $expected): void
	{
		if ($current === $expected) {
			return;
		}
		$message = sprintf('Landing %s was changed by another request: expected revision %d, current %d.', $id, $expected, $current);
		throw new TrlException('trl_revision_conflict', $message, [
			Errors::item('trl_revision_conflict', $message, '/revision', $id, 'stale_revision', [$current]),
		], null, ['current_revision' => $current, 'expected_revision' => $expected]);
	}

	private function assertNotPublished(array $row): void
	{
		if (($row['status'] ?? '') === 'published') {
			$id = (string) $row['id'];
			throw TrlException::of('trl_conflict', "Landing {$id} is published: unpublish it first, then delete it.", '/status', $id, 'published', ['draft', 'unpublished', 'archived']);
		}
	}

	private function assertExternalFree(?string $externalId, ?string $selfId): void
	{
		if ($externalId === null) {
			return;
		}
		$found = $this->repository()->findByExternal($externalId);
		if ($found !== null && (string) $found['id'] !== $selfId) {
			throw TrlException::of('trl_conflict', "external_id \"{$externalId}\" is already used by landing {$found['id']}.", '/external_id', (string) $found['id'], 'duplicate');
		}
	}

	/** @return list<string> */
	private function versionIds(string $landingId): array
	{
		global $wpdb;
		$table = $this->schema()->table('versions');
		$ids = $wpdb->get_col($wpdb->prepare("SELECT `id` FROM `{$table}` WHERE `landing_id` = %s", $landingId));
		$this->failOnError();
		return array_map('strval', is_array($ids) ? $ids : []);
	}

	/** Rows that belong to the landing only. @return int deleted versions */
	private function cascade(string $landingId): int
	{
		global $wpdb;
		$s = $this->schema();
		$versions = $s->table('versions');
		$deps = $s->table('dependencies');
		$ids = $this->versionIds($landingId);
		foreach (array_chunk($ids, 200) as $chunk) {
			$in = implode(', ', array_fill(0, count($chunk), '%s'));
			$this->exec($wpdb->prepare('DELETE FROM `' . $s->table('render_cache') . "` WHERE `version_id` IN ({$in})", ...$chunk));
			$this->exec($wpdb->prepare("DELETE FROM `{$deps}` WHERE `from_type` = 'version' AND `from_id` IN ({$in})", ...$chunk));
		}
		$this->exec($wpdb->prepare("DELETE FROM `{$versions}` WHERE `landing_id` = %s", $landingId));
		$this->exec($wpdb->prepare("DELETE FROM `{$deps}` WHERE `from_type` = 'landing' AND `from_id` = %s", $landingId));
		$this->exec($wpdb->prepare('DELETE FROM `' . $s->table('preview_tokens') . '` WHERE `landing_id` = %s', $landingId));
		$this->exec($wpdb->prepare('DELETE FROM `' . $s->table('links') . '` WHERE `from_landing` = %s', $landingId));
		return count($ids);
	}

	private function exec(string $sql): void
	{
		global $wpdb;
		if ($wpdb->query($sql) === false) {
			error_log('[ai-agent-wp-landing-builder] database error (data): ' . (string) $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
	}

	private function failOnError(): void
	{
		global $wpdb;
		if ((string) $wpdb->last_error !== '') {
			error_log('[ai-agent-wp-landing-builder] database error (data): ' . (string) $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
	}

	private function projects(): ProjectRepository
	{
		return $this->c->get(ProjectRepository::class);
	}

	private function schemas(): SchemaRegistry
	{
		return $this->c->get(SchemaRegistry::class);
	}

	private function defaults(): Defaults
	{
		return $this->c->get(Defaults::class);
	}

	private function schema(): Schema
	{
		return $this->c->has(Schema::class) ? $this->c->get(Schema::class) : new Schema();
	}
}
