<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * MediaServiceInterface (container id) — what other modules use: attachment data, the HTML of a media
 * reference (components), absolute URLs of image variants for social networks and structured data
 * (SEO: og:image, twitter:image, JSON-LD ImageObject; icons and manifest). Also the entity shape of the
 * media API.
 */
final class MediaService implements MediaServiceInterface
{
	/** @var array<int, ?array> */
	private array $atts = [];

	/** @var array<int, ?array> */
	private array $rows = [];

	/** @var array<int, true> render contexts already primed */
	private array $primed = [];

	/** @param \Closure(): array $settings */
	public function __construct(
		private readonly LibraryInterface $library,
		private readonly MetaStore $store,
		private readonly Derivatives $derivatives,
		private readonly ImageRenderer $renderer,
		private readonly \Closure $settings,
		private readonly ?\Closure $uploader = null,
	) {
		// rows of trl_media_meta written by a rolled-back operation must not stay cached
		if (function_exists('add_action')) {
			add_action(Hooks::CACHE_RESET, function (): void {
				$this->rows = [];
				$this->atts = [];
			});
		}
	}

	public function attachment(int $id): ?array
	{
		$att = $this->att($id);
		return $att === null ? null : $this->present($att, $this->row($id), $this->store->projects($id), null, false);
	}

	public function findBySha256(string $sha256): ?int
	{
		foreach ($this->store->findBySha(strtolower($sha256)) as $id) {
			if ($this->att($id) !== null) {
				return $id;
			}
		}
		return null;
	}

	public function importFile(string $bytes, string $filename, array $fields): int
	{
		if ($this->uploader === null) {
			throw new TrlException('trl_internal', 'The media uploader is not available.');
		}
		$r = ($this->uploader)()->upload(['bytes' => $bytes, 'name' => $filename], ['dedupe' => true] + $fields, false);
		if (!is_int($r['id'] ?? null) || $r['id'] <= 0) {
			throw TrlException::of('trl_validation_failed', 'The file was not stored.', '/filename', $filename, 'not_stored');
		}
		$this->forget($r['id']);
		return $r['id'];
	}

	public function bindProject(int $id, string $projectId): void
	{
		$this->store->bind($id, $projectId);
	}

	public function imageHtml(array $ref, array $options, RenderContext $ctx): string
	{
		$this->primeFrom($ctx);
		$path = (string) ($options['path'] ?? '');
		$r = $this->renderer->render(
			$ref,
			$options,
			fn (int $id): ?array => $this->att($id),
			fn (int $id): ?array => $this->row($id)['focal'] ?? null,
			$this->derivatives->requestDeadline(),
		);
		foreach ($r['attachments'] as $id) {
			$ctx->addDependency('media', (string) $id, null, $path);
		}
		foreach ($r['issues'] as $i) {
			$ctx->addIssue(Issues::make((string) $i['level'], (string) $i['code'], (string) $i['message'], (string) ($i['path'] ?? $path), isset($ref['attachment']) ? (string) $ref['attachment'] : null));
		}
		if ($r['priority']) {
			$n = (int) $ctx->get('media.priority_count', 0) + 1;
			$ctx->put('media.priority_count', $n);
			if ($n <= (int) ($this->settings)()['max_preloads'] && $r['preload'] !== []) {
				$ctx->put('lcp_image', [...(array) $ctx->get('lcp_image', []), ...$r['preload']]);
			}
			if ($n === 2) {
				$ctx->addIssue(Issues::warning('trl_media_priority_multiple', 'More than one image is marked priority (LCP): only the first ' . (int) ($this->settings)()['max_preloads'] . ' get a preload; keep priority for the main image.', $path));
			}
		}
		return $r['html'];
	}

