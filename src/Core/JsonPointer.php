<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonPointer as Pointer;
use AsiaDevTeam\LandingBuilder\Vendor\Swaggest\JsonDiff\JsonPointerException;

/**
 * JSON Pointer (RFC 6901) over decoded JSON — a facade over swaggest/json-diff. Associative arrays
 * and \stdClass are objects (a name token is a member name, "0" included), lists are arrays.
 *
 * Errors — TrlException with one item { path: the pointer, reason }:
 *   trl_bad_request  invalid_pointer (syntax), too_deep (more than Json::MAX_DEPTH tokens)
 *   trl_not_found    path_not_found (nothing there), not_container (a scalar on the way)
 */
final class JsonPointer
{
	/**
	 * "/a/b~1c" → ["a", "b/c"]; "" (the whole document) → [].
	 *
	 * @return list<string>
	 */
	public static function parse(string $pointer): array
	{
		if (!self::isValid($pointer)) {
			throw self::fail('trl_bad_request', 'invalid_pointer', "Invalid JSON Pointer \"{$pointer}\": must be empty or start with \"/\", and \"~\" must be followed by 0 or 1.", $pointer);
		}
		$tokens = array_map('strval', Pointer::splitPath($pointer));
		if (count($tokens) > Json::MAX_DEPTH) {
			throw self::fail('trl_bad_request', 'too_deep', 'The pointer is deeper than ' . Json::MAX_DEPTH . ' levels.', '');
		}
		return $tokens;
	}

	/** Pointer to a child: append("/a", "b/c") → "/a/b~1c". */
	public static function append(string $pointer, string|int $token): string
	{
		return $pointer . '/' . self::escape((string) $token);
	}

	public static function escape(string $token): string
	{
		return Pointer::escapeSegment($token);
	}

	public static function isValid(string $pointer): bool
	{
		return $pointer === '' || ($pointer[0] === '/' && preg_match('/~(?![01])/', $pointer) !== 1);
	}

	/**
	 * Value at the pointer.
	 *
	 * @param string|list<string> $pointer
	 * @throws TrlException
	 */
	public static function get(mixed $doc, string|array $pointer): mixed
	{
		$tokens = is_array($pointer) ? array_map('strval', $pointer) : self::parse($pointer);
		try {
			return Pointer::get($doc, $tokens);
		} catch (JsonPointerException) {
			throw self::notFound($doc, $tokens);
		}
	}

	/** @param string|list<string> $pointer */
	public static function has(mixed $doc, string|array $pointer): bool
	{
		try {
			self::get($doc, $pointer);
			return true;
		} catch (TrlException $e) {
			if ($e->errorCode === 'trl_bad_request') {
				throw $e;
			}
			return false;
		}
	}

	/**
	 * What failed in get(): the message names the first missing member; a scalar on the way is
	 * not_container.
	 *
	 * @param list<string> $tokens
	 */
	private static function notFound(mixed $doc, array $tokens): TrlException
	{
		$pointer = Pointer::buildPath($tokens);
		$node = $doc;
		$i = 0;
		foreach ($tokens as $i => $token) {
			if (!is_array($node) && !$node instanceof \stdClass) {
				$at = Pointer::buildPath(array_slice($tokens, 0, $i));
				return self::fail('trl_not_found', 'not_container', "Cannot address \"{$token}\" inside a " . get_debug_type($node) . " value (at \"{$at}\").", $pointer);
			}
			try {
				$node = Pointer::get($node, [$token]);
			} catch (JsonPointerException) {
				break;
			}
		}
		$missing = Pointer::buildPath(array_slice($tokens, 0, $i + 1));
		return self::fail('trl_not_found', 'path_not_found', "Path not found: \"{$missing}\" does not exist.", $pointer);
	}

	private static function fail(string $code, string $reason, string $message, string $pointer): TrlException
	{
		return new TrlException($code, $message, [Errors::item($code, $message, $pointer, null, $reason)]);
	}
}
