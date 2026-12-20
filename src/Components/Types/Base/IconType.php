<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Icons;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Icon: built-in icon by name, own inline SVG (sanitized) or a media file (SVG/PNG/ICO). */
final class IconType extends AbstractType
{
	public function id(): string
	{
		return 'icon';
	}

	protected function title(): string
	{
		return 'Icon';
	}

	protected function description(): string
	{
		return 'Icon: content.name — built-in icon (currentColor, 1em; list in content schema), content.svg — own SVG (sanitized), or content.media — uploaded file. props.label — accessible name; without it the icon is decorative (aria-hidden).';
	}

	public function tags(): array
	{
		return ['svg', 'img'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function renderedTag(array $node): string
	{
		return is_array(self::content($node)['media'] ?? null) ? 'img' : 'svg';
	}

	public function interactive(array $node): bool
	{
		return false;
	}

	public function contentSchema(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'name' => ['enum' => Icons::names(), 'description' => 'Built-in icon.'],
				'svg' => ['type' => 'string', 'maxLength' => 200000, 'description' => 'Own SVG markup.'],
				'media' => $this->mediaRef('Uploaded icon file.'),
			],
			'minProperties' => 1,
			'maxProperties' => 1,
		];
	}

	public function propsSchema(): array
	{
		return self::obj(['label' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Accessible name; omit for decorative icons.']]);
	}

	public function example(): array
	{
		return ['type' => 'icon', 'content' => ['name' => 'phone']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		$c = self::content($node);
		return SvgRender::check($this->kit, $c['svg'] ?? null, $path . '/content/svg', self::nodeId($node));
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		return SvgRender::inspect($this->kit, self::content($node)['svg'] ?? null, $path . '/content/svg', self::nodeId($node));
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$label = self::props($node)['label'] ?? null;
		$label = is_string($label) && $label !== '' ? $label : null;
		if (is_string($c['name'] ?? null) && Icons::has($c['name'])) {
			$this->kit->useFeature($ctx, 'icon');
			$attrs = array_filter($this->kit->attrs($node, $ctx), static fn ($v): bool => $v !== null && $v !== false);
			return Icons::svg($c['name'], $label, array_map(static fn ($v) => $v === true ? true : (string) $v, $attrs));
		}
		if (is_string($c['svg'] ?? null)) {
			return SvgRender::render($this->kit, $c['svg'], $node, $ctx, $label);
		}
		if (is_array($c['media'] ?? null)) {
			$ref = $c['media'];
			if ($label === null) {
				$ref['decorative'] = true;
			} else {
				$ref['alt'] = $label;
			}
			return $this->kit->media($ref, ['path' => '/tree/nodes/' . self::nodeId($node) . '/content/media'] + $this->kit->mediaAttrs($node, $ctx, ['trl-icon-img']), $ctx);
		}
		return '';
	}
}
