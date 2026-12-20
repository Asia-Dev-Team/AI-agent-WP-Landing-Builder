<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Sources;

use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Data\Resolve\InheritableRegistry;

/**
 * Published version: reads only the snapshot —
 * { document, resources: {id: {revision, type, payload}}, resolved_context: {defaults, project, timezone}, fixed, deps }.
 * A key declared after the publication (absent from resolved_context.defaults) takes its built-in default,
 * never a later PATCH /defaults value.
 */
final class SnapshotSources implements ResolveSources
{
	/** @var array<string, array{revision:int, type:string, payload:mixed}> */
	private array $used = [];

	public function __construct(private readonly array $snapshot, private readonly InheritableRegistry $registry)
	{
	}

	public function mode(): string
	{
		return ResolveContext::VERSION;
	}

	private function defaults(): array
	{
		$d = $this->snapshot['resolved_context']['defaults'] ?? [];
		return is_array($d) ? $d : [];
	}

	public function setting(string $key): mixed
	{
		$d = $this->defaults();
		return array_key_exists($key, $d) ? $d[$key] : $this->registry->builtInValue($key);
	}

	public function constructorTokens(): array
	{
		$v = $this->defaults()['data.tokens'] ?? [];
		return is_array($v) ? $v : [];
	}

	public function constructorVariables(): array
	{
		$v = $this->defaults()['data.variables'] ?? [];
		return is_array($v) ? $v : [];
	}

	public function timezone(): string
	{
		$v = $this->snapshot['resolved_context']['timezone'] ?? ($this->defaults()['data.timezone'] ?? 'UTC');
		return is_string($v) && $v !== '' ? $v : 'UTC';
	}

	public function project(): ?array
	{
		$p = $this->snapshot['resolved_context']['project'] ?? null;
		if (!is_array($p)) {
			return null;
		}
		return ['id' => (string) ($p['id'] ?? ''), 'name' => (string) ($p['name'] ?? ''), 'settings' => is_array($p['settings'] ?? null) ? $p['settings'] : []];
	}

	public function resource(string $id, ?int $pinned): ?array
	{
		$r = $this->snapshot['resources'][$id] ?? null;
		if (!is_array($r)) {
			return null;
		}
		$rev = (int) ($r['revision'] ?? 0);
		$this->used[$id] = ['revision' => $rev, 'type' => (string) ($r['type'] ?? ''), 'payload' => $r['payload'] ?? null];
		return ['id' => $id, 'type' => (string) ($r['type'] ?? ''), 'revision' => $rev, 'latest_revision' => $rev, 'payload' => $r['payload'] ?? null, 'project_id' => null];
	}

	public function fixed(): array
	{
		$f = $this->snapshot['fixed'] ?? [];
		return is_array($f) ? $f : [];
	}

	public function used(): array
	{
		return $this->used;
	}
}
