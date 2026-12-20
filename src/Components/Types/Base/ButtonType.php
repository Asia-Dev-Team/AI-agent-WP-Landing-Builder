<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Button. With a destination (content.href or an action that yields href) it is a link styled as
 * a button (<a>), otherwise <button type="button">: opens a modal (props.opens), copies a value
 * (props.copy), or runs the node's actions (module F).
 */
final class ButtonType extends AbstractType
{
	public function id(): string
	{
		return 'button';
	}

	protected function title(): string
	{
		return 'Button';
	}

	protected function description(): string
	{
		return 'Call-to-action button. With content.href or an action producing a URL — rendered as <a> (navigation); otherwise <button type="button">: props.opens — id of a modal node to open (works with native invokers and the modal behavior), props.copy — value to copy to the clipboard, or actions of module F.';
	}

	public function tags(): array
	{
		return ['button', 'a'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_PHRASING;
	}

	public function interactive(array $node): bool
	{
		return true;
	}

	public function renderedTag(array $node): string
	{
		$c = self::content($node);
		return ((string) ($c['href'] ?? '') !== '' || parent::renderedTag($node) === 'a') ? 'a' : 'button';
	}

	public function contentSchema(): array
	{
		return self::obj([
			'text' => self::text(), 'html' => self::html('Inline safe HTML (no links).'),
			'href' => self::url('Destination: the button becomes a link styled as a button.'),
			'label' => self::text('Accessible name when the visible text is not enough (aria-label), e.g. an icon-only button.', 500),
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'opens' => ['type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,63}$', 'description' => 'Id of a modal node to open.'],
			'copy' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Value copied to the clipboard on click (behavior "copy").'],
			'target' => ['enum' => ['_self', '_blank']],
			'rel' => ['type' => 'array', 'items' => ['enum' => LinkType::REL], 'uniqueItems' => true],
			'disabled' => ['type' => 'boolean'],
			'new_window_hint' => ['type' => 'boolean'],
		]);
	}

	public function behavior(): ?string
	{
		return null;
	}

	public function a11y(): array
	{
		return ['Visible text or content.label (icon-only buttons).', 'Opener of a modal: aria-haspopup="dialog", aria-controls, focus returns to it on close.'];
	}

	public function example(): array
	{
		return ['type' => 'button', 'content' => ['text' => 'Book a bike'], 'actions' => ['act_whatsapp']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		$out = HtmlChecks::check($this->kit, self::content($node)['html'] ?? null, HtmlSanitizer::INLINE, $path . '/content/html', self::nodeId($node), true);
		$href = self::content($node)['href'] ?? null;
		if (is_string($href) && $href !== '') {
			$r = $this->kit->urls->check($href);
			if (!$r['ok']) {
				$out[] = Errors::item($r['dangerous'] ? 'trl_components_unsafe_content' : 'trl_components_bad_url', "URL not allowed ({$r['reason']}).", $path . '/content/href', self::nodeId($node), $r['reason'], $this->kit->urls->protocols());
			}
		}
		$opens = self::props($node)['opens'] ?? null;
		if (is_string($opens)) {
			$target = $doc['tree']['nodes'][$opens] ?? null;
			if (!is_array($target) || ($target['type'] ?? null) !== 'modal') {
				$out[] = Errors::item('trl_components_bad_reference', "props.opens must be the id of a modal node; \"{$opens}\" is not.", $path . '/props/opens', self::nodeId($node), 'not_a_modal');
			}
		}
		return $out;
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		$c = self::content($node);
		$p = self::props($node);
		$out = HtmlChecks::inspect($this->kit, $c['html'] ?? null, HtmlSanitizer::INLINE, $path . '/content/html', self::nodeId($node), true);
		if ($this->kit->plain($c) === '' && (string) ($c['label'] ?? '') === '' && !isset($node['attrs']['aria-label']) && ($node['children'] ?? []) === []) {
			$out[] = Issues::warning('trl_components_empty_name', 'Button has no text and no label: screen readers announce nothing.', $path, self::nodeId($node));
		}
		if ((string) ($c['href'] ?? '') === '' && !isset($p['opens']) && !isset($p['copy']) && ($node['actions'] ?? []) === []) {
			$out[] = Issues::warning('trl_components_button_without_action', 'Button does nothing: no href, opens, copy or actions.', $path, self::nodeId($node));
		}
		return $out;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$p = self::props($node);
		$id = self::nodeId($node);
		$label = is_string($c['label'] ?? null) && $c['label'] !== '' ? $c['label'] : null;
		$inner = $this->kit->content($c, $ctx, HtmlSanitizer::INLINE, true) . $ctx->renderChildren($id);
		$action = $this->kit->actionAttrs($node, $ctx);
		$isLink = $this->renderedTag($node) === 'a' || isset($action['href']);
		if ($isLink) {
			[$attrs, $hint] = LinkType::linkAttrs($this->kit, $node, $ctx);
			$attrs['aria-label'] = $label;
			if (($p['disabled'] ?? false) === true) {
				$attrs['aria-disabled'] = 'true';
			}
			return $this->kit->element($node, $ctx, 'a', $inner . $hint, $attrs, ['trl-button']);
		}
		$attrs = ['type' => 'button', 'aria-label' => $label, 'disabled' => ($p['disabled'] ?? false) === true];
		$opens = $p['opens'] ?? null;
		if (is_string($opens) && ($target = $ctx->node($opens)) !== null && ($target['type'] ?? null) === 'modal') {
			$dialogId = (string) $this->kit->elementId($target, $ctx, true);
			$attrs += ['aria-haspopup' => 'dialog', 'aria-controls' => $dialogId, 'commandfor' => $dialogId, 'command' => 'show-modal', 'data-trl-modal-open' => $dialogId];
			$this->kit->useBehavior($ctx, 'modal');
		}
		if (is_string($p['copy'] ?? null) && $p['copy'] !== '') {
			$attrs['data-trl-copy'] = $p['copy'];
			$this->kit->useBehavior($ctx, 'copy');
		}
		return $this->kit->element($node, $ctx, 'button', $inner, $attrs, ['trl-button']);
	}
}
