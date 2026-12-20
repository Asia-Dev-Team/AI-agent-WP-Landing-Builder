<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Describe\Support;

/**
 * Проверка структуры OpenAPI 3.1 для тестов (готового валидатора нет: без composer, а официальная мета-схема
 * OAS 3.1 использует $dynamicRef, которого нет в Schema\Validator). Проверяет то, что ломает клиентов и инструменты:
 * - openapi "3.1.x", info.title, info.version; paths keys start with "/", no two paths equal up to the names
 *   of template parameters;
 * - operations: unique operationId, non-empty responses (each with a description or a $ref), response keys
 *   "default" | "1XX"–"5XX" | three-digit codes, requestBody with content;
 * - parameters: name, in ∈ query|header|path|cookie, a schema or content; path parameters required and
 *   exactly the template parameters of the path; (name, in) unique per operation;
 * - every "$ref" that points into the document ("#/…") resolves (JSON Pointer, RFC 6901);
 * - component names match ^[a-zA-Z0-9._-]+$; schemas are objects or booleans wherever a schema is expected;
 * - x-trl-unresolved-refs / x-trl-route-problems of the builder are reported as problems;
 * - the document is valid JSON (encodes without errors).
 *
 * The document may be the PHP array of Builder::build() (with \stdClass for empty objects) or decoded JSON.
 */
final class OpenApiCheck
{
	private const PARAM_IN = ['query', 'header', 'path', 'cookie'];

	private const HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

	private const SCHEMA_KEYWORDS = ['items', 'additionalProperties', 'propertyNames', 'contains', 'not', 'if', 'then', 'else', 'unevaluatedProperties', 'unevaluatedItems', 'contentSchema'];

	private const MAP_KEYWORDS = ['properties', 'patternProperties', '$defs', 'dependentSchemas'];

	private const LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

	/** @var list<string> */
	private array $problems = [];

	private mixed $root = null;

	/**
	 * @return list<string> problems; empty — the document passed
	 */
	public static function run(array $doc): array
	{
		$c = new self();
		return $c->check($doc);
	}

	/** @return list<string> */
	public function check(array $doc): array
	{
		$this->problems = [];
		try {
			$json = json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		} catch (\JsonException $e) {
			return ['The document cannot be encoded as JSON: ' . $e->getMessage()];
		}
		// work on the decoded JSON: exactly what a client receives
		$this->root = json_decode($json, false, 4096, JSON_THROW_ON_ERROR);
		$d = $this->root;

		if (!is_string($d->openapi ?? null) || preg_match('/^3\.1\.\d+$/D', $d->openapi) !== 1) {
			$this->problem('openapi must be "3.1.x"');
		}
		if (!isset($d->info) || !is_object($d->info) || !is_string($d->info->title ?? null) || !is_string($d->info->version ?? null)) {
			$this->problem('info.title and info.version are required strings');
		}
		if (isset($d->servers) && !is_array($d->servers)) {
			$this->problem('servers must be an array');
		}
		foreach ((array) ($d->servers ?? []) as $i => $s) {
			if (!is_object($s) || !is_string($s->url ?? null)) {
				$this->problem("servers[{$i}].url is required");
			}
		}
		if (!isset($d->paths) || !is_object($d->paths)) {
			$this->problem('paths must be an object');
		} else {
			$this->paths($d->paths);
		}
		if (isset($d->components)) {
			$this->components($d->components);
		}
		if (isset($d->tags)) {
			$declared = [];
			foreach ((array) $d->tags as $i => $t) {
				if (!is_object($t) || !is_string($t->name ?? null)) {
					$this->problem("tags[{$i}].name is required");
					continue;
				}
				if (isset($declared[$t->name])) {
					$this->problem("tag \"{$t->name}\" is declared twice");
				}
				$declared[$t->name] = true;
			}
		}
		foreach ((array) ($d->{'x-trl-unresolved-refs'} ?? []) as $ref) {
			$this->problem('unresolved schema reference ' . (is_string($ref) ? $ref : json_encode($ref)));
		}
		foreach ((array) ($d->{'x-trl-route-problems'} ?? []) as $p) {
			$this->problem('route registry: ' . (is_string($p) ? $p : json_encode($p)));
		}
		$this->refs($d, '#');
		return $this->problems;
	}

	private function problem(string $text): void
	{
		$this->problems[] = $text;
	}

