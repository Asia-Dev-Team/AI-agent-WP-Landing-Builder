<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService;
use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Wrapper of embedded players and maps: node element with aspect-ratio class, optional caption. */
final class EmbedRender
{
	public static function aspectClass(string $aspect): string
	{
		return $aspect === 'auto' ? 'trl-ar-auto' : 'trl-ar-' . str_replace('/', '-', $aspect);
	}

	public static function wrap(Kit $kit, array $node, RenderContext $ctx, string $inner, string $aspect, string $captionHtml = '', array $extraClasses = []): string
	{
		$kit->useFeature($ctx, 'embed');
		if ($captionHtml !== '') {
			$box = '<div class="trl-embed ' . self::aspectClass($aspect) . '">' . $inner . '</div>';
			return $kit->element($node, $ctx, 'figure', $box . '<figcaption>' . $captionHtml . '</figcaption>', [], ['trl-embed-figure', ...$extraClasses]);
		}
		return $kit->element($node, $ctx, 'div', $inner, [], ['trl-embed', self::aspectClass($aspect), ...$extraClasses]);
	}

	public static function caption(array $content): string
	{
		return is_string($content['caption'] ?? null) && $content['caption'] !== '' ? Html::textWithBreaks($content['caption']) : '';
	}

	public static function aspect(array $props, string $fallback): string
	{
		return in_array($props['aspect_ratio'] ?? null, EmbedService::ASPECTS, true) ? $props['aspect_ratio'] : $fallback;
	}

	/** @return list<array> Errors::item() when the address is not an allowed source */
	public static function checkUrl(Kit $kit, mixed $url, string $path, string $nodeId, ?string $kind): array
	{
		if (!is_string($url) || $url === '') {
			return [];
		}
		$m = $kit->embed->match($url);
		if ($m === null || ($kind !== null && $m['kind'] !== $kind)) {
			return [Errors::item('trl_components_embed_not_allowed', 'Embedding from this address is not allowed. Allowed sources: ' . implode(', ', $kit->embed->providerIds($kind)) . ' (more — components.embed_providers_extra).', $path, $nodeId, 'source_not_allowed', $kit->embed->providerIds($kind))];
		}
		return [];
	}
}
