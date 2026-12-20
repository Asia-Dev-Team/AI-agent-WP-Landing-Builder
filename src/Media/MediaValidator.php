<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Checks of media references (existence of dependencies, presence and availability of media;
 * text alternatives; the main image).
 *
 * On save (filter Hooks::VALIDATE_DOCUMENT, with the landing's project id) — blocking integrity errors: the attachment exists; an
 * attachment bound to projects belongs to the landing's project (isolation, media.project_isolation).
 * On /validate and publishing (ValidatorContributorInterface) — the file is on disk or its URL answers
 * (error if neither), alt of page images (warning), the main image (warning for several priority
 * images, info when none is marked). Existence of images in the tree is reported by the render itself.
 */
final class MediaValidator implements ValidatorContributorInterface
{
	/**
	 * @param \Closure(): array $settings
	 * @param \Closure(): ?LandingStoreInterface $landings
	 */
	public function __construct(
		private readonly MediaService $service,
		private readonly MetaStore $store,
		private readonly Checker $checker,
		private readonly \Closure $settings,
		private readonly \Closure $landings,
	) {
	}

	/**
	 * Filter trl_validate_document.
	 *
	 * @param list<array> $errors
	 * @return list<array>
	 */
	public function onSave(mixed $errors, mixed $document, mixed $landingId = null, mixed $projectId = null): array
	{
		$errors = is_array($errors) ? $errors : [];
		if (!is_array($document)) {
			return $errors;
		}
		$refs = MediaRef::collect($document);
		if ($refs === []) {
			return $errors;
		}
		$ids = [];
		foreach ($refs as $r) {
			array_push($ids, ...MediaRef::attachments($r['ref']));
		}
		$this->service->prime($ids);
		$project = null;
		if (($this->settings)()['project_isolation'] ?? true) {
			// the project comes with the filter (also on creation, when there is no landing id yet)
			$project = is_string($projectId) && $projectId !== '' ? $projectId : (is_string($landingId) && $landingId !== '' ? $this->landingProject($landingId) : null);
		}
		$bound = $project !== null ? $this->store->projectsMany($ids) : [];
		foreach ($refs as $r) {
			foreach (self::refAttachments($r['ref'], $r['path']) as [$id, $path]) {
				if ($this->service->att($id) === null) {
					$errors[] = Errors::item('trl_media_not_found', "Attachment {$id} does not exist in the media library.", $path, (string) $id, 'attachment_missing');
					continue;
				}
				$projects = $bound[$id] ?? [];
				if ($project !== null && $projects !== [] && !in_array($project, $projects, true)) {
					$errors[] = Errors::item('trl_media_foreign_project', "Attachment {$id} is bound to other projects; bind it to {$project} (POST /media/{$id}/projects) or use another file.", $path, (string) $id, 'foreign_project', $projects);
				}
			}
		}
		return $errors;
	}

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		$s = ($this->settings)();
		$issues = [];
		$refs = MediaRef::collect($state->doc);
		if ($refs === []) {
			return [];
		}
		$ids = [];
		foreach ($refs as $r) {
			array_push($ids, ...MediaRef::attachments($r['ref']));
		}
		$this->service->prime($ids);

		$checked = [];
		$http = 0;
		$priority = 0;
		$treeImages = 0;
		foreach ($refs as $r) {
			$inTree = str_starts_with($r['path'], '/tree/');
			foreach (self::refAttachments($r['ref'], $r['path']) as [$id, $path]) {
				$att = $this->service->att($id);
				if ($att === null) {
					if (!$inTree) {
						$issues[] = Issues::error('trl_media_missing', "Attachment {$id} does not exist in the media library.", $path, (string) $id);
					}
					continue;
				}
				if (isset($checked[$id])) {
					continue;
				}
				$checked[$id] = true;
				$useHttp = !empty($s['validate_http']) && $http < (int) $s['validate_http_max'];
				$http += $useHttp ? 1 : 0;
				$c = $this->checker->check($att, $this->service->row($id), $useHttp);
				if (!$c['file']['exists'] && $c['url']['ok'] !== true) {
					$issues[] = Issues::error('trl_media_unavailable', "The file of attachment {$id} is missing" . ($c['url']['checked'] ? " and its URL answers {$c['url']['status']}" : '') . '.', $path, (string) $id);
				} elseif (!$c['file']['exists']) {
					$issues[] = Issues::warning('trl_media_not_local', "The file of attachment {$id} is not on this server's disk (its URL answers): derivatives cannot be made, the original is used.", $path, (string) $id);
				} elseif ($c['url']['checked'] && $c['url']['ok'] === false) {
					$issues[] = Issues::warning('trl_media_url_unavailable', "The URL of attachment {$id} answers {$c['url']['status']}" . ($c['url']['error'] ? ' (' . $c['url']['error'] . ')' : '') . '.', $path, (string) $id);
				}
			}
			if (!$inTree) {
				continue;
			}
			$att = $this->service->att($r['ref']['attachment']);
			if ($att === null || !in_array(FileSniffer::group(FileSniffer::kindOfMime((string) $att['mime'])), ['raster', 'svg', 'icon'], true)) {
				continue;
			}
			$treeImages++;
			if (!empty($r['ref']['priority'])) {
				$priority++;
			}
			$alt = array_key_exists('alt', $r['ref']) && is_string($r['ref']['alt']) ? $r['ref']['alt'] : (string) $att['alt'];
			if (empty($r['ref']['decorative']) && trim($alt) === '') {
				$issues[] = Issues::warning('trl_media_alt_missing', "Image {$att['id']} has no alternative text: set alt in the media reference (or decorative: true for decorative images).", $r['path'] . '/alt', (string) $att['id']);
			}
		}
		if ($priority > 1) {
			$issues[] = Issues::warning('trl_media_priority_multiple', "{$priority} images are marked priority (LCP); mark only the main image.", '/tree');
		} elseif ($priority === 0 && $treeImages > 0) {
			$issues[] = Issues::info('trl_media_priority_none', 'No image is marked priority: if the first screen has a main image, set priority: true in its media reference (fetchpriority and preload).', '/tree');
		}
		return $issues;
	}

	/** @return list<array{0: int, 1: string}> attachment and the JSON Pointer of its "attachment" field */
	private static function refAttachments(array $ref, string $path): array
	{
		$out = [];
		if (MediaRef::isRef($ref)) {
			$out[] = [$ref['attachment'], $path . '/attachment'];
		}
		foreach ((array) ($ref['sources'] ?? []) as $i => $s) {
			if (is_array($s) && isset($s['attachment']) && is_int($s['attachment']) && $s['attachment'] > 0) {
				$out[] = [$s['attachment'], $path . '/sources/' . $i . '/attachment'];
			}
		}
		return $out;
	}

	private function landingProject(string $landingId): ?string
	{
		$store = ($this->landings)();
		if ($store instanceof LandingStoreInterface) {
			try {
				$project = $store->get($landingId)['project_id'] ?? null;
				return is_string($project) && $project !== '' ? $project : null;
			} catch (\Throwable) {
				return null;
			}
		}
		try {
			return $this->store->landingProject($landingId);
		} catch (\Throwable) {
			return null;
		}
	}
}
