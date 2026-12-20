<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Schema;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Errors\ErrorFormatter;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Errors\ValidationError as OpisError;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Helper;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Info\DataInfo;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Info\SchemaInfo;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Keyword;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\KeywordValidator;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Parsers\DefaultVocabulary;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Parsers\KeywordParser;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Parsers\SchemaParser;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Resolvers\FormatResolver;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Resolvers\SchemaResolver;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Schema;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\SchemaLoader;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Schemas\ObjectSchema;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Uri;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\ValidationContext;
use AsiaDevTeam\LandingBuilder\Vendor\Opis\JsonSchema\Validator as OpisValidator;

/**
 * JSON Schema draft 2020-12 validation by opis/json-schema, with the module's conventions on top:
 *
 * - Data is decoded JSON with associative arrays. An empty [] is read as an object; where a "type"
 *   error says it must be an array (and not an object), it is read as an array and the data is
 *   checked again — so [] passes both "object" and "array".
 * - Formats come from FormatRegistry (checked when used, so formats registered later count too).
 * - $ref to another schema: "urn:trl:schema:<name>[#pointer]" and any other absolute $id are loaded
 *   with $refResolver(uri without fragment).
 * - Opis extensions ($data, $filters, $map, slots, pragmas, globals, defaults) are off; all errors
 *   of a schema are reported (allErrors()); property names are strings for propertyNames (stringKeys()).
 * - Limits are errors in the data: a value nested deeper than MAX_DEPTH → "too_deep" (checked before
 *   opis, nothing else is reported then); an object key that is not UTF-8 → "pattern_error"; a
 *   pattern or a format check that PCRE cannot apply (backtrack/JIT limit, bad UTF-8) → "pattern_error".
 *
 * Errors are leaf errors of opis in ValidationError form. anyOf/oneOf that nothing matched: one
 * error for the keyword, then the errors of the closest alternative — the one with the fewest
 * errors among those where this value has the right type and its discriminators (const/enum here
 * or on a direct member) match; when every alternative is wrong that way, the anyOf/oneOf error
 * lists their allowed values. A broken schema throws (opis SchemaException).
 */
final class Validator
{
	/** Deepest instance location (JSON Pointer segments) that is checked. */
	public const MAX_DEPTH = 200;

