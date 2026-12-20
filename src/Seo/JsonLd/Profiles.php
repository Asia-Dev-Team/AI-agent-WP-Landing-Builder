<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\JsonLd;

/**
 * Required and recommended properties of the supported profiles (Google Search rich results and
 * structured data guidelines, checked 2026-12): a profile applies to its type and every subtype
 * (LocalBusiness → TravelAgency…). "a|b" — one of them. A missing required property makes the node
 * ineligible for the rich result (warning); a missing recommended one is information.
 */
final class Profiles
{
	public const PROFILES = [
		'FAQPage' => ['required' => ['mainEntity']],
		'Question' => ['required' => ['name', 'acceptedAnswer']],
		'Answer' => ['required' => ['text']],
		'Product' => ['required' => ['name', 'offers|review|aggregateRating'], 'recommended' => ['image', 'description', 'brand', 'sku']],
		'Offer' => ['required' => ['price|priceSpecification', 'priceCurrency|priceSpecification'], 'recommended' => ['availability', 'url', 'priceValidUntil']],
		'AggregateOffer' => ['required' => ['lowPrice', 'priceCurrency'], 'recommended' => ['highPrice', 'offerCount']],
		'LocalBusiness' => ['required' => ['name', 'address'], 'recommended' => ['telephone', 'url', 'geo', 'openingHoursSpecification', 'image', 'priceRange']],
		'Organization' => ['recommended' => ['name', 'url', 'logo', 'sameAs']],
		'Service' => ['recommended' => ['name', 'provider', 'areaServed']],
		'BreadcrumbList' => ['required' => ['itemListElement']],
		'ItemList' => ['required' => ['itemListElement']],
		'ListItem' => ['required' => ['position']],
		'Review' => ['required' => ['author'], 'recommended' => ['reviewRating', 'datePublished', 'reviewBody']],
		'AggregateRating' => ['required' => ['ratingValue', 'ratingCount|reviewCount']],
		'Rating' => ['required' => ['ratingValue']],
		'VideoObject' => ['required' => ['name', 'thumbnailUrl', 'uploadDate'], 'recommended' => ['description', 'contentUrl|embedUrl', 'duration']],
		'ImageObject' => ['required' => ['contentUrl'], 'recommended' => ['creator', 'creditText', 'copyrightNotice', 'license']],
		'Event' => ['required' => ['name', 'startDate', 'location'], 'recommended' => ['endDate', 'eventStatus', 'image', 'offers', 'description']],
		'Article' => ['recommended' => ['headline', 'image', 'datePublished', 'author']],
		'WebSite' => ['recommended' => ['name', 'url']],
		'WebPage' => ['recommended' => ['name', 'url']],
		'PostalAddress' => ['recommended' => ['streetAddress', 'addressLocality', 'addressCountry']],
		'GeoCoordinates' => ['required' => ['latitude', 'longitude']],
		'OpeningHoursSpecification' => ['required' => ['dayOfWeek', 'opens', 'closes']],
		'ContactPoint' => ['recommended' => ['telephone|email', 'contactType']],
	];

	/**
	 * Missing properties of a node: [[profile, "a|b", required(bool)], …]. Only the most specific profiles of the
	 * node apply (AggregateOffer, not also Offer; LocalBusiness, not also Organization); a property is reported once.
	 *
	 * @param list<string> $types
	 * @return list<array{0: string, 1: string, 2: bool}>
	 */
	public static function missing(array $node, array $types, Vocabulary $vocab): array
	{
		$applies = [];
		foreach (array_keys(self::PROFILES) as $profile) {
			foreach ($types as $t) {
				if ($t === $profile || ($vocab->available() && $vocab->isSubtype($t, $profile))) {
					$applies[] = $profile;
					break;
				}
			}
		}
		// drop a profile when a more specific applicable one is its subtype
		$applies = array_values(array_filter($applies, static function (string $p) use ($applies, $vocab): bool {
			foreach ($applies as $q) {
				if ($q !== $p && $vocab->available() && $vocab->isSubtype($q, $p)) {
					return false;
				}
			}
			return true;
		}));
		$out = [];
		$seen = [];
		foreach (['required' => true, 'recommended' => false] as $kind => $req) {
			foreach ($applies as $profile) {
				foreach (self::PROFILES[$profile][$kind] ?? [] as $alt) {
					if (isset($seen[$alt])) {
						continue;
					}
					$has = false;
					foreach (explode('|', $alt) as $p) {
						if (array_key_exists($p, $node) && $node[$p] !== null && $node[$p] !== '' && $node[$p] !== []) {
							$has = true;
							break;
						}
					}
					$seen[$alt] = true;
					if (!$has) {
						$out[] = [$profile, $alt, $req];
					}
				}
			}
		}
		return $out;
	}
}
