<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * The landing document (format_version 1): a JSON object made of sections, each owned by one
 * module (meta, route, settings, tokens, variables, tree, styles, seo, jsonld, actions,
 * integrations, events, links, indexing, expiry, uses). Modules declare their sections here;
 * the assembled JSON Schema of the document is served by GET /schema/landing-document.
 *
 * Format upgrades: when TRL_FORMAT_VERSION grows, a module registers an upgrader for its
 * section; documents of an older format are upgraded in memory on read and saved in the
 * current format on the next write.
 */
final class Document
{
	public const SCHEMA_NAME = 'landing-document';

	/** @var array<string, array{schema:array, default:mixed, module:string, description:string}> */
	private array $sections = [];

	/** @var array<int, list<callable(array): array>> from-version => upgraders */
	private array $upgraders = [];

	public function section(string $name, array $schema, mixed $default, string $module, string $description): void
	{
		if ($name === 'format_version' || !preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
			throw new \LogicException("Bad document section name: {$name}");
		}
		if (isset($this->sections[$name])) {
			throw new \LogicException("Document section already declared: {$name} (by {$this->sections[$name]['module']})");
		}
		$this->sections[$name] = ['schema' => $schema, 'default' => $default, 'module' => $module, 'description' => $description];
	}

	/** @return array<string, array{schema:array, default:mixed, module:string, description:string}> */
	public function sections(): array
	{
		return $this->sections;
	}

	public function hasSection(string $name): bool
	{
		return isset($this->sections[$name]);
	}

	/** A new document with every section at its default value. */
	public function skeleton(): array
	{
		$doc = ['format_version' => TRL_FORMAT_VERSION];
		foreach ($this->sections as $name => $s) {
			$doc[$name] = $s['default'];
		}
		return $doc;
	}

	/** JSON Schema of the whole document. Unknown top-level sections are rejected. */
	public function schema(): array
	{
		$props = ['format_version' => ['type' => 'integer', 'const' => TRL_FORMAT_VERSION, 'description' => 'Document format version.']];
		foreach ($this->sections as $name => $s) {
			$props[$name] = $s['schema'] + ['description' => $s['description']];
		}
		return [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'title' => 'Landing document',
			'type' => 'object',
			'required' => ['format_version'],
			'properties' => $props,
			'additionalProperties' => false,
		];
	}

	/** @param callable(array): array $upgrader transforms a document of $fromVersion to $fromVersion + 1 */
	public function upgrader(int $fromVersion, callable $upgrader): void
	{
		$this->upgraders[$fromVersion][] = $upgrader;
	}

	/** Bring a stored document to the current format and fill missing sections with defaults. */
	public function upgrade(array $doc): array
	{
		if (array_key_exists('format_version', $doc) && (!is_int($doc['format_version']) || $doc['format_version'] < 0)) {
			throw TrlException::of('trl_validation_failed', 'format_version must be a non-negative integer.', '/format_version', null, 'type', [TRL_FORMAT_VERSION]);
		}
		$v = (int) ($doc['format_version'] ?? 1);
		while ($v < TRL_FORMAT_VERSION) {
			foreach ($this->upgraders[$v] ?? [] as $up) {
				$doc = $up($doc);
			}
			$doc['format_version'] = ++$v;
		}
		if ($v > TRL_FORMAT_VERSION) {
			throw TrlException::of('trl_validation_failed', 'Document format is newer than this module supports.', '/format_version', null, 'format_too_new', [TRL_FORMAT_VERSION]);
		}
		$doc['format_version'] = TRL_FORMAT_VERSION;
		foreach ($this->sections as $name => $s) {
			if (!array_key_exists($name, $doc)) {
				$doc[$name] = $s['default'];
			}
		}
		return $doc;
	}
}
