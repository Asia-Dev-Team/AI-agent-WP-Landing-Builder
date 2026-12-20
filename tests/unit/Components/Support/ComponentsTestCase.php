<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Components\Support;

use AsiaDevTeam\LandingBuilder\Components\ComponentsModule;
use AsiaDevTeam\LandingBuilder\Components\Kit;
use AsiaDevTeam\LandingBuilder\Components\Ops\TreeOps;
use AsiaDevTeam\LandingBuilder\Components\Render\ComponentsHead;
use AsiaDevTeam\LandingBuilder\Components\Tree\TreeValidator;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\BodyRendererInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\LandingStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResourceStoreInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Audit;
use AsiaDevTeam\LandingBuilder\Core\CoreModule;
use AsiaDevTeam\LandingBuilder\Core\Defaults;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Tx;

/**
 * Основа тестов модуля components: контейнер ядра + ComponentsModule (register и boot), хранилища
 * лендингов и общих объектов в памяти, помощники документа и рендера тела.
 */
abstract class ComponentsTestCase extends TestCase
{
	protected Container $c;

	protected FakeLandingStore $store;

	protected FakeResourceStore $resources;

	public const LANDING = 'lnd_01aaaaaaaaaaaaaaaaaaaaaaaa';
	public const LANDING2 = 'lnd_01bbbbbbbbbbbbbbbbbbbbbbbb';
	public const LANDING3 = 'lnd_01cccccccccccccccccccccccc';
	public const PROJECT = 'prj_01aaaaaaaaaaaaaaaaaaaaaaaa';
	public const PROJECT2 = 'prj_01bbbbbbbbbbbbbbbbbbbbbbbb';

	private mixed $previousWpdb = null;

	/** @var array<string, mixed> */
	private array $errorsCatalog = [];

	private string|false $previousErrorLog = false;

	private string $errorLogFile = '';

