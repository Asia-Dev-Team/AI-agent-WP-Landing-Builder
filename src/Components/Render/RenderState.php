<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Render;

use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * State of the component tree render of one page (kept in the RenderContext bag, so two renders
 * never share it): ARIA wiring set by composite components on their inner nodes, element ids that
 * must be printed, client behaviors and base CSS parts the page uses, client visibility (nodes decided in the
 * browser), cycle guard.
 */
final class RenderState
{
	public const BAG_KEY = 'components.state';

	/** @var array<string, array{force: array<string, mixed>, soft: array<string, mixed>, classes: list<string>}> */
	public array $overlay = [];

	/** @var array<string, true> node ids whose element id must be printed */
	public array $forcedIds = [];

	/** @var array<string, true> */
	public array $behaviors = [];

	/** @var array<string, true> base CSS parts (Render\BaseCss) */
	public array $features = [];

	/** @var array<string, string> node-specific CSS (key => rules) */
	public array $nodeCss = [];

	/** @var array<string, true> nodes being rendered (cycle guard) */
	public array $visiting = [];

	/** @var array<string, true> nodes that produced an element (for the style module: CSS only for them) */
	public array $rendered = [];

	/** @var array<string, string> printed element id => node id (duplicates are reported) */
	public array $htmlIds = [];

	/** @var array<string, array{el: string, when?: list<array>, remember?: bool}> nodes decided by the client visibility before the first paint */
	public array $visibility = [];

	/** the page uses the client visibility (conditions, show / hide / toggle / set_var actions) */
	public bool $clientVisibility = false;

	/** @var array<string, mixed> free per-render values of types (e.g. counters) */
	public array $vars = [];

	public int $depth = 0;

	public static function of(RenderContext $ctx): self
	{
		$s = $ctx->get(self::BAG_KEY);
		if (!$s instanceof self) {
			$s = new self();
			$ctx->put(self::BAG_KEY, $s);
		}
		return $s;
	}

	public static function reset(RenderContext $ctx): self
	{
		$s = new self();
		$ctx->put(self::BAG_KEY, $s);
		return $s;
	}
}
