<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Bundle;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\FontStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\TemplateStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\ImportContext;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Lifecycle\Store\ImportStore;

/**
 * Import of a bundle: check (format, compatibility, conflicts,
 * plan of new ids) and the steps of the import job. Everything is created as drafts in the target project;
 * new ids for landings, resources, templates; node ids inside documents are kept; references between the
 * objects of the bundle are re-pointed (an object is created with the ids of those already created; while a
 * step runs, the reference checks on save accept the source ids of those not created yet — ImportContext —
 * and the phase "links" re-points what is left in landings and resources), pinned resource revisions too;
 * media: the same attachment only on the same site with the same SHA-256 (bound to the target project), else
 * an attachment with that SHA-256, else the file from the bundle or, with the bundle's SHA-256 matching, its
 * URL through the media module; references to media that could not be mapped are removed (warnings). Values
 * that start with the address of another source site are listed in a warning, never rewritten. An existing
 * landing with the same external_id is a conflict unless overwrite: true and it is in the target project — then
 * its working copy gets the imported document; what is published does not change until it is published again.
 *
 * Options: {project_id (target; for a project bundle may be absent — the project is created), overwrite,
 * landings: [source ids] (default all), overrides: {<source landing id>: {name?, external_id?, document?
 * (JSON Merge Patch over the imported document)}}, note}.
 */
final class Importer
{
	public const MAX_BYTES = 52428800;
	private const DOWNLOAD_MAX_BYTES = 52428800;
	private const DOWNLOAD_TIMEOUT = 20;
	/** Files of one font taken from a bundle; more — a warning, the rest is not downloaded. */
	private const FONT_MAX_FILES = 50;   // as many faces as a font of the style module may have (StyleSchemas faces maxItems)
	private const PHASES = ['project', 'media', 'resources', 'templates', 'landings', 'links', 'lang_groups', 'done'];

	public function __construct(private readonly Container $c, private readonly ImportStore $store)
	{
	}

	/** @throws TrlException trl_lifecycle_import_incompatible | trl_lifecycle_import_invalid */
	public function check(array $bundle): void
	{
		$format = $bundle['bundle_format'] ?? null;
		$docMax = defined('TRL_FORMAT_VERSION') ? TRL_FORMAT_VERSION : 1;
		if ($format !== BundleData::FORMAT) {
			throw new TrlException('trl_lifecycle_import_incompatible', 'Unsupported bundle_format ' . json_encode($format) . '.', [
				Errors::item('trl_lifecycle_import_incompatible', null, '/bundle_format', null, 'unsupported_format', [BundleData::FORMAT]),
			]);
		}
		if (!is_array($bundle['generator'] ?? null) || !is_int($bundle['generator']['document_format'] ?? 1) || ($bundle['generator']['document_format'] ?? 1) > $docMax) {
			throw new TrlException('trl_lifecycle_import_incompatible', 'The bundle has no generator or a newer document format than this module supports.', [
				Errors::item('trl_lifecycle_import_incompatible', null, '/generator/document_format', null, 'format_too_new', [$docMax]),
			]);
		}
		$errors = [];
		$item = static function (string $path, string $msg) use (&$errors): void {
			$errors[] = Errors::item('trl_lifecycle_import_invalid', $msg, $path, null, 'type');
		};
		foreach (['landings', 'resources', 'resource_revisions', 'media', 'templates', 'fonts', 'projects'] as $key) {
			if (isset($bundle[$key]) && (!is_array($bundle[$key]) || !array_is_list($bundle[$key]))) {
				$item("/{$key}", "{$key} must be a list.");
				continue;
			}
			foreach ((array) ($bundle[$key] ?? []) as $i => $e) {
				if (!is_array($e)) {
					$item("/{$key}/{$i}", 'Must be an object.');
				}
			}
		}
		if ($errors === []) {
			foreach ((array) ($bundle['landings'] ?? []) as $i => $l) {
				if (!is_string($l['id'] ?? null) || !is_array($l['document'] ?? null) || (isset($l['document']['route']) && !is_array($l['document']['route']))) {
					$item("/landings/{$i}", 'A landing needs id and document (route — an object).');
				}
			}
			foreach ((array) ($bundle['resources'] ?? []) as $i => $r) {
				if (!is_string($r['id'] ?? null) || !is_string($r['type'] ?? null) || !array_key_exists('payload', $r)) {
					$item("/resources/{$i}", 'A resource needs id, type and payload.');
				}
			}
			foreach ((array) ($bundle['resource_revisions'] ?? []) as $i => $r) {
				if (!is_string($r['id'] ?? null) || !is_int($r['revision'] ?? null)) {
					$item("/resource_revisions/{$i}", 'A revision needs id and revision.');
				}
			}
		}
		if ($errors !== []) {
			throw new TrlException('trl_lifecycle_import_invalid', 'The bundle is malformed.', $errors);
		}
	}

