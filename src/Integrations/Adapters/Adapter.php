<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Integrations\Adapters;

use AsiaDevTeam\LandingBuilder\Core\Html;
use AsiaDevTeam\LandingBuilder\Core\Render\ScriptBundle;

/**
 * An analytics provider adapter: the PHP description (public id format, init schema, external hosts,
 * <noscript> fallback, how events are sent) and a client module assets/js/integrations/<id, "_" → "-">.js that loads the
 * provider script, initializes a connection once, sends events and passes consent changes
 * (window.TRL.adapters[<id>] = {init, send, consent?}).
 * Nothing is hard-coded: ids, events and parameters come from the connection and the events of the landing.
 */
abstract class Adapter
{
	abstract public function id(): string;

	abstract public function title(): string;

	/** PCRE of the public id. */
	abstract public function idPattern(): string;

	abstract public function idExample(): string;

	/** JSON Schema of "init" (object, additionalProperties false). */
	abstract public function initSchema(): array;

	/** Hosts the client module loads scripts from. @return list<string> */
	abstract public function hosts(): array;

	/** How an event reaches the provider (for the registry). */
	abstract public function events(): string;

	/** Several connections of this provider on one page are supported. */
	public function multiple(): bool
	{
		return true;
	}

	/** <noscript> fallback for visitors without scripts (module-built HTML), or null. */
	public function noscript(array $connection): ?string
	{
		return null;
	}

	/** @var array<string, ?string> URL of the client module by "write" flag */
	private array $script = [];

	/**
	 * URL of the client module assets/js/integrations/<id with "-">.js: a minified copy with the content hash in its
	 * name (ScriptBundle::assetUrl), else the plugin file with ?v=<content hash>; null — no module.
	 */
	public function script(bool $write = true): ?string
	{
		$key = $write ? 'w' : 'r';
		if (array_key_exists($key, $this->script)) {
			return $this->script[$key];
		}
		$rel = 'integrations/' . str_replace('_', '-', $this->id()) . '.js';
		if (!defined('TRL_DIR') || !defined('TRL_URL') || !is_file(TRL_DIR . 'assets/js/' . $rel)) {
			return $this->script[$key] = null;
		}
		return $this->script[$key] = ScriptBundle::assetUrl($rel, $write) ?? TRL_URL . 'assets/js/' . $rel . '?v=' . substr((string) md5_file(TRL_DIR . 'assets/js/' . $rel), 0, 10);
	}

	public function validId(string $publicId): bool
	{
		return preg_match($this->idPattern(), $publicId) === 1;
	}

	public function describe(): array
	{
		return [
			'id' => $this->id(),
			'title' => $this->title(),
			'public_id' => ['pattern' => (string) preg_replace('#^/(.*)/[A-Za-z]*$#s', '$1', $this->idPattern()), 'example' => $this->idExample()],
			'init' => $this->initSchema(),
			'hosts' => $this->hosts(),
			'multiple' => $this->multiple(),
			'noscript' => $this->noscript(['public_id' => $this->idExample()]) !== null,
			'events' => $this->events(),
		];
	}

	/** JS global names a data layer may not take (they would break the page or window.TRL). */
	public const RESERVED_GLOBALS = '^(?!(?:TRL|window|document|location|top|parent|self|frames|history|navigator|eval|Function|Object|Array|constructor|prototype|__proto__|ym|gtag|fbq|clarity)$)';

	protected static function esc(string $s): string
	{
		return Html::esc($s);
	}
}
