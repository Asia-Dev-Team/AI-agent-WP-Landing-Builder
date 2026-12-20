<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Prices and plans: list of plan cards (name, price, period, description, features, action). */
final class PricingComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'pricing';
	}

	protected function title(): string
	{
		return 'Pricing';
	}

	protected function description(): string
	{
		return 'Plans: heading (role title), list (role list) of plans (role plan, li) with an <article> (role card): badge, name (role name, heading), price (role price), period, description, features (list), action (role cta). Prices can be variables ({{var.price}}) — kept in sync with JSON-LD by the resolver.';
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
			'plan' => ['within' => 'list', 'min' => 1],
			'name' => ['within' => 'plan', 'min' => 1, 'max' => 1],
			'price' => ['within' => 'plan', 'max' => 1],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['plans'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2), 'plan_level' => self::level(3),
				'plans' => self::list(['type' => 'object', 'required' => ['name'], 'additionalProperties' => false, 'properties' => [
					'name' => self::str(200), 'price' => self::str(200), 'period' => self::str(200), 'description' => self::str(2000),
					'features' => self::list(self::str(500), 0, 50), 'cta' => self::linkParam(), 'featured' => ['type' => 'boolean'], 'badge' => self::str(100),
				]], 1, 20),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$level = is_int($params['plan_level'] ?? null) ? $params['plan_level'] : 3;
		$plans = [];
		foreach ((array) ($params['plans'] ?? []) as $p) {
			$features = is_array($p['features'] ?? null) && $p['features'] !== [] ? self::n('list', 'features', ['tag' => 'ul', 'content' => ['items' => array_values(array_map('strval', $p['features']))]]) : null;
			$plans[] = self::n('group', 'plan', ['tag' => 'li', 'classes' => ($p['featured'] ?? false) === true ? ['is-featured'] : []], [self::n('group', 'card', ['tag' => 'article'], [
				self::para($p['badge'] ?? null, 'badge'),
				self::heading($p['name'] ?? null, $level, 'name'),
				self::para($p['price'] ?? null, 'price'),
				self::para($p['period'] ?? null, 'period'),
				self::para($p['description'] ?? null, 'description'),
				$features,
				self::action($p['cta'] ?? null, 'cta'),
			])]);
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::n('group', 'list', ['tag' => 'ul'], $plans),
		]];
	}

	public function example(): array
	{
		return ['type' => 'pricing', 'params' => ['plans' => [['name' => 'Day pass', 'price' => '{{var.price_day}} USD', 'features' => ['Unlimited rides for 24 hours'], 'cta' => ['text' => 'Book', 'action' => 'act_whatsapp']]]]];
	}
}
