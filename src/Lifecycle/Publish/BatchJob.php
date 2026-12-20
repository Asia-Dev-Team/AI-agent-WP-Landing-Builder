<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Publish;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Purger;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Batch publication and batch rollback — long operations
 * "publish.batch" and "rollback.batch". Every portion runs in one transaction with the saving of its state
 * (Api\Jobs), at least one item per portion:
 *  (a) check — every item is checked first (validation, route, path clashes inside the batch, state of the
 *      landings to take down); route, indexability, validity and the previous state are kept in the job state;
 *      then versions — new versions are stored (the working copy must not have changed since the check);
 *      any problem fails the job — nothing is switched on the site;
 *  (b) switch — its own portion: routes, records, hooks of every landing in one transaction; the purge is
 *      scheduled after its commit;
 *  (c) purge — in portions again with the report, then Hooks::INDEXING_FLUSH (sitemap, notifications).
 * batch_id = the job id; the result keeps the previous state of every landing (rollback.batch {batch_id}).
 *
 * Params: {items: [{landing_id, action: "publish", version: "working"|ver_…|number|null (null — the one before
 * the published)} | {landing_id, action: "unpublish", behavior, target?, status?}], note?}.
 */
final class BatchJob implements JobHandlerInterface
{
	public const PURGE_CHUNK = 10;

	public function __construct(private readonly string $type, private readonly Container $c)
	{
	}

	public function type(): string
	{
		return $this->type;
	}

	public function start(array $params, string $jobId): array
	{
		$items = $params['items'] ?? null;
		if (!is_array($items) || $items === [] || !array_is_list($items)) {
			throw TrlException::of('trl_validation_failed', 'items must be a non-empty list.', '/items', null, 'required');
		}
		$seen = [];
		foreach ($items as $i => $it) {
			$id = is_array($it) && is_string($it['landing_id'] ?? null) ? $it['landing_id'] : '';
			if ($id === '' || isset($seen[$id])) {
				throw TrlException::of('trl_validation_failed', $id === '' ? 'landing_id is required.' : "Landing {$id} is in the batch twice.", "/items/{$i}/landing_id", $id !== '' ? $id : null, $id === '' ? 'required' : 'duplicate');
			}
			$seen[$id] = true;
		}
		return ['phase' => 'check', 'done' => 0, 'total' => count($items) * 2 + 1, 'items' => [], 'errors' => [], 'purge_urls' => [], 'purged' => 0, 'purge' => []];
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		$items = (array) $params['items'];
		$note = isset($params['note']) && is_string($params['note']) ? $params['note'] : null;
		$first = true;
		$more = static function () use (&$first, $deadline): bool {
			$go = $first || microtime(true) <= $deadline;
			$first = false;
			return $go;
		};
		if ($state['phase'] === 'check') {
			foreach ($items as $i => $item) {
				if (isset($state['items'][$i])) {
					continue;
				}
				if (!$more()) {
					return $state;
				}
				$state['items'][$i] = $this->check((array) $item, $i, $state['errors']);
				$state['done']++;
			}
			$this->clashes($state);
			if ($state['errors'] !== []) {
				return self::finish($state, $jobId, true);
			}
			$state['phase'] = 'versions';
		}
		if ($state['phase'] === 'versions') {
			foreach ($state['items'] as $i => $p) {
				if ($p['action'] !== 'publish' || isset($p['version_id'])) {
					continue;
				}
				if (!$more()) {
					return $state;
				}
				$state['items'][$i] = $this->storeVersion($p, $note, $i, $state['errors']);
				$state['done']++;
			}
			if ($state['errors'] !== []) {
				return self::finish($state, $jobId, true);
			}
			$state['phase'] = 'switch';
			return $state;   // the switch gets its own portion
		}
		if ($state['phase'] === 'switch') {
			$changes = [];
			foreach ($state['items'] as $p) {
				$changes[] = $p['action'] === 'publish'
					? ['landing_id' => $p['landing_id'], 'action' => 'publish', 'version' => ['id' => $p['version_id'], 'number' => $p['number']], 'route' => $p['route'], 'meta' => $p['meta']]
					: ['landing_id' => $p['landing_id'], 'action' => 'unpublish', 'behavior' => $p['behavior'], 'target' => $p['target'], 'status' => $p['status']];
			}
			$switch = $this->publisher()->switchMany($changes, $this->type, $note, $jobId);
			$byLanding = array_column($switch['results'], null, 'landing_id');
			foreach ($state['items'] as $i => $p) {
				$state['items'][$i]['url'] = $byLanding[$p['landing_id']]['url'] ?? null;
			}
			$this->c->get(Purger::class)->purge($switch['purge_urls']);   // after this portion commits
			$state['purge_urls'] = $switch['purge_urls'];
			$state['affected'] = $switch['affected'];
			$state['phase'] = 'purge';
			$state['done']++;
			$state['total'] = $state['done'] + (int) ceil(count($state['purge_urls']) / self::PURGE_CHUNK) + 1;
			return $state;
		}
		while ($state['purged'] < count($state['purge_urls'])) {
			if (!$more()) {
				return $state;
			}
			$chunk = array_slice($state['purge_urls'], $state['purged'], self::PURGE_CHUNK);
			$state['purge'] = array_merge($state['purge'], $this->c->get(Purger::class)->now($chunk));
			$state['purged'] += count($chunk);
			$state['done']++;
		}
		do_action(Hooks::INDEXING_FLUSH, array_column($state['items'], 'landing_id'));
		return self::finish($state, $jobId, false);
	}

