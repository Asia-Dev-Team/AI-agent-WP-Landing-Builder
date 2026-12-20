<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing;

use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Routing\Probe\WordPressProbe;
use AsiaDevTeam\LandingBuilder\Routing\Store\RouteStore;

/**
 * Availability of a public path. Sources of conflicts:
 * - nginx — locations that answer before PHP (purge, static extensions, hidden files);
 * - system — service paths of WordPress and the server, WordPress URL namespaces and service addresses,
 *   the IndexNow key file, the paths reserved in routing.reserved_paths (reason "reserved");
 * - file — a file or directory of the document root;
 * - wp_content — an existing post, page, attachment, term, author archive, the front page "/";
 * - landing / working / redirect / gone / notfound — routes of the builder (another landing, the path
 *   reserved by a draft, a redirect, an address taken out of service with 410 or 404).
 * Warnings never block: drafts and pending posts with the slug, old slugs (WordPress redirects them), etc.
 *
 * Nothing is changed: the checker only reads.
 */
final class ConflictChecker
{
	public const ROUTE_REASONS = ['live' => 'landing', 'working' => 'working', 'redirect' => 'redirect', 'gone' => 'gone', 'notfound' => 'notfound'];

	/** @var array<string, array{conflicts: list<array>, warnings: list<array>}> WordPress part by path hash (per request) */
	private array $memo = [];

	public function __construct(
		private readonly RouteStore $store,
		private readonly WordPressProbe $probe,
		private readonly Defaults $defaults,
	) {
	}

	/**
	 * @param array{exclude_route_id?: ?string, routes?: bool, wordpress?: bool, tolerate_owned?: bool, fresh?: bool} $options
	 *        fresh — do not reuse the WordPress part checked earlier in this request (publishing re-checks)
	 *        tolerate_owned — when the landing already owns an active route at this address, conflicts with WordPress
	 *        content found since are reported as warnings (the landing keeps answering on its address)
	 * @return array{conflicts: list<array>, warnings: list<array>, owned: ?array}
	 */
	public function check(NormalizedPath $p, ?string $landingId = null, array $options = []): array
	{
		$conflicts = $warnings = [];
		$owned = null;

		// ---- routes of the builder (always fresh: may change within the request)
		if ($options['routes'] ?? true) {
			$r = $this->store->activeByHash($p->hash());
			if ($r !== null && $r['id'] !== ($options['exclude_route_id'] ?? null)) {
				if ($landingId !== null && $r['landing_id'] === $landingId) {
					$owned = $r;
				} else {
					$reason = self::ROUTE_REASONS[$r['type']] ?? 'redirect';
					$conflicts[] = $this->item($reason, 'route_' . $r['type'], self::routeMessage($r), [
						'type' => 'route', 'id' => $r['id'], 'route_type' => $r['type'], 'landing_id' => $r['landing_id'], 'path' => $r['path'],
					]);
				}
			}
		}

		// ---- WordPress, server, nginx
		if ($options['wordpress'] ?? true) {
			$wp = ($options['fresh'] ?? false) ? ($this->memo[$p->hash()] = $this->wordpress($p)) : ($this->memo[$p->hash()] ??= $this->wordpress($p));
			$tolerate = ($options['tolerate_owned'] ?? false) && $owned !== null;
			foreach ($wp['conflicts'] as $c) {
				if ($tolerate && in_array($c['reason'], ['wp_content', 'file'], true)) {
					$warnings[] = $c + ['after_publish' => true];
				} else {
					$conflicts[] = $c;
				}
			}
			array_push($warnings, ...$wp['warnings']);
		}

		return ['conflicts' => self::unique($conflicts), 'warnings' => self::unique($warnings), 'owned' => $owned];
	}

	/** Forget memoized WordPress checks (tests; long-running processes). */
	public function reset(): void
	{
		$this->memo = [];
	}

