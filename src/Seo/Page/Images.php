<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Page;

use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;

/**
 * Absolute image URLs for og:image, twitter:image, JSON-LD ImageObject and the sitemap: a media reference
 * ({attachment, crop, focal, alt…}) goes to the media module (MediaServiceInterface::imageUrl — a variant of the
 * image), an absolute http(s) URL or a site path is made absolute and taken as is.
 */
final class Images
{
	private const CACHE_MAX = 1000;

	/** @var array<string, ?array> */
	private array $cache = [];

	public function __construct(private readonly ?MediaServiceInterface $media = null)
	{
	}

	/**
	 * @param array{width?: int, height?: int, aspect?: string, format?: string} $variant
	 * @return array{url: string, width: ?int, height: ?int, mime: ?string, alt: string, pending: bool, attachment: ?int}|null
	 */
	public function resolve(mixed $ref, array $variant = []): ?array
	{
		if (is_string($ref)) {
			$abs = Urls::absolute($ref);
			return $abs === null ? null : ['url' => $abs, 'width' => null, 'height' => null, 'mime' => null, 'alt' => '', 'pending' => false, 'attachment' => null];
		}
		if (!is_array($ref) || !isset($ref['attachment']) || !(is_int($ref['attachment']) || (is_string($ref['attachment']) && ctype_digit($ref['attachment'])))) {
			return null;
		}
		$ref['attachment'] = (int) $ref['attachment'];
		$key = md5((string) json_encode([$ref, $variant]));
		if (array_key_exists($key, $this->cache)) {
			return $this->cache[$key];
		}
		if (count($this->cache) >= self::CACHE_MAX) {
			$this->cache = [];   // a long sitemap rebuild must not grow it without bound
		}
		$out = null;
		if ($this->media !== null) {
			try {
				$r = $this->media->imageUrl($ref, $variant);
				if (is_array($r) && is_string($r['url'] ?? null) && $r['url'] !== '') {
					$out = [
						'url' => (string) (Urls::absolute($r['url']) ?? $r['url']),
						'width' => isset($r['width']) && is_int($r['width']) ? $r['width'] : null,
						'height' => isset($r['height']) && is_int($r['height']) ? $r['height'] : null,
						'mime' => is_string($r['mime'] ?? null) ? $r['mime'] : null,
						'alt' => is_string($r['alt'] ?? null) ? $r['alt'] : '',
						'pending' => ($r['pending'] ?? false) === true,
						'attachment' => $ref['attachment'],
					];
				}
			} catch (\Throwable $e) {
				error_log('[ai-agent-wp-landing-builder] seo image ' . $ref['attachment'] . ': ' . $e->getMessage());
				$out = null;
			}
		}
		if ($out !== null) {
			if (($ref['decorative'] ?? false) === true) {
				$out['alt'] = '';
			} elseif (is_string($ref['alt'] ?? null) && $ref['alt'] !== '') {
				$out['alt'] = $ref['alt'];
			}
		}
		return $this->cache[$key] = $out;
	}

	/** Absolute URL of the file of an attachment as it is (a video, a document), or null. */
	public function file(mixed $ref): ?string
	{
		$id = is_array($ref) ? ($ref['attachment'] ?? null) : $ref;
		if ($this->media === null || !(is_int($id) || (is_string($id) && ctype_digit($id)))) {
			return null;
		}
		try {
			$a = $this->media->attachment((int) $id);
		} catch (\Throwable) {
			return null;
		}
		return is_string($a['url'] ?? null) && $a['url'] !== '' ? Urls::absolute($a['url']) : null;
	}
}
