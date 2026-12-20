<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Gallery: list of images with captions (figure/figcaption). */
final class GalleryComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'gallery';
	}

	protected function title(): string
	{
		return 'Gallery';
	}

	protected function description(): string
	{
		return 'Gallery: optional heading (role title), list (role list, ul — grid by styles) of items (role item, li) with an image (role image, caption — figure/figcaption).';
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
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['images'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2),
				'images' => self::list(['type' => 'object', 'required' => ['media'], 'additionalProperties' => false, 'properties' => [
					'media' => $this->mediaRef(), 'caption' => self::str(2000), 'alt' => self::str(2000),
				]], 1, 200),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$items = [];
		foreach ((array) ($params['images'] ?? []) as $im) {
			$content = ['media' => $im['media'] ?? []];
			foreach (['caption', 'alt'] as $k) {
				if (is_string($im[$k] ?? null) && $im[$k] !== '') {
					$content[$k] = $im[$k];
				}
			}
			$items[] = self::n('group', 'item', ['tag' => 'li'], [self::n('image', 'image', ['content' => $content])]);
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::n('group', 'list', ['tag' => 'ul'], $items),
		]];
	}

	protected function features(): array
	{
		return ['layout'];
	}

	public function example(): array
	{
		return ['type' => 'gallery', 'params' => ['title' => 'Photos', 'images' => [['media' => ['attachment' => 101], 'caption' => 'City bike']]]];
	}
}
