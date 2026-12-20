<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Lifecycle\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\CachePurgerInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\DependencyServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\PublishHookInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\RouteServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Core\Http\Emitter;

/** In-memory landings (the Data store contract); a save runs the module checks (Hooks::VALIDATE_DOCUMENT) as the store does. */
final class FakeLandings implements LandingStoreInterface
{
	/** @var array<string, array> */
	public array $rows = [];

	public function add(string $id, array $document, array $fields = []): array
	{
		$this->rows[$id] = $fields + ['id' => $id, 'title' => "L · {$id}", 'external_id' => null, 'project_id' => 'prj_test', 'name' => 'L', 'status' => 'draft', 'revision' => 1, 'published_version_id' => null, 'published_at' => null, 'document' => $document];
		return $this->rows[$id];
	}

	public function get(string $id): array
	{
		return $this->rows[$id] ?? throw TrlException::notFound('Landing', $id);
	}

	public function exists(string $id): bool
	{
		return isset($this->rows[$id]);
	}

	public function findByExternal(string $externalId): ?array
	{
		foreach ($this->rows as $r) {
			if ($r['external_id'] === $externalId) {
				return $r;
			}
		}
		return null;
	}

	public function findByPostId(int $postId): ?array
	{
		return null;
	}

	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array
	{
		$items = array_values(array_filter($this->rows, static function (array $r) use ($filters): bool {
			foreach ($filters as $k => $v) {
				$col = $k === 'ids' ? 'id' : $k;
				if (is_array($v) ? !in_array($r[$col], $v, true) : $r[$col] !== $v) {
					return false;
				}
			}
			return true;
		}));
		return ['items' => array_slice($items, $offset, $limit), 'total' => count($items)];
	}

	/** Like a table: changes made inside a transaction are undone when it rolls back. */
	private function remember(): void
	{
		$rows = $this->rows;
		Tx::afterRollback(function () use ($rows): void {
			$this->rows = $rows;
		});
	}

	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array
	{
		$r = $this->get($id);
		$this->remember();
		if ($r['revision'] !== $expectedRevision) {
			throw new TrlException('trl_revision_conflict');
		}
		self::validate($document, $id, (string) $r['project_id']);
		if ($dryRun) {
			return ['document' => $document] + $r;
		}
		$this->rows[$id]['document'] = $document;
		$this->rows[$id]['revision']++;
		return $this->rows[$id];
	}

	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array
	{
		$r = $this->get($id);
		if ($expectedRevision !== null && $r['revision'] !== $expectedRevision) {
			throw new TrlException('trl_revision_conflict');
		}
		$this->remember();
		$this->rows[$id] = $fields + $this->rows[$id];
		return $this->rows[$id];
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null, string $action = 'create', string $summary = '', string $basePath = '/document'): array
	{
		self::validate((array) ($input['document'] ?? []), null, (string) $input['project_id']);
		$id = Ids::new('lnd');
		$this->remember();
		return $this->add($id, (array) ($input['document'] ?? []), ['project_id' => $input['project_id'], 'name' => $input['name'], 'external_id' => $input['external_id'] ?? null]);
	}

	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		unset($this->rows[$id]);
		return ['id' => $id];
	}

	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	/** Blocking errors of the modules' checks on save, as LandingStore::validateDocument() (null — being created). */
	private static function validate(array $document, ?string $landingId, string $projectId): void
	{
		$errors = apply_filters(Hooks::VALIDATE_DOCUMENT, [], $document, $landingId, $projectId);
		if ($errors !== []) {
			throw TrlException::validation($errors, 'The landing document is invalid.');
		}
	}
}

/** Routes: live addresses kept in memory; check() refuses paths listed in $taken. */
final class FakeRoutes implements RouteServiceInterface
{
	/** @var array<string, string> landing => path */
	public array $live = [];

	/** @var array<string, array> landing => meta given on publish */
	public array $meta = [];

	/** @var list<string> */
	public array $taken = [];

	/** @var list<array> */
	public array $applied = [];

	public function normalize(string $path): string
	{
		return '/' . trim($path, '/') . '/';
	}

