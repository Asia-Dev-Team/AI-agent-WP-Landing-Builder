<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

use AsiaDevTeam\LandingBuilder\Core\Html;

/**
 * The landing HTML document — no theme templates, no wp_head()/wp_footer().
 * <html lang dir> → <head>: charset, contributors' tags (the viewport comes from the pipeline), page
 * CSS → <body> with the landing scope classes → body-start slot (skip link, analytics noscript) →
 * component tree → body-end slot → config JSON and one deferred bundle of the client modules
 * (content-hash name: a site's service worker may cache unversioned static files forever).
 */
final class PageTemplate
{
	/** @param list<HeadTag> $head */
	public static function html(ComputedState $state, RenderContext $ctx, array $head, string $css, string $body): string
	{
		$meta = (array) ($state->doc['meta'] ?? []);
		$lang = self::langAttr($meta);
		$dir = (($meta['dir'] ?? 'ltr') === 'rtl') ? 'rtl' : 'ltr';
		$landing = (string) ($ctx->options->landingId ?? 'draft');

		$out = "<!DOCTYPE html>\n<html lang=\"" . Html::esc($lang) . '" dir="' . $dir . "\">\n<head>\n";
		$out .= "<meta charset=\"utf-8\">\n";
		foreach ($head as $tag) {
			$tagHtml = $tag->html();
			if ($tagHtml !== '') {
				$out .= $tagHtml . "\n";
			}
		}
		if ($css !== '') {
			$out .= '<style id="trl-css">' . HeadTag::css($css) . "</style>\n";
		}
		$out .= "</head>\n";
		$slots = $ctx->bodySlots();
		$out .= '<body class="trl-page trl-l-' . Html::esc(self::cssId($landing)) . '">' . "\n";
		if ($slots['start'] !== '') {
			$out .= $slots['start'] . "\n";
		}
		$out .= $body . "\n";
		if ($slots['end'] !== '') {
			$out .= $slots['end'] . "\n";
		}
		$out .= self::scripts($ctx);
		$out .= "</body>\n</html>\n";
		return $out;
	}

	/** BCP 47 lang from meta.lang + meta.region, e.g. "ru-TH". */
	public static function langAttr(array $meta): string
	{
		$lang = preg_match('/^[a-z]{2,3}(-[A-Za-z]{4})?$/D', (string) ($meta['lang'] ?? '')) ? (string) $meta['lang'] : 'ru';
		$region = (string) ($meta['region'] ?? '');
		return preg_match('/^([A-Z]{2}|\d{3})$/D', $region) ? $lang . '-' . $region : $lang;
	}

	/** CSS-safe form of an id for class names. */
	public static function cssId(string $id): string
	{
		return strtolower((string) preg_replace('/[^A-Za-z0-9_-]/', '-', $id));
	}

	private static function scripts(RenderContext $ctx): string
	{
		$scripts = $ctx->scripts();
		if ($scripts === []) {
			return '';
		}
		// project: the client keeps the visitor's consent decision per project (events.js, trl_consent:<project>)
		$config = ['mode' => $ctx->mode(), 'landing' => $ctx->options->landingId, 'project' => $ctx->options->projectId, 'version' => $ctx->options->versionId, 'modules' => $scripts];
		$json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
		$out = '<script type="application/json" id="trl-config">' . $json . "</script>\n";
		$modules = array_keys($scripts);
		sort($modules);
		// API renders (GET …/html, validate, dry run) never write files
		$bundle = ScriptBundle::url($modules, $ctx->mode() !== RenderContext::API);
		if ($bundle !== null) {
			return $out . '<script src="' . Html::esc($bundle) . "\" defer></script>\n";
		}
		// no bundle (uploads not writable, or an API render before the first public one): the module files one by one, versioned by content
		foreach ($modules as $module) {
			$file = TRL_DIR . 'assets/js/' . $module . '.js';
			if (!is_file($file)) {
				continue;
			}
			$ver = substr(md5_file($file) ?: TRL_VERSION, 0, 10);
			$out .= '<script src="' . Html::esc(TRL_URL . 'assets/js/' . $module . '.js?v=' . $ver) . "\" defer></script>\n";
		}
		return $out;
	}
}
