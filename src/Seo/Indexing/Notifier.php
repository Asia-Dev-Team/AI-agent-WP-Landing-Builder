<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Indexing;

use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Seo\Sitemap\SitemapBuilder;

/**
 * Search engine notifications through the existing Recrawler, without
 * changing its settings: after a publication the module fires Recrawler's own hooks with the landing's CPT post —
 * recrawler/post_added (first notification) or recrawler/post_updated, and Yandex Webmaster's
 * mihdan_index_now/post_added|post_updated; Recrawler takes the URL from get_permalink() → post_type_link.
 * Only pages that the sitemap includes (published, indexable, canonical) are announced; own throttling — not
 * more often than indexing.notify_interval seconds per landing. Mode indexing.notify: recrawler | simulate
 * (journal only, e.g. for a copy of the site) | off.
 * Status: the rows Recrawler wrote to wp_recrawler_log during the call (successful ones carry the URL, errors —
 * none: they are taken by the time window of the call) go to the module journal (trl_log, action
 * indexing.notify; skipped notifications — indexing.skip), because Recrawler keeps its log for a day.
 */
final class Notifier
{
	public const ACTION = 'indexing.notify';
	public const SKIP = 'indexing.skip';
	public const MODES = ['recrawler', 'simulate', 'off'];

	public function __construct(
		private readonly LandingStoreInterface $landings,
		private readonly SitemapBuilder $sitemap,
		private readonly Defaults $defaults,
		private readonly RecrawlerLog $log = new RecrawlerLog(),
	) {
	}

	public function mode(): string
	{
		$m = $this->defaults->get('indexing.notify');
		return is_string($m) && in_array($m, self::MODES, true) ? $m : 'simulate';
	}

	private function interval(): int
	{
		return (int) $this->defaults->get('indexing.notify_interval');
	}

	/**
	 * Notify the search engines about a published landing now (synchronous: Recrawler answers in seconds).
	 *
	 * @return array the journal view of what happened: {at, action, status, reason?, hook?, url?, engines?}
	 */
	public function notify(string $landingId): array
	{
		$mode = $this->mode();
		if ($mode === 'off') {
			return $this->skip($landingId, 'off', 'indexing.notify is "off"');
		}
		try {
			$landing = $this->landings->get($landingId);
		} catch (\Throwable) {
			return $this->skip($landingId, 'not_found', 'the landing does not exist');
		}
		$entry = $this->sitemap->entry($landing);
		if (!$entry['include']) {
			return $this->skip($landingId, $entry['reason'], 'the page is not announced (' . $entry['reason'] . ')');
		}
		// one notification of a landing at a time: the throttle check and the call are atomic across processes
		$lock = 'trl_seo_notify_' . substr(md5($landingId), 0, 16);
		if (!$this->lock($lock)) {
			return $this->skip($landingId, 'busy', 'another notification of this landing is running');
		}
		try {
			$last = $this->lastAttempt($landingId);
			if ($last !== null && time() - $last < $this->interval()) {
				return $this->skip($landingId, 'throttled', 'notified less than ' . $this->interval() . ' s ago');
			}
			$post = is_int($landing['post_id'] ?? null) ? get_post($landing['post_id']) : null;
			if (!$post instanceof \WP_Post) {
				return $this->skip($landingId, 'no_post', 'the landing has no CPT post');
			}
			$event = $this->announcedBefore($landingId) ? 'post_updated' : 'post_added';
			$hooks = ['recrawler/' . $event, 'mihdan_index_now/' . $event];
			$url = (string) $entry['url'];
			if ($mode === 'simulate') {
				return $this->record($landingId, 'simulated', $event, $url, [], 'Simulated: ' . implode(', ', $hooks) . ' not fired (indexing.notify = simulate).');
			}
			if (!has_action($hooks[0]) && !has_action($hooks[1])) {
				return $this->record($landingId, 'unavailable', $event, $url, [], 'Recrawler does not listen to ' . $hooks[0] . ' (plugin inactive or its services disabled).');
			}
			$before = $this->log->maxId();
			$error = null;
			ob_start();   // Recrawler prints PHP 8.5 deprecations to the output: never into an API answer
			try {
				do_action($hooks[0], (int) $post->ID, $post);
				do_action($hooks[1], (int) $post->ID, $post);
			} catch (\Throwable $e) {
				$error = $e;
				error_log('[ai-agent-wp-landing-builder] Recrawler failed for ' . $landingId . ': ' . $e::class . ': ' . $e->getMessage());
			} finally {
				ob_end_clean();
			}
			$ok = 0;
			$errors = 0;
			$engines = [];
			foreach ($this->log->since($before) as $r) {
				$success = $r['status_code'] >= 200 && $r['status_code'] < 300 && !in_array($r['level'], ['error', 'critical', 'alert', 'emergency'], true);
				if ($success && !self::mentions($r['message'], $url)) {
					continue;   // a success of another page notified at the same moment
				}
				$success ? $ok++ : $errors++;
				$engines[] = $r + ['ok' => $success];
			}
			$status = match (true) {
				$error !== null && $ok === 0 => 'failed',
				$engines === [] => 'no_response',
				$errors === 0 && $error === null => 'sent',
				$ok === 0 => 'failed',
				default => 'partial',
			};
			return $this->record($landingId, $status, $event, $url, $engines, "Search engines notified through Recrawler ({$event}): {$status}, {$ok} ok, {$errors} errors"
				. ($error !== null ? '; Recrawler threw ' . $error::class : '') . '.');
		} finally {
			$this->unlock($lock);
		}
	}