	/** @return array{project_id: ?string, overwrite: bool, landings: ?list<string>, overrides: array, note: ?string} */
	public function options(array $o, string $scope, array $bundle): array
	{
		$errors = [];
		$project = $o['project_id'] ?? null;
		if ($project !== null && !is_string($project)) {
			$errors[] = Errors::item('trl_validation_failed', 'project_id must be a string.', '/project_id', null, 'type');
		} elseif ($project === null && $scope !== 'project') {
			$errors[] = Errors::item('trl_validation_failed', 'project_id (target project) is required.', '/project_id', null, 'required');
		} elseif ($project !== null && !$this->c->get(ProjectStoreInterface::class)->exists($project)) {
			$errors[] = Errors::item('trl_validation_failed', "Project {$project} does not exist.", '/project_id', $project, 'not_found');
		}
		$landings = $o['landings'] ?? null;
		if ($landings !== null && (!is_array($landings) || !array_is_list($landings) || array_filter($landings, 'is_string') !== $landings)) {
			$errors[] = Errors::item('trl_validation_failed', 'landings must be a list of source landing ids.', '/landings', null, 'type');
		}
		$overrides = $o['overrides'] ?? [];
		if (!is_array($overrides) || ($overrides !== [] && array_is_list($overrides))) {
			$errors[] = Errors::item('trl_validation_failed', 'overrides must be an object {<source landing id>: {name?, external_id?, document?}}.', '/overrides', null, 'type');
			$overrides = [];
		}
		$sourceIds = array_column((array) ($bundle['landings'] ?? []), 'id');
		foreach ($overrides as $sid => $ov) {
			$bad = !in_array($sid, $sourceIds, true) || !is_array($ov) || array_diff(array_keys($ov), ['name', 'external_id', 'document']) !== []
				|| (isset($ov['name']) && !is_string($ov['name'])) || (isset($ov['external_id']) && !is_string($ov['external_id'])) || (isset($ov['document']) && !is_array($ov['document']));
			if ($bad) {
				$errors[] = Errors::item('trl_validation_failed', 'Unknown landing or bad field in overrides.', '/overrides/' . $sid, (string) $sid, 'invalid_override', ['name', 'external_id', 'document']);
			}
		}
		$note = $o['note'] ?? null;
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		return ['project_id' => $project, 'overwrite' => ($o['overwrite'] ?? false) === true, 'landings' => $landings, 'overrides' => $overrides, 'note' => is_string($note) ? mb_substr($note, 0, 2000) : null];
	}

	/**
	 * Plan of the import (the answer of dry_run; the job starts from it): what is created, reused or
	 * overwritten, conflicts and warnings.
	 */
	public function plan(array $bundle, array $options, string $scope): array
	{
		$this->check($bundle);
		$opts = $this->options($options, $scope, $bundle);
		$conflicts = $warnings = [];
		$project = $opts['project_id'];
		$landings = [];
		foreach ((array) ($bundle['landings'] ?? []) as $i => $l) {
			if ($opts['landings'] !== null && !in_array($l['id'], $opts['landings'], true)) {
				continue;
			}
			$o = $opts['overrides'][$l['id']] ?? [];
			$external = array_key_exists('external_id', $o) ? $o['external_id'] : ($l['external_id'] ?? null);
			$entry = ['source_id' => $l['id'], 'name' => (string) ($o['name'] ?? $l['name'] ?? ''), 'external_id' => is_string($external) && $external !== '' ? $external : null, 'action' => 'create', 'target_id' => null, 'drop_route' => false];
			if ($entry['external_id'] !== null && ($existing = $this->c->get(LandingStoreInterface::class)->findByExternal($entry['external_id'])) !== null) {
				if ($opts['overwrite'] && $project !== null && ($existing['project_id'] ?? null) === $project) {
					$entry['action'] = 'overwrite';
					$entry['target_id'] = (string) $existing['id'];
				} else {
					$conflicts[] = Errors::item('trl_lifecycle_import_conflict', "A landing with external_id \"{$entry['external_id']}\" exists: {$existing['id']} (project {$existing['project_id']}). Overwrite works only in that project (overwrite: true); else override external_id.", "/landings/{$i}/external_id", (string) $existing['id'], 'external_id_exists');
				}
			}
			$path = $l['document']['route']['path'] ?? null;
			if (is_string($path) && $path !== '' && !isset($o['document']['route'])) {
				try {
					$available = $this->c->get(RouteServiceInterface::class)->check($path, $entry['target_id'])['available'];
				} catch (TrlException) {
					$available = false;
				}
				if (!$available) {
					$entry['drop_route'] = true;
					$warnings[] = Errors::item('trl_lifecycle_import_conflict', "The path {$path} is taken here: the imported draft gets no path (set /route/path later).", "/landings/{$i}/document/route/path", $l['id'], 'route_dropped');
				}
			}
			$landings[] = $entry;
		}
		$resources = [];
		foreach ((array) ($bundle['resources'] ?? []) as $i => $r) {
			$entry = ['source_id' => $r['id'], 'type' => $r['type'], 'key' => $r['key'] ?? null, 'action' => 'create'];
			$external = $r['external_id'] ?? null;
			if (is_string($external) && $external !== '') {
				try {
					$existing = $this->c->get(ResourceStoreInterface::class)->byExternal($external);
				} catch (TrlException) {
					$existing = null;
				}
				if ($existing !== null) {
					if ($opts['overwrite'] && ($existing['project_id'] ?? null) === $project) {
						$entry['action'] = 'overwrite';
						$entry['target_id'] = (string) $existing['id'];
					} else {
						$entry['drop_external_id'] = true;
						$warnings[] = Errors::item('trl_lifecycle_import_conflict', "external_id \"{$external}\" is used by resource {$existing['id']}: the copy is imported without it.", "/resources/{$i}/external_id", (string) $existing['id'], 'external_id_dropped');
					}
				}
			}
			$resources[] = $entry;
		}
		$sameSite = rtrim((string) ($bundle['generator']['site'] ?? ''), '/') === rtrim((string) home_url('/'), '/');
		$urls = $sameSite ? [] : self::sourceSiteUrls($bundle, $opts['landings']);
		if ($urls !== []) {
			$warnings[] = Errors::item('trl_lifecycle_import_invalid', count($urls) . ' value(s) start with the address of the source site ' . $bundle['generator']['site'] . ' and are not rewritten: change them where needed (JSON Pointers in the bundle — "paths").', '/generator/site', null, 'source_site_urls') + ['paths' => $urls];
		}
		$media = [];
		foreach ((array) ($bundle['media'] ?? []) as $i => $m) {
			$media[] = ['source_id' => isset($m['id']) ? (string) $m['id'] : null] + $this->mediaPlan($m, $i, $sameSite, $warnings);
		}
		return [
			'compatible' => true,
			'scope' => $scope,
			'project_id' => $project,
			'create_project' => $project === null,
			'source_project_id' => $bundle['projects'][0]['id'] ?? null,
			'overwrite' => $opts['overwrite'],
			'landings' => $landings,
			'resources' => $resources,
			'templates' => count((array) ($bundle['templates'] ?? [])),
			'media' => $media,
			'conflicts' => $conflicts,
			'warnings' => $warnings,
		];
	}

