<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Embedded material of an allowed source (video, map, extra providers), by address. */
final class EmbedType extends AbstractType
{
	public function id(): string
	{
		return 'embed';
	}

	protected function title(): string
	{
		return 'Embed';
	}

	protected function description(): string
	{
		return 'Embedded material by address (content.url) of an allowed source: built-in YouTube, Vimeo, Rutube, VK Video, Google Maps, Yandex Maps, OpenStreetMap and extra providers from components.embed_providers_extra. Video sources use the facade by default. Any other address is rejected on save.';
	}

	public function tags(): array
	{
		return ['div', 'figure'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function interactive(array $node): bool
	{
		return true;
	}

	public function renderedTag(array $node): string
	{
		return EmbedRender::caption(self::content($node)) !== '' ? 'figure' : 'div';
	}

	public function contentSchema(): array
	{
		return self::obj([
			'url' => self::url('Address on an allowed source.'),
			'title' => self::text('Title of the embedded material (iframe title).', 500),
			'caption' => self::text('Visible caption.', 5000),
		], ['url']);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'facade' => ['type' => 'boolean', 'description' => 'Load on click (default: video sources — components.video_facade, others — false).'],
			'aspect_ratio' => ['enum' => \AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService::ASPECTS],
		]);
	}

	public function behavior(): ?string
	{
		return 'embed';
	}

	public function example(): array
	{
		return ['type' => 'embed', 'content' => ['url' => 'https://rutube.ru/video/0123456789abcdef0123456789abcdef/', 'title' => 'Bike rental review']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		return EmbedRender::checkUrl($this->kit, self::content($node)['url'] ?? null, $path . '/content/url', self::nodeId($node), null);
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		if ((string) (self::content($node)['title'] ?? '') === '') {
			return [Issues::warning('trl_components_missing_title', 'Embed has no content.title: the frame is announced without a name.', $path . '/content/title', self::nodeId($node))];
		}
		return [];
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$p = self::props($node);
		$id = self::nodeId($node);
		$m = is_string($c['url'] ?? null) ? $this->kit->embed->match($c['url']) : null;
		if ($m === null) {
			$this->kit->issue($ctx, Issues::error('trl_components_embed_not_allowed', 'Embed source is not allowed; nothing rendered.', "/tree/nodes/{$id}/content/url", $id));
			return '';
		}
		$title = is_string($c['title'] ?? null) && $c['title'] !== '' ? $c['title'] : $this->kit->t($ctx, $m['kind'] === 'map' ? 'map' : 'video');
		$facadeDefault = $m['kind'] === 'video' ? $this->kit->nodeSetting($node, $ctx, 'components.video_facade', true) : false;
		if (($p['facade'] ?? $facadeDefault) === true) {
			$this->kit->useBehavior($ctx, 'embed');
			$label = $m['kind'] === 'map' ? $this->kit->t($ctx, 'show_map', $title) : $this->kit->t($ctx, 'play_video', $title);
			$inner = $this->kit->embed->facade($m, $title, $label, null);
		} else {
			$inner = $this->kit->embed->iframe($m, $title);
		}
		return EmbedRender::wrap($this->kit, $node, $ctx, $inner, EmbedRender::aspect($p, $m['aspect']), EmbedRender::caption($c));
	}
}
