<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\FontStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\StyleCompilerInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Hooks;
use AsiaDevTeam\LandingBuilder\Core\ModuleInterface;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Style\Api\FontController;
use AsiaDevTeam\LandingBuilder\Style\Api\StyleRegistryController;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;
use AsiaDevTeam\LandingBuilder\Style\Assets\JsMinifier;
use AsiaDevTeam\LandingBuilder\Style\Css\Conditions;
use AsiaDevTeam\LandingBuilder\Style\Css\CssValueValidator;
use AsiaDevTeam\LandingBuilder\Style\Css\CustomCss;
use AsiaDevTeam\LandingBuilder\Style\Css\Selectors;
use AsiaDevTeam\LandingBuilder\Style\Css\UrlPolicy;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFaces;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontStore;
use AsiaDevTeam\LandingBuilder\Style\Identity\IdentityHead;
use AsiaDevTeam\LandingBuilder\Style\Identity\ManifestPublisher;

/**
 * Module C — look of landings: tokens and node styles compiled into
 * scoped, minified CSS; breakpoints and media queries; keyframes, transitions, reduced motion, safe
 * areas; the agent's custom CSS (validated, bound to the landing); fonts (/fonts); visual identity in
 * <head> (icons, theme-color, manifest); the page JS bundle; resource types "font" and "design".
 */
final class StyleModule implements ModuleInterface
{
	public const ID = 'style';

	public function id(): string
	{
		return self::ID;
	}

