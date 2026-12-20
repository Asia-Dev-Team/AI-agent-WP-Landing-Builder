<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Core\Defaults;

/**
 * Effective values of the module's settings for one landing: the landing document "settings"
 * section (overrides of constructor defaults by key; the Resolver puts inherited project values
 * there) over the constructor defaults (GET/PATCH /defaults). {"$off": true} — disabled (null).
 * Interface strings (components.i18n) are looked up by the landing language with a per-key
 * fallback to English.
 */
final class Settings
{
	public const BUILTIN_I18N = [
		'ru' => [
			'skip_link' => 'Перейти к содержимому',
			'new_window' => '(откроется в новой вкладке)',
			'menu' => 'Меню',
			'close' => 'Закрыть',
			'prev' => 'Предыдущий слайд',
			'next' => 'Следующий слайд',
			'carousel' => 'карусель',
			'slide' => 'слайд',
			'slide_of' => '%1$s из %2$s',
			'go_to_slide' => 'Слайд %s',
			'pause' => 'Остановить прокрутку',
			'play' => 'Запустить прокрутку',
			'copied' => 'Скопировано',
			'copy_failed' => 'Не удалось скопировать',
			'play_video' => 'Смотреть видео: %s',
			'video' => 'Видео',
			'show_map' => 'Показать карту: %s',
			'map' => 'Карта',
			'open_map' => 'Открыть карту',
			'language' => 'Язык',
			'rating' => 'Оценка: %1$s из %2$s',
			'yes' => 'Да',
			'no' => 'Нет',
			'submenu' => 'Подменю: %s',
			'table' => 'Таблица',
			'tabs' => 'Вкладки',
			'dialog' => 'Диалоговое окно',
		],
		'en' => [
			'skip_link' => 'Skip to content',
			'new_window' => '(opens in a new tab)',
			'menu' => 'Menu',
			'close' => 'Close',
			'prev' => 'Previous slide',
			'next' => 'Next slide',
			'carousel' => 'carousel',
			'slide' => 'slide',
			'slide_of' => '%1$s of %2$s',
			'go_to_slide' => 'Slide %s',
			'pause' => 'Stop rotation',
			'play' => 'Start rotation',
			'copied' => 'Copied',
			'copy_failed' => 'Could not copy',
			'play_video' => 'Play video: %s',
			'video' => 'Video',
			'show_map' => 'Show map: %s',
			'map' => 'Map',
			'open_map' => 'Open map',
			'language' => 'Language',
			'rating' => 'Rating: %1$s out of %2$s',
			'yes' => 'Yes',
			'no' => 'No',
			'submenu' => 'Submenu: %s',
			'table' => 'Table',
			'tabs' => 'Tabs',
			'dialog' => 'Dialog',
		],
	];

	public function __construct(private readonly ?Defaults $defaults = null)
	{
	}

	public function get(?array $doc, string $key, mixed $fallback = null): mixed
	{
		$settings = is_array($doc['settings'] ?? null) ? $doc['settings'] : [];
		if (array_key_exists($key, $settings)) {
			$v = $settings[$key];
			if (is_array($v) && ($v['$off'] ?? false) === true) {
				return null;
			}
			if ($v !== null) {
				return $v;
			}
		}
		if ($this->defaults !== null && $this->defaults->has($key)) {
			return $this->defaults->get($key);
		}
		return $fallback;
	}

	/** Primary language subtag of the landing ("ru" for "ru-TH"). */
	public static function lang(?array $doc): string
	{
		$lang = strtolower((string) ($doc['meta']['lang'] ?? 'ru'));
		$primary = explode('-', $lang)[0];
		return preg_match('/^[a-z]{2,3}$/', $primary) ? $primary : 'ru';
	}

	/** @return array<string, string> interface strings for the landing language */
	public function strings(?array $doc): array
	{
		$map = self::BUILTIN_I18N;
		$defaults = $this->get(null, 'components.i18n');
		$own = is_array($doc['settings']['components.i18n'] ?? null) ? $doc['settings']['components.i18n'] : [];
		foreach ([$defaults, $own] as $layer) {
			if (!is_array($layer)) {
				continue;
			}
			foreach ($layer as $lang => $strings) {
				if (is_string($lang) && is_array($strings)) {
					$map[$lang] = array_replace($map[$lang] ?? [], array_filter($strings, 'is_string'));
				}
			}
		}
		$lang = self::lang($doc);
		return array_replace($map['en'], $map[$lang] ?? []);
	}

	public function t(?array $doc, string $key, string|int ...$args): string
	{
		$s = $this->strings($doc)[$key] ?? $key;
		return self::format($s, ...$args);
	}

	/** "%1$s of %2$s" / "%s" substitution without sprintf (agent-editable templates never throw). */
	public static function format(string $tpl, string|int ...$args): string
	{
		$map = [];
		foreach ($args as $i => $a) {
			$map['%' . ($i + 1) . '$s'] = (string) $a;
		}
		$out = strtr($tpl, $map);
		if ($args !== [] && str_contains($out, '%s')) {
			$out = preg_replace('/%s/', str_replace(['\\', '$'], ['\\\\', '\\$'], (string) $args[0]), $out, 1) ?? $out;
		}
		return $out;
	}
}
