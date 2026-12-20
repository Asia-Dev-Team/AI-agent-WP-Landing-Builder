<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Validate;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\ImportContext;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Entities;

/**
 * Blocking integrity of references on every save (Hooks::VALIDATE_DOCUMENT, Hooks::VALIDATE_RESOURCE): a JSON-LD
 * entity named in jsonld.entities, by {"$entity"} in the graph, the main entity, seo.author / seo.publisher, or
 * inside another entity exists, is of type "entity" and belongs to the same project (project isolation);
 * a landing named by seo.canonical.landing_id or a breadcrumb exists. During an import step a reference to an
 * object of the bundle not created yet is accepted (ImportContext): the import re-points it.
 */
final class References
{
	public function __construct(private readonly ?ResourceStoreInterface $resources, private readonly ?LandingStoreInterface $landings)
	{
	}

	/** @return list<array> Errors::item() */
	public function document(array $doc, ?string $projectId): array
	{
		$errors = [];
		$jsonld = is_array($doc['jsonld'] ?? null) ? $doc['jsonld'] : [];
		foreach (is_array($jsonld['entities'] ?? null) ? $jsonld['entities'] : [] as $i => $rid) {
			if (is_string($rid)) {
				$this->entity($rid, $projectId, '/jsonld/entities/' . $i, $errors);
			}
		}
		foreach (['graph', 'main_entity'] as $k) {
			if (isset($jsonld[$k])) {
				$this->walk($jsonld[$k], '/jsonld/' . $k, $projectId, $errors);
			}
		}
		$seo = is_array($doc['seo'] ?? null) ? $doc['seo'] : [];
		foreach (['author', 'publisher'] as $k) {
			if (is_array($seo[$k] ?? null) && is_string($seo[$k]['$entity'] ?? null)) {
				$this->entity($seo[$k]['$entity'], $projectId, '/seo/' . $k . '/$entity', $errors);
			}
		}
		if (is_array($seo['canonical'] ?? null) && is_string($seo['canonical']['landing_id'] ?? null)) {
			$this->landing($seo['canonical']['landing_id'], '/seo/canonical/landing_id', $errors);
		}
		foreach (is_array($seo['breadcrumbs'] ?? null) ? $seo['breadcrumbs'] : [] as $i => $b) {
			if (is_array($b) && is_string($b['landing_id'] ?? null)) {
				$this->landing($b['landing_id'], '/seo/breadcrumbs/' . $i . '/landing_id', $errors);
			}
		}
		return $errors;
	}

	/** References of an entity to other entities. @return list<array> Errors::item() */
	public function resource(string $type, mixed $payload, ?string $projectId): array
	{
		$errors = [];
		if ($type === Entities::TYPE && is_array($payload) && isset($payload['jsonld'])) {
			$this->walk($payload['jsonld'], '/jsonld', $projectId, $errors);   // the store prefixes /payload
		}
		return $errors;
	}

	private function walk(mixed $v, string $path, ?string $projectId, array &$errors): void
	{
		if (!is_array($v)) {
			return;
		}
		if (is_string($v['$entity'] ?? null)) {
			$this->entity($v['$entity'], $projectId, $path . '/$entity', $errors);
		}
		foreach ($v as $k => $item) {
			if (is_array($item)) {
				$this->walk($item, $path . '/' . JsonPointer::escape((string) $k), $projectId, $errors);
			}
		}
	}

	private function entity(string $rid, ?string $projectId, string $path, array &$errors): void
	{
		if ($this->resources === null || ImportContext::pending($rid)) {
			return;
		}
		try {
			$r = $this->resources->get($rid);
		} catch (\Throwable) {
			$errors[] = Errors::item('trl_seo_reference_invalid', "Entity {$rid} does not exist.", $path, $rid, 'not_found');
			return;
		}
		if (($r['type'] ?? null) !== Entities::TYPE) {
			$errors[] = Errors::item('trl_seo_reference_invalid', "Resource {$rid} is not a JSON-LD entity (type \"entity\").", $path, $rid, 'not_entity');
		} elseif ($projectId !== null && ($r['project_id'] ?? null) !== $projectId) {
			$errors[] = Errors::item('trl_seo_reference_invalid', "Entity {$rid} belongs to another project.", $path, $rid, 'foreign_project');
		}
	}

	private function landing(string $id, string $path, array &$errors): void
	{
		if ($this->landings !== null && !ImportContext::pending($id) && !$this->landings->exists($id)) {
			$errors[] = Errors::item('trl_seo_reference_invalid', "Landing {$id} does not exist.", $path, $id, 'not_found');
		}
	}
}
