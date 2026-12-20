<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Landing footer: own columns of links and copyright — nothing from the theme. */
final class FooterComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'footer';
	}

	protected function title(): string
	{
		return 'Footer';
	}

	protected function description(): string
	{
		return 'Footer (contentinfo landmark): container (role inner) with columns (role columns → column: heading role column_title, list of links role links) and a copyright line (role copyright).';
	}

	public function tags(): array
	{
		return ['footer', 'div'];
	}

	public function roles(): array
	{
		return [
			'columns' => ['within' => 'root', 'max' => 1],
			'copyright' => ['within' => 'root', 'max' => 1],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'columns' => self::list(['type' => 'object', 'additionalProperties' => false, 'properties' => [
					'title' => self::str(200),
					'links' => self::list(self::linkParam(), 0, 50),
					'text' => self::str(5000),
				]], 0, 8),
				'column_level' => self::level(2),
				'copyright' => self::str(1000),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$level = is_int($params['column_level'] ?? null) ? $params['column_level'] : 2;
		$columns = [];
		foreach ((array) ($params['columns'] ?? []) as $c) {
			$links = [];
			foreach ((array) ($c['links'] ?? []) as $l) {
				$links[] = self::n('group', 'link_item', ['tag' => 'li'], [self::action($l, 'link', 'link')]);
			}
			$columns[] = self::n('group', 'column', ['tag' => 'div'], [
				self::heading($c['title'] ?? null, $level, 'column_title'),
				self::para($c['text'] ?? null, 'column_text'),
				$links !== [] ? self::n('group', 'links', ['tag' => 'ul'], $links) : null,
			]);
		}
		return ['children' => [self::n('container', 'inner', [], [
			$columns !== [] ? self::n('group', 'columns', ['tag' => 'div'], $columns) : null,
			self::para($params['copyright'] ?? null, 'copyright', 'p'),
		])]];
	}

	public function example(): array
	{
		return ['type' => 'footer', 'params' => ['columns' => [['title' => 'Contacts', 'links' => [['text' => 'WhatsApp', 'action' => 'act_whatsapp']]]], 'copyright' => '© 2026 Example']];
	}
}
