<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Core\Html as CoreHtml;

/**
 * HTML output helpers of the components module. Agent data is plain text: it is encoded faithfully by
 * Core\Html::esc (existing entities encoded too, invalid UTF-8 replaced, no WordPress filters).
 */
final class Html
{
	public const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

	/** Tags whose content is phrasing content only (a block child would be moved out by the parser). */
	public const PHRASING_PARENTS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'span', 'button', 'small', 'strong', 'em', 'b', 'i', 'q', 'cite', 'time', 'code', 'mark', 'sub', 'sup', 's', 'u', 'abbr', 'data', 'dfn', 'kbd', 'samp', 'var', 'label', 'caption', 'pre', 'legend'];

	/** Phrasing elements (may appear inside a paragraph). */
	public const PHRASING = ['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'button', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'iframe', 'img', 'ins', 'kbd', 'label', 'mark', 'picture', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'svg', 'time', 'u', 'var', 'video', 'wbr'];

	public static function text(string|int|float|null $s): string
	{
		return CoreHtml::esc((string) $s);
	}

	public static function attr(string|int|float|null $s): string
	{
		return CoreHtml::esc((string) $s);
	}

	/** Plain text with line breaks kept as <br>. */
	public static function textWithBreaks(string $s): string
	{
		$s = str_replace(["\r\n", "\r"], "\n", $s);
		return implode('<br>', array_map(self::text(...), explode("\n", $s)));
	}

	/**
	 * Serialize attributes. Names must already be validated (allowlists); values: true → bare
	 * attribute, false/null → omitted, arrays → space-joined tokens.
	 *
	 * @param array<string, mixed> $attrs
	 */
	public static function attrs(array $attrs): string
	{
		$out = '';
		foreach ($attrs as $name => $value) {
			$name = (string) $name;
			if ($value === null || $value === false || !preg_match('/^[a-z][a-z0-9_.:-]*$/', $name)) {
				continue;
			}
			if (is_array($value)) {
				$value = implode(' ', array_filter(array_map('strval', $value), static fn (string $v): bool => $v !== ''));
				if ($value === '') {
					continue;
				}
			}
			$out .= $value === true ? ' ' . $name : ' ' . $name . '="' . self::attr((string) $value) . '"';
		}
		return $out;
	}

	public static function open(string $tag, array $attrs = []): string
	{
		return '<' . $tag . self::attrs($attrs) . '>';
	}

	/** Whole element; void elements get no closing tag and no content. */
	public static function el(string $tag, array $attrs = [], string $inner = ''): string
	{
		if (in_array($tag, self::VOID, true)) {
			return self::open($tag, $attrs);
		}
		return self::open($tag, $attrs) . $inner . '</' . $tag . '>';
	}

	/** Visually hidden text for assistive technology. */
	public static function srOnly(string $text): string
	{
		return '<span class="trl-sr-only">' . self::text($text) . '</span>';
	}

	/** Class token check: CSS identifier, not in the module's reserved "trl-" namespace. */
	public static function isAgentClass(string $c): bool
	{
		return preg_match('/^-?[_a-zA-Z][_a-zA-Z0-9-]{0,99}$/D', $c) === 1 && !str_starts_with(strtolower($c), 'trl-');
	}

	/** CSS-safe form of a node id for class names and generated element ids. */
	public static function cssId(string $id): string
	{
		return strtolower((string) preg_replace('/[^A-Za-z0-9_-]/', '-', $id));
	}

	/** JSON for a data-* attribute (escaped again by attrs()). */
	public static function json(mixed $value): string
	{
		return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
