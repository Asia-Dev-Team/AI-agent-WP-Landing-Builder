<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Repository;

/**
 * Table trl_landings: the working copy of a landing (state = landing document)
 * and its lifecycle fields.
 *
 * update() of the base class always increases the revision: it is used for changes of the working copy
 * (document, name, external ID). Lifecycle fields (status, published version, routes, publication date,
 * CPT anchor) change through updateSystem() / setPostId() without a new revision: they are not edits of
 * the working copy, and a publication must not invalidate the If-Match the agent holds.
 */
class LandingRepository extends Repository
{
	protected const TABLE = 'landings';
	protected const JSON = ['state'];
	protected const ID_PREFIX = 'lnd';
	protected const ENTITY = 'Landing';
	protected const SEARCH = ['name', 'external_id'];
	protected const SORTABLE = ['name', 'created_at', 'updated_at', 'published_at'];

	/** Columns of a list item (without the document). */
	public const LIST_COLUMNS = [
		'external_id', 'project_id', 'post_id', 'name', 'lang', 'region', 'status', 'revision',
		'published_version_id', 'live_route_id', 'working_route_id',
		'created_at', 'updated_at', 'published_at', 'created_by', 'updated_by',
	];

	/** Lifecycle fields written by updateSystem(): column => kind. */
	public const SYSTEM_COLUMNS = [
		'status' => 'string',
		'published_version_id' => 'id',
		'live_route_id' => 'id',
		'working_route_id' => 'id',
		'published_at' => 'datetime',
		'post_id' => 'int',
	];

	public function countByProject(string $projectId): int
	{
		return $this->list(['project_id' => $projectId], null, null, null, 1, 0, ['id'])['total'];
	}

	/** The landing anchored to a CPT post, or null. */
	public function findByPostId(int $postId): ?array
	{
		$items = $this->list(['post_id' => $postId], null, null, null, 1, 0)['items'];
		return $items[0] ?? null;
	}

	/**
	 * Link the landing to its CPT post (no new revision). False — there is no such landing (anymore).
	 */
	public function setPostId(string $id, ?int $postId): bool
	{
		global $wpdb;
		$sql = $postId === null
			? $wpdb->prepare('UPDATE `' . $this->tableName() . '` SET `post_id` = NULL WHERE `id` = %s', $id)
			: $wpdb->prepare('UPDATE `' . $this->tableName() . '` SET `post_id` = %d WHERE `id` = %s', $postId, $id);
		$result = $wpdb->query($sql);
		if ($result === false) {
			throw $this->failure();
		}
		return (int) $result > 0 || $this->find($id) !== null;
	}

	/**
	 * Change lifecycle fields (SYSTEM_COLUMNS) in one statement without a new revision; updated_at and
	 * updated_by are refreshed. With $expectedRevision the row changes only while its revision is that one.
	 *
	 * @param array<string, mixed> $fields
	 * @return array the row after the update
	 * @throws TrlException trl_not_found, trl_revision_conflict, trl_internal
	 */
	public function updateSystem(string $id, array $fields, ?int $expectedRevision = null): array
	{
		global $wpdb;
		$sets = [];
		$values = [];
		foreach ($fields as $column => $value) {
			$kind = self::SYSTEM_COLUMNS[$column] ?? null;
			if ($kind === null) {
				throw new \InvalidArgumentException(static::class . "::updateSystem(): {$column} is not a lifecycle field.");
			}
			if ($value === null) {
				if ($column === 'status') {
					throw new \InvalidArgumentException(static::class . '::updateSystem(): status cannot be NULL.');
				}
				$sets[] = "`{$column}` = NULL";
				continue;
			}
			switch ($kind) {
				case 'int':
					if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
						throw new \InvalidArgumentException(static::class . "::updateSystem(): {$column} must be an integer.");
					}
					$sets[] = "`{$column}` = %d";
					$values[] = (int) $value;
					break;
				case 'datetime':
					$sets[] = "`{$column}` = %s";
					$values[] = self::dbDate($value) ?? throw new \InvalidArgumentException(static::class . "::updateSystem(): {$column} is not a date.");
					break;
				default:
					if (!is_string($value)) {
						throw new \InvalidArgumentException(static::class . "::updateSystem(): {$column} must be a string.");
					}
					$sets[] = "`{$column}` = %s";
					$values[] = $value;
			}
		}
		if ($sets === []) {
			return $this->get($id);
		}
		$sets[] = '`updated_at` = %s';
		$values[] = gmdate('Y-m-d H:i:s');
		$sets[] = '`updated_by` = %d';
		$values[] = get_current_user_id();
		$sql = 'UPDATE `' . $this->tableName() . '` SET ' . implode(', ', $sets) . ' WHERE `id` = %s';
		$values[] = $id;
		if ($expectedRevision !== null) {
			$sql .= ' AND `revision` = %d';
			$values[] = $expectedRevision;
		}
		$result = $wpdb->query($wpdb->prepare($sql, ...$values));
		if ($result === false) {
			throw $this->failure();
		}
		$row = $this->get($id);
		if ((int) $result === 0 && $expectedRevision !== null && (int) $row['revision'] !== $expectedRevision) {
			$message = sprintf('Landing %s was changed by another request: expected revision %d, current %d.', $id, $expectedRevision, (int) $row['revision']);
			throw new TrlException('trl_revision_conflict', $message, [
				Errors::item('trl_revision_conflict', $message, '/revision', $id, 'stale_revision', [(int) $row['revision']]),
			], null, ['current_revision' => (int) $row['revision'], 'expected_revision' => $expectedRevision]);
		}
		return $row;
	}

	/** 'Y-m-d H:i:s' UTC from a database date, an ISO 8601 string, a timestamp or a DateTimeInterface; null if not a date. */
	public static function dbDate(mixed $value): ?string
	{
		$utc = new \DateTimeZone('UTC');
		if ($value instanceof \DateTimeInterface) {
			return \DateTimeImmutable::createFromInterface($value)->setTimezone($utc)->format('Y-m-d H:i:s');
		}
		if (is_int($value)) {
			return (new \DateTimeImmutable('@' . $value))->setTimezone($utc)->format('Y-m-d H:i:s');
		}
		if (!is_string($value)) {
			return null;
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) === 1) {
			return $value;
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value) === 1) {
			try {
				return (new \DateTimeImmutable($value, $utc))->setTimezone($utc)->format('Y-m-d H:i:s');
			} catch (\Exception) {
				return null;
			}
		}
		return null;
	}

	private function failure(): TrlException
	{
		global $wpdb;
		error_log('[ai-agent-wp-landing-builder] database error in ' . $this->tableName() . ': ' . (string) $wpdb->last_error);
		return new TrlException('trl_internal', 'Database error.');
	}
}
