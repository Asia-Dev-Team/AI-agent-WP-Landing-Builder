<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Media;

/**
 * File type by content, not by name or the client's Content-Type (safe handling of media).
 * Kinds and their MIME type and extensions are a fixed catalog: the extension of a stored file always
 * matches its content, so nginx serves it with the right type and no polyglot can be run as another type.
 */
final class FileSniffer
{
	/** kind => [mime, extensions (first — default), group] */
	public const KINDS = [
		'jpeg' => ['image/jpeg', ['jpg', 'jpeg', 'jpe'], 'raster'],
		'png' => ['image/png', ['png'], 'raster'],
		'gif' => ['image/gif', ['gif'], 'raster'],
		'webp' => ['image/webp', ['webp'], 'raster'],
		'avif' => ['image/avif', ['avif'], 'raster'],
		'svg' => ['image/svg+xml', ['svg'], 'svg'],
		'ico' => ['image/x-icon', ['ico'], 'icon'],
		'mp4' => ['video/mp4', ['mp4', 'm4v'], 'video'],
		'webm' => ['video/webm', ['webm'], 'video'],
		'pdf' => ['application/pdf', ['pdf'], 'document'],
	];

	private const IMAGETYPES = [
		'jpeg' => IMAGETYPE_JPEG,
		'png' => IMAGETYPE_PNG,
		'gif' => IMAGETYPE_GIF,
		'webp' => IMAGETYPE_WEBP,
		'ico' => IMAGETYPE_ICO,
	];

	private const MP4_BRANDS = ['isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1', 'M4V ', 'M4VP', 'dash', 'MSNV', 'f4v '];

