<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Store;

use AsiaDevTeam\LandingBuilder\Core\Contracts\VersionReaderInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Repository;

/**
 * Immutable versions of landings (table trl_versions): a self-contained snapshot
 * (built by SnapshotServiceInterface), its dependency manifest, number (1, 2, … per landing), checksum of
 * the snapshot, note, author and time. Versions are never changed; they go only with their landing.
 *
 * Record: { id, landing_id, number, checksum, note, created_at (ISO), created_by, snapshot?, deps? } (snapshot and
 * deps — when the snapshot was read).
 */
final class VersionStore extends Repository implements VersionReaderInterface
{
	protected const TABLE = 'versions';
	protected const JSON = ['snapshot', 'deps'];
	protected const ID_PREFIX = 'ver';
	protected const ENTITY = 'Version';
	protected const SORTABLE = ['number', 'created_at'];
	protected const DEFAULT_ORDERBY = 'number';

	private const LIGHT = ['landing_id', 'number', 'checksum', 'note', 'created_at', 'created_by'];

	/** SHA-256 of the snapshot JSON: equal snapshots — equal checksums (re-publishing an unchanged page reuses its version). */
	public static function checksum(array $snapshot): string
	{
		return hash('sha256', Json::encode($snapshot));
	}

	/** @throws TrlException trl_not_found */
	public function version(string $id, bool $withSnapshot = true): array
	{
		return self::present($withSnapshot ? $this->get($id) : $this->light(['id' => $id])[0] ?? throw TrlException::notFound(self::ENTITY, $id));
	}

	/**
	 * A version of the landing by id or number ("12", 12), looked up together with the landing: a version of
	 * another landing is "not found" without reading its snapshot.
	 *
	 * @throws TrlException trl_not_found
	 */
	public function ofLanding(string $landingId, string|int $ref, bool $withSnapshot = true, string $path = '/version'): array
	{
		$byNumber = is_int($ref) || preg_match('/^\d{1,9}$/D', $ref) === 1;
		$filters = ['landing_id' => $landingId] + ($byNumber ? ['number' => (int) $ref] : ['id' => (string) $ref]);
		$rows = $this->list($filters, null, null, null, 1, 0, $withSnapshot ? null : self::LIGHT)['items'];
		if ($rows === []) {
			throw new TrlException('trl_not_found', "Version {$ref} of landing {$landingId} not found.", [
				Errors::item('trl_not_found', 'Version not found for this landing.', $path, (string) $ref, 'version_not_found'),
			]);
		}
		return self::present($rows[0]);
	}

	/** Latest version of the landing (no snapshot), or null. */
	public function latest(string $landingId): ?array
	{
		$rows = $this->light(['landing_id' => $landingId]);
		return $rows === [] ? null : self::present($rows[0]);
	}

	/** The version before number $number (no snapshot), or null. */
	public function before(string $landingId, int $number): ?array
	{
		$rows = $this->light(['landing_id' => $landingId, 'number <' => $number]);
		return $rows === [] ? null : self::present($rows[0]);
	}

	/** @return array{items: list<array>, total: int} newest first, no snapshots */
	public function versions(string $landingId, int $limit, int $offset): array
	{
		$res = $this->list(['landing_id' => $landingId], null, 'number', 'desc', max(1, $limit), max(0, $offset), self::LIGHT);
		return ['items' => array_map([self::class, 'present'], $res['items']), 'total' => $res['total']];
	}

	/**
	 * New version inside the caller's transaction. The caller holds the lock of the landing row (publications of
	 * one landing are serialized by it); the next number is read with a locking read, so it is the latest committed.
	 */
	public function create(string $landingId, array $snapshot, ?string $note, string $id): array
	{
		global $wpdb;
		if (!Tx::active()) {
			throw new \LogicException('VersionStore::create() must run inside Tx::run().');
		}
		$last = $wpdb->get_var($wpdb->prepare('SELECT `number` FROM `' . $this->tableName() . '` WHERE `landing_id` = %s ORDER BY `number` DESC LIMIT 1 FOR UPDATE', $landingId));
		if ((string) $wpdb->last_error !== '') {
			error_log('[ai-agent-wp-landing-builder] database error (versions): ' . $wpdb->last_error);
			throw new TrlException('trl_internal', 'Database error.');
		}
		$json = Json::encode($snapshot);
		$this->insert([
			'id' => $id,
			'landing_id' => $landingId,
			'number' => $last === null ? 1 : ((int) $last) + 1,
			'snapshot' => $snapshot,
			'deps' => is_array($snapshot['deps'] ?? null) ? $snapshot['deps'] : [],
			'checksum' => hash('sha256', $json),
			'note' => $note === null ? null : mb_substr($note, 0, 2000),
		]);
		return $this->version($id, false);
	}

	/**
	 * Landing of each version id.
	 *
	 * @param list<string> $ids
	 * @return array<string, string> version id => landing id
	 */
	public function landingsOf(array $ids): array
	{
		$out = [];
		foreach (array_chunk(array_values(array_unique($ids)), 100) as $chunk) {
			foreach ($this->list(['id' => $chunk], null, null, null, 100, 0, ['landing_id'])['items'] as $r) {
				$out[(string) $r['id']] = (string) $r['landing_id'];
			}
		}
		return $out;
	}

	/** @return list<array> light rows, newest first */
	private function light(array $filters): array
	{
		return $this->list($filters, null, 'number', 'desc', 1, 0, self::LIGHT)['items'];
	}

	private static function present(array $row): array
	{
		$out = [
			'id' => (string) $row['id'],
			'landing_id' => (string) $row['landing_id'],
			'number' => (int) $row['number'],
			'checksum' => (string) ($row['checksum'] ?? ''),
			'note' => $row['note'] ?? null,
			'created_at' => isset($row['created_at']) ? str_replace(' ', 'T', (string) $row['created_at']) . 'Z' : null,
			'created_by' => (int) ($row['created_by'] ?? 0),
		];
		if (array_key_exists('snapshot', $row)) {
			$out['snapshot'] = is_array($row['snapshot']) ? $row['snapshot'] : throw new TrlException('trl_internal', 'Stored version snapshot is damaged.');
			$out['deps'] = is_array($row['deps'] ?? null) ? $row['deps'] : [];
		}
		return $out;
	}
}
