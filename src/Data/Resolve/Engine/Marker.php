<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data\Resolve\Engine;

/**
 * Special results of value resolution (never leave the Resolver):
 * MISSING — no value (unknown variable, no value, cycle); OFF — explicitly disabled ({"$off": true});
 * HIDDEN — outside its validity window with on_expire = hide; REMOVE — drop the key silently.
 */
final class Marker
{
	public const MISSING = 'missing';
	public const OFF = 'off';
	public const HIDDEN = 'hidden';
	public const REMOVE = 'remove';

	/** @var array<string, self> */
	private static array $all = [];

	private function __construct(public readonly string $kind)
	{
	}

	public static function of(string $kind): self
	{
		return self::$all[$kind] ??= new self($kind);
	}

	public static function missing(): self
	{
		return self::of(self::MISSING);
	}

	public static function off(): self
	{
		return self::of(self::OFF);
	}

	public static function hidden(): self
	{
		return self::of(self::HIDDEN);
	}

	public static function remove(): self
	{
		return self::of(self::REMOVE);
	}

	public static function is(mixed $v, ?string $kind = null): bool
	{
		return $v instanceof self && ($kind === null || $v->kind === $kind);
	}
}
