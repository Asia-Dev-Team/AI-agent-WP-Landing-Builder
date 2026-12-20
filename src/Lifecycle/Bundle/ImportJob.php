<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Bundle;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobCancellableInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\JobHandlerInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\ImportStore;

/**
 * Long operation "import": params {import_id, scope, options}. start() plans the
 * bundle (conflicts → trl_lifecycle_import_conflict, nothing created) and lays it out per entity once;
 * step() runs the Importer phases in portions; the map of created objects is kept per import, so a repeated
 * portion never creates an object twice. Done — the parts and the laid-out bundle are removed.
 */
final class ImportJob implements JobHandlerInterface, JobCancellableInterface
{
	public function __construct(private readonly Container $c)
	{
	}

	public function type(): string
	{
		return 'import';
	}

	public function start(array $params, string $jobId): array
	{
		$importId = (string) ($params['import_id'] ?? '');
		$bundle = $this->store()->bundle($importId);
		$plan = $this->importer()->plan($bundle, (array) ($params['options'] ?? []), (string) ($params['scope'] ?? 'landing'));
		if ($plan['conflicts'] !== []) {
			throw new TrlException('trl_lifecycle_import_conflict', 'The import conflicts with existing objects (see errors); nothing was imported. Use overwrite: true or overrides.', $plan['conflicts'], null, ['plan' => $plan]);
		}
		$this->importer()->layout($importId, $bundle);
		$this->store()->setStatus($importId, 'running', $jobId);
		return [
			'phase' => $plan['create_project'] ? 'project' : 'media',
			'project_id' => $plan['project_id'],
			'plan' => $plan,
			'warnings' => $plan['warnings'],
			'done' => 0,
			'total' => Importer::plannedSteps($plan),
		];
	}

	public function step(array $params, array $state, float $deadline, string $jobId): array
	{
		$importId = (string) $params['import_id'];
		$next = $this->importer()->step($importId, $state['plan'], (array) ($params['options'] ?? []), $state, $deadline);
		if (!empty($next['finished'])) {
			$this->store()->setStatus($importId, 'done');
		}
		return $next;
	}

	public function cancel(array $params, array $state, string $jobId): void
	{
		$this->store()->setStatus((string) ($params['import_id'] ?? ''), 'failed');
	}

	private function importer(): Importer
	{
		return $this->c->get(Importer::class);
	}

	private function store(): ImportStore
	{
		return $this->c->get(ImportStore::class);
	}
}
