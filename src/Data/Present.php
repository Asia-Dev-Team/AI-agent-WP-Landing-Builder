<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Data;

/** Small formatting helpers for API responses of the data module. */
final class Present
{
	/** "<name> · <id>": the agent journal of AI-agent WP Access casts "id" to a number, so the title carries the ID. */
	public static function title(string $name, string $id): string
	{
		$name = trim($name);
		return $name === '' ? $id : "{$name} · {$id}";
	}

	/** Database DATETIME (UTC) → ISO 8601 "2026-12-19T10:00:00Z"; null stays null. */
	public static function date(mixed $value): ?string
	{
		if ($value === null || $value === '') {
			return null;
		}
		$s = (string) $value;
		if (preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})(\.\d+)?$/D', $s, $m) === 1) {
			return "{$m[1]}T{$m[2]}Z";
		}
		return $s;
	}

	public static function nullableInt(mixed $value): ?int
	{
		return $value === null || $value === '' ? null : (int) $value;
	}

	public static function nullableString(mixed $value): ?string
	{
		return $value === null || $value === '' ? null : (string) $value;
	}
}
