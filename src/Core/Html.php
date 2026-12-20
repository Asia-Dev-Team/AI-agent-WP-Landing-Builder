<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Escaping for the module's own HTML output. Unlike esc_html()/esc_attr(), it encodes existing
 * entities too (data "&amp;" stays visible as "&amp;", not "&"), replaces invalid UTF-8 and runs no
 * filters of other plugins.
 */
final class Html
{
	/** Text content or a quoted attribute value. */
	public static function esc(string $s): string
	{
		return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', true);
	}
}
