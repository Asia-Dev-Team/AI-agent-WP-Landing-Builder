<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

/**
 * Base CSS of the components the page actually uses — structural defaults only, at zero
 * specificity (:where), so any style of the agent (style module: .trl-l-<landing> .trl-n-<node>)
 * wins. A few structural rules that must hold (hidden attribute, visually hidden text, menu
 * collapse) use !important. Surfaces (sticky bar) take the design tokens --surface, --on-surface and
 * --border when the landing defines them, else the system colors Canvas/CanvasText.
 */
final class BaseCss
{
	private const PARTS = [
		'core' => '.trl-sr-only{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}'
			. '.trl-skip-link{position:absolute;left:.5rem;top:.5rem;z-index:1000;padding:.5rem 1rem;background:Canvas;color:CanvasText;outline:2px solid;transform:translateY(-200%)}.trl-skip-link:focus{transform:none}'
			. '.trl-page [hidden]:not([hidden=until-found]){display:none!important}'
			. ':where(.trl-page) :where(img,video,iframe,svg){max-width:100%}:where(.trl-page) :where(img,video){height:auto}',
		'layout' => ':where(.trl-c-container){width:min(100% - 2*var(--trl-gutter,1rem),var(--trl-container,72rem));margin-inline:auto}'
			. ':where(.trl-c-row){display:flex;flex-wrap:wrap;gap:var(--trl-gap,1rem)}'
			. ':where(.trl-c-row)>:where(.trl-c-column){flex:1 1 0;min-width:min(100%,var(--trl-col-min,12rem))}'
			. ':where(.trl-c-grid){display:grid;gap:var(--trl-gap,1rem);grid-template-columns:repeat(auto-fit,minmax(min(var(--trl-grid-min,16rem),100%),1fr))}'
			. ':where(ul.trl-c-row,ol.trl-c-row,ul.trl-c-grid,ol.trl-c-grid){list-style:none;margin:0;padding:0}',
		'details' => ':where(.trl-page summary){cursor:pointer}',
		'table' => ':where(.trl-scroll-x){overflow-x:auto;max-width:100%}:where(.trl-scroll-x):focus-visible{outline:2px solid;outline-offset:2px}',
		'embed' => ':where(.trl-embed){position:relative;width:100%;aspect-ratio:16/9;overflow:hidden}'
			. ':where(.trl-ar-4-3){aspect-ratio:4/3}:where(.trl-ar-1-1){aspect-ratio:1/1}:where(.trl-ar-9-16){aspect-ratio:9/16}:where(.trl-ar-21-9){aspect-ratio:21/9}:where(.trl-ar-3-2){aspect-ratio:3/2}:where(.trl-ar-2-1){aspect-ratio:2/1}:where(.trl-ar-auto){aspect-ratio:auto}'
			. ':where(.trl-embed)>:where(iframe,.trl-embed__facade){position:absolute;inset:0;width:100%;height:100%;border:0}'
			. ':where(.trl-ar-auto)>:where(iframe){position:static;height:var(--trl-embed-height,450px)}'
			. ':where(.trl-embed__facade){display:block;background:#111;color:#fff;text-decoration:none}'
			. ':where(.trl-embed__poster){width:100%;height:100%;object-fit:cover}'
			. ':where(.trl-embed__play){position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);width:4rem;height:4rem;border-radius:50%;background:rgb(0 0 0/.65);display:grid;place-items:center}'
			. ':where(.trl-embed__play) svg{width:2rem;height:2rem;fill:currentColor}'
			. ':where(.trl-embed__title){position:absolute;left:0;right:0;bottom:0;padding:.75rem 1rem;background:linear-gradient(transparent,rgb(0 0 0/.7))}'
			. ':where(.trl-embed__facade):focus-visible{outline:3px solid;outline-offset:-3px}'
			. ':where(.trl-video__file){display:block;width:100%}',
		'icon' => ':where(.trl-icon){display:inline-block;width:1em;height:1em;vertical-align:-.125em;flex:none}',
		'tabs' => ':where([role=tablist]){display:flex;flex-wrap:wrap;gap:.25rem}:where([role=tablist][aria-orientation=vertical]){flex-direction:column}',
		'slider' => ':where(.trl-c-slider){position:relative}'
			. ':where(.trl-c-slider [data-trl-track]){display:flex;gap:var(--trl-gap,1rem);overflow-x:auto;scroll-snap-type:x mandatory;scroll-behavior:smooth;overscroll-behavior-x:contain;scrollbar-width:thin;list-style:none;margin:0;padding:0}'
			. ':where(.trl-c-slider [data-trl-slide]){flex:0 0 calc((100% - (var(--trl-per-view,1) - 1)*var(--trl-gap,1rem))/var(--trl-per-view,1));min-width:0;scroll-snap-align:start}'
			. ':where(.trl-c-slider [data-trl-controls],.trl-slider__dots){display:flex;gap:.5rem;justify-content:center;margin-top:.75rem}'
			. ':where(.trl-slider__dot[aria-current=true]){outline:2px solid}'
			. '@media (prefers-reduced-motion:reduce){:where(.trl-c-slider [data-trl-track]){scroll-behavior:auto}}',
		'modal' => ':where(dialog.trl-c-modal){max-width:min(40rem,100% - 2rem);max-height:calc(100dvh - 2rem);overflow:auto;padding:1.5rem;border:0;border-radius:.5rem}'
			. ':where(dialog.trl-c-modal)::backdrop{background:rgb(0 0 0/.5)}'
			. ':where(dialog.trl-c-modal .trl-r-header){display:flex;align-items:flex-start;justify-content:space-between;gap:1rem}'
			. 'html.trl-modal-open{overflow:hidden}',
		'nav' => ':where(.trl-c-nav [data-trl-nav-panel][popover]){position:fixed;inset:0 0 auto 0;margin:0;width:auto;max-height:100dvh;overflow:auto;padding:1rem;border:0;background:Canvas;color:CanvasText;box-shadow:0 .5rem 1.5rem rgb(0 0 0/.2)}'
			. ':where(.trl-c-nav .trl-r-list,.trl-c-nav .trl-r-submenu){list-style:none;margin:0;padding:0}',
		'sticky' => ':where(.trl-c-sticky-bar){position:fixed;left:0;right:0;z-index:50;padding-left:env(safe-area-inset-left);padding-right:env(safe-area-inset-right);background:var(--surface,Canvas);color:var(--on-surface,CanvasText);transition:transform .2s ease}'
			. ':where(.trl-c-sticky-bar[data-trl-sticky=bottom]){bottom:0;padding-bottom:env(safe-area-inset-bottom);box-shadow:0 -1px 0 var(--border,rgb(0 0 0/.12)),0 -.25rem 1rem rgb(0 0 0/.08)}'
			. ':where(.trl-c-sticky-bar[data-trl-sticky=top]){top:0;padding-top:env(safe-area-inset-top);box-shadow:0 1px 0 var(--border,rgb(0 0 0/.12)),0 .25rem 1rem rgb(0 0 0/.08)}'
			. ':where(.trl-c-sticky-bar.trl-is-hidden[data-trl-sticky=bottom]){transform:translateY(110%)}:where(.trl-c-sticky-bar.trl-is-hidden[data-trl-sticky=top]){transform:translateY(-110%)}'
			. ':where(.trl-c-header[data-trl-sticky=top]){position:sticky;top:0;z-index:40;background:Canvas}'
			. ':where(html){scroll-padding-top:var(--trl-sticky-top,0px)}'
			. '@media (prefers-reduced-motion:reduce){:where(.trl-c-sticky-bar){transition:none}}',
	];

	/** @return list<string> */
	public static function parts(): array
	{
		return array_keys(self::PARTS);
	}

	/** @param list<string> $features */
	public static function css(array $features): string
	{
		$out = '';
		foreach (self::PARTS as $name => $css) {
			if ($name === 'core' || in_array($name, $features, true)) {
				$out .= $css;
			}
		}
		return $out;
	}
}
