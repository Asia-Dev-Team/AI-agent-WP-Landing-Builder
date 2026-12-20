<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Describe\OpenApi;

use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;

/**
 * JSON Schemas of the registry → OpenAPI 3.1 components.schemas (actual OpenAPI and JSON Schema).
 *
 * The registry identifies schemas by "$id": "urn:trl:schema:<name>" and references them with
 * {"$ref": "urn:trl:schema:<name>[#<pointer>]"}; local references ("#/$defs/x") are relative to the
 * schema they are in. Inside an OpenAPI document a schema is at "#/components/schemas/<name>", and most
 * tools resolve only document-local references, so every schema is rewritten:
 * - "$id" and "$schema" are removed at every level (the document sets jsonSchemaDialect; a kept "$id" would
 *   make "#/components/…" references inside the schema resolve against the URN);
 * - "urn:trl:schema:<name>#<pointer>" → "#/components/schemas/<name><pointer>";
 * - a local "#<pointer>" → "#/components/schemas/<this schema><pointer>";
 * - a reference to a schema that is not registered, or by an anchor (not a JSON Pointer), is dropped (the subschema accepts anything) and kept in
 *   "x-trl-unresolved-ref"; missing() lists them — the OpenAPI check reports them as errors;
 * - empty PHP arrays where JSON Schema expects a schema or a map of schemas become {} (an encoded [] is
 *   not a schema).
 * The registry itself is not changed: GET /schema/{name} keeps serving the URN form.
 */
final class SchemaExport
{
	public const COMPONENTS = '#/components/schemas/';

	/** Keywords whose value is one schema. */
	private const SCHEMA_KEYWORDS = ['items', 'additionalProperties', 'propertyNames', 'contains', 'not', 'if', 'then', 'else', 'unevaluatedProperties', 'unevaluatedItems', 'contentSchema'];

	/** Keywords whose value is a map name → schema. */
	private const MAP_KEYWORDS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

	/** Keywords whose value is a list of schemas. */
	private const LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

	/** @var list<string> "<schema>: <reference>" of references to schemas that are not registered */
	private array $missing = [];

	/** @param \Closure(string): bool $has is a schema with this name registered */
	public function __construct(private readonly \Closure $has)
	{
	}

	public static function forRegistry(SchemaRegistry $registry): self
	{
		return new self(static fn (string $name): bool => $registry->has($name));
	}

	/** Reference to a component schema: "#/components/schemas/<name>" + a JSON Pointer fragment. */
	public static function ref(string $name, string $pointer = ''): string
	{
		return self::COMPONENTS . $name . $pointer;
	}

	/**
	 * One registry schema (as SchemaRegistry::get() returns it) in the OpenAPI form.
	 *
	 * @param array<array-key, mixed>|bool $schema
	 */
	public function export(string $name, array|bool $schema): array|bool|\stdClass
	{
		if (is_array($schema)) {
			unset($schema['$id'], $schema['$schema']);
		}
		return $this->walk($schema, $name);
	}

	/** @return list<string> references to schemas that are not registered, "<schema>: <reference>" */
	public function missing(): array
	{
		return array_values(array_unique($this->missing));
	}

	private function walk(mixed $s, string $name): mixed
	{
		if (!is_array($s)) {
			return $s; // a boolean schema; anything else is not a schema — the OpenAPI check reports it
		}
		if ($s === []) {
			return new \stdClass();
		}
		if (array_is_list($s)) {
			return $s;
		}
		$out = [];
		foreach ($s as $k => $v) {
			$key = (string) $k;
			if ($key === '$id' || $key === '$schema') {
				continue; // a nested $id would change the base of the references below it
			}
			if ($key === '$ref' && is_string($v)) {
				$ref = $this->rewrite($v, $name);
				if ($ref === null) {
					$out['x-trl-unresolved-ref'] = $v;
				} else {
					$out['$ref'] = $ref;
				}
				continue;
			}
			if (in_array($key, self::SCHEMA_KEYWORDS, true)) {
				$out[$k] = $this->walk($v, $name);
			} elseif (in_array($key, self::MAP_KEYWORDS, true) && is_array($v)) {
				$map = [];
				foreach ($v as $mk => $mv) {
					$map[$mk] = $this->walk($mv, $name);
				}
				// a map must stay a JSON object even when it is empty or its keys look like a list
				$out[$k] = $map === [] || array_is_list($map) ? (object) $map : $map;
			} elseif (in_array($key, self::LIST_KEYWORDS, true) && is_array($v) && array_is_list($v)) {
				$out[$k] = array_map(fn (mixed $x): mixed => $this->walk($x, $name), $v);
			} else {
				$out[$k] = $v; // annotations and data: default, const, enum, examples, description…
			}
		}
		return $out === [] ? new \stdClass() : $out;
	}

	/** The OpenAPI form of a reference; null — a registry schema that does not exist. */
	private function rewrite(string $ref, string $name): ?string
	{
		if (str_starts_with($ref, SchemaRegistry::ID_PREFIX)) {
			[$target, $fragment] = array_pad(explode('#', substr($ref, strlen(SchemaRegistry::ID_PREFIX)), 2), 2, '');
			if (!($this->has)($target) || ($fragment !== '' && !str_starts_with($fragment, '/'))) {
				$this->missing[] = $name . ': ' . $ref;
				return null;
			}
			return self::ref($target, $fragment);
		}
		if (str_starts_with($ref, '#')) {
			if ($ref !== '#' && !str_starts_with($ref, '#/')) {
				$this->missing[] = $name . ': ' . $ref; // an anchor ("#name") has no document-local form
				return null;
			}
			return self::ref($name, substr($ref, 1));
		}
		return $ref;
	}
}
