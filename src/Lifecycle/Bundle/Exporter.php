<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Lifecycle\Bundle;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\FontStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ProjectStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\SnapshotServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\TemplateStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * Portable bundle of landings, bundle_format 1:
 *   { bundle_format, generator {name, version, document_format, site}, exported_at, scope (landing|project),
 *     projects: [{id, external_id, name, status, data}],
 *     landings: [{id, external_id, project_id, name, status, document}],
 *     resources: [{id, external_id, project_id, type, key, revision, status, payload}] — current content
 *                (variables, design, linked components, collections, entities, integrations, actions, fonts,
 *                link rules, language groups…),
 *     resource_revisions: [{id, revision, payload}] — earlier revisions the working copies pin
 *                (uses.resources.<id>.revision),
 *     templates: [template exports], dependencies: [{from_type, from_id, to_type, to_id, to_revision, context}],
 *     media: [{id, url, sha256, mime, size, filename, alt, title, caption, description, width, height, focal, data?}],
 *     fonts: [{resource_id, files: [{sha256, format, url, size, data?}]}], redacted: [JSON Pointers] }
 * Secrets are never exported: secret keys are removed from the whole bundle (listed in "redacted"); ids that key
 * dictionaries of nodes, actions, variables… are not keys of settings and stay (BundleData::redact). Media
 * and font files — a manifest; with inline_media the files are inside (base64) while the bundle stays under
 * export.inline_max_bytes, else trl_lifecycle_export_too_large.
 */
final class Exporter
{
	public function __construct(private readonly Container $c)
	{
	}

	public function landing(string $landingId, bool $inline): array
	{
		$rec = $this->c->get(LandingStoreInterface::class)->get($landingId);
		return $this->build([$rec], (string) $rec['project_id'], 'landing', $inline);
	}

	public function project(string $projectId, bool $inline): array
	{
		$this->c->get(ProjectStoreInterface::class)->get($projectId);
		$recs = [];
		for ($offset = 0; ; $offset += 100) {
			$page = $this->c->get(LandingStoreInterface::class)->query(['project_id' => $projectId], 100, $offset, ['id', 'external_id', 'project_id', 'name', 'status', 'document']);
			array_push($recs, ...$page['items']);
			if (count($page['items']) < 100) {
				break;
			}
		}
		return $this->build($recs, $projectId, 'project', $inline);
	}

