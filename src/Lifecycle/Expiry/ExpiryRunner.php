<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Expiry;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Publish\Publisher;

/**
 * Validity rules of published landings: automatic changes of published pages
 * only by the agent's own rule — `expiry.on_expire` of the published version (kept with its live route by
 * Routing, normalized: 404 | 410 | redirect | version | keep). The request handler already answers by the
 * rule at the exact moment; POST /expiry/run and the cron tick (every 5 minutes; where WP-Cron is off — call it
 * by hand) make it the landing's state: unpublish with that behavior, or publish the replacement version —
 * through the Publisher, so every action has its journal entry, publish hooks (sitemap) and targeted purge.
 */
final class ExpiryRunner
{
	public function __construct(private readonly Container $c, private readonly Publisher $publisher)
	{
	}

	/**
	 * @param int $now Unix time to judge by (tests may pass another moment)
	 * @return array{now: string, dry_run: bool, checked: int, actions: list<array>, errors: list<array>}
	 */
	public function run(int $now, bool $dryRun = false, int $limit = 500): array
	{
		$landings = $this->c->get(LandingStoreInterface::class);
		$routes = $this->c->get(RouteServiceInterface::class);
		$out = ['now' => gmdate('Y-m-d\TH:i:s\Z', $now), 'dry_run' => $dryRun, 'checked' => 0, 'actions' => [], 'errors' => []];
		// ids first: taking landings down while paging through "published" would skip some
		$ids = [];
		for ($offset = 0; count($ids) < $limit; $offset += 100) {
			$page = $landings->query(['status' => 'published'], 100, $offset, ['id']);
			array_push($ids, ...array_column($page['items'], 'id'));
			if (count($page['items']) < 100) {
				break;
			}
		}
		foreach (array_slice($ids, 0, $limit) as $id) {
			$id = (string) $id;
			$out['checked']++;
			try {
				$rec = $landings->get($id);
				if (($rec['status'] ?? '') !== 'published') {
					continue;
				}
				$expiry = $routes->routesOf($id)['live']['meta']['expiry'] ?? null;
				$action = self::due($expiry, $now, $rec['published_version_id'] ?? null);
				if ($action === null) {
					continue;
				}
				$entry = ['landing_id' => $id, 'rule' => $expiry['on_expire'], 'ended_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $expiry['to'])] + $action;
				if (!$dryRun) {
					$entry['result'] = $this->apply($id, $action, $entry['ended_at']);
				}
				$out['actions'][] = $entry;
			} catch (TrlException $e) {
				$out['errors'][] = ['landing_id' => $id, 'code' => $e->errorCode, 'message' => $e->getMessage(), 'errors' => $e->errors];
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] expiry run, landing ' . $id . ': ' . $e::class . ': ' . $e->getMessage());
				$out['errors'][] = ['landing_id' => $id, 'code' => 'trl_internal', 'message' => 'Internal error.', 'errors' => []];
			}
		}
		return $out;
	}

	/**
	 * What the rule asks for now, or null: nothing ended, rule "keep", or the replacement version is already published.
	 *
	 * @param array|null $expiry normalized: {from, to (Unix), on_expire, replacement, status}
	 * @return array{action: string, behavior?: string, target?: ?array, status?: int, version?: string}|null
	 */
	public static function due(mixed $expiry, int $now, ?string $publishedVersion): ?array
	{
		if (!is_array($expiry) || !is_int($expiry['to'] ?? null) || $now < $expiry['to']) {
			return null;
		}
		$rule = (string) ($expiry['on_expire'] ?? 'keep');
		$replacement = is_array($expiry['replacement'] ?? null) && $expiry['replacement'] !== [] ? $expiry['replacement'] : null;
		return match ($rule) {
			'404', '410' => ['action' => 'unpublish', 'behavior' => $rule, 'target' => $replacement],
			'redirect' => $replacement === null ? null : ['action' => 'unpublish', 'behavior' => 'redirect', 'target' => $replacement, 'status' => (int) ($expiry['status'] ?? 302)],
			'version' => is_string($replacement['version_id'] ?? null) && $replacement['version_id'] !== $publishedVersion ? ['action' => 'publish', 'version' => $replacement['version_id']] : null,
			default => null,
		};
	}

	private function apply(string $landingId, array $action, string $endedAt): array
	{
		$note = "Validity ended {$endedAt}: rule of the landing (expiry.on_expire).";
		if ($action['action'] === 'publish') {
			$r = $this->publisher->publish($landingId, ['version' => $action['version'], 'note' => $note, 'action' => 'expiry.publish']);
			return ['status' => $r['status'], 'version' => $r['version'], 'purge' => $r['cache']['purge']['status']];
		}
		$r = $this->publisher->unpublish($landingId, ['behavior' => $action['behavior'], 'target' => $action['target'] ?? null, 'status' => $action['status'] ?? 301, 'note' => $note, 'action' => 'expiry.unpublish']);
		return ['status' => $r['status'], 'behavior' => $r['behavior'], 'purge' => $r['cache']['purge']['status']];
	}
}
