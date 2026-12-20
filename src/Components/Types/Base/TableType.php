<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Data table with caption, header, body and footer rows; header cells get scope. Wrapped in a
 * horizontally scrollable focusable region (no page overflow on mobile).
 */
final class TableType extends AbstractType
{
	public function id(): string
	{
		return 'table';
	}

	protected function title(): string
	{
		return 'Table';
	}

	protected function description(): string
	{
		return 'Data table: content.caption, head/body/foot — rows of cells (string or {text|html, header, scope, colspan, rowspan, abbr}). props.row_headers — first cell of each body row is a row header. props.scroll (default true) — scrollable region instead of page overflow.';
	}

	public function tags(): array
	{
		return ['table'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function renderedTag(array $node): string
	{
		return (self::props($node)['scroll'] ?? true) !== false ? 'div' : 'table';
	}

	public function interactive(array $node): bool
	{
		return false;
	}

	public function contentSchema(): array
	{
		$cell = ['anyOf' => [
			['type' => ['string', 'number']],
			self::obj([
				'text' => self::text(), 'html' => self::html('Inline/flow safe HTML of the cell.'),
				'header' => ['type' => 'boolean'], 'scope' => ['enum' => ['row', 'col', 'rowgroup', 'colgroup']],
				'colspan' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000], 'rowspan' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
				'abbr' => ['type' => 'string', 'maxLength' => 200],
			]),
		]];
		$rows = ['type' => 'array', 'maxItems' => 5000, 'items' => ['type' => 'array', 'maxItems' => 200, 'items' => $cell]];
		return self::obj([
			'caption' => self::text('Table caption (visible title, recommended for accessibility).', 2000),
			'head' => $rows, 'body' => $rows, 'foot' => $rows,
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'row_headers' => ['type' => 'boolean', 'description' => 'First cell of each body row is <th scope="row">.'],
			'scroll' => ['type' => 'boolean', 'description' => 'Wrap in a horizontally scrollable focusable region (default true).'],
			'label' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Accessible name of the scroll region (default — the caption).'],
		]);
	}

	public function example(): array
	{
		return ['type' => 'table', 'content' => ['caption' => 'Prices', 'head' => [['Bike', 'Gears', 'Price']], 'body' => [['City bike', 3, '12 USD'], ['E-bike', 7, '25 USD']]], 'props' => ['row_headers' => true]];
	}

	public function a11y(): array
	{
		return ['Header cells are <th> with scope; the caption names the table and the scroll region.'];
	}

	public function check(array $node, string $path, array $doc): array
	{
		$out = [];
		foreach (['head', 'body', 'foot'] as $part) {
			foreach ((array) (self::content($node)[$part] ?? []) as $r => $row) {
				foreach ((array) $row as $c => $cell) {
					if (is_array($cell)) {
						array_push($out, ...HtmlChecks::check($this->kit, $cell['html'] ?? null, HtmlSanitizer::FLOW, "{$path}/content/{$part}/{$r}/{$c}/html", self::nodeId($node)));
					}
				}
			}
		}
		return $out;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$p = self::props($node);
		$rowHeaders = ($p['row_headers'] ?? false) === true;
		$inner = '';
		$caption = is_string($c['caption'] ?? null) ? $c['caption'] : '';
		if ($caption !== '') {
			$inner .= '<caption>' . Html::text($caption) . '</caption>';
		}
		foreach (['head' => 'thead', 'body' => 'tbody', 'foot' => 'tfoot'] as $part => $el) {
			$rows = $c[$part] ?? [];
			if (!is_array($rows) || $rows === []) {
				continue;
			}
			$inner .= '<' . $el . '>';
			foreach ($rows as $row) {
				$inner .= '<tr>';
				foreach (array_values((array) $row) as $i => $cell) {
					$inner .= $this->cell($cell, $part, $i === 0 && $rowHeaders && $part !== 'head', $ctx);
				}
				$inner .= '</tr>';
			}
			$inner .= '</' . $el . '>';
		}
		if (($p['scroll'] ?? true) === false) {
			return $this->kit->element($node, $ctx, 'table', $inner);
		}
		$this->kit->useFeature($ctx, 'table');
		$label = is_string($p['label'] ?? null) && $p['label'] !== '' ? $p['label'] : ($caption !== '' ? $caption : $this->kit->t($ctx, 'table'));
		return $this->kit->element($node, $ctx, 'div', '<table class="trl-table">' . $inner . '</table>', ['role' => 'region', 'tabindex' => '0', 'aria-label' => $label], ['trl-scroll-x']);
	}

	private function cell(mixed $cell, string $part, bool $rowHeader, RenderContext $ctx): string
	{
		if (!is_array($cell)) {
			$cell = ['text' => (string) $cell];
		}
		$header = $part === 'head' || $rowHeader || ($cell['header'] ?? false) === true;
		$tag = $header ? 'th' : 'td';
		$attrs = [];
		if ($header) {
			$attrs['scope'] = in_array($cell['scope'] ?? null, ['row', 'col', 'rowgroup', 'colgroup'], true) ? $cell['scope'] : ($part === 'head' ? 'col' : 'row');
			$attrs['abbr'] = is_string($cell['abbr'] ?? null) ? $cell['abbr'] : null;
		}
		foreach (['colspan', 'rowspan'] as $k) {
			if (is_int($cell[$k] ?? null) && $cell[$k] > 1) {
				$attrs[$k] = (string) $cell[$k];
			}
		}
		return Html::el($tag, $attrs, $this->kit->content($cell, $ctx, HtmlSanitizer::FLOW));
	}
}
