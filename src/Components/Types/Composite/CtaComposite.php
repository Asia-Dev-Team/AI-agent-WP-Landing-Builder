<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Call-to-action block: heading, text and one or more buttons. */
final class CtaComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'cta';
	}

	protected function title(): string
	{
		return 'Call to action';
	}

	protected function description(): string
	{
		return 'Call-to-action block: container (role inner) with heading (role title), text (role text) and buttons (role button) in an actions group (role actions). Actions work without analytics (links in the HTML).';
	}

	public function tags(): array
	{
		return ['section', 'div', 'aside'];
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading']],
			'button' => ['within' => 'root', 'min' => 1],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['buttons'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2), 'text' => self::str(5000),
				'buttons' => self::list(self::linkParam(), 1, 5),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$buttons = [];
		foreach ((array) ($params['buttons'] ?? []) as $b) {
			$buttons[] = self::action($b, 'button');
		}
		return ['children' => [self::n('container', 'inner', [], [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::para($params['text'] ?? null, 'text'),
			self::n('group', 'actions', ['tag' => 'div'], $buttons),
		])]];
	}

	public function example(): array
	{
		return ['type' => 'cta', 'params' => ['title' => 'Ready to ride?', 'buttons' => [['text' => 'WhatsApp', 'action' => 'act_whatsapp', 'icon' => 'message'], ['text' => 'Call us', 'href' => 'tel:+15550100000', 'icon' => 'phone']]]];
	}
}