	/** Lay the bundle out per entity in the import's rows (once, when the import starts). */
	public function layout(string $importId, array $bundle): void
	{
		$this->store->layout($importId, [
			'landing' => (array) ($bundle['landings'] ?? []),
			'resource' => (array) ($bundle['resources'] ?? []),
			'revision' => (array) ($bundle['resource_revisions'] ?? []),
			'template' => (array) ($bundle['templates'] ?? []),
			'media' => (array) ($bundle['media'] ?? []),
			'font' => (array) ($bundle['fonts'] ?? []),
			'project' => (array) ($bundle['projects'] ?? []),
		]);
	}

	/**
	 * Steps of the import job for a plan when nothing has to be retried (its progress total): one per object
	 * (project, media file, resource including language groups, template, landing), at most one per landing
	 * and resource whose references to other imported objects are re-pointed ("links"), and the closing
	 * step of each phase after "project".
	 */
	public static function plannedSteps(array $plan): int
	{
		$media = count(array_filter((array) ($plan['media'] ?? []), static fn (mixed $m): bool => is_array($m) && (string) ($m['source_id'] ?? '') !== ''));
		$resources = (array) ($plan['resources'] ?? []);
		$landings = count((array) ($plan['landings'] ?? []));
		$links = $landings + count(array_filter($resources, static fn (mixed $r): bool => is_array($r) && ($r['type'] ?? null) !== 'lang_group'));
		return (!empty($plan['create_project']) ? 1 : 0) + $media + count($resources) + (int) ($plan['templates'] ?? 0) + $landings + $links + count(self::PHASES) - 2;
	}

	/**
	 * One portion of the import job (inside the job's transaction). Phases: project → media → resources →
	 * templates → landings → links (references between the imported objects) → lang groups → done.
	 */
	public function step(string $importId, array $plan, array $options, array $state, float $deadline): array
	{
		$note = isset($options['note']) && is_string($options['note']) ? $options['note'] : 'Import ' . $importId;
		$first = true;
		while ($state['phase'] !== 'done' && ($first || microtime(true) <= $deadline)) {
			$first = false;
			$map = $this->store->map($importId);
			// the reference checks on save accept the source ids of the objects not created yet
			$progress = ImportContext::run($this->pending($plan, $map, $state), function () use ($importId, $plan, $options, &$state, $map, $note): string|bool {
				return match ($state['phase']) {
					'project' => $this->stepProject($importId, $state, $note),
					'media' => $this->stepMedia($importId, $plan, $state, $map),
					'resources' => $this->stepResources($importId, $plan, $state, $map, $note, false),
					'templates' => $this->stepTemplates($importId, $state, $map, $note),
					'landings' => $this->stepLandings($importId, $plan, $options, $state, $map, $note),
					'links' => $this->stepLinks($importId, $state, $map, $note),
					'lang_groups' => $this->stepResources($importId, $plan, $state, $map, $note, true),
					default => false,
				};
			});
			$state['done'] = ($state['done'] ?? 0) + 1;
			if ($progress === false) {
				$state['phase'] = self::PHASES[array_search($state['phase'], self::PHASES, true) + 1] ?? 'done';
			}
			if ($state['phase'] !== 'done') {
				// retries (a file not stored yet) add steps: done never passes total
				$state['total'] = max((int) ($state['total'] ?? 0), $state['done'] + 1);
			}
			if ($progress === 'wait') {
				return $state;   // a file is stored after this portion commits
			}
		}
		if ($state['phase'] !== 'done') {
			return $state;
		}
		// "links" may need fewer steps than planned (only objects that refer to imported objects created after them)
		$state['done'] = $state['total'] = max((int) ($state['total'] ?? 0), (int) $state['done']);
		$map = $this->store->map($importId);
		return ['finished' => true, 'failed' => false, 'errors' => [], 'result' => [
			'import_id' => $importId,
			'project_id' => $state['project_id'],
			'map' => $map,
			'landings' => array_values($map['landing'] ?? []),
			'warnings' => $state['warnings'] ?? [],
		]] + $state;
	}