	/** @param list<array> $landings landing records with documents */
	private function build(array $landings, string $projectId, string $scope, bool $inline): array
	{
		$store = $this->c->get(ResourceStoreInterface::class);
		$used = [];      // resource id => revisions used by the working copies
		$deps = [];
		$mediaIds = [];
		$outLandings = [];
		foreach ($landings as $rec) {
			$id = (string) $rec['id'];
			$doc = is_array($rec['document'] ?? null) ? $rec['document'] : [];
			$snap = $this->c->get(SnapshotServiceInterface::class)->snapshot($id, $doc);
			foreach ((array) ($snap['resources'] ?? []) as $rid => $r) {
				$used[(string) $rid][(int) ($r['revision'] ?? 0)] = $r['payload'] ?? null;
			}
			foreach ((array) ($snap['deps'] ?? []) as $d) {
				$deps[] = ['from_type' => 'landing', 'from_id' => $id, 'to_type' => $d['type'] ?? null, 'to_id' => isset($d['id']) ? (string) $d['id'] : null, 'to_revision' => $d['revision'] ?? null, 'context' => $d['context'] ?? ''];
				if (($d['type'] ?? '') === 'media' && isset($d['id'])) {
					$mediaIds[(int) $d['id']] = true;
				}
			}
			foreach (BundleData::attachments($doc) as $att) {
				$mediaIds[$att] = true;
			}
			$outLandings[] = ['id' => $id, 'external_id' => $rec['external_id'] ?? null, 'project_id' => (string) $rec['project_id'], 'name' => (string) ($rec['name'] ?? ''), 'status' => (string) ($rec['status'] ?? 'draft'), 'document' => $doc];
		}
		// current records: the whole project in scope "project", else the resources used and the landings' language groups
		$current = [];
		$ids = array_column($outLandings, 'id');
		foreach ($store->listByProject($projectId) as $r) {
			$members = $r['type'] === 'lang_group' ? array_column((array) ($r['payload']['members'] ?? []), 'landing_id') : [];
			if ($scope === 'project' || isset($used[(string) $r['id']]) || array_intersect($members, $ids) !== []) {
				$current[(string) $r['id']] = $r;
			}
		}
		foreach (array_diff_key($used, $current) as $rid => $_) {
			$current[(string) $rid] = $store->get((string) $rid);   // a resource of another project (shared by reference)
		}
		$resources = $revisions = $fonts = [];
		foreach ($current as $rid => $r) {
			$resources[] = ['id' => $rid, 'external_id' => $r['external_id'] ?? null, 'project_id' => (string) ($r['project_id'] ?? $projectId), 'type' => (string) $r['type'],
				'key' => $r['key'] ?? null, 'revision' => (int) $r['revision'], 'status' => $r['status'] ?? null, 'payload' => $r['payload']];
			foreach ($used[$rid] ?? [] as $rev => $payload) {
				if ($rev !== (int) $r['revision']) {
					$revisions[] = ['id' => $rid, 'revision' => $rev, 'payload' => $payload];
				}
			}
			foreach (BundleData::attachments($r['payload']) as $att) {
				$mediaIds[$att] = true;
			}
			if ($r['type'] === 'font') {
				$fonts[] = ['resource_id' => $rid, 'files' => $this->fontFiles((string) ($r['project_id'] ?? $projectId), (array) $r['payload'])];
			}
		}
		$project = $this->c->get(ProjectStoreInterface::class)->get($projectId);
		$bundle = [
			'bundle_format' => BundleData::FORMAT,
			'generator' => ['name' => 'ai-agent-wp-landing-builder', 'version' => defined('TRL_VERSION') ? TRL_VERSION : '', 'document_format' => defined('TRL_FORMAT_VERSION') ? TRL_FORMAT_VERSION : 1, 'site' => home_url('/')],
			'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => $scope,
			'projects' => [['id' => $projectId, 'external_id' => $project['external_id'] ?? null, 'name' => (string) ($project['name'] ?? ''), 'status' => $project['status'] ?? 'active', 'data' => $project['data'] ?? []]],
			'landings' => $outLandings,
			'resources' => $resources,
			'resource_revisions' => $revisions,
			'templates' => $scope === 'project' ? $this->templates($projectId) : [],
			'dependencies' => $deps,
			'media' => $this->media(array_keys($mediaIds)),
			'fonts' => $fonts,
			'inline_media' => $inline,
		];
		$redacted = [];
		foreach (['projects', 'landings', 'resources', 'resource_revisions', 'templates'] as $part) {
			$bundle[$part] = BundleData::redact($bundle[$part], '/' . $part, $redacted);
		}
		$bundle['redacted'] = $redacted;
		$this->files($bundle, $inline);
		return $bundle;
	}

	/** @return list<array> template exports of a project */
	private function templates(string $projectId): array
	{
		if (!$this->c->has(TemplateStoreInterface::class)) {
			return [];
		}
		$store = $this->c->get(TemplateStoreInterface::class);
		$out = [];
		for ($offset = 0; ; $offset += 100) {
			$page = $store->list(['project_id' => $projectId], null, null, null, 100, $offset);
			foreach ($page['items'] as $t) {
				$out[] = $store->export((string) $t['id']);
			}
			if (count($page['items']) < 100) {
				return $out;
			}
		}
	}

	/** @param list<int> $ids @return list<array> */
	private function media(array $ids): array
	{
		$out = [];
		sort($ids);
		foreach ($ids as $id) {
			$a = $this->c->get(MediaServiceInterface::class)->attachment($id);
			if ($a === null) {
				$out[] = ['id' => $id, 'missing' => true];
				continue;
			}
			$file = function_exists('get_attached_file') ? get_attached_file($id) : false;
			$local = is_string($file) && is_file($file) ? $file : null;
			$out[] = [
				'id' => $id,
				'url' => $a['url'] ?? null,
				'sha256' => $local !== null ? hash_file('sha256', $local) : null,
				'mime' => $a['mime'] ?? null,
				'size' => $local !== null ? filesize($local) : null,
				'filename' => $local !== null ? basename($local) : basename((string) parse_url((string) ($a['url'] ?? ''), PHP_URL_PATH)),
				// the attachment's own fields (its top-level "title" is "<name> · <id>")
				'alt' => $a['fields']['alt'] ?? null,
				'title' => $a['fields']['title'] ?? null,
				'caption' => $a['fields']['caption'] ?? null,
				'description' => $a['fields']['description'] ?? null,
				'width' => $a['width'] ?? null,
				'height' => $a['height'] ?? null,
				'focal' => $a['focal'] ?? null,
				'_path' => $local,
			];
		}
		return $out;
	}

