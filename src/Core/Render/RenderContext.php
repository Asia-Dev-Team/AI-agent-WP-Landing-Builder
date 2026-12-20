<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\BodyRendererInterface;

/**
 * State of one page render, shared by all contributors: the computed state, the mode,
 * collected client scripts, dependencies, issues, and a small bag for cross-module hints
 * (e.g. the LCP image chosen by the media module, anchors collected by components).
 */
final class RenderContext
{
	public const PUBLIC = 'public';
	public const PREVIEW = 'preview';
	public const API = 'api';

	/** @var array<string, array> client module => config */
	private array $scripts = [];

	/** @var list<array{type:string, id:string, revision:?int, context:string}> */
	private array $deps = [];

	/** @var list<array> */
	private array $issues = [];

	/** @var array<string, mixed> */
	private array $bag = [];

	/** @var array<string, true> nodes being rendered (cycle guard) */
	private array $visiting = [];

	/** @var array<string, string> response headers of the page: lower-case name => value */
	private array $headers = [];

	/** @var array<string, array{html:string, order:int}> */
	private array $bodyStart = [];

	/** @var array<string, array{html:string, order:int}> */
	private array $bodyEnd = [];

	/** Headers a module may set for the page; everything else (cache, cookies, CSP, CORS, redirects…) belongs to the responder or the site. */
	private const ALLOWED_HEADERS = ['x-robots-tag', 'referrer-policy', 'server-timing', 'content-language', 'link'];

	public function __construct(
		public readonly ComputedState $state,
		public readonly RenderOptions $options,
		private readonly Container $c,
	) {
		$this->deps = $state->dependencies;
		$this->issues = $state->issues;
	}

	public function mode(): string
	{
		return $this->options->mode;
	}

	public function isPreview(): bool
	{
		return $this->options->mode === self::PREVIEW;
	}

	/** @template T of object @param class-string<T>|string $id @return T */
	public function service(string $id): object
	{
		return $this->c->get($id);
	}

	public function hasService(string $id): bool
	{
		return $this->c->has($id);
	}

	public function node(string $id): ?array
	{
		return $this->state->node($id);
	}

	/** @return list<array> */
	public function children(string $id): array
	{
		return $this->state->children($id);
	}

	public function renderNode(string $id): string
	{
		if (!$this->c->has(BodyRendererInterface::class)) {
			return '';
		}
		if (isset($this->visiting[$id])) {
			$this->addIssue(Issues::error('trl_tree_cycle', "Cycle in the component tree at node {$id}.", '/tree/nodes/' . $id));
			return '';
		}
		$this->visiting[$id] = true;
		try {
			return $this->c->get(BodyRendererInterface::class)->renderNode($id, $this);
		} finally {
			unset($this->visiting[$id]);
		}
	}

	public function renderChildren(string $id): string
	{
		$html = '';
		foreach ((array) ($this->node($id)['children'] ?? []) as $childId) {
			if (is_string($childId) && $this->node($childId) !== null) {
				$html .= $this->renderNode($childId);
			}
		}
		return $html;
	}

	/**
	 * Request a client module (assets/js/<module>.js) and merge its config. Modules: "components"
	 * (interactive components), "events" (actions, events, analytics adapters).
	 */
	public function useScript(string $module, array $config = []): void
	{
		if (!preg_match('/^[a-z][a-z0-9-]*$/D', $module)) {
			throw new \InvalidArgumentException("Bad script module: {$module}");
		}
		$this->scripts[$module] = self::merge($this->scripts[$module] ?? [], $config);
	}

	/** Merge configs: lists are concatenated (two components adding sliders keep both), maps merge recursively. */
	private static function merge(array $a, array $b): array
	{
		if (array_is_list($a) && array_is_list($b)) {
			return array_merge($a, $b);
		}
		foreach ($b as $k => $v) {
			$a[$k] = (is_array($v) && isset($a[$k]) && is_array($a[$k])) ? self::merge($a[$k], $v) : $v;
		}
		return $a;
	}

	/** @return array<string, array> */
	public function scripts(): array
	{
		return $this->scripts;
	}

