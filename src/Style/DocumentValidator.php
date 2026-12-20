<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssError;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\CustomCss;
use AsiaDevTeam\LandingBuilder\Style\Css\Selectors;
use AsiaDevTeam\LandingBuilder\Style\Identity\Manifest;

/**
 * Blocking checks of the style data on save (filter trl_validate_document; the JSON Schema already
 * checked the structure): CSS values of node styles, rules and keyframes, selectors, media queries,
 * custom CSS (with line/column), token values, font options, manifest paths. Values with variables
 * ({{var.x}}, {"$var": …}) are checked after substitution — by the resolver through
 * CssValueValidator::validate() and by the compiler on /validate and publication.
 */
final class DocumentValidator
{
	private const MAX_ERRORS = 200;

	/** @var list<array> */
	private array $errors = [];

	public function __construct(
		private readonly CssValueValidator $values,
		private readonly Selectors $selectors,
		private readonly Conditions $conditions,
		private readonly CustomCss $customCss,
		private readonly int $customCssMax,
	) {
	}

	/** @param list<array> $errors */
	public function filter(array $errors, array $document, ?string $landingId = null): array
	{
		return [...$errors, ...$this->validate($document)];
	}

	/** @return list<array> error items */
	public function validate(array $doc): array
	{
		$this->errors = [];
		$styles = is_array($doc['styles'] ?? null) ? $doc['styles'] : [];
		$keyframes = [];
		foreach (array_keys((array) ($styles['keyframes'] ?? [])) as $name) {
			$keyframes[(string) $name] = 'k-' . $name;
		}

		foreach ((array) ($styles['rules'] ?? []) as $k => $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$p = '/styles/rules/' . $k;
			if (is_string($rule['selector'] ?? null)) {
				try {
					$this->selectors->scopeString($rule['selector'], '.trl-l-x');
				} catch (CssError $e) {
					$this->add('trl_style_bad_selector', $e->getMessage(), $p . '/selector', $e->reason, $e->allowed);
				}
			}
			$this->style($rule, $p, true, $keyframes);
		}
		foreach ((array) ($styles['keyframes'] ?? []) as $name => $frames) {
			$p = '/styles/keyframes/' . JsonPointer::escape((string) $name);
			foreach ((array) $frames as $stop => $decls) {
				$this->declarations($decls, $p . '/' . JsonPointer::escape((string) $stop), $keyframes);
			}
		}
		if (is_string($styles['custom_css'] ?? null) && $styles['custom_css'] !== '') {
			$r = $this->customCss->compile($styles['custom_css'], ['scope' => '.trl-l-x', 'keyframes' => $keyframes, 'keyframe_prefix' => 'k-', 'max_bytes' => $this->customCssMax]);
			foreach ($r['errors'] as $e) {
				$item = Errors::item('trl_style_custom_css', $e['message'], '/styles/custom_css', null, $e['reason']);
				$item['position'] = ['offset' => $e['offset'], 'line' => $e['line'], 'column' => $e['column']];
				$this->errors[] = $item;
			}
		}
		$uses = is_array($doc['uses']['resources'] ?? null) ? $doc['uses']['resources'] : [];
		foreach (array_keys((array) ($styles['fonts'] ?? [])) as $fontId) {
			if (!array_key_exists($fontId, $uses)) {
				$this->add('trl_style_font_not_used', "Font {$fontId} has options in styles.fonts but is not listed in uses.resources.", '/styles/fonts/' . JsonPointer::escape((string) $fontId), 'not_in_uses');
			}
		}

		$this->tokens($doc['tokens'] ?? null, '/tokens');
		foreach ((array) ($doc['tree']['nodes'] ?? []) as $id => $node) {
			if (!is_array($node)) {
				continue;
			}
			$p = '/tree/nodes/' . JsonPointer::escape((string) $id);
			if (is_array($node['style'] ?? null)) {
				$this->style($node['style'], $p . '/style', true, $keyframes);
			}
			$this->tokens($node['tokens'] ?? null, $p . '/tokens');
		}

		$manifest = $doc['identity']['manifest'] ?? null;
		if (is_array($manifest)) {
			foreach (['start_url', 'scope', 'id'] as $k) {
				if (is_string($manifest[$k] ?? null) && !Manifest::validSitePath($manifest[$k])) {
					$this->add('trl_style_invalid_value', "{$k}: a path of this site (\"/landing-path/\") or an absolute URL of this site.", '/identity/manifest/' . $k, 'not_site_path');
				}
			}
		}
		return array_slice($this->errors, 0, self::MAX_ERRORS);
	}

	private function style(array $style, string $path, bool $nested, array $keyframes): void
	{
		$this->declarations($style['base'] ?? null, $path . '/base', $keyframes);
		foreach ((array) ($style['states'] ?? []) as $state => $decls) {
			$this->declarations($decls, $path . '/states/' . JsonPointer::escape((string) $state), $keyframes);
		}
		foreach ((array) ($style['pseudo'] ?? []) as $pseudo => $decls) {
			$this->declarations($decls, $path . '/pseudo/' . JsonPointer::escape((string) $pseudo), $keyframes);
		}
		if (!$nested) {
			return;
		}
		foreach ((array) ($style['bp'] ?? []) as $bp => $sub) {
			if (is_array($sub)) {
				$this->style($sub, $path . '/bp/' . JsonPointer::escape((string) $bp), false, $keyframes);
			}
		}
		foreach ((array) ($style['media'] ?? []) as $k => $m) {
			if (!is_array($m)) {
				continue;
			}
			if (is_string($m['query'] ?? null) && !str_contains($m['query'], '{{')) {
				try {
					$this->conditions->mediaString($m['query']);
				} catch (CssError $e) {
					$this->add('trl_style_bad_media', $e->getMessage(), $path . '/media/' . $k . '/query', $e->reason, $e->allowed);
				}
			}
			$this->style($m, $path . '/media/' . $k, false, $keyframes);
		}
	}

	private function declarations(mixed $map, string $path, array $keyframes): void
	{
		if (!is_array($map)) {
			return;
		}
		foreach ($map as $prop => $value) {
			if (count($this->errors) >= self::MAX_ERRORS) {
				return;
			}
			$r = $this->values->compile((string) $prop, $value, ['placeholders' => true, 'keyframes' => $keyframes]);
			if (!$r['ok']) {
				$item = $this->values->errorItem($r, $path . '/' . JsonPointer::escape((string) $prop));
				$item['message'] = '"' . $prop . '": ' . $item['message'];
				$this->errors[] = $item;
			}
		}
	}

	private function tokens(mixed $tokens, string $path, string $prefix = '', int $depth = 0): void
	{
		if (!is_array($tokens) || $depth > 8) {
			return;
		}
		foreach ($tokens as $key => $value) {
			$name = $prefix === '' ? (string) $key : $prefix . '-' . $key;
			$p = $path . '/' . JsonPointer::escape((string) $key);
			if (is_array($value) && ($value['$off'] ?? false) === true) {
				continue;
			}
			if (is_array($value) && !array_key_exists('$var', $value) && !array_is_list($value)) {
				$this->tokens($value, $p, $name, $depth + 1);
				continue;
			}
			$r = $this->values->compile('--' . $name, $value, ['placeholders' => true]);
			if (!$r['ok']) {
				$this->errors[] = $this->values->errorItem($r, $p);
			}
		}
	}

	private function add(string $code, string $message, string $path, ?string $reason = null, ?array $allowed = null): void
	{
		$this->errors[] = Errors::item($code, $message, $path, null, $reason, $allowed);
	}
}
