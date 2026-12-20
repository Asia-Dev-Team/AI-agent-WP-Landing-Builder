<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\Contracts\TemplateStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Ids;
use AsiaDevTeam\LandingBuilder\Core\JsonDiff;
use AsiaDevTeam\LandingBuilder\Core\JsonPatch;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Core\Tx;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Templates: create (from a landing with the parts the agent chooses, or from a partial
 * document), store, copy, change, export, import; landings from a template with selective transfer.
 *
 * Record: id, title, external_id, project_id (null — shared), name, parts, source, revision, dates,
 * authors, payload {document} — a partial landing document with the data of the parts only
 * (see TemplateParts).
 */
final class TemplateStore implements TemplateStoreInterface
{
	public function __construct(private readonly Container $c)
	{
	}

	public function repository(): TemplateRepository
	{
		return $this->c->get(TemplateRepository::class);
	}

	// ---------------------------------------------------------------- reading

	public function get(string $id): array
	{
		return $this->present($this->repository()->get($id));
	}

	public function findByExternal(string $externalId): ?array
	{
		$row = $this->repository()->findByExternal($externalId);
		return $row === null ? null : $this->present($row);
	}

	/** @return array{items: list<array>, total: int} */
	public function list(array $filters, ?string $search, ?string $orderBy, ?string $order, int $limit, int $offset, bool $withPayload = false): array
	{
		$res = $this->repository()->list($filters, $search, $orderBy, $order, $limit, $offset, $withPayload ? null : TemplateRepository::LIST_COLUMNS);
		return ['items' => array_map(fn (array $row): array => $this->present($row, $withPayload), $res['items']), 'total' => $res['total']];
	}

	public function present(array $row, bool $withPayload = true): array
	{
		$out = [
			'id' => (string) $row['id'],
			'title' => Present::title((string) ($row['name'] ?? ''), (string) $row['id']),
			'external_id' => Present::nullableString($row['external_id'] ?? null),
			'project_id' => Present::nullableString($row['project_id'] ?? null),
			'name' => (string) ($row['name'] ?? ''),
			'parts' => is_array($row['parts'] ?? null) ? array_values($row['parts']) : [],
			'revision' => (int) ($row['revision'] ?? 1),
			'created_at' => Present::date($row['created_at'] ?? null),
			'updated_at' => Present::date($row['updated_at'] ?? null),
			'created_by' => (int) ($row['created_by'] ?? 0),
			'updated_by' => (int) ($row['updated_by'] ?? 0),
		];
		if ($withPayload) {
			$payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
			$out['source'] = is_array($payload['source'] ?? null) && $payload['source'] !== [] ? $payload['source'] : null;
			$out['payload'] = ['document' => is_array($payload['document'] ?? null) ? $payload['document'] : ['format_version' => TRL_FORMAT_VERSION]];
		}
		return $out;
	}

	// ---------------------------------------------------------------- creating

	/**
	 * New template: from_landing (+ parts, project_id) or payload.document (+ parts, project_id).
	 * Response: the template + "dropped" (data that was not kept, other than parts that were not chosen).
	 */
	public function create(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('template-create', $input);
		$note ??= self::noteOf($input);
		$hasLanding = isset($input['from_landing']);
		if ($hasLanding === array_key_exists('payload', $input)) {
			throw TrlException::of('trl_validation_failed', 'Give either from_landing (a landing to take the parts from) or payload.document.', '', null, 'source_required', ['from_landing', 'payload']);
		}
		$parts = $input['parts'] ?? $this->defaultParts();
		if (!$hasLanding) {
			return $this->createFromPayload(['parts' => $parts] + $input, 'create', null, $dryRun, $note, '/payload/document');
		}

		$landingId = (string) $input['from_landing'];
		$row = $this->landings()->repository()->find($landingId);
		if ($row === null) {
			throw TrlException::of('trl_validation_failed', "Landing {$landingId} does not exist.", '/from_landing', $landingId, 'not_found');
		}
		$landing = $this->landings()->present($row);
		$projectId = array_key_exists('project_id', $input) ? $input['project_id'] : $landing['project_id'];
		if ($projectId !== null && $projectId !== $landing['project_id']) {
			throw TrlException::of('trl_validation_failed', 'A template made from a landing belongs to the landing project or is shared (null).', '/project_id', (string) $projectId, 'project_mismatch', [$landing['project_id'], null]);
		}
		$dropped = [];
		$document = $this->keepRequiredMedia(TemplateParts::extract($landing['document'], $parts, $dropped), $landing['document'], $parts, $projectId, $dropped);
		$source = ['landing_id' => $landingId, 'project_id' => $landing['project_id'], 'landing_revision' => $landing['revision']];
		$name = trim((string) $input['name']);
		return $this->insert([
			'external_id' => $input['external_id'] ?? null,
			'project_id' => $projectId,
			'name' => $name,
			'parts' => array_values($parts),
			'payload' => ['document' => $document, 'source' => $source],
		], 'create', "Created template «{$name}» from landing {$landingId} (parts: " . implode(', ', $parts) . ').', $dropped, $dryRun, $note);
	}

