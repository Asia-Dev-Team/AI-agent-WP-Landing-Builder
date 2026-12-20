<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Lang;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Routing\Expiry;
use AsiaDevTeam\LandingBuilder\Routing\RouteMap;
use AsiaDevTeam\LandingBuilder\Routing\Site;

/**
 * Language groups: language versions are independent landings with their own paths; a group of
 * language links is a shared resource of the project, type "lang_group":
 *   payload { name?, members: [ { landing_id, lang, region?, x_default? } ] }
 * Mutual hreflang and x-default only between published indexable members (alternates()); the language
 * switcher gets the published members (indexable_only = false). No substitution of language, content or
 * URL by browser settings or geography.
 *
 * Other modules read alternates through the filter
 *   apply_filters('trl_lang_alternates', [], $landingId, ['indexable_only' => true])
 * (SEO — hreflang/x-default, Components — the language switcher).
 */
final class LangGroups
{
	public const TYPE = 'lang_group';

	/** @var array<string, ?array> landing id => group resource (per request) */
	private array $groupOf = [];

	public function __construct(private readonly Container $c, private readonly RouteMap $map)
	{
	}

	public static function payloadSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['members'],
			'properties' => [
				'name' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Name of the group, for people.'],
				'members' => [
					'type' => 'array',
					'minItems' => 1,
					'maxItems' => 300,
					'description' => 'Language versions: each is a landing of the same project, in one group at most.',
					'items' => [
						'type' => 'object',
						'required' => ['landing_id', 'lang'],
						'properties' => [
							'landing_id' => ['type' => 'string', 'pattern' => '^lnd_[0-9a-z]{26}$'],
							'lang' => ['type' => 'string', 'pattern' => '^[A-Za-z]{2,3}(-[A-Za-z]{4})?$', 'description' => 'Language (ISO 639-1/639-2, optional ISO 15924 script): "ru", "en", "zh-Hans". Used in hreflang.'],
							'region' => ['type' => ['string', 'null'], 'pattern' => '^([A-Za-z]{2}|[0-9]{3})$', 'description' => 'Region (ISO 3166-1 alpha-2 or UN M.49): "TH", "419". hreflang = lang-REGION.'],
							'x_default' => ['type' => 'boolean', 'description' => 'This version is the x-default (at most one per group).'],
						],
						'additionalProperties' => false,
					],
				],
			],
			'additionalProperties' => false,
		];
	}

	// ------------------------------------------------------------------ reads for other modules

	/**
	 * Alternates of a landing: members of its group that are published (live route, inside their validity
	 * window) and, with $indexableOnly, indexable — and only if the landing itself is such. Items:
	 * { landing_id, lang, region, hreflang, url, x_default, current, indexable }; the x-default member is
	 * repeated once more with hreflang "x-default".
	 *
	 * @return list<array>
	 */
	public function alternates(string $landingId, bool $indexableOnly = true, ?int $now = null): array
	{
		$now ??= time();
		$group = $this->groupOf($landingId);
		if ($group === null) {
			return [];
		}
		if ($indexableOnly && !$this->isPublic($landingId, true, $now)) {
			return [];
		}
		$out = [];
		$xDefault = null;
		foreach ((array) ($group['payload']['members'] ?? []) as $m) {
			$id = (string) ($m['landing_id'] ?? '');
			if (!$this->isPublic($id, $indexableOnly, $now)) {
				continue;
			}
			$live = $this->map->liveOf($id);
			$lang = self::langCase((string) ($m['lang'] ?? ''));
			$region = isset($m['region']) && is_string($m['region']) && $m['region'] !== '' ? strtoupper($m['region']) : null;
			$item = [
				'landing_id' => $id,
				'lang' => $lang,
				'region' => $region,
				'hreflang' => $lang . ($region !== null ? '-' . $region : ''),
				'url' => Site::url((string) $live['path']),
				'x_default' => !empty($m['x_default']),
				'current' => $id === $landingId,
				'indexable' => ($live['target']['meta']['indexable'] ?? true) !== false,
			];
			$out[] = $item;
			if ($item['x_default'] && $xDefault === null) {
				$xDefault = ['hreflang' => 'x-default'] + $item;
			}
		}
		if ($xDefault !== null) {
			$out[] = $xDefault;
		}
		return $out;
	}

	/** Live URLs of the other published members of the landing's group (their hreflang depends on it). */
	public function neighborUrls(string $landingId): array
	{
		$group = $this->groupOf($landingId);
		return $group === null ? [] : $this->memberUrls((array) ($group['payload']['members'] ?? []), $landingId);
	}

	/** The group resource the landing belongs to, or null. */
	public function groupOf(string $landingId): ?array
	{
		if (array_key_exists($landingId, $this->groupOf) && !Tx::active()) {
			return $this->groupOf[$landingId];
		}
		$found = null;
		$landings = $this->landings();
		$store = $this->store();
		if ($landings !== null && $store !== null && $landings->exists($landingId)) {
			$project = (string) ($landings->get($landingId)['project_id'] ?? '');
			foreach ($store->listByProject($project, self::TYPE) as $g) {
				if (($g['status'] ?? 'active') !== 'active') {
					continue;
				}
				foreach ((array) ($g['payload']['members'] ?? []) as $m) {
					if (($m['landing_id'] ?? null) === $landingId) {
						$found = $g;
						break 2;
					}
				}
			}
		}
		return $this->groupOf[$landingId] = $found;
	}

	public function forget(): void
	{
		$this->groupOf = [];
	}

	// ------------------------------------------------------------------ validation

	/**
	 * Integrity of a group: members are landings of the project, each landing once, each hreflang
	 * (lang-region) once, at most one x_default, no landing in another group of the project.
	 *
	 * @return list<array> error items
	 */
	public function validate(mixed $payload, string $projectId, ?string $groupId, string $base = '/members'): array
	{
		$errors = [];
		if (!is_array($payload) || !is_array($payload['members'] ?? null)) {
			return $errors;   // the payload schema reports the shape
		}
		$landings = $this->landings();
		$seenLanding = $seenLang = [];
		$xDefaults = 0;
		$others = [];
		$store = $this->store();
		if ($store !== null && $projectId !== '') {
			foreach ($store->listByProject($projectId, self::TYPE) as $g) {
				if ($g['id'] === $groupId) {
					continue;
				}
				foreach ((array) ($g['payload']['members'] ?? []) as $m) {
					$others[(string) ($m['landing_id'] ?? '')] = (string) $g['id'];
				}
			}
		}
		foreach (array_values($payload['members']) as $i => $m) {
			$p = $base . '/' . $i;
			$id = is_array($m) ? (string) ($m['landing_id'] ?? '') : '';
			if ($id === '') {
				continue;
			}
			if (isset($seenLanding[$id])) {
				$errors[] = Errors::item('trl_route_lang_group_invalid', 'The landing is listed twice.', $p . '/landing_id', $id, 'duplicate_landing');
			}
			$seenLanding[$id] = true;
			if ($landings !== null) {
				if (!$landings->exists($id)) {
					$errors[] = Errors::item('trl_route_lang_group_invalid', 'Landing not found.', $p . '/landing_id', $id, 'landing_not_found');
				} elseif ($projectId !== '' && (string) ($landings->get($id)['project_id'] ?? '') !== $projectId) {
					$errors[] = Errors::item('trl_route_lang_group_invalid', 'The landing belongs to another project.', $p . '/landing_id', $id, 'other_project', [$projectId]);
				}
			}
			if (isset($others[$id])) {
				$errors[] = Errors::item('trl_route_lang_group_conflict', 'The landing is already in language group ' . $others[$id] . '.', $p . '/landing_id', $others[$id], 'in_other_group');
			}
			$code = strtolower((string) ($m['lang'] ?? '')) . (isset($m['region']) && is_string($m['region']) && $m['region'] !== '' ? '-' . strtolower($m['region']) : '');
			if ($code !== '' && isset($seenLang[$code])) {
				$errors[] = Errors::item('trl_route_lang_group_invalid', 'Two members have the same language and region (' . $code . ').', $p . '/lang', $id, 'duplicate_hreflang');
			}
			$seenLang[$code] = true;
			if (!empty($m['x_default'])) {
				$xDefaults++;
				if ($xDefaults > 1) {
					$errors[] = Errors::item('trl_route_lang_group_invalid', 'Only one member can be x_default.', $p . '/x_default', $id, 'several_x_default');
				}
			}
		}
		return $errors;
	}

	// ------------------------------------------------------------------ API facade over the resource store

	/** @return array group view */
	public function view(array $res): array
	{
		$members = array_values((array) ($res['payload']['members'] ?? []));
		$now = time();
		$state = [];
		foreach ($members as $m) {
			$id = (string) ($m['landing_id'] ?? '');
			$live = $this->map->liveOf($id);
			$state[] = [
				'landing_id' => $id,
				'hreflang' => self::langCase((string) ($m['lang'] ?? '')) . (isset($m['region']) && is_string($m['region']) && $m['region'] !== '' ? '-' . strtoupper($m['region']) : ''),
				'published' => $live !== null,
				'indexable' => $live !== null && ($live['target']['meta']['indexable'] ?? true) !== false,
				'in_hreflang' => $this->isPublic($id, true, $now),
				'url' => $live !== null ? Site::url((string) $live['path']) : null,
			];
		}
		return [
			'id' => (string) $res['id'],
			'title' => (string) ($res['payload']['name'] ?? $res['key'] ?? 'lang_group') . ' · ' . $res['id'],
			'project_id' => $res['project_id'] ?? null,
			'external_id' => $res['external_id'] ?? null,
			'key' => $res['key'] ?? null,
			'name' => $res['payload']['name'] ?? null,
			'members' => $members,
			'status' => $res['status'] ?? 'active',
			'revision' => (int) ($res['revision'] ?? 1),
			'state' => $state,
			'issues' => $this->validate($res['payload'] ?? null, (string) ($res['project_id'] ?? ''), (string) $res['id']),
			'created_at' => $res['created_at'] ?? null,
			'updated_at' => $res['updated_at'] ?? null,
		];
	}

	public function get(string $id): array
	{
		$res = $this->requireStore()->get($id);
		if (($res['type'] ?? null) !== self::TYPE) {
			throw TrlException::notFound('Language group', $id);
		}
		return $res;
	}

	public function byExternal(string $externalId): array
	{
		$res = $this->requireStore()->byExternal($externalId);
		if (($res['type'] ?? null) !== self::TYPE) {
			throw TrlException::notFound('Language group', $externalId);
		}
		return $res;
	}

	/** @return array{items: list<array>, total: int} resources */
	public function search(?string $projectId, ?string $landingId, int $limit, int $offset): array
	{
		if ($landingId !== null) {
			$g = $this->groupOf($landingId);
			return ['items' => $g !== null ? [$g] : [], 'total' => $g !== null ? 1 : 0];
		}
		$filters = ['type' => self::TYPE];
		if ($projectId !== null) {
			$filters['project_id'] = $projectId;
		}
		$store = $this->requireStore();
		if ($projectId === null && !method_exists($store, 'search')) {
			throw TrlException::of('trl_validation_failed', 'Give project_id or landing_id.', '/project_id', null, 'required');
		}
		if (!method_exists($store, 'search')) {
			$all = $store->listByProject($projectId, self::TYPE);
			return ['items' => array_slice($all, $offset, $limit), 'total' => count($all)];
		}
		return $store->search($filters, null, 'updated_at', 'desc', $limit, $offset, true);
	}

	/** @param array $input {project_id, members, name?, key?, external_id?, status?} */
	public function create(array $input, bool $dryRun, ?string $note): array
	{
		$this->assertInput($input, ['project_id', 'members', 'name', 'key', 'external_id', 'status', 'note'], ['project_id', 'members']);
		$payload = self::payloadOf($input);
		$projectId = is_string($input['project_id']) ? $input['project_id'] : '';
		$this->assertValid($payload, $projectId, null);
		$body = ['project_id' => $projectId, 'type' => self::TYPE, 'payload' => $payload];
		foreach (['key', 'external_id', 'status'] as $k) {
			if (isset($input[$k])) {
				$body[$k] = $input[$k];
			}
		}
		return $this->write(fn (ResourceStoreInterface $s): array => $s->create($body, $dryRun, $note));
	}

	/** Full replacement (PUT): {members, name?, key?, external_id?, status?}. */
	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun, ?string $note): array
	{
		$cur = $this->get($id);
		$this->assertInput($input, ['members', 'name', 'key', 'external_id', 'status', 'note', 'project_id', 'id', 'revision'], ['members']);
		if (isset($input['project_id']) && $input['project_id'] !== $cur['project_id']) {
			throw TrlException::of('trl_validation_failed', 'A group cannot move to another project.', '/project_id', $id, 'immutable');
		}
		$payload = self::payloadOf($input);
		$this->assertValid($payload, (string) $cur['project_id'], $id);
		$body = ['payload' => $payload];
		foreach (['key', 'external_id', 'status'] as $k) {
			if (array_key_exists($k, $input)) {
				$body[$k] = $input[$k];
			}
		}
		return $this->write(fn (ResourceStoreInterface $s): array => $s->replace($id, $body, $expectedRevision, $dryRun, $note));
	}

	/** PATCH: JSON Patch or Merge Patch over {name, members, key, external_id, status}. */
	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun, ?string $note): array
	{
		$cur = $this->get($id);
		$editable = ['name' => $cur['payload']['name'] ?? null, 'members' => $cur['payload']['members'] ?? [], 'key' => $cur['key'] ?? null, 'external_id' => $cur['external_id'] ?? null, 'status' => $cur['status'] ?? 'active'];
		$editable = array_filter($editable, static fn (mixed $v): bool => $v !== null);
		$next = $jsonPatch ? JsonPatch::apply($editable, $patch) : JsonPatch::merge($editable, $patch);
		foreach (['key', 'external_id'] as $k) {
			if (!array_key_exists($k, $next) && isset($editable[$k])) {
				$next[$k] = '';   // removed by the patch: clear it in the store
			}
		}
		return $this->replace($id, $next, $expectedRevision, $dryRun, $note);
	}

	public function delete(string $id, ?int $expectedRevision, bool $dryRun): array
	{
		$this->get($id);
		return $this->write(fn (ResourceStoreInterface $s): array => $s->delete($id, $expectedRevision, $dryRun));
	}

	// ------------------------------------------------------------------ internals

	/** Published (live route, inside its validity window or kept after it) and, with $indexable, indexable. */
	private function isPublic(string $landingId, bool $indexable, int $now): bool
	{
		$live = $this->map->liveOf($landingId);
		if ($live === null) {
			return false;
		}
		$meta = (array) ($live['target']['meta'] ?? []);
		$exp = is_array($meta['expiry'] ?? null) ? $meta['expiry'] : null;
		$state = Expiry::state($exp, $now);
		if ($state === 'before' || ($state === 'expired' && ($exp['on_expire'] ?? 'keep') !== 'keep')) {
			return false;
		}
		return !$indexable || ($meta['indexable'] ?? true) !== false;
	}

	/** @param list<array> $members */
	private function memberUrls(array $members, ?string $except): array
	{
		$urls = [];
		foreach ($members as $m) {
			$id = (string) ($m['landing_id'] ?? '');
			if ($id === $except) {
				continue;
			}
			$live = $this->map->liveOf($id);
			if ($live !== null) {
				$urls[] = Site::url((string) $live['path']);
			}
		}
		return $urls;
	}

	/** Live URLs of members of payloads (for purging after a change of the group). */
	public function urlsOfPayloads(mixed ...$payloads): array
	{
		$urls = [];
		foreach ($payloads as $p) {
			if (is_array($p)) {
				array_push($urls, ...$this->memberUrls((array) ($p['members'] ?? []), null));
			}
		}
		return array_values(array_unique($urls));
	}

	private static function payloadOf(array $input): array
	{
		$payload = ['members' => $input['members'] ?? []];
		if (isset($input['name']) && $input['name'] !== '') {
			$payload = ['name' => $input['name']] + $payload;
		}
		return $payload;
	}

	private static function langCase(string $lang): string
	{
		$parts = explode('-', $lang);
		$out = strtolower($parts[0]);
		if (isset($parts[1])) {
			$out .= '-' . ucfirst(strtolower($parts[1]));
		}
		return $out;
	}

	/** @param list<string> $allowed @param list<string> $required */
	private function assertInput(array $input, array $allowed, array $required): void
	{
		$errors = [];
		foreach (array_diff(array_keys($input), $allowed) as $k) {
			$errors[] = Errors::item('trl_validation_failed', 'Unknown field.', '/' . $k, null, 'additional_property', $allowed);
		}
		foreach ($required as $k) {
			if (!array_key_exists($k, $input)) {
				$errors[] = Errors::item('trl_validation_failed', "{$k} is required.", '/' . $k, null, 'required');
			}
		}
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
	}

	private function assertValid(array $payload, string $projectId, ?string $groupId): void
	{
		$schemas = $this->c->get(\AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry::class);
		$errors = [];
		foreach ($schemas->check($payload, self::payloadSchema()) as $e) {
			$errors[] = Errors::item('trl_validation_failed', $e['message'], $e['path'] === '' ? '/' : $e['path'], $groupId, $e['keyword'], $e['allowed']);
		}
		if ($errors === []) {
			$errors = $this->validate($payload, $projectId, $groupId);
		}
		if ($errors !== []) {
			$conflict = array_filter($errors, static fn (array $e): bool => $e['code'] === 'trl_route_lang_group_conflict');
			throw new TrlException($conflict !== [] && count($conflict) === count($errors) ? 'trl_route_lang_group_conflict' : 'trl_route_lang_group_invalid', 'The language group is not valid.', $errors);
		}
	}

	/** @param callable(ResourceStoreInterface): array $op */
	private function write(callable $op): array
	{
		$store = $this->requireStore();
		try {
			return Tx::run(static fn (): array => $op($store));
		} finally {
			$this->forget();
		}
	}

	private function store(): ?ResourceStoreInterface
	{
		return $this->c->has(ResourceStoreInterface::class) ? $this->c->get(ResourceStoreInterface::class) : null;
	}

	private function requireStore(): ResourceStoreInterface
	{
		return $this->store() ?? throw new TrlException('trl_internal', 'Shared resources (module Data) are not available.');
	}

	private function landings(): ?LandingStoreInterface
	{
		return $this->c->has(LandingStoreInterface::class) ? $this->c->get(LandingStoreInterface::class) : null;
	}
}
