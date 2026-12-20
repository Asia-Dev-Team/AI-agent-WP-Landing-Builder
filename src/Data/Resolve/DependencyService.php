<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\DependencyRowsInterface;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\LandingReaderInterface;

/**
 * The dependency graph trl_dependencies:
 * - working copies (from_type = landing) — rewritten on every save of a landing (trl_landing_saved);
 *   to_revision = the pinned revision, NULL — follows the latest one;
 * - published snapshots (from_type = version) — written by Lifecycle through writeVersion() when a version
 *   is created; to_revision = the copy held by the snapshot.
 * Checks before deleting: a working copy or a currently published version blocks (trl_dependency_conflict),
 * old versions only warn.
 */
final class DependencyService implements DependencyServiceInterface
{
	public function __construct(private readonly DependencyRowsInterface $rows, private readonly LandingReaderInterface $landings)
	{
	}

	public function dependents(string $toType, string $toId): array
	{
		$rows = $this->rows->to([$toType], $toId);
		$working = [];
		$versions = [];
		foreach ($rows as $r) {
			if ($r['from_type'] === 'landing') {
				$w = $working[$r['from_id']] ?? ['landing_id' => $r['from_id'], 'context' => $r['context'], 'contexts' => [], 'revision' => null];
				if ($r['to_revision'] !== null) {
					$w['revision'] = $r['to_revision'];
				}
				if ($r['context'] !== '' && !in_array($r['context'], $w['contexts'], true)) {
					$w['contexts'][] = $r['context'];
				}
				$working[$r['from_id']] = $w;
			} elseif ($r['from_type'] === 'version') {
				$versions[$r['from_id']] ??= ['version_id' => $r['from_id'], 'revision' => $r['to_revision'], 'contexts' => []];
				if ($r['context'] !== '' && count($versions[$r['from_id']]['contexts']) < 20 && !in_array($r['context'], $versions[$r['from_id']]['contexts'], true)) {
					$versions[$r['from_id']]['contexts'][] = $r['context'];
				}
			}
		}
		$vmeta = $this->landings->versionsMeta(array_keys($versions));
		$lids = array_keys($working);
		foreach ($vmeta as $v) {
			$lids[] = $v['landing_id'];
		}
		$lmeta = $this->landings->landingsMeta($lids);
		$outW = [];
		foreach ($working as $lid => $w) {
			$outW[] = $w + ['name' => $lmeta[$lid]['name'] ?? null, 'status' => $lmeta[$lid]['status'] ?? null];
		}
		$outP = [];
		foreach ($versions as $vid => $v) {
			$lid = $vmeta[$vid]['landing_id'] ?? null;
			$outP[] = [
				'landing_id' => $lid,
				'version_id' => $vid,
				'number' => $vmeta[$vid]['number'] ?? null,
				'current' => $lid !== null && ($lmeta[$lid]['published_version_id'] ?? null) === $vid,
				'revision' => $v['revision'],
				'contexts' => $v['contexts'],
			];
		}
		return ['working' => $outW, 'published' => $outP];
	}

	public function assertDeletable(string $toType, string $toId): array
	{
		$d = $this->dependents($toType, $toId);
		$errors = [];
		$warnings = [];
		foreach ($d['working'] as $w) {
			$errors[] = Errors::item('trl_dependency_conflict', "Used by the working copy of landing {$w['landing_id']}.", $w['context'] !== '' ? $w['context'] : null, $w['landing_id'], 'working_copy');
		}
		foreach ($d['published'] as $p) {
			if ($p['current']) {
				$errors[] = Errors::item('trl_dependency_conflict', "Used by the published version {$p['version_id']} of landing {$p['landing_id']}.", null, $p['version_id'], 'published_version');
			} else {
				$warnings[] = Issues::warning('trl_data_used_by_old_version', "Used by the old version {$p['version_id']} of landing {$p['landing_id']}; its snapshot keeps a copy.", null, $p['version_id']);
			}
		}
		if ($errors !== []) {
			throw new TrlException('trl_dependency_conflict', "{$toType} {$toId} is in use: " . count($errors) . ' dependent object(s).', $errors, null, ['dependents' => $d]);
		}
		return $warnings;
	}

	/**
	 * Rows of a working copy from the Resolver dependencies (pinned revision or NULL = follows the latest).
	 *
	 * @param list<array> $deps ComputedState::$dependencies
	 */
	public function writeWorking(string $landingId, array $deps): void
	{
		$rows = [];
		foreach (self::unique($deps) as $d) {
			$rows[] = [
				'to_type' => $d['type'],
				'to_id' => $d['id'],
				'to_revision' => in_array($d['type'], ['resource', 'font'], true) && !empty($d['pinned']) ? $d['revision'] : null,
				'context' => $d['context'],
			];
		}
		$this->rows->replace('landing', $landingId, $rows);
	}

	/**
	 * Rows of a published snapshot (for Lifecycle, inside its publish transaction): the revisions the snapshot holds.
	 *
	 * @param list<array> $deps snapshot `deps`
	 */
	public function writeVersion(string $versionId, array $deps): void
	{
		$rows = [];
		foreach (self::unique($deps) as $d) {
			$rows[] = ['to_type' => $d['type'], 'to_id' => $d['id'], 'to_revision' => $d['revision'] ?? null, 'context' => $d['context']];
		}
		$this->rows->replace('version', $versionId, $rows);
	}

	/** Remove the rows of a deleted landing (working copy) or version. */
	public function forget(string $fromType, string $fromId): void
	{
		$this->rows->deleteFrom($fromType, $fromId);
	}

	/** @return list<array> rows of one source */
	public function of(string $fromType, string $fromId): array
	{
		return $this->rows->from($fromType, $fromId);
	}

	/**
	 * One row per (type, id, context); contexts beyond 50 per target are dropped (the list is for "where used").
	 *
	 * @param list<array> $deps
	 * @return list<array>
	 */
	private static function unique(array $deps): array
	{
		$seen = [];
		$count = [];
		$out = [];
		foreach ($deps as $d) {
			if (!isset($d['type'], $d['id']) || !empty($d['missing'])) {
				continue;
			}
			$t = $d['type'] . '|' . $d['id'];
			$k = $t . '|' . ($d['context'] ?? '');
			if (isset($seen[$k]) || ($count[$t] ?? 0) >= 50) {
				continue;
			}
			$seen[$k] = true;
			$count[$t] = ($count[$t] ?? 0) + 1;
			$out[] = ['type' => (string) $d['type'], 'id' => (string) $d['id'], 'revision' => isset($d['revision']) ? (int) $d['revision'] : null, 'context' => (string) ($d['context'] ?? ''), 'pinned' => !empty($d['pinned'])];
		}
		return $out;
	}
}
