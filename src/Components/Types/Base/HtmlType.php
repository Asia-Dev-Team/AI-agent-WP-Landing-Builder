<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Safe custom HTML. */
final class HtmlType extends AbstractType
{
	public function id(): string
	{
		return 'html';
	}

	protected function title(): string
	{
		return 'Safe HTML';
	}

	protected function description(): string
	{
		return 'Custom HTML through the module allowlist (structure: div, section, article, aside, header, footer, nav, address, headings, lists, tables, details/summary, figure; inline formatting; links; images of the site). Never: script, style element or attribute, event handlers, javascript:/data: URLs, iframes, objects, forms, svg/math (use the svg and embed components). Wrapped in the node element (div by default, span — inline only).';
	}

	public function tags(): array
	{
		return ['div', 'section', 'article', 'aside', 'span'];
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
		return ['type' => 'html', 'content' => ['html' => '<details><summary>Terms</summary><p>The first 30 minutes are free.</p></details>']];
	}

	private function mode(array $node): string
	{
		return $this->renderedTag($node) === 'span' ? HtmlSanitizer::INLINE : HtmlSanitizer::FLOW;
	}

	public function check(array $node, string $path, array $doc): array
	{
		return HtmlChecks::check($this->kit, self::content($node)['html'] ?? null, $this->mode($node), $path . '/content/html', self::nodeId($node));
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		return HtmlChecks::inspect($this->kit, self::content($node)['html'] ?? null, $this->mode($node), $path . '/content/html', self::nodeId($node));
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$html = self::content($node)['html'] ?? '';
		return $this->kit->element($node, $ctx, $this->kit->tag($node, $this), is_string($html) ? $this->kit->html->clean($html, $this->mode($node)) : '');
	}
}
