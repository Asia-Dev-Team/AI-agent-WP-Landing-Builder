<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Inline SVG graphic (DOM-sanitized; ids prefixed per node). */
final class SvgType extends AbstractType
{
	public function id(): string
	{
		return 'svg';
	}

	protected function title(): string
	{
		return 'SVG';
	}

	protected function description(): string
	{
		return 'Inline SVG markup (content.svg). Sanitized: no script, foreignObject, <style>, event handlers, external references, DTD/entities; ids are prefixed per node. props.label — accessible name (role="img"); without it the graphic is decorative (aria-hidden).';
	}

	public function tags(): array
	{
		return ['svg'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function interactive(array $node): bool
	{
		return false;
	}

	public function contentSchema(): array
	{
		return self::obj(['svg' => ['type' => 'string', 'maxLength' => 500000, 'description' => 'SVG markup starting with <svg>.']], ['svg']);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'label' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Accessible name; omit for decorative graphics.'],
		]);
	}

	public function example(): array
	{
		return ['type' => 'svg', 'content' => ['svg' => '<svg viewBox="0 0 10 10"><circle cx="5" cy="5" r="4" fill="currentColor"/></svg>'], 'props' => ['label' => 'Indicator']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		return SvgRender::check($this->kit, self::content($node)['svg'] ?? null, $path . '/content/svg', self::nodeId($node));
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		return SvgRender::inspect($this->kit, self::content($node)['svg'] ?? null, $path . '/content/svg', self::nodeId($node));
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$svg = self::content($node)['svg'] ?? '';
		$label = self::props($node)['label'] ?? null;
		return is_string($svg) ? SvgRender::render($this->kit, $svg, $node, $ctx, is_string($label) ? $label : null) : '';
	}
}
