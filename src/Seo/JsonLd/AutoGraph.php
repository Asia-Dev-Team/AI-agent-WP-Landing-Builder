<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\JsonLd;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Seo\Issue;
use AsiaDevTeam\LandingBuilder\Seo\Page\Images;
use AsiaDevTeam\LandingBuilder\Seo\Page\TreeReader;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;
use AsiaDevTeam\LandingBuilder\Seo\Page\Values;

/**
 * JSON-LD formed from the data of the page (mode auto / combined). Only what the page states:
 * - WebSite (site origin, og site name) and WebPage (URL, title, description, language, dates, author,
 *   publisher, primary image, breadcrumb, images, videos);
 * - BreadcrumbList from seo.breadcrumbs; ImageObject from og:image (primary image) and gallery images;
 * - FAQPage from "faq" composites (roles item / question / answer);
 * - VideoObject from "video" nodes (title, caption, poster, address); a video without title and address — skipped;
 * - Offer / AggregateOffer from "pricing" plans (roles plan / name / price): only a price text with exactly one
 *   number and no range ("от", "–"…); the currency only as the text states it; attached to jsonld.main_entity
 *   (without it they are left out);
 * - Review from "reviews" items (roles review / quote / author / rating / date) — attached to
 *   jsonld.main_entity only (a review needs the reviewed item); the author is the name the component shows
 *   before its source ("Anna, Google" → "Anna"); no aggregate rating is computed.
 * Each node has a stable @id <page URL>#<kind>[-<node id>], so a manual node with the same @id adds or
 * replaces properties (combined mode). Toggles: jsonld.auto.{website, webpage, breadcrumbs, faq, images,
 * videos, offers, reviews} (default true); jsonld.exclude — composite/video node ids left out.
 */
final class AutoGraph
{
	public const PARTS = ['website', 'webpage', 'breadcrumbs', 'faq', 'images', 'videos', 'offers', 'reviews'];

	public function __construct(private readonly Images $images)
	{
	}

	/**
	 * @param array $page PageSeoBuilder::build() result
	 * @return array{nodes: list<array{node: array, path: ?string, kind: string}>, offers: list<string>, reviews: list<string>, webpage: ?string,
	 *   kinds: array<string, list<string>>, issues: list<array>}
	 */
	public function nodes(ComputedState $state, array $page, string $pageUrl): array
	{
		$jsonld = is_array($state->doc['jsonld'] ?? null) ? $state->doc['jsonld'] : [];
		$on = static fn (string $part): bool => (($jsonld['auto'][$part] ?? true) !== false);
		$exclude = array_flip(array_values(array_filter(is_array($jsonld['exclude'] ?? null) ? $jsonld['exclude'] : [], 'is_string')));
		$tree = TreeReader::of($state);
		$origin = Urls::origin();
		$out = [];
		$issues = [];
		$offers = [];
		$reviews = [];
		$id = static fn (string $kind, ?string $node = null): string => $pageUrl . '#' . $kind . ($node !== null ? '-' . $node : '');
		$ref = static fn (string $iri): array => ['@id' => $iri];
		$visible = static fn (array $nodes): array => array_values(array_filter($nodes, static fn (array $n): bool => !isset($exclude[$n['id']])));

		$websiteId = $origin . '/#website';
		$website = $on('website') && $origin !== '';
		if ($website) {
			$site = ['@type' => 'WebSite', '@id' => $websiteId, 'url' => $origin . '/'];
			if (($page['og']['site_name'] ?? null) !== null) {
				$site['name'] = $page['og']['site_name'];
			}
			$out[] = ['node' => $site, 'path' => null, 'kind' => 'website'];
		}

		$webpage = null;
		if ($on('webpage')) {
			$webpage = ['@type' => 'WebPage', '@id' => $id('webpage'), 'url' => $pageUrl];
			foreach (['name' => $page['title'], 'description' => $page['description'], 'inLanguage' => $page['lang'],
				'datePublished' => $page['published_at'], 'dateModified' => $page['modified_at']] as $k => $v) {
				if ($v !== null && $v !== '') {
					$webpage[$k] = $v;
				}
			}
			if ($website) {
				$webpage['isPartOf'] = $ref($websiteId);
			}
			foreach (['author', 'publisher'] as $k) {
				$p = $page[$k] ?? null;
				if (is_array($p)) {
					// @type only as the agent gave it: a bare name is not guessed to be a Person or an Organization
					$webpage[$k] = $p['entity'] !== null ? ['$entity' => $p['entity']]
						: array_filter(['@type' => $p['type'], 'name' => $p['name'], 'url' => $p['url']], static fn ($v): bool => $v !== null);
				}
			}
		}

		if ($on('breadcrumbs') && ($page['breadcrumbs'] ?? []) !== []) {
			$items = [];
			foreach ($page['breadcrumbs'] as $i => $b) {
				$items[] = array_filter(['@type' => 'ListItem', 'position' => $i + 1, 'name' => $b['name'], 'item' => $b['url']], static fn ($v): bool => $v !== null);
			}
			$out[] = ['node' => ['@type' => 'BreadcrumbList', '@id' => $id('breadcrumb'), 'itemListElement' => $items], 'path' => '/seo/breadcrumbs', 'kind' => 'breadcrumbs'];
			if ($webpage !== null) {
				$webpage['breadcrumb'] = $ref($id('breadcrumb'));
			}
		}

		if ($on('images')) {
			$img = $page['og']['image'] ?? null;
			if (is_array($img)) {
				$out[] = ['node' => self::imageObject($id('primaryimage'), $img, null), 'path' => '/seo/og/image', 'kind' => 'images'];
				if ($webpage !== null) {
					$webpage['primaryImageOfPage'] = $ref($id('primaryimage'));
				}
			}
			$imageRefs = [];
			foreach ($visible($tree->ofType('gallery')) as $g) {
				foreach ($tree->members($g['id'])['image'] ?? [] as $n) {
					$r = $this->images->resolve($n['content']['media'] ?? null, ['width' => 1200]);
					if ($r === null) {
						continue;
					}
					$caption = is_string($n['content']['caption'] ?? null) ? TreeReader::squash($n['content']['caption']) : null;
					$out[] = ['node' => self::imageObject($id('image', $n['id']), $r, $caption), 'path' => self::nodePath($n['id']), 'kind' => 'images'];
					$imageRefs[] = $ref($id('image', $n['id']));
				}
			}
			if ($webpage !== null && $imageRefs !== []) {
				$webpage['image'] = $imageRefs;
			}
		}

		if ($on('faq')) {
			$questions = [];
			foreach ($visible($tree->ofType('faq')) as $f) {
				$m = $tree->members($f['id']);
				foreach ($m['item'] ?? [] as $item) {
					$q = $tree->membersWithin($m, 'question', $item['id'])[0] ?? null;
					$a = $tree->membersWithin($m, 'answer', $item['id'])[0] ?? null;
					$qt = $q !== null ? $tree->text($q['id']) : '';
					$at = $a !== null ? $tree->text($a['id']) : '';
					if ($qt === '' || $at === '') {
						$issues[] = Issue::make('info', 'trl_seo_jsonld_auto_skipped', 'FAQ item without question or answer text is not marked up.', self::nodePath($item['id']), 'jsonld');
						continue;
					}
					$questions[] = ['@type' => 'Question', 'name' => $qt, 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $at]];
				}
			}
			if ($questions !== []) {
				$faq = ['@type' => 'FAQPage', '@id' => $id('faq'), 'url' => $pageUrl, 'mainEntity' => $questions];
				if ($page['lang'] !== '') {
					$faq['inLanguage'] = $page['lang'];
				}
				$out[] = ['node' => $faq, 'path' => null, 'kind' => 'faq'];
			}
		}

