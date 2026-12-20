<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

/**
 * Data module (A1). Templates for other modules — export and import of project bundles (Lifecycle).
 * Container id: TemplateStoreInterface::class. (Signatures follow Data\TemplateStore.)
 */
interface TemplateStoreInterface
{
	/**
	 * @param array<string, mixed> $filters repository filters (project_id…)
	 * @return array{items: list<array>, total: int}
	 */
	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = false): array;

	/** By external ID of the agent, or null. */
	public function findByExternal(string $externalId): ?array;

	/** Portable JSON of a template (template_format). @throws \AsiaDevTeam\LandingBuilder\Core\TrlException trl_not_found */
	public function export(string $id): array;

	/** Import an exported template (new id): the export plus project_id, external_id?, name?. */
	public function import(array $input, bool $dryRun = false, ?string $note = null): array;
}