	/** Import an exported template (new ID; checked like a new template). */
	public function import(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('template-import', $input);
		$note ??= self::noteOf($input);
		if ($input['template_format'] !== DataSchemas::TEMPLATE_FORMAT) {
			throw TrlException::of('trl_data_template_format', 'Unsupported template_format ' . json_encode($input['template_format']) . '.', '/template_format', null, 'unsupported_format', [DataSchemas::TEMPLATE_FORMAT]);
		}
		$t = $input['template'];
		$errors = $this->schemas()->check($t, $this->schemas()->get('template-export')['properties']['template']);
		if ($errors !== []) {
			throw TrlException::validation(array_map(static fn (array $e): array => Errors::item('trl_validation_failed', $e['message'], '/template' . $e['path'], null, $e['keyword'], $e['allowed']), $errors));
		}
		$create = [
			'name' => $input['name'] ?? $t['name'],
			'parts' => $t['parts'],
			'payload' => ['document' => $t['payload']['document'] ?? []],
			'project_id' => array_key_exists('project_id', $input) ? $input['project_id'] : null,
			'external_id' => array_key_exists('external_id', $input) ? $input['external_id'] : ($t['external_id'] ?? null),
		];
		$source = ['imported_from' => isset($t['id']) && is_string($t['id']) ? $t['id'] : null, 'exported_at' => $input['exported_at'] ?? null, 'original_source' => $t['source'] ?? null];
		return $this->createFromPayload($create, 'import', $source, $dryRun, $note, '/template/payload/document');
	}

	/** Portable JSON of a template. */
	public function export(string $id): array
	{
		$t = $this->get($id);
		return [
			'template_format' => DataSchemas::TEMPLATE_FORMAT,
			'format_version' => TRL_FORMAT_VERSION,
			'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'generator' => ['name' => 'ai-agent-wp-landing-builder', 'version' => TRL_VERSION, 'site' => home_url('/')],
			'template' => [
				'id' => $t['id'],
				'name' => $t['name'],
				'external_id' => $t['external_id'],
				'project_id' => $t['project_id'],
				'parts' => $t['parts'],
				'payload' => $t['payload'],
				'source' => $t['source'],
			],
		];
	}

	// ---------------------------------------------------------------- changing

	/** PUT: replace name, parts and payload; project_id and external_id only when given. */
	public function replace(string $id, array $input, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('template-put', $input);
		$note ??= self::noteOf($input);
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$next = $this->editable($current);
		foreach (['name', 'parts', 'payload', 'project_id', 'external_id'] as $key) {
			if (array_key_exists($key, $input)) {
				$next[$key] = $input[$key];
			}
		}
		return $this->write($current, $next, $expectedRevision, $dryRun, $note);
	}

	/** PATCH: JSON Merge Patch or JSON Patch over {name, external_id, project_id, parts, payload}. */
	public function patch(string $id, array $patch, bool $jsonPatch, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$rep = $this->editable($current);
		$next = $jsonPatch ? JsonPatch::apply($rep, $patch) : JsonPatch::merge($rep, $patch);
		$this->assertValid('template-put', $next);
		$next += ['external_id' => null, 'project_id' => null];
		return $this->write($current, $next, $expectedRevision, $dryRun, $note);
	}

