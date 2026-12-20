<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;

/**
 * Self-contained snapshots of versions and the dependencies of working copies.
 *
 * For Lifecycle (H):
 * - snapshot($landingId, $document) — everything a version needs to be rendered later without any other data:
 *   { snapshot_format: 1, document, resources: {<id>: {revision, type, payload}}, resolved_context:
 *     {defaults: {key: value}, project: {id, name, settings}, timezone}, fixed: {<module>: data}, deps: [...] };
 *   defaults — every inheritable key, data.tokens/variables/timezone and every key with a prefix of
 *   DEFAULT_PREFIXES (style.*), at the values in force now;
 *   resources — every resource the page reads (design, variables, linked components with nested ones, fonts,
 *   collections, entities…) at the revision that applies now; fixed — content other modules fix at publication
 *   (filter `trl_snapshot_fixed`: (array $fixed, string $landingId, array $document, array $resources) → array,
 *   e.g. the members of a collection, the result of link rules). Store it in trl_versions.snapshot and resolve
 *   with ResolveContext(mode: VERSION, snapshot: …);
 * - writeVersionDependencies($versionId, $snapshot['deps']) — rows of trl_dependencies (from_type = version);
 * - changedSincePublished($landingId) — resources whose revision in the working copy differs from the published
 *   snapshot (for publish / dry_run / validate).
 * The working copy's dependencies are rewritten on trl_landing_saved (onLandingSaved).
 */
final class Snapshots implements SnapshotServiceInterface
{
	public const FIXED_FILTER = Hooks::SNAPSHOT_FIXED;

	/** Every default with these key prefixes goes into resolved_context.defaults (besides the inheritable ones). */
	public const DEFAULT_PREFIXES = ['style.'];

	public function __construct(
		private readonly Resolver $resolver,
		private readonly DependencyService $deps,
		private readonly LandingReaderInterface $landings,
		private readonly InheritableRegistry $registry,
		private readonly Defaults $defaults,
		private readonly ?Container $c = null,
	) {
	}

	public function snapshot(string $landingId, array $document): array
	{
		$landing = $this->landing($landingId);
		$projectId = $landing['project_id'] ?? null;
		if ($this->c !== null && $this->c->has(Document::class)) {
			$document = $this->c->get(Document::class)->upgrade($document);
		}
		$ctx = new ResolveContext($landingId, $projectId, ResolveContext::WORKING);
		// The scan reads every resource the page uses (uses.resources, linked components with nested ones, ids
		// anywhere in the document and in the payloads read), so its sources hold the full set.
		$r = $this->resolver->dependencies($document, $ctx);
		$sources = $r['sources'];
		$resources = [];
		foreach ($r['used'] as $rid => $u) {
			$resources[$rid] = ['revision' => $u['revision'], 'type' => $u['type'], 'payload' => $u['payload']];
		}
		ksort($resources);
		$defaults = [];
		foreach (array_keys($this->registry->all()) as $key) {
			$defaults[$key] = $this->registry->constructorValue($key);
		}
		foreach (['data.tokens', 'data.variables', 'data.timezone'] as $key) {
			if ($this->defaults->has($key)) {
				$defaults[$key] = $this->defaults->get($key);
			}
		}
		// Defaults that renderers read for a version from the snapshot (the style compiler: style.*).
		foreach ($this->defaults->values() as $key => $value) {
			foreach (self::DEFAULT_PREFIXES as $prefix) {
				if (str_starts_with((string) $key, $prefix)) {
					$defaults[$key] = $value;
				}
			}
		}
		ksort($defaults);
		$project = $sources->project();
		$fixed = apply_filters(self::FIXED_FILTER, [], $landingId, $document, $resources);
		$deps = array_map(static function (array $d): array {
			unset($d['missing']);
			return $d;
		}, $r['dependencies']);
		return [
			'snapshot_format' => 1,
			'document' => $document,
			'resources' => $resources,
			'resolved_context' => [
				'defaults' => $defaults,
				'project' => $project ?? ['id' => $projectId, 'name' => '', 'settings' => []],
				'timezone' => $sources->timezone(),
			],
			'fixed' => is_array($fixed) ? $fixed : [],
			'deps' => $deps,
		];
	}

