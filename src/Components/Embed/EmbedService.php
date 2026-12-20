<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Embed;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Icons;

/**
 * Embeds from allowed sources only: YouTube, Vimeo,
 * Rutube, VK Video, Google Maps, Yandex Maps, OpenStreetMap — built in, the URL is parsed by code
 * (no agent regexes) and the embed address is built by the module; more sources — generic entries
 * of components.embed_providers_extra (https, exact host, path prefix). Any other address is not
 * rendered (validation error on save).
 *
 * iframe: loading=lazy, title, referrerpolicy, sandbox and allow per source. Video — a "facade" by
 * default: a link to the video page with a preview; the player iframe is created only on click
 * (assets/js/components/embed.js), without JS the link opens the video on the source site.
 */
final class EmbedService
{
	public const BUILTIN = ['youtube', 'vimeo', 'rutube', 'vk_video', 'google_maps', 'yandex_maps', 'osm'];

	public const ASPECTS = ['16/9', '4/3', '1/1', '9/16', '21/9', '3/2', '2/1', 'auto'];

	public const SANDBOX_TOKENS = ['allow-scripts', 'allow-same-origin', 'allow-popups', 'allow-popups-to-escape-sandbox', 'allow-presentation', 'allow-forms', 'allow-modals', 'allow-storage-access-by-user-activation'];

	private const VIDEO_SANDBOX = 'allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox';
	private const MAP_SANDBOX = 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox';
	private const REFERRER = 'strict-origin-when-cross-origin';

	private const TITLES = [
		'youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'rutube' => 'Rutube', 'vk_video' => 'VK Видео',
		'google_maps' => 'Google Maps', 'yandex_maps' => 'Яндекс Карты', 'osm' => 'OpenStreetMap',
	];

	private const YANDEX_HOSTS = ['yandex.ru', 'yandex.com', 'yandex.kz', 'yandex.by', 'yandex.uz'];
	private const YANDEX_KEYS = ['ll', 'z', 'pt', 'um', 'l', 'text', 'mode', 'ol', 'oid', 'spn', 'scroll', 'lang', 'source'];

	/** @var list<string> */
	private array $enabled;

	/** @var list<array> */
	private array $extra;

	/**
	 * @param list<string> $enabled enabled built-in providers
	 * @param list<array> $extra generic providers {id, title, kind, hosts, path_prefixes, allow, sandbox, referrerpolicy, aspect_ratio}
	 */
	public function __construct(array $enabled = self::BUILTIN, array $extra = [], private readonly bool $nocookie = true)
	{
		$this->enabled = array_values(array_intersect($enabled, self::BUILTIN));
		$this->extra = array_values(array_filter($extra, static fn ($p): bool => is_array($p) && is_string($p['id'] ?? null) && is_array($p['hosts'] ?? null)));
	}

	/** @return list<array{id:string, title:string, kind:string, builtin:bool}> */
	public function providers(): array
	{
		$out = [];
		foreach ($this->enabled as $id) {
			$out[] = ['id' => $id, 'title' => self::TITLES[$id], 'kind' => in_array($id, ['google_maps', 'yandex_maps', 'osm'], true) ? 'map' : 'video', 'builtin' => true];
		}
		foreach ($this->extra as $p) {
			$out[] = ['id' => (string) $p['id'], 'title' => (string) ($p['title'] ?? $p['id']), 'kind' => (string) ($p['kind'] ?? 'other'), 'builtin' => false];
		}
		return $out;
	}

	/** @return list<string> */
	public function providerIds(?string $kind = null): array
	{
		return array_values(array_map(static fn (array $p): string => $p['id'], array_filter($this->providers(), static fn (array $p): bool => $kind === null || $p['kind'] === $kind)));
	}

