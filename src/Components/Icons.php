<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

/**
 * Built-in interface icons (24×24, stroke, currentColor) for the icon component and the module's
 * own controls (menu, close, chevrons). The agent can also give its own SVG (sanitized) or a media
 * file.
 */
final class Icons
{
	/** name => inner SVG markup (trusted, written here) */
	private const ICONS = [
		'menu' => '<path d="M3 6h18M3 12h18M3 18h18"/>',
		'close' => '<path d="M6 6l12 12M18 6L6 18"/>',
		'chevron-down' => '<path d="M6 9l6 6 6-6"/>',
		'chevron-up' => '<path d="M6 15l6-6 6 6"/>',
		'chevron-left' => '<path d="M15 6l-6 6 6 6"/>',
		'chevron-right' => '<path d="M9 6l6 6-6 6"/>',
		'arrow-right' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
		'arrow-left' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
		'arrow-up' => '<path d="M12 19V5M6 11l6-6 6 6"/>',
		'arrow-down' => '<path d="M12 5v14M6 13l6 6 6-6"/>',
		'check' => '<path d="M5 12.5l4.5 4.5L19 7"/>',
		'plus' => '<path d="M12 5v14M5 12h14"/>',
		'minus' => '<path d="M5 12h14"/>',
		'phone' => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a1 1 0 0 1-1 1A16 16 0 0 1 4 5a1 1 0 0 1 1-1z"/>',
		'mail' => '<path d="M3 6h18v12H3z"/><path d="M3 7l9 6 9-6"/>',
		'map-pin' => '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
		'external-link' => '<path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/>',
		'star' => '<path d="M12 3l2.8 5.8 6.2.8-4.5 4.4 1.1 6.2-5.6-2.9-5.6 2.9 1.1-6.2L3 9.6l6.2-.8z"/>',
		'copy' => '<path d="M9 9h11v11H9z"/><path d="M5 15H4V4h11v1"/>',
		'play' => '<path d="M8 5l11 7-11 7z"/>',
		'pause' => '<path d="M9 5v14M15 5v14"/>',
		'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
		'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'calendar' => '<path d="M4 6h16v14H4z"/><path d="M4 10h16M8 3v4M16 3v4"/>',
		'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
		'info' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/>',
		'alert' => '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18v.5"/>',
		'message' => '<path d="M4 5h16v11H9l-5 4z"/>',
		'send' => '<path d="M21 3L3 10.5l7 2.5 2.5 7z"/><path d="M10 13L21 3"/>',
		'home' => '<path d="M3 11l9-8 9 8M5 10v10h14V10"/>',
		'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
		'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
		'heart' => '<path d="M12 20s-7-4.5-7-10a4 4 0 0 1 7-2.5A4 4 0 0 1 19 10c0 5.5-7 10-7 10z"/>',
		'car' => '<path d="M5 16V11l2-5h10l2 5v5M3 16h18v3H3z"/><circle cx="7.5" cy="16" r="1.5"/><circle cx="16.5" cy="16" r="1.5"/>',
		'plane' => '<path d="M3 13l18-7-5 14-4-6z"/><path d="M12 14l9-8"/>',
		'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5L19 19M5 19l1.5-1.5M17.5 6.5L19 5"/>',
		'shield' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
		'wallet' => '<path d="M3 7h18v12H3z"/><path d="M16 13h2M3 7l12-4v4"/>',
	];

	/** @return list<string> */
	public static function names(): array
	{
		return array_keys(self::ICONS);
	}

	public static function has(string $name): bool
	{
		return isset(self::ICONS[$name]);
	}

	/**
	 * @param string|null $label accessible name; null — decorative (aria-hidden)
	 * @param array<string, mixed> $attrs extra attributes (class, id…), already validated
	 */
	public static function svg(string $name, ?string $label = null, array $attrs = []): string
	{
		if (!isset(self::ICONS[$name])) {
			return '';
		}
		$class = trim('trl-icon ' . (string) ($attrs['class'] ?? ''));
		unset($attrs['class']);
		$base = ['class' => $class, 'viewBox' => '0 0 24 24', 'width' => '24', 'height' => '24', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '2', 'stroke-linecap' => 'round', 'stroke-linejoin' => 'round'];
		$a11y = $label === null || $label === '' ? ['aria-hidden' => 'true', 'focusable' => 'false'] : ['role' => 'img', 'aria-label' => $label];
		return '<svg' . self::svgAttrs($base + $attrs + $a11y) . '>' . self::ICONS[$name] . '</svg>';
	}

	/** SVG attribute names keep their case (viewBox). */
	private static function svgAttrs(array $attrs): string
	{
		$out = '';
		foreach ($attrs as $k => $v) {
			if ($v === null || $v === false || !preg_match('/^[a-zA-Z][a-zA-Z0-9_.:-]*$/', (string) $k)) {
				continue;
			}
			$out .= $v === true ? ' ' . $k : ' ' . $k . '="' . Html::attr((string) $v) . '"';
		}
		return $out;
	}
}
