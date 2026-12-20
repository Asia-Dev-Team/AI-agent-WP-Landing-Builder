<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

/**
 * Validation and render issues: errors, warnings, info. Errors of technical integrity
 * (blocking = true) stop publishing; recommendations never change agent data.
 *
 * Shape: { level, code, message, path, entity_id, blocking } (+ optional "allowed").
 */
final class Issues
{
	public const ERROR = 'error';
	public const WARNING = 'warning';
	public const INFO = 'info';

	public static function make(string $level, string $code, string $message, ?string $path = null, ?string $entityId = null, ?bool $blocking = null, array $extra = []): array
	{
		return [
			'level' => $level,
			'code' => $code,
			'message' => $message,
			'path' => $path,
			'entity_id' => $entityId,
			'blocking' => $blocking ?? ($level === self::ERROR),
		] + $extra;
	}

	public static function error(string $code, string $message, ?string $path = null, ?string $entityId = null): array
	{
		return self::make(self::ERROR, $code, $message, $path, $entityId, true);
	}

	public static function warning(string $code, string $message, ?string $path = null, ?string $entityId = null): array
	{
		return self::make(self::WARNING, $code, $message, $path, $entityId, false);
	}

	public static function info(string $code, string $message, ?string $path = null, ?string $entityId = null): array
	{
		return self::make(self::INFO, $code, $message, $path, $entityId, false);
	}

	/** @param list<array> $issues */
	public static function hasBlocking(array $issues): bool
	{
		foreach ($issues as $i) {
			if (!empty($i['blocking'])) {
				return true;
			}
		}
		return false;
	}

	/** @param list<array> $issues @return array{errors:list<array>, warnings:list<array>, info:list<array>} */
	public static function group(array $issues): array
	{
		$out = ['errors' => [], 'warnings' => [], 'info' => []];
		foreach ($issues as $i) {
			$out[match ($i['level'] ?? self::ERROR) { self::WARNING => 'warnings', self::INFO => 'info', default => 'errors' }][] = $i;
		}
		return $out;
	}
}
