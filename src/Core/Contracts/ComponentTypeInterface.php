<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Contracts;

use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * One component type (base: section, heading, image…; composite: faq, slider, modal…).
 * Registered in the components registry of module B; listed by GET /registry/components.
 */
interface ComponentTypeInterface
{
	/** Type id used in nodes: "section", "heading", "faq"… */
	public function id(): string;

	/** "base" | "composite" */
	public function category(): string;

	/**
	 * Registry entry: title, description, allowed tags and default tag, children rules,
	 * JSON Schema of content and props, defaults, client module (if any), example node(s).
	 */
	public function describe(): array;

	/** JSON Schema of this node type ({type, tag, content, props, …} part specific to the type). */
	public function schema(): array;

	/** Safe HTML of the node (children via $ctx->renderChildren($node['id'])). */
	public function render(array $node, RenderContext $ctx): string;
}
