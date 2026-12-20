<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core\Http;

/**
 * Minimal pages of the module for 404, 410 and 503 on its own addresses (no theme, no WordPress output):
 * noindex, an optional link to the replacement URL. Texts and language — default routing.status_pages.
 * Texts left at their English defaults are shown in the language of the site (translation domain of the plugin).
 */
final class StatusPages
{
	public const DEFAULTS = [
		'lang' => 'en',
		'404' => ['title' => 'Page not found', 'text' => 'There is no such page.'],
		'410' => ['title' => 'Page removed', 'text' => 'This page is no longer available.'],
		'503' => ['title' => 'Temporarily unavailable', 'text' => 'The page is temporarily unavailable. Please try again later.'],
		'link_text' => 'Go to the current page',
		'home_text' => 'Go to the home page',
	];

	/** English texts of the module's status pages (also of preview links, PreviewHandler) => their translation. @return array<string, string> */
	private static function translations(): array
	{
		return [
			'Page not found' => __('Page not found', 'ai-agent-wp-landing-builder'),
			'There is no such page.' => __('There is no such page.', 'ai-agent-wp-landing-builder'),
			'Page removed' => __('Page removed', 'ai-agent-wp-landing-builder'),
			'This page is no longer available.' => __('This page is no longer available.', 'ai-agent-wp-landing-builder'),
			'Temporarily unavailable' => __('Temporarily unavailable', 'ai-agent-wp-landing-builder'),
			'The page is temporarily unavailable. Please try again later.' => __('The page is temporarily unavailable. Please try again later.', 'ai-agent-wp-landing-builder'),
			'Go to the current page' => __('Go to the current page', 'ai-agent-wp-landing-builder'),
			'Go to the home page' => __('Go to the home page', 'ai-agent-wp-landing-builder'),
			'Preview link not found' => __('Preview link not found', 'ai-agent-wp-landing-builder'),
			'Check the link or ask for a new one.' => __('Check the link or ask for a new one.', 'ai-agent-wp-landing-builder'),
			'Preview link is no longer valid' => __('Preview link is no longer valid', 'ai-agent-wp-landing-builder'),
			'The link has expired, was revoked or the page was deleted. Ask for a new link.' => __('The link has expired, was revoked or the page was deleted. Ask for a new link.', 'ai-agent-wp-landing-builder'),
			'Preview is temporarily unavailable' => __('Preview is temporarily unavailable', 'ai-agent-wp-landing-builder'),
			'Try opening the link later.' => __('Try opening the link later.', 'ai-agent-wp-landing-builder'),
		];
	}

	public static function schema(): array
	{
		$page = ['type' => 'object', 'properties' => ['title' => ['type' => 'string', 'maxLength' => 200], 'text' => ['type' => 'string', 'maxLength' => 2000]], 'additionalProperties' => false];
		return [
			'type' => 'object',
			'properties' => [
				'lang' => ['type' => 'string', 'pattern' => '^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$'],
				'404' => $page,
				'410' => $page,
				'503' => $page,
				'link_text' => ['type' => 'string', 'maxLength' => 200],
				'home_text' => ['type' => 'string', 'maxLength' => 200],
			],
			'additionalProperties' => false,
		];
	}

	/** @param array $texts routing.status_pages (missing keys — DEFAULTS) */
	public static function render(int $status, ?string $replacementUrl, string $homeUrl, array $texts = []): string
	{
		$t = array_replace_recursive(self::DEFAULTS, $texts);
		$map = self::translations();
		$translated = false;
		$tr = static function (mixed $s) use ($map, &$translated): string {
			$s = (string) $s;
			if (isset($map[$s]) && $map[$s] !== $s) {
				$translated = true;
				return $map[$s];
			}
			return $s;
		};
		$page = (array) ($t[(string) $status] ?? $t['404']);
		$title = $tr($page['title'] ?? '');
		$text = $tr($page['text'] ?? '');
		$link = $replacementUrl !== null && $replacementUrl !== ''
			? '<p><a href="' . esc_url($replacementUrl) . '">' . esc_html($tr($t['link_text'])) . '</a></p>'
			: '<p><a href="' . esc_url($homeUrl) . '">' . esc_html($tr($t['home_text'])) . '</a></p>';
		$lang = (string) $t['lang'];
		if ($translated && $lang === self::DEFAULTS['lang']) {
			// the texts are in the language of the site now
			$lang = str_replace('_', '-', (string) determine_locale());
		}
		return '<!DOCTYPE html><html lang="' . esc_attr($lang) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
			. '<title>' . esc_html($title) . '</title>'
			. '<style>body{font:16px/1.5 system-ui,sans-serif;margin:0;padding:15vh 1.5rem;text-align:center;color:#222}h1{font-size:1.75rem;margin:0 0 .5rem}a{color:#0a58ca}</style>'
			. '</head><body><main><h1>' . esc_html($title) . '</h1><p>' . esc_html($text) . '</p>' . $link . '</main></body></html>';
	}
}