	private function stepProject(string $importId, array &$state, ?string $note): bool
	{
		if ($state['project_id'] === null) {
			$mapped = $this->store->mapped($importId, 'project', 'target');
			if ($mapped === null) {
				$p = (array) ($this->store->entities($importId, 'project')[0] ?? []);
				$external = is_string($p['external_id'] ?? null) && $this->c->get(ProjectStoreInterface::class)->findByExternal($p['external_id']) === null ? $p['external_id'] : null;
				$rec = $this->c->get(ProjectStoreInterface::class)->create(array_filter(['name' => (string) ($p['name'] ?? 'Imported project'), 'external_id' => $external, 'data' => is_array($p['data'] ?? null) && $p['data'] !== [] ? $p['data'] : null], static fn (mixed $v): bool => $v !== null), false, $note);
				$mapped = (string) $rec['id'];
				$this->store->putMap($importId, 'project', 'target', $mapped);
			}
			$state['project_id'] = $mapped;
		}
		return false;
	}

	/** Media: reuse now (binding to the target project), or store one file after this portion commits ("wait"). */
	private function stepMedia(string $importId, array $plan, array &$state, array $map): string|bool
	{
		$project = (string) $state['project_id'];
		$media = $this->c->get(MediaServiceInterface::class);
		$items = $this->store->entities($importId, 'media');
		foreach ($plan['media'] as $i => $m) {
			$sid = (string) ($m['source_id'] ?? '');
			if ($sid === '' || isset($map['media'][$sid]) || in_array($sid, $state['media_failed'] ?? [], true)) {
				continue;
			}
			if ($m['action'] === 'reuse') {
				$media->bindProject((int) $m['target_id'], $project);
				$this->store->putMap($importId, 'media', $sid, (string) $m['target_id']);
				return true;
			}
			if ($m['action'] === 'missing' || ($state['media_tries'][$sid] ?? 0) >= 2) {
				$state['media_failed'][] = $sid;
				if ($m['action'] !== 'missing') {
					$state['warnings'][] = Errors::item('trl_lifecycle_import_invalid', 'The media file could not be stored; references to it are removed.', "/media/{$i}", $sid, 'media_not_stored');
				}
				return true;
			}
			$state['media_tries'][$sid] = ($state['media_tries'][$sid] ?? 0) + 1;
			$item = (array) ($items[$i] ?? []);
			Tx::afterCommit(function () use ($importId, $item, $m, $sid, $project, $media): void {
				try {
					$bytes = $m['action'] === 'upload' ? base64_decode((string) ($item['data'] ?? ''), true) : $this->download((string) ($item['url'] ?? ''));
					$sha = is_string($item['sha256'] ?? null) ? strtolower($item['sha256']) : null;
					// a downloaded file only with the bundle's SHA-256 matching; a file inside the bundle — when given
					if (!is_string($bytes) || $bytes === '' || ($sha === null && $m['action'] !== 'upload') || ($sha !== null && !hash_equals($sha, hash('sha256', $bytes)))) {
						error_log('[ai-agent-wp-landing-builder] import ' . $importId . ': media ' . $sid . ' has no valid content');
						return;
					}
					$id = $media->importFile($bytes, (string) ($item['filename'] ?? ('media-' . $sid)), array_filter([
						'project_id' => $project,
						'alt' => $item['alt'] ?? null, 'title' => $item['title'] ?? null, 'caption' => $item['caption'] ?? null, 'description' => $item['description'] ?? null,
						'focal' => is_array($item['focal'] ?? null) ? $item['focal'] : null,
					], static fn (mixed $v): bool => $v !== null && $v !== ''));
					$this->store->putMap($importId, 'media', $sid, (string) $id);
				} catch (\Throwable $e) {
					error_log('[ai-agent-wp-landing-builder] import ' . $importId . ': media ' . $sid . ' not stored: ' . $e->getMessage());
				}
			});
			return 'wait';
		}
		return false;
	}

