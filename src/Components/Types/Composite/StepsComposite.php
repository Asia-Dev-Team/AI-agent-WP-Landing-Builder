<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Steps of a process: numbered list (ol) of steps with title and text. */
final class StepsComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'steps';
	}

	protected function title(): string
	{
		return 'Steps';
	}

	protected function description(): string
	{
		return 'Steps: heading (role title), ordered list (role list, ol) of steps (role step, li) with a title (role step_title) and text (role step_text). Numbering is semantic (ol), the look — styles.';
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
			'step' => ['within' => 'list', 'min' => 1],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['steps'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2), 'step_level' => self::level(3),
				'steps' => self::list(['type' => 'object', 'required' => ['title'], 'additionalProperties' => false, 'properties' => ['title' => self::str(500), 'text' => self::str(5000)]], 1, 50),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$level = is_int($params['step_level'] ?? null) ? $params['step_level'] : 3;
		$steps = [];
		foreach ((array) ($params['steps'] ?? []) as $s) {
			$steps[] = self::n('group', 'step', ['tag' => 'li'], [self::heading($s['title'] ?? null, $level, 'step_title'), self::para($s['text'] ?? null, 'step_text')]);
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::n('group', 'list', ['tag' => 'ol'], $steps),
		]];
	}

	public function example(): array
	{
		return ['type' => 'steps', 'params' => ['title' => 'How it works', 'steps' => [['title' => 'Message us'], ['title' => 'Pick up your bike']]]];
	}
}
