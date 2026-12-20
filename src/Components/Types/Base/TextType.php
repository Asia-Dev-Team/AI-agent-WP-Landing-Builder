<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Text: a paragraph or an inline/semantic text element; plain text or inline safe HTML. */
final class TextType extends AbstractType
{
	private const FLOW_TAGS = ['div', 'address', 'dd', 'dt', 'li', 'figcaption', 'pre'];

	public function id(): string
	{
		return 'text';
	}

	protected function title(): string
	{
		return 'Text';
	}

	protected function description(): string
	{
		return 'Paragraph (p) or another text element (span, small, strong, em, mark, time, address, cite, code, pre, q, abbr, data, li, dt, dd…). content.text — plain text with line breaks; content.html — inline safe HTML. Inline children (links, icons, spans) follow the text.';
	}

	public function tags(): array
	{
		return ['p', 'span', 'div', 'small', 'strong', 'em', 'b', 'i', 'u', 's', 'mark', 'time', 'address', 'cite', 'code', 'pre', 'kbd', 'samp', 'var', 'abbr', 'dfn', 'data', 'q', 'del', 'ins', 'sub', 'sup', 'bdi', 'li', 'dt', 'dd', 'figcaption'];
	}

	public function childrenRule(?array $node = null): string
	{
		return $node !== null && in_array($this->renderedTag($node), self::FLOW_TAGS, true) ? self::CHILDREN_FLOW : self::CHILDREN_PHRASING;
	}

	public function contentSchema(): array
	{
		return self::obj([
			'text' => self::text(),
			'html' => self::html('Safe HTML: inline elements; for flow tags (div, li, dd, address) also blocks.'),
			'datetime' => ['type' => 'string', 'maxLength' => 64, 'description' => 'tag "time", "del", "ins": machine-readable date/time (ISO 8601).'],
			'value' => ['type' => 'string', 'maxLength' => 500, 'description' => 'tag "data": machine-readable value.'],
		]);
	}

	public function propsSchema(): array
	{
		return self::obj(['newlines' => ['type' => 'boolean', 'description' => 'Keep line breaks of content.text as <br> (default true).']]);
	}

	public function example(): array
	{
		return ['type' => 'text', 'tag' => 'p', 'content' => ['text' => 'Pick up a bike at any station.']];
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$tag = $this->kit->tag($node, $this);
		$c = self::content($node);
		$mode = in_array($tag, self::FLOW_TAGS, true) && $tag !== 'pre' ? HtmlSanitizer::FLOW : HtmlSanitizer::INLINE;
		$inner = $this->kit->content($c, $ctx, $mode, false, (self::props($node)['newlines'] ?? true) !== false && $tag !== 'pre');
		$attrs = [];
		if (in_array($tag, ['time', 'del', 'ins'], true) && is_string($c['datetime'] ?? null) && $c['datetime'] !== '') {
			$attrs['datetime'] = $c['datetime'];
		}
		if ($tag === 'data' && is_string($c['value'] ?? null)) {
			$attrs['value'] = $c['value'];
		}
		return $this->kit->element($node, $ctx, $tag, $inner . $ctx->renderChildren(self::nodeId($node)), $attrs);
	}
}
