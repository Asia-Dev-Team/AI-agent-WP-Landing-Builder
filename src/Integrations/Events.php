<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\PageTemplate;

/**
 * Managed events: the registry of types and the client form of the events of a landing — CSS selectors
 * of the target components (classes trl-n-<node>, trl-r-<role>, trl-c-<type> and [data-trl-events~=<id>] set by
 * the components toolkit), condition, parameters, repeat rule, recipients among the effective connections.
 * Checks: recipients that are not connected here, missing target nodes, duplicate events and recipients, events
 * without recipients, page views counted twice (an automatic hit of the provider and a page_view event).
 */
final class Events
{
	public const TYPES = ['page_view', 'click', 'visible', 'scroll', 'open', 'close', 'play', 'custom'];

	/** Types without target components. */
	private const PAGE_LEVEL = ['page_view', 'scroll'];

	private const TOKEN = '/^[A-Za-z0-9_-]{1,64}$/D';

	public const REGISTRY = [
		'page_view' => ['title' => 'Page view', 'condition' => ['delay_ms', 'visit'], 'targets' => false, 'description' => 'Once per page view (optionally after delay_ms). The provider\'s own automatic hit must be off (GA4 send_page_view: false, Meta Pixel page_view: false, Yandex Metrika defer: true), else the view is counted twice.'],
		'click' => ['title' => 'Click', 'condition' => ['visit'], 'targets' => true, 'description' => 'Click (or Enter/Space activation) on a target component or on an element with an action that lists the event.'],
		'visible' => ['title' => 'Element in view', 'condition' => ['threshold', 'min_ms', 'visit'], 'targets' => true, 'description' => 'A target component enters the viewport (share threshold, at least min_ms).'],
		'scroll' => ['title' => 'Scroll depth', 'condition' => ['percent', 'visit'], 'targets' => false, 'description' => 'The page is scrolled to percent of its height.'],
		'open' => ['title' => 'Component opened', 'condition' => ['visit'], 'targets' => true, 'description' => 'A modal, an accordion item, a tab or the mobile menu of a target opens (trl:open of the components script).'],
		'close' => ['title' => 'Component closed', 'condition' => ['visit'], 'targets' => true, 'description' => 'A modal or a disclosure of a target closes (trl:close).'],
		'play' => ['title' => 'Media playback', 'condition' => ['visit'], 'targets' => true, 'description' => 'A video facade of a target starts the player (trl:play) or a <video>/<audio> inside it plays.'],
		'custom' => ['title' => 'Custom event', 'condition' => ['dom_event', 'visit'], 'targets' => true, 'description' => 'The DOM event condition.dom_event on a target (or the document when the event has no targets), e.g. trl:copy, trl:slide; or window.TRL.events.track("<event id>", {params}).'],
	];

