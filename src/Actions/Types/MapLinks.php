<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Actions\Types;

use AsiaDevTeam\LandingBuilder\Actions\Support\Url;

/**
 * Map links: {provider: google|yandex, query | lat+lng, zoom? (Yandex place), mode: place|directions}.
 */
final class MapLinks
{
	public const PROVIDERS = ['google', 'yandex'];

	/** @return list<string> */
	public function ids(): array
	{
		return self::PROVIDERS;
	}

	public function build(string $provider, array $map): ?string
	{
		if (!self::hasPlace($map)) {
			return null;
		}
		return match ($provider) {
			'google' => self::google($map),
			'yandex' => self::yandex($map),
			default => null,
		};
	}

	public static function hasPlace(array $map): bool
	{
		return self::coords($map) !== null || (is_string($map['query'] ?? null) && trim($map['query']) !== '');
	}

	/** @return array{0: string, 1: string}|null */
	public static function coords(array $map): ?array
	{
		$lat = $map['lat'] ?? null;
		$lng = $map['lng'] ?? null;
		if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
			return null;
		}
		$f = static fn (float $v): string => rtrim(rtrim(sprintf('%.7F', $v), '0'), '.');
		return [$f((float) $lat), $f((float) $lng)];
	}

	private static function q(array $map): string
	{
		$c = self::coords($map);
		return $c !== null ? $c[0] . ',' . $c[1] : trim((string) $map['query']);
	}

	private static function google(array $map): string
	{
		return ($map['mode'] ?? 'place') === 'directions'
			? Url::fromParts('https://www.google.com/maps/dir/', [['api', '1'], ['destination', self::q($map)]])
			: Url::fromParts('https://www.google.com/maps/search/', [['api', '1'], ['query', self::q($map)]]);
	}

	private static function yandex(array $map): string
	{
		$c = self::coords($map);
		if (($map['mode'] ?? 'place') === 'directions') {
			return Url::fromParts('https://yandex.ru/maps/', [['rtext', '~' . self::q($map)], ['rtt', 'auto']]);
		}
		if ($c !== null) {
			$z = is_int($map['zoom'] ?? null) ? max(1, min(21, $map['zoom'])) : 16;
			return Url::fromParts('https://yandex.ru/maps/', [['pt', $c[1] . ',' . $c[0]], ['z', (string) $z], ['l', 'map']]);
		}
		return Url::fromParts('https://yandex.ru/maps/', [['text', self::q($map)]]);
	}
}
