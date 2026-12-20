<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * File name chosen by the agent before the upload: kept as given — Cyrillic included — except
 * what is unsafe in a file name; the extension always matches the content (FileSniffer).
 * WordPress sanitize_file_name() runs afterwards (spaces → "-", special characters removed, double
 * extensions defused), without cyr2lat's transliteration for the time of the upload.
 */
final class FileName
{
	public const MAX_LENGTH = 180;

	/**
	 * @return string "name.ext"
	 * @throws TrlException trl_media_bad_filename (reason: empty, too_long, extension_mismatch)
	 */
	public static function prepare(string $desired, string $kind, string $path = '/filename'): string
	{
		$name = trim($desired);
		if (class_exists(\Normalizer::class)) {
			$name = (string) (\Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name);
		}
		$name = (string) preg_replace('~^.*[/\\\\]~', '', $name);
		$name = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
		$name = trim($name, " \t.");
		$allowed = FileSniffer::extensions($kind);
		if ($name === '') {
			throw TrlException::of('trl_media_bad_filename', 'The file name is empty.', $path, null, 'empty');
		}
		$base = $name;
		$ext = $allowed[0] ?? '';
		if (preg_match('/^(.*)\.([A-Za-z0-9]{1,5})$/Du', $name, $m) === 1) {
			$given = strtolower($m[2]);
			if (!in_array($given, $allowed, true)) {
				throw TrlException::of('trl_media_bad_filename', "The extension .{$given} does not match the file content ({$kind}).", $path, null, 'extension_mismatch', $allowed);
			}
			$base = $m[1];
			$ext = $given;
		}
		$base = trim($base, " .-_\t");
		if ($base === '') {
			throw TrlException::of('trl_media_bad_filename', 'The file name has no name part.', $path, null, 'empty');
		}
		if (mb_strlen($base) > self::MAX_LENGTH) {
			throw TrlException::of('trl_media_bad_filename', 'The file name is longer than ' . self::MAX_LENGTH . ' characters.', $path, null, 'too_long', [self::MAX_LENGTH]);
		}
		return $base . '.' . $ext;
	}

	/** File name from a Content-Disposition header (filename* of RFC 5987 first), '' if none. */
	public static function fromContentDisposition(string $header): string
	{
		if (preg_match("/filename\\*\\s*=\\s*(?:UTF-8|utf-8)''([^;]+)/", $header, $m) === 1) {
			return rawurldecode(trim($m[1], " \t\"'"));
		}
		if (preg_match('/filename\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/', $header, $m) === 1) {
			return stripcslashes($m[1]);
		}
		if (preg_match('/filename\s*=\s*([^;]+)/', $header, $m) === 1) {
			return trim($m[1]);
		}
		return '';
	}
}
