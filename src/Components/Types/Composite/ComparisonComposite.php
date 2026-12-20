<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Comparison table: columns (options) × rows (criteria); yes/no values become localized text. */
final class ComparisonComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'comparison';
	}

	protected function title(): string
	{
		return 'Comparison';
	}

	protected function description(): string
	{
		return 'Comparison: heading (role title) and a table (role table, table component: header row — options, row headers — criteria). Boolean values are written as localized "Yes"/"No".';
	}

	public function tags(): array
	{
		return ['section', 'div'];
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading']],
			'table' => ['within' => 'root', 'min' => 1, 'max' => 1, 'types' => ['table']],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['columns', 'rows'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2), 'caption' => self::str(1000),
				'columns' => self::list(self::str(200), 1, 20),
				'rows' => self::list(['type' => 'object', 'required' => ['label', 'values'], 'additionalProperties' => false, 'properties' => [
					'label' => self::str(500), 'values' => self::list(['type' => ['string', 'number', 'boolean']], 0, 20),
				]], 1, 200),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$head = [['', ...array_map('strval', (array) ($params['columns'] ?? []))]];
		$body = [];
		foreach ((array) ($params['rows'] ?? []) as $r) {
			$row = [(string) ($r['label'] ?? '')];
			foreach ((array) ($r['values'] ?? []) as $v) {
				$row[] = is_bool($v) ? self::tr($env, $v ? 'yes' : 'no') : (string) $v;
			}
			$body[] = $row;
		}
		$content = ['head' => $head, 'body' => $body];
		if (is_string($params['caption'] ?? null) && $params['caption'] !== '') {
			$content['caption'] = $params['caption'];
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::n('table', 'table', ['content' => $content, 'props' => ['row_headers' => true]]),
		]];
	}

	public function example(): array
	{
		return ['type' => 'comparison', 'params' => ['columns' => ['Basic', 'Plus'], 'rows' => [['label' => 'Free helmet', 'values' => [false, true]]]]];
	}
}
