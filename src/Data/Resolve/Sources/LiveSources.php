<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Sources;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;

/**
 * Working copy: current defaults, the project (ProjectStoreInterface of the Data module when present, else a
 * read-only query), latest (or pinned) resource revisions.
 */
final class LiveSources implements ResolveSources
{
	/** @var array<string, ?array> */
	private array $rows = [];

	/** @var array<string, ?array> "id@rev" => revision row */
	private array $revs = [];

	/** @var array<string, array{revision:int, type:string, payload:mixed}> */
	private array $used = [];

	private ?array $project = null;

	private bool $projectLoaded = false;

	public function __construct(
		private readonly InheritableRegistry $registry,
		private readonly Defaults $defaults,
		private readonly ResourceRowsInterface $resources,
		private readonly LandingReaderInterface $landings,
		private readonly ?string $projectId,
		private readonly ?ProjectStoreInterface $projects = null,
	) {
	}

	public function mode(): string
	{
		return ResolveContext::WORKING;
	}

	public function setting(string $key): mixed
	{
		return $this->registry->constructorValue($key);
	}

	public function constructorTokens(): array
	{
		$v = $this->defaults->has('data.tokens') ? $this->defaults->get('data.tokens') : [];
		return is_array($v) ? $v : [];
	}

	public function constructorVariables(): array
	{
		$v = $this->defaults->has('data.variables') ? $this->defaults->get('data.variables') : [];
		return is_array($v) ? $v : [];
	}

	public function timezone(): string
	{
		$v = $this->defaults->has('data.timezone') ? $this->defaults->get('data.timezone') : 'UTC';
		return is_string($v) && $v !== '' ? $v : 'UTC';
	}

	public function project(): ?array
	{
		if (!$this->projectLoaded) {
			$this->projectLoaded = true;
			if ($this->projectId === null) {
				return null;
			}
			if ($this->projects !== null) {
				try {
					$p = $this->projects->get($this->projectId);
					$this->project = ['id' => (string) $p['id'], 'name' => (string) ($p['name'] ?? ''), 'settings' => $this->projects->settings($this->projectId)];
				} catch (TrlException $e) {
					if ($e->errorCode !== 'trl_not_found') {
						throw $e;
					}
				}
				return $this->project;
			}
			$p = $this->landings->project($this->projectId);
			if ($p !== null) {
				$settings = $p['data']['settings'] ?? [];
				$this->project = ['id' => $p['id'], 'name' => $p['name'], 'settings' => is_array($settings) ? $settings : []];
			}
		}
		return $this->project;
	}

	public function resource(string $id, ?int $pinned): ?array
	{
		if (!array_key_exists($id, $this->rows)) {
			$this->rows[$id] = $this->resources->find($id);
		}
		$row = $this->rows[$id];
		if ($row === null) {
			return null;
		}
		$latest = (int) $row['revision'];
		$revision = $latest;
		$payload = $row['payload'];
		if ($pinned !== null && $pinned !== $latest) {
			$k = $id . '@' . $pinned;
			if (!array_key_exists($k, $this->revs)) {
				$this->revs[$k] = $this->resources->revision($id, $pinned);
			}
			if ($this->revs[$k] === null) {
				return null;
			}
			$revision = $pinned;
			$payload = $this->revs[$k]['payload'] ?? null;
		}
		$this->used[$id] = ['revision' => $revision, 'type' => (string) $row['type'], 'payload' => $payload];
		return ['id' => $id, 'type' => (string) $row['type'], 'revision' => $revision, 'latest_revision' => $latest, 'payload' => $payload, 'project_id' => $row['project_id'] ?? null];
	}

	public function fixed(): array
	{
		return [];
	}

	public function used(): array
	{
		return $this->used;
	}
}
