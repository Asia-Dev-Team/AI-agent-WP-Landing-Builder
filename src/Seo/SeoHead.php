<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo;

use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * SEO part of the landing <head>: title, description, canonical, robots and the
 * X-Robots-Tag header, Open Graph, Twitter, dates and author, hreflang + x-default, additional meta, JSON-LD.
 * Every tag has its key (no duplicates); URLs are absolute; nothing is cut. Problems found while forming the
 * model go to the render issues once (here); the deeper checks are SeoValidator's.
 */
final class SeoHead implements HeadContributorInterface
{
	public function __construct(private readonly SeoPage $seo)
	{
	}

	public function head(ComputedState $state, RenderContext $ctx): array
	{
		$m = $this->seo->forContext($ctx);
		$p = $m['page'];
		foreach ([...$p['issues'], ...$m['graph']['issues']] as $i) {
			$ctx->addIssue($i);
		}
		$tags = [];
		$add = static function (HeadTag $t) use (&$tags): void {
			$tags[$t->key ?? ('#' . count($tags))] = $t;
		};
		if ($p['title'] !== '') {
			$add(HeadTag::title($p['title']));
		}
		if ($p['description'] !== null) {
			$add(HeadTag::meta('description', $p['description'], 'name', 20));
		}
		if (!$ctx->isPreview()) {
			// a preview: robots and X-Robots-Tag belong to Lifecycle's PreviewHead
			$add(HeadTag::meta('robots', $p['robots'], 'name', 21));
		}
		if ($p['canonical'] !== null) {
			$add(HeadTag::link('canonical', $p['canonical'], [], null, 22));
		}
		foreach ($p['alternates'] as $a) {
			$add(HeadTag::link('alternate', $a['url'], ['hreflang' => $a['hreflang']], null, 23));
		}
		if ($p['author'] !== null && $p['author']['name'] !== null) {
			$add(HeadTag::meta('author', $p['author']['name'], 'name', 24));
		}

		$og = $p['og'];
		$prop = static fn (string $name, ?string $value, int $order = 30, ?string $key = null): ?HeadTag => $value === null || $value === '' ? null : HeadTag::meta($name, $value, 'property', $order, $key);
		$list = [
			$prop('og:type', $og['type']), $prop('og:title', $og['title']), $prop('og:description', $og['description']),
			$prop('og:url', $og['url']), $prop('og:site_name', $og['site_name']), $prop('og:locale', $og['locale']),
		];
		$img = $og['image'];
		if (is_array($img)) {
			$list[] = $prop('og:image', $img['url'], 31);
			$list[] = $prop('og:image:type', $img['mime'], 31);
			$list[] = $prop('og:image:width', $img['width'] !== null ? (string) $img['width'] : null, 31);
			$list[] = $prop('og:image:height', $img['height'] !== null ? (string) $img['height'] : null, 31);
			$list[] = $prop('og:image:alt', $img['alt'] !== '' ? $img['alt'] : null, 31);
		}
		if ($og['type'] === 'article') {
			$list[] = $prop('article:published_time', $p['published_at'], 32);
			$list[] = $prop('article:modified_time', $p['modified_at'], 32);
			$list[] = $prop('article:author', $p['author']['url'] ?? $p['author']['name'] ?? null, 32);
		}
		$tw = $p['twitter'];
		$name = static fn (string $n, ?string $v): ?HeadTag => $v === null || $v === '' ? null : HeadTag::meta($n, $v, 'name', 33);
		array_push($list, $name('twitter:card', $tw['card']), $name('twitter:title', $tw['title']), $name('twitter:description', $tw['description']));
		if (is_array($tw['image'])) {
			$list[] = $name('twitter:image', $tw['image']['url']);
			$list[] = $name('twitter:image:alt', $tw['image']['alt'] !== '' ? $tw['image']['alt'] : null);
		}
		foreach ($list as $t) {
			if ($t !== null) {
				$add($t);
			}
		}

		// additional meta of the agent: never a second copy of a tag formed above, whatever the attribute
		// (name="og:title" repeats property="og:title"), nor of an earlier additional tag
		$formed = [];
		foreach ($tags as $t) {
			if ($t->tag === 'meta') {
				$formed[strtolower((string) ($t->attrs['name'] ?? $t->attrs['property'] ?? $t->attrs['http-equiv'] ?? ''))] = 'field';
			}
		}
		if ($ctx->isPreview()) {
			$formed['robots'] = 'field';
		}
		foreach ($p['meta'] as $x) {
			$n = strtolower($x['name']);
			if (isset($formed[$n])) {
				$ctx->addIssue(Issue::make(Issues::WARNING, 'trl_seo_meta_duplicate', $formed[$n] === 'field'
					? "Additional meta \"{$x['name']}\" repeats a tag formed from the SEO fields: it is left out. Change the field instead."
					: "Additional meta \"{$x['name']}\" is given twice in /seo/meta: the second is left out.", $x['path'], 'meta'));
				continue;
			}
			$formed[$n] = 'meta';
			$add(HeadTag::meta($x['name'], $x['content'], $x['attr'], 35));
		}

		if ($m['graph']['data'] !== null) {
			try {
				$add(HeadTag::jsonld($m['graph']['data'], 'jsonld', 90));
			} catch (\JsonException $e) {
				$ctx->addIssue(Issue::make(Issues::ERROR, 'trl_seo_json_invalid', 'The JSON-LD graph cannot be encoded as JSON (' . $e->getMessage() . '): it is left out.', '/jsonld', 'json'));
			}
		}

		if ($p['x_robots_tag'] !== null && !$ctx->isPreview()) {
			$ctx->header('X-Robots-Tag', $p['x_robots_tag']);
		}
		return array_values($tags);
	}
}
