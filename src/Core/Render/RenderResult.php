<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Render;

/** Everything one render produced (final HTML, head, JSON-LD, integrations, dependencies). */
final class RenderResult
{
	/**
	 * @param string $html full HTML document
	 * @param string $body HTML of the component tree
	 * @param list<HeadTag> $head final de-duplicated <head> tags in order
	 * @param array<string, array> $scripts client module => config
	 * @param array<string, string> $headers response headers of the page (RenderContext::header()), lower-case names
	 */
	public function __construct(
		public readonly string $html,
		public readonly string $body,
		public readonly array $head,
		public readonly string $css,
		public readonly array $scripts,
		public readonly ComputedState $state,
		public readonly array $dependencies,
		public readonly array $issues,
		public readonly array $headers = [],
	) {
	}

	public function headHtml(): string
	{
		return implode("\n", array_map(static fn (HeadTag $t): string => $t->html(), $this->head));
	}

	/** @return list<array> JSON-LD blocks found in the head */
	public function jsonld(): array
	{
		$out = [];
		foreach ($this->head as $t) {
			if ($t->tag === 'script' && strtolower((string) ($t->attrs['type'] ?? '')) === 'application/ld+json') {
				$decoded = json_decode((string) $t->content, true);
				if (is_array($decoded)) {
					$out[] = $decoded;
				}
			}
		}
		return $out;
	}
}
