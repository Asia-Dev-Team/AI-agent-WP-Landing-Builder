<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Template;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Engine\Variables;
use AsiaDevTeam\LandingBuilder\Data\Resolve\Storage\ResourceRowsInterface;

/**
 * Integrity checks of the Resolve sections on save (filter trl_validate_document; blocking errors):
 * settings at a level that does not allow them; static values that do not match the variable type; invalid
 * validity windows (dates, from < to, fallback for the "fallback" rule, the fallback node); landing expiry
 * rules without a replacement; `uses.resources` and linked `library.ref` that do not exist
 * (trl_data_resource_missing, reason not_found) or belong to another project (trl_data_foreign_resource, reason
 * foreign_project — also on creation: the filter gets the project id), a `library.ref` that is not a component,
 * a pinned revision (`uses.resources.<id>.revision`) that does not exist. The Data store reports the same
 * reference problems only where this filter did not (one report per path and kind).
 * Missing variables and cycles are not save errors: they are reported by the Resolver (blocking publication).
 */
final class DocumentValidator
{
	public function __construct(
		private readonly InheritableRegistry $registry,
		private readonly ResourceRowsInterface $resources,
	) {
	}

	/** trl_validate_document ($errors, $document, $landingId, $projectId). @param list<array> $errors */
	public function filter(mixed $errors, mixed $document, mixed $landingId = null, mixed $projectId = null): array
	{
		$errors = is_array($errors) ? $errors : [];
		if (!is_array($document)) {
			return $errors;
		}
		return [...$errors, ...$this->validate($document, is_string($landingId) ? $landingId : null, is_string($projectId) ? $projectId : null)];
	}

	/** @return list<array> error items */
	public function validate(array $doc, ?string $landingId, ?string $projectId = null): array
	{
		$out = [];

		// settings levels
		foreach (is_array($doc['settings'] ?? null) ? $doc['settings'] : [] as $key => $_) {
			$this->level((string) $key, InheritableRegistry::LANDING, '/settings/' . JsonPointer::escape((string) $key), $out);
		}
		$nodes = is_array($doc['tree']['nodes'] ?? null) ? $doc['tree']['nodes'] : [];
		foreach ($nodes as $id => $node) {
			if (!is_array($node)) {
				continue;
			}
			$prefix = '/tree/nodes/' . JsonPointer::escape((string) $id);
			foreach (is_array($node['settings'] ?? null) ? $node['settings'] : [] as $key => $_) {
				$this->level((string) $key, InheritableRegistry::NODE, $prefix . '/settings/' . JsonPointer::escape((string) $key), $out);
			}
			foreach (is_array($node['variables'] ?? null) ? $node['variables'] : [] as $name => $def) {
				$this->variable((string) $name, $def, $prefix . '/variables/' . JsonPointer::escape((string) $name), $out);
			}
			$v = $node['visibility']['validity'] ?? null;
			if (is_array($v) && $v !== []) {
				$this->window($v, $prefix . '/visibility/validity', $out, false);
				if (($v['on_expire'] ?? null) === Validity::FALLBACK) {
					$fb = $v['fallback'] ?? null;
					if (!is_string($fb) || !is_array($nodes[$fb] ?? null)) {
						$out[] = Errors::item('trl_data_fallback_missing', 'Rule "fallback" of a node needs "fallback": the id of an existing node shown instead.', $prefix . '/visibility/validity/fallback', $landingId, 'fallback_node_missing');
					}
				}
			}
			$lib = $node['library'] ?? null;
			if (is_array($lib) && ($lib['mode'] ?? null) === 'linked' && is_string($lib['ref'] ?? null)) {
				$this->resourceRef((string) $lib['ref'], $prefix . '/library/ref', $projectId, 'component', $doc, $out, false);
			}
		}

		// landing variables
		foreach (is_array($doc['variables'] ?? null) ? $doc['variables'] : [] as $name => $def) {
			$this->variable((string) $name, $def, '/variables/' . JsonPointer::escape((string) $name), $out);
		}

		// expiry
		$e = is_array($doc['expiry'] ?? null) ? $doc['expiry'] : [];
		if ($e !== []) {
			$this->window($e, '/expiry', $out, true);
			$rule = $e['on_expire'] ?? null;
			$rep = $e['replacement'] ?? null;
			if ($rule === 'redirect' && (!is_string($rep) || $rep === '')) {
				$out[] = Errors::item('trl_validation_failed', 'Rule "redirect" needs "replacement": a path ("/new-page/") or an absolute URL.', '/expiry/replacement', $landingId, 'required');
			}
			if ($rule === 'publish_version' && (!is_string($rep) || preg_match('/^ver_[0-7][0-9a-hjkmnp-tv-z]{25}$/D', $rep) !== 1)) {
				$out[] = Errors::item('trl_validation_failed', 'Rule "publish_version" needs "replacement": the id of a version of this landing (ver_…).', '/expiry/replacement', $landingId, 'required');
			}
			if ($rule === 'redirect' && is_string($rep) && preg_match('/^(?:\/(?!\/)|https?:\/\/)/i', $rep) !== 1) {
				$out[] = Errors::item('trl_validation_failed', 'replacement must be a path starting with "/" or an http(s) URL.', '/expiry/replacement', $landingId, 'format');
			}
		}

		// uses.resources
		foreach (is_array($doc['uses']['resources'] ?? null) ? $doc['uses']['resources'] : [] as $rid => $_) {
			$this->resourceRef((string) $rid, '/uses/resources/' . JsonPointer::escape((string) $rid), $projectId, null, $doc, $out, true);
		}
		return $out;
	}