	public function register(Container $c): void
	{
		self::errors();
		self::defaults($c->get(Defaults::class));
		$schemas = $c->get(SchemaRegistry::class);
		self::formats($c, $schemas);
		StyleSchemas::register($schemas);
		ApiSchemas::register($schemas);
		// codes of the checks this module reports (GET /landings/{id}/validate, trl_publish_blocked): listed in GET /registry/errors
		foreach ([
			'trl_font_face_invalid' => 'A font face is not valid (file, weight, style or unicode range).',
			'trl_font_preload_many' => 'Too many font files are preloaded: preload only the fonts of the first screen.',
			'trl_font_unused' => 'A font is in uses.resources but no style refers to its variable: it is not preloaded.',
			'trl_identity_media_missing' => 'An icon attachment does not exist: the icon is not output.',
			'trl_style_bad_keyframes' => 'Keyframes name: letters, digits, "-", "_" (up to 64), starting with a letter.',
			'trl_style_bad_rule' => 'A style rule needs a valid selector and declarations.',
			'trl_style_bad_token' => 'Token name: letters, digits, "-", "_" (up to 100).',
			'trl_style_external_css' => 'The page CSS is large: it is served as an external file.',
			'trl_style_lcp_hidden' => 'The main (priority, LCP) image or its ancestor starts an animation hidden (opacity 0 / visibility hidden): the browser records no LCP while it is hidden; do not animate the first screen in.',
			'trl_style_overflow_risk' => 'A fixed width at the mobile base may overflow small screens: use max-width, %, min() or a breakpoint.',
			'trl_style_reduced_motion' => 'Animations are used and automatic prefers-reduced-motion handling is off: add media queries for (prefers-reduced-motion: reduce).',
			'trl_style_resource_missing' => 'A design or font resource in uses.resources does not exist.',
			'trl_style_unknown_breakpoint' => 'Unknown breakpoint.',
			'trl_style_unknown_pseudo' => 'Unknown pseudo-element.',
			'trl_style_unknown_state' => 'Unknown state.',
		] as $code => $message) {
			Errors::register($code, 422, $message, false, 'style');
		}

		$doc = $c->get(Document::class);
		$doc->section('styles', ['$ref' => StyleSchemas::REF . 'styles'], ['breakpoints' => [], 'rules' => [], 'keyframes' => [], 'custom_css' => ''], self::ID,
			'Landing styles: breakpoints, rules for selectors inside the landing, keyframes, custom CSS, reduced motion, font options. Node styles live in tree.nodes.<id>.style.');
		$doc->section('identity', ['$ref' => StyleSchemas::REF . 'identity'], [], self::ID,
			'Visual identity: logo, favicon, Apple touch icon, icons, theme-color, color-scheme, web app manifest.');
		if (!$doc->hasSection('tokens')) {
			$doc->section('tokens', ['$ref' => StyleSchemas::REF . 'tokens-map'], [], self::ID,
				'Design tokens of the landing (palettes, typography, spacing, sizes) → custom properties --<name> on the landing; node tokens override them for a subtree.');
		}

		$c->set(UrlPolicy::class, static fn (): UrlPolicy => new UrlPolicy());
		$c->set(CssValueValidator::class, static fn (Container $c): CssValueValidator => new CssValueValidator($c->get(UrlPolicy::class)));
		$c->set(Selectors::class, static fn (): Selectors => new Selectors());
		$c->set(Conditions::class, static fn (Container $c): Conditions => new Conditions($c->get(CssValueValidator::class), $c->get(Selectors::class)));
		$c->set(CustomCss::class, static fn (Container $c): CustomCss => new CustomCss($c->get(CssValueValidator::class), $c->get(Selectors::class), $c->get(Conditions::class)));
		$c->set(AssetStore::class, static fn (): AssetStore => new AssetStore());
		$c->set(FontFaces::class, static fn (Container $c): FontFaces => new FontFaces($c->get(AssetStore::class)));
		$c->set(FontStore::class, static fn (Container $c): FontStore => new FontStore($c->get(ResourceStoreInterface::class), $c->get(FontFaces::class), $c->get(AssetStore::class), $c->get(Defaults::class)));
		$c->set(FontStoreInterface::class, static fn (Container $c): FontStore => $c->get(FontStore::class));
		$c->set(ResourceSource::class, static fn (Container $c): ResourceSource => new ResourceSource($c));
		$c->set(StyleCompiler::class, static fn (Container $c): StyleCompiler => new StyleCompiler($c));
		$c->set(StyleCompilerInterface::class, static fn (Container $c): StyleCompilerInterface => $c->get(StyleCompiler::class));
		$c->set(ValueCheck::class, static fn (Container $c): ValueCheck => new ValueCheck($c->get(CssValueValidator::class), $c->get(Conditions::class)));
		$c->set(IdentityHead::class, static fn (Container $c): IdentityHead => new IdentityHead($c));
		$c->set(DocumentValidator::class, static fn (Container $c): DocumentValidator => new DocumentValidator(
			$c->get(CssValueValidator::class),
			$c->get(Selectors::class),
			$c->get(Conditions::class),
			$c->get(CustomCss::class),
			(int) $c->get(Defaults::class)->get('style.custom_css_max_bytes'),
		));

		$registry = $c->get(Registry::class);
		$registry->add(Registry::HEAD, $c->get(IdentityHead::class));
		$registry->add(Registry::VALIDATORS, new StyleValidator());
		$registry->add(Registry::PUBLISH_HOOKS, new ManifestPublisher($c));
		$registry->add(Registry::CONTROLLERS, new StyleRegistryController($c));

		// fonts and design sets are shared resources: without the data module there are none
		if ($c->has(ResourceStoreInterface::class)) {
			$registry->add(Registry::CONTROLLERS, new FontController($c));
			$store = $c->get(ResourceStoreInterface::class);
			$store->defineType('font', $schemas->get('font'), self::ID, 'Font family with its faces (WOFF/WOFF2 files in uploads/trl-fonts/<project>/). Upload and change through /fonts; use in a landing via uses.resources and var(--trl-font-<key>).');
			$store->defineType('design', $schemas->get('design'), self::ID, 'Design set of a project: tokens, breakpoints, rules, keyframes, custom CSS — applied to landings that list it in uses.resources.');
		}
	}

	public function boot(Container $c): void
	{
		add_filter(Hooks::VALIDATE_DOCUMENT, static fn (array $errors, array $document, ?string $landingId = null, ?string $projectId = null): array => $c->get(DocumentValidator::class)->filter($errors, $document, $landingId), 10, 4);
		// extension point for the resolver: re-check a CSS value after variable substitution
		// font files go with the font resource, whichever route deleted it (/fonts or /resources)
		add_action(Hooks::RESOURCE_DELETED, static function (array $record) use ($c): void {
			if (($record['type'] ?? '') === FontStore::TYPE && $c->has(ResourceStoreInterface::class)) {
				$c->get(FontStore::class)->onDeleted($record);
			}
		});
		// minification of the client JS bundle the core builds, module by module
		add_filter(Hooks::SCRIPT_BUNDLE_CODE, static fn (string $js, array $modules = []): string => JsMinifier::minifyBundle($js), 10, 2);
		// values substituted from variables inside styles and tokens: re-checked, invalid ones dropped by the resolver
		add_filter(Hooks::RESOLVE_VALUE_CHECK, static fn (array $errors, string $path, mixed $value, mixed $original = null, ?string $landingId = null): array => $c->get(ValueCheck::class)->filter($errors, $path, $value, $original, $landingId), 10, 5);
		add_filter('trl_style_value_error', static fn (?array $error, string $property, mixed $value): ?array => $error ?? $c->get(CssValueValidator::class)->validate($property, $value), 10, 3);
	}

