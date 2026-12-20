<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Sanitize;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\UrlPolicy;
use AsiaDevTeam\LandingBuilder\Vendor\Symfony\Component\HtmlSanitizer\HtmlSanitizer as Sanitizer;
use AsiaDevTeam\LandingBuilder\Vendor\Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use AsiaDevTeam\LandingBuilder\Vendor\Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use AsiaDevTeam\LandingBuilder\Vendor\Symfony\Component\HtmlSanitizer\Parser\NativeParser;
use AsiaDevTeam\LandingBuilder\Vendor\Symfony\Component\HtmlSanitizer\Parser\ParserInterface;
use AsiaDevTeam\LandingBuilder\Vendor\Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Safe HTML: symfony/html-sanitizer with the module's own allowlist of
 * elements and attributes — not wp_kses_allowed_html('post') (other plugins may add iframes from any address),
 * no "style" attribute, links and images by the module's safe-url policy (UrlPolicy), no safe_style_css.
 *
 * The library parses the input with the HTML5 parser of PHP (the tree a browser builds) and renders it
 * again: only allowed elements and attributes, every text and attribute value encoded. Raw-text and
 * foreign elements (script, style, noscript, template, svg, math, iframe…) are dropped with their
 * content; unknown harmless elements are unwrapped (their text is kept). Attribute values go through
 * the module's rules (value()); the parsed tree is looked over before rendering (inspect()) to report
 * removals and to add rel="noopener" to target="_blank" and alt/loading/decoding to <img>.
 *
 * Every removal is reported: { what, reason, dangerous }. "dangerous" removals (scripts, event
 * handlers, javascript: URLs, forms, frames) make the document invalid on save; harmless ones are
 * warnings of /validate.
 */
final class HtmlSanitizer
{
	public const FLOW = 'flow';
	public const INLINE = 'inline';

	private const XHTML_NS = 'http://www.w3.org/1999/xhtml';

	public const INLINE_TAGS = ['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr'];

	public const BLOCK_TAGS = ['address', 'article', 'aside', 'blockquote', 'caption', 'col', 'colgroup', 'dd', 'details', 'div', 'dl', 'dt', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hgroup', 'hr', 'li', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul'];

	/** Dropped with all content; true — dangerous (blocks saving). */
	private const DROP = [
		'script' => true, 'style' => true, 'iframe' => true, 'frame' => true, 'frameset' => true, 'object' => true,
		'embed' => true, 'applet' => true, 'base' => true, 'link' => true, 'meta' => true, 'form' => true,
		'input' => true, 'button' => true, 'select' => true, 'textarea' => true, 'option' => true, 'optgroup' => true,
		'portal' => true, 'fencedframe' => true, 'param' => true, 'noembed' => true, 'noframes' => true, 'xmp' => true,
		'plaintext' => true, 'listing' => true, 'isindex' => true, 'keygen' => true,
		'template' => false, 'noscript' => false, 'title' => false, 'head' => false, 'svg' => false, 'math' => false,
		'slot' => false, 'dialog' => false, 'audio' => false, 'video' => false, 'source' => false, 'track' => false,
		'canvas' => false, 'map' => false, 'area' => false, 'picture' => false, 'datalist' => false, 'output' => false,
		'progress' => false, 'meter' => false, 'label' => false, 'fieldset' => false, 'legend' => false, 'search' => false,
		'menu' => false, 'main' => false, 'image' => false,
	];

	/** Interactive elements unwrapped where the content is already inside <a> or <button>. */
	private const INTERACTIVE = ['a', 'details', 'summary'];

	private const GLOBAL_ATTRS = ['id', 'class', 'title', 'lang', 'dir', 'translate', 'role'];

