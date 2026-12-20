<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Map: Google Maps, Yandex Maps or OpenStreetMap by embed address or coordinates/address. */
final class MapType extends AbstractType
{
	public const PROVIDERS = ['google_maps', 'yandex_maps', 'osm'];

	public function id(): string
	{
		return 'map';
	}

	protected function title(): string
	{
		return 'Map';
	}

	protected function description(): string
	{
		return 'Map of an allowed provider: content.url (embed/share address of Google Maps, Yandex Maps, OpenStreetMap) or content.lat/lng (+zoom) or content.query (address) with content.provider. iframe with loading=lazy; props.facade — a "show map" button loads it on demand; a link "open map" is added (props.open_link).';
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
			'url' => self::url('Embed or share address of the map.'),
			'provider' => ['enum' => self::PROVIDERS, 'description' => 'Provider for coordinates/address (default — the first enabled).'],
			'lat' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90],
			'lng' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180],
			'zoom' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 19],
			'query' => self::text('Address or place name to search (Google, Yandex).', 500),
			'title' => self::text('Title of the map (iframe title).', 500),
			'caption' => self::text('Visible caption.', 5000),
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'facade' => ['type' => 'boolean', 'description' => 'Load the map only after a click (default false).'],
			'aspect_ratio' => ['enum' => \AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService::ASPECTS],
			'open_link' => ['type' => 'boolean', 'description' => 'Add a link "open map" on the provider site (default true).'],
		]);
	}

	public function behavior(): ?string
	{
		return 'embed';
	}

	public function example(): array
	{
		return ['type' => 'map', 'content' => ['provider' => 'google_maps', 'lat' => 40.7128, 'lng' => -74.006, 'zoom' => 15, 'title' => 'Bike station']];
	}

	/** Recognized map for a node, or null. */
	public function resolve(array $node): ?array
	{
		$c = self::content($node);
		if (is_string($c['url'] ?? null) && $c['url'] !== '') {
			$m = $this->kit->embed->match($c['url']);
			return $m !== null && $m['kind'] === 'map' ? $m : null;
		}
		$enabled = $this->kit->embed->providerIds('map');
		$provider = in_array($c['provider'] ?? null, $enabled, true) ? $c['provider'] : ($enabled[0] ?? null);
		if ($provider === null) {
			return null;
		}
		$lat = is_int($c['lat'] ?? null) || is_float($c['lat'] ?? null) ? (float) $c['lat'] : null;
		$lng = is_int($c['lng'] ?? null) || is_float($c['lng'] ?? null) ? (float) $c['lng'] : null;
		return $this->kit->embed->mapFromCoordinates($provider, $lat, $lng, is_int($c['zoom'] ?? null) ? $c['zoom'] : 14, is_string($c['query'] ?? null) ? $c['query'] : '');
	}

	public function check(array $node, string $path, array $doc): array
	{
		$c = self::content($node);
		if (is_string($c['url'] ?? null) && $c['url'] !== '') {
			return EmbedRender::checkUrl($this->kit, $c['url'], $path . '/content/url', self::nodeId($node), 'map');
		}
		if ($this->resolve($node) === null) {
			return [Errors::item('trl_components_embed_not_allowed', 'Map needs content.url of an allowed provider, or lat/lng (or query) with an enabled provider.', $path . '/content', self::nodeId($node), 'map_unresolved', $this->kit->embed->providerIds('map'))];
		}
		return [];
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		if ((string) (self::content($node)['title'] ?? '') === '') {
			return [Issues::warning('trl_components_missing_title', 'Map has no content.title: the frame is announced without a name.', $path . '/content/title', self::nodeId($node))];
		}
		return [];
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$p = self::props($node);
		$id = self::nodeId($node);
		$m = $this->resolve($node);
		if ($m === null) {
			$this->kit->issue($ctx, Issues::error('trl_components_embed_not_allowed', 'Map source is not allowed or incomplete; nothing rendered.', "/tree/nodes/{$id}/content", $id));
			return '';
		}
		$title = is_string($c['title'] ?? null) && $c['title'] !== '' ? $c['title'] : $this->kit->t($ctx, 'map');
		if (($p['facade'] ?? false) === true) {
			$this->kit->useBehavior($ctx, 'embed');
			$inner = $this->kit->embed->facade($m, $title, $this->kit->t($ctx, 'show_map', $title), null);
		} else {
			$inner = $this->kit->embed->iframe($m, $title);
		}
		$html = EmbedRender::wrap($this->kit, $node, $ctx, $inner, EmbedRender::aspect($p, $m['aspect']), EmbedRender::caption($c), ['trl-map']);
		if (($p['open_link'] ?? true) !== false && $m['open'] !== '') {
			$this->kit->useFeature($ctx, 'core');
			$html .= '<a class="trl-map__open" href="' . Html::attr($m['open']) . '" target="_blank" rel="noopener">' . Html::text($this->kit->t($ctx, 'open_map')) . ' ' . Html::srOnly($this->kit->t($ctx, 'new_window')) . '</a>';
		}
		return $html;
	}
}
