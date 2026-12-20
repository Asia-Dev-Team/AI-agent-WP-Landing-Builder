<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Integrations\Adapters\Providers;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Integrity checks of analytics data on every save (blocking): provider of a connection known, public id
 * in its format, init by the adapter's schema; connection resources exist, are integrations of the same project;
 * inline connection ids unique; recipients of events name a connection of the landing or an integration resource
 * of the project. The resource type integration gets the same connection checks (Hooks::VALIDATE_RESOURCE).
 * Duplicates, recipients not connected on the page and missing targets are reported by the render (/validate).
 */
final class IntegrationsValidator
{
	public function __construct(
		private readonly Providers $providers,
		private readonly ?SchemaRegistry $schemas,
		private readonly ?ResourceStoreInterface $resources,
	) {
	}

	/** @return list<array> Errors::item() */
	public function document(array $doc, ?string $projectId): array
	{
		$errors = [];
		$section = is_array($doc['integrations'] ?? null) ? $doc['integrations'] : [];
		$known = [];
		foreach ((array) ($section['disabled'] ?? []) as $i => $rid) {
			if (is_string($rid)) {
				$this->resource($rid, "/integrations/disabled/{$i}", $projectId, $errors);
			}
		}
		foreach ((array) ($section['connections'] ?? []) as $i => $c) {
			$path = "/integrations/connections/{$i}";
			if (is_string($c)) {
				if (isset($known[$c])) {
					$errors[] = Errors::item('trl_integrations_invalid', "Connection {$c} is listed twice.", $path, $c, 'duplicate');
				}
				$this->resource($c, $path, $projectId, $errors);
				$known[$c] = true;
			} elseif (is_array($c)) {
				$id = (string) ($c['id'] ?? '');
				if (isset($known[$id])) {
					$errors[] = Errors::item('trl_integrations_invalid', "Connection id \"{$id}\" is used twice.", $path . '/id', $id, 'duplicate');
				}
				$known[$id] = true;
				array_push($errors, ...$this->connection($c, $path));
			}
		}
		foreach (is_array($doc['events'] ?? null) ? $doc['events'] : [] as $eid => $e) {
			foreach (is_array($e) ? (array) ($e['recipients'] ?? []) : [] as $i => $r) {
				$cid = is_array($r) ? ($r['connection'] ?? null) : null;
				if (!is_string($cid) || isset($known[$cid])) {
					continue;
				}
				$path = '/events/' . JsonPointer::escape((string) $eid) . "/recipients/{$i}/connection";
				if (str_starts_with($cid, 'res_')) {
					$this->resource($cid, $path, $projectId, $errors);
				} else {
					$errors[] = Errors::item('trl_integrations_invalid', "Recipient \"{$cid}\" is neither an inline connection of the landing nor an integration resource.", $path, $cid, 'not_found');
				}
			}
		}
		return $errors;
	}

	/** Checks of a connection: provider, public id, init. @return list<array> */
	public function connection(array $c, string $path = ''): array
	{
		$provider = (string) ($c['provider'] ?? '');
		$adapter = $this->providers->get($provider);
		if ($adapter === null) {
			return [Errors::item('trl_integrations_invalid', "Unknown provider \"{$provider}\" (GET /registry/integrations).", $path . '/provider', null, 'unknown_provider', $this->providers->ids())];
		}
		$errors = [];
		$id = (string) ($c['public_id'] ?? '');
		if (!$adapter->validId($id)) {
			$errors[] = Errors::item('trl_integrations_invalid', "\"{$id}\" is not a valid {$adapter->title()} id (example {$adapter->idExample()}).", $path . '/public_id', null, 'bad_public_id');
		}
		if ($this->schemas !== null) {
			foreach ($this->schemas->check($c['init'] ?? [], $adapter->initSchema()) as $e) {
				$errors[] = Errors::item('trl_integrations_invalid', "init of {$adapter->title()}: " . (string) ($e['message'] ?? 'invalid'), $path . '/init' . (string) ($e['path'] ?? ''), null, (string) ($e['keyword'] ?? 'invalid'), $e['allowed'] ?? null);
			}
		}
		return $errors;
	}

	private function resource(string $rid, string $path, ?string $projectId, array &$errors): void
	{
		if ($this->resources === null) {
			return;
		}
		try {
			$rec = $this->resources->get($rid);
			$r = ['type' => (string) ($rec['type'] ?? ''), 'project_id' => (string) ($rec['project_id'] ?? '')];
		} catch (TrlException $e) {
			if ($e->errorCode !== 'trl_not_found') {
				throw $e;
			}
			$r = null;
		}
		if ($r === null) {
			$errors[] = Errors::item('trl_integrations_invalid', "Connection {$rid} does not exist.", $path, $rid, 'not_found');
		} elseif ($r['type'] !== Connections::TYPE) {
			$errors[] = Errors::item('trl_integrations_invalid', "Resource {$rid} is not an analytics connection (type integration).", $path, $rid, 'wrong_type', [Connections::TYPE]);
		} elseif ($projectId !== null && $r['project_id'] !== $projectId) {
			$errors[] = Errors::item('trl_integrations_invalid', "Connection {$rid} belongs to another project.", $path, $rid, 'foreign_project');
		}
	}
}
