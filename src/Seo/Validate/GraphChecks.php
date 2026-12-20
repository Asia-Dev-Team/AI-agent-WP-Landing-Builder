<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Seo\Validate;

use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Seo\Issue;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Profiles;
use AsiaDevTeam\LandingBuilder\Seo\JsonLd\Vocabulary;
use AsiaDevTeam\LandingBuilder\Seo\Page\Urls;
use AsiaDevTeam\LandingBuilder\Seo\Page\Values;

/**
 * Checks of the final JSON-LD graph, each kind separately ("check" of the issue):
 * json — the graph encodes as JSON; jsonld — @context, @id, @type, language values, keywords, unresolved
 * references; vocabulary — types, properties, value types and enumeration members against the compact
 * Schema.org dictionary; integrity — references to @id of this site that nothing defines; ids — one @id with
 * different contents; profiles — required (warning) and recommended (info) properties of Google rich results;
 * validity — expired timed values and past end dates. Nothing is changed.
 */
final class GraphChecks
{
	private const KEYWORDS = ['@context', '@id', '@type', '@value', '@language', '@list', '@set', '@reverse', '@graph', '@direction', '@index', '@nest', '@base', '@vocab'];

	private const END_DATES = ['priceValidUntil', 'validThrough', 'endDate', 'expires', 'availabilityEnds'];

	private const LANG_RE = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/D';

	public function __construct(private readonly Vocabulary $vocab)
	{
	}

	/**
	 * @param array $graph GraphBuilder::build() result
	 * @return list<array>
	 */
	public function check(array $graph, ComputedState $state, \DateTimeImmutable $now): array
	{
		$issues = [];
		$data = $graph['data'];
		if ($data === null) {
			return [];
		}
		try {
			json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
		} catch (\JsonException $e) {
			return [Issue::make(Issues::ERROR, 'trl_seo_json_invalid', 'The JSON-LD graph is not valid JSON: ' . $e->getMessage() . '.', '/jsonld', 'json')];
		}

		$schemaOrg = self::isSchemaOrg($data['@context'] ?? null);
		if (!$schemaOrg) {
			$issues[] = Issue::make(Issues::WARNING, 'trl_seo_jsonld_context', '@context is not Schema.org ("https://schema.org"): the vocabulary and profile checks are skipped.', '/jsonld/context', 'jsonld');
		}

		// all node objects with their paths
		$objects = [];
		foreach ($graph['nodes'] as $item) {
			$this->collect($item['node'], (string) ($item['path'] ?? '/jsonld'), $objects, true);
		}
		$defined = [];
		$refs = [];
		foreach ($objects as [$obj, $path, $top]) {
			array_push($issues, ...$this->syntax($obj, $path, $top));
			$id = is_string($obj['@id'] ?? null) ? $obj['@id'] : null;
			$isRef = $id !== null && count($obj) === 1;
			if ($isRef) {
				$refs[] = [$id, $path];
				continue;
			}
			if ($id !== null) {
				$body = $obj;
				unset($body['@id']);
				if (isset($defined[$id]) && $defined[$id][0] !== self::fingerprint($body)) {
					$issues[] = Issue::make(Issues::WARNING, 'trl_seo_jsonld_id_conflict', "@id {$id} is defined more than once with different properties (also at {$defined[$id][1]}): search engines merge them unpredictably.", $path, 'ids');
				}
				$defined[$id] ??= [self::fingerprint($body), $path];
			}
			$types = self::types($obj);
			if ($schemaOrg && $this->vocab->available() && $types !== []) {
				array_push($issues, ...$this->vocabulary($obj, $types, $path));
			}
			if ($schemaOrg && $types !== []) {
				foreach (Profiles::missing($obj, $types, $this->vocab) as [$profile, $prop, $required]) {
					$issues[] = $required
						? Issue::make(Issues::WARNING, 'trl_seo_profile_required', "{$profile}: required property \"{$prop}\" is missing — the node is not eligible for the rich result.", $path, 'profiles')
						: Issue::make(Issues::INFO, 'trl_seo_profile_recommended', "{$profile}: recommended property \"{$prop}\" is missing.", $path, 'profiles');
				}
			}
			foreach (self::END_DATES as $k) {
				// a bare date is valid until its end
				$ts = Values::timestamp(is_string($obj[$k] ?? null) ? $obj[$k] : null, true);
				if ($ts !== null && $ts < $now->getTimestamp()) {
					$issues[] = Issue::make(Issues::WARNING, 'trl_seo_jsonld_expired', "{$k} ({$obj[$k]}) is in the past: the value is out of date.", $path . '/' . JsonPointer::escape($k), 'validity');
				}
			}
		}

		// references that nothing in the graph defines: a blank node, this page or the site root (entities) — an
		// integrity error; another page of this site — a warning (it is defined there, if at all)
		$page = Urls::withoutFragment((string) ($graph['page_url'] ?? ''));
		foreach ($refs as [$id, $path]) {
			if (isset($defined[$id])) {
				continue;
			}
			$blank = str_starts_with($id, '_:');
			if (!$blank && !Urls::sameSite($id)) {
				continue;
			}
			$doc = Urls::withoutFragment($id);
			$here = $blank || Urls::same($doc, Urls::origin() . '/') || ($page !== '' && Urls::same($doc, $page));
			$issues[] = $here
				? Issue::make(Issues::ERROR, 'trl_seo_jsonld_ref_missing', "The graph refers to @id {$id}, which no node of the graph defines.", $path, 'integrity')
				: Issue::make(Issues::WARNING, 'trl_seo_jsonld_ref_external', "The graph refers to @id {$id} of another page of the site: check that the page defines it.", $path, 'integrity');
		}

		// timed values of the jsonld section outside their window
		foreach ((array) ($state->doc['$computed']['validity'] ?? []) as $v) {
			if (is_array($v) && is_string($v['path'] ?? null) && str_starts_with($v['path'], '/jsonld/') && ($v['status'] ?? 'active') !== 'active') {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_jsonld_value_validity', 'A structured data value is ' . ($v['status'] === 'pending' ? 'not valid yet' : 'expired') . ' (rule: ' . ($v['applied'] ?? $v['rule'] ?? 'keep') . ').', $v['path'], 'validity');
			}
		}
		return $issues;
	}

