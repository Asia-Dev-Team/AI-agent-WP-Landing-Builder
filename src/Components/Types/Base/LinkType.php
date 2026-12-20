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
 * Link. Destination: content.href, or the node's actions (module F builds href, UTM, parameters,
 * messenger links). A link that opens a new tab gets rel=noopener and a visually hidden hint.
 * A link to the page itself gets aria-current="page".
 */
final class LinkType extends AbstractType
{
	public const REL = ['nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc', 'external', 'author', 'license', 'tag', 'help', 'prev', 'next', 'bookmark', 'me', 'alternate'];

	public function id(): string
	{
		return 'link';
	}

	protected function title(): string
	{
		return 'Link';
	}

	protected function description(): string
	{
		return 'Link <a>: content.text|html (inline, no nested links) and/or child nodes (an image, a card body…). Destination — content.href or actions (module F). props.target, rel, hreflang, download; new tab → rel=noopener + hidden hint.';
	}

	public function tags(): array
	{
		return ['a'];
	}

	public function interactive(array $node): bool
	{
		return true;
	}

	public function contentSchema(): array
	{
		return self::obj([
			'text' => self::text(), 'html' => self::html('Inline safe HTML (no nested links).'),
			'href' => self::url(),
			'title' => self::text('Advisory title (tooltip).', 1000),
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'target' => ['enum' => ['_self', '_blank'], 'description' => '_blank — new tab (rel=noopener is added).'],
			'rel' => ['type' => 'array', 'items' => ['enum' => self::REL], 'uniqueItems' => true],
			'hreflang' => ['type' => 'string', 'pattern' => '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$'],
			'download' => ['anyOf' => [['type' => 'boolean'], ['type' => 'string', 'pattern' => '^[^/\\\\<>:"|?*]{1,200}$']]],
			'new_window_hint' => ['type' => 'boolean', 'description' => 'Hidden "(opens in a new tab)" for screen readers when target=_blank (default true).'],
		]);
	}

	public function a11y(): array
	{
		return ['Needs a visible text or aria-label (empty links are reported by /validate).', 'New tab: hidden hint text and rel=noopener.', 'aria-current="page" on links to the page itself.'];
	}

	public function example(): array
	{
		return ['type' => 'link', 'content' => ['text' => 'Message us on WhatsApp'], 'actions' => ['act_whatsapp']];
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
		return $out;
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		$out = HtmlChecks::inspect($this->kit, self::content($node)['html'] ?? null, HtmlSanitizer::INLINE, $path . '/content/html', self::nodeId($node), true);
		$c = self::content($node);
		if ((string) ($c['href'] ?? '') === '' && ($node['actions'] ?? []) === []) {
			$out[] = Issues::warning('trl_components_link_without_target', 'Link has neither content.href nor actions: it is not focusable and leads nowhere.', $path, self::nodeId($node));
		}
		return $out;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		[$attrs, $hint] = self::linkAttrs($this->kit, $node, $ctx);
		$inner = $this->kit->content(self::content($node), $ctx, HtmlSanitizer::INLINE, true) . $ctx->renderChildren(self::nodeId($node)) . $hint;
		return $this->kit->element($node, $ctx, 'a', $inner, $attrs);
	}

	/**
	 * Attributes of a link-like element (link, button rendered as <a>) and the new-tab hint.
	 *
	 * @return array{0: array<string, mixed>, 1: string}
	 */
	public static function linkAttrs(\AsiaDevTeam\LandingBuilder\Components\Kit $kit, array $node, RenderContext $ctx): array
	{
		$c = self::content($node);
		$p = self::props($node);
		$href = $kit->urls->clean($c['href'] ?? null);
		$action = $kit->actionAttrs($node, $ctx);
		$finalHref = $action['href'] ?? $href;
		$target = $action['target'] ?? (in_array($p['target'] ?? null, ['_self', '_blank'], true) ? $p['target'] : null);
		$rel = array_values(array_intersect((array) ($p['rel'] ?? []), self::REL));
		if ($target === '_blank' && !in_array('noopener', $rel, true) && !in_array('noreferrer', $rel, true)) {
			$rel[] = 'noopener';
		}
		$download = $p['download'] ?? null;
		$attrs = [
			'href' => $href,
			'target' => $target,
			'rel' => $rel === [] ? null : implode(' ', $rel),
			'title' => is_string($c['title'] ?? null) && $c['title'] !== '' ? $c['title'] : null,
			'hreflang' => is_string($p['hreflang'] ?? null) ? $p['hreflang'] : null,
			'download' => $download === true ? true : (is_string($download) ? $download : null),
			'aria-current' => $kit->isCurrentPage($finalHref, $ctx) ? 'page' : null,
		];
		$hint = '';
		if ($target === '_blank' && ($p['new_window_hint'] ?? true) !== false) {
			$kit->useFeature($ctx, 'core');
			$hint = ' ' . Html::srOnly($kit->t($ctx, 'new_window'));
		}
		return [$attrs, $hint];
	}
}
