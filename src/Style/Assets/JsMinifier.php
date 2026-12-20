<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Style\Assets;

use AsiaDevTeam\LandingBuilder\Vendor\MatthiasMullie\Minify\JS;

/**
 * JavaScript minification of the module's own client modules (the
 * code is the plugin's, never the agent's — the agent cannot send JS) by matthiasmullie/minify
 * (vendor-prefixed): comments and whitespace removed, identifiers not renamed.
 */
final class JsMinifier
{
	/** @throws \Throwable the library's exception */
	public static function minify(string $js): string
	{
		return self::library()->add($js)->minify();
	}

	/**
	 * The page bundle of the core (filter Hooks::SCRIPT_BUNDLE_CODE): parts "/* trl:<module> *\/" are
	 * minified one by one — each module keeps its own code and scope; a part the library fails on
	 * stays as it is. Never throws.
	 */
	public static function minifyBundle(string $js): string
	{
		$parts = preg_split('#^(/\* trl:[a-z0-9-]+ \*/)\n#m', $js, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (!is_array($parts)) {
			return $js;
		}
		$out = '';
		foreach ($parts as $part) {
			if (preg_match('#^/\* trl:[a-z0-9-]+ \*/$#D', $part)) {
				$out .= $part . "\n";
				continue;
			}
			if (trim($part) === '') {
				continue;
			}
			try {
				$code = rtrim(self::minify($part));
			} catch (\Throwable) {
				$code = rtrim($part);
			}
			// modules are separate IIFEs: the minifier drops the trailing ";", and "(…)()\n(…)()" would call the result
			// of the first module with the second — every module ends with ";"
			$out .= $code . (str_ends_with($code, ';') ? '' : ';') . "\n";
		}
		return $out === '' ? $js : $out;
	}

	/**
	 * The library's minifier with two changes: add() takes the code only (the library reads a file
	 * when the text happens to be a path of one), and the constructor does not call the parent by its
	 * unprefixed name (Strauss leaves the string '\MatthiasMullie\Minify\Minify' in JS::__construct,
	 * so the original constructor fails).
	 */
	private static function library(): JS
	{
		return new class () extends JS {
			public function __construct()
			{
				$dir = dirname((string) (new \ReflectionClass(JS::class))->getFileName()) . '/../data/js/';
				$flags = FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES;
				$this->keywordsReserved = (array) file($dir . 'keywords_reserved.txt', $flags);
				$this->keywordsBefore = (array) file($dir . 'keywords_before.txt', $flags);
				$this->keywordsAfter = (array) file($dir . 'keywords_after.txt', $flags);
				$this->operators = (array) file($dir . 'operators.txt', $flags);
				$this->operatorsBefore = (array) file($dir . 'operators_before.txt', $flags);
				$this->operatorsAfter = (array) file($dir . 'operators_after.txt', $flags);
			}

			protected function load($data)
			{
				return $data;
			}
		};
	}
}