		if ($on('videos')) {
			$videoRefs = [];
			foreach ($visible($tree->ofType('video')) as $v) {
				$c = is_array($v['content'] ?? null) ? $v['content'] : [];
				$node = ['@type' => 'VideoObject', '@id' => $id('video', $v['id'])];
				if (is_string($c['title'] ?? null) && TreeReader::squash($c['title']) !== '') {
					$node['name'] = TreeReader::squash($c['title']);
				}
				if (is_string($c['caption'] ?? null) && TreeReader::squash($c['caption']) !== '') {
					$node['description'] = TreeReader::squash($c['caption']);
				}
				$poster = $this->images->resolve($c['poster'] ?? null);
				if ($poster !== null) {
					$node['thumbnailUrl'] = $poster['url'];
				}
				if (is_string($c['url'] ?? null) && ($u = Urls::absolute($c['url'])) !== null) {
					$node['embedUrl'] = $u;
				}
				$file = is_array($c['media'] ?? null) ? $this->images->file($c['media']) : null;
				if ($file !== null) {
					$node['contentUrl'] = $file;
				}
				if (!isset($node['name']) && !isset($node['embedUrl']) && !isset($node['contentUrl'])) {
					$issues[] = Issue::make('info', 'trl_seo_jsonld_auto_skipped', 'Video without a title and an address is not marked up.', self::nodePath($v['id']), 'jsonld');
					continue;
				}
				$out[] = ['node' => $node, 'path' => self::nodePath($v['id']), 'kind' => 'videos'];
				$videoRefs[] = $ref($id('video', $v['id']));
			}
			if ($webpage !== null && $videoRefs !== []) {
				$webpage['video'] = $videoRefs;
			}
		}