	public function addDependency(string $type, string $id, ?int $revision = null, string $context = ''): void
	{
		$this->deps[] = ['type' => $type, 'id' => $id, 'revision' => $revision, 'context' => $context];
	}

	/** @return list<array{type:string, id:string, revision:?int, context:string}> unique */
	public function dependencies(): array
	{
		$seen = [];
		$out = [];
		foreach ($this->deps as $d) {
			$k = $d['type'] . '|' . $d['id'] . '|' . ($d['revision'] ?? '') . '|' . $d['context'];
			if (!isset($seen[$k])) {
				$seen[$k] = true;
				$out[] = $d;
			}
		}
		return $out;
	}

	public function addIssue(array $issue): void
	{
		$this->issues[] = $issue;
	}

	/** @return list<array> */
	public function issues(): array
	{
		return $this->issues;
	}

	/**
	 * A response header of the page (X-Robots-Tag from the indexing rules, Referrer-Policy, Link,
	 * Server-Timing…). Sent by the page responder with the HTML and kept in the version snapshot; a later
	 * call replaces the value. Headers the responder owns (Content-Type, Cache-Control, Set-Cookie,
	 * Location, X-Accel-*, …) are refused.
	 */
	public function header(string $name, string $value): void
	{
		if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $name)) {
			throw new \InvalidArgumentException("Bad header name: {$name}");
		}
		if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
			throw new \InvalidArgumentException("Control characters in the value of header {$name}");
		}
		$lower = strtolower($name);
		if (!in_array($lower, self::ALLOWED_HEADERS, true)) {
			throw new \InvalidArgumentException("Header {$name} cannot be set by a module");
		}
		if ($lower === 'link' && !self::safeLinkHeader($value)) {
			// Link may only hint: preload of images/fonts, preconnect, dns-prefetch — never a stylesheet (Firefox applies it)
			throw new \InvalidArgumentException('Link header: only rel=preload (as=image|font), preconnect, dns-prefetch with a valid URL');
		}
		$this->headers[$lower] = $value;
	}

	private static function safeLinkHeader(string $value): bool
	{
		foreach (explode(',', $value) as $part) {
			if (!preg_match('/^\s*<([^>]*)>\s*(;.*)?$/D', $part, $m) || HeadTag::url($m[1]) === '') {
				return false;
			}
			$params = strtolower($m[2] ?? '');
			$rel = preg_match('/;\s*rel="?([a-z -]+)"?/', $params, $r) ? trim($r[1]) : '';
			$as = preg_match('/;\s*as="?([a-z]+)"?/', $params, $a) ? $a[1] : '';
			$ok = in_array($rel, ['preconnect', 'dns-prefetch'], true) || ($rel === 'preload' && in_array($as, ['image', 'font'], true));
			if (!$ok) {
				return false;
			}
		}
		return true;
	}

	/** @return array<string, string> lower-case name => value */
	public function headers(): array
	{
		return $this->headers;
	}

	/**
	 * HTML right after <body> (skip link, noscript of an analytics adapter). Produced and escaped by module
	 * code — never raw agent data. A piece with the same $key replaces the earlier one.
	 */
	public function bodyStart(string $html, int $order = 50, ?string $key = null): void
	{
		$this->bodyStart[$key ?? ("\0" . count($this->bodyStart))] = ['html' => $html, 'order' => $order];
	}

	/** HTML right before the scripts at the end of <body>; same rules as bodyStart(). */
	public function bodyEnd(string $html, int $order = 50, ?string $key = null): void
	{
		$this->bodyEnd[$key ?? ("\0" . count($this->bodyEnd))] = ['html' => $html, 'order' => $order];
	}

	/** @return array{start: string, end: string} */
	public function bodySlots(): array
	{
		$join = static function (array $pieces): string {
			uasort($pieces, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
			return implode("\n", array_column($pieces, 'html'));
		};
		return ['start' => $join($this->bodyStart), 'end' => $join($this->bodyEnd)];
	}

	public function put(string $key, mixed $value): void
	{
		$this->bag[$key] = $value;
	}

	public function get(string $key, mixed $default = null): mixed
	{
		return $this->bag[$key] ?? $default;
	}
}
