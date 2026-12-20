<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Schema;

use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Json;
use AsiaDevTeam\LandingBuilder\Core\JsonPointer;
use AsiaDevTeam\LandingBuilder\Core\TrlException;

/**
 * All JSON Schemas of the module, by name. Each gets $id "urn:trl:schema:<name>", so schemas can
 * reference each other with {"$ref": "urn:trl:schema:<name>"}. Served by GET /schema and
 * GET /schema/{name}; used by the OpenAPI generator.
 */
final class SchemaRegistry
{
	public const ID_PREFIX = 'urn:trl:schema:';

	/** @var array<string, array|\Closure(): array> as registered */
	private array $schemas = [];

	/** @var array<string, array> built from a closure */
	private array $built = [];

	private ?FormatRegistry $formats = null;

	private ?Validator $validator = null;

	/**
	 * Register a schema under a name. The same name again: the same schema (JSON-equal array, or
	 * the very same closure) is a no-op; anything else is \LogicException — two modules must not
	 * claim one name, and a lazy schema cannot be compared without building it.
	 *
	 * @param array|\Closure(): array $schema closure — built lazily (e.g. the document schema, assembled from all sections)
	 * @throws \InvalidArgumentException bad name
	 * @throws \LogicException the name is taken by another schema
	 */
	public function add(string $name, array|\Closure $schema): void
	{
		if (preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1) {
			throw new \InvalidArgumentException("Bad schema name: {$name}");
		}
		if (array_key_exists($name, $this->schemas)) {
			$old = $this->schemas[$name];
			$same = $old instanceof \Closure || $schema instanceof \Closure ? $old === $schema : Json::equals($old, $schema);
			if (!$same) {
				throw new \LogicException("Schema \"{$name}\" is already registered with a different schema");
			}
			return;
		}
		$this->schemas[$name] = $schema;
	}

	public function has(string $name): bool
	{
		return isset($this->schemas[$name]);
	}

	public function get(string $name): array
	{
		if (!isset($this->schemas[$name])) {
			throw TrlException::notFound('Schema', $name);
		}
		$s = $this->schemas[$name];
		if ($s instanceof \Closure) {
			$s = $this->built[$name] ??= $s();
		}
		return ['$id' => self::ID_PREFIX . $name] + $s;
	}

	/** @return list<string> */
	public function names(): array
	{
		$n = array_keys($this->schemas);
		sort($n);
		return $n;
	}

	public function formats(): FormatRegistry
	{
		return $this->formats ??= FormatRegistry::defaults();
	}

	/**
	 * Raw check of a value against a schema.
	 *
	 * @return list<array{path:string, keyword:string, message:string, allowed:?array}>
	 */
	public function check(mixed $value, array $schema, int $maxErrors = 100): array
	{
		return array_map(
			static fn (ValidationError $e): array => ['path' => $e->path, 'keyword' => $e->keyword, 'message' => $e->message, 'allowed' => $e->allowed],
			$this->validator()->validate($value, $schema, $maxErrors),
		);
	}

	/**
	 * Validate against a registered schema and return error items (Errors::item) with paths
	 * prefixed by $basePath. Empty list — valid.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function validate(string $name, mixed $value, string $basePath = '', ?string $entityId = null): array
	{
		$items = [];
		foreach ($this->check($value, $this->get($name)) as $e) {
			$items[] = Errors::item('trl_validation_failed', $e['message'], $basePath . $e['path'], $entityId, $e['keyword'], $e['allowed']);
		}
		return $items;
	}

	/** Validate and throw trl_validation_failed with all problems. */
	public function assert(string $name, mixed $value, string $basePath = '', ?string $entityId = null): void
	{
		$errors = $this->validate($name, $value, $basePath, $entityId);
		if ($errors !== []) {
			throw TrlException::validation($errors);
		}
	}

	/** Empty PHP arrays → JSON objects where the schema says "object" (for faithful JSON output). */
	public function normalize(string $name, mixed $value): mixed
	{
		return $this->validator()->normalize($value, $this->get($name));
	}

	/** One validator per registry: opis keeps the schemas it has parsed. */
	private function validator(): Validator
	{
		return $this->validator ??= new Validator($this->formats(), $this->resolver());
	}

	/**
	 * Schema (or subschema) by URI, for $ref between schemas: "urn:trl:schema:<name>" and
	 * "urn:trl:schema:<name>#<JSON Pointer>" — the fragment is percent-decoded and read as
	 * RFC 6901 (~0, ~1; "#/" is the member named ""), like Core\JsonPointer; a boolean subschema
	 * comes back as is. Null: not a registered schema, not a pointer, nothing there, not a schema.
	 *
	 * @return \Closure(string): (array|bool|null)
	 */
	public function resolver(): \Closure
	{
		return function (string $ref): array|bool|null {
			if (!str_starts_with($ref, self::ID_PREFIX)) {
				return null;
			}
			[$name, $frag] = array_pad(explode('#', substr($ref, strlen(self::ID_PREFIX)), 2), 2, '');
			if (!$this->has($name)) {
				return null;
			}
			$schema = $this->get($name);
			$frag = rawurldecode($frag);
			if ($frag === '') {
				return $schema;
			}
			try {
				$node = JsonPointer::get($schema, $frag);
			} catch (TrlException) {
				return null;
			}
			return is_array($node) || is_bool($node) ? $node : null;
		};
	}
}