	/**
	 * Document for POST /landings/{id}/restore {version}: the snapshot document with every resource the
	 * snapshot holds pinned on that revision (`uses.resources.<id>.revision`), so the working copy reproduces the
	 * version while the shared objects stay as they are for other pages. Resources deleted since then are listed in
	 * `missing` (their pins are not added; the Resolver reports them).
	 *
	 * @return array{document: array, pinned: array<string, int>, missing: list<string>}
	 */
	public function restoreDocument(array $snapshot): array
	{
		$doc = is_array($snapshot['document'] ?? null) ? $snapshot['document'] : [];
		$uses = is_array($doc['uses'] ?? null) ? $doc['uses'] : [];
		$resources = is_array($uses['resources'] ?? null) ? $uses['resources'] : [];
		$pinned = [];
		$missing = [];
		foreach ((array) ($snapshot['resources'] ?? []) as $rid => $r) {
			$rid = (string) $rid;
			$rev = isset($r['revision']) ? (int) $r['revision'] : null;
			if ($rev === null) {
				continue;
			}
			if ($this->resolver->sources(new ResolveContext())->resource($rid, $rev) === null) {
				$missing[] = $rid;
				continue;
			}
			$entry = is_array($resources[$rid] ?? null) ? $resources[$rid] : [];
			$entry['revision'] = $rev;
			$resources[$rid] = $entry;
			$pinned[$rid] = $rev;
		}
		$uses['resources'] = $resources;
		$doc['uses'] = $uses;
		return ['document' => $doc, 'pinned' => $pinned, 'missing' => $missing];
	}

	/** trl_dependencies rows of a published version (call inside the publish transaction). */
	public function writeVersionDependencies(string $versionId, array $deps): void
	{
		$this->deps->writeVersion($versionId, $deps);
	}

	/**
	 * Resources whose revision in the working copy differs from the published snapshot.
	 *
	 * @return array{published_version_id:?string, changes: list<array{id:string, type:?string, published_revision:?int, working_revision:?int, change:string}>}
	 */
	public function changedSincePublished(string $landingId, ?array $workingDocument = null): array
	{
		$landing = $this->landing($landingId);
		$vid = $landing['published_version_id'] ?? null;
		$published = [];
		if (is_string($vid) && $vid !== '') {
			$version = $this->landings->version($vid);
			foreach ((array) ($version['snapshot']['resources'] ?? []) as $rid => $r) {
				$published[(string) $rid] = ['revision' => isset($r['revision']) ? (int) $r['revision'] : null, 'type' => $r['type'] ?? null];
			}
		}
		$doc = $workingDocument ?? ($landing['document'] ?? []);
		$r = $this->resolver->dependencies($doc, new ResolveContext($landingId, $landing['project_id'] ?? null, ResolveContext::WORKING));
		$working = [];
		foreach ($r['used'] as $rid => $u) {
			$working[$rid] = ['revision' => $u['revision'], 'type' => $u['type']];
		}
		$changes = [];
		if (is_string($vid) && $vid !== '') {
			foreach ($working as $rid => $w) {
				$p = $published[$rid] ?? null;
				if ($p === null) {
					$changes[] = ['id' => $rid, 'type' => $w['type'], 'published_revision' => null, 'working_revision' => $w['revision'], 'change' => 'added'];
				} elseif ($p['revision'] !== $w['revision']) {
					$changes[] = ['id' => $rid, 'type' => $w['type'], 'published_revision' => $p['revision'], 'working_revision' => $w['revision'], 'change' => 'revision'];
				}
			}
			foreach ($published as $rid => $p) {
				if (!isset($working[$rid])) {
					$changes[] = ['id' => $rid, 'type' => $p['type'], 'published_revision' => $p['revision'], 'working_revision' => null, 'change' => 'removed'];
				}
			}
		}
		return ['published_version_id' => is_string($vid) && $vid !== '' ? $vid : null, 'changes' => $changes];
	}

	/** trl_landing_saved: rewrite the working copy's dependencies. */
	public function onLandingSaved(string $landingId, array $document, ?string $projectId = null): void
	{
		$projectId ??= $this->landings->landing($landingId)['project_id'] ?? null;
		$r = $this->resolver->dependencies($document, new ResolveContext($landingId, $projectId, ResolveContext::WORKING));
		$this->deps->writeWorking($landingId, $r['dependencies']);
	}

	public function onLandingDeleted(string $landingId): void
	{
		$this->deps->forget('landing', $landingId);
	}

	/** trl_landing_deleting: the versions of the landing are deleted with it — so are their dependency rows. */
	public function onLandingDeleting(string $landingId): void
	{
		foreach ($this->landings->versionIds($landingId) as $vid) {
			$this->deps->forget('version', $vid);
		}
		$this->deps->forget('landing', $landingId);
	}

	private function landing(string $id): array
	{
		if ($this->c !== null && $this->c->has(LandingStoreInterface::class)) {
			$rec = $this->c->get(LandingStoreInterface::class)->get($id);
			return ['project_id' => $rec['project_id'] ?? null, 'published_version_id' => $rec['published_version_id'] ?? null, 'document' => $rec['document'] ?? []];
		}
		return $this->landings->landing($id) ?? throw TrlException::notFound('Landing', $id);
	}
}