	public function check(string $path, ?string $landingId = null, ?string $trailingSlash = null): array
	{
		$p = $this->normalize($path);
		$conflicts = in_array($p, $this->taken, true) ? [['code' => 'trl_route_conflict', 'reason' => 'wp_content', 'message' => 'Taken.']] : [];
		return ['available' => $conflicts === [], 'input' => $path, 'path' => $p, 'display_path' => $p, 'url' => 'http://example.test' . $p, 'trailing_slash' => 'always', 'conflicts' => $conflicts, 'warnings' => [], 'owned_route' => null, 'nginx_cache' => true];
	}

	public function publicUrl(string $landingId): ?string
	{
		return isset($this->live[$landingId]) ? 'http://example.test' . $this->live[$landingId] : null;
	}

	public function routesOf(string $landingId): array
	{
		$live = isset($this->live[$landingId]) ? ['id' => 'rte_' . $landingId, 'type' => 'live', 'url' => $this->publicUrl($landingId), 'meta' => $this->meta[$landingId] ?? null] : null;
		return ['live' => $live, 'working' => null, 'retired' => null, 'previous' => [], 'final_url' => $live['url'] ?? null];
	}

	public function reserve(string $landingId, array $route): ?array
	{
		return null;
	}

	public function activate(string $landingId, array $route, array $meta = []): array
	{
		$old = $this->publicUrl($landingId);
		$this->live[$landingId] = $this->normalize((string) $route['path']);
		$this->meta[$landingId] = $meta;
		$url = $this->publicUrl($landingId);
		return ['route' => ['id' => 'rte_' . $landingId, 'type' => 'live', 'url' => $url], 'previous' => $old !== null && $old !== $url ? ['url' => $old] : null, 'purge_urls' => array_values(array_unique(array_filter([$url, $old])))];
	}

	public function retire(string $landingId, string $behavior, ?array $target = null, int $status = 301): array
	{
		$url = $this->publicUrl($landingId);
		unset($this->live[$landingId], $this->meta[$landingId]);
		return ['route' => ['id' => 'rte_' . $landingId, 'type' => $behavior === '410' ? 'gone' : ($behavior === 'redirect' ? 'redirect' : 'notfound'), 'url' => $url], 'purge_urls' => $url !== null ? [$url] : []];
	}

	public function release(string $landingId): array
	{
		return ['purge_urls' => [], 'changed' => []];
	}

	public function applyPublication(array $changes): array
	{
		$state = [$this->live, $this->meta];
		Tx::afterRollback(function () use ($state): void {
			[$this->live, $this->meta] = $state;
		});
		$this->applied[] = $changes;
		$results = $purge = [];
		foreach ($changes as $ch) {
			$r = $ch['action'] === 'publish' ? $this->activate($ch['landing_id'], $ch['route'], $ch['meta'] ?? []) : $this->retire($ch['landing_id'], $ch['behavior'], $ch['target'] ?? null, $ch['status'] ?? 301);
			$results[] = ['landing_id' => $ch['landing_id']] + $r;
			array_push($purge, ...$r['purge_urls']);
		}
		return ['results' => $results, 'purge_urls' => array_values(array_unique($purge))];
	}

	public function schedulePurge(array $urls): void
	{
	}
}

/** Snapshots: the document + the resources it lists in uses.resources (current revisions of FakeResources). */
final class FakeSnapshots implements SnapshotServiceInterface
{
	/** @var list<array{0: string, 1: array}> */
	public array $written = [];

	public function __construct(private readonly FakeResources $resources)
	{
	}

	public function snapshot(string $landingId, array $document): array
	{
		$res = [];
		$deps = [];
		foreach (array_keys((array) ($document['uses']['resources'] ?? [])) as $rid) {
			$r = $this->resources->get((string) $rid);
			$res[$rid] = ['revision' => $r['revision'], 'type' => $r['type'], 'payload' => $r['payload']];
			$deps[] = ['type' => 'resource', 'id' => $rid, 'revision' => $r['revision'], 'context' => '/uses/resources'];
		}
		return ['snapshot_format' => 1, 'document' => $document, 'resources' => $res, 'resolved_context' => ['defaults' => [], 'project' => ['id' => 'prj_test', 'name' => 'P', 'settings' => []], 'timezone' => 'UTC'], 'fixed' => [], 'deps' => $deps];
	}