	public function delete(string $id, int $expectedRevision, bool $dryRun = false, ?string $note = null): array
	{
		$current = $this->repository()->get($id);
		$this->assertRevision($id, (int) $current['revision'], $expectedRevision);
		$result = ['id' => $id, 'title' => Present::title((string) $current['name'], $id), 'deleted' => !$dryRun];
		if ($dryRun) {
			return $result + ['dry_run' => true];
		}
		Tx::run(function () use ($id, $expectedRevision, $current, $note): void {
			if (!$this->repository()->delete($id, $expectedRevision)) {
				throw TrlException::notFound('Template', $id);
			}
			Audit::record('delete', 'template', $id, $expectedRevision, null, "Deleted template «{$current['name']}».", null, $note);
		});
		return $result;
	}

	public function duplicate(string $id, array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('template-duplicate', $input);
		$note ??= self::noteOf($input);
		$source = $this->repository()->get($id);
		$projectId = array_key_exists('project_id', $input) ? $input['project_id'] : Present::nullableString($source['project_id']);
		if ($projectId !== null) {
			$this->assertProject((string) $projectId, '/project_id');
		}
		$name = isset($input['name']) ? trim((string) $input['name']) : mb_substr((string) $source['name'] . (string) $this->c->get(Defaults::class)->get('data.copy_suffix'), 0, 255);
		$payload = is_array($source['payload'] ?? null) ? $source['payload'] : [];
		$result = $this->insert([
			'external_id' => $input['external_id'] ?? null,
			'project_id' => $projectId,
			'name' => $name,
			'parts' => is_array($source['parts']) ? array_values($source['parts']) : [],
			'payload' => ['document' => is_array($payload['document'] ?? null) ? $payload['document'] : [], 'source' => $payload['source'] ?? null],
		], 'duplicate', "Copy of template {$id} «{$source['name']}».", [], $dryRun, $note);
		return $result + ['source_id' => $id];
	}

	/**
	 * Copies of every template of a project for another project (POST /projects/{id}/duplicate with
	 * include=templates). Inside the caller's transaction.
	 *
	 * @param array<string, string> $resourceMap old resource id => new id (references are re-pointed)
	 * @return array<string, string> old template id => new id
	 */
	public function copyProjectTemplates(string $fromProject, string $toProject, array $resourceMap, ?string $note = null): array
	{
		$map = [];
		$offset = 0;
		do {
			$page = $this->repository()->list(['project_id' => $fromProject], null, 'created_at', 'asc', 100, $offset);
			foreach ($page['items'] as $row) {
				$payload = IdRemap::apply(is_array($row['payload'] ?? null) ? $row['payload'] : [], $resourceMap);
				$newId = (string) $this->repository()->insert([
					'external_id' => null,
					'project_id' => $toProject,
					'name' => (string) $row['name'],
					'parts' => is_array($row['parts']) ? array_values($row['parts']) : [],
					'payload' => $this->forStorage(['document' => is_array($payload['document'] ?? null) ? $payload['document'] : [], 'source' => $payload['source'] ?? null]),
				]);
				Audit::record('duplicate', 'template', $newId, null, 1, "Copy of template {$row['id']} for project {$toProject}.", null, $note);
				$map[(string) $row['id']] = $newId;
			}
			$offset += 100;
		} while ($offset < $page['total']);
		return $map;
	}

	// ---------------------------------------------------------------- landing from a template