	/** Resources in dependency order; fonts — with their files after the portion commits; language groups after landings. */
	private function stepResources(string $importId, array $plan, array &$state, array $map, ?string $note, bool $langGroups): string|bool
	{
		$all = [];
		foreach ($this->store->entities($importId, 'resource') as $i => $r) {
			if (($r['type'] === 'lang_group') === $langGroups && !isset($map['resource'][$r['id']]) && !in_array($r['id'], $state['resource_failed'] ?? [], true)) {
				$all[$i] = $r;
			}
		}
		if ($all === []) {
			return false;
		}
		$pending = array_fill_keys(array_column($all, 'id'), true);
		$pick = null;
		foreach ($all as $i => $r) {
			if (array_diff(BundleData::mentions($r['payload'], $pending), [$r['id']]) === []) {
				$pick = $i;
				break;
			}
		}
		$pick ??= array_key_first($all);   // a cycle: create it now, its unresolved references are re-pointed in "links"
		$r = $all[$pick];
		$entry = $plan['resources'][$pick] ?? ['action' => 'create'];
		$dropped = [];
		$payload = BundleData::remap($r['payload'], $this->idMap($map), $this->mediaMap($map), $dropped, "/resources/{$pick}/payload");
		$this->warnDropped($state, $dropped);
		$project = (string) $state['project_id'];
		if ($langGroups) {
			$payload['members'] = array_values(array_filter((array) ($payload['members'] ?? []), static fn (mixed $m): bool => is_array($m) && in_array($m['landing_id'] ?? null, $map['landing'] ?? [], true)));
			if ($payload['members'] === []) {
				$this->store->putMap($importId, 'resource', $r['id'], '');
				return true;
			}
		}
		if ($r['type'] === 'font' && $entry['action'] !== 'overwrite') {
			return $this->font($importId, $r, $entry, $payload, $project, $state, $note);
		}
		Tx::run(function () use ($importId, $r, $entry, $payload, $project, $note, &$state): void {
			$this->importResource($importId, $r, $entry, $payload, $project, $note, $state);
		});
		return true;
	}

	/**
	 * Create or overwrite a resource; earlier revisions the bundle pins are recreated first, so every pinned
	 * revision has a target revision ("revision" map "<source id>@<n>" → target revision).
	 */
	private function importResource(string $importId, array $r, array $entry, mixed $payload, string $project, ?string $note, array &$state): void
	{
		$store = $this->c->get(ResourceStoreInterface::class);
		$history = [];
		foreach ($this->store->entities($importId, 'revision') as $rev) {
			if (($rev['id'] ?? null) === $r['id'] && (int) $rev['revision'] !== (int) ($r['revision'] ?? 0)) {
				$history[(int) $rev['revision']] = BundleData::remap($rev['payload'] ?? null, $this->idMap($this->store->map($importId)), $this->mediaMap($this->store->map($importId)));
			}
		}
		ksort($history);
		$steps = $history + [(int) ($r['revision'] ?? 0) => $payload];
		if ($entry['action'] === 'overwrite') {
			$target = (string) $entry['target_id'];
		} else {
			$key = is_string($r['key'] ?? null) && $r['key'] !== '' ? $r['key'] : null;
			if ($key !== null && $history === [] && ($same = $store->find($project, $r['type'], $key)) !== null && Json::equals($same['payload'], $payload)) {
				$this->store->putMap($importId, 'revision', $r['id'] . '@' . (int) ($r['revision'] ?? 0), (string) $same['revision']);
				$this->store->putMap($importId, 'resource', $r['id'], (string) $same['id']);
				return;   // the same resource is already in the project
			}
			for ($base = $key, $n = 2; $key !== null && $store->find($project, $r['type'], $key) !== null; $n++) {
				$key = mb_substr((string) $base, 0, 180) . '-' . $n;
			}
			$external = empty($entry['drop_external_id']) && is_string($r['external_id'] ?? null) ? $r['external_id'] : null;
			$firstRev = array_key_first($steps);
			$created = $store->create(array_filter(['project_id' => $project, 'type' => $r['type'], 'key' => $key, 'external_id' => $external], static fn (mixed $v): bool => $v !== null) + ['payload' => $steps[$firstRev]], false, $note);
			$target = (string) $created['id'];
			$this->store->putMap($importId, 'revision', $r['id'] . '@' . $firstRev, (string) $created['revision']);
			unset($steps[$firstRev]);
		}
		foreach ($steps as $rev => $p) {
			$cur = $store->get($target);
			$done = Json::equals($cur['payload'], $p) ? $cur : $store->replace($target, ['payload' => $p], (int) $cur['revision'], false, $note);
			$this->store->putMap($importId, 'revision', $r['id'] . '@' . $rev, (string) $done['revision']);
		}
		$this->store->putMap($importId, 'resource', $r['id'], $target);
	}