	private static function errors(): void
	{
		Errors::register('trl_style_invalid_value', 422, 'A CSS value is not allowed or not valid for its property.', false, self::ID);
		Errors::register('trl_style_bad_selector', 422, 'A selector is not allowed.', false, self::ID);
		Errors::register('trl_style_bad_media', 422, 'A media query is not valid.', false, self::ID);
		Errors::register('trl_style_custom_css', 422, 'The custom CSS is not valid or uses something not allowed.', false, self::ID);
		Errors::register('trl_style_font_not_used', 422, 'Font options refer to a font the landing does not use.', false, self::ID);
		Errors::register('trl_style_asset_write', 500, 'A generated file (CSS, JS, manifest, font) could not be written.', true, self::ID);
		Errors::register('trl_font_invalid', 422, 'The font file is not a valid WOFF or WOFF2 font.', false, self::ID);
		Errors::register('trl_font_too_large', 413, 'The font file is too large.', false, self::ID);
		Errors::register('trl_font_file_missing', 422, 'The referenced font file is not on the server.', false, self::ID);
	}

	private static function defaults(Defaults $d): void
	{
		$d->define('style.breakpoints', Breakpoints::DEFAULT, ['type' => 'object', 'propertyNames' => ['pattern' => '^[a-z][a-z0-9_-]{0,31}$'], 'additionalProperties' => ['type' => 'string', 'format' => 'css-breakpoint'], 'maxProperties' => 12],
			'Breakpoints (mobile-first): name → minimum viewport width (px, em, rem). Projects (design sets) and landings (styles.breakpoints) override them.', self::ID);
		$d->define('style.inline_css_max_bytes', 65536, ['type' => 'integer', 'minimum' => 0, 'maximum' => 1048576],
			'Page CSS up to this size is inlined into <style> (HTML is compressed, no extra request); larger CSS is served as a content-addressed file uploads/trl/css/<hash>.css.', self::ID);
		$d->define('style.custom_css_max_bytes', 200000, ['type' => 'integer', 'minimum' => 1000, 'maximum' => 1000000],
			'Maximum size of custom CSS (styles.custom_css, design sets).', self::ID);
		$d->define('style.reduced_motion', 'reduce', ['enum' => ['reduce', 'none']],
			'"reduce": for users with prefers-reduced-motion the module turns animations, transitions and smooth scrolling off; "none": landings handle it themselves. A landing overrides it with styles.reduced_motion.', self::ID);
		$d->define('style.font_max_bytes', 5242880, ['type' => 'integer', 'minimum' => 1024, 'maximum' => 15728640],
			'Maximum size of one uploaded font file (WOFF/WOFF2), bytes.', self::ID);
		$d->define('style.font_display', 'swap', ['enum' => FontFaces::DISPLAY],
			'font-display of uploaded fonts unless the font or the landing sets it.', self::ID);
		$d->define('style.fallback_fonts', ['system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'Arial', 'sans-serif'], ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100]],
			'Fallback families of uploaded fonts unless the font sets its own.', self::ID);
		$d->define('style.favicon_fallback', 'empty', ['enum' => ['empty', 'site']],
			'Landing without its own favicon/icons: "empty" — an empty icon (the site\'s favicon is not shown on the landing); "site" — browser default (/favicon.ico of the site).', self::ID);
		$d->define('style.tokens', [], ['type' => 'object'],
			'Constructor-level design tokens (custom properties --<name> on every landing; projects, landings and nodes override them).', self::ID);
	}

	private static function formats(Container $c, SchemaRegistry $schemas): void
	{
		$f = $schemas->formats();
		$value = static function (string $property) use ($c): \Closure {
			return static function (string $v) use ($c, $property): bool {
				if (str_contains($v, '{{')) {
					return true; // checked after variable substitution
				}
				$r = $c->get(CssValueValidator::class)->compile($property, $v);
				return $r['ok'] && $r['css'] !== null;
			};
		};
		$f->register('css-length', $value('width'));
		$f->register('css-color', $value('color'));
		$f->register('css-time', $value('transition-duration'));
		$f->register('css-media-query', static fn (string $v): bool => str_contains($v, '{{') || $c->get(Conditions::class)->isMedia($v));
		$f->register('css-selector', static fn (string $v): bool => $c->get(Selectors::class)->check($v) === null);
		$f->register('css-unicode-range', static fn (string $v): bool => FontFaces::unicodeRange($v) !== null);
		$f->register('css-breakpoint', static fn (string $v): bool => Breakpoints::value($v) !== null);
	}
}
