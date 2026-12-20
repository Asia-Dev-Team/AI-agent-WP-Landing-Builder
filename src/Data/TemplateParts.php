<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;

/**
 * Template composition: which data of a landing document belongs to which template part.
 *
 * Parts: structure, content, styles, media, variables, seo, jsonld, actions, events, integrations.
 * - Whole sections: tree, settings, meta (lang, region, dir, locale) → structure; tokens, styles →
 *   styles; variables → variables; seo (without canonical), indexing → seo; jsonld → jsonld;
 *   actions → actions; events → events; integrations → integrations. Modules may map their own
 *   sections with the filter trl_template_sections (section => part).
 * - Fields of tree nodes: content, props → content; style, tokens, classes → styles; variables →
 *   variables; actions → actions; events → events; every other field (id, type, parent, children,
 *   tag, role, attrs, visibility, settings, library…) → structure (filter trl_template_node_fields).
 *   Node fields travel only with the structure part (without nodes there is nothing to carry them).
 * - media: media references (objects with an integer "attachment") anywhere in the carried data; without
 *   this part they are removed, except those the data is invalid without (a required property, such as
 *   content.media of an image): TemplateStore puts them back (restoreMedia), and the landing's checks
 *   (media project isolation) apply to them as to any reference.
 * - Never carried: route (public path), seo.canonical, meta.name, meta.title_internal, links, expiry and
 *   every unmapped section. "uses" (shared resources of the project) travels with any part and is
 *   cleaned for the target project when a landing is created.
 */
final class TemplateParts
{
	/** Filter: (array<string, string> $sectionToPart): array — modules map their document sections to template parts. */
	public const SECTIONS_FILTER = 'trl_template_sections';

	/** Filter: (array<string, string> $nodeFieldToPart): array — modules map their node fields to template parts. */
	public const NODE_FIELDS_FILTER = 'trl_template_node_fields';

	public const PARTS = ['structure', 'content', 'styles', 'media', 'variables', 'seo', 'jsonld', 'actions', 'events', 'integrations'];

	public const SECTIONS = [
		'tree' => 'structure',
		'settings' => 'structure',
		'meta' => 'structure',
		'tokens' => 'styles',
		'styles' => 'styles',
		'variables' => 'variables',
		'seo' => 'seo',
		'indexing' => 'seo',
		'jsonld' => 'jsonld',
		'actions' => 'actions',
		'events' => 'events',
		'integrations' => 'integrations',
	];

	public const NODE_FIELDS = [
		'content' => 'content',
		'props' => 'content',
		'style' => 'styles',
		'tokens' => 'styles',
		'classes' => 'styles',
		'variables' => 'variables',
		'actions' => 'actions',
		'events' => 'events',
	];

	public const META_FIELDS = ['lang', 'region', 'dir', 'locale'];

	/** Sections carried with any part (references to shared objects, cleaned on use). */
	public const ALWAYS = ['uses'];

	/** @return array<string, string> section => part */
	public static function sections(): array
	{
		$map = apply_filters(self::SECTIONS_FILTER, self::SECTIONS);
		return is_array($map) ? $map : self::SECTIONS;
	}

	/** @return array<string, string> node field => part */
	public static function nodeFields(): array
	{
		$map = apply_filters(self::NODE_FIELDS_FILTER, self::NODE_FIELDS);
		return is_array($map) ? $map : self::NODE_FIELDS;
	}

	/**
	 * The part of a landing document that a template with these parts keeps.
	 *
	 * @param list<string>                                $parts
	 * @param list<array<string, mixed>>                  $dropped appended: {path, reason, part?} for data that was there and is not kept
	 *                                                             for a reason other than "the part was not chosen"
	 */
	public static function extract(array $document, array $parts, array &$dropped = []): array
	{
		$sections = self::sections();
		$out = ['format_version' => $document['format_version'] ?? TRL_FORMAT_VERSION];
		$hasStructure = in_array('structure', $parts, true);
		foreach ($document as $name => $value) {
			if ($name === 'format_version') {
				continue;
			}
			if (in_array($name, self::ALWAYS, true)) {
				$out[$name] = $value;
				continue;
			}
			$part = $sections[$name] ?? null;
			if ($part === null || !in_array($part, $parts, true)) {
				continue;
			}
			if ($name === 'meta') {
				$value = is_array($value) ? array_intersect_key($value, array_flip(self::META_FIELDS)) : [];
			} elseif ($name === 'seo' && is_array($value) && array_key_exists('canonical', $value)) {
				if ($value['canonical'] !== null) {
					$dropped[] = ['path' => '/seo/canonical', 'reason' => 'never_copied'];
				}
				unset($value['canonical']);
			} elseif ($name === 'tree') {
				$value = self::filterTree($value, $parts);
			}
			$out[$name] = $value;
		}

		if (!$hasStructure) {
			$nodeFields = self::nodeFields();
			$wanted = array_values(array_intersect($parts, array_unique(array_values($nodeFields))));
			$nodes = is_array($document['tree'] ?? null) && is_array($document['tree']['nodes'] ?? null) ? $document['tree']['nodes'] : [];
			foreach ($wanted as $p) {
				foreach ($nodes as $node) {
					if (is_array($node) && array_intersect_key($node, array_filter($nodeFields, static fn (string $fp): bool => $fp === $p)) !== []) {
						$dropped[] = ['path' => '/tree', 'reason' => 'requires_structure', 'part' => $p];
						break;
					}
				}
			}
		}

		if (!in_array('media', $parts, true)) {
			$out = self::stripMedia($out, '', $dropped);
		}
		return $out;
	}

