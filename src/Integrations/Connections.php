<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;

/**
 * Effective analytics connections of a landing: inherited project connections (integration resources
 * with scope "project", status active) unless integrations.inherit is false, minus integrations.disabled, plus the
 * landing's own (resource ids or inline); disabled connections skipped; one initialization per provider + public
 * id (a repeat is reported and dropped); sorted by order (default 100), then as listed.
 *
 * Connection: {id, provider, name, public_id, init, order, trigger, delay_ms, consent: {required, category}, source: project|landing|inline}.
 */
final class Connections
{
	public const TYPE = 'integration';

	public function __construct(private readonly Providers $providers)
	{
	}

	/**
	 * @param list<array{id:string, payload:mixed}> $inherited project connections (scope project)
	 * @param callable(string): mixed $resource payload of an integration resource by id (null — not available)
	 * @return array{connections: list<array>, issues: list<array>, off: bool}
	 */
	public function effective(array $doc, array $inherited, callable $resource): array
	{
		$section = is_array($doc['integrations'] ?? null) ? $doc['integrations'] : [];
		$issues = [];
		$list = [];
		$disabled = array_flip(array_filter((array) ($section['disabled'] ?? []), 'is_string'));
		if (($section['inherit'] ?? true) !== false) {
			foreach ($inherited as $i) {
				if (is_array($i['payload'] ?? null) && !isset($disabled[$i['id']])) {
					$list[] = [$i['id'], $i['payload'], 'project', '/integrations'];
				}
			}
		}
		foreach ((array) ($section['connections'] ?? []) as $k => $c) {
			$path = '/integrations/connections/' . $k;
			if (is_string($c)) {
				$p = $resource($c);
				if (!is_array($p)) {
					$issues[] = Issues::error('trl_integrations_missing', "Connection {$c} does not exist or is not an integration resource.", $path, $c);
					continue;
				}
				$list[] = [$c, $p, 'landing', $path];
			} elseif (is_array($c) && is_string($c['id'] ?? null)) {
				$list[] = [$c['id'], $c, 'inline', $path];
			}
		}
		// order first: a repeat or a second connection of a single-connection provider loses to the one loaded earlier
		$order = static fn (array $e): int => is_int($e[1]['order'] ?? null) ? $e[1]['order'] : 100;
		$keys = array_keys($list);
		usort($keys, static fn (int $a, int $b): int => [$order($list[$a]), $a] <=> [$order($list[$b]), $b]);
		$out = [];
		$seen = [];
		$byProvider = [];
		foreach ($keys as $pos) {
			[$id, $p, $source, $path] = $list[$pos];
			if (($p['status'] ?? 'active') !== 'active' || isset($out[$id])) {
				continue;
			}
			$provider = (string) ($p['provider'] ?? '');
			$adapter = $this->providers->get($provider);
			$publicId = (string) ($p['public_id'] ?? '');
			if ($adapter === null) {
				$issues[] = Issues::error('trl_integrations_provider', "Connection {$id}: unknown provider \"{$provider}\" (GET /registry/integrations).", $path, $id);
				continue;
			}
			if (!$adapter->validId($publicId)) {
				$issues[] = Issues::error('trl_integrations_public_id', "Connection {$id}: \"{$publicId}\" is not a valid {$adapter->title()} id (example {$adapter->idExample()}).", $path, $id);
				continue;
			}
			$key = $provider . ':' . $publicId;
			if (isset($seen[$key])) {
				$issues[] = Issues::warning('trl_integrations_duplicate', "Connection {$id} repeats {$seen[$key]} ({$adapter->title()} {$publicId}): it is initialized once.", $path, $id);
				continue;
			}
			$seen[$key] = $id;
			if (!$adapter->multiple() && isset($byProvider[$provider])) {
				$issues[] = Issues::warning('trl_integrations_single', "{$adapter->title()} supports one connection per page: {$id} is not loaded ({$byProvider[$provider]} is).", $path, $id);
				continue;
			}
			$byProvider[$provider] = $id;
			$load = is_array($p['load'] ?? null) ? $p['load'] : [];
			$consent = is_array($load['consent'] ?? null) ? $load['consent'] : [];
			$trigger = in_array($load['trigger'] ?? null, ['immediate', 'interaction', 'idle', 'consent'], true) ? $load['trigger'] : 'immediate';
			$out[$id] = [
				'id' => $id,
				'provider' => $provider,
				'name' => (string) ($p['name'] ?? ''),
				'public_id' => $publicId,
				'init' => is_array($p['init'] ?? null) ? $p['init'] : [],
				'order' => is_int($p['order'] ?? null) ? $p['order'] : 100,
				'trigger' => $trigger,
				'delay_ms' => is_int($load['delay_ms'] ?? null) ? $load['delay_ms'] : 0,
				'consent' => [
					'required' => $trigger === 'consent' || ($consent['required'] ?? false) === true,
					'category' => is_string($consent['category'] ?? null) ? $consent['category'] : 'analytics',
				],
				'source' => $source,
			];
		}
		$out = array_values($out);
		$off = $out === [];
		return ['connections' => $out, 'issues' => $issues, 'off' => $off];
	}

	/** Project connections inherited by its landings (live). @param list<array> $resources integration resources @return list<array{id:string, payload:array}> */
	public static function inherited(array $resources): array
	{
		$out = [];
		foreach ($resources as $r) {
			$p = $r['payload'] ?? null;
			if (is_array($p) && ($p['scope'] ?? 'landing') === 'project' && ($p['status'] ?? 'active') === 'active') {
				$out[] = ['id' => (string) $r['id'], 'payload' => $p];
			}
		}
		return $out;
	}
}
