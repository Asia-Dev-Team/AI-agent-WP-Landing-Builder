<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Icons;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/**
 * Item lists: cards (image, title, text, link), features (characteristics) and benefits (icon,
 * title, text). Heading + intro + list (ul) of items (li).
 */
final class ItemsComposite extends AbstractComposite
{
	private const DEFS = [
		'cards' => ['Cards', 'Cards: heading (role title), intro (role intro), list (role list, ul) of items (role item, li) each with an <article> (role card): image (role media), title (role item_title), text (role item_text), link (role item_link).'],
		'features' => ['Features', 'Characteristics: heading, intro, list of items (li) with an icon (role icon), title (role item_title) and text (role item_text).'],
		'benefits' => ['Benefits', 'Benefits: heading, intro, list of items (li) with an icon (role icon), title (role item_title) and text (role item_text).'],
	];

	public function __construct(Kit $kit, private readonly string $typeId)
	{
		if (!isset(self::DEFS[$typeId])) {
			throw new \InvalidArgumentException("Unknown items composite {$typeId}");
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
		return ['section', 'div'];
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading']],
			'list' => ['within' => 'root', 'min' => 1, 'max' => 1],
			'item' => ['within' => 'list', 'min' => 1],
			'item_title' => ['within' => 'item', 'max' => 1],
		];
	}

	public function paramsSchema(): array
	{
		$item = ['type' => 'object', 'required' => ['title'], 'additionalProperties' => false, 'properties' => [
			'title' => self::str(500), 'text' => self::str(5000),
		]];
		if ($this->typeId === 'cards') {
			$item['properties']['image'] = $this->mediaRef();
			$item['properties']['link'] = self::linkParam();
		} else {
			$item['properties']['icon'] = ['enum' => Icons::names(), 'description' => 'Built-in icon.'];
			$item['properties']['icon_svg'] = self::str(200000, 'Own SVG icon.');
		}
		return [
			'type' => 'object',
			'required' => ['items'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2), 'intro' => self::str(5000),
				'item_level' => self::level(3),
				'items' => self::list($item, 1, 100),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$level = is_int($params['item_level'] ?? null) ? $params['item_level'] : 3;
		$items = [];
		foreach ((array) ($params['items'] ?? []) as $it) {
			if ($this->typeId === 'cards') {
				$link = is_array($it['link'] ?? null) ? $it['link'] + ['text' => (string) ($it['title'] ?? '')] : null;
				$items[] = self::n('group', 'item', ['tag' => 'li'], [self::n('group', 'card', ['tag' => 'article'], [
					self::image($it['image'] ?? null, 'media'),
					self::heading($it['title'] ?? null, $level, 'item_title'),
					self::para($it['text'] ?? null, 'item_text'),
					self::action($link, 'item_link', 'link'),
				])]);
				continue;
			}
			$icon = null;
			if (is_string($it['icon'] ?? null)) {
				$icon = self::n('icon', 'icon', ['content' => ['name' => $it['icon']]]);
			} elseif (is_string($it['icon_svg'] ?? null)) {
				$icon = self::n('icon', 'icon', ['content' => ['svg' => $it['icon_svg']]]);
			}
			$items[] = self::n('group', 'item', ['tag' => 'li'], [
				$icon,
				self::heading($it['title'] ?? null, $level, 'item_title'),
				self::para($it['text'] ?? null, 'item_text'),
			]);
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::para($params['intro'] ?? null, 'intro'),
			self::n('group', 'list', ['tag' => 'ul'], $items),
		]];
	}

	public function example(): array
	{
		return $this->typeId === 'cards'
			? ['type' => 'cards', 'params' => ['title' => 'Stations', 'items' => [['title' => 'Downtown', 'text' => '20 bikes', 'link' => ['href' => '/downtown/']]]]]
			: ['type' => $this->typeId, 'params' => ['items' => [['icon' => 'clock', 'title' => 'Open 24/7', 'text' => 'Even at night']]]];
	}
}
