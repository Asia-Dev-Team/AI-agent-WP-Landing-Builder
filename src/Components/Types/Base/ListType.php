<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * List (ul/ol/menu): simple items in content.items and/or child nodes (each child becomes an <li>
 * unless its own tag is li).
 */
final class ListType extends AbstractType
{
	public function id(): string
	{
		return 'list';
	}

	protected function title(): string
	{
		return 'List';
	}

	protected function description(): string
	{
		return 'Bulleted (ul), numbered (ol) or toolbar (menu) list. content.items — strings or {text|html}; child nodes are list items too (wrapped in <li> unless their tag is li).';
	}

	public function tags(): array
	{
		return ['ul', 'ol', 'menu'];
	}

	public function contentSchema(): array
	{
		return self::obj([
			'items' => [
				'type' => 'array',
				'maxItems' => 1000,
				'items' => ['anyOf' => [
					['type' => 'string', 'maxLength' => 10000],
					self::obj(['text' => self::text(), 'html' => self::html('Safe HTML of the item (inline and blocks).')]),
				]],
			],
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'start' => ['type' => 'integer', 'description' => 'ol: first number.'],
			'reversed' => ['type' => 'boolean', 'description' => 'ol: descending numbers.'],
			'type' => ['enum' => ['1', 'a', 'A', 'i', 'I'], 'description' => 'ol: numbering type.'],
		]);
	}

	public function example(): array
	{
		return ['type' => 'list', 'tag' => 'ul', 'content' => ['items' => ['Helmet included', 'Child seat', ['html' => '<strong>Free</strong> lock']]]];
	}

	public function check(array $node, string $path, array $doc): array
	{
		$out = [];
		foreach ((array) (self::content($node)['items'] ?? []) as $i => $item) {
			if (is_array($item)) {
				array_push($out, ...HtmlChecks::check($this->kit, $item['html'] ?? null, HtmlSanitizer::FLOW, "{$path}/content/items/{$i}/html", self::nodeId($node)));
			}
		}
		return $out;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$tag = $this->kit->tag($node, $this);
		$inner = '';
		foreach ((array) (self::content($node)['items'] ?? []) as $item) {
			$inner .= '<li>' . (is_array($item) ? $this->kit->content($item, $ctx, HtmlSanitizer::FLOW) : Html::textWithBreaks((string) $item)) . '</li>';
		}
		foreach ($ctx->children(self::nodeId($node)) as $child) {
			$html = $ctx->renderNode((string) $child['id']);
			if ($html === '') {
				continue;
			}
			$inner .= (($child['tag'] ?? null) === 'li') ? $html : '<li>' . $html . '</li>';
		}
		$p = self::props($node);
		$attrs = [];
		if ($tag === 'ol') {
			$attrs['start'] = is_int($p['start'] ?? null) ? (string) $p['start'] : null;
			$attrs['reversed'] = ($p['reversed'] ?? false) === true;
			$attrs['type'] = in_array($p['type'] ?? null, ['1', 'a', 'A', 'i', 'I'], true) ? $p['type'] : null;
		}
		return $this->kit->element($node, $ctx, $tag, $inner, $attrs);
	}
}