	/** @return list<array> */
	private function fontFiles(string $projectId, array $payload): array
	{
		$out = [];
		foreach ((array) ($payload['faces'] ?? []) as $face) {
			if (!is_array($face) || !is_string($face['file'] ?? null)) {
				continue;
			}
			$url = $this->c->has(FontStoreInterface::class) ? self::absoluteUrl($this->c->get(FontStoreInterface::class)->fileUrl($projectId, $face)) : null;
			$path = $url !== null ? self::localPath($url) : null;
			$out[] = ['sha256' => $face['file'], 'format' => $face['format'] ?? 'woff2', 'url' => $url, 'size' => $path !== null ? filesize($path) : null, '_path' => $path];
		}
		return $out;
	}

	/** Drop local paths; with $inline — files into the bundle (base64) under export.inline_max_bytes. */
	private function files(array &$bundle, bool $inline): void
	{
		$max = (int) $this->c->get(Defaults::class)->get('export.inline_max_bytes');
		$total = $inline ? strlen((string) json_encode($bundle)) : 0;
		$add = static function (array &$item, string $path) use (&$total, $max, $inline): void {
			$file = $item['_path'] ?? null;
			unset($item['_path']);
			if (!$inline || !is_string($file)) {
				return;
			}
			$tooLarge = static fn (): TrlException => new TrlException('trl_lifecycle_export_too_large', "The bundle with files would exceed export.inline_max_bytes ({$max} bytes). Export without inline_media (files as a manifest of URLs and SHA-256).", [
				Errors::item('trl_lifecycle_export_too_large', null, $path, null, 'inline_too_large', [$max]),
			]);
			$size = filesize($file);
			if ($size === false) {
				throw TrlException::of('trl_internal', 'A media file could not be read.', $path);
			}
			// the size is checked before the file is read: a file over the limit never comes into memory
			if ($total + (int) ceil($size / 3) * 4 > $max) {
				throw $tooLarge();
			}
			$raw = file_get_contents($file);
			if (!is_string($raw)) {
				throw TrlException::of('trl_internal', 'A media file could not be read.', $path);
			}
			$total += (int) ceil(strlen($raw) / 3) * 4;
			if ($total > $max) {
				throw $tooLarge();   // the file grew since filesize()
			}
			$item['data'] = base64_encode($raw);
		};
		foreach ($bundle['media'] as $i => &$m) {
			$add($m, "/media/{$i}");
		}
		unset($m);
		foreach ($bundle['fonts'] as $i => &$f) {
			foreach ($f['files'] as $j => &$file) {
				$add($file, "/fonts/{$i}/files/{$j}");
			}
			unset($file);
		}
		unset($f);
	}

	/**
	 * Root-relative URL ("/wp-content/…" — font files are addressed so for any host of the site) → absolute on the
	 * origin of the uploads base URL: a bundle is read by another site. Absolute and protocol-relative URLs stay.
	 */
	public static function absoluteUrl(string $url): string
	{
		if (!str_starts_with($url, '/') || str_starts_with($url, '//') || !function_exists('wp_upload_dir')) {
			return $url;
		}
		$base = parse_url((string) (wp_upload_dir(null, false)['baseurl'] ?? ''));
		if (!is_array($base) || !isset($base['scheme'], $base['host'])) {
			return $url;
		}
		return $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '') . $url;
	}

	/**
	 * Local path of a file of this site's uploads, or null: the URL must have the scheme, host and port of the
	 * uploads base URL, and the real path must stay inside the uploads folder.
	 */
	public static function localPath(string $url): ?string
	{
		if (!function_exists('wp_upload_dir')) {
			return null;
		}
		$u = wp_upload_dir(null, false);
		$base = parse_url((string) ($u['baseurl'] ?? ''));
		$p = parse_url($url);
		if (!is_array($base) || !is_array($p) || !isset($p['path'], $base['path'])) {
			return null;
		}
		foreach (['scheme', 'host', 'port'] as $part) {
			if (strtolower((string) ($p[$part] ?? '')) !== strtolower((string) ($base[$part] ?? ''))) {
				return null;
			}
		}
		$prefix = rtrim((string) $base['path'], '/') . '/';
		if (!str_starts_with((string) $p['path'], $prefix)) {
			return null;
		}
		$root = realpath((string) $u['basedir']);
		$file = realpath(rtrim((string) $u['basedir'], '/') . '/' . rawurldecode(substr((string) $p['path'], strlen($prefix))));
		return $root !== false && $file !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
	}
}
