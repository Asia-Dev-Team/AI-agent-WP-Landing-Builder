<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssError;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;

/**
 * Re-check of a value the Resolver substituted from a variable (filter Hooks::RESOLVE_VALUE_CHECK):
 * a CSS declaration of a node style, a landing rule or keyframes, a token, a media query. An error
 * drops the value in the computed state early; the compiler re-validates everything anyway.
 */
final class ValueCheck
{
	private const BLOCKS = ['base', 'states', 'pseudo'];

	public function __construct(private readonly CssValueValidator $values, private readonly Conditions $conditions)
	{
	}

	/** @param list<array> $errors */
	public function filter(array $errors, string $path, mixed $value, mixed $original = null, ?string $landingId = null): array
	{
		$e = $this->check($path, $value);
		return $e === null ? $errors : [...$errors, $e];
	}

	/** Error item for an invalid value at a style path; null — valid or not a style path. */
	public function check(string $path, mixed $value): ?array
	{
		try {
			$t = JsonPointer::parse($path);
		} catch (\Throwable) {
			return null;
		}
		// tokens of the landing or of a node → custom property --<flat name>
		if (($t[0] ?? '') === 'tokens' && count($t) > 1) {
			return $this->value('--' . implode('-', array_slice($t, 1)), $value, $path);
		}
		if (($t[0] ?? '') === 'tree' && ($t[1] ?? '') === 'nodes' && ($t[3] ?? '') === 'tokens' && count($t) > 4) {
			return $this->value('--' . implode('-', array_slice($t, 4)), $value, $path);
		}
		if (($t[0] ?? '') === 'tree' && ($t[1] ?? '') === 'nodes' && ($t[3] ?? '') === 'style') {
			return $this->style(array_slice($t, 4), $value, $path);
		}
		if (($t[0] ?? '') === 'styles' && ($t[1] ?? '') === 'rules' && isset($t[2])) {
			return $this->style(array_slice($t, 3), $value, $path);
		}
		if (($t[0] ?? '') === 'styles' && ($t[1] ?? '') === 'keyframes' && isset($t[4])) {
			return $this->value($t[4], $value, $path);
		}
		return null;
	}

	/** @param list<string> $t path inside a style object */
	private function style(array $t, mixed $value, string $path): ?array
	{
		if (($t[0] ?? '') === 'bp' && isset($t[1])) {
			$t = array_slice($t, 2);
		} elseif (($t[0] ?? '') === 'media' && isset($t[1])) {
			if (($t[2] ?? '') === 'query' && count($t) === 3) {
				if (!is_string($value)) {
					return $this->error('bad_media', 'A media query is a string.', $path);
				}
				try {
					$this->conditions->mediaString($value);
					return null;
				} catch (CssError $e) {
					return $this->error($e->reason, $e->getMessage(), $path);
				}
			}
			$t = array_slice($t, 2);
		}
		$block = $t[0] ?? '';
		if (!in_array($block, self::BLOCKS, true)) {
			return null;
		}
		$prop = $block === 'base' ? ($t[1] ?? null) : ($t[2] ?? null);
		return $prop === null ? null : $this->value($prop, $value, $path);
	}

	private function value(string $property, mixed $value, string $path): ?array
	{
		$e = $this->values->validate($property, $value);
		if ($e === null) {
			return null;
		}
		$e['path'] = $path;
		$e['message'] = '"' . $property . '": ' . $e['message'];
		return $e;
	}

	private function error(string $reason, string $message, string $path): array
	{
		return \AsiaDevTeam\LandingBuilder\Core\Errors::item('trl_style_bad_media', $message, $path, null, $reason);
	}
}
