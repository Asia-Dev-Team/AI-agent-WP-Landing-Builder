<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Slider / carousel (WAI-ARIA carousel pattern). Without JavaScript the track is a horizontally
 * scrollable list with scroll snapping (swipe works, all slides in the HTML). The slider behavior
 * shows prev/next controls and dots, keyboard arrows, autoplay with a pause button (paused on
 * hover/focus/hidden page, off for prefers-reduced-motion) and announces slide changes.
 */
final class SliderComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'slider';
	}

	protected function title(): string
	{
		return 'Slider';
	}

	protected function description(): string
	{
		return 'Carousel: track (role track, list) of slides (role slide), controls (role controls) with prev/next buttons (roles prev, next). Slides per view — CSS variable --trl-per-view (styles), gap --trl-gap. props.autoplay — interval in ms (0 — off), loop, dots.';
	}

	public function tags(): array
	{
		return ['section', 'div'];
	}

	public function roles(): array
	{
		return [
			'track' => ['within' => 'root', 'min' => 1, 'max' => 1],
			'slide' => ['within' => 'track', 'min' => 1],
			'controls' => ['within' => 'root', 'max' => 1],
			'prev' => ['within' => 'root', 'max' => 1, 'types' => ['button']],
			'next' => ['within' => 'root', 'max' => 1, 'types' => ['button']],
		];
	}

	public function propsSchema(): array
	{
		return self::obj([
			'autoplay' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 60000, 'description' => 'Autoplay interval, ms; 0 — off (never for prefers-reduced-motion).'],
			'loop' => ['type' => 'boolean', 'description' => 'Wrap around at the ends.'],
			'dots' => ['type' => 'boolean', 'description' => 'Show slide buttons (default true).'],
		]);
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['slides'],
			'additionalProperties' => false,
			'properties' => [
				'label' => self::str(500, 'Accessible name of the carousel.'),
				'slides' => self::list(['type' => 'object', 'additionalProperties' => false, 'properties' => [
					'title' => self::str(500), 'text' => self::str(5000), 'image' => $this->mediaRef(), 'link' => self::linkParam(),
				]], 1, 100),
				'autoplay' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 60000],
				'loop' => ['type' => 'boolean'],
				'heading_level' => self::level(3),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$level = is_int($params['heading_level'] ?? null) ? $params['heading_level'] : 3;
		$slides = [];
		foreach ((array) ($params['slides'] ?? []) as $s) {
			$slides[] = self::n('group', 'slide', ['tag' => 'li'], [
				self::image($s['image'] ?? null, 'image'),
				self::heading($s['title'] ?? null, $level, 'title'),
				self::para($s['text'] ?? null, 'text'),
				self::action($s['link'] ?? null, 'link', 'link'),
			]);
		}
		$root = ['props' => ['autoplay' => is_int($params['autoplay'] ?? null) ? $params['autoplay'] : 0, 'loop' => ($params['loop'] ?? false) === true]];
		if (is_string($params['label'] ?? null) && $params['label'] !== '') {
			$root['content'] = ['label' => $params['label']];
		}
		return ['root' => $root, 'children' => [
			self::n('group', 'track', ['tag' => 'ul'], $slides),
			self::n('group', 'controls', ['tag' => 'div'], [
				self::n('button', 'prev', [], [self::n('icon', null, ['content' => ['name' => 'chevron-left']])]),
				self::n('button', 'next', [], [self::n('icon', null, ['content' => ['name' => 'chevron-right']])]),
			]),
		]];
	}

	public function behaviorRoles(): array
	{
		return ['prev', 'next'];
	}

	public function behavior(): ?string
	{
		return 'slider';
	}

	protected function features(): array
	{
		return ['slider', 'core'];
	}

	public function a11y(): array
	{
		return ['aria-roledescription carousel/slide, slide labels "N of M" (slides of a list stay list items, other slides are role=group), named prev/next buttons, pause button for autoplay, no autoplay with reduced motion, keyboard arrows.'];
	}

	public function example(): array
	{
		return ['type' => 'slider', 'params' => ['label' => 'Our bikes', 'slides' => [['title' => 'City bike', 'image' => ['attachment' => 101]], ['title' => 'E-bike', 'image' => ['attachment' => 102]]]]];
	}

	protected function rootAttrs(array $node, RenderContext $ctx): array
	{
		$p = self::props($node);
		return [
			'aria-roledescription' => $this->kit->t($ctx, 'carousel'),
			'data-trl-autoplay' => is_int($p['autoplay'] ?? null) && $p['autoplay'] > 0 ? (string) max(2000, $p['autoplay']) : null,
			'data-trl-loop' => ($p['loop'] ?? false) === true ? 'true' : null,
			'data-trl-dots' => ($p['dots'] ?? true) === false ? 'false' : 'true',
		];
	}

	protected function wire(array $node, RenderContext $ctx): void
	{
		$m = $this->members($node, $ctx);
		$trackId = null;
		foreach ($m['track'] ?? [] as $track) {
			$trackId = (string) $this->kit->elementId($track, $ctx, true);
			$this->kit->overlay($ctx, (string) $track['id'], ['data-trl-track' => true]);
		}
		$slides = $m['slide'] ?? [];
		$n = count($slides);
		foreach ($slides as $i => $slide) {
			// a list item keeps its listitem role (a <ul> may only hold list items); any other
			// element is a group — the WAI-ARIA carousel slide
			$type = $this->kit->registry->get((string) ($slide['type'] ?? ''));
			$isItem = $type instanceof AbstractType && $type->renderedTag($slide) === 'li';
			$this->kit->overlay($ctx, (string) $slide['id'], ['role' => $isItem ? null : 'group', 'aria-roledescription' => $this->kit->t($ctx, 'slide'), 'data-trl-slide' => true], ['aria-label' => $this->kit->t($ctx, 'slide_of', $i + 1, $n)]);
		}
		foreach ($m['controls'] ?? [] as $c) {
			$this->kit->overlay($ctx, (string) $c['id'], ['hidden' => true, 'data-trl-controls' => true]);
		}
		foreach (['prev', 'next'] as $dir) {
			foreach ($m[$dir] ?? [] as $b) {
				$this->kit->overlay($ctx, (string) $b['id'], ['aria-controls' => $trackId, 'data-trl-' . $dir => true], ['aria-label' => $this->kit->t($ctx, $dir)]);
			}
		}
	}
}