	/** @return array{conflicts: list<array>, warnings: list<array>} */
	private function wordpress(NormalizedPath $p): array
	{
		$conflicts = $warnings = [];
		foreach (StaticRules::check($p) as $c) {
			$conflicts[] = $this->item($c['reason'], $c['detail'], $c['message'], $c['object']);
		}

		if ($p->isRoot()) {
			if (!$this->defaults->get('routing.allow_front_page')) {
				$conflicts[] = $this->item('wp_content', 'front_page', '"/" is the front page of the site (a WordPress page). Taking it needs routing.allow_front_page (an owner decision, locked).', ['type' => 'front_page', 'id' => '/']);
			} else {
				$warnings[] = $this->item('wp_content', 'front_page', 'The landing will replace the front page of the site.', ['type' => 'front_page', 'id' => '/']);
			}
			return ['conflicts' => $conflicts, 'warnings' => $warnings];
		}

		foreach ((array) $this->defaults->get('routing.reserved_paths') as $reserved) {
			if (!is_string($reserved) || $reserved === '') {
				continue;
			}
			$rp = PathNormalizer::parseRequest($reserved);
			if ($rp === null) {
				continue;
			}
			if ($p->key === $rp->key || ($rp->key !== '/' && str_starts_with($p->key, $rp->key . '/'))) {
				$conflicts[] = $this->item('reserved', 'reserved_path', 'The path is inside ' . $rp->display . ', reserved in routing.reserved_paths.', ['type' => 'reserved_path', 'id' => $rp->display]);
			}
		}

		$key = $this->probe->indexNowKey();
		if ($key !== null && $p->key === '/' . mb_strtolower($key, 'UTF-8') . '.txt') {
			$conflicts[] = $this->item('system', 'indexnow_key', 'The IndexNow key file of Recrawler is answered on this address.', ['type' => 'indexnow_key', 'id' => 'indexnow']);
		}

		$file = $this->probe->fileAt($p->decodedTrimmed());
		if ($file !== null) {
			$conflicts[] = $this->item('file', 'document_root', 'A ' . $file['type'] . ' ' . $file['id'] . ' exists in the document root (nginx serves it before WordPress).', $file);
		}

		$sim = new RewriteSimulator($this->probe);
		$trimmed = trim($p->decodedTrimmed(), '/');
		foreach (array_unique([$trimmed, mb_strtolower($trimmed, 'UTF-8')]) as $variant) {
			$res = $sim->check($variant);
			foreach ($res['conflicts'] as $c) {
				$conflicts[] = $this->item($c['reason'], $c['detail'], $c['message'], $c['object']);
			}
			foreach ($res['warnings'] as $w) {
				$warnings[] = $this->item($w['reason'], $w['detail'], $w['message'], $w['object']);
			}
		}

		$n = count($p->segments);
		$last = $p->segments[$n - 1];
		if ($n === 1) {
			foreach ($this->probe->draftsWithSlug($last) as $d) {
				$warnings[] = $this->item('wp_content', 'wp_draft', 'A ' . $d['status'] . ' ' . $d['type'] . ' #' . $d['id'] . ' has this slug; it becomes a conflict when published.', $d);
			}
			foreach ($this->probe->oldSlugOwners($last) as $o) {
				$warnings[] = $this->item('wp_content', 'wp_old_slug', 'WordPress redirects this address to ' . $o['type'] . ' #' . $o['id'] . ' (its old slug); the landing would replace that redirect.', $o);
			}
		}
		$ext = StaticRules::extension(mb_strtolower($last, 'UTF-8'));
		if ($ext !== null && $p->trailingSlash && in_array($ext, StaticRules::STATIC_EXTENSIONS, true)) {
			$warnings[] = $this->item('nginx', 'static_extension_variant', 'The address without the trailing slash ends in .' . $ext . ': nginx answers it (404) instead of redirecting to the landing.', ['type' => 'nginx_location', 'id' => '.' . $ext]);
		}
		if ($p->hasEncoded() && $this->defaults->get('cache.encoded_paths') === 'bypass') {
			$warnings[] = $this->item('system', 'nginx_cache_bypass', 'The path has percent-encoded characters and cache.encoded_paths = bypass: the page will not be cached by nginx.', ['type' => 'setting', 'id' => 'cache.encoded_paths']);
		}
		return ['conflicts' => $conflicts, 'warnings' => $warnings];
	}

	/** One conflict or warning in the shape of an error item plus "detail" and "object". */
	public function item(string $reason, string $detail, string $message, array $object): array
	{
		return [
			'code' => 'trl_route_conflict',
			'reason' => $reason,
			'detail' => $detail,
			'message' => $message,
			'object' => $object,
		];
	}

	private static function routeMessage(array $r): string
	{
		return match ($r['type']) {
			'live' => 'The address is the public URL of landing ' . $r['landing_id'] . '.',
			'working' => 'The address is reserved by the draft of landing ' . $r['landing_id'] . '.',
			'redirect' => 'The address is a redirect (route ' . $r['id'] . ').',
			'gone' => 'The address was taken out of service with 410 (route ' . $r['id'] . '); delete the route to reuse it.',
			'notfound' => 'The address was taken out of service with 404 (route ' . $r['id'] . '); delete the route to reuse it.',
			default => 'The address is taken by route ' . $r['id'] . '.',
		};
	}

	/** @param list<array> $items @return list<array> */
	private static function unique(array $items): array
	{
		$seen = [];
		$out = [];
		foreach ($items as $i) {
			$k = $i['reason'] . '|' . $i['detail'] . '|' . ($i['object']['type'] ?? '') . '|' . ($i['object']['id'] ?? '');
			if (!isset($seen[$k])) {
				$seen[$k] = true;
				$out[] = $i;
			}
		}
		return $out;
	}
}
