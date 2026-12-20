<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\ScriptBundle;

/**
 * <style id="trl-components-css"> with the base CSS of the page (always: visually hidden text, skip
 * link, the hidden attribute, media max-width — the style module relies on it) and of the components
 * used on the page, and the node-specific structural rules (menu collapse breakpoints, space reserved for sticky bars). The
 * style module's page CSS comes later in <head>, so agent styles override it.
 *
 * Client visibility (Kit::clientVisibility): <script type="application/json" id="trl-visibility">
 * {project, nodes: {"<node id>": {el, when?, remember?}}} and assets/js/visibility.js by a path from the site root
 * (content-hashed file, like the bundle; no path — the error trl_components_visibility_script). The script blocks parsing only when nodes are decided before the first paint (it then
 * watches the parser and sets or removes their hidden attribute as they appear: no flash, no layout shift);
 * for show / hide / toggle / set_var actions alone it is deferred (runs before the bundle).
 */
final class ComponentsHead implements HeadContributorInterface
{
	public const VISIBILITY_SCRIPT = 'visibility.js';

	public function __construct(private readonly Kit $kit)
	{
	}

	public function head(ComputedState $state, RenderContext $ctx): array
	{
		$rs = $ctx->get(RenderState::BAG_KEY);
		if (!$rs instanceof RenderState) {
			return [];
		}
		$tags = [];
		$css = $this->kit->settings->get($state->doc, 'components.base_css', true) === false ? '' : BaseCss::css(array_keys($rs->features));
		ksort($rs->nodeCss);
		$css .= implode('', $rs->nodeCss);
		if ($css !== '') {
			$tags[] = new HeadTag('style', ['id' => 'trl-components-css'], $css, 'components-css', 45);
		}
		if ($rs->clientVisibility) {
			array_push($tags, ...self::visibility($rs, $ctx));
		}
		return $tags;
	}

	/** @return list<HeadTag> */
	private static function visibility(RenderState $rs, RenderContext $ctx): array
	{
		$nodes = $rs->visibility;
		ksort($nodes);
		$config = ['project' => (string) ($ctx->options->projectId ?? ''), 'nodes' => $nodes === [] ? new \stdClass() : $nodes];
		$json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
		// API renders (GET …/html, validate, dry run) never write files: the plugin file versioned by content
		$url = ScriptBundle::assetUrl(self::VISIBILITY_SCRIPT, $ctx->mode() !== RenderContext::API)
			?? TRL_URL . 'assets/js/' . self::VISIBILITY_SCRIPT . '?v=' . substr((string) md5_file(TRL_DIR . 'assets/js/' . self::VISIBILITY_SCRIPT), 0, 10);
		$src = self::rootRelative($url);
		$configTag = new HeadTag('script', ['type' => 'application/json', 'id' => 'trl-visibility'], $json, 'visibility-config', 46);
		if ($src === null) {
			$ctx->addIssue(Issues::error('trl_components_visibility_script', 'The client visibility script has no address on this site (' . $url . '): conditions "when", show / hide / toggle and remembered states would not work.', null));
			return [$configTag];
		}
		return [$configTag, new HeadTag('script', ['src' => $src, 'defer' => $nodes === []], null, 'visibility-script', 47)];
	}

	/**
	 * Path from the site root ("/wp-content/…/visibility.js?v=…") like the CSS files of the style module: <head>
	 * accepts a script of the site itself, whatever host, scheme or port the uploads or plugin URL carries (CDN,
	 * upload_url_path, WP_CONTENT_URL, http behind https). Null — no path.
	 */
	private static function rootRelative(string $url): ?string
	{
		$path = parse_url($url, PHP_URL_PATH);
		if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//') || !str_ends_with($path, '.js') || HeadTag::url($path) === '') {
			return null;
		}
		$query = parse_url($url, PHP_URL_QUERY);
		return $path . (is_string($query) && $query !== '' ? '?' . $query : '');
	}
}
