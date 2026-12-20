<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components;

use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;

/**
 * HTML attributes the agent may set on a node ("attrs"):
 * aria-*, role, data-* (except data-trl-*, reserved for the client core), id, title, lang, dir,
 * tabindex (-1 or 0), translate, hidden, inert, popover attributes. Never on* handlers, style,
 * URLs (href/src come from typed content fields checked by UrlPolicy).
 */
final class AttrPolicy
{
	public const NAME_PATTERN = '^(?:id|title|lang|dir|tabindex|role|translate|hidden|inert|popover|popovertarget|popovertargetaction|aria-[a-z]+|data-(?!trl-)[a-z0-9][a-z0-9._-]*)$';

	public const ID_PATTERN = '^(?![Tt][Rr][Ll]-)[A-Za-z][A-Za-z0-9_-]{0,99}$';

	public const LANG_PATTERN = '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$';

	public static function schema(): array
	{
		return [
			'type' => 'object',
			'description' => 'Allowed HTML attributes: aria-*, role, data-* (not data-trl-*), id, title, lang, dir, tabindex (-1|0), translate, hidden, inert, popover, popovertarget, popovertargetaction. No event handlers, no style, no URLs.',
			'maxProperties' => 60,
			'propertyNames' => ['pattern' => self::NAME_PATTERN],
			'additionalProperties' => ['type' => ['string', 'number', 'boolean'], 'maxLength' => 2000],
			'properties' => [
				'id' => ['type' => 'string', 'pattern' => self::ID_PATTERN, 'description' => 'Element id (prefer "anchor"); must be unique on the page, cannot start with "trl-".'],
				'title' => ['type' => 'string', 'maxLength' => 1000],
				'lang' => ['type' => 'string', 'pattern' => self::LANG_PATTERN],
				'dir' => ['enum' => ['ltr', 'rtl', 'auto']],
				'tabindex' => ['enum' => [-1, 0, '-1', '0'], 'description' => 'Positive tabindex breaks the keyboard order and is not allowed.'],
				'role' => ['enum' => HtmlSanitizer::ARIA_ROLES],
				'translate' => ['enum' => ['yes', 'no']],
				'hidden' => ['enum' => [true, 'until-found', 'hidden']],
				'inert' => ['type' => 'boolean'],
				'popover' => ['enum' => ['auto', 'manual', 'hint', true]],
				'popovertarget' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,99}$'],
				'popovertargetaction' => ['enum' => ['toggle', 'show', 'hide']],
			],
		];
	}

	/**
	 * Safe attribute map from node "attrs" (invalid entries are dropped; the save filter reports them).
	 *
	 * @return array<string, string|bool>
	 */
	public static function clean(mixed $attrs): array
	{
		if (!is_array($attrs)) {
			return [];
		}
		$out = [];
		foreach ($attrs as $name => $value) {
			$name = (string) $name;
			if (self::problem($name, $value) !== null) {
				continue;
			}
			if (is_bool($value)) {
				$out[$name] = (str_starts_with($name, 'aria-') || str_starts_with($name, 'data-')) ? ($value ? 'true' : 'false') : $value;
			} else {
				$out[$name] = (string) $value;
			}
		}
		return $out;
	}

	/** Reason why an attribute is not allowed, null if it is fine. */
	public static function problem(string $name, mixed $value): ?string
	{
		if (preg_match('/' . self::NAME_PATTERN . '/D', $name) !== 1) {
			return str_starts_with(strtolower($name), 'on') ? 'event_handler' : 'attribute_not_allowed';
		}
		if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
			return 'bad_value';
		}
		if (is_string($value) && mb_strlen($value) > 2000) {
			return 'too_long';
		}
		$s = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
		return match ($name) {
			'id', 'popovertarget' => preg_match('/' . self::ID_PATTERN . '/D', $s) === 1 ? null : 'bad_id',
			'lang' => preg_match('/' . self::LANG_PATTERN . '/D', $s) === 1 ? null : 'bad_language',
			'dir' => in_array($s, ['ltr', 'rtl', 'auto'], true) ? null : 'bad_value',
			'tabindex' => in_array($s, ['-1', '0'], true) ? null : 'positive_tabindex',
			'role' => in_array($s, HtmlSanitizer::ARIA_ROLES, true) ? null : 'bad_role',
			'translate' => in_array($s, ['yes', 'no'], true) ? null : 'bad_value',
			'hidden' => ($value === true || in_array($s, ['until-found', 'hidden'], true)) ? null : 'bad_value',
			'inert' => is_bool($value) ? null : 'bad_value',
			'popover' => ($value === true || in_array($s, ['auto', 'manual', 'hint'], true)) ? null : 'bad_value',
			'popovertargetaction' => in_array($s, ['toggle', 'show', 'hide'], true) ? null : 'bad_value',
			default => null,
		};
	}
}