	public function restoreDocument(array $snapshot): array
	{
		$doc = $snapshot['document'];
		$pinned = [];
		foreach ((array) ($snapshot['resources'] ?? []) as $rid => $r) {
			$doc['uses']['resources'][$rid] = ['revision' => $r['revision']];
			$pinned[$rid] = $r['revision'];
		}
		return ['document' => $doc, 'pinned' => $pinned, 'missing' => []];
	}

	public function writeVersionDependencies(string $versionId, array $deps): void
	{
		$this->written[] = [$versionId, $deps];
	}

	public function changedSincePublished(string $landingId, ?array $workingDocument = null): array
	{
		return ['published_version_id' => null, 'changes' => []];
	}
}

/** Resources with revisions in memory; a write runs the module checks (Hooks::VALIDATE_RESOURCE) as the store does. */
final class FakeResources implements ResourceStoreInterface
{
	/** @var array<string, array> */
	public array $rows = [];

	public function add(array $r): array
	{
		$id = $r['id'] ?? Ids::new('res');
		$this->rows[$id] = $r + ['id' => $id, 'external_id' => null, 'project_id' => 'prj_test', 'key' => null, 'revision' => 1, 'status' => 'active', 'draft' => null];
		return $this->rows[$id];
	}

	public function get(string $id, ?int $revision = null): array
	{
		return $this->rows[$id] ?? throw TrlException::notFound('Resource', $id);
	}

	public function find(string $projectId, string $type, string $key): ?array
	{
		foreach ($this->rows as $r) {
			if ($r['project_id'] === $projectId && $r['type'] === $type && $r['key'] === $key) {
				return $r;
			}
		}
		return null;
	}

	public function listByProject(string $projectId, ?string $type = null): array
	{
		return array_values(array_filter($this->rows, static fn (array $r): bool => $r['project_id'] === $projectId && ($type === null || $r['type'] === $type)));
	}

	public function search(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = true): array
	{
		return ['items' => array_values($this->rows), 'total' => count($this->rows)];
	}

	public function defineType(string $type, array $payloadSchema, string $module, string $description): void
	{
	}

	public function types(): array
	{
		return [];
	}

	public function byExternal(string $externalId): array
	{
		foreach ($this->rows as $r) {
			if ($r['external_id'] === $externalId) {
				return $r;
			}
		}
		throw TrlException::notFound('Resource', $externalId);
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		self::validate((string) $input['type'], $input['payload'] ?? null, (string) $input['project_id'], null);
		return $this->add($input);
	}

	public function replace(string $id, array $input, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		self::validate((string) $this->rows[$id]['type'], $input['payload'], (string) $this->rows[$id]['project_id'], $id);
		$this->rows[$id]['payload'] = $input['payload'];
		$this->rows[$id]['revision']++;
		return $this->rows[$id];
	}

	public function patch(string $id, array $patch, bool $jsonPatch, ?int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function delete(string $id, ?int $expectedRevision, bool $dryRun = false): array
	{
		unset($this->rows[$id]);
		return ['id' => $id, 'title' => $id, 'deleted' => true, 'warnings' => []];
	}

	public function dependents(string $id): array
	{
		return ['resource_id' => $id, 'revision' => 1, 'working' => [], 'versions' => [], 'resources' => []];
	}

	public function copyToProject(string $fromProject, string $toProject, ?string $note = null): array
	{
		return [];
	}

	/** Blocking errors of the owner modules' checks, as the resource store before writing a payload. */
	private static function validate(string $type, mixed $payload, string $projectId, ?string $id): void
	{
		$errors = apply_filters(Hooks::VALIDATE_RESOURCE, [], $type, $payload, $projectId, $id);
		if ($errors !== []) {
			throw TrlException::validation($errors, "The payload of type {$type} is invalid.");
		}
	}
}

/** Dependents set by the test: "type:id" => landing ids whose current published version uses it. */
final class FakeDependencies implements DependencyServiceInterface
{
	/** @var array<string, list<string>> */
	public array $published = [];