	/** Kind of the content, or null when it is none of the catalog. */
	public static function detect(string $bytes): ?string
	{
		$head = substr($bytes, 0, 64);
		if (str_starts_with($head, "\xFF\xD8\xFF")) {
			return 'jpeg';
		}
		if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
			return 'png';
		}
		if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
			return 'gif';
		}
		if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
			return 'webp';
		}
		if (substr($head, 4, 4) === 'ftyp') {
			$brands = self::ftypBrands($bytes);
			if ($brands !== [] && in_array($brands[0], ['avif', 'avis'], true)) {
				return 'avif';
			}
			if ($brands !== [] && in_array($brands[0], ['mif1', 'msf1'], true) && (in_array('avif', $brands, true) || in_array('avis', $brands, true))) {
				return 'avif';
			}
			if ($brands !== [] && in_array($brands[0], self::MP4_BRANDS, true)) {
				return 'mp4';
			}
			return null;
		}
		if (str_starts_with($head, "\x1A\x45\xDF\xA3") && str_contains($head, 'webm')) {
			return 'webm';
		}
		if (str_starts_with($head, '%PDF-')) {
			return 'pdf';
		}
		if (str_starts_with($head, "\x00\x00\x01\x00")) {
			return self::isIco($bytes) ? 'ico' : null;
		}
		if (self::looksLikeSvg($bytes)) {
			return 'svg';
		}
		return null;
	}

	public static function mime(string $kind): string
	{
		return self::KINDS[$kind][0] ?? 'application/octet-stream';
	}

	/** @return list<string> */
	public static function extensions(string $kind): array
	{
		return self::KINDS[$kind][1] ?? [];
	}

	/** raster | svg | icon | video | document | other */
	public static function group(string $kind): string
	{
		return self::KINDS[$kind][2] ?? 'other';
	}

	/** Kind of a stored MIME type ('' if outside the catalog). */
	public static function kindOfMime(string $mime): string
	{
		foreach (self::KINDS as $kind => $def) {
			if ($def[0] === $mime) {
				return $kind;
			}
		}
		return match ($mime) {
			'image/vnd.microsoft.icon', 'image/ico' => 'ico',
			'image/jpg', 'image/pjpeg' => 'jpeg',
			default => '',
		};
	}

	/**
	 * Width and height of a raster image or icon, checked against the kind: null when the content
	 * cannot be read as that image type (truncated or forged file).
	 *
	 * @return array{0: int, 1: int}|null
	 */
	public static function dimensions(string $kind, string $bytes): ?array
	{
		if ($kind === 'avif') {
			$info = @getimagesizefromstring($bytes);
			if (is_array($info) && defined('IMAGETYPE_AVIF') && ($info[2] ?? null) === constant('IMAGETYPE_AVIF') && $info[0] > 0 && $info[1] > 0) {
				return [(int) $info[0], (int) $info[1]];
			}
			return self::avifDimensions($bytes);
		}
		if (!isset(self::IMAGETYPES[$kind])) {
			return null;
		}
		$info = @getimagesizefromstring($bytes);
		if (!is_array($info) || ($info[2] ?? null) !== self::IMAGETYPES[$kind]) {
			return null;
		}
		if ($kind === 'ico') {
			return [max(1, (int) $info[0]), max(1, (int) $info[1])];
		}
		return ((int) $info[0] > 0 && (int) $info[1] > 0) ? [(int) $info[0], (int) $info[1]] : null;
	}

	/**
	 * The image really decodes (a header alone can be forged: "GIF89a<?php …" has plausible dimensions).
	 * GD decodes JPEG, PNG, GIF and WebP up to $maxPixels; AVIF and larger images are checked by Imagick
	 * when it is available (header and structure), else accepted on the header.
	 */
	public static function decodes(string $kind, string $bytes, int $width, int $height, int $maxPixels = 25_000_000): bool
	{
		if (in_array($kind, ['jpeg', 'png', 'gif', 'webp'], true) && function_exists('imagecreatefromstring') && $width * $height <= $maxPixels) {
			$im = @imagecreatefromstring($bytes);
			if ($im === false) {
				return false;
			}
			$ok = imagesx($im) === $width && imagesy($im) === $height;
			unset($im);
			return $ok;
		}
		if (in_array($kind, ['jpeg', 'png', 'gif', 'webp', 'avif'], true) && class_exists(\Imagick::class)) {
			try {
				$im = new \Imagick();
				$im->pingImageBlob($bytes);
				$ok = $im->getImageWidth() === $width && $im->getImageHeight() === $height;
				$im->clear();
				return $ok;
			} catch (\Throwable) {
				return false;
			}
		}
		return true;
	}

	/** ICO: reserved 0, type 1, 1..255 images, every directory entry inside the file. */
	public static function isIco(string $bytes): bool
	{
		$len = strlen($bytes);
		if ($len < 22) {
			return false;
		}
		$h = unpack('vreserved/vtype/vcount', substr($bytes, 0, 6));
		if (!is_array($h) || $h['reserved'] !== 0 || $h['type'] !== 1 || $h['count'] < 1 || $h['count'] > 255 || $len < 6 + 16 * $h['count']) {
			return false;
		}
		for ($i = 0; $i < $h['count']; $i++) {
			$e = unpack('Cw/Ch/Ccolors/Creserved/vplanes/vbpp/Vsize/Voffset', substr($bytes, 6 + 16 * $i, 16));
			if (!is_array($e) || $e['size'] < 1 || $e['offset'] < 6 + 16 * $h['count'] || $e['offset'] + $e['size'] > $len) {
				return false;
			}
		}
		return true;
	}

	/** Text that starts (after a BOM, an XML declaration, comments and whitespace) with <svg. */
	public static function looksLikeSvg(string $bytes): bool
	{
		$s = substr($bytes, 0, 4096);
		if (str_starts_with($s, "\xEF\xBB\xBF")) {
			$s = substr($s, 3);
		}
		if (preg_match('/[\x00-\x08\x0E-\x1F]/', $s) === 1) {
			return false;
		}
		$s = (string) preg_replace('/^\s*(<\?xml[^>]*\?>)?/s', '', $s, 1);
		$s = (string) preg_replace('/^(\s*<!--.*?-->)*\s*/s', '', $s, 1);
		// a DOCTYPE is recognised here only so that the sanitizer rejects it with a clear reason
		$s = (string) preg_replace('/^<!DOCTYPE\s+svg\b[^\[>]*(\[.*?\])?\s*>\s*/is', '', $s, 1);
		return preg_match('/^<svg[\s>\/]/', $s) === 1;
	}

	/** @return list<string> major brand first, then the compatible brands */
	private static function ftypBrands(string $bytes): array
	{
		$size = unpack('N', substr($bytes, 0, 4))[1] ?? 0;
		if ($size < 16 || $size > 4096 || strlen($bytes) < $size) {
			return [];
		}
		$brands = [substr($bytes, 8, 4)];
		for ($p = 16; $p + 4 <= $size; $p += 4) {
			$brands[] = substr($bytes, $p, 4);
		}
		return $brands;
	}

	/** AVIF dimensions from the "ispe" property (PHP builds without AVIF in getimagesize). @return array{0:int,1:int}|null */
	private static function avifDimensions(string $bytes): ?array
	{
		$pos = strpos(substr($bytes, 0, 65536), 'ispe');
		if ($pos === false || strlen($bytes) < $pos + 16) {
			return null;
		}
		$d = unpack('Nw/Nh', substr($bytes, $pos + 8, 8));
		return (is_array($d) && $d['w'] > 0 && $d['h'] > 0 && $d['w'] < 65536 && $d['h'] < 65536) ? [(int) $d['w'], (int) $d['h']] : null;
	}
}
