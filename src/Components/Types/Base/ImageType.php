<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Image from the media library: <img>/<picture> by the media module (srcset, formats, LCP
 * priority, per-usage alt); with a caption — <figure> + <figcaption>.
 */
final class ImageType extends AbstractType
{
	public function id(): string
	{
		return 'image';
	}

	protected function title(): string
	{
		return 'Image';
	}

	protected function description(): string
	{
		return 'Image of the media library (content.media — media reference with per-usage alt). content.caption makes a <figure>. props: decorative (alt="" — hidden from screen readers), priority (main image: eager + fetchpriority=high), loading, sizes.';
	}

	public function tags(): array
	{
		return ['img', 'figure'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function renderedTag(array $node): string
	{
		$c = self::content($node);
		return ((string) ($c['caption'] ?? '') !== '' || (string) ($c['caption_html'] ?? '') !== '' || parent::renderedTag($node) === 'figure') ? 'figure' : 'img';
	}

	public function interactive(array $node): bool
	{
		return false;
	}

	public function contentSchema(): array
	{
		return self::obj([
			'media' => $this->mediaRef(),
			'alt' => self::text('Alternative text for this usage (overrides the media reference / library alt).', 2000),
			'caption' => self::text('Visible caption (figcaption).', 5000),
			'caption_html' => self::html('Caption as inline safe HTML.'),
		], ['media']);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'decorative' => ['type' => 'boolean', 'description' => 'Purely decorative: alt="".'],
			'priority' => ['type' => 'boolean', 'description' => 'Main (LCP) image: loading=eager, fetchpriority=high, preload.'],
			'loading' => ['enum' => ['lazy', 'eager']],
			'sizes' => ['type' => 'string', 'maxLength' => 500, 'description' => 'sizes attribute for srcset.'],
		]);
	}

	public function a11y(): array
	{
		return ['Informative images need alt (per usage); decorative ones get alt="".', 'Width and height are always printed (no layout shift).'];
	}

	public function example(): array
	{
		return ['type' => 'image', 'content' => ['media' => ['attachment' => 123, 'alt' => 'City bikes at the station'], 'caption' => 'The downtown station'], 'props' => ['priority' => true]];
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		$c = self::content($node);
		$p = self::props($node);
		$ref = is_array($c['media'] ?? null) ? $c['media'] : [];
		$decorative = ($p['decorative'] ?? $ref['decorative'] ?? false) === true;
		$alt = (string) ($c['alt'] ?? $ref['alt'] ?? '');
		if (!$decorative && $alt === '' && !$ctx->hasService(\AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface::class)) {
			return [Issues::warning('trl_components_missing_alt', 'Image has no alt text for this usage (set content.alt, or props.decorative for a purely decorative image).', $path . '/content/alt', self::nodeId($node))];
		}
		return [];
	}

	/** Media reference with the usage overrides of the node applied. */
	public static function ref(array $node): array
	{
		$c = self::content($node);
		$p = self::props($node);
		$ref = is_array($c['media'] ?? null) ? $c['media'] : [];
		if (is_string($c['alt'] ?? null)) {
			$ref['alt'] = $c['alt'];
		}
		foreach (['decorative', 'priority', 'loading', 'sizes'] as $k) {
			if (array_key_exists($k, $p)) {
				$ref[$k] = $p[$k];
			}
		}
		return $ref;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$id = self::nodeId($node);
		$c = self::content($node);
		$ref = self::ref($node);
		$options = ['path' => '/tree/nodes/' . $id . '/content/media', 'priority' => ($ref['priority'] ?? false) === true];
		if ($this->renderedTag($node) !== 'figure') {
			return $this->kit->media($ref, $options + $this->kit->mediaAttrs($node, $ctx), $ctx);
		}
		$img = $this->kit->media($ref, $options + ['class' => 'trl-image__img'], $ctx);
		$caption = is_string($c['caption_html'] ?? null) && $c['caption_html'] !== ''
			? $this->kit->html->clean($c['caption_html'], HtmlSanitizer::INLINE)
			: \AsiaDevTeam\LandingBuilder\Components\Html::textWithBreaks((string) ($c['caption'] ?? ''));
		return $this->kit->element($node, $ctx, 'figure', $img . ($caption !== '' ? '<figcaption>' . $caption . '</figcaption>' : ''));
	}
}
