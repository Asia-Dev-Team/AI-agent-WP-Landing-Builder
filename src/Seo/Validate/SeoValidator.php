<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Validate;

use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Seo\Page\SeoInput;
use AsiaDevTeam\LandingBuilder\Seo\SeoPage;

/**
 * SEO checks of /validate and publishing: page checks, the JSON-LD graph, structured vs visible data.
 * The problems found while forming the head (missing entity, missing node, invalid canonical…) are already in
 * the render issues (SeoHead); this adds the deeper checks. Issues carry "check" — the kind of check.
 */
final class SeoValidator implements ValidatorContributorInterface
{
	public function __construct(
		private readonly SeoPage $seo,
		private readonly PageChecks $page,
		private readonly GraphChecks $graph,
		private readonly VisibleChecks $visible,
	) {
	}

	public function validate(ComputedState $state, RenderContext $ctx): array
	{
		$m = $this->seo->forContext($ctx);
		$now = SeoInput::fromContext($ctx)->now();
		return [
			...$this->page->check($m['page'], $ctx),
			...$this->graph->check($m['graph'], $state, $now),
			...$this->visible->check($m['graph'], $state),
		];
	}

	/**
	 * Conflicts between what the page shows and its structured data, for GET /expiry/report
	 * (Hooks::EXPIRY_CONFLICTS): the working copy of a landing.
	 *
	 * @return list<array{code: string, message: string, path: ?string, level: string, json_value: mixed}>
	 */
	public function conflicts(array $landing, ComputedState $state): array
	{
		$in = new SeoInput(RenderContext::API, isset($landing['id']) ? (string) $landing['id'] : null, isset($landing['project_id']) ? (string) $landing['project_id'] : null);
		$m = $this->seo->compute($state, $in, false);
		$out = [];
		foreach ($this->visible->check($m['graph'], $state) as $i) {
			$out[] = ['kind' => 'jsonld_visible', 'code' => $i['code'], 'level' => $i['level'], 'message' => $i['message'], 'path' => $i['path'], 'json_value' => $i['json_value'] ?? null];
		}
		return $out;
	}
}
