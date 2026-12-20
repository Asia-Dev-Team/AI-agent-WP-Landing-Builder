<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Style\Support;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\MediaServiceInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Style\Assets\AssetStore;
use AsiaDevTeam\LandingBuilder\Style\Css\UrlPolicy;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontFaces;
use AsiaDevTeam\LandingBuilder\Style\Fonts\FontStore;
use AsiaDevTeam\LandingBuilder\Style\StyleModule;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Основа тестов модуля оформления: контейнер ядра + StyleModule, uploads во временной папке
 * (http://example.test/wp-content/uploads), медиатека — заглушка FakeMedia.
 */
abstract class StyleTestCase extends CoreTestCase
{
	public const UPLOADS_URL = 'http://example.test/wp-content/uploads';

	protected Container $c;

	protected string $uploads = '';

	protected FakeMedia $media;

	protected FakeResources $resources;

	/** @var list<string> sha256 of font files "referenced by versions" */
	protected array $versionShas = [];

	protected function setUp(): void
	{
		parent::setUp();
		update_option('home', 'http://example.test');
		update_option('siteurl', 'http://example.test');
		$this->c = $this->container();
		$this->uploads = self::tempDir();
		$this->resources = new FakeResources();
		$this->c->instance(ResourceStoreInterface::class, $this->resources);
		$this->media = self::registerStyle($this->c, $this->uploads);
		$this->c->set(FontStore::class, fn (Container $c): FontStore => new FontStore($this->resources, $c->get(FontFaces::class), $c->get(AssetStore::class), $c->get(Defaults::class), fn (string $sha): bool => in_array($sha, $this->versionShas, true)));
	}

	protected function tearDown(): void
	{
		if ($this->uploads !== '' && is_dir($this->uploads)) {
			self::rmdir($this->uploads);
		}
		parent::tearDown();
	}

	/** Register the module's REST controllers and act as the agent. */
	protected function routes(): void
	{
		foreach ($this->c->get(\AsiaDevTeam\LandingBuilder\Core\Registry::class)->all(\AsiaDevTeam\LandingBuilder\Core\Registry::CONTROLLERS) as $ctrl) {
			if (str_starts_with($ctrl::class, 'AsiaDevTeam\\LandingBuilder\\Style\\')) {
				$ctrl->register();
			}
		}
		trl_tests_set_user(new \WP_User(7, 'ai-agent', ['ai-agent'], []));
		$GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = true;
	}

	/** A request to a route of the module, as the REST server would run it. */
	protected function dispatch(string $method, string $path, array $headers = [], array $query = [], array|string|null $body = null, ?\WP_REST_Request $request = null): \WP_REST_Response
	{
		$match = $this->c->get(Routes::class)->match($method, $path);
		self::assertNotNull($match, "route {$method} {$path}");
		[$route, $params] = $match;
		$r = $request ?? new \WP_REST_Request($method, '/' . Controller::NS . $path);
		$r->set_url_params($params);
		$r->set_query_params($query);
		foreach ($headers as $k => $v) {
			$r->set_header($k, $v);
		}
		if ($body !== null) {
			if (!isset($headers['Content-Type'])) {
				$r->set_header('Content-Type', 'application/json');
			}
			$r->set_body(is_string($body) ? $body : (string) json_encode($body));
		}
		$allowed = ($route['permission'])($r);
		if ($allowed !== true) {
			return rest_convert_error_to_response($allowed);
		}
		$res = ($route['callback'])($r);
		return $res instanceof \WP_Error ? rest_convert_error_to_response($res) : rest_ensure_response($res);
	}

	public static function tempDir(): string
	{
		$dir = sys_get_temp_dir() . '/trl-style-' . bin2hex(random_bytes(6));
		mkdir($dir, 0755, true);
		return $dir;
	}

	/** StyleModule in a core container, uploads in $dir, FakeMedia as the media service. */
	public static function registerStyle(Container $c, string $dir): FakeMedia
	{
		(new StyleModule())->register($c);
		$c->set(UrlPolicy::class, static fn (): UrlPolicy => new UrlPolicy(self::UPLOADS_URL));
		$c->set(AssetStore::class, static fn (): AssetStore => new AssetStore($dir, self::UPLOADS_URL));
		$media = new FakeMedia();
		$c->instance(MediaServiceInterface::class, $media);
		return $media;
	}

	protected function ctx(array $doc, string $mode = RenderContext::API, ?array $snapshot = null, string $publicUrl = ''): RenderContext
	{
		$state = new ComputedState($doc);
		return new RenderContext($state, new RenderOptions($mode, 'lnd_test', 'prj_test', null, $publicUrl, $snapshot === null ? 'working' : 'version', [], null, $snapshot), $this->c);
	}

	public static function rmdir(string $dir): void
	{
		foreach (scandir($dir) ?: [] as $f) {
			if ($f === '.' || $f === '..') {
				continue;
			}
			$p = $dir . '/' . $f;
			is_dir($p) ? self::rmdir($p) : unlink($p);
		}
		rmdir($dir);
	}

	/** Minimal valid WOFF 1.0 file (optionally with an fvar table — a variable font). */
	public static function woff(bool $variable = false, string $flavor = "\x00\x01\x00\x00", int $fvarPad = 200): string
	{
		$tables = ['head' => [str_repeat("\x01", 54), false]];
		if ($variable) {
			$fvar = pack('nnnnnnnn', 1, 0, 16, 2, 1, 20, 0, 4) . pack('a4NNNnn', 'wght', 100 << 16, 400 << 16, 900 << 16, 0, 256) . str_repeat("\0", $fvarPad);
			$tables['fvar'] = [$fvar, true];
		}
		$n = count($tables);
		$dirEnd = 44 + 20 * $n;
		$offset = $dirEnd;
		$dir = '';
		$data = '';
		foreach ($tables as $tag => [$orig, $compress]) {
			$stored = $compress ? (string) gzcompress($orig) : $orig;
			if (strlen($stored) >= strlen($orig)) {
				$stored = $orig;
			}
			$dir .= pack('a4NNNN', $tag, $offset, strlen($stored), strlen($orig), 0);
			$pad = (4 - strlen($stored) % 4) % 4;
			$data .= $stored . str_repeat("\0", $pad);
			$offset += strlen($stored) + $pad;
		}
		$len = $dirEnd + strlen($data);
		return pack('a4a4NnnNnnNNNNN', 'wOFF', $flavor, $len, $n, 0, 1000, 1, 0, 0, 0, 0, 0, 0) . $dir . $data;
	}

	/** Minimal WOFF 2.0 file: a table directory and an opaque compressed block. */
	public static function woff2(bool $variable = false, string $salt = ''): string
	{
		$idx = [0, 1, 2, 3, 4, 5, 6, 7];
		if ($variable) {
			$idx[] = 47;
		}
		$dir = '';
		foreach ($idx as $i) {
			$dir .= chr($i) . self::base128(100 + $i);
		}
		$compressed = str_repeat("\x2A", 64) . $salt;
		$len = 48 + strlen($dir) + strlen($compressed);
		return pack('a4a4NnnNNnnNNNNN', 'wOF2', "\x00\x01\x00\x00", $len, count($idx), 0, 2000, strlen($compressed), 1, 0, 0, 0, 0, 0, 0) . $dir . $compressed;
	}

	private static function base128(int $v): string
	{
		$bytes = [];
		do {
			array_unshift($bytes, $v & 0x7F);
			$v >>= 7;
		} while ($v > 0);
		$out = '';
		foreach ($bytes as $k => $b) {
			$out .= chr($k < count($bytes) - 1 ? $b | 0x80 : $b);
		}
		return $out;
	}
}
