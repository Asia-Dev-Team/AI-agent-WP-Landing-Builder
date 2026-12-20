<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

/**
 * HTML of a media reference: <picture> with AVIF/WebP <source> elements and srcset/sizes,
 * art-direction sources per device, width/height of the shown aspect (no layout shift), lazy loading
 * for secondary images, fetchpriority="high" (and preload data) for the main one, per-use alt.
 *
 * Candidates come from derivatives (Derivatives::ensure — made or queued), plus, for uncropped images,
 * the WordPress files of the same aspect (original and its sizes). When a cropped derivative is not
 * there yet, the original is shown with object-fit: cover and the same object-position — the same
 * part of the image in the same box until the derivative is made.
 */
final class ImageRenderer
{
	private const MODERN = ['avif' => 'image/avif', 'webp' => 'image/webp'];

	private const FORMAT_MIME = ['avif' => 'image/avif', 'webp' => 'image/webp', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

	/** @param \Closure(): array $settings see MediaModule::settings() */
	public function __construct(private readonly Derivatives $derivatives, private readonly \Closure $settings)
	{
	}

	/**
	 * @param array $ref media reference
	 * @param array{path?: string, class?: string, picture_class?: string, attrs?: array, sizes?: string, loading?: string, priority?: bool} $options
	 * @param \Closure(int): ?array $attachment attachment by ID (LibraryInterface::get shape)
	 * @param \Closure(int): ?array $focal focal point of an attachment [x, y] or null
	 * @return array{html: string, preload: list<array>, issues: list<array>, attachments: list<int>, pending: int, priority: bool}
	 */
	public function render(array $ref, array $options, \Closure $attachment, \Closure $focal, ?float $deadline): array
	{
		$s = ($this->settings)();
		$path = (string) ($options['path'] ?? '');
		$out = ['html' => '', 'preload' => [], 'issues' => [], 'attachments' => [], 'pending' => 0, 'priority' => false];
		if (!MediaRef::isRef($ref)) {
			$out['issues'][] = ['level' => 'error', 'code' => 'trl_media_bad_ref', 'message' => 'Not a media reference: "attachment" (integer) is required.', 'path' => $path];
			return $out;
		}
		$main = $attachment($ref['attachment']);
		$out['attachments'][] = $ref['attachment'];
		if ($main === null) {
			$out['issues'][] = ['level' => 'error', 'code' => 'trl_media_missing', 'message' => "Attachment {$ref['attachment']} does not exist in the media library.", 'path' => $path . '/attachment'];
			return $out;
		}

		$priority = (bool) ($ref['priority'] ?? $options['priority'] ?? false);
		$loading = $priority ? 'eager' : (string) ($ref['loading'] ?? $options['loading'] ?? $s['loading_default']);
		$loading = in_array($loading, ['lazy', 'eager'], true) ? $loading : 'lazy';
		$explicitSizes = MediaRef::sizes($ref['sizes'] ?? null) ?? MediaRef::sizes($options['sizes'] ?? null);

		$variants = [];
		foreach ((array) ($ref['sources'] ?? []) as $i => $source) {
			if (!is_array($source)) {
				continue;
			}
			$media = MediaRef::sourceMedia($source);
			if ($media === null) {
				$out['issues'][] = ['level' => 'warning', 'code' => 'trl_media_bad_source', 'message' => 'Source without a valid media condition is skipped.', 'path' => $path . '/sources/' . $i];
				continue;
			}
			$id = isset($source['attachment']) && is_int($source['attachment']) ? $source['attachment'] : $ref['attachment'];
			$att = $id === $ref['attachment'] ? $main : $attachment($id);
			$out['attachments'][] = $id;
			if ($att === null) {
				$out['issues'][] = ['level' => 'error', 'code' => 'trl_media_missing', 'message' => "Attachment {$id} does not exist in the media library.", 'path' => $path . '/sources/' . $i . '/attachment'];
				continue;
			}
			$part = [
				'crop' => $source['crop'] ?? ($id === $ref['attachment'] ? ($ref['crop'] ?? null) : null),
				'focal' => $source['focal'] ?? null,
				'widths' => $source['widths'] ?? $ref['widths'] ?? null,
				'max_width' => $source['max_width'] ?? $ref['max_width'] ?? null,
				'sizes' => MediaRef::sizes($source['sizes'] ?? null) ?? $explicitSizes,
			];
			$v = $this->plan($att, $part, $ref, $s, $focal);
			if ($v !== null) {
				$variants[] = $v + ['media' => $media];
			}
		}
		$mainPlan = $this->plan($main, [
			'crop' => $ref['crop'] ?? null,
			'focal' => $ref['focal'] ?? null,
			'widths' => $ref['widths'] ?? null,
			'max_width' => $ref['max_width'] ?? null,
			'sizes' => $explicitSizes,
		], $ref, $s, $focal);
		if ($mainPlan === null) {
			$out['issues'][] = ['level' => 'warning', 'code' => 'trl_media_not_image', 'message' => "Attachment {$ref['attachment']} ({$main['mime']}) is not an image.", 'path' => $path . '/attachment'];
			return $out;
		}

		// availability of every derivative in one pass (generated within the deadline or queued)
		$specs = [];
		foreach ([...$variants, $mainPlan] as $v) {
			foreach ($v['modern'] as $m) {
				array_push($specs, ...$m['cands']);
			}
			array_push($specs, ...$v['fallback']['cands']);
		}
		$have = $specs !== [] ? $this->derivatives->ensure($specs, $deadline) : [];
		$out['pending'] = count(array_filter($have, static fn (bool $b): bool => !$b));

		$sizesFor = static function (?string $sizes) use ($s, $loading): string {
			if ($sizes !== null) {
				return $sizes;
			}
			$default = MediaRef::sizes($s['sizes_default']) ?? '100vw';
			return ($loading === 'lazy' && $s['lazy_sizes_auto']) ? 'auto, ' . $default : $default;
		};

		$sourcesHtml = '';
		foreach ($variants as $v) {
			$built = $this->build($v, $have);
			$sizes = $sizesFor($v['sizes']);
			foreach ($built['modern'] as $mime => $srcset) {
				$sourcesHtml .= $this->source($srcset, $mime, $v['media'], $sizes, $v['width'], $v['height']);
			}
			$sourcesHtml .= $this->source($built['srcset'], $built['mime'], $v['media'], $sizes, $v['width'], $v['height'], $built['src']);
			if ($priority && ($built['modern'] !== [] || $built['srcset'] !== '')) {
				$out['preload'][] = $this->preload($built, $v['media'], $sizes);
			}
		}

		$built = $this->build($mainPlan, $have);
		$sizes = $sizesFor($mainPlan['sizes']);
		foreach ($built['modern'] as $mime => $srcset) {
			$sourcesHtml .= $this->source($srcset, $mime, null, $sizes, null, null);
		}
		if ($priority && $variants === []) {
			$out['preload'][] = $this->preload($built, null, $sizes);
		}

		$decorative = (bool) ($ref['decorative'] ?? false);
		$alt = $decorative ? '' : (array_key_exists('alt', $ref) && is_string($ref['alt']) ? $ref['alt'] : (string) $main['alt']);
		$attrs = [];
		$attrs['src'] = $built['src'];
		if ($built['srcset'] !== '') {
			$attrs['srcset'] = $built['srcset'];
			$attrs['sizes'] = $sizes;
		}
		if ($mainPlan['width'] !== null && $mainPlan['height'] !== null) {
			$attrs['width'] = (string) $mainPlan['width'];
			$attrs['height'] = (string) $mainPlan['height'];
		}
		$attrs['alt'] = $alt;
		if (isset($ref['title']) && is_string($ref['title']) && $ref['title'] !== '') {
			$attrs['title'] = $ref['title'];
		}
		$class = self::classes((string) ($options['class'] ?? ''));
		if ($class !== '') {
			$attrs['class'] = $class;
		}
		$attrs['loading'] = $loading;
		if (!$priority) {
			$decoding = (string) ($ref['decoding'] ?? $s['decoding_default']);
			if (in_array($decoding, ['async', 'sync', 'auto'], true)) {
				$attrs['decoding'] = $decoding;
			}
		} else {
			$attrs['fetchpriority'] = 'high';
			$out['priority'] = true;
		}
		$style = [];
		$fit = $ref['fit'] ?? null;
		if ($built['css_crop']) {
			$fit = 'cover';
		}
		if (is_string($fit) && in_array($fit, MediaRef::FITS, true)) {
			[$px, $py] = $mainPlan['position'];
			$style[] = 'object-fit:' . $fit;
			$style[] = 'object-position:' . self::num($px) . '% ' . self::num($py) . '%';
		}
		if ($style !== []) {
			$attrs['style'] = implode(';', $style);
		}
		foreach ((array) ($options['attrs'] ?? []) as $name => $value) {
			if (is_string($name) && preg_match('/^(id|itemprop|draggable|data-[a-z0-9_.-]+|aria-[a-z]+)$/D', $name) === 1 && is_scalar($value) && !isset($attrs[$name])) {
				$attrs[$name] = (string) $value;
			}
		}
		$img = '<img' . self::attrs($attrs) . '>';
		if ($sourcesHtml === '') {
			$out['html'] = $img;
		} else {
			$pc = self::classes((string) ($options['picture_class'] ?? ''));
			$out['html'] = '<picture' . ($pc !== '' ? ' class="' . esc_attr($pc) . '"' : '') . '>' . $sourcesHtml . $img . '</picture>';
		}
		if ($out['pending'] > 0) {
			$out['issues'][] = ['level' => 'info', 'code' => 'trl_media_derivatives_pending', 'message' => "{$out['pending']} derivative image(s) are queued (long operation media.derivatives); the page uses the available files meanwhile.", 'path' => $path];
		}
		$out['attachments'] = array_values(array_unique($out['attachments']));
		return $out;
	}

	/**
	 * Plan of one variant: candidates per format, attribute size, sizes, fallbacks. Null — not an image.
	 *
	 * @param array{crop: mixed, focal: mixed, widths: mixed, max_width: mixed, sizes: ?string} $part
	 * @param \Closure(int): ?array $focalOf
	 */
	public function plan(array $att, array $part, array $ref, array $s, \Closure $focalOf): ?array
	{
		$mime = (string) $att['mime'];
		$W = (int) ($att['meta']['width'] ?? 0);
		$H = (int) ($att['meta']['height'] ?? 0);
		$kind = FileSniffer::kindOfMime($mime);
		$group = FileSniffer::group($kind);
		if (!in_array($group, ['raster', 'svg', 'icon'], true)) {
			return null;
		}
		$base = [
			'attachment' => (int) $att['id'],
			'mime' => $mime,
			'sizes' => $part['sizes'],
			'modern' => [],
			'fallback' => ['mime' => $mime, 'cands' => []],
			'existing' => [],
			'original' => ['url' => (string) $att['url'], 'w' => $W, 'h' => $H],
			'full' => true,
			'position' => [50.0, 50.0],
			'width' => $W > 0 ? $W : null,
			'height' => $H > 0 ? $H : null,
		];
		$format = (string) ($ref['format'] ?? 'auto');
		if ($group !== 'raster' || $kind === 'gif' || $W < 1 || $H < 1) {
			return $base;   // SVG, icons, GIF (animation is kept), unknown size: the original as is
		}

		$focal = MediaRef::focal($part['focal']) ?? $focalOf((int) $att['id']);
		$crop = is_array($part['crop']) ? $part['crop'] : null;
		$rect = Crop::rect($W, $H, $crop, $focal);
		$full = Crop::isFull($rect, $W, $H);
		$base['full'] = $full;
		$base['position'] = $full ? ($focal !== null ? [round($focal[0] * 100, 2), round($focal[1] * 100, 2)] : [50.0, 50.0]) : Crop::objectPosition($rect, $W, $H);

		// widths of candidates
		$maxWidth = is_int($part['max_width']) ? $part['max_width'] : (int) $s['max_width'];
		$cap = max(1, min($rect[2], $maxWidth));
		$list = is_array($part['widths']) ? array_values(array_filter($part['widths'], 'is_int')) : array_map('intval', (array) $s['widths']);
		$widths = [];
		foreach ($list as $w) {
			if ($w >= 16 && $w <= $cap && ($cap - $w) > $cap * 0.05) {
				$widths[] = $w;
			}
		}
		$widths[] = $cap;
		$widths = array_values(array_unique($widths));
		sort($widths);
		$base['width'] = $cap;
		$base['height'] = Crop::heightFor($cap, $rect);

		// WordPress files of the same aspect (uncropped only)
		if ($full) {
			$existing = [['url' => (string) $att['url'], 'w' => $W]];
			$dir = dirname((string) $att['url']);
			foreach ((array) ($att['meta']['sizes'] ?? []) as $size) {
				$sw = (int) ($size['width'] ?? 0);
				$sh = (int) ($size['height'] ?? 0);
				if ($sw < 1 || $sh < 1 || ($size['mime-type'] ?? $mime) !== $mime || empty($size['file']) || abs($sw / $sh - $W / $H) > 0.01) {
					continue;
				}
				$existing[] = ['url' => $dir . '/' . rawurlencode((string) $size['file']), 'w' => $sw];
			}
			usort($existing, static fn (array $a, array $b): int => $a['w'] <=> $b['w']);
			$base['existing'] = $existing;
		}

		if ($format === 'original') {
			return $base;
		}
		$src = $this->derivatives->source($att);
		if ($src === false) {
			return $base;   // the file is not on this server's disk: WordPress files only
		}

		$fallbackMime = match ($format) {
			'avif', 'webp', 'jpeg', 'png' => self::FORMAT_MIME[$format],
			default => $mime === 'image/avif' ? 'image/webp' : $mime,
		};
		if (!$this->derivatives->supports($fallbackMime)) {
			$fallbackMime = $this->derivatives->supports($mime) ? $mime : '';
		}
		$modern = [];
		if ($format === 'auto') {
			foreach ((array) $s['formats'] as $f) {
				$m = self::MODERN[$f] ?? null;
				if ($m !== null && $m !== $fallbackMime && $this->derivatives->supports($m)) {
					$modern[] = $m;
				}
			}
		}
		$quality = static function (string $m) use ($ref, $s): int {
			if (isset($ref['quality']) && is_int($ref['quality'])) {
				return $ref['quality'];
			}
			$key = array_search($m, self::FORMAT_MIME, true);
			return (int) ($s['quality'][$key] ?? 82);
		};
		foreach ($modern as $m) {
			$cands = [];
			foreach ($widths as $w) {
				$cands[] = $this->derivatives->spec((int) $att['id'], $src['fp'], $rect, $w, Crop::heightFor($w, $rect), $m, $quality($m));
			}
			$base['modern'][] = ['mime' => $m, 'cands' => $cands];
		}
		if ($fallbackMime !== '') {
			$base['fallback']['mime'] = $fallbackMime;
			foreach ($widths as $w) {
				if ($full && $w === $W && $fallbackMime === $mime && !isset($ref['quality'])) {
					continue;   // the original itself (in existing)
				}
				$base['fallback']['cands'][] = $this->derivatives->spec((int) $att['id'], $src['fp'], $rect, $w, Crop::heightFor($w, $rect), $fallbackMime, $quality($fallbackMime));
			}
		}
		return $base;
	}

	/**
	 * Srcsets from what exists.
	 *
	 * @param array<string, bool> $have
	 * @return array{modern: array<string, string>, srcset: string, src: string, mime: string, css_crop: bool, largest: array<string, string>}
	 */
	private function build(array $v, array $have): array
	{
		$modern = [];
		$largest = [];
		foreach ($v['modern'] as $m) {
			$ok = array_values(array_filter($m['cands'], static fn (array $c): bool => !empty($have[$c['key']])));
			if ($ok !== []) {
				$modern[$m['mime']] = self::srcset(array_map(static fn (array $c): array => ['url' => $c['url'], 'w' => $c['w']], $ok));
				$largest[$m['mime']] = $ok[count($ok) - 1]['url'];
			}
		}
		$fbMime = (string) $v['fallback']['mime'];
		$cands = [];
		foreach ($v['fallback']['cands'] as $c) {
			if (!empty($have[$c['key']])) {
				$cands[$c['w']] = ['url' => $c['url'], 'w' => $c['w'], 'derived' => true];
			}
		}
		$cssCrop = false;
		$cap = (int) ($v['width'] ?? 0);
		if ($v['full']) {
			// WordPress files (original format) join only a list of the same format
			if ($cands === [] || $fbMime === $v['mime']) {
				foreach ($v['existing'] as $e) {
					$near = false;
					foreach (array_keys($cands) as $w) {
						$near = $near || abs($w - $e['w']) <= max(1, $e['w'] * 0.05);
					}
					if (!$near && ($cap === 0 || $e['w'] <= $cap)) {
						$cands[$e['w']] = $e + ['derived' => false];
					}
				}
				if ($cands === [] && $v['existing'] !== []) {
					$cands[$v['existing'][0]['w']] = $v['existing'][0] + ['derived' => false];   // all are over the cap: the smallest
				}
			}
		} elseif ($cands === []) {
			$cssCrop = true;   // cropped derivatives not made yet: the original, cropped by CSS
		}
		ksort($cands);
		$list = array_values($cands);
		if ($list === []) {
			$list = [['url' => $v['original']['url'], 'w' => (int) $v['original']['w'], 'derived' => false]];
		}
		$allDerived = !in_array(false, array_column($list, 'derived'), true);
		return [
			'modern' => $modern,
			'srcset' => count($list) > 1 ? self::srcset($list) : '',
			'src' => $list[count($list) - 1]['url'],
			'mime' => $allDerived ? $fbMime : (string) $v['mime'],
			'css_crop' => $cssCrop,
			'largest' => $largest,
		];
	}

	private function preload(array $built, ?string $media, string $sizes): array
	{
		foreach ($built['modern'] as $mime => $srcset) {
			return ['href' => $built['largest'][$mime], 'imagesrcset' => $srcset, 'imagesizes' => self::preloadSizes($sizes), 'type' => $mime, 'media' => $media];
		}
		return ['href' => $built['src'], 'imagesrcset' => $built['srcset'] !== '' ? $built['srcset'] : null, 'imagesizes' => $built['srcset'] !== '' ? self::preloadSizes($sizes) : null, 'type' => $built['mime'], 'media' => $media];
	}

	/** "auto" is meaningful only for lazy images; a preload needs a real sizes list. */
	private static function preloadSizes(string $sizes): string
	{
		$s = trim((string) preg_replace('/^auto\s*,\s*/i', '', $sizes));
		return $s === '' || strtolower($s) === 'auto' ? '100vw' : $s;
	}

	private function source(string $srcset, string $mime, ?string $media, string $sizes, ?int $w, ?int $h, ?string $single = null): string
	{
		if ($srcset === '' && $single === null) {
			return '';
		}
		$a = [];
		if ($media !== null) {
			$a['media'] = $media;
		}
		if ($mime !== '') {
			$a['type'] = $mime;
		}
		$a['srcset'] = $srcset !== '' ? $srcset : self::url((string) $single);
		if ($srcset !== '') {
			$a['sizes'] = $sizes;
		}
		if ($w !== null && $h !== null) {
			$a['width'] = (string) $w;
			$a['height'] = (string) $h;
		}
		return '<source' . self::attrs($a) . '>';
	}

	/** @param list<array{url: string, w: int}> $list */
	private static function srcset(array $list): string
	{
		return implode(', ', array_map(static fn (array $c): string => self::url($c['url']) . ' ' . (int) $c['w'] . 'w', $list));
	}

	/** URL safe inside srcset: non-ASCII, spaces and commas percent-encoded (path part). */
	public static function url(string $url): string
	{
		return (string) preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+;=%]/', static fn (array $m): string => rawurlencode($m[0]), $url);
	}

	private static function attrs(array $attrs): string
	{
		$out = '';
		foreach ($attrs as $name => $value) {
			$value = in_array($name, ['src'], true) ? self::url((string) $value) : (string) $value;
			$out .= ' ' . $name . '="' . esc_attr($value) . '"';
		}
		return $out;
	}

	private static function classes(string $class): string
	{
		$parts = preg_split('/\s+/', trim($class)) ?: [];
		return implode(' ', array_filter($parts, static fn (string $c): bool => preg_match('/^[A-Za-z_-][A-Za-z0-9_-]{0,100}$/D', $c) === 1));
	}

	private static function num(float $v): string
	{
		return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
	}
}
