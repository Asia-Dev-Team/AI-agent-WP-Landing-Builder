<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ComponentTypeInterface;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Base of component types: registry entry (describe), node schema part (tag, content, props),
 * children rule, rendered tag (for content-model checks), save-time checks (check) and
 * validation hints (inspect).
 */
abstract class AbstractType implements ComponentTypeInterface
{
	/** No children. */
	public const CHILDREN_NONE = 'none';
	/** Any flow content. */
	public const CHILDREN_FLOW = 'flow';
	/** Phrasing content only (inline elements). */
	public const CHILDREN_PHRASING = 'phrasing';

	private ?array $described = null;

	public function __construct(protected readonly Kit $kit)
	{
	}

	public function category(): string
	{
		return 'base';
	}

	abstract protected function title(): string;

	abstract protected function description(): string;

	/** @return list<string> allowed tags, the first is the default */
	abstract public function tags(): array;

	public function defaultTag(): string
	{
		return $this->tags()[0];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_FLOW;
	}

	public function contentSchema(): array
	{
		return self::obj([]);
	}

	public function propsSchema(): array
	{
		return self::obj([]);
	}

	/** Client behavior module (assets/js/components/<behavior>.js) the type needs, if any. */
	public function behavior(): ?string
	{
		return null;
	}

	/** @return list<string> accessibility requirements met by the type / expected from the agent */
	public function a11y(): array
	{
		return [];
	}

	/** Example node for GET /registry/components. */
	public function example(): array
	{
		return ['type' => $this->id()];
	}

	/** Top-level tag the node renders (content model checks). */
	public function renderedTag(array $node): string
	{
		$tag = is_string($node['tag'] ?? null) ? strtolower($node['tag']) : '';
		return in_array($tag, $this->tags(), true) ? $tag : $this->defaultTag();
	}

	/** Renders interactive content (a, button, iframe, media controls). */
	public function interactive(array $node): bool
	{
		return in_array($this->renderedTag($node), ['a', 'button', 'iframe', 'details', 'summary'], true);
	}

	/**
	 * Save-time checks beyond JSON Schema (blocking): unsafe content, URLs, sources.
	 *
	 * @return list<array> Errors::item()
	 */
	public function check(array $node, string $path, array $doc): array
	{
		return [];
	}

	/**
	 * Validation hints for /validate (non-blocking unless marked): accessibility, removed content.
	 *
	 * @return list<array> Issues::make()
	 */
	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		return [];
	}

	public function describe(): array
	{
		return $this->described ??= $this->buildDescription();
	}

	protected function buildDescription(): array
	{
		return [
			'id' => $this->id(),
			'category' => $this->category(),
			'title' => $this->title(),
			'description' => $this->description(),
			'tags' => $this->tags(),
			'default_tag' => $this->defaultTag(),
			'children' => $this->childrenRule(),
			'content' => $this->contentSchema(),
			'props' => $this->propsSchema(),
			'behavior' => $this->behavior(),
			'a11y' => $this->a11y(),
			'example' => $this->example(),
		];
	}

	public function schema(): array
	{
		return [
			'properties' => [
				'tag' => ['enum' => $this->tags(), 'description' => 'Semantic tag; default "' . $this->defaultTag() . '".'],
				'content' => $this->contentSchema(),
				'props' => $this->propsSchema(),
			],
		];
	}

	abstract public function render(array $node, RenderContext $ctx): string;

	// ---------------------------------------------------------------- helpers

	/** Object schema with no unknown keys. */
	protected static function obj(array $properties, array $required = [], string $description = ''): array
	{
		$s = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
		if ($required !== []) {
			$s['required'] = $required;
		}
		if ($description !== '') {
			$s['description'] = $description;
		}
		return $s;
	}

	protected static function text(string $description = 'Plain text; line breaks are kept. {{var.x}} placeholders are substituted by the resolver.', int $max = 100000): array
	{
		return ['type' => 'string', 'maxLength' => $max, 'description' => $description];
	}

	protected static function html(string $description = 'Safe HTML (module allowlist; no script, style, on*, javascript:).'): array
	{
		return ['type' => 'string', 'maxLength' => 200000, 'description' => $description];
	}

	protected static function url(string $description = 'Link: absolute http(s), mailto:, tel:, or relative (/path, #anchor). Messenger and other deep links — through actions (module F).'): array
	{
		return ['type' => 'string', 'maxLength' => 4096, 'format' => 'safe-url', 'description' => $description];
	}

	protected function mediaRef(string $description = 'Media reference (media module schema): {attachment, alt?, decorative?, priority?, …}.'): array
	{
		return $this->kit->ref('media-ref', [
			'type' => 'object',
			'description' => $description,
			'required' => ['attachment'],
			'properties' => [
				'attachment' => ['type' => 'integer', 'minimum' => 1],
				'alt' => ['type' => 'string', 'maxLength' => 2000],
				'decorative' => ['type' => 'boolean'],
				'priority' => ['type' => 'boolean'],
				'loading' => ['enum' => ['lazy', 'eager']],
				'sizes' => ['type' => 'string', 'maxLength' => 500],
			],
		]);
	}

	protected static function nodeId(array $node): string
	{
		return (string) ($node['id'] ?? '');
	}

	protected static function content(array $node): array
	{
		return is_array($node['content'] ?? null) ? $node['content'] : [];
	}

	protected static function props(array $node): array
	{
		return is_array($node['props'] ?? null) ? $node['props'] : [];
	}
}
