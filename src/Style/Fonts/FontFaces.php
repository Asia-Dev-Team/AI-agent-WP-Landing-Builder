<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Fonts;

use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;
use AsiaDevTeam\LandingBuilder\Style\Css\CssParser;

/**
 * A font family (resource of type "font") → @font-face rules, the family variable and preloads
 * (font-face, font-display, preload, fallback families, weights and styles, variable fonts;
 * font optimisation and no layout shift).
 *
 * Payload: { family, fallback: [..], display, fallback_metrics: {local, size_adjust, ascent_override,
 * descent_override, line_gap_override} | null, faces: [{ id, file (sha256), format, weight, style,
 * stretch, unicode_range, display, preload, variable, axes, bytes, original_name }] }.
 *
 * Output for family "Inter" with key "inter":
 *   @font-face{font-family:"Inter";src:url("/wp-content/uploads/trl-fonts/prj_x/<sha>.woff2") format("woff2");
 *     font-weight:100 900;font-style:normal;font-display:swap;unicode-range:U+0000-00FF}
 *   @font-face{font-family:"Inter Fallback";src:local("Arial");size-adjust:107%;ascent-override:90%}   (metrics given)
 *   --trl-font-inter:"Inter","Inter Fallback",system-ui,sans-serif   (on the landing scope)
 */
final class FontFaces
{
	public const GENERIC = ['serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif', 'ui-sans-serif', 'ui-monospace', 'ui-rounded', 'emoji', 'math', 'fangsong'];

	public const DISPLAY = ['auto', 'block', 'swap', 'fallback', 'optional'];

	public const STRETCH_KEYWORDS = ['normal', 'ultra-condensed', 'extra-condensed', 'condensed', 'semi-condensed', 'semi-expanded', 'expanded', 'extra-expanded', 'ultra-expanded'];

	public function __construct(private readonly AssetStore $store)
	{
	}

	public static function folder(string $projectId): string
	{
		return 'trl-fonts/' . strtolower((string) preg_replace('/[^A-Za-z0-9_-]/', '-', $projectId));
	}

	public static function fileName(string $sha256, string $format): string
	{
		return $sha256 . '.' . ($format === 'woff' ? 'woff' : 'woff2');
	}

	/** Root-relative URL of a face file. */
	public function url(string $projectId, array $face): string
	{
		return $this->store->relativeUrl(self::folder($projectId), self::fileName((string) $face['file'], (string) ($face['format'] ?? 'woff2')));
	}

	public function exists(string $projectId, array $face): bool
	{
		return $this->store->exists(self::folder($projectId), self::fileName((string) $face['file'], (string) ($face['format'] ?? 'woff2')));
	}

	public static function variableName(string $key): string
	{
		return '--trl-font-' . $key;
	}

	/**
	 * @param array $font resource payload
	 * @param array $opt landing options for this font: {preload: bool|list<face id>, display: string}
	 * @param array $defaults {display, fallback}
	 * @return array{css:string, var:string, value:string, family:string, preloads:list<HeadTag>, issues:list<array{code:string, message:string}>}
	 */
	public function compile(string $key, string $projectId, array $font, array $opt, array $defaults): array
	{
		$family = (string) ($font['family'] ?? '');
		$display = (string) ($opt['display'] ?? $font['display'] ?? $defaults['display'] ?? 'swap');
		if (!in_array($display, self::DISPLAY, true)) {
			$display = 'swap';
		}
		$issues = [];
		$css = '';
		$preloads = [];
		$preloadOpt = $opt['preload'] ?? null;
		foreach ((array) ($font['faces'] ?? []) as $face) {
			if (!is_array($face) || !isset($face['file']) || !preg_match('/^[0-9a-f]{64}$/D', (string) $face['file'])) {
				$issues[] = ['code' => 'trl_font_face_invalid', 'message' => "A face of font \"{$family}\" has no valid file reference."];
				continue;
			}
			$format = ($face['format'] ?? 'woff2') === 'woff' ? 'woff' : 'woff2';
			if (!$this->exists($projectId, $face)) {
				$issues[] = ['code' => 'trl_font_file_missing', 'message' => "Font file of \"{$family}\" face \"" . ($face['id'] ?? '?') . '" is missing on the server; upload it again.'];
				continue;
			}
			$url = $this->url($projectId, $face);
			$decl = ['font-family:' . CssParser::string($family), 'src:url(' . CssParser::string($url) . ') format(' . CssParser::string($format) . ')'];
			foreach (['weight' => 'font-weight', 'style' => 'font-style', 'stretch' => 'font-stretch'] as $k => $prop) {
				if (isset($face[$k]) && $face[$k] !== '' && $face[$k] !== null) {
					$v = self::descriptor($k, $face[$k]);
					if ($v !== null) {
						$decl[] = $prop . ':' . $v;
					}
				}
			}
			$faceDisplay = isset($face['display']) && in_array($face['display'], self::DISPLAY, true) && !isset($opt['display']) ? (string) $face['display'] : $display;
			$decl[] = 'font-display:' . $faceDisplay;
			if (!empty($face['unicode_range']) && ($ur = self::unicodeRange((string) $face['unicode_range'])) !== null) {
				$decl[] = 'unicode-range:' . $ur;
			}
			$css .= '@font-face{' . implode(';', $decl) . '}';
			$wantPreload = match (true) {
				is_bool($preloadOpt) => $preloadOpt && $preloads === [],
				is_array($preloadOpt) => in_array($face['id'] ?? null, $preloadOpt, true),
				default => !empty($face['preload']),
			};
			if ($wantPreload) {
				$preloads[] = new HeadTag('link', ['rel' => 'preload', 'href' => $url, 'as' => 'font', 'type' => 'font/' . $format, 'crossorigin' => true], null, 'link:preload:' . $url, 20);
			}
		}
		$stack = [CssParser::string($family)];
		$metrics = $font['fallback_metrics'] ?? null;
		if (is_array($metrics) && !empty($metrics['local'])) {
			$fb = $family . ' Fallback';
			$locals = array_map(static fn ($n): string => 'local(' . CssParser::string((string) $n) . ')', array_slice((array) $metrics['local'], 0, 5));
			$decl = ['font-family:' . CssParser::string($fb), 'src:' . implode(',', $locals)];
			foreach (['size_adjust' => 'size-adjust', 'ascent_override' => 'ascent-override', 'descent_override' => 'descent-override', 'line_gap_override' => 'line-gap-override'] as $k => $prop) {
				if (isset($metrics[$k]) && preg_match('/^\d{1,4}(\.\d{1,4})?%$/D', (string) $metrics[$k])) {
					$decl[] = $prop . ':' . $metrics[$k];
				}
			}
			$css .= '@font-face{' . implode(';', $decl) . '}';
			$stack[] = CssParser::string($fb);
		}
		$fallback = $font['fallback'] ?? ($defaults['fallback'] ?? ['sans-serif']);
		foreach ((array) $fallback as $f) {
			$f = (string) $f;
			$stack[] = in_array(strtolower($f), self::GENERIC, true) ? strtolower($f) : CssParser::string($f);
		}
		return ['css' => $css, 'var' => self::variableName($key), 'value' => implode(',', array_unique($stack)), 'family' => $family, 'preloads' => $preloads, 'issues' => $issues];
	}

