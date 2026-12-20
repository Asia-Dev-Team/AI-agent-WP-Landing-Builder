<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Identity;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;

/**
 * <head> of the landing's own visual identity: favicon (.ico/.png/.svg), Apple touch icon,
 * icons of other sizes, theme-color (also per color scheme), color-scheme, web app manifest. Nothing
 * comes from the site theme (wp_head() is not called on landings). Without an own favicon the module
 * outputs an empty icon by default (style.favicon_fallback = "empty"), so browsers do not show the
 * site's /favicon.ico on the landing; "site" leaves the browser default.
 */
final class IdentityHead implements HeadContributorInterface
{
	public function __construct(private readonly Container $c)
	{
	}

	public function head(ComputedState $state, RenderContext $ctx): array
	{
		$identity = is_array($state->doc['identity'] ?? null) ? $state->doc['identity'] : [];
		$tags = [];
		$hasIcon = false;

		if (is_array($identity['favicon'] ?? null)) {
			$a = $this->attachment($identity['favicon'], '/identity/favicon', $ctx);
			if ($a !== null) {
				$attrs = ['type' => self::iconType($a)];
				if (($attrs['type'] ?? '') === 'image/svg+xml') {
					$attrs['sizes'] = 'any';
				}
				$tags[] = HeadTag::link('icon', $a['url'], array_filter($attrs), 'link:icon:favicon', 40);
				$hasIcon = true;
			}
		}
		if (is_array($identity['apple_touch_icon'] ?? null)) {
			$a = $this->attachment($identity['apple_touch_icon'], '/identity/apple_touch_icon', $ctx);
			if ($a !== null) {
				$tags[] = HeadTag::link('apple-touch-icon', $a['url'], ['sizes' => '180x180'], 'link:apple-touch-icon:180x180', 41);
			}
		}
		foreach ((array) ($identity['icons'] ?? []) as $k => $icon) {
			if (!is_array($icon) || ($icon['in_head'] ?? true) === false) {
				continue;
			}
			$a = $this->attachment($icon, '/identity/icons/' . $k, $ctx);
			if ($a === null) {
				continue;
			}
			$rel = ($icon['rel'] ?? 'icon') === 'apple-touch-icon' ? 'apple-touch-icon' : 'icon';
			$sizes = is_string($icon['sizes'] ?? null) ? $icon['sizes'] : ((($a['width'] ?? 0) > 0 && ($a['height'] ?? 0) > 0) ? $a['width'] . 'x' . $a['height'] : null);
			$attrs = ['sizes' => $sizes];
			if ($rel === 'icon') {
				$attrs['type'] = is_string($icon['type'] ?? null) ? $icon['type'] : self::iconType($a);
				$hasIcon = true;
			}
			$tags[] = HeadTag::link($rel, $a['url'], array_filter($attrs), 'link:' . $rel . ':' . ($sizes ?? (string) $k), 42);
		}
		if (!$hasIcon && $this->default('style.favicon_fallback', $ctx) === 'empty') {
			$tags[] = HeadTag::link('icon', 'data:image/x-icon;base64,', [], 'link:icon:favicon', 40);
		}

		$theme = $identity['theme_color'] ?? null;
		if (is_string($theme) && $theme !== '') {
			$tags[] = HeadTag::meta('theme-color', $theme, 'name', 31);
		} elseif (is_array($theme)) {
			foreach ($theme as $t) {
				if (is_array($t) && is_string($t['color'] ?? null)) {
					$media = is_string($t['media'] ?? null) ? $t['media'] : null;
					$tags[] = new HeadTag('meta', ['name' => 'theme-color', 'content' => $t['color'], 'media' => $media], null, 'meta:name=theme-color' . ($media === null ? '' : ':' . $media), 31);
				}
			}
		}
		if (is_string($identity['color_scheme'] ?? null)) {
			$tags[] = HeadTag::meta('color-scheme', $identity['color_scheme'], 'name', 31);
		}

		$manifest = Manifest::build($state, $ctx->options->publicUrl, fn (int $id): ?array => $this->media($id));
		if ($manifest !== null) {
			$json = Manifest::json($manifest);
			$href = Manifest::dataUrl($json);
			if ($ctx->mode() === RenderContext::PUBLIC && $ctx->options->landingId !== null) {
				try {
					$href = Manifest::write($this->c->get(AssetStore::class), $ctx->options->landingId, $json);
				} catch (TrlException $e) {
					$ctx->addIssue(Issues::warning('trl_style_asset_write', 'Manifest file could not be written, inlined as data: URL: ' . $e->getMessage(), '/identity/manifest'));
				}
			}
			$tags[] = HeadTag::link('manifest', $href, [], 'link:manifest', 43);
		}
		return $tags;
	}

	/** @return array{url:string, mime:?string, width:?int, height:?int}|null */
	private function attachment(array $ref, string $path, RenderContext $ctx): ?array
	{
		$id = $ref['attachment'] ?? null;
		if (!is_int($id) || $id < 1) {
			return null;
		}
		$ctx->addDependency('media', (string) $id, null, $path);
		$a = $this->media($id);
		if ($a === null) {
			$ctx->addIssue(Issues::warning('trl_identity_media_missing', "Attachment {$id} not found: the icon is not output.", $path . '/attachment'));
		}
		return $a;
	}

	/** @return array{url:string, mime:?string, width:?int, height:?int}|null */
	public function media(int $id): ?array
	{
		if ($this->c->has(MediaServiceInterface::class)) {
			$a = $this->c->get(MediaServiceInterface::class)->attachment($id);
			if (!is_array($a) || !is_string($a['url'] ?? null)) {
				return null;
			}
			return ['url' => $a['url'], 'mime' => isset($a['mime']) ? (string) $a['mime'] : null, 'width' => isset($a['width']) ? (int) $a['width'] : null, 'height' => isset($a['height']) ? (int) $a['height'] : null];
		}
		if (!function_exists('wp_get_attachment_url')) {
			return null;
		}
		$url = wp_get_attachment_url($id);
		if (!is_string($url) || $url === '') {
			return null;
		}
		$meta = function_exists('wp_get_attachment_metadata') ? wp_get_attachment_metadata($id) : null;
		return [
			'url' => $url,
			'mime' => function_exists('get_post_mime_type') ? (get_post_mime_type($id) ?: null) : null,
			'width' => is_array($meta) && isset($meta['width']) ? (int) $meta['width'] : null,
			'height' => is_array($meta) && isset($meta['height']) ? (int) $meta['height'] : null,
		];
	}

	private static function iconType(array $a): ?string
	{
		$mime = $a['mime'] ?? null;
		if ($mime === 'image/vnd.microsoft.icon') {
			return 'image/x-icon';
		}
		if (is_string($mime) && $mime !== '') {
			return $mime;
		}
		return match (strtolower(pathinfo((string) parse_url($a['url'], PHP_URL_PATH), PATHINFO_EXTENSION))) {
			'ico' => 'image/x-icon',
			'svg' => 'image/svg+xml',
			'png' => 'image/png',
			'webp' => 'image/webp',
			default => null,
		};
	}

	private function default(string $key, RenderContext $ctx): mixed
	{
		$snap = $ctx->options->snapshot['resolved_context']['defaults'] ?? null;
		if (is_array($snap) && array_key_exists($key, $snap)) {
			return $snap[$key];
		}
		return $this->c->get(Defaults::class)->get($key);
	}
}