	private function paths(object $paths): void
	{
		$opIds = [];
		$shapes = [];
		foreach (get_object_vars($paths) as $path => $item) {
			$path = (string) $path;
			if (!str_starts_with($path, '/')) {
				$this->problem("path \"{$path}\" must start with \"/\"");
			}
			$shape = (string) preg_replace('/\{[^}]*\}/', '{}', $path);
			if (isset($shapes[$shape])) {
				$this->problem("paths \"{$shapes[$shape]}\" and \"{$path}\" are identical up to parameter names");
			}
			$shapes[$shape] = $path;
			if (!is_object($item)) {
				$this->problem("path item {$path} must be an object");
				continue;
			}
			preg_match_all('/\{([^}]+)\}/', $path, $m);
			$templateParams = $m[1];
			$pathLevel = isset($item->parameters) ? $this->parameterList($item->parameters, "{$path} parameters") : [];
			foreach (get_object_vars($item) as $key => $op) {
				if (in_array($key, ['parameters', 'summary', 'description', 'servers', '$ref'], true) || str_starts_with((string) $key, 'x-')) {
					continue;
				}
				if (!in_array($key, self::HTTP_METHODS, true)) {
					$this->problem("{$path}: unknown field \"{$key}\"");
					continue;
				}
				$where = strtoupper((string) $key) . ' ' . $path;
				if (!is_object($op)) {
					$this->problem("{$where}: operation must be an object");
					continue;
				}
				if (isset($op->operationId)) {
					if (!is_string($op->operationId) || $op->operationId === '') {
						$this->problem("{$where}: operationId must be a non-empty string");
					} elseif (isset($opIds[$op->operationId])) {
						$this->problem("{$where}: operationId \"{$op->operationId}\" is also used by {$opIds[$op->operationId]}");
					} else {
						$opIds[$op->operationId] = $where;
					}
				}
				$params = isset($op->parameters) ? $this->parameterList($op->parameters, "{$where} parameters") : [];
				$all = $params + $pathLevel;
				$pathNames = [];
				foreach ($all as $k => $p) {
					[$in, $name] = explode(':', $k, 2);
					if ($in === 'path') {
						$pathNames[] = $name;
					}
				}
				foreach ($templateParams as $tp) {
					if (!in_array($tp, $pathNames, true)) {
						$this->problem("{$where}: path parameter {{$tp}} is not described");
					}
				}
				foreach ($pathNames as $pn) {
					if (!in_array($pn, $templateParams, true)) {
						$this->problem("{$where}: path parameter \"{$pn}\" is not in the path template");
					}
				}
				if (isset($op->requestBody)) {
					$this->requestBody($op->requestBody, $where);
				}
				if (!isset($op->responses) || !is_object($op->responses) || get_object_vars($op->responses) === []) {
					$this->problem("{$where}: responses must be a non-empty object");
				} else {
					foreach (get_object_vars($op->responses) as $code => $resp) {
						$code = (string) $code;
						if ($code !== 'default' && preg_match('/^([1-5]XX|[1-5][0-9]{2})$/D', $code) !== 1) {
							$this->problem("{$where}: bad response key \"{$code}\"");
						}
						$this->response($resp, "{$where} response {$code}");
					}
				}
				if (isset($op->tags) && !is_array($op->tags)) {
					$this->problem("{$where}: tags must be an array");
				}
			}
		}
	}

	/**
	 * @return array<string, object> "in:name" => parameter (resolved)
	 */
	private function parameterList(mixed $list, string $where): array
	{
		if (!is_array($list)) {
			$this->problem("{$where} must be an array");
			return [];
		}
		$out = [];
		foreach ($list as $i => $p) {
			$p = $this->deref($p);
			if (!is_object($p)) {
				$this->problem("{$where}[{$i}]: not a parameter object");
				continue;
			}
			$name = $p->name ?? null;
			$in = $p->in ?? null;
			if (!is_string($name) || $name === '' || !is_string($in) || !in_array($in, self::PARAM_IN, true)) {
				$this->problem("{$where}[{$i}]: name and in (query|header|path|cookie) are required");
				continue;
			}
			if ($in === 'path' && ($p->required ?? false) !== true) {
				$this->problem("{$where}: path parameter \"{$name}\" must be required");
			}
			if (!isset($p->schema) && !isset($p->content)) {
				$this->problem("{$where}: parameter \"{$name}\" needs a schema or content");
			}
			if (isset($p->schema)) {
				$this->schema($p->schema, "{$where}: parameter \"{$name}\" schema");
			}
			$key = $in . ':' . ($in === 'header' ? strtolower($name) : $name);
			if (isset($out[$key])) {
				$this->problem("{$where}: parameter {$in} \"{$name}\" is listed twice");
			}
			$out[$key] = $p;
		}
		return $out;
	}

	private function requestBody(mixed $body, string $where): void
	{
		$body = $this->deref($body);
		if (!is_object($body) || !isset($body->content) || !is_object($body->content) || get_object_vars($body->content) === []) {
			$this->problem("{$where}: requestBody needs a non-empty content");
			return;
		}
		$this->content($body->content, "{$where} requestBody");
	}

	private function response(mixed $resp, string $where): void
	{
		$resp = $this->deref($resp);
		if (!is_object($resp) || !is_string($resp->description ?? null)) {
			$this->problem("{$where}: description is required");
			return;
		}
		if (isset($resp->content)) {
			$this->content($resp->content, $where);
		}
		if (isset($resp->headers)) {
			foreach ((array) $resp->headers as $name => $h) {
				$h = $this->deref($h);
				if (!is_object($h) || (!isset($h->schema) && !isset($h->content))) {
					$this->problem("{$where}: header {$name} needs a schema");
				}
			}
		}
	}

