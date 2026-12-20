<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * Media reference — one use of a media library attachment in a landing document (per-usage
 * alt, crop, focal point, quality, format, per-device images; responsive images, lazy loading,
 * priority of the main image). JSON Schema "media-ref" (urn:trl:schema:media-ref), referenced by the
 * modules that place images: components (image nodes), style (backgrounds), SEO (OG/Twitter, JSON-LD).
 *
 *   { "attachment": 123, "alt": "…", "title": "…", "decorative": false,
 *     "focal": {"x": 0.4, "y": 0.3}, "crop": {"aspect": "16:9", "rect": {"x":0,"y":0,"width":1,"height":0.8}},
 *     "quality": 80, "format": "auto|avif|webp|jpeg|png|original", "widths": [480, 960], "max_width": 1200,
 *     "sizes": "(min-width: 768px) 50vw, 100vw", "loading": "lazy|eager", "decoding": "async|sync|auto",
 *     "priority": true, "fit": "cover",
 *     "sources": [ { "max_viewport": 767, "attachment": 124, "crop": {"aspect": "1:1"} } ] }
 *
 * A whole reference may also be a variable or component parameter ({"$var": "hero"}, {"$param": "img"}):
 * the Resolver substitutes it before rendering.
 */
final class MediaRef
{
	public const SCHEMA = 'media-ref';

	public const FORMATS = ['auto', 'avif', 'webp', 'jpeg', 'png', 'original'];

	public const FITS = ['cover', 'contain', 'fill', 'none', 'scale-down'];

	/** sizes attribute: lengths, media conditions, calc() — no quotes, angle brackets or semicolons. */
	public const SIZES_PATTERN = '^[A-Za-z0-9 ().,:%+*/-]{1,500}$';

	/** Media query of an art-direction source: features in parentheses, and/not/only/or, commas. */
	public const MEDIA_PATTERN = '^[A-Za-z0-9 ():,./-]{1,300}$';

	public const ASPECT_PATTERN = '^[0-9]{1,5}(\.[0-9]{1,4})?:[0-9]{1,5}(\.[0-9]{1,4})?$';