	/**
	 * Put the sections of a template document into a base document (a new landing skeleton). meta fields
	 * are merged into the base meta; other sections replace the base ones. Sections the document does not
	 * declare are skipped and reported.
	 *
	 * @param callable(string): bool       $hasSection
	 * @param list<array<string, mixed>>   $dropped
	 */
	public static function apply(array $base, array $template, callable $hasSection, array &$dropped = []): array
	{
		foreach ($template as $name => $value) {
			if ($name === 'format_version') {
				continue;
			}
			if (!$hasSection((string) $name)) {
				$dropped[] = ['path' => JsonPointer::append('', (string) $name), 'reason' => 'unknown_section'];
				continue;
			}
			if ($name === 'meta') {
				$base['meta'] = array_merge(is_array($base['meta'] ?? null) ? $base['meta'] : [], is_array($value) ? $value : []);
				continue;
			}
			$base[$name] = $value;
		}
		return $base;
	}

	/** A media reference: an object with an integer "attachment" (attachment ID of the media library). */
	public static function isMediaRef(mixed $value): bool
	{
		return is_array($value) && $value !== [] && !array_is_list($value) && array_key_exists('attachment', $value) && is_int($value['attachment']);
	}

	/**
	 * Put back media references removed by stripMedia (part "media" not chosen) at the given paths, taken
	 * from the source document: references the data is invalid without (e.g. content.media of an image or
	 * an icon). In a list (which stripMedia re-indexed) the reference goes back to its source position.
	 * Their "part_excluded" reports are removed from $dropped.
	 *
	 * @param list<string>               $paths   JSON Pointers into $source (as reported in $dropped)
	 * @param list<array<string, mixed>> $dropped
	 */
	public static function restoreMedia(array $kept, array $source, array $paths, array &$dropped): array
	{
		$byParent = [];
		foreach (array_unique($paths) as $path) {
			if (JsonPointer::has($source, $path) && self::isMediaRef(JsonPointer::get($source, $path))) {
				$tokens = JsonPointer::parse($path);
				$last = array_pop($tokens);
				$byParent[json_encode($tokens)][(string) $last] = $path;
			}
		}
		$restored = [];
		foreach ($byParent as $parentKey => $children) {
			$tokens = json_decode($parentKey, true);
			$parent = $tokens === [] ? $kept : (JsonPointer::has($kept, $tokens) ? JsonPointer::get($kept, $tokens) : null);
			$from = JsonPointer::get($source, $tokens);
			if (!is_array($parent) || !is_array($from)) {
				continue;
			}
			if ($from !== [] && array_is_list($from) && array_is_list($parent)) {
				// rebuild in source order: kept items for the others, the restored references at their places
				$list = [];
				$rest = array_values($parent);
				foreach ($from as $i => $item) {
					if (self::isMediaRef($item)) {
						if (isset($children[(string) $i])) {
							$list[] = $item;
						}
						continue;
					}
					if ($rest !== []) {
						$list[] = array_shift($rest);
					}
				}
				$parent = array_merge($list, $rest);
			} else {
				foreach ($children as $key => $path) {
					$parent[$key] = $from[$key];
				}
			}
			if ($tokens === []) {
				$kept = $parent;
			} else {
				$slot = &$kept;
				foreach ($tokens as $token) {
					$slot = &$slot[$token];
				}
				$slot = $parent;
				unset($slot);
			}
			foreach ($children as $path) {
				$restored[$path] = true;
			}
		}
		if ($restored !== []) {
			$dropped = array_values(array_filter(
				$dropped,
				static fn (array $d): bool => !(($d['reason'] ?? null) === 'part_excluded' && ($d['part'] ?? null) === 'media' && isset($restored[$d['path'] ?? ''])),
			));
		}
		return $kept;
	}

	/** Remove media references from any depth. */
	public static function stripMedia(array $value, string $path, array &$dropped): array
	{
		$list = array_is_list($value);
		$out = [];
		foreach ($value as $key => $child) {
			$childPath = JsonPointer::append($path, (string) $key);
			if (self::isMediaRef($child)) {
				$dropped[] = ['path' => $childPath, 'reason' => 'part_excluded', 'part' => 'media'];
				continue;
			}
			$out[$key] = is_array($child) ? self::stripMedia($child, $childPath, $dropped) : $child;
		}
		return $list ? array_values($out) : $out;
	}

	private static function filterTree(mixed $tree, array $parts): mixed
	{
		if (!is_array($tree) || !is_array($tree['nodes'] ?? null)) {
			return $tree;
		}
		$nodeFields = self::nodeFields();
		foreach ($tree['nodes'] as $id => $node) {
			if (!is_array($node)) {
				continue;
			}
			foreach (array_keys($node) as $field) {
				$part = $nodeFields[$field] ?? 'structure';
				if (!in_array($part, $parts, true)) {
					unset($node[$field]);
				}
			}
			$tree['nodes'][$id] = $node;
		}
		return $tree;
	}
}
