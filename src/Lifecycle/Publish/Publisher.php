<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Publish;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PublishHookInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Lifecycle\AfterResponse;
use AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Invalidator;
use AsiaDevTeam\LandingBuilder\Lifecycle\Cache\Purger;
use AsiaDevTeam\LandingBuilder\Lifecycle\Render\PageRenderer;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\VersionStore;

/**
 * Publication of landings.
 *
 * Single publication: prepare (snapshot of the working copy — SnapshotServiceInterface — or a chosen
 * version; route check; Pipeline::validate of the snapshot as it will be served; route, indexability and
 * validity taken from that computed state; dependencies changed since the published snapshot) → blocking
 * errors stop it (trl_publish_blocked) → one transaction: the landing row locked (publications of one landing
 * wait for each other; If-Match checked under the lock), the version (new, or the existing one when the
 * snapshot did not change), routes (RouteServiceInterface::applyPublication), the landing record, publish
 * hooks of the modules, render cache of the old version and of dependent pages, journal → after the commit,
 * synchronously: targeted purge (the report is in the answer) → after the answer: the same URLs are purged
 * once more (a request that read the old state during the switch may have put it back into nginx) and
 * Hooks::INDEXING_FLUSH (sitemap, search engine notifications). Any failure before the commit leaves the site
 * and the working copy as they were. Batch operations use the same steps in three phases (BatchJob).
 */
final class Publisher
{
	/** Seconds before the second purge after the answer. */
	private const REPURGE_DELAY = 2;

	/** @var \Closure(): int */
	private \Closure $clock;

	/** @var list<string> URLs purged again after the answer: one pause and one purge for every switch of the request */
	private array $repurge = [];

	/** @var list<string> landings for the one Hooks::INDEXING_FLUSH after the answer */
	private array $flush = [];

	private bool $deferred = false;