	/** JSON Schema of the reference (with the $var / $param alternatives). */
	public static function schema(): array
	{
		$fraction = static fn (string $d): array => ['type' => 'number', 'minimum' => 0, 'maximum' => 1, 'description' => $d];
		$focal = [
			'type' => 'object',
			'description' => 'Focal point in fractions of the image (0..1 from the left/top edge): the centre kept by aspect crops and the object-position of CSS fallbacks. Absent — the focal point of the attachment (PATCH /media/{id}), else the centre.',
			'required' => ['x', 'y'],
			'properties' => ['x' => $fraction('Horizontal position, 0 — left edge, 1 — right edge.'), 'y' => $fraction('Vertical position, 0 — top edge, 1 — bottom edge.')],
			'additionalProperties' => false,
		];
		$crop = [
			'type' => 'object',
			'description' => 'Crop of this use; the original file is never changed (derivatives are separate files). rect is applied first, then aspect around the focal point.',
			'minProperties' => 1,
			'properties' => [
				'aspect' => ['type' => 'string', 'pattern' => self::ASPECT_PATTERN, 'description' => 'Aspect ratio "W:H", e.g. "16:9", "1:1", "1.91:1".'],
				'rect' => [
					'type' => 'object',
					'description' => 'Rectangle of the original in fractions (0..1).',
					'required' => ['x', 'y', 'width', 'height'],
					'properties' => [
						'x' => $fraction('Left edge.'),
						'y' => $fraction('Top edge.'),
						'width' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 1],
						'height' => ['type' => 'number', 'exclusiveMinimum' => 0, 'maximum' => 1],
					],
					'additionalProperties' => false,
				],
			],
			'additionalProperties' => false,
		];
		$widths = ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'uniqueItems' => true, 'items' => ['type' => 'integer', 'minimum' => 16, 'maximum' => 4096], 'description' => 'Widths of the srcset candidates, px (default: media.srcset_widths). Never wider than the (cropped) original.'];
		$maxWidth = ['type' => 'integer', 'minimum' => 16, 'maximum' => 4096, 'description' => 'Largest candidate width, px (default: media.max_width).'];
		$sizes = ['type' => 'string', 'pattern' => self::SIZES_PATTERN, 'description' => 'sizes attribute, e.g. "(min-width: 1024px) 50vw, 100vw". Default: media.sizes_default ("auto, …" is added for lazy images when media.lazy_sizes_auto).'];
		$attachment = ['type' => 'integer', 'minimum' => 1, 'description' => 'Attachment ID in the WordPress media library (GET /media, POST /media/upload).'];

		$source = [
			'type' => 'object',
			'description' => 'Art direction: another image or crop for a range of devices. Sources are tried in order, the first matching wins; the reference itself is the fallback.',
			'anyOf' => [['required' => ['media']], ['required' => ['min_viewport']], ['required' => ['max_viewport']]],
			'properties' => [
				'media' => ['type' => 'string', 'pattern' => self::MEDIA_PATTERN, 'description' => 'Media query, e.g. "(orientation: portrait)". Combined with min_viewport/max_viewport by "and".'],
				'min_viewport' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000, 'description' => 'Viewport from this width, px: (min-width: Npx).'],
				'max_viewport' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000, 'description' => 'Viewport up to this width, px: (max-width: Npx).'],
				'attachment' => $attachment + ['description' => 'Another attachment for this range; absent — the same as the reference.'],
				'crop' => $crop,
				'focal' => $focal,
				'widths' => $widths,
				'max_width' => $maxWidth,
				'sizes' => $sizes,
			],
			'additionalProperties' => false,
		];

		$object = [
			'type' => 'object',
			'title' => 'Media reference',
			'description' => 'One use of a media library attachment. Output: <picture> with AVIF/WebP sources, srcset/sizes, width/height (no layout shift), lazy loading for secondary images, fetchpriority and preload for the main one.',
			'required' => ['attachment'],
			'properties' => [
				'attachment' => $attachment,
				'alt' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'Alternative text of this use (individual alt per use). Absent — the alt of the attachment. Ignored when decorative.'],
				'title' => ['type' => 'string', 'maxLength' => 300, 'description' => 'title attribute of this use.'],
				'decorative' => ['type' => 'boolean', 'description' => 'Decorative image: alt="" (assistive technologies skip it).'],
				'focal' => $focal,
				'crop' => $crop,
				'quality' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Quality of lossy derivatives (default: media.quality per format).'],
				'format' => ['enum' => self::FORMATS, 'description' => 'auto — <picture> with media.formats (AVIF, WebP where the server supports them) and the original format as fallback; avif|webp|jpeg|png — only that format; original — the original file and the WordPress sizes, no derivatives.'],
				'widths' => $widths,
				'max_width' => $maxWidth,
				'sizes' => $sizes,
				'loading' => ['enum' => ['lazy', 'eager'], 'description' => 'Default: media.loading_default (lazy); priority images are always eager.'],
				'decoding' => ['enum' => ['async', 'sync', 'auto'], 'description' => 'Default: media.decoding_default.'],
				'priority' => ['type' => 'boolean', 'description' => 'Main (LCP) image: fetchpriority="high", eager loading and a preload link in <head> (at most media.max_preloads per page).'],
				'fit' => ['enum' => self::FITS, 'description' => 'object-fit of the image (with object-position from the focal point).'],
				'sources' => ['type' => 'array', 'maxItems' => 6, 'items' => $source, 'description' => 'Images for different devices (art direction).'],
			],
			'additionalProperties' => false,
		];
		$var = static fn (string $key, string $what): array => [
			'type' => 'object',
			'required' => [$key],
			'properties' => [$key => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]],
			'additionalProperties' => false,
			'description' => $what,
		];
		return [
			'title' => 'Media reference',
			'description' => $object['description'],
			'anyOf' => [
				$object,
				$var('$var', 'The whole reference from a variable of type image (substituted by the Resolver).'),
				$var('$param', 'The whole reference from a parameter of a library component.'),
			],
		];
	}

	/** True for an array shaped like a media reference: an object with an integer "attachment". */
	public static function isRef(mixed $value): bool
	{
		return is_array($value) && !array_is_list($value) && isset($value['attachment']) && is_int($value['attachment']) && $value['attachment'] > 0;
	}

	/**
	 * Every media reference in a (stored or computed) document, depth first, with its JSON Pointer.
	 * Art-direction sources are not separate references (they belong to theirs).
	 *
	 * @return list<array{path: string, ref: array}>
	 */
	public static function collect(mixed $doc, string $path = ''): array
	{
		if (!is_array($doc)) {
			return [];
		}
		if (self::isRef($doc)) {
			return [['path' => $path, 'ref' => $doc]];
		}
		$out = [];
		foreach ($doc as $key => $value) {
			if (is_array($value)) {
				array_push($out, ...self::collect($value, JsonPointer::append($path, (string) $key)));
			}
		}
		return $out;
	}

	/**
	 * Attachment IDs a reference uses (the reference and its sources).
	 *
	 * @return list<int>
	 */
	public static function attachments(array $ref): array
	{
		$ids = [];
		if (self::isRef($ref)) {
			$ids[] = $ref['attachment'];
		}
		foreach ((array) ($ref['sources'] ?? []) as $s) {
			if (is_array($s) && isset($s['attachment']) && is_int($s['attachment']) && $s['attachment'] > 0) {
				$ids[] = $s['attachment'];
			}
		}
		return array_values(array_unique($ids));
	}

	/**
	 * Media condition of a source: media + (min-width) + (max-width), joined by "and"; null when the
	 * source has none or its media does not match the allowed characters.
	 */
	public static function sourceMedia(array $source): ?string
	{
		$parts = [];
		$media = $source['media'] ?? null;
		if (is_string($media) && $media !== '') {
			if (preg_match('#' . self::MEDIA_PATTERN . '#D', $media) !== 1) {
				return null;
			}
			$parts[] = str_contains($media, ',') ? '(' . $media . ')' : $media;
		}
		if (isset($source['min_viewport']) && is_int($source['min_viewport']) && $source['min_viewport'] > 0) {
			$parts[] = '(min-width: ' . $source['min_viewport'] . 'px)';
		}
		if (isset($source['max_viewport']) && is_int($source['max_viewport']) && $source['max_viewport'] > 0) {
			$parts[] = '(max-width: ' . $source['max_viewport'] . 'px)';
		}
		return $parts === [] ? null : implode(' and ', $parts);
	}

	/** Aspect "W:H" → W/H, or null if invalid / zero. */
	public static function aspect(mixed $aspect): ?float
	{
		if (!is_string($aspect) || preg_match('#' . self::ASPECT_PATTERN . '#D', $aspect) !== 1) {
			return null;
		}
		[$w, $h] = array_map('floatval', explode(':', $aspect, 2));
		return ($w > 0 && $h > 0) ? $w / $h : null;
	}

	/** Valid sizes attribute or null. */
	public static function sizes(mixed $sizes): ?string
	{
		return is_string($sizes) && preg_match('#' . self::SIZES_PATTERN . '#D', $sizes) === 1 ? trim($sizes) : null;
	}

	/** Focal point {x,y} in 0..1 or null. @return array{0: float, 1: float}|null */
	public static function focal(mixed $focal): ?array
	{
		if (!is_array($focal) || !isset($focal['x'], $focal['y']) || !is_numeric($focal['x']) || !is_numeric($focal['y'])) {
			return null;
		}
		$x = (float) $focal['x'];
		$y = (float) $focal['y'];
		return ($x >= 0 && $x <= 1 && $y >= 0 && $y <= 1) ? [$x, $y] : null;
	}

	/** Register the schema. */
	public static function register(SchemaRegistry $schemas): void
	{
		$schemas->add(self::SCHEMA, static fn (): array => self::schema());
	}
}
