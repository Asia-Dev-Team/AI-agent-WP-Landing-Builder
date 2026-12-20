<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Caption of a figure (figcaption inside a figure group) or a small text label. */
final class CaptionType extends AbstractType
{
	public function id(): string
	{
		return 'caption';
	}

	protected function title(): string
	{
		return 'Caption';
	}

	protected function description(): string
	{
		return 'Caption: <figcaption> (first or last child of a figure) or a small text (p, small, span, div).';
	}

	public function tags(): array
	{
		return ['figcaption', 'p', 'small', 'span', 'div'];
	}

	public function childrenRule(?array $node = null): string
	{
		return $node !== null && in_array($this->renderedTag($node), ['figcaption', 'div'], true) ? self::CHILDREN_FLOW : self::CHILDREN_PHRASING;
	}

	public function contentSchema(): array
	{
		return self::obj(['text' => self::text(), 'html' => self::html('Inline safe HTML.')]);
	}

	public function example(): array
	{
		return ['type' => 'caption', 'content' => ['text' => 'The downtown station']];
	}

	public function render(array $node, RenderContext $ctx): string
	{
		return $this->kit->element($node, $ctx, $this->kit->tag($node, $this), $this->kit->content(self::content($node), $ctx, HtmlSanitizer::INLINE) . $ctx->renderChildren(self::nodeId($node)));
	}
}
