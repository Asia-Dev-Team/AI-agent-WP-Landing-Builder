<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Validate;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Seo\Issue;
use AsiaDevTeam\LandingBuilder\Seo\Page\TreeReader;
use AsiaDevTeam\LandingBuilder\Seo\Page\Values;

/**
 * Structured data vs what the page shows (mismatches of linked structured and visible data, conflicts): prices of offers (price, lowPrice, highPrice), questions and answers of FAQPage, review texts
 * that are typed into the graph instead of being linked to the page ({"$var"} / {"$node"}) and are not on the
 * visible page. Values linked with {"$node"} come from the page and always match. Also the source of
 * Hooks::EXPIRY_CONFLICTS for GET /expiry/report.
 */
final class VisibleChecks
{
	private const NUMBERS = ['price', 'lowPrice', 'highPrice'];

	private const TEXTS = ['Question' => ['name'], 'Answer' => ['text'], 'Review' => ['reviewBody']];

	/**
	 * @param array $graph GraphBuilder::build() result
	 * @return list<array> issues with "check" = visible and extra fields json_value, visible
	 */
	public function check(array $graph, ComputedState $state): array
	{
		if ($graph['data'] === null) {
			return [];
		}
		$tree = TreeReader::of($state);
		$text = $tree->visibleText();
		$rawText = $tree->rootText();
		$numbers = null;
		$issues = [];
		$walk = function (mixed $v, string $path) use (&$walk, &$issues, &$numbers, $graph, $text, $rawText): void {
			if (!is_array($v)) {
				return;
			}
			if (!array_is_list($v)) {
				$types = array_map([GraphChecks::class, 'term'], GraphChecks::types($v));
				$offerLike = array_intersect($types, ['Offer', 'AggregateOffer', 'PriceSpecification', 'UnitPriceSpecification']) !== [];
				foreach ($v as $k => $val) {
					$at = $path . '/' . JsonPointer::escape((string) $k);
					if (isset($graph['linked'][$at])) {
						continue;
					}
					if ($offerLike && in_array($k, self::NUMBERS, true) && ($n = Values::toNumber($val)) !== null) {
						$numbers ??= Values::numbers($text);
						$shown = false;
						foreach ($numbers as $x) {
							if (Values::sameNumber($x, $n)) {
								$shown = true;
								break;
							}
						}
						if (!$shown) {
							$issues[] = Issue::make(Issues::WARNING, 'trl_seo_visible_mismatch', "{$k} {$n} of the structured data is not shown on the page: link it to the page value ({\"\$var\": …} or {\"\$node\": …}) or show it.", $at, 'visible') + ['json_value' => $val, 'visible' => null];
						}
						continue;
					}
					if ($offerLike && $k === 'priceCurrency' && is_string($val) && !isset($graph['linked'][$at])) {
						$shownCurrency = Values::currency($rawText);
						if ($shownCurrency !== null && strtoupper($val) !== $shownCurrency && !str_contains($rawText, strtoupper($val))) {
							$issues[] = Issue::make(Issues::WARNING, 'trl_seo_visible_mismatch', "priceCurrency {$val} of the structured data differs from the currency on the page ({$shownCurrency}).", $at, 'visible') + ['json_value' => $val, 'visible' => $shownCurrency];
						}
						continue;
					}
					$str = is_string($val) ? $val : (is_array($val) && is_string($val['@value'] ?? null) ? $val['@value'] : null);
					foreach ($types as $t) {
						if (in_array($k, self::TEXTS[$t] ?? [], true) && $str !== null && trim($str) !== '' && !str_contains($text, TreeReader::normalize(TreeReader::stripHtml($str)))) {
							$issues[] = Issue::make(Issues::WARNING, 'trl_seo_visible_mismatch', "{$t}.{$k} of the structured data is not shown on the page as written: link it to the page ({\"\$node\": …}) or show the same text.", $at, 'visible') + ['json_value' => mb_substr($str, 0, 300), 'visible' => null];
						}
					}
				}
			}
			foreach ($v as $k => $val) {
				if (is_array($val)) {
					$walk($val, $path . '/' . JsonPointer::escape((string) $k));
				}
			}
		};
		foreach ($graph['nodes'] as $item) {
			$walk($item['node'], (string) ($item['path'] ?? '/jsonld'));
		}
		return $issues;
	}
}