	/** Keywords whose value is a schema, a map of schemas or a list of schemas (others are data). */
	private const SCHEMA = ['items', 'additionalProperties', 'not', 'if', 'then', 'else', 'contains', 'propertyNames', 'unevaluatedProperties', 'unevaluatedItems', 'contentSchema'];
	private const SCHEMA_MAP = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];
	private const SCHEMA_LIST = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

	private readonly FormatRegistry $formats;
	private readonly SchemaResolver $resolver;
	private readonly OpisValidator $opis;
	private readonly ErrorFormatter $formatter;

	/** @var array<string, true> root schemas given to opis, by id */
	private array $roots = [];

	/** @var array<string, true> pointers of the empty [] in the data being checked */
	private array $empties = [];

	/** @var array<string, string> "format\0value" → PCRE error of that format check */
	private array $pcreFailures = [];

	/**
	 * @param \Closure(string): (array<array-key, mixed>|bool|null)|null $refResolver schema by absolute $id
	 */
	public function __construct(?FormatRegistry $formats = null, ?\Closure $refResolver = null)
	{
		$this->formats = $formats ?? FormatRegistry::defaults();
		$check = $this->checkFormat(...);
		$formatResolver = new class ($check) extends FormatResolver {
			public function __construct(private readonly \Closure $check)
			{
				parent::__construct();
			}

			public function resolveAll(string $name): ?array
			{
				return ['string' => fn (string $value): bool => ($this->check)($name, $value)];
			}
		};
		$this->resolver = new class ($refResolver) extends SchemaResolver {
			public function __construct(private readonly ?\Closure $external)
			{
			}

			public function resolve(Uri $uri)
			{
				$found = parent::resolve($uri);
				if ($found === null && $this->external !== null) {
					$schema = ($this->external)(explode('#', (string) $uri, 2)[0]);
					$found = is_array($schema) || is_bool($schema) ? Validator::schemaObject($schema) : null;
				}
				return $found;
			}
		};
		$parser = new class (['format' => $formatResolver], [
			'allowFilters' => false,
			'allowMappers' => false,
			'allowTemplates' => false,
			'allowGlobals' => false,
			'allowDefaults' => false,
			'allowSlots' => false,
			'allowKeywordValidators' => false,
			'allowPragmas' => false,
			'allowDataKeyword' => false,
			'allowKeywordsAlongsideRef' => true,
			'allowRelativeJsonPointerInRef' => false,
			'allowExclusiveMinMaxAsBool' => false,
			'decodeContent' => [],
		], new DefaultVocabulary([self::stringKeys()])) extends SchemaParser {
			protected function parseSchemaKeywords(SchemaInfo $info, ?KeywordValidator $keywordValidator, array $parsers, object $shared, bool $hasRef = false): Schema
			{
				return Validator::allErrors(parent::parseSchemaKeywords($info, $keywordValidator, $parsers, $shared, $hasRef));
			}
		};
		$this->opis = new OpisValidator(new SchemaLoader($parser, $this->resolver), 1000, false);
		$this->formatter = new ErrorFormatter();
	}

	/**
	 * @return list<ValidationError> empty — valid
	 */
	public function validate(mixed $data, array $schema, int $maxErrors = 100): array
	{
		$maxErrors = max(1, $maxErrors);
		[$error, $limits] = $this->run($data, $schema, 'array');
		if ($limits !== []) {
			return array_slice($limits, 0, $maxErrors);
		}
		$out = [];
		if ($error !== null) {
			$this->collect($error, $out, $maxErrors);
		}
		return array_slice($out, 0, $maxErrors);
	}

	/**
	 * Empty [] → \stdClass where the schema needs an object (a "type" without "array" says so),
	 * so Json::encode() gives "{}" there; everything else is returned as is.
	 *
	 * @throws TrlException trl_validation_failed, reason too_deep or pattern_error
	 */
	public function normalize(mixed $data, array $schema): mixed
	{
		[, $limits, $asObject] = $this->run($data, $schema, 'object');
		if ($limits !== []) {
			throw TrlException::validation(array_map(static fn (ValidationError $e): array => Errors::item('trl_validation_failed', $e->message, $e->path, null, $e->keyword), $limits));
		}
		return $asObject === [] ? $data : self::emptyObjects($data, '', $asObject);
	}

	/**
	 * A schema as opis reads it: objects for schemas, [] in a schema place is {} ("anything").
	 *
	 * @internal
	 */
	public static function schemaObject(array|bool $schema): \stdClass|bool
	{
		if (is_bool($schema)) {
			return $schema;
		}
		$out = new \stdClass();
		foreach ($schema as $key => $value) {
			$isSchema = is_bool($value) || (is_array($value) && ($value === [] || !array_is_list($value)));
			$out->{$key} = match (true) {
				in_array($key, self::SCHEMA, true) && $isSchema => self::schemaObject($value),
				in_array($key, self::SCHEMA_MAP, true) && is_array($value) => (object) array_map(self::schemaObject(...), $value),
				in_array($key, self::SCHEMA_LIST, true) && is_array($value) && array_is_list($value) => array_map(static fn ($s) => is_array($s) || is_bool($s) ? self::schemaObject($s) : $s, $value),
				default => Helper::toJSON($value),
			};
		}
		return $out;
	}

	/**
	 * Check the data with opis. An empty [] is first read as an object ($flipTo "array") or as an
	 * array ($flipTo "object"); where opis reports a "type" error that wants $flipTo instead, it is
	 * read that way and the data is checked again.
	 *
	 * @return array{0: ?OpisError, 1: list<ValidationError>, 2: array<string, true>} opis error, limit errors, the flipped pointers
	 */
	private function run(mixed $data, array $schema, string $flipTo): array
	{
		$uri = $this->root($schema);
		$flipped = [];
		do {
			$this->empties = [];
			$limits = [];
			$json = $this->toJson($data, '', 0, $flipTo === 'array', $flipped, $limits);
			if ($limits !== []) {
				return [null, $limits, []];
			}
			$this->pcreFailures = [];
			$error = $this->opis->uriValidation($json, $uri);
			$more = [];
			if ($error !== null) {
				$this->flips($error, $flipTo, $more);
			}
			$more = array_diff_key($more, $flipped);
			$flipped += $more;
		} while ($more !== []);
		return [$error, [], $flipped];
	}

	/**
	 * Opis stops at the first failing group of a schema: errors of properties/required/… hide
	 * those of $ref, allOf, anyOf, oneOf, not, if/then/else. When all errors are wanted, both are
	 * reported (a failing type, enum, const or format still stops the rest).
	 *
	 * @internal
	 */
	public static function allErrors(Schema $schema): Schema
	{
		if (!$schema instanceof ObjectSchema) {
			return $schema;
		}
		return new class ($schema) extends ObjectSchema {
			public function __construct(ObjectSchema $schema)
			{
				parent::__construct($schema->info, null, $schema->types, $schema->before, $schema->after);
			}

			public function doValidate(ValidationContext $context): ?OpisError
			{
				if ($context->stopAtFirstError() || $this->after === null || $this->types === null) {
					return parent::doValidate($context);
				}
				if ($this->before !== null && ($error = $this->applyKeywords($this->before, $context))) {
					return $error;
				}
				$errors = [];
				$type = $context->currentDataType();
				foreach ($type === null ? [] : [$type, Helper::getJsonSuperType($type)] as $t) {
					if ($t !== null && isset($this->types[$t]) && ($error = $this->applyKeywords($this->types[$t], $context))) {
						$errors[] = $error;
					}
				}
				if ($error = $this->applyKeywords($this->after, $context)) {
					$errors[] = $error;
				}
				return match (count($errors)) {
					0 => null,
					1 => $errors[0],
					default => new OpisError('', $this, DataInfo::fromContext($context), 'Data must match schema', [], $errors),
				};
			}
		};
	}

	/**
	 * PHP turns the key "5" of an object into the integer 5, and opis would give propertyNames the
	 * integer (a pattern would not apply to it): before the object keywords of a schema with
	 * propertyNames, the property names are given to opis as strings.
	 */
	private static function stringKeys(): KeywordParser
	{
		return new class ('propertyNames') extends KeywordParser {
			public function type(): string
			{
				return self::TYPE_BEFORE;
			}

			public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): ?Keyword
			{
				return !$this->keywordExists($info->data()) ? null : new class () implements Keyword {
					public function validate(ValidationContext $context, Schema $schema): ?OpisError
					{
						$data = $context->currentData();
						if ($data instanceof \stdClass) {
							$context->sharedObject()->objectProperties = array_map('strval', array_keys(get_object_vars($data)));
						}
						return null;
					}
				};
			}
		};
	}

	/** The schema's id for opis ("urn:trl:check:<hash>" without $id), registered on first use. */
	private function root(array $schema): Uri
	{
		$id = isset($schema['$id']) && is_string($schema['$id']) ? explode('#', $schema['$id'], 2)[0] : 'urn:trl:check:' . md5(serialize($schema));
		if (!isset($this->roots[$id])) {
			$this->resolver->registerRaw(self::schemaObject($schema), $id);
			$this->roots[$id] = true;
		}
		$uri = Uri::parse($id . '#', true);
		if ($uri === null) {
			throw new \InvalidArgumentException("Bad schema \$id: {$id}");
		}
		return $uri;
	}

	/**
	 * Decoded JSON → opis data (\stdClass objects); an empty [] is an object if $emptyIsObject,
	 * unless its pointer is in $flipped. Limit errors go to $limits.
	 *
	 * @param array<string, true> $flipped
	 * @param list<ValidationError> $limits
	 */
	private function toJson(mixed $value, string $path, int $depth, bool $emptyIsObject, array $flipped, array &$limits): mixed
	{
		if ($depth > self::MAX_DEPTH) {
			$limits[] = new ValidationError($path, 'too_deep', 'Value is nested deeper than ' . self::MAX_DEPTH . ' levels; it is not checked.');
			return null;
		}
		$isObject = $value instanceof \stdClass;
		if ($isObject) {
			$value = get_object_vars($value);
		} elseif ($value === []) {
			$this->empties[$path] = true;
			$isObject = $emptyIsObject !== isset($flipped[$path]);
		} elseif (is_array($value)) {
			$isObject = !array_is_list($value);
		} else {
			return $value;
		}
		$out = [];
		foreach ($value as $key => $item) {
			$child = JsonPointer::append($path, (string) $key);
			if ($isObject && !mb_check_encoding((string) $key, 'UTF-8')) {
				$limits[] = new ValidationError($child, 'pattern_error', 'The property name is not valid UTF-8: regular expressions cannot be applied to it.');
				continue;
			}
			$out[$key] = $this->toJson($item, $child, $depth + 1, $emptyIsObject, $flipped, $limits);
			if ($limits !== [] && end($limits)->keyword === 'too_deep') {
				return null;
			}
		}
		return $isObject ? (object) $out : $out;
	}

	/**
	 * Pointers of empty [] that failed "type" which wants $to (and not the other of object/array).
	 *
	 * @param array<string, true> $out
	 */
	private function flips(OpisError $e, string $to, array &$out): void
	{
		if ($e->keyword() === 'type') {
			$path = self::pointer($e->data()->fullPath());
			$expected = (array) ($e->args()['expected'] ?? []);
			if (isset($this->empties[$path]) && in_array($to, $expected, true) && !in_array($to === 'array' ? 'object' : 'array', $expected, true)) {
				$out[$path] = true;
			}
		}
		foreach ($e->subErrors() as $sub) {
			$this->flips($sub, $to, $out);
		}
	}

	/** @param list<ValidationError> $out */
	private function collect(OpisError $e, array &$out, int $limit): void
	{
		if (count($out) >= $limit) {
			return;
		}
		$keyword = $e->keyword();
		$subs = $e->subErrors();
		if ($subs !== [] && !in_array($keyword, ['anyOf', 'oneOf', 'not', 'contains', 'propertyNames'], true)) {
			foreach ($subs as $sub) {
				$this->collect($sub, $out, $limit);
			}
			return;
		}
		$path = self::pointer($e->data()->fullPath());
		$args = $e->args();
		$message = $this->formatter->formatErrorMessage($e);
		$value = $e->data()->value();
		$schema = $e->schema()->info()->data();
		switch ($keyword) {
			case 'anyOf':
			case 'oneOf':
				$this->alternatives($keyword, $path, $message, $subs, $out, $limit);
				return;
			case 'required':
				foreach ((array) ($args['missing'] ?? []) as $name) {
					$out[] = new ValidationError(JsonPointer::append($path, (string) $name), 'required', "Missing required property \"{$name}\".");
				}
				return;
			case 'dependentRequired':
				$out[] = new ValidationError(JsonPointer::append($path, (string) $args['missing']), $keyword, "Property \"{$args['missing']}\" is required when \"{$args['property']}\" is present.");
				return;
			case 'additionalProperties':
				$known = is_object($schema) && isset($schema->properties) && is_object($schema->properties) ? array_map('strval', array_keys(get_object_vars($schema->properties))) : [];
				foreach ((array) ($args['properties'] ?? []) as $name) {
					$out[] = new ValidationError(JsonPointer::append($path, (string) $name), $keyword, "Property \"{$name}\" is not allowed.", $known !== [] ? $known : null);
				}
				return;
			case 'type':
				$out[] = new ValidationError($path, $keyword, $message, array_values((array) $args['expected']));
				return;
			case 'enum':
				$out[] = new ValidationError($path, $keyword, $message, self::plain($schema->enum));
				return;
			case 'const':
				$out[] = new ValidationError($path, $keyword, $message, [self::plain($schema->const)]);
				return;
			case 'pattern':
				// opis reads a PCRE failure as "does not match": tell them apart
				if (is_string($value) && @preg_match(Helper::patternToRegex((string) $args['pattern']), $value) === false) {
					$out[] = new ValidationError($path, 'pattern_error', "The pattern \"{$args['pattern']}\" could not be applied to the string: " . preg_last_error_msg() . '.');
					return;
				}
				break;
			case 'format':
				$failure = is_string($value) ? ($this->pcreFailures[$args['format'] . "\0" . $value] ?? null) : null;
				if ($failure !== null) {
					$out[] = new ValidationError($path, 'pattern_error', "The {$args['format']} check could not be applied to the string: {$failure}.");
					return;
				}
				break;
			case 'properties': // a member under a false schema
				$out[] = new ValidationError(JsonPointer::append($path, (string) $args['property']), 'false', $message);
				return;
			case 'propertyNames':
				$path = isset($args['property']) ? JsonPointer::append($path, (string) $args['property']) : $path;
				break;
			case '':
				$keyword = 'false'; // a false schema
				break;
		}
		$out[] = new ValidationError($path, $keyword, $message);
	}

	/**
	 * anyOf/oneOf that failed: see the class doc.
	 *
	 * @param list<OpisError> $branches
	 * @param list<ValidationError> $out
	 */
	private function alternatives(string $keyword, string $path, string $message, array $branches, array &$out, int $limit): void
	{
		$best = null;
		$wrong = [];
		foreach ($branches as $branch) {
			$errors = [];
			$this->collect($branch, $errors, $limit);
			foreach ($errors as $e) {
				$here = $e->path === $path;
				$member = $e->path !== $path && str_starts_with($e->path, $path . '/') && !str_contains(substr($e->path, strlen($path) + 1), '/');
				if (($here && in_array($e->keyword, ['type', 'false'], true)) || (($here || $member) && in_array($e->keyword, ['const', 'enum'], true))) {
					$wrong[] = $e;
					continue 2;
				}
			}
			if ($best === null || count($errors) < count($best)) {
				$best = $errors;
			}
		}
		if ($best !== null) {
			$out[] = new ValidationError($path, $keyword, $message);
			array_push($out, ...$best);
			return;
		}
		$paths = array_unique(array_map(static fn (ValidationError $e): string => $e->path, $wrong));
		$allowed = [];
		foreach ($wrong as $e) {
			foreach ($e->allowed ?? [] as $a) {
				if (!in_array($a, $allowed, true)) {
					$allowed[] = $a;
				}
			}
		}
		$out[] = new ValidationError(count($paths) === 1 ? $paths[0] : $path, $keyword, $message, $allowed !== [] ? $allowed : null);
	}

	/** A format check of the registry; a PCRE failure inside it is remembered and fails the check. */
	private function checkFormat(string $name, string $value): bool
	{
		if (preg_last_error() !== PREG_NO_ERROR) {
			preg_match('/^/', '');
		}
		$ok = $this->formats->check($name, $value);
		if (preg_last_error() !== PREG_NO_ERROR) {
			$this->pcreFailures[$name . "\0" . $value] = preg_last_error_msg();
			return false;
		}
		return $ok;
	}

	/** @param list<string|int> $tokens */
	private static function pointer(array $tokens): string
	{
		$out = '';
		foreach ($tokens as $token) {
			$out = JsonPointer::append($out, $token);
		}
		return $out;
	}

	/** Opis value (objects) → decoded JSON with associative arrays. */
	private static function plain(mixed $value): mixed
	{
		return json_decode((string) json_encode($value), true);
	}

	/** @param array<string, true> $asObject */
	private static function emptyObjects(mixed $value, string $path, array $asObject): mixed
	{
		if ($value === []) {
			return isset($asObject[$path]) ? new \stdClass() : $value;
		}
		$isStd = $value instanceof \stdClass;
		if (!$isStd && !is_array($value)) {
			return $value;
		}
		$out = [];
		foreach ($isStd ? get_object_vars($value) : $value as $key => $item) {
			$out[$key] = self::emptyObjects($item, JsonPointer::append($path, (string) $key), $asObject);
		}
		return $isStd ? (object) $out : $out;
	}
}