	/** @param list<array> $out */
	private function level(string $key, string $level, string $path, array &$out): void
	{
		$p = $this->registry->get($key);
		if ($p !== null && !in_array($level, $p['levels'], true)) {
			$out[] = Errors::item('trl_data_setting_level', "Setting {$key} cannot be overridden at the {$level} level.", $path, null, 'level_not_allowed', $p['levels']);
		}
	}

	/** @param list<array> $out */
	private function variable(string $name, mixed $def, string $path, array &$out): void
	{
		if (!is_array($def) || (count($def) === 1 && ($def['$off'] ?? null) === true)) {
			return;
		}
		$type = $def['type'] ?? null;
		if (!is_string($type) || !in_array($type, Variables::TYPES, true)) {
			return;   // the schema reports it
		}
		foreach (['value' => '/value', 'fallback' => '/validity/fallback'] as $k => $suffix) {
			$v = $k === 'value' ? ($def['value'] ?? null) : ($def['validity']['fallback'] ?? null);
			if ($v === null || Template::containsReference($v)) {
				continue;
			}
			$problem = Variables::typeProblem($type, $v);
			if ($problem !== null) {
				$out[] = Errors::item('trl_data_variable_type', "Variable {$name} ({$type}): {$problem}", $path . $suffix, null, 'type', [$type]);
			}
		}
		$w = $def['validity'] ?? null;
		if (is_array($w) && $w !== []) {
			$this->window($w, $path . '/validity', $out, false);
			if (($w['on_expire'] ?? null) === Validity::FALLBACK && (!array_key_exists('fallback', $w) || $w['fallback'] === null)) {
				$out[] = Errors::item('trl_data_fallback_missing', "Variable {$name}: rule \"fallback\" needs a fallback value.", $path . '/validity/fallback', null, 'required');
			}
		}
	}

	/** @param list<array> $out */
	private function window(array $w, string $path, array &$out, bool $landing): void
	{
		$r = Validity::evaluate($w, new \DateTimeImmutable('now', new \DateTimeZone('UTC')), 'UTC', $landing ? 'keep' : Validity::KEEP);
		foreach ($r['problems'] as $p) {
			$out[] = Errors::item('trl_data_validity_invalid', $p['message'], $path . $p['path'], null, 'invalid_window');
		}
	}

	/** @param list<array> $out */
	private function resourceRef(string $rid, string $path, ?string $projectId, ?string $type, array $doc, array &$out, bool $checkPin): void
	{
		$row = $this->resources->find($rid);
		if ($row === null) {
			$out[] = Errors::item('trl_data_resource_missing', "Resource {$rid} does not exist.", $path, $rid, 'not_found');
			return;
		}
		if ($projectId !== null && $row['project_id'] !== $projectId) {
			$out[] = Errors::item('trl_data_foreign_resource', "Resource {$rid} belongs to project {$row['project_id']}, the landing to project {$projectId}.", $path, $rid, 'foreign_project', [$projectId]);
			return;
		}
		if ($type !== null && $row['type'] !== $type) {
			$out[] = Errors::item('trl_validation_failed', "Resource {$rid} is a \"{$row['type']}\", a \"{$type}\" is needed here.", $path, $rid, 'wrong_type', [$type]);
		}
		$pin = $doc['uses']['resources'][$rid]['revision'] ?? null;
		if ($checkPin && is_int($pin) && $pin !== (int) $row['revision'] && ($pin > (int) $row['revision'] || $this->resources->revision($rid, $pin) === null)) {
			$out[] = Errors::item('trl_not_found', "Resource {$rid} has no revision {$pin}.", '/uses/resources/' . JsonPointer::escape($rid) . '/revision', $rid, 'revision_not_found', [1, (int) $row['revision']]);
		}
	}
}