	public bool $fail = false;

	public function dependents(string $toType, string $toId): array
	{
		if ($this->fail) {
			throw new TrlException('trl_internal', 'dependents failed');
		}
		$p = array_map(static fn (string $l): array => ['landing_id' => $l, 'version_id' => 'ver_x', 'current' => true, 'revision' => null], $this->published["{$toType}:{$toId}"] ?? []);
		return ['working' => [], 'published' => $p];
	}

	public function assertDeletable(string $toType, string $toId): array
	{
		return [];
	}

	public function forget(string $fromType, string $fromId): void
	{
	}
}

final class FakeProjects implements ProjectStoreInterface
{
	public function get(string $id): array
	{
		return ['id' => $id, 'external_id' => null, 'name' => 'P', 'status' => 'active', 'data' => ['settings' => []], 'revision' => 1];
	}

	public function exists(string $id): bool
	{
		return str_starts_with($id, 'prj_');
	}

	public function settings(string $projectId): array
	{
		return [];
	}

	/** @var list<array> */
	public array $created = [];

	public function findByExternal(string $externalId): ?array
	{
		return null;
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->created[] = $input;
		return ['id' => Ids::new('prj')] + $input;
	}
}

/** Records purged URLs; answers "purged". */
final class RecordingPurger implements CachePurgerInterface
{
	/** @var list<list<string>> */
	public array $calls = [];

	public function purge(array $urls): array
	{
		$this->calls[] = $urls;
		return array_fill_keys($urls, ['get' => ['status' => 200, 'result' => 'purged'], 'head' => ['status' => 200, 'result' => 'purged']]);
	}

	/** @return list<string> */
	public function all(): array
	{
		return array_merge(...($this->calls ?: [[]]));
	}
}

final class RecordingHook implements PublishHookInterface
{
	/** @var list<array> */
	public array $calls = [];

	public bool $fail = false;

	public function onPublish(array $landing, array $version, string $publicUrl): void
	{
		if ($this->fail) {
			throw new TrlException('trl_internal', 'hook failed');
		}
		$this->calls[] = ['publish', $landing['id'], $version['id'], $publicUrl];
	}

	public function onUnpublish(array $landing, string $behavior, ?string $publicUrl, ?string $target = null): void
	{
		$this->calls[] = ['unpublish', $landing['id'], $behavior, $publicUrl, $target];
	}
}

/** The response a sink "sent". */
final class Sent extends \RuntimeException
{
	/** @param array<string, string> $headers */
	public function __construct(public readonly int $status, public readonly array $headers, public readonly string $body, public readonly bool $headOnly)
	{
		parent::__construct('sent ' . $status);
	}
}

final class ThrowingSink implements Emitter
{
	public function emit(int $status, array $headers, string $body, bool $headOnly): never
	{
		throw new Sent($status, $headers, $headOnly ? '' : $body, $headOnly);
	}
}

/** Media library: attachments by id, SHA-256 index, bindings to projects, imported files. */
final class FakeMedia implements MediaServiceInterface
{
	/** @var array<int, array> */
	public array $items = [];
	/** @var array<string, int> sha256 => attachment */
	public array $bySha = [];
	/** @var list<array{0: int, 1: string}> */
	public array $bound = [];
	/** @var list<array{0: string, 1: string, 2: array}> */
	public array $imported = [];

	public function attachment(int $id): ?array
	{
		return $this->items[$id] ?? null;
	}

	public function imageHtml(array $ref, array $options, RenderContext $ctx): string
	{
		return '';
	}

	public function imageUrl(array|int $ref, array $variant = []): ?array
	{
		return null;
	}

	public function findBySha256(string $sha256): ?int
	{
		return $this->bySha[$sha256] ?? null;
	}

	public function importFile(string $bytes, string $filename, array $fields): int
	{
		$this->imported[] = [$bytes, $filename, $fields];
		$id = 500 + count($this->imported);
		$this->items[$id] = ['id' => $id, 'url' => "http://example.test/wp-content/uploads/{$filename}"];
		return $id;
	}

	public function bindProject(int $id, string $projectId): void
	{
		$this->bound[] = [$id, $projectId];
	}
}