	/**
	 * POST /landings/from-template: a new draft landing from a template with selective transfer.
	 * Response: the landing + template_id, template_revision, parts, dropped.
	 */
	public function createLanding(array $input, bool $dryRun = false, ?string $note = null): array
	{
		$this->assertValid('landing-from-template', $input);
		$note ??= self::noteOf($input);
		$templateId = (string) $input['template_id'];
		$row = $this->repository()->find($templateId);
		if ($row === null) {
			throw TrlException::of('trl_validation_failed', "Template {$templateId} does not exist.", '/template_id', $templateId, 'not_found');
		}
		$template = $this->present($row);
		$parts = isset($input['parts']) ? array_values($input['parts']) : $template['parts'];
		$errors = [];
		foreach ($parts as $i => $part) {
			if (!in_array($part, $template['parts'], true)) {
				$errors[] = Errors::item('trl_data_part_not_in_template', "Template {$templateId} has no part \"{$part}\".", "/parts/{$i}", $templateId, 'not_in_template', $template['parts']);
			}
		}
		if ($errors !== []) {
			throw new TrlException('trl_data_part_not_in_template', '', $errors);
		}
		$projectId = (string) $input['project_id'];
		$this->assertProject($projectId, '/project_id');

		$dropped = [];
		$landings = $this->landings();
		$document = $this->keepRequiredMedia(TemplateParts::extract($template['payload']['document'], $parts, $dropped), $template['payload']['document'], $parts, $projectId, $dropped);
		$docs = $this->c->get(Document::class);
		$document = TemplateParts::apply($landings->newDocument([]), $document, static fn (string $s): bool => $docs->hasSection($s), $dropped);
		$document = $landings->dropNeverCopied($document, $dropped);
		$document = self::stripPins($document, $dropped);
		$document = (new ProjectIsolation($this->c))->clean($document, $projectId, $dropped);
		$sourceProject = $template['source']['project_id'] ?? $template['project_id'];
		if ($sourceProject !== $projectId) {
			$document = LandingStore::dropConnections($document, $dropped);
		}
		if (isset($input['overrides']) && is_array($input['overrides'])) {
			$document = JsonPatch::merge($document, $input['overrides']);
		}
		$created = $landings->create(
			['project_id' => $projectId, 'name' => (string) $input['name'], 'external_id' => $input['external_id'] ?? null, 'document' => $document],
			$dryRun,
			$note,
			'create_from_template',
			"Created from template {$templateId} «{$template['name']}» (parts: " . implode(', ', $parts) . ').',
			'',
		);
		return $created + ['template_id' => $templateId, 'template_revision' => $template['revision'], 'parts' => $parts, 'dropped' => $dropped];
	}

	private static function noteOf(array $input): ?string
	{
		return isset($input['note']) && is_string($input['note']) ? $input['note'] : null;
	}

	/** Pinned resource revisions belong to the landing they were set on: a new landing uses the latest ones. */
	public static function stripPins(array $document, array &$dropped): array
	{
		$uses = is_array($document['uses'] ?? null) ? ($document['uses']['resources'] ?? null) : null;
		if (!is_array($uses)) {
			return $document;
		}
		foreach ($uses as $id => $use) {
			if (is_array($use) && array_key_exists('revision', $use)) {
				unset($document['uses']['resources'][$id]['revision']);
				$dropped[] = ['path' => '/uses/resources/' . JsonPointer::escape((string) $id) . '/revision', 'reason' => 'pin_removed', 'entity_id' => (string) $id];
			}
		}
		return $document;
	}

	// ---------------------------------------------------------------- internals

	/**
	 * @param array{name: string, parts: list<string>, payload: array, project_id?: ?string, external_id?: ?string} $input
	 */
	private function createFromPayload(array $input, string $action, ?array $source, bool $dryRun, ?string $note, string $basePath): array
	{
		$projectId = isset($input['project_id']) ? (string) $input['project_id'] : null;
		if ($projectId !== null) {
			$this->assertProject($projectId, '/project_id');
		}
		$parts = array_values($input['parts']);
		$dropped = [];
		$document = $this->preparePayload(is_array($input['payload']) ? $input['payload'] : [], $parts, $projectId, $dropped, $basePath);
		$name = trim((string) $input['name']);
		return $this->insert([
			'external_id' => $input['external_id'] ?? null,
			'project_id' => $projectId,
			'name' => $name,
			'parts' => $parts,
			'payload' => ['document' => $document, 'source' => $source],
		], $action, ($action === 'import' ? 'Imported' : 'Created') . " template «{$name}» (parts: " . implode(', ', $parts) . ').', $dropped, $dryRun, $note);
	}

	/**
	 * Keep only the data of the parts, report everything else, check the result as a landing document
	 * (template data over the defaults of a new landing).
	 */
	private function preparePayload(array $payload, array $parts, ?string $projectId, array &$dropped, string $basePath): array
	{
		$document = is_array($payload['document'] ?? null) ? $payload['document'] : [];
		$format = $document['format_version'] ?? TRL_FORMAT_VERSION;
		if ($format !== TRL_FORMAT_VERSION) {
			throw TrlException::of('trl_validation_failed', 'Unsupported document format_version.', $basePath . '/format_version', null, 'format_version', [TRL_FORMAT_VERSION]);
		}
		$sections = TemplateParts::sections();
		foreach (array_keys($document) as $name) {
			if ($name === 'format_version' || in_array($name, TemplateParts::ALWAYS, true)) {
				continue;
			}
			$part = $sections[$name] ?? null;
			if ($part === null) {
				$dropped[] = ['path' => JsonPointer::append('', (string) $name), 'reason' => 'not_in_template'];
			} elseif (!in_array($part, $parts, true)) {
				$dropped[] = ['path' => JsonPointer::append('', (string) $name), 'reason' => 'part_excluded', 'part' => $part];
			}
		}
		$kept = $this->keepRequiredMedia(TemplateParts::extract($document, $parts, $dropped), $document, $parts, $projectId, $dropped);
		$this->landings()->validateDocument($this->asLanding($kept), null, $projectId, $basePath);
		return $kept;
	}

