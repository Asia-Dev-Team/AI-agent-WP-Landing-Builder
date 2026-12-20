<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo;

use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\GraphBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Page\PageSeoBuilder;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput;

/**
 * The SEO model of one computed landing: the page part (PageSeoBuilder) and the JSON-LD graph (GraphBuilder).
 * One render computes it once: the head contributor and the validator share it through the render context.
 */
final class SeoPage
{
	private const BAG = 'seo.model';

	public function __construct(private readonly PageSeoBuilder $pages, private readonly GraphBuilder $graphs)
	{
	}

	/** @return array{page: array, graph: array} */
	public function compute(ComputedState $state, SeoInput $in, bool $alternates = true, bool $graph = true): array
	{
		$page = $this->pages->build($state, $in, $alternates);
		return ['page' => $page, 'graph' => $graph ? $this->graphs->build($state, $in, $page) : ['mode' => 'off', 'data' => null, 'nodes' => [], 'issues' => [], 'linked' => []]];
	}

	/** @return array{page: array, graph: array} the model of this render (computed on first use) */
	public function forContext(RenderContext $ctx): array
	{
		$m = $ctx->get(self::BAG);
		if (!is_array($m)) {
			$m = $this->compute($ctx->state, SeoInput::fromContext($ctx));
			$ctx->put(self::BAG, $m);
		}
		return $m;
	}
}