	public function __construct(
		private readonly Container $c,
		private readonly VersionStore $versions,
		private readonly Invalidator $invalidator,
		private readonly Purger $purger,
		private readonly PageRenderer $renderer,
		private readonly AfterResponse $after,
		?\Closure $clock = null,
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	/**
	 * Everything before switching; writes nothing.
	 *
	 * @param string|int|null $versionRef null | "working" — the working copy; a version id or number — that version
	 */
	public function prepare(string $landingId, string|int|null $versionRef = null, ?int $expectedRevision = null): array
	{
		$landing = $this->landings()->get($landingId);
		if ($expectedRevision !== null && (int) $landing['revision'] !== $expectedRevision) {
			throw self::stale($landingId, $expectedRevision, (int) $landing['revision']);
		}
		$working = $versionRef === null || $versionRef === '' || $versionRef === 'working';
		if ($working) {
			$snapshot = $this->snapshots()->snapshot($landingId, is_array($landing['document'] ?? null) ? $landing['document'] : []);
			$checksum = VersionStore::checksum($snapshot);
			$latest = $this->versions->latest($landingId);
			$existing = $latest !== null && $latest['checksum'] === $checksum ? $this->versions->version($latest['id']) : null;
		} else {
			$existing = $this->versions->ofLanding($landingId, $versionRef);
			$snapshot = $existing['snapshot'];
			$checksum = $existing['checksum'];
		}
		$raw = is_array($snapshot['document'] ?? null) ? $snapshot['document'] : [];
		[$url, $routeIssues] = $this->checkRoute($landingId, is_array($raw['route'] ?? null) ? $raw['route'] : []);
		$versionId = $existing['id'] ?? Ids::new('ver');
		$v = $this->renderer->validateVersion($landing, ['id' => $versionId, 'snapshot' => $snapshot], RenderContext::PUBLIC, $url !== '' ? $url : null);
		$doc = $v['result']->state->doc;
		$issues = [...$routeIssues, ...$v['issues']];
		return [
			'landing' => $landing,
			'source' => $working ? 'working' : 'version',
			'snapshot' => $snapshot,
			'existing' => $existing,
			'version_id' => $versionId,
			'checksum' => $checksum,
			'url' => $url,
			'route' => is_array($doc['route'] ?? null) ? $doc['route'] : (array) ($raw['route'] ?? []),
			'meta' => [
				// the inherited result (constructor → project → landing) the SEO module renders; null — explicitly disabled
				'indexable' => array_key_exists('seo.index', (array) ($doc['settings'] ?? [])) ? $doc['settings']['seo.index'] === true : (($doc['indexing']['index'] ?? true) !== false),
				'expiry' => is_array($doc['expiry'] ?? null) && $doc['expiry'] !== [] ? $doc['expiry'] : null,
			],
			'issues' => $issues,
			'grouped' => Issues::group($issues),
			'blocking' => Issues::hasBlocking($issues),
			'changed' => $this->changedDependencies($landing, $snapshot, $working),
		];
	}

	/** @throws TrlException trl_publish_blocked with every blocking problem */
	public function assertPublishable(array $plan): void
	{
		if (!$plan['blocking']) {
			return;
		}
		$id = (string) $plan['landing']['id'];
		$items = [];
		foreach ($plan['issues'] as $i) {
			if (!empty($i['blocking'])) {
				$items[] = Errors::item((string) ($i['code'] ?? 'trl_validation_failed'), (string) ($i['message'] ?? ''), $i['path'] ?? null, $i['entity_id'] ?? $id, 'blocking', isset($i['allowed']) && is_array($i['allowed']) ? $i['allowed'] : null, false);
			}
		}
		throw new TrlException('trl_publish_blocked', sprintf('Publishing landing %s is blocked by %d integrity error(s); nothing was changed.', $id, count($items)), $items, null, [
			'landing_id' => $id,
			'validation' => $plan['grouped'],
			'changed_dependencies' => $plan['changed'],
		]);
	}

	/**
	 * The version of a plan: the existing one, or a new one with its dependency rows — in a transaction (a
	 * savepoint inside the caller's) that holds the landing row.
	 *
	 * @return array{version: array, created: bool}
	 */
	public function storeVersion(array $plan, ?string $note): array
	{
		if ($plan['existing'] !== null) {
			return ['version' => $plan['existing'], 'created' => false];
		}
		$version = Tx::run(function () use ($plan, $note): array {
			$landingId = (string) $plan['landing']['id'];
			$rev = (int) $plan['landing']['revision'];
			$this->lock($landingId, null);
			$v = $this->versions->create($landingId, $plan['snapshot'], $note, $plan['version_id']);
			$this->snapshots()->writeVersionDependencies($v['id'], is_array($plan['snapshot']['deps'] ?? null) ? $plan['snapshot']['deps'] : []);
			Audit::record('version.create', 'landing', $landingId, $rev, $rev, "Version {$v['number']} ({$v['id']}) created from working copy revision {$rev}.", null, $note);
			return $v;
		});
		return ['version' => $version + ['snapshot' => $plan['snapshot']], 'created' => true];
	}

	/**
	 * POST /landings/{id}/publish and /rollback, expiry rule "version".
	 *
	 * @param array{version?: string|int|null, note?: ?string, expected_revision?: ?int, action?: string, dry_run?: bool} $opts
	 */
	public function publish(string $landingId, array $opts = []): array
	{
		$action = (string) ($opts['action'] ?? 'publish');
		$note = isset($opts['note']) && is_string($opts['note']) ? $opts['note'] : null;
		$expected = $opts['expected_revision'] ?? null;
		$plan = $this->prepare($landingId, $opts['version'] ?? null, $expected);
		if (!empty($opts['dry_run'])) {
			return $this->planView($plan) + ['dry_run' => true];
		}
		$this->assertPublishable($plan);
		[$stored, $switch] = Tx::run(function () use ($plan, $note, $action, $landingId, $expected): array {
			$this->lock($landingId, $expected);
			$stored = $this->storeVersion($plan, $note);
			$change = ['landing_id' => $landingId, 'action' => 'publish', 'version' => $stored['version'], 'route' => $plan['route'], 'meta' => $plan['meta']];
			return [$stored, $this->switchMany([$change], $action, $note)];
		});
		$r = $switch['results'][0];
		return [
			'id' => $landingId,
			'title' => $r['landing']['title'] ?? $landingId,
			'landing_id' => $landingId,
			'action' => $action,
			'status' => $r['landing']['status'] ?? 'published',
			'revision' => (int) ($r['landing']['revision'] ?? 0),
			'version' => self::versionView($stored['version']) + ['created' => $stored['created'], 'source' => $plan['source']],
			'previous_version_id' => $r['previous_version_id'],
			'url' => $r['url'],
			'route' => $r['route'],
			'previous_route' => $r['previous_route'],
			'validation' => $plan['grouped'],
			'changed_dependencies' => $plan['changed'],
			'cache' => ['purge' => $this->afterSwitch($switch), 'render_cache_cleared' => $switch['forgotten'], 'affected_landings' => $switch['affected']],
			'indexing' => $this->indexing($landingId, (string) $r['url']),
		];
	}

	/**
	 * POST /landings/{id}/unpublish, expiry rules 404 / 410 / redirect.
	 *
	 * @param array{behavior?: mixed, target?: mixed, status?: mixed, note?: ?string, action?: string, expected_revision?: ?int, dry_run?: bool} $opts
	 */
	public function unpublish(string $landingId, array $opts = []): array
	{
		$action = (string) ($opts['action'] ?? 'unpublish');
		$note = isset($opts['note']) && is_string($opts['note']) ? $opts['note'] : null;
		$expected = $opts['expected_revision'] ?? null;
		$landing = $this->landings()->get($landingId);
		[$behavior, $target, $status] = self::unpublishInput($opts, $landingId);
		if (($landing['status'] ?? '') !== 'published') {
			throw TrlException::of('trl_lifecycle_not_published', "Landing {$landingId} is not published (status {$landing['status']}).", '/status', $landingId, 'not_published', ['published']);
		}
		if ($expected !== null && (int) $landing['revision'] !== $expected) {
			throw self::stale($landingId, $expected, (int) $landing['revision']);
		}
		if (!empty($opts['dry_run'])) {
			return ['id' => $landingId, 'title' => $landing['title'] ?? $landingId, 'landing_id' => $landingId, 'dry_run' => true, 'behavior' => $behavior, 'target' => $target,
				'url' => $this->routes()->publicUrl($landingId), 'affected_landings' => $this->invalidator->affectedBy($landingId)['landings']];
		}
		$switch = Tx::run(function () use ($landingId, $expected, $behavior, $target, $status, $action, $note): array {
			$this->lock($landingId, $expected);
			return $this->switchMany([['landing_id' => $landingId, 'action' => 'unpublish', 'behavior' => $behavior, 'target' => $target, 'status' => $status]], $action, $note);
		});
		$r = $switch['results'][0];
		return [
			'id' => $landingId,
			'title' => $r['landing']['title'] ?? $landingId,
			'landing_id' => $landingId,
			'action' => $action,
			'status' => $r['landing']['status'] ?? 'unpublished',
			'behavior' => $behavior,
			'target' => $target,
			'previous_version_id' => $r['previous_version_id'],
			'url' => $r['url'],
			'route' => $r['route'],
			'cache' => ['purge' => $this->afterSwitch($switch), 'render_cache_cleared' => $switch['forgotten'], 'affected_landings' => $switch['affected']],
			'indexing' => $this->indexing($landingId, (string) $r['url']),
		];
	}

	/** Default version of a rollback: the one before the published version. @throws TrlException */
	public function previousVersion(string $landingId, string $path = '/version'): array
	{
		$current = $this->landings()->get($landingId)['published_version_id'] ?? null;
		$number = is_string($current) && $current !== '' ? $this->versions->version($current, false)['number'] : PHP_INT_MAX;
		return $this->versions->before($landingId, $number)
			?? throw TrlException::of('trl_validation_failed', 'There is no earlier version to roll back to; give "version".', $path, $landingId, 'no_previous_version');
	}

	/**
	 * Switch the publication of landings — inside the caller's transaction (savepoint) or its own.
	 * Change: {landing_id, action: "publish", version: {id, number}, route, meta: {indexable, expiry}} |
	 *         {landing_id, action: "unpublish", behavior: "404"|"410"|"redirect", target?: array, status?: 301|302}.
	 * Snapshots are read only for the publish hooks of the modules (their contract carries the snapshot).
	 *
	 * @return array{results: list<array>, purge_urls: list<string>, forgotten: list<string>, affected: list<string>}
	 */
	public function switchMany(array $changes, string $action, ?string $note, ?string $batchId = null): array
	{
		return Tx::run(function () use ($changes, $action, $note, $batchId): array {
			$before = $routeChanges = [];
			$purge = $forget = $affected = $results = [];
			foreach ($changes as $ch) {
				$id = (string) $ch['landing_id'];
				$before[$id] = $this->landings()->get($id);
				// neighbours and dependents as they are now (the landing's own state changes below)
				$a = $this->invalidator->affectedBy($id);
				array_push($forget, ...$a['versions']);
				array_push($purge, ...$a['urls']);
				array_push($affected, ...$a['landings']);
				$routeChanges[] = $ch['action'] === 'publish'
					? ['landing_id' => $id, 'action' => 'publish', 'route' => (array) $ch['route'], 'meta' => (array) $ch['meta'] + ['version_id' => (string) $ch['version']['id']]]
					: ['landing_id' => $id, 'action' => 'unpublish', 'behavior' => (string) $ch['behavior'], 'target' => $ch['target'] ?? null, 'status' => (int) ($ch['status'] ?? 301)];
			}
			$applied = $this->routes()->applyPublication($routeChanges);
			$byLanding = [];
			foreach ($applied['results'] as $r) {
				$byLanding[(string) $r['landing_id']] = $r;
			}
			array_push($purge, ...$applied['purge_urls']);
			$hooks = $this->hooks();
			$now = gmdate('Y-m-d H:i:s', ($this->clock)());
			$suffix = $batchId !== null ? ", batch {$batchId}" : '';
			foreach ($changes as $ch) {
				$id = (string) $ch['landing_id'];
				$prev = $before[$id];
				$prevVersion = is_string($prev['published_version_id'] ?? null) && $prev['published_version_id'] !== '' ? $prev['published_version_id'] : null;
				$r = $byLanding[$id] ?? [];
				$routeUrl = is_array($r['route'] ?? null) ? ($r['route']['url'] ?? null) : null;
				if ($ch['action'] === 'publish') {
					$version = $ch['version'];
					$url = (string) $routeUrl;
					$rec = $this->landings()->updateRecord($id, ['status' => 'published', 'published_version_id' => (string) $version['id'], 'published_at' => $now], null, $action . '.state', "Published version {$version['number']}.");
					if ($hooks !== []) {
						$full = isset($version['snapshot']) ? $version : $this->versions->version((string) $version['id']);
						foreach ($hooks as $hook) {
							$hook->onPublish($rec, ['id' => (string) $full['id'], 'number' => (int) $full['number'], 'snapshot' => $full['snapshot'], 'deps' => $full['deps'] ?? ($full['snapshot']['deps'] ?? [])], $url);
						}
					}
					$forget[] = (string) $version['id'];
					$summary = "Published version {$version['number']} ({$version['id']}) at {$url}" . ($prevVersion !== null && $prevVersion !== $version['id'] ? ", replacing {$prevVersion}" : '') . $suffix . '.';
					$results[] = ['landing_id' => $id, 'action' => 'publish', 'landing' => $rec, 'version_id' => (string) $version['id'], 'number' => (int) $version['number'],
						'previous_version_id' => $prevVersion, 'previous_status' => $prev['status'] ?? null, 'url' => $url, 'route' => $r['route'] ?? null, 'previous_route' => $r['previous'] ?? null];
				} else {
					$behavior = (string) $ch['behavior'];
					$rec = $this->landings()->updateRecord($id, ['status' => 'unpublished', 'published_version_id' => null], null, $action . '.state', "Taken down: {$behavior}.");
					$targetUrl = $this->targetUrl($ch['target'] ?? null);
					$url = is_string($routeUrl) ? $routeUrl : null;
					foreach ($hooks as $hook) {
						$hook->onUnpublish($rec, $behavior, $url, $targetUrl);
					}
					$summary = "Taken down ({$behavior}" . ($targetUrl !== null ? " → {$targetUrl}" : '') . ')' . ($prevVersion !== null ? ", version {$prevVersion} no longer served" : '') . $suffix . '.';
					$results[] = ['landing_id' => $id, 'action' => 'unpublish', 'landing' => $rec, 'version_id' => null, 'number' => null,
						'previous_version_id' => $prevVersion, 'previous_status' => $prev['status'] ?? null, 'url' => $url, 'route' => $r['route'] ?? null, 'previous_route' => null];
				}
				if ($prevVersion !== null) {
					$forget[] = $prevVersion;
				}
				Audit::record($action, 'landing', $id, (int) ($rec['revision'] ?? 0), (int) ($rec['revision'] ?? 0), $summary, null, $note);
			}
			$forget = array_values(array_unique($forget));
			$this->invalidator->forget($forget);
			return ['results' => $results, 'purge_urls' => array_values(array_unique(array_filter($purge, 'is_string'))), 'forgotten' => $forget, 'affected' => array_values(array_diff(array_unique($affected), array_keys($before)))];
		});
	}

	/**
	 * After a switch committed: purge now (the report), then — after the answer — purge again and let the
	 * indexing work of the modules run (Hooks::INDEXING_FLUSH). Switches of one request (the expiry run takes
	 * many landings down) share that work: one pause, one purge of all their URLs, one INDEXING_FLUSH.
	 */
	public function afterSwitch(array $switch): array
	{
		$report = $this->purger->purge($switch['purge_urls']);
		array_push($this->repurge, ...$switch['purge_urls']);
		array_push($this->flush, ...array_column($switch['results'], 'landing_id'));
		if (!$this->deferred) {
			$this->deferred = true;
			if (Tx::active()) {
				Tx::afterRollback(function (): void {
					$this->deferred = false;   // the deferred work was dropped with the transaction
				});
			}
			$this->after->defer(function (): void {
				$urls = array_values(array_unique($this->repurge));
				$ids = array_values(array_unique($this->flush));
				$this->repurge = $this->flush = [];
				$this->deferred = false;
				if ($urls !== []) {
					sleep(self::REPURGE_DELAY);
					$this->purger->now($urls);
				}
				do_action(Hooks::INDEXING_FLUSH, $ids);
			});
		}
		return $report;
	}

	/** Indexing status for the answer (the SEO module may tell more): default queued. */
	public function indexing(string $landingId, string $url): array
	{
		$i = apply_filters(Hooks::INDEXING_PENDING, ['status' => 'queued'], $landingId, $url);
		return (is_array($i) ? $i : ['status' => 'queued']) + ['check' => 'GET /indexing/status?landing=' . $landingId];
	}

	/** What a dry run of publish shows. */
	public function planView(array $plan): array
	{
		$id = (string) $plan['landing']['id'];
		return [
			'id' => $id,
			'title' => $plan['landing']['title'] ?? $id,
			'landing_id' => $id,
			'publishable' => !$plan['blocking'],
			'source' => $plan['source'],
			'revision' => (int) $plan['landing']['revision'],
			'version' => $plan['existing'] !== null ? self::versionView($plan['existing']) + ['created' => false] : ['id' => null, 'created' => true, 'checksum' => $plan['checksum']],
			'url' => $plan['url'],
			'validation' => $plan['grouped'],
			'changed_dependencies' => $plan['changed'],
			'published_version_id' => $plan['landing']['published_version_id'] ?? null,
		];
	}

	public static function versionView(array $v): array
	{
		return ['id' => (string) $v['id'], 'number' => (int) ($v['number'] ?? 0), 'checksum' => (string) ($v['checksum'] ?? ''), 'note' => $v['note'] ?? null, 'created_at' => $v['created_at'] ?? null];
	}

	/**
	 * Unpublish input: behavior 404 | 410 | redirect; target (required for redirect) — exactly one of
	 * {landing_id} | {path: "/…"} | {url: "http(s)://…"}, or a string of one of these; status 301 | 302.
	 *
	 * @return array{0: string, 1: ?array, 2: int}
	 */
	public static function unpublishInput(array $in, string $landingId, string $base = ''): array
	{
		$behavior = (string) ($in['behavior'] ?? '404');
		if (!in_array($behavior, ['404', '410', 'redirect'], true)) {
			throw TrlException::of('trl_validation_failed', 'behavior must be 404, 410 or redirect.', $base . '/behavior', $landingId, 'enum', ['404', '410', 'redirect']);
		}
		$target = $in['target'] ?? null;
		if (is_string($target) && $target !== '') {
			$target = str_starts_with($target, '/') ? ['path' => $target] : (str_starts_with($target, 'lnd_') ? ['landing_id' => $target] : ['url' => $target]);
		}
		if ($target !== null) {
			$ok = is_array($target) && count($target) === 1;
			$v = $ok ? reset($target) : null;
			$key = $ok ? (string) array_key_first($target) : '';
			$ok = $ok && is_string($v) && match ($key) {
				'landing_id' => $v !== '',
				'path' => str_starts_with($v, '/') && !str_starts_with($v, '//') && preg_match('/[\x00-\x20\\\\]/', $v) !== 1,
				'url' => preg_match('#^https?://[^\s/?#]+[^\s]*$#iD', $v) === 1,
				default => false,
			};
			if (!$ok) {
				throw TrlException::of('trl_validation_failed', 'target must be exactly one of {landing_id}, {path: "/…"}, {url: "https://…"}.', $base . '/target', $landingId, 'invalid_target', ['landing_id', 'path', 'url']);
			}
		}
		if ($behavior === 'redirect' && $target === null) {
			throw TrlException::of('trl_validation_failed', 'A redirect needs a target.', $base . '/target', $landingId, 'required');
		}
		$status = (int) ($in['status'] ?? 301);
		if (!in_array($status, [301, 302], true)) {
			throw TrlException::of('trl_validation_failed', 'status must be 301 or 302.', $base . '/status', $landingId, 'enum', [301, 302]);
		}
		return [$behavior, $target, $status];
	}

	/** Lock the landing row for the rest of the transaction (If-Match checked under the lock). */
	private function lock(string $landingId, ?int $expectedRevision): void
	{
		$this->landings()->updateRecord($landingId, [], $expectedRevision, 'publish.lock', '');
	}

	/** @return array{0: string, 1: list<array>} public URL the version will have, route issues */
	private function checkRoute(string $landingId, array $route): array
	{
		$path = $route['path'] ?? null;
		if (!is_string($path) || $path === '') {
			return ['', [Issues::error('trl_route_invalid_path', 'A public path is required to publish (document /route/path).', '/route/path', $landingId)]];
		}
		try {
			$check = $this->routes()->check($path, $landingId, isset($route['trailing_slash']) && is_string($route['trailing_slash']) ? $route['trailing_slash'] : null);
		} catch (TrlException $e) {
			$issues = [];
			foreach ($e->errors ?: [Errors::item($e->errorCode, $e->getMessage(), '/route/path')] as $item) {
				$issues[] = Issues::error((string) $item['code'], (string) $item['message'], (string) ($item['path'] ?? '/route/path'), $landingId);
			}
			return ['', $issues];
		}
		$issues = [];
		foreach ((array) ($check['conflicts'] ?? []) as $conflict) {
			$issues[] = Issues::make(Issues::ERROR, 'trl_route_conflict', (string) ($conflict['message'] ?? 'The path is not available.'), '/route/path', $landingId, true, ['reason' => $conflict['reason'] ?? null]);
		}
		foreach ((array) ($check['warnings'] ?? []) as $w) {
			$issues[] = Issues::make(Issues::WARNING, (string) ($w['code'] ?? 'trl_route_warning'), (string) ($w['message'] ?? ''), '/route/path', $landingId, false, ['reason' => $w['reason'] ?? null]);
		}
		return [(string) ($check['url'] ?? ''), $issues];
	}

	/** Shared resources whose revision differs from the published snapshot. */
	private function changedDependencies(array $landing, array $snapshot, bool $working): array
	{
		if ($working) {
			return $this->snapshots()->changedSincePublished((string) $landing['id'], is_array($snapshot['document'] ?? null) ? $snapshot['document'] : null)['changes'];
		}
		$publishedId = $landing['published_version_id'] ?? null;
		if (!is_string($publishedId) || $publishedId === '') {
			return [];
		}
		$old = (array) ($this->versions->version($publishedId)['snapshot']['resources'] ?? []);
		$new = (array) ($snapshot['resources'] ?? []);
		$out = [];
		foreach ($new + $old as $rid => $r) {
			$p = $old[$rid]['revision'] ?? null;
			$w = $new[$rid]['revision'] ?? null;
			if ($p !== $w) {
				$out[] = ['id' => (string) $rid, 'type' => $r['type'] ?? null, 'published_revision' => $p, 'working_revision' => $w, 'change' => $p === null ? 'added' : ($w === null ? 'removed' : 'revision')];
			}
		}
		return $out;
	}

	/** Absolute URL of a redirect / replacement target, or null. */
	private function targetUrl(mixed $target): ?string
	{
		if (!is_array($target)) {
			return null;
		}
		if (isset($target['landing_id'])) {
			return $this->routes()->publicUrl((string) $target['landing_id']);
		}
		if (isset($target['path']) && is_string($target['path'])) {
			return rtrim((string) home_url('/'), '/') . $target['path'];
		}
		return isset($target['url']) && is_string($target['url']) ? $target['url'] : null;
	}

	private static function stale(string $landingId, int $expected, int $current): TrlException
	{
		return new TrlException('trl_revision_conflict', "Landing {$landingId} was changed: expected revision {$expected}, current {$current}.", [
			Errors::item('trl_revision_conflict', null, null, $landingId, 'stale_revision', [$current]),
		], null, ['current_revision' => $current]);
	}

	/** @return list<PublishHookInterface> */
	private function hooks(): array
	{
		return array_values(array_filter($this->c->get(Registry::class)->all(Registry::PUBLISH_HOOKS), static fn (object $h): bool => $h instanceof PublishHookInterface));
	}

	private function landings(): LandingStoreInterface
	{
		return $this->c->get(LandingStoreInterface::class);
	}

	private function routes(): RouteServiceInterface
	{
		return $this->c->get(RouteServiceInterface::class);
	}

	private function snapshots(): SnapshotServiceInterface
	{
		return $this->c->get(SnapshotServiceInterface::class);
	}
}