	/** Template data over the defaults of a new landing. */
	private function asLanding(array $kept): array
	{
		$docs = $this->c->get(Document::class);
		$ignored = [];
		return TemplateParts::apply($this->landings()->newDocument([]), $kept, static fn (string $s): bool => $docs->hasSection($s), $ignored);
	}

	/**
	 * Without the part "media": media references removed by extract that the data is invalid
	 * without are put back from the source, so the template stays valid and a landing can be made from it.
	 * The oracle is the landing validation itself (the one a landing from the template passes): a reference
	 * is needed when a problem is reported at its path (e.g. required content.media of an image) or at the
	 * object or list that held it (e.g. minProperties of an icon's content, minItems of a list). Checked again
	 * after each restore (module checks run only once the schema passes). The landing's checks (media
	 * project isolation) apply to the restored references as to any reference.
	 *
	 * @param list<array<string, mixed>> $dropped
	 */
	private function keepRequiredMedia(array $kept, array $source, array $parts, ?string $projectId, array &$dropped): array
	{
		if (in_array('media', $parts, true)) {
			return $kept;
		}
		for ($round = 0; $round < 10; $round++) {
			$stripped = [];
			foreach ($dropped as $d) {
				if (($d['reason'] ?? null) === 'part_excluded' && ($d['part'] ?? null) === 'media' && is_string($d['path'] ?? null)) {
					$stripped[] = $d['path'];
				}
			}
			if ($stripped === []) {
				return $kept;
			}
			try {
				$this->landings()->validateDocument($this->asLanding($kept), null, $projectId);
				return $kept;
			} catch (TrlException $e) {
				$at = [];
				foreach ($e->errors as $err) {
					if (is_string($err['path'] ?? null)) {
						$at[$err['path']] = true;
					}
				}
				$needed = array_values(array_filter($stripped, static fn (string $p): bool => isset($at[$p]) || isset($at[substr($p, 0, (int) strrpos($p, '/'))])));
				if ($needed === []) {
					return $kept;
				}
				$before = count($dropped);
				$kept = TemplateParts::restoreMedia($kept, $source, $needed, $dropped);
				if (count($dropped) === $before) {
					return $kept;
				}
			}
		}
		return $kept;
	}

	/** Insert a template (or return the would-be one for a dry run). */
	private function insert(array $row, string $action, string $summary, array $dropped, bool $dryRun, ?string $note): array
	{
		$this->assertExternalFree($row['external_id'] ?? null, null);
		if ($dryRun) {
			$now = gmdate('Y-m-d H:i:s');
			return $this->present($row + ['id' => Ids::new('tpl'), 'revision' => 1, 'created_at' => $now, 'updated_at' => $now, 'created_by' => get_current_user_id(), 'updated_by' => get_current_user_id()]) + ['dropped' => $dropped, 'dry_run' => true];
		}
		$id = Tx::run(function () use ($row, $action, $summary, $note): string {
			$id = (string) $this->repository()->insert(['payload' => $this->forStorage($row['payload'])] + $row);
			Audit::record($action, 'template', $id, null, 1, $summary, null, $note);
			return $id;
		});
		return $this->get($id) + ['dropped' => $dropped];
	}