	/**
	 * Recognize an address of an allowed source.
	 *
	 * @return array{provider:string, kind:string, embed:string, open:string, allow:string, sandbox:string, referrerpolicy:string, thumbnail:?string, aspect:string, autoplay_param:?string}|null
	 */
	public function match(string $url): ?array
	{
		$url = trim($url);
		$p = parse_url($url);
		if (!is_array($p) || !isset($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['https', 'http'], true)
			|| preg_match('/[\x00-\x20\x7F"\'<>\\\\`]/', $url) === 1 || isset($p['user']) || isset($p['pass'])) {
			return null;
		}
		$host = strtolower($p['host']);
		$path = $p['path'] ?? '/';
		parse_str($p['query'] ?? '', $q);
		$fragment = (string) ($p['fragment'] ?? '');
		foreach ($this->enabled as $id) {
			$m = match ($id) {
				'youtube' => $this->youtube($host, $path, $q),
				'vimeo' => $this->vimeo($host, $path, $q),
				'rutube' => $this->rutube($host, $path, $q),
				'vk_video' => $this->vk($host, $path, $q),
				'google_maps' => $this->googleMaps($host, $path, $q, $url),
				'yandex_maps' => $this->yandexMaps($host, $path, $q),
				'osm' => $this->osm($host, $path, $q, $fragment, $url),
			};
			if ($m !== null) {
				return $m + ['provider' => $id];
			}
		}
		if (strtolower($p['scheme']) === 'https') {
			foreach ($this->extra as $e) {
				$hosts = array_map('strtolower', array_map('strval', (array) $e['hosts']));
				if (!in_array($host, $hosts, true)) {
					continue;
				}
				foreach ((array) ($e['path_prefixes'] ?? ['/']) as $prefix) {
					if (is_string($prefix) && str_starts_with($path, $prefix)) {
						$sandbox = implode(' ', array_values(array_intersect(preg_split('/\s+/', (string) ($e['sandbox'] ?? 'allow-scripts allow-same-origin')) ?: [], self::SANDBOX_TOKENS)));
						return [
							'provider' => (string) $e['id'],
							'kind' => (string) ($e['kind'] ?? 'other'),
							'embed' => $url,
							'open' => $url,
							'allow' => self::cleanAllow((string) ($e['allow'] ?? '')),
							'sandbox' => $sandbox,
							'referrerpolicy' => in_array($e['referrerpolicy'] ?? '', ['no-referrer', 'origin', 'strict-origin', 'strict-origin-when-cross-origin', 'same-origin'], true) ? $e['referrerpolicy'] : self::REFERRER,
							'thumbnail' => null,
							'aspect' => in_array($e['aspect_ratio'] ?? '', self::ASPECTS, true) ? $e['aspect_ratio'] : '16/9',
							'autoplay_param' => null,
						];
					}
				}
			}
		}
		return null;
	}

	/** Map embed from coordinates or an address (query) for a provider. */
	public function mapFromCoordinates(string $provider, ?float $lat, ?float $lng, int $zoom = 14, string $query = ''): ?array
	{
		if (!in_array($provider, $this->enabled, true)) {
			return null;
		}
		$zoom = max(1, min(19, $zoom));
		$hasCoords = $lat !== null && $lng !== null && abs($lat) <= 90 && abs($lng) <= 180;
		if (!$hasCoords && $query === '') {
			return null;
		}
		$c = $hasCoords ? self::num($lat) . ',' . self::num($lng) : '';
		$base = ['kind' => 'map', 'allow' => 'fullscreen', 'sandbox' => self::MAP_SANDBOX, 'referrerpolicy' => self::REFERRER, 'thumbnail' => null, 'aspect' => '4/3', 'autoplay_param' => null, 'provider' => $provider];
		switch ($provider) {
			case 'google_maps':
				$q = $hasCoords ? $c : $query;
				return $base + [
					'embed' => 'https://maps.google.com/maps?' . http_build_query(['q' => $q, 'z' => $zoom, 'output' => 'embed'], '', '&', PHP_QUERY_RFC3986),
					'open' => 'https://www.google.com/maps/search/?' . http_build_query(['api' => 1, 'query' => $q], '', '&', PHP_QUERY_RFC3986),
				];
			case 'yandex_maps':
				$params = $hasCoords
					? ['ll' => self::num($lng) . ',' . self::num($lat), 'z' => $zoom, 'pt' => self::num($lng) . ',' . self::num($lat) . ',pm2rdm']
					: ['text' => $query, 'z' => $zoom];
				$qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
				return $base + ['embed' => 'https://yandex.ru/map-widget/v1/?' . $qs, 'open' => 'https://yandex.ru/maps/?' . $qs];
			case 'osm':
				if (!$hasCoords) {
					return null;
				}
				$d = 360 / (2 ** $zoom);
				$bbox = implode(',', [self::num($lng - $d), self::num($lat - $d / 2), self::num($lng + $d), self::num($lat + $d / 2)]);
				return $base + [
					'embed' => 'https://www.openstreetmap.org/export/embed.html?' . http_build_query(['bbox' => $bbox, 'layer' => 'mapnik', 'marker' => $c], '', '&', PHP_QUERY_RFC3986),
					'open' => 'https://www.openstreetmap.org/?' . http_build_query(['mlat' => self::num($lat), 'mlon' => self::num($lng)], '', '&', PHP_QUERY_RFC3986) . '#map=' . $zoom . '/' . self::num($lat) . '/' . self::num($lng),
				];
		}
		return null;
	}