		if ($on('offers')) {
			foreach ($visible($tree->ofType('pricing')) as $p) {
				$m = $tree->members($p['id']);
				$list = [];
				foreach ($m['plan'] ?? [] as $plan) {
					$priceNode = $tree->membersWithin($m, 'price', $plan['id'])[0] ?? null;
					$price = $priceNode !== null ? Values::price($tree->text($priceNode['id'])) : null;
					if ($price === null) {
						$issues[] = Issue::make('info', 'trl_seo_jsonld_auto_skipped', 'Pricing plan without one exact visible price (none, several numbers or a range) is not marked up as an Offer.', self::nodePath($plan['id']), 'jsonld');
						continue;
					}
					$offer = ['@type' => 'Offer', '@id' => $id('offer', $plan['id']), 'price' => $price['amount']];
					if ($price['currency'] !== null) {
						$offer['priceCurrency'] = $price['currency'];
					}
					$name = $tree->membersWithin($m, 'name', $plan['id'])[0] ?? null;
					if ($name !== null && ($nt = $tree->text($name['id'])) !== '') {
						$offer['name'] = $nt;
					}
					$offer['url'] = $pageUrl;
					$list[] = $offer;
				}
				foreach ($list as $o) {
					$out[] = ['node' => $o, 'path' => self::nodePath($p['id']), 'kind' => 'offers'];
				}
				$currencies = array_values(array_unique(array_map(static fn (array $o): string => $o['priceCurrency'] ?? '', $list)));
				if (count($list) > 1 && count($currencies) === 1 && $currencies[0] !== '') {
					$amounts = array_map(static fn (array $o): int|float => $o['price'], $list);
					$out[] = ['node' => ['@type' => 'AggregateOffer', '@id' => $id('offers', $p['id']), 'lowPrice' => min($amounts), 'highPrice' => max($amounts),
						'priceCurrency' => $currencies[0], 'offerCount' => count($list), 'offers' => array_map(static fn (array $o): array => ['@id' => $o['@id']], $list)], 'path' => self::nodePath($p['id']), 'kind' => 'offers'];
					$offers[] = $id('offers', $p['id']);
				} else {
					array_push($offers, ...array_map(static fn (array $o): string => $o['@id'], $list));
				}
			}
		}

		if ($on('reviews')) {
			foreach ($visible($tree->ofType('reviews')) as $r) {
				$m = $tree->members($r['id']);
				foreach ($m['review'] ?? [] as $rv) {
					$quote = $tree->membersWithin($m, 'quote', $rv['id'])[0] ?? null;
					$body = $quote !== null ? $tree->text($quote['id']) : '';
					if ($body === '') {
						$issues[] = Issue::make('info', 'trl_seo_jsonld_auto_skipped', 'Review without its text is not marked up.', self::nodePath($rv['id']), 'jsonld');
						continue;
					}
					$node = ['@type' => 'Review', '@id' => $id('review', $rv['id']), 'reviewBody' => $body];
					$author = $tree->membersWithin($m, 'author', $rv['id'])[0] ?? null;
					if ($author !== null && ($at = trim(explode(', ', $tree->text($author['id']), 2)[0])) !== '') {
						// the component shows "<name>, <source>": the source is not a part of the name
						$node['author'] = ['@type' => 'Person', 'name' => $at];
					}
					$rating = $tree->membersWithin($m, 'rating', $rv['id'])[0] ?? null;
					$value = $rating !== null ? Values::toNumber($rating['content']['value'] ?? null) : null;
					if ($value !== null) {
						$node['reviewRating'] = ['@type' => 'Rating', 'ratingValue' => $value];
						$best = Values::toNumber($rating['attrs']['data-max'] ?? null);
						if ($best !== null) {
							$node['reviewRating']['bestRating'] = $best;
						}
					}
					$date = $tree->membersWithin($m, 'date', $rv['id'])[0] ?? null;
					if ($date !== null && ($d = Values::isoDate($date['content']['datetime'] ?? null)) !== null) {
						$node['datePublished'] = $d;
					}
					$out[] = ['node' => $node, 'path' => self::nodePath($rv['id']), 'kind' => 'reviews'];
					$reviews[] = $node['@id'];
				}
			}
		}

		if ($webpage !== null) {
			// path /seo: author and publisher of the page node come from /seo/author, /seo/publisher
			array_splice($out, $website ? 1 : 0, 0, [['node' => $webpage, 'path' => '/seo', 'kind' => 'webpage']]);
		}
		$kinds = [];
		foreach ($out as $o) {
			$kinds[$o['kind']][] = (string) $o['node']['@id'];
		}
		return ['nodes' => $out, 'offers' => $offers, 'reviews' => $reviews, 'webpage' => $webpage['@id'] ?? null, 'kinds' => $kinds, 'issues' => $issues];
	}

	private static function imageObject(string $iri, array $img, ?string $caption): array
	{
		$node = ['@type' => 'ImageObject', '@id' => $iri, 'contentUrl' => $img['url'], 'url' => $img['url']];
		if (($img['width'] ?? null) !== null) {
			$node['width'] = $img['width'];
		}
		if (($img['height'] ?? null) !== null) {
			$node['height'] = $img['height'];
		}
		if ($caption !== null && $caption !== '') {
			$node['caption'] = $caption;
		}
		return $node;
	}

	public static function nodePath(string $id): string
	{
		return '/tree/nodes/' . JsonPointer::escape($id);
	}
}
