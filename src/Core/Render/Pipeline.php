<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\BodyRendererInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ScriptContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\StyleCompilerInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Registry;

/**
 * The single page-forming pipeline, used for the public page, the preview and
 * the API (GET /landings/{id}/html|head|jsonld): resolve → body → style → head → scripts → page.
 * A missing module simply contributes nothing.
 */
final class Pipeline
{
	public function __construct(private readonly Container $c)
	{
	}

	public function render(array $document, RenderOptions $options): RenderResult
	{
		return $this->run($document, $options)[0];
	}

	/** @return array{0: RenderResult, 1: RenderContext} */
	private function run(array $document, RenderOptions $options): array
	{
		$document = $this->c->get(Document::class)->upgrade($document);
		$state = $this->c->has(ResolverInterface::class)
			? $this->c->get(ResolverInterface::class)->resolve($document, $options->resolveContext())
			: new ComputedState($document);
		$ctx = new RenderContext($state, $options, $this->c);

		$body = $this->c->has(BodyRendererInterface::class) ? $this->c->get(BodyRendererInterface::class)->render($state, $ctx) : '';
		$style = $this->c->has(StyleCompilerInterface::class) ? $this->c->get(StyleCompilerInterface::class)->compile($state, $ctx) : new StyleResult();
		foreach ($style->issues as $i) {
			$ctx->addIssue($i);
		}

		$registry = $this->c->get(Registry::class);
		// built-in defaults first: a contributor replaces them by key, silently (not a duplicate)
		$tags = [HeadTag::meta('viewport', 'width=device-width, initial-scale=1, viewport-fit=cover', 'name', 5)];
		$soft = ['meta:name=viewport' => true];
		foreach ($registry->all(Registry::HEAD) as $contributor) {
			if ($contributor instanceof HeadContributorInterface) {
				array_push($tags, ...$contributor->head($state, $ctx));
			}
		}
		array_push($tags, ...$style->headTags);
		foreach ($registry->all(Registry::SCRIPTS) as $contributor) {
			if ($contributor instanceof ScriptContributorInterface) {
				$contributor->scripts($state, $ctx);
			}
		}
		$head = $this->dedupe($tags, $ctx, $soft);
		$html = PageTemplate::html($state, $ctx, $head, $style->css, $body);

		return [new RenderResult($html, $body, $head, $style->css, $ctx->scripts(), $state, $ctx->dependencies(), $ctx->issues(), $ctx->headers()), $ctx];
	}

	/** Validation of a computed document by every module; no data is changed. */
	public function validate(array $document, RenderOptions $options): array
	{
		[$result, $ctx] = $this->run($document, $options);
		$extra = [];
		foreach ($this->c->get(Registry::class)->all(Registry::VALIDATORS) as $v) {
			if ($v instanceof ValidatorContributorInterface) {
				array_push($extra, ...$v->validate($result->state, $ctx));
			}
		}
		// render issues + anything validators added to the shared context + what they returned
		$issues = [...$ctx->issues(), ...$extra];
		return ['issues' => $issues, 'grouped' => Issues::group($issues), 'blocking' => Issues::hasBlocking($issues), 'result' => $result];
	}

	/**
	 * @param list<HeadTag> $tags
	 * @param array<string, true> $soft keys of built-in defaults: replacing them is not a duplicate
	 * @return list<HeadTag> one tag per key, the later contributor wins; a warning per real duplicate
	 */
	private function dedupe(array $tags, RenderContext $ctx, array $soft = []): array
	{
		$byKey = [];
		$free = [];
		foreach ($tags as $t) {
			if ($t->key === null) {
				$free[] = $t;
				continue;
			}
			if (isset($byKey[$t->key])) {
				if (isset($soft[$t->key])) {
					unset($soft[$t->key]);
				} else {
					$ctx->addIssue(Issues::warning('trl_duplicate_head_tag', "Duplicate <head> element replaced: {$t->key}.", '/seo'));
				}
			}
			$byKey[$t->key] = $t;
		}
		$all = [...array_values($byKey), ...$free];
		usort($all, static fn (HeadTag $a, HeadTag $b): int => $a->order <=> $b->order);
		return $all;
	}
}
