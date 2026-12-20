<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Page header of the landing: own logo, menu and call to action — nothing from the theme. */
final class HeaderComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'header';
	}

	protected function title(): string
	{
		return 'Header';
	}

	protected function description(): string
	{
		return 'Header (banner landmark): container (role inner) with the logo link (role logo, image role logo_image or text), the menu (nav component, role nav) and a call to action (role cta). props.sticky — stays on top while scrolling (anchors and focus are not hidden under it).';
	}

	public function tags(): array
	{
		return ['header', 'div'];
	}

	public function roles(): array
	{
		return [
			'logo' => ['within' => 'root', 'max' => 1],
			'nav' => ['within' => 'root', 'max' => 1, 'types' => ['nav']],
			'cta' => ['within' => 'root'],
		];
	}

	public function propsSchema(): array
	{
		return self::obj(['sticky' => ['type' => 'boolean', 'description' => 'Sticky at the top of the viewport.']]);
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'properties' => [
				'logo' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
					'text' => self::str(200), 'media' => $this->mediaRef(), 'href' => self::str(4096) + ['format' => 'safe-url'], 'label' => self::str(200, 'Accessible name of the logo link (e.g. brand name) when it is an image.'),
				]],
				'menu' => self::list(['type' => 'object'], 0, 100),
				'menu_label' => self::str(200),
				'collapse_below' => ['type' => 'string'],
				'cta' => self::linkParam(),
				'sticky' => ['type' => 'boolean'],
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$logo = null;
		if (is_array($params['logo'] ?? null)) {
			$l = $params['logo'];
			$content = ['href' => is_string($l['href'] ?? null) ? $l['href'] : '/'];
			$children = [];
			if (is_array($l['media'] ?? null)) {
				$ref = $l['media'] + (is_string($l['label'] ?? null) ? ['alt' => $l['label']] : []);
				$children[] = self::image($ref, 'logo_image', ['priority' => true]);
			} elseif (is_string($l['text'] ?? null)) {
				$content['text'] = $l['text'];
			}
			$logo = self::n('link', 'logo', ['content' => $content], $children);
		}
		$nav = is_array($params['menu'] ?? null) && $params['menu'] !== []
			? self::n('nav', 'nav', ['params' => array_filter(['items' => $params['menu'], 'label' => $params['menu_label'] ?? null, 'collapse_below' => $params['collapse_below'] ?? null], static fn ($v): bool => $v !== null)])
			: null;
		return [
			'root' => ['props' => ['sticky' => ($params['sticky'] ?? false) === true]],
			'children' => [self::n('container', 'inner', [], [$logo, $nav, self::action($params['cta'] ?? null, 'cta')])],
		];
	}

	protected function rootAttrs(array $node, RenderContext $ctx): array
	{
		if ((self::props($node)['sticky'] ?? false) === true) {
			$this->kit->useFeature($ctx, 'sticky');
			return ['data-trl-behavior' => 'sticky', 'data-trl-sticky' => 'top'];
		}
		return [];
	}

	public function a11y(): array
	{
		return ['<header> outside <main> is the banner landmark; image logos need an accessible name (logo.label).'];
	}

	public function example(): array
	{
		return ['type' => 'header', 'params' => ['logo' => ['text' => 'Example', 'href' => '/'], 'menu' => [['text' => 'Prices', 'href' => '#prices']], 'cta' => ['text' => 'Book', 'action' => 'act_whatsapp'], 'sticky' => true]];
	}
}
