<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Fonts;

/**
 * Checks of an uploaded font file (WOFF/WOFF2, variable fonts; safe handling of fonts).
 * WordPress does not accept fonts into the media library, so the module stores them itself.
 *
 * Accepted: WOFF 1.0 (signature "wOFF") and WOFF 2.0 ("wOF2") with a TrueType or CFF flavor; not
 * collections. The header and the table directory are parsed and checked against the file: declared
 * length equals the file size, reserved fields are zero, table count and every table range fit into the
 * file. Variable fonts are recognised by the "fvar" table; their axes are read from WOFF 1.0 (zlib) and
 * from WOFF 2.0 when PHP has the brotli extension. The file is never executed or rendered on the server;
 * browsers additionally sanitize fonts (OpenType Sanitizer) before use.
 */
final class FontFile
{
	/** WOFF2 known table tags by index (WOFF 2.0 spec, table 5.1). */
	private const WOFF2_TAGS = ['cmap', 'head', 'hhea', 'hmtx', 'maxp', 'name', 'OS/2', 'post', 'cvt ', 'fpgm', 'glyf', 'loca', 'prep', 'CFF ', 'VORG', 'EBDT', 'EBLC', 'gasp', 'hdmx', 'kern', 'LTSH', 'PCLT', 'VDMX', 'vhea', 'vmtx', 'BASE', 'GDEF', 'GPOS', 'GSUB', 'EBSC', 'JSTF', 'MATH', 'CBDT', 'CBLC', 'COLR', 'CPAL', 'SVG ', 'sbix', 'acnt', 'avar', 'bdat', 'bloc', 'bsln', 'cvar', 'fdsc', 'feat', 'fmtx', 'fvar', 'gvar', 'hsty', 'just', 'lcar', 'mort', 'morx', 'opbd', 'prop', 'trak', 'Zapf', 'Silf', 'Glat', 'Gloc', 'Feat', 'Sill'];

	/** Largest fvar table that is unpacked to read the axes (real ones are a few hundred bytes). */
	private const FVAR_MAX = 65536;

	/** Most bytes of the WOFF2 stream unpacked to reach the fvar table. */
	private const BROTLI_MAX = 16 << 20;

	private const FLAVORS = ["\x00\x01\x00\x00" => 'truetype', 'true' => 'truetype', 'OTTO' => 'cff'];

	/**
	 * @return array{ok:true, format:string, flavor:string, bytes:int, sha256:string, tables:list<string>, variable:bool, axes:list<array{tag:string, min:float, default:float, max:float}>}
	 *       | array{ok:false, reason:string, message:string}
	 */
	public static function inspect(string $data, int $maxBytes): array
	{
		$len = strlen($data);
		if ($len === 0) {
			return self::no('empty_file', 'The font file is empty.');
		}
		if ($len > $maxBytes) {
			return self::no('too_large', "The font file is larger than {$maxBytes} bytes (style.font_max_bytes).");
		}
		$sig = substr($data, 0, 4);
		try {
			$r = match ($sig) {
				'wOFF' => self::woff($data),
				'wOF2' => self::woff2($data),
				default => throw new \UnexpectedValueException('not_woff|Only WOFF and WOFF2 fonts are accepted (the file does not start with "wOFF" or "wOF2"). Convert TTF/OTF to WOFF2 first.'),
			};
		} catch (\UnexpectedValueException $e) {
			[$reason, $message] = explode('|', $e->getMessage(), 2) + [1 => 'Broken font file.'];
			return self::no($reason, $message);
		}
		return ['ok' => true, 'bytes' => $len, 'sha256' => hash('sha256', $data)] + $r;
	}

	private static function woff(string $d): array
	{
		$len = strlen($d);
		if ($len < 44) {
			self::bad('The WOFF header is truncated.');
		}
		$h = unpack('Nsig/a4flavor/Nlength/nnumTables/nreserved/NtotalSfntSize/nmajor/nminor/NmetaOffset/NmetaLength/NmetaOrigLength/NprivOffset/NprivLength', $d);
		$flavor = self::flavor($h['flavor']);
		self::header($h['length'], $len, $h['numTables'], $h['reserved']);
		$dirEnd = 44 + 20 * $h['numTables'];
		if ($dirEnd > $len) {
			self::bad('The WOFF table directory does not fit into the file.');
		}
		$tables = [];
		$fvar = null;
		for ($k = 0; $k < $h['numTables']; $k++) {
			$e = unpack('a4tag/Noffset/NcompLength/NorigLength/Nchecksum', $d, 44 + 20 * $k);
			if ($e['offset'] < $dirEnd || $e['offset'] + $e['compLength'] > $len || $e['compLength'] > $e['origLength'] || $e['compLength'] === 0) {
				self::bad("WOFF table \"{$e['tag']}\" points outside the file or has a wrong length.");
			}
			$tables[] = $e['tag'];
			if ($e['tag'] === 'fvar' && $e['origLength'] <= self::FVAR_MAX) {
				$raw = substr($d, $e['offset'], $e['compLength']);
				if ($e['compLength'] < $e['origLength']) {
					$raw = @gzuncompress($raw, $e['origLength']);
				}
				$fvar = is_string($raw) ? $raw : null;
			}
		}
		foreach ([['metaOffset', 'metaLength'], ['privOffset', 'privLength']] as [$o, $l]) {
			if ($h[$l] > 0 && ($h[$o] < $dirEnd || $h[$o] + $h[$l] > $len)) {
				self::bad('WOFF metadata or private data points outside the file.');
			}
		}
		return ['format' => 'woff', 'flavor' => $flavor, 'tables' => $tables, 'variable' => in_array('fvar', $tables, true), 'axes' => $fvar === null ? [] : self::axes($fvar)];
	}

