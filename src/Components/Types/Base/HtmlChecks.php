<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;

/** Save-time (dangerous content blocks) and validation (removed content) checks of safe HTML fields. */
final class HtmlChecks
{
	/** @return list<array> Errors::item() */
	public static function check(Kit $kit, mixed $html, string $mode, string $path, string $nodeId, bool $noInteractive = false): array
	{
		if (!is_string($html) || $html === '') {
			return [];
		}
		$r = $kit->html->sanitize($html, $mode, $noInteractive);
		$out = [];
		foreach ($r['removed'] as $rm) {
			if ($rm['dangerous'] || $rm['reason'] === 'too_large') {
				$out[] = Errors::item('trl_components_unsafe_content', "Unsafe HTML: {$rm['what']} ({$rm['reason']}). Scripts, event handlers, javascript: URLs, frames and forms are not allowed.", $path, $nodeId, $rm['reason']);
			}
		}
		return $out;
	}

	/** @return list<array> Issues::make() */
	public static function inspect(Kit $kit, mixed $html, string $mode, string $path, string $nodeId, bool $noInteractive = false): array
	{
		if (!is_string($html) || $html === '') {
			return [];
		}
		$r = $kit->html->sanitize($html, $mode, $noInteractive);
		$out = [];
		foreach ($r['removed'] as $rm) {
			if (!$rm['dangerous']) {
				$out[] = Issues::warning('trl_components_html_removed', "Removed from HTML on output: {$rm['what']} ({$rm['reason']}).", $path, $nodeId);
			}
		}
		return $out;
	}
}
