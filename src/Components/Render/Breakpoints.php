<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Breakpoint widths for the module's own CSS (navigation collapse): a CSS length as given, or a
 * breakpoint name looked up in the landing document (styles.breakpoints — style module), then the
 * style module default style.breakpoints, then a built-in fallback.
 */
final class Breakpoints
{
	public const FALLBACK = ['sm' => 640, 'md' => 768, 'lg' => 1024, 'xl' => 1280, 'xxl' => 1536];

	public const LENGTH = '/^\d{1,5}(\.\d{1,3})?(px|em|rem)$/D';

	public static function minWidth(Kit $kit, RenderContext $ctx, mixed $value): ?string
	{
		if (!is_string($value) || $value === '' || $value === 'never') {
			return null;
		}
		if (preg_match(self::LENGTH, $value) === 1) {
			return $value;
		}
		foreach ([$ctx->state->doc['styles']['breakpoints'] ?? null, $kit->settings->get(null, 'style.breakpoints')] as $map) {
			if (is_array($map) && array_key_exists($value, $map)) {
				$w = self::width($map[$value]);
				if ($w !== null) {
					return $w;
				}
			}
		}
		return isset(self::FALLBACK[$value]) ? self::FALLBACK[$value] . 'px' : null;
	}

	private static function width(mixed $v): ?string
	{
		if (is_int($v) || is_float($v)) {
			return ((string) (0 + $v)) . 'px';
		}
		if (is_string($v) && preg_match(self::LENGTH, $v) === 1) {
			return $v;
		}
		if (is_array($v)) {
			foreach (['min', 'min_width', 'minWidth', 'width'] as $k) {
				if (isset($v[$k])) {
					return self::width($v[$k]);
				}
			}
		}
		return null;
	}
}
