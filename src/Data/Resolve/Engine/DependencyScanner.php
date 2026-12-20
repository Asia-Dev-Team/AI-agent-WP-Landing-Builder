<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;

/**
 * Dependencies of a document, taken from the document with linked
 * components expanded and before validity rules hide anything (a hidden part may come back):
 * - resources: `uses.resources` keys and any string that is a resource id ("res_…") — library refs, fonts,
 *   collections, entities, actions…; a resource of type `font` is a dependency of type font;
 *   revision — the one used (pinned or latest; the snapshot copy for a version); `pinned` — fixed by the
 *   working copy (`uses.resources.<id>.revision`);
 * - media: objects with an integer key `attachment` (media references), id = attachment id;
 * - landings: strings that are landing ids ("lnd_…"), except the landing itself.
 * Payloads of the resources read along the way are scanned too (media in shared variables, resources a
 * collection refers to…), so a snapshot holds everything the page needs.
 *
 * Dependency: { type: resource|font|media|landing, id, revision, context (JSON Pointer), pinned?, resource_type? }.
 */
final class DependencyScanner
{
	private const RES_RE = '/^res_[0-7][0-9a-hjkmnp-tv-z]{25}$/D';
	private const LND_RE = '/^lnd_[0-7][0-9a-hjkmnp-tv-z]{25}$/D';

	/** @var list<array> */
	private array $out = [];

	/** @var array<string, true> */
	private array $seen = [];

	/** @var array<string, true> */
	private array $scanned = [];

	/** @var list<array{0:string, 1:array}> */
	private array $queue = [];

	/** @var array<string, true> */
	private array $missing = [];

	/** @return list<array{type:string, id:string, revision:?int, context:string, pinned?:bool}> */
	public function scan(array $doc, Run $run, ?string $selfId): array
	{
		$this->out = $this->seen = $this->scanned = $this->queue = $this->missing = [];
		$uses = $doc['uses']['resources'] ?? [];
		foreach (is_array($uses) ? $uses : [] as $rid => $_) {
			$this->resource((string) $rid, '/uses/resources/' . JsonPointer::escape((string) $rid), $run);
		}
		foreach ($doc as $k => $v) {
			if ($k === 'uses' || $k === '$computed') {
				continue;
			}
			$this->walk($v, '/' . JsonPointer::escape((string) $k), $run, $selfId);
		}
		while ($this->queue !== []) {
			[$rid, $res] = array_shift($this->queue);
			$this->walk($res['payload'], '/(' . $rid . ')/payload', $run, $selfId);
		}
		return $this->out;
	}

	private function walk(mixed $v, string $path, Run $run, ?string $selfId): void
	{
		if (is_string($v)) {
			if (strlen($v) === 30) {
				if (preg_match(self::RES_RE, $v) === 1) {
					$this->resource($v, $path, $run);
				} elseif ($v !== $selfId && preg_match(self::LND_RE, $v) === 1) {
					$this->add(['type' => 'landing', 'id' => $v, 'revision' => null, 'context' => $path]);
				}
			}
			return;
		}
		if (!is_array($v)) {
			return;
		}
		if (isset($v['attachment']) && (is_int($v['attachment']) || (is_string($v['attachment']) && ctype_digit($v['attachment']))) && (int) $v['attachment'] > 0) {
			$this->add(['type' => 'media', 'id' => (string) (int) $v['attachment'], 'revision' => null, 'context' => $path]);
		}
		foreach ($v as $k => $item) {
			if ($k === '$origin') {
				continue;
			}
			$this->walk($item, $path . '/' . JsonPointer::escape((string) $k), $run, $selfId);
		}
	}

	private function resource(string $rid, string $path, Run $run): void
	{
		$pinned = $run->pins[$rid] ?? null;
		$res = $run->input->resource($rid, $pinned);
		if ($res === null) {
			if (!isset($this->missing[$rid])) {
				$this->missing[$rid] = true;
				$run->warning('trl_data_resource_missing', "Resource {$rid}" . ($pinned !== null ? " revision {$pinned}" : '') . ' is not available.', $path, $rid);
			}
			$this->add(['type' => 'resource', 'id' => $rid, 'revision' => $pinned, 'context' => $path, 'pinned' => $pinned !== null, 'missing' => true]);
			return;
		}
		$this->add(['type' => $res['type'] === 'font' ? 'font' : 'resource', 'id' => $rid, 'revision' => $res['revision'], 'context' => $path, 'pinned' => $pinned !== null, 'resource_type' => $res['type']]);
		if (!isset($this->scanned[$rid])) {
			$this->scanned[$rid] = true;
			$this->queue[] = [$rid, $res];
		}
	}

	private function add(array $dep): void
	{
		$k = $dep['type'] . '|' . $dep['id'] . '|' . $dep['context'];
		if (!isset($this->seen[$k])) {
			$this->seen[$k] = true;
			$this->out[] = $dep;
		}
	}
}
