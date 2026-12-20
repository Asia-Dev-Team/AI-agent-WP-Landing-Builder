<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Divider: <hr> (thematic break) or a decorative separator. */
final class DividerType extends AbstractType
{
	public function id(): string
	{
		return 'divider';
	}

	protected function title(): string
	{
		return 'Divider';
	}

	protected function description(): string
	{
		return 'Thematic break (<hr>) or a separator <div role="separator">; decorative — hidden from assistive technology.';
	}

	public function tags(): array
	{
		return ['hr', 'div'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function propsSchema(): array
	{
		return self::obj(['decorative' => ['type' => 'boolean', 'description' => 'Purely visual: aria-hidden, no separator semantics.']]);
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$tag = $this->kit->tag($node, $this);
		$decorative = (self::props($node)['decorative'] ?? false) === true;
		$attrs = $tag === 'div'
			? ($decorative ? ['aria-hidden' => 'true'] : ['role' => 'separator'])
			: ($decorative ? ['aria-hidden' => 'true'] : []);
		return $this->kit->element($node, $ctx, $tag, '', $attrs);
	}
}