	/**
	 * <iframe> for a recognized source.
	 *
	 * @param array<string, mixed> $attrs extra attributes for the iframe (class, id…), already safe
	 */
	public function iframe(array $m, string $title, array $attrs = []): string
	{
		$a = [
			'src' => $m['embed'],
			'title' => $title,
			'loading' => 'lazy',
			'referrerpolicy' => $m['referrerpolicy'],
			'allow' => $m['allow'] !== '' ? $m['allow'] : null,
			'sandbox' => $m['sandbox'],   // "" — sandbox="" (every restriction), never no sandbox
			'allowfullscreen' => true,
		] + $attrs;
		return Html::el('iframe', $a);
	}

	/**
	 * Facade of a video: a link to the source page with a preview; embed.js replaces it with the
	 * player on click (autoplay). $poster — ready <img> markup or null.
	 */
	public function facade(array $m, string $title, string $label, ?string $poster): string
	{
		$src = $m['embed'];
		if ($m['autoplay_param'] !== null) {
			$src .= (str_contains($src, '?') ? '&' : '?') . $m['autoplay_param'];
		}
		if ($poster === null && $m['thumbnail'] !== null) {
			$poster = '<img class="trl-embed__poster" src="' . Html::attr($m['thumbnail']) . '" alt="" loading="lazy" decoding="async" width="480" height="360">';
		}
		$attrs = [
			'class' => 'trl-embed__facade',
			'href' => $m['open'],
			'aria-label' => $label,
			'data-trl-embed-src' => $src,
			'data-trl-embed-title' => $title,
			'data-trl-embed-allow' => $m['allow'],
			'data-trl-embed-sandbox' => $m['sandbox'],
			'data-trl-embed-referrerpolicy' => $m['referrerpolicy'],
		];
		$inner = ($poster ?? '<span class="trl-embed__placeholder"></span>')
			. '<span class="trl-embed__play">' . Icons::svg('play') . '</span>'
			. '<span class="trl-embed__title">' . Html::text($title) . '</span>';
		return Html::el('a', $attrs, $inner);
	}

	// ---------------------------------------------------------------- providers

