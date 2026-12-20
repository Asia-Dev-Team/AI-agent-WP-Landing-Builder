<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components\Support;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Хранилище лендингов в памяти для тестов компонентов: как у модуля данных — схема документа, затем
 * фильтр trl_validate_document, проверка ревизии, ревизия + 1. Сохранения — $saves.
 */
final class FakeLandingStore implements LandingStoreInterface
{
	/** @var array<string, array> */
	public array $landings = [];

	/** @var list<array{id:string, action:string, summary:string, dry:bool, note:?string}> */
	public array $saves = [];

	public function __construct(private readonly SchemaRegistry $schemas)
	{
	}

	public function add(string $id, string $project, array $document, int $revision = 1, string $name = 'Landing'): void
	{
		$this->landings[$id] = ['id' => $id, 'project_id' => $project, 'name' => $name, 'revision' => $revision, 'status' => 'draft', 'document' => $document];
	}

	public function get(string $id): array
	{
		if (!isset($this->landings[$id])) {
			throw TrlException::notFound('Landing', $id);
		}
		return $this->landings[$id];
	}

	public function exists(string $id): bool
	{
		return isset($this->landings[$id]);
	}

	public function saveDocument(string $id, array $document, int $expectedRevision, string $action, string $summary, bool $dryRun = false, ?string $note = null): array
	{
		$rec = $this->get($id);
		if ($rec['revision'] !== $expectedRevision) {
			throw new TrlException('trl_revision_conflict', '', [Errors::item('trl_revision_conflict', null, null, $id, 'stale_revision', [$rec['revision']])]);
		}
		$errors = $this->schemas->validate(Document::SCHEMA_NAME, $document);
		if ($errors === []) {
			$errors = apply_filters(Hooks::VALIDATE_DOCUMENT, [], $document, $id, $rec['project_id']);
		}
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
		$this->saves[] = ['id' => $id, 'action' => $action, 'summary' => $summary, 'dry' => $dryRun, 'note' => $note];
		$new = ['revision' => $rec['revision'] + 1, 'document' => $document] + $rec;
		if (!$dryRun) {
			$this->landings[$id] = $new;
		}
		return $new;
	}

	public function findByExternal(string $externalId): ?array
	{
		throw new \LogicException('not used');
	}

	public function findByPostId(int $postId): ?array
	{
		throw new \LogicException('not used');
	}

	public function query(array $filters, int $limit = 100, int $offset = 0, ?array $columns = null): array
	{
		throw new \LogicException('not used');
	}

	public function updateRecord(string $id, array $fields, ?int $expectedRevision, string $action, string $summary): array
	{
		throw new \LogicException('not used');
	}

	public function create(array $input, bool $dryRun = false, ?string $note = null, string $action = 'create', string $summary = '', string $basePath = '/document'): array
	{
		throw new \LogicException('not used');
	}

	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}

	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		throw new \LogicException('not used');
	}
}