	private function content(mixed $content, string $where): void
	{
		if (!is_object($content)) {
			$this->problem("{$where}: content must be an object");
			return;
		}
		foreach (get_object_vars($content) as $type => $media) {
			if (!is_object($media)) {
				$this->problem("{$where}: media type {$type} must be an object");
				continue;
			}
			if (isset($media->schema)) {
				$this->schema($media->schema, "{$where} {$type} schema");
			}
		}
	}

	private function components(mixed $c): void
	{
		if (!is_object($c)) {
			$this->problem('components must be an object');
			return;
		}
		foreach (get_object_vars($c) as $kind => $map) {
			if (str_starts_with((string) $kind, 'x-')) {
				continue;
			}
			if (!is_object($map)) {
				$this->problem("components.{$kind} must be an object");
				continue;
			}
			foreach (get_object_vars($map) as $name => $value) {
				if (preg_match('/^[a-zA-Z0-9._-]+$/D', (string) $name) !== 1) {
					$this->problem("components.{$kind}: bad name \"{$name}\"");
				}
				if ($kind === 'schemas') {
					$this->schema($value, "components.schemas.{$name}");
				}
			}
		}
	}

	/** A schema must be an object or a boolean, and so must every subschema at a schema keyword. */
	private function schema(mixed $s, string $where, int $depth = 0): void
	{
		if (is_bool($s)) {
			return;
		}
		if (!is_object($s)) {
			$this->problem("{$where}: a schema must be an object or a boolean, got " . gettype($s));
			return;
		}
		if ($depth > 200) {
			$this->problem("{$where}: schema nested too deep");
			return;
		}
		foreach (get_object_vars($s) as $k => $v) {
			if (in_array($k, self::SCHEMA_KEYWORDS, true)) {
				$this->schema($v, "{$where}/{$k}", $depth + 1);
			} elseif (in_array($k, self::MAP_KEYWORDS, true)) {
				if (!is_object($v)) {
					$this->problem("{$where}/{$k}: must be an object of schemas");
					continue;
				}
				foreach (get_object_vars($v) as $pk => $pv) {
					$this->schema($pv, "{$where}/{$k}/{$pk}", $depth + 1);
				}
			} elseif (in_array($k, self::LIST_KEYWORDS, true)) {
				if (!is_array($v) || $v === []) {
					$this->problem("{$where}/{$k}: must be a non-empty array of schemas");
					continue;
				}
				foreach ($v as $i => $sub) {
					$this->schema($sub, "{$where}/{$k}/{$i}", $depth + 1);
				}
			} elseif ($k === 'required' && (!is_array($v) || array_filter($v, 'is_string') !== $v)) {
				$this->problem("{$where}/required: must be an array of strings");
			} elseif ($k === 'enum' && !is_array($v)) {
				$this->problem("{$where}/enum: must be an array");
			} elseif ($k === 'type') {
				$types = is_array($v) ? $v : [$v];
				foreach ($types as $t) {
					if (!in_array($t, ['null', 'boolean', 'object', 'array', 'number', 'string', 'integer'], true)) {
						$this->problem("{$where}/type: unknown type " . json_encode($t));
					}
				}
			}
		}
	}

	/** Every "$ref" into this document resolves. */
	private function refs(mixed $node, string $at): void
	{
		if (is_object($node)) {
			foreach (get_object_vars($node) as $k => $v) {
				if ($k === '$ref' && is_string($v)) {
					if (str_starts_with($v, '#') && $this->resolve($v) === null) {
						$this->problem("{$at}: \$ref {$v} does not resolve");
					}
					continue;
				}
				$this->refs($v, $at . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $k));
			}
		} elseif (is_array($node)) {
			foreach ($node as $i => $v) {
				$this->refs($v, $at . '/' . $i);
			}
		}
	}

	/** Target of a document-local reference "#/a/b", or null. */
	private function resolve(string $ref): mixed
	{
		$pointer = rawurldecode(substr($ref, 1));
		if ($pointer === '') {
			return $this->root;
		}
		if (!str_starts_with($pointer, '/')) {
			return null;
		}
		$node = $this->root;
		foreach (explode('/', substr($pointer, 1)) as $seg) {
			$seg = str_replace(['~1', '~0'], ['/', '~'], $seg);
			if (is_object($node) && property_exists($node, $seg)) {
				$node = $node->{$seg};
			} elseif (is_array($node) && ctype_digit($seg) && array_key_exists((int) $seg, $node)) {
				$node = $node[(int) $seg];
			} else {
				return null;
			}
		}
		return $node ?? false;
	}

	private function deref(mixed $node): mixed
	{
		for ($i = 0; $i < 10 && is_object($node) && isset($node->{'$ref'}) && is_string($node->{'$ref'}); $i++) {
			$target = str_starts_with($node->{'$ref'}, '#') ? $this->resolve($node->{'$ref'}) : null;
			if ($target === null) {
				return $node; // reported by refs()
			}
			$node = $target;
		}
		return $node;
	}
}
