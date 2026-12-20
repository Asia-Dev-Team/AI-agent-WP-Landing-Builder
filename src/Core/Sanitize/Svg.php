<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Sanitize;

use AsiaDevTeam\LandingBuilder\Vendor\enshrined\svgSanitize\Sanitizer;

/**
 * SVG sanitizer of the plugin: enshrined/svg-sanitize with the plugin's
 * allowlist and remote references removed. file() — an uploaded SVG file (media), inline() — SVG
 * embedded in the page (components: no <style>, which would apply to the whole page; ids prefixed).
 *
 * - Rejected before parsing (SvgRejected): too large, empty, svgz, not UTF-8, any DOCTYPE or
 *   ENTITY (XXE, entity expansion), processing instructions other than the XML declaration;
 *   after: not well-formed, root not <svg> in the SVG namespace (or none).
 * - Removed by the library: elements and attributes outside the allowlist (script, foreignObject,
 *   animate/set, on*…), comments, script and remote URLs, remote url()/@import in CSS.
 * - Removed here: style attributes and <style> with CSS escapes, "<", @import, expression(),
 *   script URLs, -moz-binding or behavior; <a> is unwrapped (its children stay, the link goes).
 */
final class Svg
{
	public const NS = 'http://www.w3.org/2000/svg';

	private const TAGS = [
		'svg', 'a', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'switch', 'view', 'style',
		'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath',
		'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'marker', 'image',
		'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix',
		'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA',
		'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology',
		'feOffset', 'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence',
		'animateTransform', 'animateMotion', 'mpath',
	];

	/** aria-* are allowed by the library itself. */
	private const ATTRS = [
		'id', 'class', 'style', 'lang', 'xml:lang', 'tabindex', 'role', 'focusable', 'version', 'baseProfile',
		'width', 'height', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr',
		'd', 'points', 'pathLength', 'transform', 'transform-origin', 'viewBox', 'preserveAspectRatio', 'zoomAndPan', 'viewTarget',
		'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap',
		'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'opacity',
		'clip-path', 'clip-rule', 'mask', 'filter', 'color', 'display', 'visibility', 'overflow',
		'vector-effect', 'shape-rendering', 'image-rendering', 'text-rendering', 'color-interpolation',
		'color-interpolation-filters', 'mix-blend-mode', 'isolation', 'paint-order', 'enable-background',
		'font-family', 'font-size', 'font-size-adjust', 'font-stretch', 'font-style', 'font-variant', 'font-weight',
		'text-anchor', 'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'letter-spacing',
		'word-spacing', 'text-decoration', 'writing-mode', 'direction', 'unicode-bidi',
		'dx', 'dy', 'rotate', 'lengthAdjust', 'textLength', 'startOffset', 'method', 'spacing', 'side',
		'offset', 'stop-color', 'stop-opacity', 'gradientUnits', 'gradientTransform', 'spreadMethod',
		'patternUnits', 'patternContentUnits', 'patternTransform', 'clipPathUnits', 'maskUnits',
		'maskContentUnits', 'markerUnits', 'markerWidth', 'markerHeight', 'refX', 'refY', 'orient',
		'marker-start', 'marker-mid', 'marker-end', 'filterUnits', 'primitiveUnits', 'in', 'in2', 'result',
		'stdDeviation', 'mode', 'operator', 'k1', 'k2', 'k3', 'k4', 'values', 'type', 'tableValues', 'slope',
		'intercept', 'amplitude', 'exponent', 'flood-color', 'flood-opacity', 'lighting-color',
		'surfaceScale', 'diffuseConstant', 'specularConstant', 'specularExponent', 'kernelMatrix', 'order',
		'divisor', 'bias', 'targetX', 'targetY', 'edgeMode', 'kernelUnitLength', 'preserveAlpha', 'scale',
		'xChannelSelector', 'yChannelSelector', 'radius', 'baseFrequency', 'numOctaves', 'seed',
		'stitchTiles', 'azimuth', 'elevation', 'z', 'pointsAtX', 'pointsAtY', 'pointsAtZ', 'limitingConeAngle',
		'attributeName', 'attributeType', 'begin', 'dur', 'end', 'min', 'max', 'restart', 'repeatCount',
		'repeatDur', 'calcMode', 'keyTimes', 'keySplines', 'keyPoints', 'from', 'to', 'by', 'additive',
		'accumulate', 'path', 'media', 'systemLanguage', 'requiredExtensions',
		'href', 'xlink:href', 'xlink:title', 'xml:space',
	];

	/** Removing these elements is reported as dangerous (blocks saving a component). */
	private const DANGEROUS_TAGS = ['script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener', 'animate', 'set'];

	private const UNSAFE_CSS = '/[\\\\<]|@import|expression\s*\(|(?:java|vb)script:|-moz-binding|behavior\s*:/i';

	public function __construct(private readonly int $maxBytes)
	{
	}