	/** A font: its files are written by the style module after this portion commits; "wait" until mapped. */
	private function font(string $importId, array $r, array $entry, mixed $payload, string $project, array &$state, ?string $note): string|bool
	{
		if (($state['font_tries'][$r['id']] ?? 0) >= 2) {
			$state['resource_failed'][] = $r['id'];
			$state['warnings'][] = Errors::item('trl_lifecycle_import_invalid', 'The font could not be imported (files missing or rejected).', '/resources', $r['id'], 'font_not_stored');
			return true;
		}
		$state['font_tries'][$r['id']] = ($state['font_tries'][$r['id']] ?? 0) + 1;
		$warn = $state['font_tries'][$r['id']] === 1;   // a retry does not repeat the warnings
		$files = [];
		$at = 0;
		foreach ($this->store->entities($importId, 'font') as $n => $f) {
			if (($f['resource_id'] ?? null) === $r['id']) {
				$files = array_values((array) ($f['files'] ?? []));
				$at = $n;
			}
		}
		if (count($files) > self::FONT_MAX_FILES) {
			if ($warn) {
				$state['warnings'][] = Errors::item('trl_lifecycle_import_invalid', 'The font has ' . count($files) . ' files in the bundle: only the first ' . self::FONT_MAX_FILES . ' are taken.', "/fonts/{$at}/files", $r['id'], 'font_files_limit');
			}
			$files = array_slice($files, 0, self::FONT_MAX_FILES);
		}
		$max = $this->fontMaxBytes();
		foreach ($files as $j => $file) {
			// a file inside the bundle — its decoded size; a file by URL — the size the bundle gives (the download is limited too)
			$size = is_array($file) && is_string($file['data'] ?? null) ? intdiv(strlen(rtrim($file['data'], '=')) * 3, 4) : ($file['size'] ?? null);
			if (is_int($size) && $size > $max) {
				if ($warn) {
					$state['warnings'][] = Errors::item('trl_lifecycle_import_invalid', "The font file is larger than style.font_max_bytes ({$max} bytes): it is not taken.", "/fonts/{$at}/files/{$j}", $r['id'], 'font_file_too_large');
				}
				unset($files[$j]);
			}
		}
		$key = is_string($r['key'] ?? null) && $r['key'] !== '' ? $r['key'] : null;
		$external = empty($entry['drop_external_id']) && is_string($r['external_id'] ?? null) ? $r['external_id'] : null;
		Tx::afterCommit(function () use ($importId, $r, $payload, $project, $files, $key, $external, $note, $max): void {
			try {
				$bytes = [];
				foreach ($files as $file) {
					$data = is_string($file['data'] ?? null) ? base64_decode($file['data'], true) : $this->download((string) ($file['url'] ?? ''), $max);
					if (is_string($data) && strlen($data) <= $max && is_string($file['sha256'] ?? null) && hash_equals(strtolower($file['sha256']), hash('sha256', $data))) {
						$bytes[strtolower($file['sha256'])] = $data;
					}
				}
				$rec = $this->c->get(FontStoreInterface::class)->create($project, (array) $payload, $key, $external, $note, $bytes, false);
				$this->store->putMap($importId, 'resource', $r['id'], (string) $rec['id']);
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] import ' . $importId . ': font ' . $r['id'] . ' not imported: ' . $e->getMessage());
			}
		});
		return 'wait';
	}

	private function stepTemplates(string $importId, array &$state, array $map, ?string $note): bool
	{
		foreach ($this->store->entities($importId, 'template') as $i => $t) {
			$sid = (string) ($t['template']['id'] ?? $i);
			if (isset($map['template'][$sid])) {
				continue;
			}
			$dropped = [];
			$t = BundleData::remap($t, $this->idMap($map), $this->mediaMap($map), $dropped, "/templates/{$i}");
			$this->warnDropped($state, $dropped);
			$store = $this->c->get(TemplateStoreInterface::class);
			Tx::run(function () use ($importId, $t, $sid, $state, $note, $store): void {
				$ext = $t['template']['external_id'] ?? null;
				$input = $t;
				$input['project_id'] = (string) $state['project_id'];
				if (!is_string($ext) || $store->findByExternal($ext) !== null) {
					$input['external_id'] = null;
				}
				$rec = $store->import($input, false, $note);
				$this->store->putMap($importId, 'template', $sid, (string) $rec['id']);
			});
			return true;
		}
		return false;
	}

	private function stepLandings(string $importId, array $plan, array $options, array &$state, array $map, ?string $note): bool
	{
		foreach ($plan['landings'] as $entry) {
			$sid = $entry['source_id'];
			if (isset($map['landing'][$sid])) {
				continue;
			}
			$source = null;
			foreach ($this->store->entities($importId, 'landing') as $l) {
				if ($l['id'] === $sid) {
					$source = $l;
					break;
				}
			}
			$o = (array) (($options['overrides'] ?? [])[$sid] ?? []);
			$dropped = [];
			// ids of the objects created so far; landings created later are re-pointed in "links"
			$doc = BundleData::remap($source['document'], $this->idMap($map), $this->mediaMap($map), $dropped, "/landings/{$sid}/document");
			$this->warnDropped($state, $dropped);
			$doc = $this->repin($doc, $map, $state, $sid);
			if ($entry['drop_route']) {
				unset($doc['route']['path']);
			}
			if (isset($o['document'])) {
				$doc = JsonPatch::merge($doc, (array) $o['document']);
			}
			$name = $entry['name'] !== '' ? $entry['name'] : 'Imported ' . $sid;
			Tx::run(function () use ($importId, $entry, $doc, $sid, $state, $note, $name): void {
				$landings = $this->c->get(LandingStoreInterface::class);
				if ($entry['action'] === 'overwrite') {
					$existing = $landings->get((string) $entry['target_id']);
					$rec = $landings->saveDocument((string) $entry['target_id'], $doc, (int) $existing['revision'], 'import', "Working copy replaced by import {$importId} (source {$sid}).", false, $note);
					if ($name !== ($existing['name'] ?? '')) {
						$rec = $landings->updateRecord((string) $entry['target_id'], ['name' => $name], null, 'import', 'Name from import.');
					}
				} else {
					$rec = $landings->create(array_filter(['project_id' => (string) $state['project_id'], 'name' => $name, 'external_id' => $entry['external_id'], 'document' => $doc], static fn (mixed $v): bool => $v !== null), false, $note, 'import', "Imported by {$importId} from landing {$sid}.");
				}
				$this->store->putMap($importId, 'landing', $sid, (string) $rec['id']);
			});
			return true;
		}
		return false;
	}

	/** Pinned revisions of uses.resources → the target revisions; a pin without one is removed (latest). */
	private function repin(array $doc, array $map, array &$state, string $sid): array
	{
		$reverse = array_flip(array_filter($map['resource'] ?? [], static fn (string $v): bool => $v !== ''));
		foreach ((array) ($doc['uses']['resources'] ?? []) as $rid => $use) {
			if (!is_array($use) || !isset($use['revision'])) {
				continue;
			}
			$source = $reverse[$rid] ?? $rid;
			$target = $map['revision'][$source . '@' . (int) $use['revision']] ?? null;
			if ($target !== null) {
				$doc['uses']['resources'][$rid]['revision'] = (int) $target;
			} else {
				unset($doc['uses']['resources'][$rid]['revision']);
				$state['warnings'][] = Errors::item('trl_lifecycle_import_invalid', "Revision {$use['revision']} of resource {$source} is not in the bundle: the landing uses the latest one.", "/landings/{$sid}/document/uses/resources/{$rid}/revision", (string) $rid, 'pin_dropped');
			}
		}
		return $doc;
	}

	/**
	 * References inside imported landings and resources to imported objects created after them (landings named by
	 * resources and by landings created earlier, resources referring to each other), now that all exist: the full map.
	 */
	private function stepLinks(string $importId, array &$state, array $map, ?string $note): bool
	{
		$ids = array_filter($this->idMap($map), static fn (string $t, string $s): bool => $t !== $s, ARRAY_FILTER_USE_BOTH);
		if ($ids === []) {
			return false;
		}
		$sources = array_fill_keys(array_keys($ids), true);
		foreach ($map['landing'] ?? [] as $tid) {
			if (in_array('landing:' . $tid, $state['linked'] ?? [], true)) {
				continue;
			}
			$state['linked'][] = 'landing:' . $tid;
			$rec = $this->c->get(LandingStoreInterface::class)->get($tid);
			if (BundleData::mentions($rec['document'] ?? [], $sources) !== []) {
				$doc = BundleData::remap($rec['document'], $ids, []);
				Tx::run(fn () => $this->c->get(LandingStoreInterface::class)->saveDocument($tid, $doc, (int) $rec['revision'], 'import', 'Links to other imported objects re-pointed.', false, $note));
				return true;
			}
		}
		foreach ($map['resource'] ?? [] as $tid) {
			if ($tid === '' || in_array('resource:' . $tid, $state['linked'] ?? [], true)) {
				continue;
			}
			$state['linked'][] = 'resource:' . $tid;
			$res = $this->c->get(ResourceStoreInterface::class)->get($tid);
			if ($res['type'] !== 'lang_group' && BundleData::mentions($res['payload'], $sources) !== []) {
				$payload = BundleData::remap($res['payload'], $ids, []);
				Tx::run(fn () => $this->c->get(ResourceStoreInterface::class)->replace($tid, ['payload' => $payload], (int) $res['revision'], false, $note));
				return true;
			}
		}
		return false;
	}

	/** @return array<string, string> source id => target id of resources, landings, templates */
	private function idMap(array $map): array
	{
		return array_filter(($map['resource'] ?? []) + ($map['landing'] ?? []) + ($map['template'] ?? []), static fn (string $v): bool => $v !== '');
	}

	/**
	 * Source ids of the planned landings and resources not created yet (failed ones excepted): references to them
	 * are accepted by the checks on save while the step runs (ImportContext) and re-pointed in "links".
	 *
	 * @return list<string>
	 */
	private function pending(array $plan, array $map, array $state): array
	{
		$ids = [];
		foreach ((array) ($plan['landings'] ?? []) as $l) {
			if (!isset($map['landing'][(string) $l['source_id']])) {
				$ids[] = (string) $l['source_id'];
			}
		}
		foreach ((array) ($plan['resources'] ?? []) as $r) {
			$sid = (string) $r['source_id'];
			if (!isset($map['resource'][$sid]) && !in_array($sid, $state['resource_failed'] ?? [], true)) {
				$ids[] = $sid;
			}
		}
		return $ids;
	}

	/**
	 * JSON Pointers (in the bundle) of string values in the documents of the landings to import, in resources and
	 * their pinned revisions that start with the address of the source site (generator.site), over http or https.
	 *
	 * @param list<string>|null $only source ids of the landings to import (null — all)
	 * @return list<string>
	 */
	private static function sourceSiteUrls(array $bundle, ?array $only): array
	{
		$rest = (string) preg_replace('#^https?://#i', '', rtrim((string) ($bundle['generator']['site'] ?? ''), '/'), 1, $n);
		if ($n !== 1 || $rest === '') {
			return [];
		}
		$prefixes = ['http://' . strtolower($rest), 'https://' . strtolower($rest)];
		$found = [];
		$walk = static function (mixed $v, string $path) use (&$walk, &$found, $prefixes): void {
			if (is_array($v)) {
				foreach ($v as $k => $x) {
					$walk($x, $path . '/' . JsonPointer::escape((string) $k));
				}
				return;
			}
			if (!is_string($v)) {
				return;
			}
			$l = strtolower($v);
			foreach ($prefixes as $p) {
				// the site itself or an address under it, not another host that begins the same ("…site.network")
				if (str_starts_with($l, $p) && (strlen($l) === strlen($p) || in_array($l[strlen($p)], ['/', '?', '#'], true))) {
					$found[] = $path;
					return;
				}
			}
		};
		foreach ((array) ($bundle['landings'] ?? []) as $i => $l) {
			if ($only === null || in_array($l['id'], $only, true)) {
				$walk($l['document'] ?? null, "/landings/{$i}/document");
			}
		}
		foreach (['resources', 'resource_revisions'] as $part) {
			foreach ((array) ($bundle[$part] ?? []) as $i => $r) {
				$walk($r['payload'] ?? null, "/{$part}/{$i}/payload");
			}
		}
		return $found;
	}

	/** Size limit of a font file: style.font_max_bytes of the style module. */
	private function fontMaxBytes(): int
	{
		$d = $this->c->get(Defaults::class);
		return $d->has('style.font_max_bytes') ? (int) $d->get('style.font_max_bytes') : self::DOWNLOAD_MAX_BYTES;
	}

	/** @return array<string, int> */
	private function mediaMap(array $map): array
	{
		return array_map('intval', $map['media'] ?? []);
	}

	/** @param list<string> $paths */
	private function warnDropped(array &$state, array $paths): void
	{
		foreach ($paths as $p) {
			$state['warnings'][] = Errors::item('trl_lifecycle_import_invalid', 'A reference to a media file that was not imported is removed.', $p, null, 'media_ref_dropped');
		}
	}

	/** @return array{action: string, target_id?: int} reuse | upload | download (only with SHA-256) | missing */
	private function mediaPlan(array $m, int $i, bool $sameSite, array &$warnings): array
	{
		$media = $this->c->get(MediaServiceInterface::class);
		$sha = is_string($m['sha256'] ?? null) && preg_match('/^[0-9a-fA-F]{64}$/D', $m['sha256']) === 1 ? strtolower($m['sha256']) : null;
		$id = isset($m['id']) && is_int($m['id']) ? $m['id'] : null;
		if ($sameSite && $sha !== null && $id !== null && $media->attachment($id) !== null) {
			$file = function_exists('get_attached_file') ? get_attached_file($id) : false;
			if (is_string($file) && is_file($file) && hash_file('sha256', $file) === $sha) {
				return ['action' => 'reuse', 'target_id' => $id];
			}
		}
		if ($sha !== null && ($found = $media->findBySha256($sha)) !== null) {
			return ['action' => 'reuse', 'target_id' => $found];
		}
		if (is_string($m['data'] ?? null) && $m['data'] !== '') {
			return ['action' => 'upload'];
		}
		if (is_string($m['url'] ?? null) && preg_match('#^https?://#i', $m['url']) === 1) {
			if ($sha !== null) {
				return ['action' => 'download'];
			}
			$warnings[] = Errors::item('trl_lifecycle_import_invalid', 'The media item has only a URL and no SHA-256 in the bundle: a downloaded file cannot be verified, references to it are removed.', "/media/{$i}", $id !== null ? (string) $id : null, 'media_unverified');
			return ['action' => 'missing'];
		}
		$warnings[] = Errors::item('trl_lifecycle_import_invalid', 'The media item has no file in the bundle and no URL; references to it are removed.', "/media/{$i}", $id !== null ? (string) $id : null, 'media_missing');
		return ['action' => 'missing'];
	}

	/**
	 * File by URL: a file of this site's uploads is read from disk (only the site's own uploads URL), another
	 * — wp_safe_remote_get with a timeout and a size limit; larger than $max bytes — null.
	 */
	private function download(string $url, int $max = self::DOWNLOAD_MAX_BYTES): ?string
	{
		if ($url === '') {
			return null;
		}
		$local = Exporter::localPath($url);
		if ($local !== null) {
			$size = filesize($local);
			return $size !== false && $size <= $max ? (string) file_get_contents($local) : null;
		}
		if (!function_exists('wp_safe_remote_get')) {
			return null;
		}
		$r = wp_safe_remote_get($url, ['timeout' => self::DOWNLOAD_TIMEOUT, 'redirection' => 2, 'limit_response_size' => $max + 1]);
		if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) {
			return null;
		}
		$body = (string) wp_remote_retrieve_body($r);
		return strlen($body) > $max ? null : $body;
	}
}
