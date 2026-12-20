<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * FAQ and accordion: native <details>/<summary> items — open and close with the keyboard and
 * without JavaScript, content stays in the server HTML. props.exclusive — one item
 * open at a time (details name). The accordion behavior adds open/close events (trl:open,
 * trl:close for the events module), opening by URL hash and the exclusive fallback.
 * FAQ is the source of FAQPage JSON-LD (roles question/answer).
 */
final class DisclosureComposite extends AbstractComposite
{
	public function __construct(Kit $kit, private readonly bool $faq)
	{
		parent::__construct($kit);
	}

	public function id(): string
	{
		return $this->faq ? 'faq' : 'accordion';
	}

	protected function title(): string
	{
		return $this->faq ? 'FAQ' : 'Accordion';
	}

	protected function description(): string
	{
		return $this->faq
			? 'Questions and answers: items are <details> (role item) with <summary> (role summary) holding the question heading (role question) and the answer (role answer). Source of FAQPage JSON-LD. Works without JavaScript.'
			: 'Accordion: items are <details> (role item) with <summary> (role summary, contains the label heading, role label) and the panel (role panel). Works without JavaScript.';
	}

	public function tags(): array
	{
		return ['section', 'div'];
	}

	private function q(): string
	{
		return $this->faq ? 'question' : 'label';
	}

	private function a(): string
	{
		return $this->faq ? 'answer' : 'panel';
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading'], 'description' => 'Optional heading of the block.'],
			'item' => ['within' => 'root', 'min' => 1, 'tags' => ['details'], 'description' => 'One item: group with tag details.'],
			'summary' => ['within' => 'item', 'min' => 1, 'max' => 1, 'tags' => ['summary'], 'first' => true, 'description' => 'Clickable summary: group with tag summary, the first child of the item.'],
			$this->q() => ['within' => 'item', 'min' => 1, 'max' => 1, 'description' => $this->faq ? 'The question (heading inside the summary).' : 'The item label (heading inside the summary).'],
			$this->a() => ['within' => 'item', 'min' => 1, 'max' => 1, 'description' => $this->faq ? 'The answer (any content).' : 'The panel content.'],
		];
	}

	public function propsSchema(): array
	{
		return self::obj([
			'exclusive' => ['type' => 'boolean', 'description' => 'Only one item open at a time.'],
		]);
	}

	public function paramsSchema(): array
	{
		$item = $this->faq
			? ['type' => 'object', 'required' => ['question'], 'additionalProperties' => false, 'properties' => ['question' => self::str(2000), 'answer' => self::str(20000), 'answer_html' => self::str(100000, 'Answer as safe HTML.'), 'open' => ['type' => 'boolean']]]
			: ['type' => 'object', 'required' => ['label'], 'additionalProperties' => false, 'properties' => ['label' => self::str(2000), 'content' => self::str(20000), 'content_html' => self::str(100000, 'Panel as safe HTML.'), 'open' => ['type' => 'boolean']]];
		return [
			'type' => 'object',
			'required' => ['items'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500, 'Heading of the block.'),
				'title_level' => self::level(2),
				'heading_level' => self::level(3),
				'items' => self::list($item),
				'exclusive' => ['type' => 'boolean'],
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$level = is_int($params['heading_level'] ?? null) ? $params['heading_level'] : 3;
		$children = [self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title')];
		foreach ((array) ($params['items'] ?? []) as $it) {
			$label = (string) ($this->faq ? ($it['question'] ?? '') : ($it['label'] ?? ''));
			$body = $this->faq ? self::body($it, 'answer', 'answer_html', 'answer_text') : self::body($it, 'content', 'content_html', 'panel_text');
			$children[] = self::n('group', 'item', ['tag' => 'details', 'props' => ['open' => ($it['open'] ?? false) === true]], [
				self::n('group', 'summary', ['tag' => 'summary'], [self::heading($label, $level, $this->q())]),
				self::n('group', $this->a(), ['tag' => 'div'], [$body]),
			]);
		}
		return ['root' => ['props' => ['exclusive' => ($params['exclusive'] ?? false) === true]], 'children' => $children];
	}

	public function behavior(): ?string
	{
		return 'accordion';
	}

	protected function features(): array
	{
		return ['details'];
	}

	public function a11y(): array
	{
		return ['Native details/summary: keyboard and screen reader support without scripts.', 'Content of closed items is in the HTML (search engines, find in page).'];
	}

	public function example(): array
	{
		return $this->faq
			? ['type' => 'faq', 'params' => ['title' => 'Frequently asked questions', 'items' => [['question' => 'Can I return the bike at another station?', 'answer' => 'Yes, at any station in the city.']]]]
			: ['type' => 'accordion', 'params' => ['items' => [['label' => 'Terms', 'content' => 'Payment at the station.']], 'exclusive' => true]];
	}

	protected function wire(array $node, RenderContext $ctx): void
	{
		if ((self::props($node)['exclusive'] ?? false) !== true) {
			return;
		}
		$name = 'trl-' . Html::cssId(self::nodeId($node));
		foreach ($this->members($node, $ctx)['item'] ?? [] as $item) {
			$this->kit->overlay($ctx, (string) $item['id'], ['name' => $name]);
		}
	}
}
