<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Render\HeadingOutline;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Heading H1–H6: the semantic level (props.level) is independent of the look — the
 * look is styling; text is never truncated. Headings of composite components get their level from the
 * context (Render\HeadingOutline): never deeper than one level below their parent heading.
 */
final class HeadingType extends AbstractType
{
	public function id(): string
	{
		return 'heading';
	}

	protected function title(): string
	{
		return 'Heading';
	}

	protected function description(): string
	{
		return 'Heading of level 1–6 (props.level, or the tag h1…h6). The level is semantics only; the look comes from styles. One main H1 per page is checked by /validate.';
	}

	public function tags(): array
	{
		return ['h2', 'h1', 'h3', 'h4', 'h5', 'h6'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_PHRASING;
	}

	public function contentSchema(): array
	{
		return self::obj([
			'text' => self::text(),
			'html' => self::html('Inline safe HTML (em, strong, span, br, a…).'),
		]);
	}

	public function propsSchema(): array
	{
		return self::obj(['level' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 6, 'description' => 'Semantic level 1–6 (overrides the tag).']]);
	}

	public function a11y(): array
	{
		return ['Levels should not skip (h2 → h4) — reported by /validate.', 'Headings inside composite components (nodes with a role) are output at most one level below their parent heading: the component title, or the heading before the component (e.g. features without a title after the H1 — items are H2; under an H2 title — H3).', 'Exactly one visible H1 — reported by /validate.'];
	}

	public function example(): array
	{
		return ['type' => 'heading', 'props' => ['level' => 1], 'content' => ['text' => 'City bike rental']];
	}

	public function level(array $node): int
	{
		$l = self::props($node)['level'] ?? null;
		if (is_int($l) && $l >= 1 && $l <= 6) {
			return $l;
		}
		return (int) substr(parent::renderedTag($node), 1);
	}

	public function renderedTag(array $node): string
	{
		return 'h' . $this->level($node);
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$inner = $this->kit->content(self::content($node), $ctx, HtmlSanitizer::INLINE) . $ctx->renderChildren(self::nodeId($node));
		$level = HeadingOutline::levels($this->kit, $ctx)[self::nodeId($node)] ?? $this->level($node);
		return $this->kit->element($node, $ctx, 'h' . $level, $inner);
	}
}