	private const ELEMENT_ATTRS = [
		'a' => ['href', 'target', 'rel', 'hreflang'],
		'img' => ['src', 'alt', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes', 'fetchpriority'],
		'blockquote' => ['cite'], 'q' => ['cite'], 'del' => ['cite', 'datetime'], 'ins' => ['cite', 'datetime'],
		'td' => ['colspan', 'rowspan', 'headers'], 'th' => ['colspan', 'rowspan', 'headers', 'scope', 'abbr'],
		'ol' => ['start', 'reversed', 'type'], 'li' => ['value'], 'col' => ['span'], 'colgroup' => ['span'],
		'time' => ['datetime'], 'data' => ['value'], 'details' => ['open', 'name'],
	];

	public const ARIA_ROLES = ['alert', 'alertdialog', 'application', 'article', 'banner', 'blockquote', 'button', 'caption', 'cell', 'checkbox', 'code', 'columnheader', 'combobox', 'complementary', 'contentinfo', 'definition', 'deletion', 'dialog', 'directory', 'document', 'emphasis', 'feed', 'figure', 'form', 'generic', 'grid', 'gridcell', 'group', 'heading', 'img', 'image', 'insertion', 'link', 'list', 'listbox', 'listitem', 'log', 'main', 'mark', 'marquee', 'math', 'menu', 'menubar', 'menuitem', 'menuitemcheckbox', 'menuitemradio', 'meter', 'navigation', 'none', 'note', 'option', 'paragraph', 'presentation', 'progressbar', 'radio', 'radiogroup', 'region', 'row', 'rowgroup', 'rowheader', 'scrollbar', 'search', 'searchbox', 'separator', 'slider', 'spinbutton', 'status', 'strong', 'subscript', 'suggestion', 'superscript', 'switch', 'tab', 'table', 'tablist', 'tabpanel', 'term', 'textbox', 'time', 'timer', 'toolbar', 'tooltip', 'tree', 'treegrid', 'treeitem'];

	private const REL_TOKENS = ['nofollow', 'noopener', 'noreferrer', 'sponsored', 'ugc', 'external', 'author', 'license', 'tag', 'help', 'prev', 'next', 'bookmark', 'me'];

	/** Attributes removed by name, whatever the element; true — dangerous. */
	private const FORBIDDEN_ATTRS = ['style' => false, 'srcdoc' => true, 'formaction' => true, 'action' => false, 'xmlns' => false, 'xlink:href' => false];

	/** @var list<array{what:string, reason:string, dangerous:bool}> removals of the current call */
	private array $removed = [];

	public function __construct(private readonly UrlPolicy $urls, private readonly int $maxBytes = 200000)
	{
	}

	/** Sanitized HTML only. */
	public function clean(string $html, string $mode = self::FLOW, bool $noInteractive = false): string
	{
		return $this->sanitize($html, $mode, $noInteractive)['html'];
	}

	/**
	 * @return array{html:string, removed:list<array{what:string, reason:string, dangerous:bool}>, dangerous:bool}
	 */
	public function sanitize(string $html, string $mode = self::FLOW, bool $noInteractive = false): array
	{
		if ($html === '') {
			return ['html' => '', 'removed' => [], 'dangerous' => false];
		}
		if (strlen($html) > $this->maxBytes) {
			return ['html' => '', 'removed' => [['what' => 'html', 'reason' => 'too_large', 'dangerous' => false]], 'dangerous' => false];
		}
		if (!mb_check_encoding($html, 'UTF-8')) {
			$html = mb_convert_encoding($html, 'UTF-8', 'UTF-8');
		}
		$allowed = $mode === self::INLINE ? self::INLINE_TAGS : array_merge(self::INLINE_TAGS, self::BLOCK_TAGS);
		if ($noInteractive) {
			$allowed = array_values(array_diff($allowed, self::INTERACTIVE));
		}
		// aria-* and data-* (not data-trl-*) of the input: the library allows attributes by name only.
		preg_match_all('/(?<![\w-])(?:aria|data)-[a-z0-9._-]+/i', $html, $m);
		$open = array_values(array_filter(array_unique(array_map('strtolower', $m[0])), self::openAttribute(...)));

		$config = (new HtmlSanitizerConfig())->defaultAction(HtmlSanitizerAction::Block)->withMaxInputLength($this->maxBytes);
		foreach ($config->getAttributeSanitizers() as $builtIn) {
			$config = $config->withoutAttributeSanitizer($builtIn);
		}
		foreach ($allowed as $tag) {
			$config = $config->allowElement($tag, [...self::GLOBAL_ATTRS, ...(self::ELEMENT_ATTRS[$tag] ?? []), ...$open]);
		}
		foreach (array_keys(self::DROP) as $tag) {
			$config = $config->dropElement($tag);
		}
		$config = $config->withAttributeSanitizer(new class ($this->value(...)) implements AttributeSanitizerInterface {
			public function __construct(private readonly \Closure $value)
			{
			}

			public function getSupportedElements(): ?array
			{
				return null;
			}

			public function getSupportedAttributes(): ?array
			{
				return null;
			}

			public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
			{
				return ($this->value)($element, $attribute, $value);
			}
		});
		$parser = new class (fn (\Dom\Element $root) => $this->inspect($root, $allowed, $mode)) implements ParserInterface {
			public function __construct(private readonly \Closure $inspect)
			{
			}

			public function parse(string $html, string $context = 'body'): ?\Dom\Node
			{
				$root = (new NativeParser())->parse($html, $context);
				if ($root instanceof \Dom\Element) {
					($this->inspect)($root);
				}
				return $root;
			}
		};

		$this->removed = [];
		$out = (new Sanitizer($config, $parser))->sanitize($html);
		$removed = self::uniqueRemovals($this->removed);
		$this->removed = [];
		return ['html' => $out, 'removed' => $removed, 'dangerous' => in_array(true, array_column($removed, 'dangerous'), true)];
	}

	/**
	 * The parsed tree before rendering: reports what the library will remove, unwraps interactive
	 * elements inside <a>, separates unwrapped blocks of inline content by a space, drops <img>
	 * without an allowed src, adds rel="noopener" to target="_blank" and defaults of <img>.
	 *
	 * @param list<string> $allowed
	 */
	private function inspect(\Dom\Element $root, array $allowed, string $mode): void
	{
		foreach ($root->querySelectorAll('*') as $el) {
			$tag = strtolower($el->localName);
			foreach ($el->attributes as $a) {
				$name = strtolower($a->name);
				if (str_starts_with($name, 'on')) {
					$this->removed[] = ['what' => $name, 'reason' => 'event_handler', 'dangerous' => true];
				} elseif (isset(self::FORBIDDEN_ATTRS[$name])) {
					$this->removed[] = ['what' => $name, 'reason' => 'attribute_not_allowed', 'dangerous' => self::FORBIDDEN_ATTRS[$name]];
				} elseif (in_array($tag, $allowed, true) && $el->namespaceURI === self::XHTML_NS && !self::openAttribute($name)
					&& !in_array($name, [...self::GLOBAL_ATTRS, ...(self::ELEMENT_ATTRS[$tag] ?? [])], true)) {
					$this->removed[] = ['what' => $name, 'reason' => 'attribute_not_allowed', 'dangerous' => false];
				}
			}
			if ($el->namespaceURI !== self::XHTML_NS) {
				if (in_array($tag, ['script', 'foreignobject', 'iframe', 'object', 'embed'], true)) {
					$this->removed[] = ['what' => '<' . $tag . '>', 'reason' => 'dangerous_element', 'dangerous' => true];
				} elseif ($el->parentElement?->namespaceURI === self::XHTML_NS) {
					$this->removed[] = ['what' => '<' . $tag . '>', 'reason' => 'foreign_content', 'dangerous' => false];
				}
			} elseif (array_key_exists($tag, self::DROP)) {
				$this->removed[] = ['what' => '<' . $tag . '>', 'reason' => self::DROP[$tag] ? 'dangerous_element' : 'element_not_allowed', 'dangerous' => self::DROP[$tag]];
			} elseif (in_array($tag, self::INTERACTIVE, true) && $el->parentElement?->closest('a') !== null) {
				$this->removed[] = ['what' => '<' . $tag . '>', 'reason' => 'unwrapped', 'dangerous' => false];
				$el->replaceWith(...iterator_to_array($el->childNodes));
			} elseif (!in_array($tag, $allowed, true)) {
				$this->removed[] = ['what' => '<' . $tag . '>', 'reason' => 'unwrapped', 'dangerous' => false];
				if ($mode === self::INLINE && in_array($tag, self::BLOCK_TAGS, true)) {
					$el->append(' ');
				}
			} elseif ($tag === 'img') {
				$src = $this->urls->check((string) $el->getAttribute('src'), 'image');
				if (!$src['ok']) {
					if ($el->hasAttribute('src')) {
						$this->removed[] = ['what' => 'src', 'reason' => 'url_' . $src['reason'], 'dangerous' => $src['dangerous']];
					}
					$el->remove();
					continue;
				}
				foreach (['alt' => '', 'loading' => 'lazy', 'decoding' => 'async'] as $k => $v) {
					if (!$el->hasAttribute($k)) {
						$el->setAttribute($k, $v);
					}
				}
			} elseif ($tag === 'a' && $el->getAttribute('target') === '_blank') {
				$rel = (string) $el->getAttribute('rel');
				if (array_intersect(preg_split('/\s+/', strtolower($rel)) ?: [], ['noopener', 'noreferrer']) === []) {
					$el->setAttribute('rel', trim($rel . ' noopener'));
				}
			}
		}
	}

	/** aria-* and data-* attributes allowed on every element (data-trl-* belongs to the module). */
	private static function openAttribute(string $name): bool
	{
		return preg_match('/^aria-[a-z]+$/', $name) === 1 || (preg_match('/^data-[a-z0-9][a-z0-9._-]*$/', $name) === 1 && !str_starts_with($name, 'data-trl-'));
	}

	/** Value of an allowed attribute by the module's rules; null — removed (and reported). */
	private function value(string $tag, string $name, string $value): ?string
	{
		$bad = function (string $reason, bool $dangerous = false) use ($name): null {
			$this->removed[] = ['what' => $name, 'reason' => $reason, 'dangerous' => $dangerous];
			return null;
		};
		if (self::openAttribute($name)) {
			return mb_substr($value, 0, 1000);
		}
		switch ($name) {
			case 'href':
			case 'cite':
				$r = $this->urls->check($value, 'link');
				return $r['ok'] ? $r['url'] : $bad('url_' . $r['reason'], $r['dangerous']);
			case 'src':
				$r = $this->urls->check($value, 'image');
				return $r['ok'] ? $r['url'] : $bad('url_' . $r['reason'], $r['dangerous']);
			case 'srcset':
				$parts = [];
				foreach (explode(',', $value) as $cand) {
					$cand = trim($cand);
					if ($cand === '') {
						continue;
					}
					$bits = preg_split('/\s+/', $cand) ?: [];
					$r = $this->urls->check((string) $bits[0], 'image');
					$desc = $bits[1] ?? '';
					if (!$r['ok'] || ($desc !== '' && preg_match('/^\d+(\.\d+)?[wx]$/', $desc) !== 1)) {
						return $bad('url_' . ($r['reason'] ?? 'bad_descriptor'), $r['dangerous']);
					}
					$parts[] = $r['url'] . ($desc !== '' ? ' ' . $desc : '');
				}
				return $parts === [] ? null : implode(', ', $parts);
			case 'id':
				return preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/D', $value) === 1 && !str_starts_with(strtolower($value), 'trl-') ? $value : $bad('bad_id');
			case 'class':
				$tokens = array_values(array_filter(preg_split('/\s+/', trim($value)) ?: [], Html::isAgentClass(...)));
				return $tokens === [] ? null : implode(' ', array_unique($tokens));
			case 'lang':
			case 'hreflang':
				return preg_match('/^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$/D', $value) === 1 ? $value : $bad('bad_language');
			case 'dir':
				return in_array(strtolower($value), ['ltr', 'rtl', 'auto'], true) ? strtolower($value) : $bad('bad_value');
			case 'translate':
				return in_array(strtolower($value), ['yes', 'no'], true) ? strtolower($value) : $bad('bad_value');
			case 'role':
				$roles = array_values(array_intersect(preg_split('/\s+/', strtolower(trim($value))) ?: [], self::ARIA_ROLES));
				return $roles === [] ? $bad('bad_role') : implode(' ', $roles);
			case 'target':
				return in_array($value, ['_blank', '_self'], true) ? $value : $bad('bad_value');
			case 'rel':
				$tokens = array_values(array_intersect(preg_split('/\s+/', strtolower(trim($value))) ?: [], self::REL_TOKENS));
				return $tokens === [] ? null : implode(' ', array_unique($tokens));
			case 'width':
			case 'height':
				return preg_match('/^\d{1,5}$/', $value) === 1 ? $value : $bad('bad_number');
			case 'colspan':
			case 'rowspan':
			case 'span':
				return preg_match('/^\d{1,4}$/', $value) === 1 && (int) $value >= 1 ? $value : $bad('bad_number');
			case 'start':
			case 'value':
				if ($tag === 'data') {
					return mb_substr($value, 0, 500);
				}
				return preg_match('/^-?\d{1,9}$/', $value) === 1 ? $value : $bad('bad_number');
			case 'reversed':
			case 'open':
				return '';
			case 'type':
				return in_array($value, ['1', 'a', 'A', 'i', 'I'], true) ? $value : $bad('bad_value');
			case 'scope':
				return in_array($value, ['row', 'col', 'rowgroup', 'colgroup'], true) ? $value : $bad('bad_value');
			case 'loading':
				return in_array($value, ['lazy', 'eager'], true) ? $value : $bad('bad_value');
			case 'decoding':
				return in_array($value, ['async', 'sync', 'auto'], true) ? $value : $bad('bad_value');
			case 'fetchpriority':
				return in_array($value, ['high', 'low', 'auto'], true) ? $value : $bad('bad_value');
			case 'name':
				return preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $value) === 1 ? $value : $bad('bad_value');
			case 'headers':
				$tokens = array_values(array_filter(preg_split('/\s+/', trim($value)) ?: [], static fn (string $t): bool => preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/D', $t) === 1));
				return $tokens === [] ? null : implode(' ', $tokens);
			default:
				// title, alt, sizes, abbr, datetime — plain text
				return mb_substr($value, 0, 2000);
		}
	}

	/** @param list<array{what:string, reason:string, dangerous:bool}> $removed */
	private static function uniqueRemovals(array $removed): array
	{
		$seen = [];
		$out = [];
		foreach ($removed as $r) {
			$k = $r['what'] . '|' . $r['reason'];
			if (!isset($seen[$k])) {
				$seen[$k] = true;
				$out[] = $r;
			}
		}
		return $out;
	}
}
