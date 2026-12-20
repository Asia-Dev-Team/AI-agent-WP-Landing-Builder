<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Ops;

use AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Component operations against the landing store (data module): read the working copy, apply a
 * TreeOps operation in memory, save the whole document once (schema + module checks, revision,
 * journal, dependencies — LandingStoreInterface::saveDocument). Library: component resources
 * through the resource store (same project only).
 */
final class ComponentService
{
	public function __construct(
		private readonly Container $c,
		public readonly TreeOps $ops,
		private readonly TreeValidator $validator,
		private readonly SchemaRegistry $schemas,
	) {
	}

	public function store(): LandingStoreInterface
	{
		if (!$this->c->has(LandingStoreInterface::class)) {
			throw new TrlException('trl_components_unavailable', 'The landing store (data module) is not available.');
		}
		return $this->c->get(LandingStoreInterface::class);
	}

	public function resources(): ResourceStoreInterface
	{
		if (!$this->c->has(ResourceStoreInterface::class)) {
			throw new TrlException('trl_components_unavailable', 'The resource store (data module) is not available: the component library cannot be used.');
		}
		return $this->c->get(ResourceStoreInterface::class);
	}

	public function landing(string $id): array
	{
		$l = $this->store()->get($id);
		if (!is_array($l['document'] ?? null)) {
			throw new TrlException('trl_internal', 'Landing record without a document.');
		}
		return $l;
	}

	/**
	 * Apply an operation to the landing and save.
	 *
	 * @param callable(array $doc, array $landing): array $op TreeOps result {doc, id, …}
	 * @param string|\Closure(array $result): string $summary journal summary
	 * @return array{landing: array, result: array}
	 */
	public function apply(array $landing, callable $op, string $action, string|\Closure $summary, bool $dryRun, ?string $note): array
	{
		$r = $op($landing['document'], $landing);
		$saved = $this->save($landing, $r['doc'], $action, $summary instanceof \Closure ? (string) $summary($r) : $summary, $dryRun, $note);
		return ['landing' => $saved, 'result' => $r];
	}

	public function save(array $landing, array $doc, string $action, string $summary, bool $dryRun, ?string $note): array
	{
		$summary = mb_substr($summary, 0, 1900);
		return $this->store()->saveDocument((string) $landing['id'], $doc, (int) $landing['revision'], $action, $summary, $dryRun, $note);
	}

	/**
	 * Copy or move a subtree to another landing of the same project (one transaction).
	 *
	 * @return array{source: array, target: array, result: array}
	 */
	public function transfer(array $source, string $nodeId, array $target, array $args, bool $move, bool $dryRun, ?string $note): array
	{
		if ((string) $source['project_id'] !== (string) $target['project_id']) {
			throw TrlException::of('trl_components_cross_project', 'Components are copied and moved only between landings of the same project (use export/import between projects).', '/landing', (string) $target['id'], 'cross_project', [(string) $source['project_id']]);
		}
		if ((string) $source['id'] === (string) $target['id']) {
			throw TrlException::of('trl_validation_failed', 'Target is this landing: use duplicate or move.', '/landing', (string) $target['id'], 'same_landing');
		}
		$r = $this->ops->copyInto($source['document'], $nodeId, $target['document'], $args['parent'] ?? null, $args['index'] ?? null, ($args['copy_refs'] ?? false) === true);
		return Tx::run(function () use ($source, $nodeId, $target, $r, $move, $dryRun, $note): array {
			$verb = $move ? 'Moved' : 'Copied';
			$t = $this->save($target, $r['doc'], $move ? 'component.move_in' : 'component.copy_in', "{$verb} component {$nodeId} from landing {$source['id']} as {$r['id']}", $dryRun, $note);
			$s = $source;
			if ($move) {
				$d = $this->ops->delete($source['document'], $nodeId);
				$s = $this->save($source, $d['doc'], 'component.move_out', "Moved component {$nodeId} to landing {$target['id']} as {$r['id']}", $dryRun, $note);
				$r['deleted'] = $d['deleted'];
			}
			return ['source' => $s, 'target' => $t, 'result' => $r];
		});
	}

	// ---------------------------------------------------------------- library

	/** A component resource of the landing's project. */
	public function libraryResource(array $landing, mixed $ref, ?int $revision, string $path): array
	{
		if (!is_string($ref) || preg_match('/^res_[0-7][0-9a-hjkmnp-tv-z]{25}$/D', $ref) !== 1) {
			throw TrlException::of('trl_validation_failed', 'ref — id of a component resource (res_…).', $path . '/ref', null, 'bad_ref');
		}
		try {
			$res = $this->resources()->get($ref, $revision);
		} catch (TrlException $e) {
			if ($e->errorCode === 'trl_not_found') {
				throw TrlException::of('trl_components_library_not_found', 'Library component not found' . ($revision !== null ? " (revision {$revision})" : '') . '.', $path . '/ref', $ref, 'not_found');
			}
			throw $e;
		}
		if (($res['type'] ?? null) !== 'component') {
			throw TrlException::of('trl_validation_failed', "Resource {$ref} is a \"" . (string) ($res['type'] ?? '') . '", not a component.', $path . '/ref', $ref, 'not_a_component');
		}
		if ((string) ($res['project_id'] ?? '') !== (string) $landing['project_id']) {
			throw TrlException::of('trl_components_cross_project', 'The component belongs to another project.', $path . '/ref', $ref, 'cross_project', [(string) $landing['project_id']]);
		}
		return $res;
	}

	/** Checks of a component payload: schema component-resource and tree integrity. */
	public function checkPayload(array $payload, string $path): void
	{
		$errors = $this->schemas->validate('component-resource', $payload, $path);
		if ($errors === []) {
			$errors = $this->validator->validate(['root' => $payload['root'], 'nodes' => $payload['nodes']], ['tree' => $payload], $path, true);
		}
		if ($errors !== []) {
			throw TrlException::validation($errors, 'The component is invalid: ' . count($errors) . ' problem(s).');
		}
	}

	/**
	 * New component resource (revision 1) in the landing's project.
	 *
	 * @param array{key?:mixed, external_id?:mixed, status?:mixed} $args
	 */
	public function createResource(array $landing, array $payload, array $args, bool $dryRun, ?string $note): array
	{
		$this->checkPayload($payload, '/payload');
		$store = $this->resources();
		$input = ['project_id' => (string) $landing['project_id'], 'type' => 'component', 'payload' => $payload];
		foreach (['key', 'external_id', 'status'] as $k) {
			if (is_string($args[$k] ?? null) && $args[$k] !== '') {
				$input[$k] = $args[$k];
			}
		}
		return $store->create($input, $dryRun, $note);
	}
}