	/**
	 * Absolute URL of an image variant — for og:image, twitter:image, JSON-LD ImageObject, icons and the
	 * manifest. The derivative is made within this request's budget; until it exists the original is
	 * returned (derivative = false, pending = true).
	 *
	 * @param array|int $ref media reference or attachment ID
	 * @param array{width?: int, height?: int, aspect?: string, format?: string, quality?: int} $variant
	 *        width/height — output size (both — exact box, cropped around the focal point); aspect "W:H";
	 *        format jpeg|png|webp|avif|original (default: the original format; JPEG for WebP/AVIF originals)
	 * @return array{attachment: int, url: string, width: ?int, height: ?int, mime: string, alt: string, derivative: bool, pending: bool}|null
	 */
	public function imageUrl(array|int $ref, array $variant = []): ?array
	{
		$ref = is_int($ref) ? ['attachment' => $ref] : $ref;
		if (!MediaRef::isRef($ref)) {
			return null;
		}
		$att = $this->att($ref['attachment']);
		if ($att === null) {
			return null;
		}
		$alt = (bool) ($ref['decorative'] ?? false) ? '' : (array_key_exists('alt', $ref) && is_string($ref['alt']) ? $ref['alt'] : (string) $att['alt']);
		$W = (int) ($att['meta']['width'] ?? 0);
		$H = (int) ($att['meta']['height'] ?? 0);
		$original = ['attachment' => (int) $att['id'], 'url' => ImageRenderer::url(self::absolute((string) $att['url'])), 'width' => $W ?: null, 'height' => $H ?: null, 'mime' => (string) $att['mime'], 'alt' => $alt, 'derivative' => false, 'pending' => false];
		$src = $this->derivatives->source($att);
		$format = (string) ($variant['format'] ?? '');
		if ($src === false || $format === 'original') {
			return $original;
		}
		$crop = is_array($ref['crop'] ?? null) ? $ref['crop'] : [];
		$vw = isset($variant['width']) && is_int($variant['width']) && $variant['width'] > 0 ? $variant['width'] : null;
		$vh = isset($variant['height']) && is_int($variant['height']) && $variant['height'] > 0 ? $variant['height'] : null;
		if ($vw !== null && $vh !== null) {
			$crop['aspect'] = $vw . ':' . $vh;
		} elseif (isset($variant['aspect']) && MediaRef::aspect($variant['aspect']) !== null) {
			$crop['aspect'] = (string) $variant['aspect'];
		}
		$focal = MediaRef::focal($ref['focal'] ?? null) ?? ($this->row((int) $att['id'])['focal'] ?? null);
		$rect = Crop::rect($W, $H, $crop === [] ? null : $crop, $focal);
		$w = $vw ?? ($vh !== null ? (int) round($vh * $rect[2] / max(1, $rect[3])) : $rect[2]);
		$w = max(1, min($w, $rect[2]));
		$h = Crop::heightFor($w, $rect);
		$mime = match ($format) {
			'jpeg' => 'image/jpeg',
			'png' => 'image/png',
			'webp' => 'image/webp',
			'avif' => 'image/avif',
			default => in_array($att['mime'], ['image/jpeg', 'image/png'], true) ? (string) $att['mime'] : 'image/jpeg',
		};
		if (!$this->derivatives->supports($mime)) {
			return $original;
		}
		if (Crop::isFull($rect, $W, $H) && $w === $W && $mime === $att['mime'] && !isset($variant['quality'])) {
			return $original;
		}
		$s = ($this->settings)();
		$q = isset($variant['quality']) && is_int($variant['quality']) ? $variant['quality'] : (int) ($s['quality'][array_search($mime, ['jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'avif' => 'image/avif', 'png' => 'image/png'], true)] ?? 82);
		$spec = $this->derivatives->spec((int) $att['id'], $src['fp'], $rect, $w, $h, $mime, $q);
		$have = $this->derivatives->ensure([$spec], $this->derivatives->requestDeadline());
		if (empty($have[$spec['key']])) {
			return ['pending' => true] + $original;
		}
		return ['attachment' => (int) $att['id'], 'url' => self::absolute($spec['url']), 'width' => $w, 'height' => $h, 'mime' => $mime, 'alt' => $alt, 'derivative' => true, 'pending' => false];
	}

	/**
	 * Entity of the media API.
	 *
	 * @param list<string> $projects
	 * @param array{landings: int, versions: int}|null $counts
	 */
	public function present(array $att, ?array $row, array $projects, ?array $counts, bool $withDerivatives): array
	{
		$id = (int) $att['id'];
		$kind = FileSniffer::kindOfMime((string) $att['mime']);
		$group = FileSniffer::group($kind);
		$meta = (array) $att['meta'];
		$name = (string) ($att['title'] !== '' ? $att['title'] : basename((string) $att['file']));
		$sizes = [];
		$dir = dirname((string) $att['url']);
		foreach ((array) ($meta['sizes'] ?? []) as $sizeName => $size) {
			if (!empty($size['file'])) {
				$sizes[] = ['name' => (string) $sizeName, 'url' => $dir . '/' . rawurlencode((string) $size['file']), 'width' => (int) ($size['width'] ?? 0), 'height' => (int) ($size['height'] ?? 0), 'mime' => (string) ($size['mime-type'] ?? $att['mime'])];
			}
		}
		$index = (array) ($row['derivatives'] ?? []);
		$out = [
			'id' => $id,
			'title' => $name . ' · ' . $id,
			'revision' => (int) ($row['revision'] ?? 0),
			'kind' => match ($group) { 'raster' => 'image', 'svg' => 'svg', 'icon' => 'icon', 'video' => 'video', 'document' => 'document', default => 'other' },
			'mime' => (string) $att['mime'],
			'url' => self::absolute((string) $att['url']),
			'file' => (string) $att['file'],
			'filename' => basename((string) $att['file']),
			'original_name' => (string) ($row['original_name'] ?? ''),
			'width' => isset($meta['width']) ? (int) $meta['width'] : null,
			'height' => isset($meta['height']) ? (int) $meta['height'] : null,
			'bytes' => isset($meta['filesize']) ? (int) $meta['filesize'] : (($att['path'] !== '' && is_file((string) $att['path'])) ? (int) filesize((string) $att['path']) : null),
			'fields' => ['alt' => (string) $att['alt'], 'title' => (string) $att['title'], 'caption' => (string) $att['caption'], 'description' => (string) $att['description']],
			'focal' => isset($row['focal']) ? ['x' => $row['focal'][0], 'y' => $row['focal'][1]] : null,
			'owned' => (bool) ($row['owned'] ?? false),
			'external_id' => $row['external_id'] ?? null,
			'projects' => $projects,
			'sha256' => ($row['sha256'] ?? '') !== '' ? $row['sha256'] : null,
			'sizes' => $sizes,
			'original_image' => !empty($meta['original_image']) ? ['url' => $dir . '/' . rawurlencode((string) $meta['original_image'])] : null,
			'derivatives_summary' => [
				'total' => count($index),
				'ready' => count(array_filter($index, static fn (array $e): bool => ($e['status'] ?? '') === 'ready')),
				'pending' => count(array_filter($index, static fn (array $e): bool => ($e['status'] ?? '') === 'pending')),
				'failed' => count(array_filter($index, static fn (array $e): bool => ($e['status'] ?? '') === 'failed')),
			],
			'date' => self::iso((string) $att['date_gmt']),
			'modified' => self::iso((string) $att['modified_gmt']),
		];
		if ($counts !== null) {
			$out['usage'] = $counts;
		}
		if ($withDerivatives) {
			$out['derivatives'] = $this->derivatives->listFor($att, $index);
			$out['local_file'] = $att['path'] !== '' && is_file((string) $att['path']);
		}
		return $out;
	}

	/** Attachment with the per-request cache. */
	public function att(int $id): ?array
	{
		if (!array_key_exists($id, $this->atts)) {
			$this->atts[$id] = $this->library->get($id);
		}
		return $this->atts[$id];
	}

	/** trl_media_meta row with the per-request cache. */
	public function row(int $id): ?array
	{
		if (!array_key_exists($id, $this->rows)) {
			$this->rows[$id] = $this->store->get($id);
		}
		return $this->rows[$id];
	}

	/** Drop cached data of an attachment (after a change in this request). */
	public function forget(int $id): void
	{
		unset($this->atts[$id], $this->rows[$id]);
		$this->derivatives->forget($id);
	}

	/** Load every attachment the computed document uses in a few queries. @param list<int> $ids */
	public function prime(array $ids): void
	{
		$ids = array_values(array_filter(array_unique($ids), fn (int $i): bool => $i > 0 && !array_key_exists($i, $this->atts)));
		if ($ids === []) {
			return;
		}
		$this->library->prime($ids);
		$rows = $this->store->getMany($ids);
		foreach ($ids as $id) {
			$this->rows[$id] = $rows[$id] ?? null;
		}
	}

	private function primeFrom(RenderContext $ctx): void
	{
		$key = spl_object_id($ctx);
		if (isset($this->primed[$key])) {
			return;
		}
		$this->primed[$key] = true;
		$ids = [];
		foreach ($ctx->state->dependencies as $d) {
			if (($d['type'] ?? '') === 'media' && ctype_digit((string) $d['id'])) {
				$ids[] = (int) $d['id'];
			}
		}
		foreach (MediaRef::collect($ctx->state->doc['tree'] ?? []) as $r) {
			array_push($ids, ...MediaRef::attachments($r['ref']));
		}
		$this->prime($ids);
	}

	/** Absolute URL (uploads URLs are absolute already; a site-relative one gets the home URL). */
	public static function absolute(string $url): string
	{
		if ($url !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			return rtrim(home_url(), '/') . $url;
		}
		return $url;
	}

	private static function iso(string $gmt): ?string
	{
		return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $gmt) === 1 && $gmt !== '0000-00-00 00:00:00' ? str_replace(' ', 'T', $gmt) . 'Z' : null;
	}
}
