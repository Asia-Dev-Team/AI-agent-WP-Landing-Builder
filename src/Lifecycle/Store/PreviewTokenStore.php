<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Store;

use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Db\Repository;

/**
 * Preview links (table trl_preview_tokens): a token of 32 random bytes,
 * shown once (base64url, 43 characters); the database keeps only its SHA-256. A link opens the working
 * copy (version_id NULL) or one version, until expires_at, unless revoked.
 *
 * Record (never with the token or its hash): { id, landing_id, version_id, expires_at, revoked_at,
 * created_at, created_by, note, status: active | expired | revoked }.
 */
final class PreviewTokenStore extends Repository
{
	public const PARAM = 'trl_preview';

	protected const TABLE = 'preview_tokens';
	protected const ID_PREFIX = 'tok';
	protected const ENTITY = 'Preview link';

	protected function defaults(): array
	{
		return ['revoked_at' => null, 'version_id' => null, 'note' => null];
	}

	/** A new random token (base64url of 32 bytes). */
	public static function newToken(): string
	{
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	/** Shape check before any query: 43 base64url characters. */
	public static function wellFormed(string $token): bool
	{
		return preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1;
	}

	/** @return array{record: array, token: string} */
	public function create(string $landingId, ?string $versionId, int $ttl, ?string $note, int $now): array
	{
		$token = self::newToken();
		$id = (string) $this->insert([
			'id' => Ids::new('tok'),
			'token_hash' => hash('sha256', $token),
			'landing_id' => $landingId,
			'version_id' => $versionId,
			'expires_at' => $now + $ttl,
			'created_at' => $now,
			'note' => $note === null ? null : mb_substr($note, 0, 2000),
		]);
		return ['record' => $this->link($id, $landingId, $now), 'token' => $token];
	}

	/** Record of a token (any state), or null. */
	public function findByToken(string $token, int $now): ?array
	{
		if (!self::wellFormed($token)) {
			return null;
		}
		$rows = $this->list(['token_hash' => hash('sha256', $token)], null, null, null, 1, 0)['items'];
		return $rows === [] ? null : self::present($rows[0], $now);
	}

	/** A link of the landing. @throws TrlException trl_not_found (also for a link of another landing) */
	public function link(string $id, string $landingId, int $now): array
	{
		$rows = $this->list(['id' => $id, 'landing_id' => $landingId], null, null, null, 1, 0)['items'];
		return $rows === [] ? throw TrlException::notFound(self::ENTITY, $id) : self::present($rows[0], $now);
	}

	/** @return array{items: list<array>, total: int} newest first */
	public function links(string $landingId, int $limit, int $offset, int $now): array
	{
		$res = $this->list(['landing_id' => $landingId], null, 'created_at', 'desc', max(1, $limit), max(0, $offset));
		return ['items' => array_map(static fn (array $r): array => self::present($r, $now), $res['items']), 'total' => $res['total']];
	}

	/** Revoke a link of the landing (idempotent: an already revoked link keeps its time). */
	public function revoke(string $id, string $landingId, int $now): array
	{
		$rec = $this->link($id, $landingId, $now);
		if ($rec['revoked_at'] === null) {
			$this->update($id, ['revoked_at' => $now]);
		}
		return $this->link($id, $landingId, $now);
	}

	/** Remove links that expired or were revoked more than $days days ago (oldest first, 500 per call). */
	public function cleanup(int $days, int $now): int
	{
		global $wpdb;
		$before = gmdate('Y-m-d H:i:s', $now - max(1, $days) * 86400);
		$n = $wpdb->query($wpdb->prepare('DELETE FROM `' . $this->tableName() . '` WHERE `expires_at` < %s OR (`revoked_at` IS NOT NULL AND `revoked_at` < %s) ORDER BY `expires_at` LIMIT 500', $before, $before));
		return (int) $n;
	}

	private static function present(array $row, int $now): array
	{
		$iso = static fn (?string $d): ?string => $d === null || $d === '' ? null : str_replace(' ', 'T', substr($d, 0, 19)) . 'Z';
		$revoked = $row['revoked_at'] ?? null;
		$status = $revoked !== null ? 'revoked' : (strtotime((string) $row['expires_at'] . ' UTC') <= $now ? 'expired' : 'active');
		return [
			'id' => (string) $row['id'],
			'landing_id' => (string) $row['landing_id'],
			'version_id' => ($row['version_id'] ?? '') === '' ? null : (string) $row['version_id'],
			'status' => $status,
			'expires_at' => $iso($row['expires_at'] ?? null),
			'revoked_at' => $iso($revoked),
			'created_at' => $iso($row['created_at'] ?? null),
			'created_by' => (int) ($row['created_by'] ?? 0),
			'note' => $row['note'] ?? null,
		];
	}
}