	/**
	 * Uploaded SVG file: XML declaration + the cleaned document, its size in px.
	 *
	 * @return array{svg: string, width: ?int, height: ?int, removed: list<array{what: string, dangerous: bool}>}
	 * @throws SvgRejected reason: too_large | empty | compressed | encoding | doctype | processing_instruction | parse_error | not_svg
	 */
	public function file(string $bytes): array
	{
		[$root, $removed] = $this->clean($bytes, false);
		[$w, $h] = self::dimensions($root);
		return ['svg' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $root->ownerDocument->saveXML($root) . "\n", 'width' => $w, 'height' => $h, 'removed' => $removed];
	}

	/**
	 * SVG for inline output in HTML: without <style> and namespace declarations, ids prefixed
	 * ("trl-<prefix>-<id>") together with every reference to them, $rootAttrs set on the root.
	 *
	 * @param string $idPrefix '' — ids stay as they are
	 * @param array<string, string|bool|null> $rootAttrs attributes of the root <svg> (class, role, aria-*), already safe
	 * @return array{svg: string, removed: list<array{what: string, dangerous: bool}>}
	 * @throws SvgRejected see file()
	 */
	public function inline(string $svg, string $idPrefix = '', array $rootAttrs = []): array
	{
		[$root, $removed] = $this->clean($svg, true);
		if ($idPrefix !== '') {
			self::prefixIds($root, $idPrefix);
		}
		foreach ($rootAttrs as $k => $v) {
			if ($v !== null && $v !== false && preg_match('/^[a-z][a-z0-9_.-]*$/i', (string) $k) === 1) {
				$root->setAttribute((string) $k, $v === true ? '' : (string) $v);
			}
		}
		$xml = (string) $root->ownerDocument->saveXML($root);
		// HTML ignores xmlns: only the root start tag carries the declarations (other namespaces are removed).
		$xml = (string) preg_replace_callback('/^<svg\b[^>]*>/', static fn (array $m): string => (string) preg_replace('/\sxmlns(?::[\w.-]+)?="[^"]*"/', '', $m[0]), $xml, 1);
		return ['svg' => $xml, 'removed' => $removed];
	}

	/** @return array{0: \DOMElement, 1: list<array{what: string, dangerous: bool}>} */
	private function clean(string $svg, bool $inline): array
	{
		$svg = $this->precheck($svg);
		$engine = new class ($inline ? array_diff(self::TAGS, ['style']) : self::TAGS, self::ATTRS) extends Sanitizer {
			public function __construct(array $tags, array $attrs)
			{
				parent::__construct();
				$this->allowedTags = array_map('strtolower', array_values($tags));
				$this->allowedAttrs = array_map('strtolower', $attrs);
			}

			public function document(): \DOMDocument
			{
				return $this->xmlDocument;
			}

			/** data-* only by the allowlist: data-trl-* is read by the client core. */
			protected function isDataAttribute($attributeName)
			{
				return false;
			}
		};
		$engine->removeRemoteReferences(true);
		$out = $engine->sanitize($svg);
		$issues = array_column($engine->getXmlIssues(), 'message');
		if (!is_string($out)) {
			if (preg_grep('/svg elements|SVG namespace/', $issues) !== []) {
				throw new SvgRejected('not_svg', 'The root element must be <svg> in the SVG namespace.');
			}
			throw new SvgRejected('parse_error', 'SVG is not well-formed XML' . (isset($issues[0]) ? ' (' . trim((string) $issues[0]) . ')' : '') . '.');
		}
		$doc = $engine->document();
		$doc->formatOutput = false;
		if ((string) $doc->documentElement?->namespaceURI === '') {
			$doc->loadXML((string) preg_replace('/^<svg\b/', '<svg xmlns="' . self::NS . '"', (string) $doc->saveXML($doc->documentElement)), LIBXML_NONET);
		}
		$removed = array_map(self::issue(...), $issues);
		foreach (iterator_to_array($doc->getElementsByTagNameNS(self::NS, 'a')) as $a) {
			while ($a->firstChild !== null) {
				$a->parentNode?->insertBefore($a->firstChild, $a);
			}
			$a->parentNode?->removeChild($a);
			$removed[] = ['what' => 'element a (unwrapped)', 'dangerous' => false];
		}
		foreach (iterator_to_array((new \DOMXPath($doc))->query('//@style') ?: []) as $attr) {
			if (preg_match(self::UNSAFE_CSS, $attr->value) === 1) {
				$attr->ownerElement?->removeAttributeNode($attr);
				$removed[] = ['what' => 'attribute style (unsafe CSS)', 'dangerous' => false];
			}
		}
		foreach (iterator_to_array($doc->getElementsByTagNameNS(self::NS, 'style')) as $style) {
			if (preg_match(self::UNSAFE_CSS, $style->textContent) === 1) {
				$style->parentNode?->removeChild($style);
				$removed[] = ['what' => 'element style (unsafe CSS)', 'dangerous' => false];
			}
		}
		return [$doc->documentElement, array_values(array_unique($removed, SORT_REGULAR))];
	}