	private static function woff2(string $d): array
	{
		$len = strlen($d);
		if ($len < 48) {
			self::bad('The WOFF2 header is truncated.');
		}
		$h = unpack('Nsig/a4flavor/Nlength/nnumTables/nreserved/NtotalSfntSize/NtotalCompressedSize/nmajor/nminor/NmetaOffset/NmetaLength/NmetaOrigLength/NprivOffset/NprivLength', $d);
		if ($h['flavor'] === 'ttcf') {
			self::bad('Font collections are not accepted; upload single fonts.');
		}
		$flavor = self::flavor($h['flavor']);
		self::header($h['length'], $len, $h['numTables'], $h['reserved']);
		$p = 48;
		$tables = [];
		$stored = [];
		for ($k = 0; $k < $h['numTables']; $k++) {
			if ($p >= $len) {
				self::bad('The WOFF2 table directory does not fit into the file.');
			}
			$flags = ord($d[$p++]);
			$idx = $flags & 0x3F;
			if ($idx === 63) {
				if ($p + 4 > $len) {
					self::bad('The WOFF2 table directory does not fit into the file.');
				}
				$tag = substr($d, $p, 4);
				$p += 4;
			} else {
				$tag = self::WOFF2_TAGS[$idx];
			}
			$orig = self::base128($d, $p);
			$version = ($flags >> 6) & 3;
			$transformed = in_array($tag, ['glyf', 'loca'], true) ? $version === 0 : $version !== 0;
			$length = $orig;
			if ($transformed) {
				$length = self::base128($d, $p);
			}
			$tables[] = $tag;
			$stored[] = [$tag, $length];
		}
		if ($p + $h['totalCompressedSize'] > $len) {
			self::bad('The compressed WOFF2 data does not fit into the file.');
		}
		foreach ([['metaOffset', 'metaLength'], ['privOffset', 'privLength']] as [$o, $l]) {
			if ($h[$l] > 0 && ($h[$o] < $p || $h[$o] + $h[$l] > $len)) {
				self::bad('WOFF2 metadata or private data points outside the file.');
			}
		}
		$axes = [];
		// where fvar lies in the unpacked stream: only up to its end is unpacked, within the limits
		$need = null;
		$off = 0;
		foreach ($stored as [$tag, $length]) {
			if ($tag === 'fvar') {
				$need = $length <= self::FVAR_MAX && $off + $length <= self::BROTLI_MAX ? $off + $length : null;
				break;
			}
			$off += $length;
		}
		if ($need !== null && $need > 0 && function_exists('brotli_uncompress')) {
			$stream = @brotli_uncompress(substr($d, $p, $h['totalCompressedSize']), $need);
			if (is_string($stream)) {
				$axes = self::axes(substr($stream, $off, $need - $off));
			}
		}
		return ['format' => 'woff2', 'flavor' => $flavor, 'tables' => $tables, 'variable' => in_array('fvar', $tables, true), 'axes' => $axes];
	}

	/** @return list<array{tag:string, min:float, default:float, max:float}> */
	private static function axes(string $fvar): array
	{
		if (strlen($fvar) < 16) {
			return [];
		}
		$h = unpack('nmajor/nminor/naxesOffset/nreserved/naxisCount/naxisSize', $fvar);
		$out = [];
		for ($k = 0; $k < min($h['axisCount'], 64); $k++) {
			$o = $h['axesOffset'] + $k * max(20, $h['axisSize']);
			if ($o + 20 > strlen($fvar)) {
				break;
			}
			$a = unpack('a4tag/Nmin/Ndef/Nmax', $fvar, $o);
			$out[] = ['tag' => trim($a['tag']), 'min' => self::fixed($a['min']), 'default' => self::fixed($a['def']), 'max' => self::fixed($a['max'])];
		}
		return $out;
	}

	private static function fixed(int $v): float
	{
		if ($v >= 0x80000000) {
			$v -= 0x100000000;
		}
		return round($v / 65536, 3);
	}

	private static function base128(string $d, int &$p): int
	{
		$v = 0;
		for ($k = 0; $k < 5; $k++) {
			if ($p >= strlen($d)) {
				self::bad('Truncated WOFF2 table directory.');
			}
			$b = ord($d[$p++]);
			if ($k === 0 && $b === 0x80) {
				self::bad('Invalid number in the WOFF2 table directory.');
			}
			if ($v & 0xFE000000) {
				self::bad('Invalid number in the WOFF2 table directory.');
			}
			$v = ($v << 7) | ($b & 0x7F);
			if (($b & 0x80) === 0) {
				return $v;
			}
		}
		self::bad('Invalid number in the WOFF2 table directory.');
	}

	private static function flavor(string $f): string
	{
		if (!isset(self::FLAVORS[$f])) {
			self::bad('Unknown font flavor: only TrueType and CFF (OpenType) fonts are accepted.');
		}
		return self::FLAVORS[$f];
	}

	private static function header(int $declared, int $actual, int $numTables, int $reserved): void
	{
		if ($declared !== $actual) {
			self::bad('The length in the font header does not match the file size (truncated or padded file).');
		}
		if ($reserved !== 0) {
			self::bad('Reserved header field is not zero.');
		}
		if ($numTables < 1 || $numTables > 1024) {
			self::bad('Wrong number of font tables.');
		}
	}

	private static function bad(string $message): never
	{
		throw new \UnexpectedValueException('bad_font|' . $message);
	}

	/** @return array{ok:false, reason:string, message:string} */
	private static function no(string $reason, string $message): array
	{
		return ['ok' => false, 'reason' => $reason, 'message' => $message];
	}
}
