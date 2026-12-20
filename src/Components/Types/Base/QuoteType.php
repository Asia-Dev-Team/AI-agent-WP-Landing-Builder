<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Sanitize\HtmlSanitizer;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/** Quote: <blockquote> (with <figure>/<figcaption> for the author and source) or inline <q>. */
final class QuoteType extends AbstractType
{
	public function id(): string
	{
		return 'quote';
	}

	protected function title(): string
	{
		return 'Quote';
	}

	protected function description(): string
	{
		return 'Block quote (blockquote) or inline quote (q). content.text|html — the quote; author and source make it a <figure> with <figcaption>; cite — URL of the source.';
	}

	public function tags(): array
	{
		return ['blockquote', 'q'];
	}

	public function renderedTag(array $node): string
	{
		$tag = parent::renderedTag($node);
		$c = self::content($node);
		return $tag === 'blockquote' && ((string) ($c['author'] ?? '') !== '' || (string) ($c['source'] ?? '') !== '') ? 'figure' : $tag;
	}

	public function childrenRule(?array $node = null): string
	{
		return $node !== null && parent::renderedTag($node) === 'q' ? self::CHILDREN_PHRASING : self::CHILDREN_FLOW;
	}

	public function contentSchema(): array
	{
		return self::obj([
			'text' => self::text(), 'html' => self::html(),
			'author' => self::text('Author of the quote.', 500), 'source' => self::text('Source title (rendered in <cite>).', 500),
			'cite' => self::url('URL of the source (cite attribute).'),
		]);
	}

	public function example(): array
	{
		return ['type' => 'quote', 'content' => ['text' => 'Great bikes, easy pick-up.', 'author' => 'Anna', 'source' => 'Google Maps']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		$out = HtmlChecks::check($this->kit, self::content($node)['html'] ?? null, HtmlSanitizer::FLOW, $path . '/content/html', self::nodeId($node));
		$cite = self::content($node)['cite'] ?? null;
		if (is_string($cite) && $cite !== '' && !$this->kit->urls->check($cite)['ok']) {
			$out[] = \AsiaDevTeam\LandingBuilder\Core\Errors::item('trl_components_bad_url', 'URL not allowed: ' . $this->kit->urls->check($cite)['reason'] . '.', $path . '/content/cite', self::nodeId($node), 'bad_url', $this->kit->urls->protocols());
		}
		return $out;
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$id = self::nodeId($node);
		$tag = parent::renderedTag($node);
		$cite = $this->kit->urls->clean($c['cite'] ?? null);
		if ($tag === 'q') {
			return $this->kit->element($node, $ctx, 'q', $this->kit->content($c, $ctx) . $ctx->renderChildren($id), ['cite' => $cite]);
		}
		$quote = $this->kit->content($c, $ctx, HtmlSanitizer::FLOW);
		if ($quote !== '' && !is_string($c['html'] ?? null)) {
			$quote = '<p>' . $quote . '</p>';
		}
		$quote .= $ctx->renderChildren($id);
		$author = (string) ($c['author'] ?? '');
		$source = (string) ($c['source'] ?? '');
		if ($author === '' && $source === '') {
			return $this->kit->element($node, $ctx, 'blockquote', $quote, ['cite' => $cite]);
		}
		$caption = Html::text($author) . ($author !== '' && $source !== '' ? ', ' : '') . ($source !== '' ? '<cite>' . Html::text($source) . '</cite>' : '');
		return $this->kit->element($node, $ctx, 'figure', Html::el('blockquote', ['cite' => $cite], $quote) . '<figcaption>' . $caption . '</figcaption>');
	}
}