	private function precheck(string $svg): string
	{
		if (strlen($svg) > $this->maxBytes) {
			throw new SvgRejected('too_large', "SVG is larger than {$this->maxBytes} bytes.");
		}
		if (str_starts_with($svg, "\x1F\x8B")) {
			throw new SvgRejected('compressed', 'Compressed SVG (svgz) is not accepted; upload plain SVG.');
		}
		if (str_starts_with($svg, "\xEF\xBB\xBF")) {
			$svg = substr($svg, 3);
		}
		if (str_starts_with($svg, "\xFF\xFE") || str_starts_with($svg, "\xFE\xFF") || !mb_check_encoding($svg, 'UTF-8')) {
			throw new SvgRejected('encoding', 'SVG must be UTF-8.');
		}
		$svg = trim($svg);
		if ($svg === '') {
			throw new SvgRejected('empty', 'SVG is empty.');
		}
		if (preg_match('/^<\?xml[^>]*\bencoding\s*=\s*["\']([^"\']+)["\']/i', $svg, $m) === 1 && !in_array(strtolower($m[1]), ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
			throw new SvgRejected('encoding', 'SVG must be UTF-8 (declared ' . $m[1] . ').');
		}
		if (preg_match('/<!(?:DOCTYPE|ENTITY|ELEMENT|ATTLIST)/i', $svg) === 1) {
			throw new SvgRejected('doctype', 'DOCTYPE and entity declarations are not accepted in SVG.');
		}
		if (preg_match('/(?<!^)<\?|^<\?(?!xml\s)/i', $svg) === 1) {
			throw new SvgRejected('processing_instruction', 'Processing instructions (e.g. xml-stylesheet) are not accepted in SVG.');
		}
		return $svg;
	}

	/** A library issue as a removal: dangerous — scripts, handlers, references, foreign elements. */
	private static function issue(string $message): array
	{
		$name = preg_match("/^\\w+(?: (tag|attribute))? '([^']*)'/", $message, $m) === 1 ? strtolower($m[2]) : '';
		$dangerous = match ($m[1] ?? '') {
			'tag' => str_contains($name, ':') || in_array($name, self::DANGEROUS_TAGS, true),
			'attribute' => str_starts_with($name, 'on') || str_contains($name, 'href') || $name === 'attributename',
			default => $name === 'use',
		};
		return ['what' => $message, 'dangerous' => $dangerous];
	}

	private static function prefixIds(\DOMElement $root, string $prefix): void
	{
		$xpath = new \DOMXPath($root->ownerDocument);
		$map = [];
		foreach ($xpath->query('//@id') ?: [] as $attr) {
			$map[$attr->value] = 'trl-' . $prefix . '-' . $attr->value;
			$attr->value = $map[$attr->value];
		}
		if ($map === []) {
			return;
		}
		$ref = static fn (string $id): string => $map[$id] ?? $id;
		foreach ($xpath->query('//@*') ?: [] as $attr) {
			$name = $attr->nodeName;
			$value = $attr->value;
			$new = match ($name) {
				'id' => $value,
				'href', 'xlink:href' => str_starts_with($value, '#') ? '#' . $ref(substr($value, 1)) : $value,
				'aria-labelledby', 'aria-describedby' => implode(' ', array_map($ref, preg_split('/\s+/', trim($value)) ?: [])),
				// syncbase references "id.end" follow the id prefixing
				'begin', 'end' => (string) preg_replace_callback('/([A-Za-z_][\w-]*)\.(begin|end|click|repeat)/', static fn (array $m): string => $ref($m[1]) . '.' . $m[2], $value),
				default => (string) preg_replace_callback('/url\(\s*([\'"]?)#([^\'")\s]+)\1\s*\)/i', static fn (array $m): string => 'url(#' . $ref($m[2]) . ')', $value),
			};
			if ($new !== $value) {
				$attr->value = $new;
			}
		}
	}

	/** Width and height in px from the root attributes, else from viewBox. @return array{0: ?int, 1: ?int} */
	private static function dimensions(\DOMElement $root): array
	{
		$px = static function (string $v): ?float {
			return preg_match('/^\s*(\d+(?:\.\d+)?)\s*(px)?\s*$/i', $v, $m) === 1 && (float) $m[1] > 0 ? (float) $m[1] : null;
		};
		$w = $px($root->getAttribute('width'));
		$h = $px($root->getAttribute('height'));
		$vb = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
		if (is_array($vb) && count($vb) === 4 && is_numeric($vb[2]) && is_numeric($vb[3]) && (float) $vb[2] > 0 && (float) $vb[3] > 0) {
			$vw = (float) $vb[2];
			$vh = (float) $vb[3];
			if ($w === null && $h === null) {
				[$w, $h] = [$vw, $vh];
			} elseif ($w === null) {
				$w = $h * $vw / $vh;
			} elseif ($h === null) {
				$h = $w * $vh / $vw;
			}
		}
		return [$w !== null ? max(1, (int) round($w)) : null, $h !== null ? max(1, (int) round($h)) : null];
	}
}