	/** @param list<array{0: array, 1: string, 2: bool}> $out */
	private function collect(mixed $v, string $path, array &$out, bool $top = false): void
	{
		if (!is_array($v)) {
			return;
		}
		if (!array_is_list($v)) {
			$out[] = [$v, $path, $top];   // every object: unresolved "$…" keys and language values are looked for everywhere
		}
		foreach ($v as $k => $item) {
			if ($k !== '@context') {
				$this->collect($item, $path . '/' . JsonPointer::escape((string) $k), $out);
			}
		}
	}

	/** @return list<array> */
	private function syntax(array $obj, string $path, bool $top): array
	{
		$issues = [];
		if (array_key_exists('@id', $obj)) {
			$id = $obj['@id'];
			if (!is_string($id) || preg_match('#^(https?://[^\s/?\#]+[^\s]*|urn:[^\s]+|_:[^\s]+)$#iD', $id) !== 1) {
				$issues[] = Issue::make(Issues::ERROR, 'trl_seo_jsonld_id_invalid', '@id must be an absolute IRI (http(s)://…, urn:…) or a blank node (_:…); "#name" is made absolute against the page URL.', $path . '/@id', 'jsonld');
			}
		}
		if (array_key_exists('@type', $obj)) {
			$t = $obj['@type'];
			if (!(is_string($t) && $t !== '') && !(is_array($t) && $t !== [] && array_is_list($t) && count(array_filter($t, static fn ($x): bool => is_string($x) && $x !== '')) === count($t))) {
				$issues[] = Issue::make(Issues::ERROR, 'trl_seo_jsonld_type_invalid', '@type must be a non-empty string or a list of strings.', $path . '/@type', 'jsonld');
			}
		} elseif ($top && !(isset($obj['@id']) && count($obj) === 1)) {
			$issues[] = Issue::make(Issues::WARNING, 'trl_seo_jsonld_type_missing', 'A node of the graph has no @type.', $path, 'jsonld');
		}
		foreach ($obj as $k => $val) {
			$k = (string) $k;
			if (str_starts_with($k, '@') && !in_array($k, self::KEYWORDS, true)) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_jsonld_keyword', "Unknown JSON-LD keyword {$k}.", $path . '/' . JsonPointer::escape($k), 'jsonld');
			}
			if (str_starts_with($k, '$')) {
				$issues[] = Issue::make(Issues::ERROR, 'trl_seo_jsonld_unresolved', "Unresolved reference {$k} in the graph (only \$var, \$node, \$entity, \$value/\$validity are supported).", $path . '/' . JsonPointer::escape($k), 'jsonld');
			}
			foreach (is_array($val) ? (array_is_list($val) ? $val : [$val]) : [] as $lv) {
				if (is_array($lv) && array_key_exists('@value', $lv)) {
					$lang = $lv['@language'] ?? null;
					if ($lang !== null && (!is_string($lang) || preg_match(self::LANG_RE, $lang) !== 1)) {
						$issues[] = Issue::make(Issues::ERROR, 'trl_seo_jsonld_language', '@language must be a BCP 47 language tag (ru, en, ru-TH…).', $path . '/' . JsonPointer::escape($k), 'jsonld');
					}
					if (array_diff(array_keys($lv), ['@value', '@language', '@type', '@direction']) !== []) {
						$issues[] = Issue::make(Issues::ERROR, 'trl_seo_jsonld_language', 'A value object has only @value, @language, @type, @direction.', $path . '/' . JsonPointer::escape($k), 'jsonld');
					}
				}
			}
		}
		return $issues;
	}

	/**
	 * @param list<string> $types
	 * @return list<array>
	 */
	private function vocabulary(array $obj, array $types, string $path): array
	{
		$issues = [];
		$known = [];
		foreach ($types as $t) {
			$name = self::term($t);
			if (!$this->vocab->hasType($name)) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_vocab_type', "Type \"{$t}\" is not in Schema.org {$this->vocab->version()}.", $path . '/@type', 'vocabulary');
				continue;
			}
			$known[] = $name;
			if (($new = $this->vocab->supersededBy($name)) !== null) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_vocab_superseded', "Type \"{$name}\" is superseded by \"{$new}\".", $path . '/@type', 'vocabulary');
			}
			if ($this->vocab->isPending($name)) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_vocab_pending', "Type \"{$name}\" is from pending.schema.org (not core yet).", $path . '/@type', 'vocabulary');
			}
		}
		foreach ($obj as $prop => $value) {
			$prop = (string) $prop;
			if (str_starts_with($prop, '@') || str_starts_with($prop, '$')) {
				continue;
			}
			$at = $path . '/' . JsonPointer::escape($prop);
			if (!$this->vocab->hasProperty($prop)) {
				$issues[] = Issue::make(Issues::WARNING, 'trl_seo_vocab_property', "Property \"{$prop}\" is not in Schema.org {$this->vocab->version()}.", $at, 'vocabulary');
				continue;
			}
			if (($new = $this->vocab->supersededBy($prop)) !== null) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_vocab_superseded', "Property \"{$prop}\" is superseded by \"{$new}\".", $at, 'vocabulary');
			}
			if ($known !== [] && count($known) === count($types) && !$this->vocab->appliesTo($prop, $known)) {
				$issues[] = Issue::make(Issues::INFO, 'trl_seo_vocab_domain', "Property \"{$prop}\" is not expected on " . implode(', ', $known) . '.', $at, 'vocabulary');
			}
			$ranges = $this->vocab->ranges($prop);
			foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $i => $v) {
				$problem = $this->rangeProblem($v, $ranges);
				if ($problem !== null) {
					$issues[] = Issue::make(Issues::WARNING, 'trl_seo_vocab_range', "Value of \"{$prop}\": {$problem}", is_array($value) && array_is_list($value) ? $at . '/' . $i : $at, 'vocabulary');
				}
			}
		}
		return $issues;
	}

	/** @param list<string> $ranges */
	private function rangeProblem(mixed $v, array $ranges): ?string
	{
		if ($ranges === []) {
			return null;
		}
		if (is_array($v) && !array_is_list($v) && isset($v['@type'])) {
			foreach (self::types($v) as $t) {
				foreach ($ranges as $r) {
					if ($this->vocab->isSubtype(self::term($t), $r)) {
						return null;
					}
				}
			}
			return 'type ' . implode(', ', self::types($v)) . ' is not one of the expected ' . implode(', ', $ranges) . '.';
		}
		$data = array_values(array_filter($ranges, fn (string $r): bool => $this->vocab->isDataType($r)));
		if (count($data) === count($ranges)) {
			// only data types are expected: no node, and a value of the expected kind
			if (is_array($v) && !array_is_list($v) && !array_key_exists('@value', $v) && !isset($v['@id'])) {
				return 'a node is given where ' . implode(', ', $ranges) . ' is expected.';
			}
			$numeric = array_diff($data, ['Number', 'Integer', 'Float']) === [];
			$boolean = $data === ['Boolean'];
			$date = array_diff($data, ['Date', 'DateTime']) === [];
			if ($numeric && !is_int($v) && !is_float($v) && !(is_string($v) && is_numeric($v))) {
				return 'a number is expected.';
			}
			if ($boolean && !is_bool($v) && !in_array($v, ['true', 'false', 'https://schema.org/True', 'https://schema.org/False'], true)) {
				return 'true or false is expected.';
			}
			if ($date && (!is_string($v) || Values::isoDate($v) === null)) {
				return 'an ISO 8601 date is expected.';
			}
			return null;
		}
		if (!is_string($v)) {
			return null;
		}
		// a member of an enumeration ("InStock", "https://schema.org/InStock")
		$enumRanges = array_values(array_filter($ranges, fn (string $r): bool => $this->vocab->isSubtype($r, 'Enumeration')));
		if ($enumRanges === [] || count($enumRanges) !== count(array_filter($ranges, fn (string $r): bool => !$this->vocab->isDataType($r)))) {
			return null;
		}
		$hasText = array_intersect($ranges, ['Text', 'URL']) !== [];
		$member = self::term($v);
		foreach ($this->vocab->enumTypes($member) as $et) {
			foreach ($enumRanges as $r) {
				if ($this->vocab->isSubtype($et, $r)) {
					return null;
				}
			}
		}
		if ($hasText || (Urls::isAbsoluteHttp($v) && !str_contains($v, 'schema.org/'))) {
			return null;
		}
		return "\"{$v}\" is not a member of " . implode(', ', $enumRanges) . '.';
	}

	/** @return list<string> */
	public static function types(array $obj): array
	{
		$t = $obj['@type'] ?? null;
		return array_values(array_filter(is_array($t) ? $t : [$t], static fn ($x): bool => is_string($x) && $x !== ''));
	}

	/** "https://schema.org/Product", "schema:Product" → "Product". */
	public static function term(string $t): string
	{
		return (string) preg_replace('#^(https?://schema\.org/|schema:)#i', '', $t);
	}

	public static function isSchemaOrg(mixed $context): bool
	{
		if (is_string($context)) {
			return preg_match('#^https?://schema\.org/?$#i', trim($context)) === 1;
		}
		if (is_array($context)) {
			if (isset($context['@vocab']) && is_string($context['@vocab'])) {
				return preg_match('#^https?://schema\.org/?$#i', trim($context['@vocab'])) === 1;
			}
			foreach (array_is_list($context) ? $context : [] as $c) {
				if (self::isSchemaOrg($c)) {
					return true;
				}
			}
		}
		return false;
	}

	private static function fingerprint(array $body): string
	{
		$sort = static function (mixed $v) use (&$sort): mixed {
			if (!is_array($v)) {
				return $v;
			}
			if (!array_is_list($v)) {
				ksort($v);
			}
			return array_map($sort, $v);
		};
		return md5((string) json_encode($sort($body)));
	}
}
