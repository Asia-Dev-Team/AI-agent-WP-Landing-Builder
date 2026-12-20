<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Formatted text: safe HTML with paragraphs, lists, headings, quotes, tables, links, images. */
final class RichTextType extends AbstractType
{
	public function id(): string
	{
		return 'rich_text';
	}

	protected function title(): string
	{
		return 'Rich text';
	}

	protected function description(): string
	{
		return 'Formatted text as safe HTML (p, h1–h6, ul/ol/li, dl, blockquote, figure, table, pre/code, a, img of the site, em/strong/…); no script, style, on*, javascript:, iframes, forms. Images — only from the site (and components.html_image_hosts).';
	}

	public function tags(): array
	{
		return ['div', 'section', 'article', 'aside'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function contentSchema(): array
	{
		return self::obj(['html' => self::html()], ['html']);
	}

	public function example(): array
	{
		return ['type' => 'rich_text', 'content' => ['html' => '<p>Price: <strong>{{var.price}} USD</strong>.</p><ul><li>Child seat</li><li>Helmet included</li></ul>']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		return HtmlChecks::check($this->kit, self::content($node)['html'] ?? null, HtmlSanitizer::FLOW, $path . '/content/html', self::nodeId($node));
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		return HtmlChecks::inspect($this->kit, self::content($node)['html'] ?? null, HtmlSanitizer::FLOW, $path . '/content/html', self::nodeId($node));
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$html = self::content($node)['html'] ?? '';
		$inner = is_string($html) ? $this->kit->html->clean($html, HtmlSanitizer::FLOW) : '';
		return $this->kit->element($node, $ctx, $this->kit->tag($node, $this), $inner);
	}
}