	/** Indexing part of a publish answer (Hooks::INDEXING_PENDING): what will happen after the answer. */
	public function pending(string $landingId): array
	{
		$mode = $this->mode();
		$out = ['status' => 'queued', 'sitemap' => 'queued', 'notify' => 'queued', 'mode' => $mode];
		if ($mode === 'off') {
			return ['notify' => 'off'] + $out;
		}
		try {
			$entry = $this->sitemap->entry($this->landings->get($landingId));
		} catch (\Throwable) {
			return ['notify' => 'skipped', 'reason' => 'not_found'] + $out;
		}
		if (!$entry['include']) {
			return ['notify' => 'skipped', 'reason' => $entry['reason']] + $out;   // noindex, taken down…: not announced
		}
		$last = $this->lastAttempt($landingId);
		return $last !== null && time() - $last < $this->interval() ? ['notify' => 'throttled'] + $out : $out;
	}

	/** Notifications of a landing from the module journal, latest first. */
	public function status(string $landingId, int $limit = 20): array
	{
		$items = [];
		foreach ([self::ACTION, self::SKIP] as $action) {
			foreach (Audit::query('landing', $landingId, 0, $limit, $action)['items'] as $row) {
				$items[] = self::view($row);
			}
		}
		usort($items, static fn (array $a, array $b): int => [(string) $b['at'], (string) $b['id']] <=> [(string) $a['at'], (string) $a['id']]);
		$items = array_slice($items, 0, $limit);
		return [
			'landing_id' => $landingId,
			'mode' => $this->mode(),
			'interval' => $this->interval(),
			'recrawler' => ['listening' => (bool) has_action('recrawler/post_updated') || (bool) has_action('mihdan_index_now/post_updated')],
			'last' => $items[0] ?? null,
			'items' => $items,
		];
	}

	/** Was the landing really announced (sent or partly sent)? Then the next notification is post_updated. */
	private function announcedBefore(string $landingId): bool
	{
		foreach (Audit::query('landing', $landingId, 0, 100, self::ACTION)['items'] as $row) {
			foreach (is_array($row['diff'] ?? null) ? $row['diff'] : [] as $d) {
				if (($d['path'] ?? '') === '/status' && in_array($d['value'] ?? null, ['sent', 'partial'], true)) {
					return true;
				}
			}
		}
		return false;
	}

	/** The URL as a whole token of a log message (not a prefix of a longer address). */
	private static function mentions(string $message, string $url): bool
	{
		foreach (array_unique([$url, rawurldecode($url)]) as $u) {
			if (preg_match('#(^|[\s"\'(>])' . preg_quote($u, '#') . '($|[\s"\'<),])#u', $message) === 1) {
				return true;
			}
		}
		return false;
	}

	private function lock(string $name): bool
	{
		global $wpdb;
		return !is_object($wpdb) || (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) === '1';
	}

	private function unlock(string $name): void
	{
		global $wpdb;
		if (is_object($wpdb)) {
			$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
		}
	}

	/** Unix time of the last notification attempt (any status except skipped), or null. */
	private function lastAttempt(string $landingId): ?int
	{
		$row = Audit::query('landing', $landingId, 0, 1, self::ACTION)['items'][0] ?? null;
		if (!is_array($row) || !is_string($row['at'] ?? null)) {
			return null;
		}
		try {
			return (new \DateTimeImmutable($row['at'], new \DateTimeZone('UTC')))->getTimestamp();
		} catch (\Throwable) {
			return null;
		}
	}

	private function skip(string $landingId, string $reason, string $why): array
	{
		Audit::record(self::SKIP, 'landing', $landingId, null, null, "Search engines not notified: {$why}.", [['op' => 'add', 'path' => '/reason', 'value' => $reason]]);
		return ['at' => gmdate('Y-m-d H:i:s'), 'action' => self::SKIP, 'status' => 'skipped', 'reason' => $reason];
	}

	/** @param list<array> $engines */
	private function record(string $landingId, string $status, string $event, string $url, array $engines, string $summary): array
	{
		$diff = [['op' => 'add', 'path' => '/status', 'value' => $status], ['op' => 'add', 'path' => '/hook', 'value' => $event], ['op' => 'add', 'path' => '/url', 'value' => $url]];
		foreach ($engines as $i => $e) {
			$diff[] = ['op' => 'add', 'path' => '/engines/' . $i, 'value' => $e];
		}
		Audit::record(self::ACTION, 'landing', $landingId, null, null, $summary, $diff);
		return ['at' => gmdate('Y-m-d H:i:s'), 'action' => self::ACTION, 'status' => $status, 'hook' => $event, 'url' => $url, 'engines' => $engines, 'summary' => $summary];
	}

	/** Journal row → {id, at, action, status, reason, hook, url, engines, summary}. */
	private static function view(array $row): array
	{
		$out = ['id' => $row['id'] ?? null, 'at' => $row['at'] ?? null, 'action' => $row['action'] ?? null, 'status' => ($row['action'] ?? '') === self::SKIP ? 'skipped' : null, 'reason' => null, 'hook' => null, 'url' => null, 'engines' => [], 'summary' => $row['summary'] ?? ''];
		foreach (is_array($row['diff'] ?? null) ? $row['diff'] : [] as $d) {
			$path = (string) ($d['path'] ?? '');
			if (str_starts_with($path, '/engines/')) {
				$out['engines'][] = $d['value'] ?? null;
			} elseif (in_array($path, ['/status', '/reason', '/hook', '/url'], true)) {
				$out[substr($path, 1)] = $d['value'] ?? null;
			}
		}
		return $out;
	}
}
