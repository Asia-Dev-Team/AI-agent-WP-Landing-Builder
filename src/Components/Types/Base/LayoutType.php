<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Structural containers of free composition: section, container, row, column, group,
 * grid — and page (the tree root). The tag is chosen by the agent (main, article, section,
 * header, nav, footer…); layout presets are zero-specificity base CSS (row — flex,
 * grid — auto-fit grid, container — centered width) that the agent's styles override.
 */
final class LayoutType extends AbstractType
{
	private const DEFS = [
		'page' => ['Page', 'Root of the tree: a wrapper of the whole page body (header, main, footer…).', ['div']],
		'section' => ['Section', 'Thematic section of the page.', ['section', 'div', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'search']],
		'container' => ['Container', 'Width-limited centered container (max width: CSS variable --trl-container).', ['div', 'section', 'article', 'aside', 'header', 'footer', 'main', 'nav']],
		'row' => ['Row', 'Horizontal flex row that wraps (gap: --trl-gap).', ['div', 'ul', 'ol', 'section', 'nav', 'header', 'footer']],
		'column' => ['Column', 'Column inside a row (equal share, shrinks without overflow).', ['div', 'li', 'section', 'article', 'aside']],
		'group' => ['Group', 'Generic element for free composition and component slots (div, span, ul/ol/li, details/summary, figure, dl…).', ['div', 'span', 'section', 'article', 'aside', 'header', 'footer', 'nav', 'main', 'figure', 'figcaption', 'details', 'summary', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'address', 'hgroup', 'search', 'blockquote']],
		'grid' => ['Grid', 'Responsive grid: auto-fit columns of at least --trl-grid-min (16rem), gap --trl-gap; columns per breakpoint — through styles.', ['div', 'ul', 'ol', 'section']],
	];

	public function __construct(Kit $kit, private readonly string $typeId)
	{
		if (!isset(self::DEFS[$typeId])) {
			throw new \InvalidArgumentException("Unknown layout type {$typeId}");
		}
		parent::__construct($kit);
	}

	/** @return list<string> */
	public static function ids(): array
	{
		return array_keys(self::DEFS);
	}

	public function id(): string
	{
		return $this->typeId;
	}

	protected function title(): string
	{
		return self::DEFS[$this->typeId][0];
	}

	protected function description(): string
	{
		return self::DEFS[$this->typeId][1];
	}

	public function tags(): array
	{
		return self::DEFS[$this->typeId][2];
	}

	public function childrenRule(?array $node = null): string
	{
		if ($node !== null && in_array($this->renderedTag($node), ['span', 'summary', 'dt'], true)) {
			return self::CHILDREN_PHRASING;
		}
		return self::CHILDREN_FLOW;
	}

	public function propsSchema(): array
	{
		if ($this->typeId !== 'group') {
			return self::obj([]);
		}
		return self::obj([
			'open' => ['type' => 'boolean', 'description' => 'tag "details": open initially.'],
			'name' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,63}$', 'description' => 'tag "details": exclusive group name (one open at a time).'],
		]);
	}

	public function a11y(): array
	{
		return ['The agent chooses landmark tags (main, header, nav, footer, aside) — one visible <main> per page; the skip link targets it.'];
	}

	public function example(): array
	{
		return match ($this->typeId) {
			'page' => ['type' => 'page', 'children' => ['header', 'main', 'footer']],
			'section' => ['type' => 'section', 'tag' => 'section', 'anchor' => 'about', 'attrs' => ['aria-labelledby' => 'about-title'], 'children' => []],
			'group' => ['type' => 'group', 'tag' => 'details', 'props' => ['open' => false], 'children' => []],
			default => ['type' => $this->typeId, 'children' => []],
		};
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$tag = $this->kit->tag($node, $this);
		$props = self::props($node);
		$attrs = [];
		if ($tag === 'details') {
			$attrs['open'] = ($props['open'] ?? false) === true;
			$name = $props['name'] ?? null;
			if (is_string($name) && preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $name) === 1) {
				$attrs['name'] = $name;
			}
			$this->kit->useFeature($ctx, 'details');
		}
		if (in_array($this->typeId, ['row', 'column', 'grid', 'container'], true)) {
			$this->kit->useFeature($ctx, 'layout');
		}
		return $this->kit->element($node, $ctx, $tag, $ctx->renderChildren(self::nodeId($node)), $attrs);
	}
}
