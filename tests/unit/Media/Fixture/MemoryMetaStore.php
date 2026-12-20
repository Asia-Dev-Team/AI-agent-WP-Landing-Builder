<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media\Fixture;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Db\Schema;
use AsiaDevTeam\LandingBuilder\Media\MetaStore;

/** trl_media_meta, trl_media_projects и зависимости — в памяти (SQL самого MetaStore проверяется на настоящей базе). */
final class MemoryMetaStore extends MetaStore
{
    /** @var array<int, array> */
    public array $rows = [];

    /** @var array<int, list<string>> */
    public array $bindings = [];

    /** @var list<string> */
    public array $projectIds = ['prj_a', 'prj_b'];

    /** @var array<string, string> landing => project */
    public array $landingProjects = [];

    /** @var list<array{from_type: string, from_id: string, to_id: int, context: string}> */
    public array $deps = [];

    public function __construct()
    {
        parent::__construct(new Schema('wp_trl_'));
    }

    private function blank(int $id): array
    {
        return ['attachment_id' => $id, 'owned' => false, 'external_id' => null, 'original_name' => '', 'sha256' => '', 'focal' => null, 'derivatives' => [], 'pending' => 0, 'usage_scan' => null, 'revision' => 0, 'created_at' => '2026-12-19 00:00:00', 'updated_at' => '2026-12-19 00:00:00', 'created_by' => 0, 'updated_by' => 0];
    }

    public function get(int $id, bool $forUpdate = false): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function getMany(array $ids): array
    {
        return array_intersect_key($this->rows, array_flip($ids));
    }

    public function ensure(int $id): void
    {
        $this->rows[$id] ??= $this->blank($id);
    }

    public function insertOwned(int $id, array $data): void
    {
        if (($data['external_id'] ?? null) !== null && $this->findByExternal((string) $data['external_id']) !== null) {
            throw TrlException::of('trl_conflict', 'dup', '/external_id', null, 'duplicate');
        }
        $this->rows[$id] = ['owned' => true, 'external_id' => $data['external_id'] ?? null, 'original_name' => $data['original_name'], 'sha256' => $data['sha256'], 'focal' => $data['focal'] ?? null, 'revision' => 1] + $this->blank($id);
    }

    public function update(int $id, array $fields, ?int $expected): array
    {
        $this->ensure($id);
        if ($expected !== null && $this->rows[$id]['revision'] !== $expected) {
            throw new TrlException('trl_revision_conflict', 'stale', [Errors::item('trl_revision_conflict')], null, ['current_revision' => $this->rows[$id]['revision']]);
        }
        foreach ($fields as $k => $v) {
            $this->rows[$id][$k] = $v;
        }
        $this->rows[$id]['revision']++;
        return $this->rows[$id];
    }

    public function updateIndex(int $id, callable $fn): array
    {
        return Tx::run(function () use ($id, $fn): array {
            $this->ensure($id);
            $index = $fn($this->rows[$id]['derivatives']);
            $this->rows[$id]['derivatives'] = $index;
            $this->rows[$id]['pending'] = count(array_filter($index, static fn (array $e): bool => ($e['status'] ?? '') === 'pending'));
            return $index;
        });
    }

    public function saveUsageScan(int $id, array $scan): void
    {
        $this->ensure($id);
        $this->rows[$id]['usage_scan'] = $scan;
    }

    public function delete(int $id): void
    {
        unset($this->rows[$id], $this->bindings[$id]);
    }

    public function findByExternal(string $externalId): ?int
    {
        foreach ($this->rows as $id => $r) {
            if ($r['external_id'] === $externalId) {
                return $id;
            }
        }
        return null;
    }

    public function findBySha(string $sha): array
    {
        return array_keys(array_filter($this->rows, static fn (array $r): bool => $r['owned'] && $r['sha256'] === $sha));
    }

    public function withPending(int $limit): array
    {
        return array_slice(array_values(array_filter($this->rows, static fn (array $r): bool => $r['pending'] > 0)), 0, $limit);
    }

    public function pendingTotal(): int
    {
        return array_sum(array_column($this->rows, 'pending'));
    }

    public function withDerivatives(int $after, int $limit): array
    {
        $ids = array_keys(array_filter($this->rows, static fn (array $r): bool => $r['derivatives'] !== []));
        sort($ids);
        return array_slice(array_values(array_filter($ids, static fn (int $i): bool => $i > $after)), 0, $limit);
    }

    public function projectsMany(array $ids): array
    {
        return array_intersect_key($this->bindings, array_flip($ids));
    }

    public function bind(int $id, string $projectId): bool
    {
        if (in_array($projectId, $this->bindings[$id] ?? [], true)) {
            return false;
        }
        $this->bindings[$id][] = $projectId;
        sort($this->bindings[$id]);
        return true;
    }

    public function unbind(int $id, string $projectId): bool
    {
        $before = $this->bindings[$id] ?? [];
        $this->bindings[$id] = array_values(array_diff($before, [$projectId]));
        return count($before) !== count($this->bindings[$id]);
    }

    public function projectExists(string $projectId): bool
    {
        return in_array($projectId, $this->projectIds, true);
    }

    public function landingProject(string $landingId): ?string
    {
        return $this->landingProjects[$landingId] ?? null;
    }

    public function dependents(array $ids): array
    {
        return array_values(array_filter($this->deps, static fn (array $d): bool => in_array($d['to_id'], $ids, true)));
    }

    public function usedIds(): array
    {
        return array_values(array_unique(array_column($this->deps, 'to_id')));
    }

    public function landings(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['id' => $id, 'name' => 'Landing ' . $id, 'status' => 'draft', 'project_id' => $this->landingProjects[$id] ?? 'prj_a', 'published_version_id' => null];
        }
        return $out;
    }

    public function versions(array $ids): array
    {
        return [];
    }
}