	/** Canonical font-weight / font-style / font-stretch descriptor or null if invalid. */
	public static function descriptor(string $kind, mixed $v): ?string
	{
		if (is_int($v) || is_float($v)) {
			$v = (string) $v;
		}
		if (!is_string($v)) {
			return null;
		}
		$v = strtolower(trim((string) preg_replace('/\s+/', ' ', $v)));
		switch ($kind) {
			case 'weight':
				if (in_array($v, ['normal', 'bold'], true)) {
					return $v;
				}
				if (preg_match('/^(\d{1,4}(?:\.\d+)?)(?: (\d{1,4}(?:\.\d+)?))?$/D', $v, $m)) {
					$a = (float) $m[1];
					$b = isset($m[2]) ? (float) $m[2] : null;
					if ($a < 1 || $a > 1000 || ($b !== null && ($b < $a || $b > 1000))) {
						return null;
					}
					return $b === null ? $m[1] : $m[1] . ' ' . $m[2];
				}
				return null;
			case 'style':
				if (in_array($v, ['normal', 'italic', 'oblique'], true)) {
					return $v;
				}
				if (preg_match('/^oblique (-?\d{1,2}(?:\.\d+)?)deg(?: (-?\d{1,2}(?:\.\d+)?)deg)?$/D', $v, $m)) {
					$a = (float) $m[1];
					$b = isset($m[2]) ? (float) $m[2] : null;
					if (abs($a) > 90 || ($b !== null && (abs($b) > 90 || $b < $a))) {
						return null;
					}
					return 'oblique ' . $m[1] . 'deg' . ($b === null ? '' : ' ' . $m[2] . 'deg');
				}
				return null;
			case 'stretch':
				if (in_array($v, self::STRETCH_KEYWORDS, true)) {
					return $v;
				}
				if (preg_match('/^(\d{1,3}(?:\.\d+)?)%(?: (\d{1,3}(?:\.\d+)?)%)?$/D', $v, $m)) {
					$a = (float) $m[1];
					$b = isset($m[2]) ? (float) $m[2] : null;
					if ($a < 50 || $a > 200 || ($b !== null && ($b < $a || $b > 200))) {
						return null;
					}
					return $m[1] . '%' . ($b === null ? '' : ' ' . $m[2] . '%');
				}
				return null;
		}
		return null;
	}

	/** "U+0000-00FF, U+0400-04FF, U+4??" → canonical list or null. */
	public static function unicodeRange(string $v): ?string
	{
		$out = [];
		foreach (explode(',', $v) as $part) {
			$part = strtoupper(trim($part));
			if (preg_match('/^U\+([0-9A-F]{1,6})(?:-([0-9A-F]{1,6}))?$/D', $part, $m)) {
				$a = hexdec($m[1]);
				$b = isset($m[2]) ? hexdec($m[2]) : $a;
				if ($a > 0x10FFFF || $b > 0x10FFFF || $b < $a) {
					return null;
				}
				$out[] = $part;
				continue;
			}
			if (preg_match('/^U\+[0-9A-F]{0,5}\?{1,6}$/D', $part) && strlen($part) <= 8) {
				$out[] = $part;
				continue;
			}
			return null;
		}
		return $out === [] ? null : implode(',', $out);
	}

	/** A family name the agent may use (not a generic family or CSS-wide keyword, no control characters). */
	public static function validFamily(string $family): bool
	{
		$f = trim($family);
		return $f !== '' && mb_strlen($f) <= 100 && $f === $family
			&& !preg_match('/[\x00-\x1F\x7F"\\\\<>;{}]/', $f)
			&& !in_array(strtolower($f), [...self::GENERIC, 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'default'], true);
	}
}
