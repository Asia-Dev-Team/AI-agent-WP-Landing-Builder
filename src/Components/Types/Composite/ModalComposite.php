<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Modal window: native <dialog> (showModal — the rest of the page is inert, Esc closes, focus
 * moves into the dialog). Openers: buttons with props.opens, actions of type "modal" (module F),
 * native invokers (command="show-modal" commandfor). The modal behavior adds a focus trap, return
 * of focus to the opener, closing by backdrop click, scroll lock, auto-open (delay, once per
 * session), opening by URL hash, trl:open/trl:close events.
 */
final class ModalComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'modal';
	}

	protected function title(): string
	{
		return 'Modal';
	}

	protected function description(): string
	{
		return 'Modal dialog (<dialog>): header (role header) with the title heading (role title) and a close button (role close), body (role body). Opened by buttons with props.opens = this node id, by actions of module F, or automatically (props.auto_open). Closed content stays in the HTML.';
	}

	public function tags(): array
	{
		return ['dialog'];
	}

	public function interactive(array $node): bool
	{
		return false;
	}

	public function roles(): array
	{
		return [
			'header' => ['within' => 'root', 'max' => 1],
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading']],
			'close' => ['within' => 'root', 'max' => 1, 'types' => ['button']],
			'body' => ['within' => 'root', 'max' => 1],
		];
	}

	public function propsSchema(): array
	{
		return self::obj([
			'close_on_backdrop' => ['type' => 'boolean', 'description' => 'Close by a click outside the dialog (default true).'],
			'auto_open' => self::obj([
				'delay' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 600, 'description' => 'Seconds after page load.'],
				'once' => ['type' => 'boolean', 'description' => 'Only once per browser session (default true).'],
			], [], 'Open automatically.'),
		]);
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['title'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500),
				'text' => self::str(20000),
				'html' => self::str(100000, 'Body as safe HTML.'),
				'close_on_backdrop' => ['type' => 'boolean'],
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		return [
			'root' => ['props' => ['close_on_backdrop' => ($params['close_on_backdrop'] ?? true) !== false]],
			'children' => [
				self::n('group', 'header', ['tag' => 'div'], [
					self::heading($params['title'] ?? null, 2, 'title'),
					self::n('button', 'close', [], [self::n('icon', null, ['content' => ['name' => 'close']])]),
				]),
				self::n('group', 'body', ['tag' => 'div'], [self::body($params, 'text', 'html', 'body_text')]),
			],
		];
	}

	public function behaviorRoles(): array
	{
		return ['close'];
	}

	public function behavior(): ?string
	{
		return 'modal';
	}

	protected function features(): array
	{
		return ['modal'];
	}

	public function a11y(): array
	{
		return ['Native modal dialog, named by its title (aria-labelledby).', 'Focus trap, Esc, return of focus to the opener, scroll lock.'];
	}

	public function example(): array
	{
		return ['type' => 'modal', 'id' => 'booking-info', 'params' => ['title' => 'How to book', 'text' => 'Message us on WhatsApp.']];
	}

	protected function rootAttrs(array $node, RenderContext $ctx): array
	{
		$p = self::props($node);
		$auto = is_array($p['auto_open'] ?? null) ? $p['auto_open'] : null;
		$this->kit->elementId($node, $ctx, true);
		return [
			'data-trl-close-backdrop' => ($p['close_on_backdrop'] ?? true) === false ? 'false' : 'true',
			'data-trl-auto-open' => $auto !== null ? (string) (1000 * (is_int($auto['delay'] ?? null) ? $auto['delay'] : 0)) : null,
			'data-trl-auto-once' => $auto !== null ? (($auto['once'] ?? true) === false ? 'false' : 'true') : null,
		];
	}

	protected function wire(array $node, RenderContext $ctx): void
	{
		$m = $this->members($node, $ctx);
		$dialogId = (string) $this->kit->elementId($node, $ctx, true);
		$title = $m['title'][0] ?? null;
		if ($title !== null) {
			$this->kit->overlay($ctx, (string) $node['id'], [], ['aria-labelledby' => (string) $this->kit->elementId($title, $ctx, true)]);
		} elseif ((string) (self::content($node)['label'] ?? '') === '') {
			$this->kit->overlay($ctx, (string) $node['id'], [], ['aria-label' => $this->kit->t($ctx, 'dialog')]);
		}
		foreach ($m['close'] ?? [] as $b) {
			$this->kit->overlay($ctx, (string) $b['id'], ['data-trl-modal-close' => true, 'commandfor' => $dialogId, 'command' => 'close'], ['aria-label' => $this->kit->t($ctx, 'close')]);
		}
	}
}