	private static function finish(array $state, string $jobId, bool $failed): array
	{
		return ['finished' => true, 'failed' => $failed, 'errors' => $state['errors'], 'result' => [
			'batch_id' => $jobId,
			'phase' => $failed ? $state['phase'] : 'done',
			'switched' => !$failed,
			'items' => array_values($state['items']),
			'affected_landings' => $state['affected'] ?? [],
			'purge' => Purger::summary($state['purge']),
		]] + $state;
	}

	/** Phase (a) for one item, nothing stored; problems go to $errors with the item path. */
	private function check(array $item, int $i, array &$errors): array
	{
		$landingId = (string) $item['landing_id'];
		$out = ['landing_id' => $landingId, 'action' => ($item['action'] ?? 'publish') === 'unpublish' ? 'unpublish' : 'publish'];
		try {
			$landing = $this->c->get(LandingStoreInterface::class)->get($landingId);
			$out['previous_version_id'] = $landing['published_version_id'] ?? null;
			$out['previous_status'] = $landing['status'] ?? null;
			if ($out['action'] === 'unpublish') {
				[$out['behavior'], $out['target'], $out['status']] = Publisher::unpublishInput($item, $landingId, "/items/{$i}");
				if (($landing['status'] ?? '') !== 'published') {
					throw TrlException::of('trl_lifecycle_not_published', "Landing {$landingId} is not published.", "/items/{$i}/landing_id", $landingId, 'not_published', ['published']);
				}
				return $out;
			}
			$ref = $item['version'] ?? null;
			$ref = $ref === null && $this->type === 'rollback.batch' ? $this->publisher()->previousVersion($landingId, "/items/{$i}/version")['id'] : $ref;
			try {
				$plan = $this->publisher()->prepare($landingId, $ref);
			} catch (TrlException $e) {
				throw $e->errorCode === 'trl_not_found' && $ref !== null && $ref !== 'working'
					? TrlException::of('trl_not_found', "Version {$ref} of landing {$landingId} not found.", "/items/{$i}/version", (string) $ref, 'version_not_found')
					: $e;
			}
			$this->publisher()->assertPublishable($plan);
			return $out + [
				'version' => $plan['source'] === 'working' ? 'working' : $plan['existing']['id'],
				'version_id' => $plan['existing']['id'] ?? null,
				'number' => $plan['existing']['number'] ?? null,
				'checksum' => $plan['checksum'],
				'route' => $plan['route'],
				'meta' => $plan['meta'],
				'path' => is_string($plan['route']['path'] ?? null) ? $this->c->get(RouteServiceInterface::class)->normalize($plan['route']['path']) : null,
				'changed_dependencies' => $plan['changed'],
			];
		} catch (TrlException $e) {
			if ($e->errorCode === 'trl_busy') {
				throw $e;   // the portion is retried
			}
			self::collect($e, $i, $errors);
			return $out + ['failed' => $e->errorCode];
		}
	}

	/** Two landings of the batch must not be published at one address. */
	private function clashes(array &$state): void
	{
		$byPath = [];
		foreach ($state['items'] as $i => $p) {
			if (($p['path'] ?? null) === null) {
				continue;
			}
			$key = mb_strtolower((string) $p['path']);
			if (isset($byPath[$key])) {
				$state['errors'][] = Errors::item('trl_route_conflict', "Landings {$state['items'][$byPath[$key]]['landing_id']} and {$p['landing_id']} of the batch have the same path {$p['path']}.", "/items/{$i}/landing_id", $p['landing_id'], 'batch_path_clash');
			}
			$byPath[$key] = $i;
		}
	}

	/** Phase (a), versions: store the new version of a working copy that did not change since the check. */
	private function storeVersion(array $p, ?string $note, int $i, array &$errors): array
	{
		$landingId = $p['landing_id'];
		try {
			$landing = $this->c->get(LandingStoreInterface::class)->get($landingId);
			$snapshot = $this->c->get(SnapshotServiceInterface::class)->snapshot($landingId, is_array($landing['document'] ?? null) ? $landing['document'] : []);
			if (VersionStore::checksum($snapshot) !== $p['checksum']) {
				throw TrlException::of('trl_conflict', "The working copy of landing {$landingId} changed during the batch; run the batch again.", "/items/{$i}/landing_id", $landingId, 'changed_during_batch');
			}
			$stored = $this->publisher()->storeVersion(['landing' => $landing, 'existing' => null, 'snapshot' => $snapshot, 'version_id' => Ids::new('ver')], $note);
			return ['version_id' => (string) $stored['version']['id'], 'number' => (int) $stored['version']['number'], 'created' => true] + $p;
		} catch (TrlException $e) {
			if ($e->errorCode === 'trl_busy') {
				throw $e;
			}
			self::collect($e, $i, $errors);
			return $p + ['failed' => $e->errorCode];
		}
	}

	private static function collect(TrlException $e, int $i, array &$errors): void
	{
		foreach ($e->errors ?: [Errors::item($e->errorCode, $e->getMessage())] as $err) {
			$path = is_string($err['path'] ?? null) ? $err['path'] : '';
			$errors[] = ['path' => str_starts_with($path, "/items/{$i}") ? $path : "/items/{$i}" . $path] + $err;
		}
	}

	private function publisher(): Publisher
	{
		return $this->c->get(Publisher::class);
	}
}