	/** @param array{name: mixed, parts: mixed, payload: mixed, project_id: mixed, external_id: mixed} $next */
	private function write(array $current, array $next, int $expectedRevision, bool $dryRun, ?string $note): array
	{
		$id = (string) $current['id'];
		$projectId = isset($next['project_id']) ? (string) $next['project_id'] : null;
		if ($projectId !== null && $projectId !== Present::nullableString($current['project_id'])) {
			$this->assertProject($projectId, '/project_id');
		}
		$parts = array_values((array) $next['parts']);
		$dropped = [];
		$document = $this->preparePayload(is_array($next['payload']) ? $next['payload'] : [], $parts, $projectId, $dropped, '/payload/document');
		$externalId = isset($next['external_id']) ? (string) $next['external_id'] : null;
		$old = $this->editable($current);
		$new = ['name' => trim((string) $next['name']), 'external_id' => $externalId, 'project_id' => $projectId, 'parts' => $parts, 'payload' => ['document' => $document]];
		$diff = JsonDiff::diff($old, $new);
		if ($diff === []) {
			return $this->present($current) + ['unchanged' => true, 'dropped' => $dropped] + ($dryRun ? ['dry_run' => true] : []);
		}
		if ($externalId !== $old['external_id']) {
			$this->assertExternalFree($externalId, $id);
		}
		$source = is_array($current['payload'] ?? null) ? ($current['payload']['source'] ?? null) : null;
		$fields = ['name' => $new['name'], 'external_id' => $externalId, 'project_id' => $projectId, 'parts' => $parts, 'payload' => ['document' => $document, 'source' => $source]];
		if ($dryRun) {
			return $this->present(array_merge($current, $fields, ['revision' => $expectedRevision + 1, 'updated_at' => gmdate('Y-m-d H:i:s')])) + ['dropped' => $dropped, 'dry_run' => true];
		}
		Tx::run(function () use ($id, $fields, $expectedRevision, $diff, $note): void {
			$row = $this->repository()->update($id, ['payload' => $this->forStorage($fields['payload'])] + $fields, $expectedRevision);
			Audit::record('update', 'template', $id, $expectedRevision, (int) $row['revision'], "Updated template «{$fields['name']}».", $diff, $note);
		});
		return $this->get($id) + ['dropped' => $dropped];
	}

	/** @return array{name: string, external_id: ?string, project_id: ?string, parts: list<string>, payload: array{document: array}} */
	private function editable(array $row): array
	{
		$t = $this->present($row);
		return ['name' => $t['name'], 'external_id' => $t['external_id'], 'project_id' => $t['project_id'], 'parts' => $t['parts'], 'payload' => $t['payload']];
	}

	private function forStorage(array $payload): array
	{
		$document = is_array($payload['document'] ?? null) ? $payload['document'] : [];
		return ['document' => $this->schemas()->normalize(Document::SCHEMA_NAME, $document), 'source' => $payload['source'] ?? null];
	}

	/** @return list<string> */
	private function defaultParts(): array
	{
		$parts = $this->c->get(Defaults::class)->get('data.template_default_parts');
		return is_array($parts) ? array_values($parts) : TemplateParts::PARTS;
	}

	private function assertProject(string $projectId, string $path): void
	{
		if ($this->c->get(ProjectRepository::class)->find($projectId) === null) {
			throw TrlException::of('trl_validation_failed', "Project {$projectId} does not exist.", $path, $projectId, 'not_found');
		}
	}

	private function assertExternalFree(mixed $externalId, ?string $selfId): void
	{
		if (!is_string($externalId)) {
			return;
		}
		$found = $this->repository()->findByExternal($externalId);
		if ($found !== null && (string) $found['id'] !== $selfId) {
			throw TrlException::of('trl_conflict', "external_id \"{$externalId}\" is already used by template {$found['id']}.", '/external_id', (string) $found['id'], 'duplicate');
		}
	}

	private function assertRevision(string $id, int $current, int $expected): void
	{
		if ($current === $expected) {
			return;
		}
		$message = sprintf('Template %s was changed by another request: expected revision %d, current %d.', $id, $expected, $current);
		throw new TrlException('trl_revision_conflict', $message, [
			Errors::item('trl_revision_conflict', $message, '/revision', $id, 'stale_revision', [$current]),
		], null, ['current_revision' => $current, 'expected_revision' => $expected]);
	}

	private function assertValid(string $schema, array $input): void
	{
		$errors = $this->schemas()->validate($schema, $input);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
	}

	private function landings(): LandingStore
	{
		return $this->c->get(LandingStore::class);
	}

	private function schemas(): SchemaRegistry
	{
		return $this->c->get(SchemaRegistry::class);
	}
}
