<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Schema;

/**
 * One schema violation.
 *
 *   path     JSON Pointer of the instance value ("" — the whole document). For required and
 *            dependentRequired — the pointer of the missing property, for additionalProperties —
 *            of the extra one.
 *   keyword  the failing keyword (type, enum, required, …; "false" — a false schema) or a limit:
 *            "too_deep" — the value is nested deeper than Validator::MAX_DEPTH, not checked;
 *            "pattern_error" — PCRE could not apply a pattern or a format check to the value
 *            (backtrack or JIT limit, malformed UTF-8), or an object key is not UTF-8.
 *            SchemaRegistry and Defaults pass it on as the "reason" of the error item.
 *   message  human-readable, English
 *   allowed  allowed values: type (type names), enum, const ([value]), additionalProperties
 *            (declared property names), anyOf/oneOf whose alternatives all are of another
 *            type or discriminator (their allowed values); otherwise null
 */
final class ValidationError
{
	/** @param list<mixed>|null $allowed */
	public function __construct(
		public readonly string $path,
		public readonly string $keyword,
		public readonly string $message,
		public readonly ?array $allowed = null,
	) {
	}

	/** @return array{path:string, keyword:string, message:string, allowed:list<mixed>|null} */
	public function toArray(): array
	{
		return ['path' => $this->path, 'keyword' => $this->keyword, 'message' => $this->message, 'allowed' => $this->allowed];
	}
}