	/**
	 * @param array<string, array> $connections effective connections by id
	 * @return array{events: list<array>, nodes: array<string, string>, issues: list<array>}
	 */
	public function client(array $doc, array $connections, int $interval): array
	{
		$nodes = is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [];
		$issues = [];
		$out = [];
		$names = [];
		$signatures = [];
		$bound = [];
		foreach ($nodes as $nid => $n) {
			foreach (is_array($n) ? (array) ($n['events'] ?? []) : [] as $eid) {
				if (is_string($eid)) {
					$bound[$eid][] = 'node:' . $nid;
				}
			}
		}
		foreach (is_array($doc['actions'] ?? null) ? $doc['actions'] : [] as $aid => $a) {
			foreach (is_array($a) ? (array) ($a['events'] ?? []) : [] as $eid) {
				if (is_string($eid)) {
					$bound[$eid][] = 'action:' . $aid;
				}
			}
		}
		$pageViews = [];
		foreach (is_array($doc['events'] ?? null) ? $doc['events'] : [] as $id => $e) {
			$id = (string) $id;
			$path = '/events/' . JsonPointer::escape($id);
			if (!is_array($e) || ($e['status'] ?? 'active') !== 'active' || !in_array($e['type'] ?? null, self::TYPES, true) || preg_match(self::TOKEN, $id) !== 1) {
				continue;
			}
			$targets = is_array($e['targets'] ?? null) ? $e['targets'] : [];
			$sel = [];
			if (!in_array($e['type'], self::PAGE_LEVEL, true)) {
				$sel[] = '[data-trl-events~="' . $id . '"]';
				foreach ((array) ($targets['nodes'] ?? []) as $i => $n) {
					if (!is_string($n) || preg_match(self::TOKEN, $n) !== 1) {
						continue;
					}
					if (!isset($nodes[$n])) {
						$issues[] = Issues::warning('trl_integrations_target_missing', "Event {$id}: target node {$n} is not on the page.", $path . '/targets/nodes/' . $i);
						continue;
					}
					$sel[] = '.trl-n-' . PageTemplate::cssId($n);
					$bound[$id][] = 'node:' . $n;
				}
				foreach (['roles' => ['trl-r-', 'role'], 'types' => ['trl-c-', 'type']] as $k => [$prefix, $field]) {
					foreach ((array) ($targets[$k] ?? []) as $v) {
						if (!is_string($v) || preg_match(self::TOKEN, $v) !== 1) {
							continue;
						}
						$sel[] = '.' . $prefix . str_replace('_', '-', $v);
						$bound[$id][] = $field . ':' . $v;
						foreach ($nodes as $nid => $n) {
							if (is_array($n) && ($n[$field] ?? null) === $v) {
								$names[(string) $nid] = (string) ($n['name'] ?? '');
							}
						}
					}
				}
				foreach ((array) ($targets['nodes'] ?? []) as $n) {
					if (is_string($n) && isset($nodes[$n])) {
						$names[$n] = (string) ($nodes[$n]['name'] ?? '');
					}
				}
			}
			$name = is_string($e['name'] ?? null) && $e['name'] !== '' ? $e['name'] : $id;
			$to = [];
			$pairs = [];
			foreach ((array) ($e['recipients'] ?? []) as $i => $r) {
				$cid = is_array($r) && is_string($r['connection'] ?? null) ? $r['connection'] : null;
				if ($cid === null) {
					continue;
				}
				if (!isset($connections[$cid])) {
					$issues[] = Issues::warning('trl_integrations_recipient_off', "Event {$id}: connection {$cid} is not connected on this landing (missing, disabled or not inherited) — the event is not sent there.", $path . '/recipients/' . $i . '/connection');
					continue;
				}
				$n = is_string($r['event_name'] ?? null) && $r['event_name'] !== '' ? $r['event_name'] : $name;
				if (isset($pairs[$cid . '|' . $n])) {
					$issues[] = Issues::warning('trl_integrations_duplicate_event', "Event {$id}: connection {$cid} gets \"{$n}\" twice.", $path . '/recipients/' . $i);
					continue;
				}
				$pairs[$cid . '|' . $n] = true;
				$to[] = array_filter([
					'c' => $cid,
					'n' => $n !== $name ? $n : null,
					'map' => is_array($r['params_map'] ?? null) && $r['params_map'] !== [] ? $r['params_map'] : null,
					'params' => is_array($r['params'] ?? null) && $r['params'] !== [] ? $r['params'] : null,
				], static fn (mixed $v): bool => $v !== null);
				if ($e['type'] === 'page_view') {
					$pageViews[$cid] = $path . '/recipients/' . $i;
				}
			}
			if ($to === []) {
				$issues[] = Issues::info('trl_integrations_no_recipients', "Event {$id} has no recipients connected here: it is only logged (window.TRL.debug).", $path . '/recipients');
			}
			$repeat = is_array($e['repeat'] ?? null) ? $e['repeat'] : [];
			$mode = in_array($repeat['mode'] ?? null, ['once', 'once_per_target', 'every'], true) ? $repeat['mode'] : 'once_per_target';
			$cond = is_array($e['condition'] ?? null) ? $e['condition'] : [];
			$ev = [
				'id' => $id,
				'name' => $name,
				'type' => $e['type'],
				'cond' => $cond,
				'params' => is_array($e['params'] ?? null) ? $e['params'] : [],
				'repeat' => ['mode' => $mode, 'interval' => is_int($repeat['interval_ms'] ?? null) ? max(0, $repeat['interval_ms']) : $interval],
				'to' => $to,
			];
			if ($sel !== []) {
				$ev['sel'] = implode(',', array_values(array_unique($sel)));
				// bound to something besides its own attribute: a custom event must happen on such an element
				$ev['scoped'] = isset($bound[$id]);
			}
			$binding = array_values(array_unique($bound[$id] ?? []));
			sort($binding);
			if ($e['type'] === 'custom' && !isset($cond['dom_event'])) {
				$binding[] = 'track:' . $id;   // fired by name only: never the same as another event
			}
			$recipients = array_map(static fn (array $t): string => $t['c'] . '|' . ($t['n'] ?? $name), $to);
			sort($recipients);
			ksort($cond);
			$sig = md5((string) json_encode([$ev['type'], $cond, $binding, $recipients]));
			if ($to !== [] && isset($signatures[$sig])) {
				$issues[] = Issues::warning('trl_integrations_duplicate_event', "Event {$id} repeats event {$signatures[$sig]} (same type, condition, targets and recipients): the same hit would be sent twice.", $path);
			}
			$signatures[$sig] ??= $id;
			$out[] = $ev;
		}
		foreach ($pageViews as $cid => $p) {
			$init = $connections[$cid]['init'] ?? [];
			$auto = match ($connections[$cid]['provider'] ?? '') {
				'ga4' => ($init['send_page_view'] ?? true) !== false,
				'meta_pixel' => ($init['page_view'] ?? true) !== false,
				'yandex_metrika' => ($init['defer'] ?? false) !== true,
				default => false,
			};
			if ($auto) {
				$issues[] = Issues::warning('trl_integrations_duplicate_pageview', "Connection {$cid} counts the page view itself and gets a page_view event too: turn its automatic hit off (GA4 send_page_view: false, Meta Pixel page_view: false, Yandex Metrika defer: true) or drop the recipient.", $p);
			}
		}
		foreach ($nodes as $nid => $n) {
			if (is_array($n) && (($n['events'] ?? []) !== [] || ($n['actions'] ?? []) !== [])) {
				$names[(string) $nid] = (string) ($n['name'] ?? '');
			}
		}
		return ['events' => $out, 'nodes' => array_filter($names, static fn (string $v): bool => $v !== ''), 'issues' => $issues];
	}
}
