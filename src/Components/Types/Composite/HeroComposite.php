<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** First screen: main heading (H1 by default), subtitle, calls to action, main image (LCP). */
final class HeroComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'hero';
	}

	protected function title(): string
	{
		return 'Hero';
	}

	protected function description(): string
	{
		return 'First screen: container (role inner) → body (role body: heading role title — H1 by default, subtitle, text, actions with cta buttons) and the main image (role media, priority — fetchpriority=high).';
	}

	public function tags(): array
	{
		return ['section', 'header', 'div'];
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'min' => 1, 'max' => 1, 'types' => ['heading']],
			'media' => ['within' => 'root', 'max' => 1],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['title'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500),
				'title_level' => self::level(1),
				'subtitle' => self::str(1000),
				'text' => self::str(5000),
				'image' => $this->mediaRef(),
				'cta' => self::linkParam(),
				'cta_secondary' => self::linkParam(),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$actions = array_values(array_filter([self::action($params['cta'] ?? null, 'cta'), self::action($params['cta_secondary'] ?? null, 'cta_secondary')]));
		return ['children' => [self::n('container', 'inner', [], [
			self::n('group', 'body', ['tag' => 'div'], [
				self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 1, 'title'),
				self::para($params['subtitle'] ?? null, 'subtitle'),
				self::para($params['text'] ?? null, 'text'),
				$actions !== [] ? self::n('group', 'actions', ['tag' => 'div'], $actions) : null,
			]),
			self::image($params['image'] ?? null, 'media', ['priority' => true]),
		])]];
	}

	public function example(): array
	{
		return ['type' => 'hero', 'params' => ['title' => 'City bike rental', 'subtitle' => 'From {{var.price}} USD a day', 'cta' => ['text' => 'Book', 'action' => 'act_whatsapp'], 'image' => ['attachment' => 123, 'alt' => 'City bike']]];
	}
}