	protected function setUp(): void
	{
		parent::setUp();
		trl_tests_reset_wp_state();
		$this->previousWpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new \TrlCoreTestDb();
		self::resetStatics();
		$this->errorsCatalog = (new \ReflectionProperty(Errors::class, 'catalog'))->getValue();
		$this->errorLogFile = (string) tempnam(sys_get_temp_dir(), 'trl-components-');
		$this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
		$this->c = $this->container();
		$this->store = new FakeLandingStore($this->c->get(SchemaRegistry::class));
		$this->resources = new FakeResourceStore($this->c->get(SchemaRegistry::class));
		$this->c->instance(LandingStoreInterface::class, $this->store);
		$this->c->instance(ResourceStoreInterface::class, $this->resources);
		$this->registerNeighbours($this->c);
		$m = new ComponentsModule();
		$m->register($this->c);
		$m->boot($this->c);
		$GLOBALS['trl_test_wp']['attachments'] = [
			101 => ['url' => 'https://example.test/wp-content/uploads/a.jpg', 'width' => 1200, 'height' => 800, 'mime' => 'image/jpeg', 'alt' => 'Library alt'],
			102 => ['url' => 'https://example.test/wp-content/uploads/b.jpg', 'width' => 800, 'height' => 800, 'mime' => 'image/jpeg'],
			201 => ['url' => 'https://example.test/wp-content/uploads/v.mp4', 'mime' => 'video/mp4'],
			202 => ['url' => 'https://example.test/wp-content/uploads/v.vtt', 'mime' => 'text/vtt'],
		];
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(Errors::class, 'catalog'))->setValue(null, $this->errorsCatalog);
		self::resetStatics();
		ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
		$log = is_file($this->errorLogFile) ? (string) file_get_contents($this->errorLogFile) : '';
		if ($this->errorLogFile !== '' && is_file($this->errorLogFile)) {
			unlink($this->errorLogFile);
		}
		$GLOBALS['wpdb'] = $this->previousWpdb;
		trl_tests_reset_wp_state();
		parent::tearDown();
		self::assertSame('', $log, 'nothing in the PHP error log');
	}

	private static function resetStatics(): void
	{
		foreach ([[Tx::class, 'frames', []], [Tx::class, 'broken', false], [Audit::class, 'requestId', null]] as [$class, $prop, $value]) {
			if (property_exists($class, $prop)) {
				(new \ReflectionProperty($class, $prop))->setValue(null, $value);
			}
		}
	}

	/** Core services as in Plugin::boot() + CoreModule. */
	protected function container(): Container
	{
		$c = new Container();
		$c->instance(Container::class, $c);
		$c->set(SchemaRegistry::class, static fn (): SchemaRegistry => new SchemaRegistry());
		$c->set(Defaults::class, static fn (Container $c): Defaults => new Defaults($c->get(SchemaRegistry::class)));
		$c->set(Document::class, static fn (): Document => new Document());
		$c->set(Registry::class, static fn (): Registry => new Registry());
		$c->set(Routes::class, static fn (): Routes => new Routes());
		(new CoreModule())->register($c);
		return $c;
	}

	/** REST request with headers, query, JSON body, URL params. */
	protected static function request(string $method, array $urlParams = [], ?array $body = null, array $headers = [], array $query = []): \WP_REST_Request
	{
		$r = new \WP_REST_Request($method, '/ai-landing/v1/test');
		foreach ($headers as $k => $v) {
			$r->set_header($k, $v);
		}
		$r->set_query_params($query);
		$r->set_url_params($urlParams);
		if ($body !== null) {
			$r->set_header('Content-Type', $headers['Content-Type'] ?? 'application/json');
			$r->set_body((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		}
		return $r;
	}

	/** Hook for tests that register schemas of neighbour modules before ComponentsModule. */
	protected function registerNeighbours(Container $c): void
	{
	}

	protected function kit(): Kit
	{
		return $this->c->get(Kit::class);
	}

	protected function ops(): TreeOps
	{
		return $this->c->get(TreeOps::class);
	}

	protected function validator(): TreeValidator
	{
		return $this->c->get(TreeValidator::class);
	}

	/** Document of the declared sections with the given nodes under a page root. */
	protected function doc(array $nodes = [], ?array $rootChildren = null, array $extra = []): array
	{
		$doc = $this->c->get(Document::class)->skeleton();
		$root = ['id' => 'root', 'type' => 'page'];
		$rootChildren ??= array_values(array_map(static fn (array $n): string => $n['id'], array_filter($nodes, static fn (array $n): bool => ($n['parent'] ?? 'root') === 'root')));
		if ($rootChildren !== []) {
			$root['children'] = $rootChildren;
		}
		$map = ['root' => $root];
		foreach ($nodes as $n) {
			$map[$n['id']] = $n;
		}
		$doc['tree'] = ['root' => 'root', 'nodes' => $map];
		return $extra + $doc;
	}

	/** Body HTML of a document and the render context. @return array{0: string, 1: RenderContext} */
	protected function renderBody(array $doc, string $mode = RenderContext::API, string $publicUrl = ''): array
	{
		$state = new ComputedState($doc);
		$ctx = new RenderContext($state, new RenderOptions($mode, self::LANDING, self::PROJECT, null, $publicUrl), $this->c);
		$html = $this->c->get(BodyRendererInterface::class)->render($state, $ctx);
		return [$html, $ctx];
	}

	protected function headCss(RenderContext $ctx): string
	{
		$tags = (new ComponentsHead($this->kit()))->head($ctx->state, $ctx);
		return $tags === [] ? '' : (string) $tags[0]->content;
	}

	/** Issues of a level from a render context. @return list<array> */
	protected static function issues(RenderContext $ctx, string $level = 'error'): array
	{
		return array_values(array_filter($ctx->issues(), static fn (array $i): bool => ($i['level'] ?? '') === $level));
	}

	/** @param list<array> $errors @return list<string> "code@path" */
	protected static function codes(array $errors): array
	{
		return array_map(static fn (array $e): string => $e['code'] . '@' . ($e['path'] ?? ''), $errors);
	}

	protected function addLanding(string $id = self::LANDING, string $project = self::PROJECT, ?array $doc = null, int $revision = 3): void
	{
		$this->store->add($id, $project, $doc ?? $this->doc(), $revision);
	}
}
