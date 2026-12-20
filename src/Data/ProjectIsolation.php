<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Project isolation of a landing document: shared resources it refers to —
 * keys of uses.resources and library.ref of tree nodes — must exist and belong to the landing's
 * project. Checked on every save (blocking errors) and cleaned when data moves to another project
 * (duplicate into another project, landing from a template).
 *
 * Other references (media bindings, language groups, links to other landings) are checked by their
 * modules through the trl_validate_document filter.
 *
 * Without a resource store (module data/resolve not loaded) nothing can be checked: references are left
 * as they are.
 */
final class ProjectIsolation
{
	/** @var array<string, string|null> resource id => project id (null — no such resource) */
	private array $cache = [];

	public function __construct(private readonly Container $c)
	{
		// a rolled-back operation (in a batch, a dry run) may have created what is cached
		if (function_exists('add_action')) {
			add_action(Hooks::CACHE_RESET, function (): void {
				$this->cache = [];
			});
		}
	}

	/**
	 * Resource references of a document.
	 *
	 * @return list<array{id: string, path: string, kind: string, node?: string}>
	 */
	public static function references(array $document): array
	{
		$refs = [];
		$uses = is_array($document['uses'] ?? null) ? ($document['uses']['resources'] ?? null) : null;
		if (is_array($uses)) {
			foreach (array_keys($uses) as $id) {
				if (is_string($id) && $id !== '') {
					$refs[] = ['id' => $id, 'path' => '/uses/resources/' . JsonPointer::escape($id), 'kind' => 'uses'];
				}
			}
		}
		$nodes = is_array($document['tree'] ?? null) ? ($document['tree']['nodes'] ?? null) : null;
		if (is_array($nodes)) {
			foreach ($nodes as $nodeId => $node) {
				$ref = is_array($node) && is_array($node['library'] ?? null) ? ($node['library']['ref'] ?? null) : null;
				if (is_string($ref) && $ref !== '') {
					$refs[] = ['id' => $ref, 'path' => '/tree/nodes/' . JsonPointer::escape((string) $nodeId) . '/library/ref', 'kind' => 'library', 'node' => (string) $nodeId];
				}
			}
		}
		return $refs;
	}

	/**
	 * Blocking errors: references to missing resources or to resources of another project.
	 *
	 * @return list<array<string, mixed>> error items, paths prefixed with $basePath
	 */
	public function errors(array $document, string $projectId, string $basePath = '', ?string $landingId = null): array
	{
		$errors = [];
		foreach (self::references($document) as $ref) {
			$owner = $this->projectOf($ref['id']);
			if ($owner === false) {
				return [];
			}
			if ($owner === null) {
				$errors[] = Errors::item('trl_data_resource_missing', "Resource {$ref['id']} does not exist.", $basePath . $ref['path'], $ref['id'], 'not_found');
			} elseif ($owner !== $projectId) {
				$errors[] = Errors::item('trl_data_foreign_resource', "Resource {$ref['id']} belongs to project {$owner}, the landing to project {$projectId}.", $basePath . $ref['path'], $ref['id'], 'foreign_project', [$projectId]);
			}
		}
		return $errors;
	}

	/**
	 * Remove references to missing resources and to resources of other projects.
	 *
	 * @param list<array<string, mixed>> $dropped appended: {path, reason, entity_id}
	 */
	public function clean(array $document, string $projectId, array &$dropped): array
	{
		foreach (self::references($document) as $ref) {
			$owner = $this->projectOf($ref['id']);
			if ($owner === false) {
				return $document;
			}
			if ($owner === $projectId) {
				continue;
			}
			$dropped[] = ['path' => $ref['path'], 'reason' => $owner === null ? 'missing_resource' : 'foreign_resource', 'entity_id' => $ref['id']];
			if ($ref['kind'] === 'uses') {
				unset($document['uses']['resources'][$ref['id']]);
			} else {
				unset($document['tree']['nodes'][$ref['node']]['library']);
			}
		}
		return $document;
	}

	/** Project of a resource; null — no such resource; false — no resource store to ask. */
	private function projectOf(string $resourceId): string|null|false
	{
		if (!$this->c->has(ResourceStoreInterface::class)) {
			return false;
		}
		if (!array_key_exists($resourceId, $this->cache)) {
			try {
				$resource = $this->c->get(ResourceStoreInterface::class)->get($resourceId);
				$this->cache[$resourceId] = isset($resource['project_id']) ? (string) $resource['project_id'] : null;
			} catch (TrlException $e) {
				if ($e->errorCode !== 'trl_not_found') {
					throw $e;
				}
				// "no such resource" is not cached: a later operation of the same batch may create it
				return null;
			}
		}
		return $this->cache[$resourceId];
	}
}
