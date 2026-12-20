<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Types;

/**
 * Registry of messengers for actions of type "messenger" (extensible): filter FILTER
 * (array $messengers): array — id => {title, to: phone|username|phone_or_username, username?: PCRE,
 * web: https template ({digits} — number without "+", {user} — username) | null, web_phone?: template for numbers,
 * text: query parameter of the prefilled message | null, app?: deep link for the client script (scheme from
 * APP_SCHEMES), app_text?: its message parameter}.
 */
final class Messengers
{
	public const FILTER = 'trl_actions_messengers';

	public const APP_SCHEMES = ['viber'];

	public const BUILTIN = [
		'whatsapp' => ['title' => 'WhatsApp', 'to' => 'phone', 'web' => 'https://wa.me/{digits}', 'text' => 'text'],
		'telegram' => ['title' => 'Telegram', 'to' => 'phone_or_username', 'username' => '/^[A-Za-z][A-Za-z0-9_]{3,31}$/D', 'web' => 'https://t.me/{user}', 'web_phone' => 'https://t.me/+{digits}', 'text' => 'text'],
		'viber' => ['title' => 'Viber', 'to' => 'phone', 'web' => null, 'text' => null, 'app' => 'viber://chat?number=%2B{digits}', 'app_text' => 'draft'],
		'max' => ['title' => 'MAX', 'to' => 'username', 'username' => '/^[A-Za-z0-9_.\-\/]{2,100}$/D', 'web' => 'https://max.ru/{user}', 'text' => null],
	];

	/** @var array<string, array>|null */
	private ?array $all = null;

	/** @return array<string, array> */
	public function all(): array
	{
		if ($this->all === null) {
			$list = function_exists('apply_filters') ? apply_filters(self::FILTER, self::BUILTIN) : self::BUILTIN;
			$this->all = [];
			foreach (is_array($list) ? $list : self::BUILTIN as $id => $m) {
				if (is_string($id) && preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $id) === 1 && is_array($m) && self::valid($m)) {
					$this->all[$id] = $m + ['text' => null, 'web' => null, 'title' => $id];
				}
			}
		}
		return $this->all;
	}

	public function get(string $id): ?array
	{
		return $this->all()[$id] ?? null;
	}

	private static function valid(array $m): bool
	{
		foreach (['web', 'web_phone'] as $k) {
			if (isset($m[$k]) && (!is_string($m[$k]) || !str_starts_with($m[$k], 'https://'))) {
				return false;
			}
		}
		if (isset($m['app']) && (!is_string($m['app']) || !in_array(strtolower((string) strstr($m['app'], ':', true)), self::APP_SCHEMES, true))) {
			return false;
		}
		return in_array($m['to'] ?? null, ['phone', 'username', 'phone_or_username'], true) && (isset($m['web']) || isset($m['app']));
	}

	public function describe(): array
	{
		$out = [];
		foreach ($this->all() as $id => $m) {
			$out[] = ['id' => $id, 'title' => $m['title'], 'to' => $m['to'], 'prefilled_message' => $m['text'] !== null || isset($m['app_text']), 'web_link' => $m['web'], 'app_link' => $m['app'] ?? null];
		}
		return $out;
	}
}