	private function youtube(string $host, string $path, array $q): ?array
	{
		$hosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be', 'youtube-nocookie.com', 'www.youtube-nocookie.com'];
		if (!in_array($host, $hosts, true)) {
			return null;
		}
		$id = null;
		if ($host === 'youtu.be') {
			$id = trim($path, '/');
		} elseif ($path === '/watch') {
			$id = is_string($q['v'] ?? null) ? $q['v'] : null;
		} elseif (preg_match('#^/(embed|shorts|live|v)/([^/]+)#', $path, $mm) === 1) {
			$id = $mm[2];
		}
		if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) !== 1) {
			return null;
		}
		$params = ['rel' => '0'];
		$start = self::seconds($q['start'] ?? $q['t'] ?? null);
		if ($start > 0) {
			$params['start'] = (string) $start;
		}
		if (is_string($q['list'] ?? null) && preg_match('/^[A-Za-z0-9_-]{10,64}$/D', $q['list']) === 1) {
			$params['list'] = $q['list'];
		}
		$embedHost = $this->nocookie ? 'https://www.youtube-nocookie.com' : 'https://www.youtube.com';
		return [
			'kind' => 'video',
			'embed' => $embedHost . '/embed/' . $id . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
			'open' => 'https://www.youtube.com/watch?v=' . $id . ($start > 0 ? '&t=' . $start . 's' : ''),
			'allow' => 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share',
			'sandbox' => self::VIDEO_SANDBOX,
			// YouTube refuses to play without a Referer (error 153): never "no-referrer"
			'referrerpolicy' => self::REFERRER,
			'thumbnail' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
			'aspect' => str_starts_with($path, '/shorts/') ? '9/16' : '16/9',
			'autoplay_param' => 'autoplay=1',
		];
	}

	private function vimeo(string $host, string $path, array $q): ?array
	{
		if (!in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)) {
			return null;
		}
		$id = null;
		$hash = null;
		if ($host === 'player.vimeo.com') {
			if (preg_match('#^/video/(\d{1,12})/?$#', $path, $mm) === 1) {
				$id = $mm[1];
			}
			$hash = is_string($q['h'] ?? null) ? $q['h'] : null;
		} elseif (preg_match('#^/(?:channels/[\w-]+/|groups/[\w-]+/videos/|showcase/\d+/video/)?(\d{1,12})(?:/([0-9a-f]{6,20}))?/?$#', $path, $mm) === 1) {
			$id = $mm[1];
			$hash = $mm[2] ?? null;
		}
		if ($id === null) {
			return null;
		}
		$params = ['dnt' => '1'];
		if (is_string($hash) && preg_match('/^[0-9a-f]{6,20}$/D', $hash) === 1) {
			$params = ['h' => $hash] + $params;
		} else {
			$hash = null;
		}
		return [
			'kind' => 'video',
			'embed' => 'https://player.vimeo.com/video/' . $id . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
			'open' => 'https://vimeo.com/' . $id . ($hash !== null ? '/' . $hash : ''),
			'allow' => 'autoplay; fullscreen; picture-in-picture; clipboard-write; encrypted-media; web-share',
			'sandbox' => self::VIDEO_SANDBOX,
			'referrerpolicy' => self::REFERRER,
			'thumbnail' => null,
			'aspect' => '16/9',
			'autoplay_param' => 'autoplay=1',
		];
	}

	private function rutube(string $host, string $path, array $q): ?array
	{
		if (!in_array($host, ['rutube.ru', 'www.rutube.ru'], true)) {
			return null;
		}
		if (preg_match('#^/(?:video/(?:private/)?|shorts/|play/embed/)([0-9a-f]{32})/?$#', $path, $mm) !== 1) {
			return null;
		}
		$params = [];
		if (is_string($q['p'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $q['p']) === 1) {
			$params['p'] = $q['p'];
		}
		$qs = $params === [] ? '' : '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
		return [
			'kind' => 'video',
			'embed' => 'https://rutube.ru/play/embed/' . $mm[1] . $qs,
			'open' => 'https://rutube.ru/video/' . $mm[1] . '/' . $qs,
			'allow' => 'clipboard-write; autoplay; encrypted-media; fullscreen; picture-in-picture',
			'sandbox' => self::VIDEO_SANDBOX,
			'referrerpolicy' => self::REFERRER,
			'thumbnail' => null,
			'aspect' => str_starts_with($path, '/shorts/') ? '9/16' : '16/9',
			'autoplay_param' => 'autoplay=1',
		];
	}

	private function vk(string $host, string $path, array $q): ?array
	{
		if (!in_array($host, ['vk.com', 'www.vk.com', 'm.vk.com', 'vk.ru', 'vkvideo.ru', 'www.vkvideo.ru', 'm.vkvideo.ru'], true)) {
			return null;
		}
		$oid = null;
		$vid = null;
		if ($path === '/video_ext.php') {
			$oid = is_string($q['oid'] ?? null) ? $q['oid'] : null;
			$vid = is_string($q['id'] ?? null) ? $q['id'] : null;
		} elseif (preg_match('#^/(?:video|clip)(-?\d{1,20})_(\d{1,20})/?$#', $path, $mm) === 1) {
			[$oid, $vid] = [$mm[1], $mm[2]];
		} elseif (is_string($q['z'] ?? null) && preg_match('#^(?:video|clip)(-?\d{1,20})_(\d{1,20})#', $q['z'], $mm) === 1) {
			[$oid, $vid] = [$mm[1], $mm[2]];
		}
		if ($oid === null || $vid === null || preg_match('/^-?\d{1,20}$/D', $oid) !== 1 || preg_match('/^\d{1,20}$/D', $vid) !== 1) {
			return null;
		}
		$params = ['oid' => $oid, 'id' => $vid];
		if (is_string($q['hash'] ?? null) && preg_match('/^[0-9a-f]{6,40}$/D', $q['hash']) === 1) {
			$params['hash'] = $q['hash'];
		}
		return [
			'kind' => 'video',
			'embed' => 'https://vkvideo.ru/video_ext.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
			'open' => 'https://vkvideo.ru/video' . $oid . '_' . $vid,
			'allow' => 'autoplay; encrypted-media; fullscreen; picture-in-picture; screen-wake-lock',
			'sandbox' => self::VIDEO_SANDBOX,
			'referrerpolicy' => self::REFERRER,
			'thumbnail' => null,
			'aspect' => '16/9',
			'autoplay_param' => 'autoplay=1',
		];
	}

	private function googleMaps(string $host, string $path, array $q, string $url): ?array
	{
		if (!in_array($host, ['www.google.com', 'google.com', 'maps.google.com'], true)) {
			return null;
		}
		$ok = str_starts_with($path, '/maps/embed')
			|| (in_array($path, ['/maps', '/maps/'], true) && ($q['output'] ?? null) === 'embed');
		if (!$ok) {
			return null;
		}
		return [
			'kind' => 'map',
			'embed' => self::https($url),
			'open' => is_string($q['q'] ?? null) ? 'https://www.google.com/maps/search/?' . http_build_query(['api' => 1, 'query' => $q['q']], '', '&', PHP_QUERY_RFC3986) : 'https://www.google.com/maps',
			'allow' => 'fullscreen',
			'sandbox' => self::MAP_SANDBOX,
			'referrerpolicy' => self::REFERRER,
			'thumbnail' => null,
			'aspect' => '4/3',
			'autoplay_param' => null,
		];
	}

	private function yandexMaps(string $host, string $path, array $q): ?array
	{
		$bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
		if (!in_array($bare, self::YANDEX_HOSTS, true)) {
			return null;
		}
		if (!str_starts_with($path, '/map-widget/v1') && !preg_match('#^/maps(/\d+/[\w-]+)?/?$#', $path)) {
			return null;
		}
		$params = array_intersect_key($q, array_flip(self::YANDEX_KEYS));
		$params = array_filter($params, 'is_string');
		if ($params === []) {
			return null;
		}
		$qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
		return [
			'kind' => 'map',
			'embed' => 'https://' . $bare . '/map-widget/v1/?' . $qs,
			'open' => 'https://' . $bare . '/maps/?' . $qs,
			'allow' => 'fullscreen',
			'sandbox' => self::MAP_SANDBOX,
			'referrerpolicy' => self::REFERRER,
			'thumbnail' => null,
			'aspect' => '4/3',
			'autoplay_param' => null,
		];
	}

	private function osm(string $host, string $path, array $q, string $fragment, string $url): ?array
	{
		if (!in_array($host, ['www.openstreetmap.org', 'openstreetmap.org'], true)) {
			return null;
		}
		if ($path === '/export/embed.html') {
			if (!is_string($q['bbox'] ?? null) || preg_match('/^-?[\d.]+,-?[\d.]+,-?[\d.]+,-?[\d.]+$/D', $q['bbox']) !== 1) {
				return null;
			}
			$params = ['bbox' => $q['bbox'], 'layer' => is_string($q['layer'] ?? null) && preg_match('/^[a-z]+$/', $q['layer']) ? $q['layer'] : 'mapnik'];
			if (is_string($q['marker'] ?? null) && preg_match('/^-?[\d.]+,-?[\d.]+$/D', $q['marker']) === 1) {
				$params['marker'] = $q['marker'];
			}
			return [
				'kind' => 'map',
				'embed' => 'https://www.openstreetmap.org/export/embed.html?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986),
				'open' => 'https://www.openstreetmap.org/',
				'allow' => '',
				'sandbox' => self::MAP_SANDBOX,
				'referrerpolicy' => self::REFERRER,
				'thumbnail' => null,
				'aspect' => '4/3',
				'autoplay_param' => null,
			];
		}
		// https://www.openstreetmap.org/?mlat=..&mlon=..#map=15/7.88/98.39 or #map=…
		if (preg_match('#map=(\d{1,2})/(-?[\d.]+)/(-?[\d.]+)#', $fragment, $mm) === 1) {
			return $this->mapFromCoordinates('osm', (float) $mm[2], (float) $mm[3], (int) $mm[1]);
		}
		return null;
	}

	private static function seconds(mixed $v): int
	{
		if (!is_string($v) && !is_int($v)) {
			return 0;
		}
		$v = (string) $v;
		if (preg_match('/^\d{1,6}$/', $v) === 1) {
			return (int) $v;
		}
		if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $v, $m) === 1) {
			return ((int) ($m[1] ?? 0)) * 3600 + ((int) ($m[2] ?? 0)) * 60 + (int) ($m[3] ?? 0);
		}
		return 0;
	}

	private static function cleanAllow(string $allow): string
	{
		$features = ['autoplay', 'fullscreen', 'picture-in-picture', 'clipboard-write', 'encrypted-media', 'web-share', 'accelerometer', 'gyroscope', 'screen-wake-lock'];
		$out = [];
		foreach (explode(';', $allow) as $f) {
			$f = strtolower(trim($f));
			if (in_array($f, $features, true)) {
				$out[] = $f;
			}
		}
		return implode('; ', $out);
	}

	private static function https(string $url): string
	{
		return (string) preg_replace('#^http://#i', 'https://', $url);
	}

	private static function num(float $v): string
	{
		return rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
	}
}
