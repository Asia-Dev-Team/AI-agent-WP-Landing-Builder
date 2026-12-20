<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/** Contact block: phone, e-mail, messengers, address, links (+ optional map). */
final class ContactsComposite extends AbstractComposite
{
	private const ICONS = ['phone' => 'phone', 'email' => 'mail', 'whatsapp' => 'message', 'telegram' => 'send', 'viber' => 'message', 'address' => 'map-pin', 'link' => 'external-link', 'text' => 'info'];

	public function id(): string
	{
		return 'contacts';
	}

	protected function title(): string
	{
		return 'Contacts';
	}

	protected function description(): string
	{
		return 'Contacts: heading (role title), list (role list) of items (role item, li) — links (role link: tel:, mailto:, wa.me, t.me, any http(s) URL, or an action of module F — e.g. Viber deep links) with an icon, or text/address (role value); optional map (role map).';
	}

	public function tags(): array
	{
		return ['section', 'div', 'aside'];
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading']],
			'list' => ['within' => 'root', 'max' => 1],
			'map' => ['within' => 'root', 'max' => 1, 'types' => ['map']],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['items'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2),
				'items' => self::list(['type' => 'object', 'required' => ['kind', 'value'], 'additionalProperties' => false, 'properties' => [
					'kind' => ['enum' => array_keys(self::ICONS)],
					'value' => self::str(500, 'Phone number, e-mail, messenger number/username, address, URL or text.'),
					'label' => self::str(500, 'Visible text (default — the value).'),
					'href' => self::str(4096, 'Explicit link (overrides the generated one).') + ['format' => 'safe-url'],
					'action' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,63}$'],
				]], 1, 50),
				'map' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
					'provider' => ['enum' => ['google_maps', 'yandex_maps', 'osm']], 'lat' => ['type' => 'number'], 'lng' => ['type' => 'number'],
					'zoom' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 19], 'query' => self::str(500), 'url' => self::str(4096) + ['format' => 'safe-url'], 'title' => self::str(500),
				]],
			],
		];
	}

	public static function href(string $kind, string $value): ?string
	{
		$digits = preg_replace('/[^\d]/', '', $value) ?? '';
		return match ($kind) {
			'phone' => $digits !== '' ? 'tel:' . (str_starts_with(trim($value), '+') ? '+' : '') . $digits : null,
			'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? 'mailto:' . $value : null,
			'whatsapp' => $digits !== '' ? 'https://wa.me/' . $digits : null,
			'telegram' => preg_match('/^@?([A-Za-z0-9_]{4,32})$/', trim($value), $m) === 1 ? 'https://t.me/' . $m[1] : (str_starts_with($value, 'https://t.me/') ? $value : null),
			'link' => $value,
			default => null,
		};
	}

	public function blueprint(array $params, array $env): array
	{
		$items = [];
		foreach ((array) ($params['items'] ?? []) as $it) {
			$kind = (string) ($it['kind'] ?? 'text');
			$value = (string) ($it['value'] ?? '');
			$label = is_string($it['label'] ?? null) && $it['label'] !== '' ? $it['label'] : $value;
			$href = is_string($it['href'] ?? null) && $it['href'] !== '' ? $it['href'] : self::href($kind, $value);
			$icon = self::n('icon', 'icon', ['content' => ['name' => self::ICONS[$kind] ?? 'info']]);
			if (($href !== null || is_string($it['action'] ?? null)) && !in_array($kind, ['address', 'text'], true)) {
				$fields = ['content' => array_filter(['href' => $href]), 'attrs' => ['data-kind' => $kind]];
				if (is_string($it['action'] ?? null)) {
					$fields['actions'] = [$it['action']];
				}
				$items[] = self::n('group', 'item', ['tag' => 'li'], [self::n('link', 'link', $fields, [$icon, self::n('text', 'label', ['tag' => 'span', 'content' => ['text' => $label]])])]);
			} else {
				$items[] = self::n('group', 'item', ['tag' => 'li'], [$icon, self::n('text', 'value', ['tag' => $kind === 'address' ? 'address' : 'span', 'content' => ['text' => $label]])]);
			}
		}
		$map = null;
		if (is_array($params['map'] ?? null) && $params['map'] !== []) {
			$map = self::n('map', 'map', ['content' => array_filter($params['map'], static fn ($v): bool => $v !== null)]);
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::n('group', 'list', ['tag' => 'ul'], $items),
			$map,
		]];
	}

	protected function features(): array
	{
		return ['icon'];
	}

	public function example(): array
	{
		return ['type' => 'contacts', 'params' => ['title' => 'Contacts', 'items' => [['kind' => 'phone', 'value' => '+1 555 0100'], ['kind' => 'whatsapp', 'value' => '+15550100000', 'label' => 'WhatsApp'], ['kind' => 'address', 'value' => '1 Main Street, Springfield']]]];
	}
}
