<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Render;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Core\Contracts\BodyRendererInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\HeadContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ResolverInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ScriptContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\StyleCompilerInterface;
use AsiaDevTeam\LandingBuilder\Core\Contracts\ValidatorContributorInterface;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\Registry;
use AsiaDevTeam\LandingBuilder\Core\Render\ComputedState;
use AsiaDevTeam\LandingBuilder\Core\Render\HeadTag;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\Pipeline;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderOptions;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderResult;
use AsiaDevTeam\LandingBuilder\Core\Render\ResolveContext;
use AsiaDevTeam\LandingBuilder\Core\Render\StyleResult;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Конвейер страницы на заглушках модулей в контейнере: порядок resolve → body → style → head → scripts → page,
 * де-дупликация <head> по ключу с предупреждением (встроенный viewport заменяется молча), заголовки ответа и места
 * body-start / body-end участников, работа без модулей, проверка (validate).
 */
#[CoversClass(Pipeline::class)]
#[CoversClass(RenderContext::class)]
#[CoversClass(RenderResult::class)]
#[CoversClass(ComputedState::class)]
final class PipelineTest extends CoreTestCase
{
    private const VIEWPORT = '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';

    /** @var list<string> */
    private array $log = [];

    private Container $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = [];
        $this->c = new Container();
        $this->c->instance(Container::class, $this->c);
        $doc = new Document();
        $doc->section('meta', ['type' => 'object'], ['lang' => 'ru'], 'data', 'Meta.');
        $doc->section('tree', ['type' => 'object'], ['root' => null, 'nodes' => []], 'components', 'Tree.');
        $this->c->instance(Document::class, $doc);
        $this->c->instance(Registry::class, new Registry());
        $this->c->set(Pipeline::class, static fn (Container $c): Pipeline => new Pipeline($c));
    }

    private function pipeline(): Pipeline
    {
        return $this->c->get(Pipeline::class);
    }

    private function registry(): Registry
    {
        return $this->c->get(Registry::class);
    }

    /** @param list<HeadTag> $tags */
    private function head(string $name, array $tags): HeadContributorInterface
    {
        $log = &$this->log;
        return new class ($name, $tags, $log) implements HeadContributorInterface {
            public function __construct(private string $name, private array $tags, private array &$log)
            {
            }

            public function head(ComputedState $state, RenderContext $ctx): array
            {
                $this->log[] = 'head:' . $this->name;
                return $this->tags;
            }
        };
    }

    public function testWithoutModulesRendersAnEmptyPage(): void
    {
        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION, 'meta' => ['lang' => 'en']], new RenderOptions());
        self::assertSame('', $r->body);
        self::assertSame('', $r->css);
        self::assertSame(['meta:name=viewport'], array_map(static fn (HeadTag $t): ?string => $t->key, $r->head), 'без модулей в <head> — только viewport конвейера');
        self::assertSame(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1, viewport-fit=cover'], $r->head[0]->attrs);
        self::assertSame(5, $r->head[0]->order);
        self::assertSame([], $r->scripts);
        self::assertSame([], $r->issues);
        self::assertSame([], $r->dependencies);
        self::assertSame(['format_version' => TRL_FORMAT_VERSION, 'meta' => ['lang' => 'en'], 'tree' => ['root' => null, 'nodes' => []]], $r->state->doc, 'документ приведён к формату, разделы дополнены');
        self::assertStringStartsWith("<!DOCTYPE html>\n<html lang=\"en\" dir=\"ltr\">", $r->html);
        self::assertStringContainsString('<body class="trl-page trl-l-draft">', $r->html);
        self::assertSame(self::VIEWPORT, $r->headHtml());
        self::assertStringContainsString("<meta charset=\"utf-8\">\n" . self::VIEWPORT . "\n</head>", $r->html);
        self::assertSame([], $r->jsonld());
    }

    public function testNewerDocumentFormatIsRejected(): void
    {
        $this->expectException(TrlException::class);
        $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION + 1], new RenderOptions());
    }

    public function testStagesRunInOrderAndShareTheComputedState(): void
    {
        $log = &$this->log;
        $now = new \DateTimeImmutable('2026-12-19 10:00:00', new \DateTimeZone('UTC'));
        $seenCtx = null;
        $this->c->instance(ResolverInterface::class, new class ($log, $seenCtx) implements ResolverInterface {
            public function __construct(private array &$log, public ?ResolveContext &$seen)
            {
            }

            public function resolve(array $document, ResolveContext $ctx): ComputedState
            {
                $this->log[] = 'resolve';
                $this->seen = $ctx;
                $document['meta']['title'] = 'Resolved';
                return new ComputedState($document, ['/meta/title' => ['level' => 'project', 'id' => 'prj_1']],
                    [['type' => 'resource', 'id' => 'res_1', 'revision' => 3, 'context' => '/tree']],
                    [Issues::info('trl_resolved', 'Resolved.')]);
            }
        });
        $this->c->instance(BodyRendererInterface::class, new class ($log) implements BodyRendererInterface {
            public function __construct(private array &$log)
            {
            }

            public function render(ComputedState $state, RenderContext $ctx): string
            {
                $this->log[] = 'body';
                $ctx->addDependency('media', 'med_1', null, '/tree/nodes/hero');
                $ctx->addDependency('resource', 'res_1', 3, '/tree');
                $ctx->put('lcp', 'med_1');
                return '<main>' . $ctx->renderChildren('root') . '</main>';
            }

            public function renderNode(string $nodeId, RenderContext $ctx): string
            {
                return '<section id="' . $nodeId . '">' . esc_html((string) ($ctx->node($nodeId)['text'] ?? '')) . '</section>';
            }
        });
        $this->c->instance(StyleCompilerInterface::class, new class ($log) implements StyleCompilerInterface {
            public function __construct(private array &$log)
            {
            }

            public function compile(ComputedState $state, RenderContext $ctx): StyleResult
            {
                $this->log[] = 'style:lcp=' . $ctx->get('lcp');
                return new StyleResult('.a{b:c}', [HeadTag::link('preload', '/f.woff2', ['as' => 'font'], 'font:f', 20)], [Issues::warning('trl_style_w', 'W.')]);
            }
        });
        $this->registry()->add(Registry::HEAD, $this->head('seo', [HeadTag::title('T')]));
        $this->registry()->add(Registry::HEAD, new \stdClass()); // не реализует контракт — пропускается
        $this->registry()->add(Registry::SCRIPTS, new class ($log) implements ScriptContributorInterface {
            public function __construct(private array &$log)
            {
            }

            public function scripts(ComputedState $state, RenderContext $ctx): void
            {
                $this->log[] = 'scripts';
                $ctx->useScript('events', ['analytics' => ['test' => $ctx->isPreview()]]);
                $ctx->useScript('events', ['analytics' => ['ga' => 'G-1']]);
            }
        });

        $doc = ['format_version' => TRL_FORMAT_VERSION, 'tree' => ['root' => 'root', 'nodes' => [
            'root' => ['id' => 'root', 'children' => ['a', 'missing', 7, 'b']],
            'a' => ['id' => 'a', 'text' => 'A<'],
            'b' => ['id' => 'b', 'text' => 'B'],
        ]]];
        $opts = new RenderOptions(RenderContext::PREVIEW, 'lnd_1', 'prj_1', null, 'https://e.test/x', ResolveContext::VERSION, ['res_1' => 3], $now);
        $r = $this->pipeline()->render($doc, $opts);

        self::assertSame(['resolve', 'body', 'style:lcp=med_1', 'head:seo', 'scripts'], $this->log);
        self::assertSame(['lnd_1', 'prj_1', ResolveContext::VERSION, ['res_1' => 3], $now], [$seenCtx->landingId, $seenCtx->projectId, $seenCtx->mode, $seenCtx->pins, $seenCtx->now()]);
        self::assertSame('<main><section id="a">A&lt;</section><section id="b">B</section></main>', $r->body, 'дети — по порядку, несуществующие пропущены');
        self::assertSame('Resolved', $r->state->doc['meta']['title']);
        self::assertSame(['/meta/title' => ['level' => 'project', 'id' => 'prj_1']], $r->state->sources);
        self::assertSame('.a{b:c}', $r->css);
        self::assertSame(['events' => ['analytics' => ['test' => true, 'ga' => 'G-1']]], $r->scripts, 'конфиг модуля сливается');
        self::assertSame([
            ['type' => 'resource', 'id' => 'res_1', 'revision' => 3, 'context' => '/tree'],
            ['type' => 'media', 'id' => 'med_1', 'revision' => null, 'context' => '/tree/nodes/hero'],
        ], $r->dependencies, 'зависимости без повторов');
        self::assertSame(['trl_resolved', 'trl_style_w'], array_column($r->issues, 'code'));
        self::assertSame(['meta:name=viewport', 'title', 'font:f'], array_map(static fn (HeadTag $t): ?string => $t->key, $r->head), 'порядок по order: viewport 5, title 10, font 20');
        self::assertStringContainsString(self::VIEWPORT . "\n<title>T</title>\n<link rel=\"preload\" href=\"/f.woff2\" as=\"font\">\n<style id=\"trl-css\">.a{b:c}</style>", $r->html);
        self::assertStringContainsString('id="trl-config">{"mode":"preview","landing":"lnd_1","project":"prj_1","version":null,"modules":{"events"', $r->html, 'the project of the page: events.js keeps consent per project (trl_consent:<project>)');
        self::assertSame(self::VIEWPORT . "\n<title>T</title>\n<link rel=\"preload\" href=\"/f.woff2\" as=\"font\">", $r->headHtml());
    }

    public function testHeadIsDeduplicatedByKeyLaterWinsWithWarning(): void
    {
        $this->registry()->add(Registry::HEAD, $this->head('first', [
            HeadTag::title('First'),
            HeadTag::meta('description', 'D1'),
            new HeadTag('meta', ['name' => 'free', 'content' => '1']),
            HeadTag::jsonld(['@type' => 'Organization'], 'jsonld:org'),
        ]));
        $this->registry()->add(Registry::HEAD, $this->head('second', [
            HeadTag::title('Second'),
            HeadTag::meta('DESCRIPTION', 'D2'),
            new HeadTag('meta', ['name' => 'free', 'content' => '2']),
            HeadTag::jsonld(['@type' => 'WebPage'], 'jsonld:page'),
        ]));
        $this->c->instance(StyleCompilerInterface::class, new class implements StyleCompilerInterface {
            public function compile(ComputedState $state, RenderContext $ctx): StyleResult
            {
                return new StyleResult('', [HeadTag::title('From style')]);
            }
        });

        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        $titles = array_values(array_filter($r->head, static fn (HeadTag $t): bool => $t->tag === 'title'));
        self::assertCount(1, $titles);
        self::assertSame('From style', $titles[0]->content, 'стиль идёт после участников <head> и побеждает');
        $descr = array_values(array_filter($r->head, static fn (HeadTag $t): bool => $t->key === 'meta:name=description'));
        self::assertSame(['D2'], array_map(static fn (HeadTag $t): string => $t->attrs['content'], $descr), 'ключ без учёта регистра имени');
        self::assertCount(2, array_filter($r->head, static fn (HeadTag $t): bool => $t->key === null), 'теги без ключа не схлопываются');
        self::assertSame([['@type' => 'Organization'], ['@type' => 'WebPage']], $r->jsonld());

        $warnings = array_values(array_filter($r->issues, static fn (array $i): bool => $i['code'] === 'trl_duplicate_head_tag'));
        self::assertCount(3, $warnings, 'title дважды + description');
        self::assertSame(Issues::WARNING, $warnings[0]['level']);
        self::assertFalse($warnings[0]['blocking']);
        self::assertSame('/seo', $warnings[0]['path']);
        self::assertStringContainsString('title', $warnings[0]['message']);
        self::assertSame(1, substr_count($r->html, '<title>'));
        self::assertSame(1, substr_count(strtolower($r->html), 'name="description"'), 'остался один (name="DESCRIPTION" второго участника)');
    }

    public function testHeadIsSortedByOrderStably(): void
    {
        $this->registry()->add(Registry::HEAD, $this->head('a', [
            new HeadTag('meta', ['name' => 'n1'], null, null, 50),
            new HeadTag('meta', ['name' => 'k1'], null, 'k1', 50),
            new HeadTag('meta', ['name' => 'last'], null, 'last', 99),
            new HeadTag('meta', ['name' => 'first'], null, null, 1),
            new HeadTag('meta', ['name' => 'k2'], null, 'k2', 50),
        ]));
        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        self::assertSame(['first', 'viewport', 'k1', 'k2', 'n1', 'last'], array_map(static fn (HeadTag $t): string => $t->attrs['name'], $r->head),
            'viewport конвейера — order 5; при равном order — сначала теги с ключом, потом без (как собирает dedupe)');
    }

    public function testValidateCollectsIssuesOfAllModulesWithoutChangingData(): void
    {
        $this->c->instance(StyleCompilerInterface::class, new class implements StyleCompilerInterface {
            public function compile(ComputedState $state, RenderContext $ctx): StyleResult
            {
                return new StyleResult('', [], [Issues::info('trl_style_i', 'I.')]);
            }
        });
        $this->registry()->add(Registry::VALIDATORS, new class implements ValidatorContributorInterface {
            public function validate(ComputedState $state, RenderContext $ctx): array
            {
                return [Issues::warning('trl_seo_short', 'Short.', '/seo/title'), Issues::error('trl_link_broken', 'Broken.', '/links/0', 'lnk_1')];
            }
        });
        $this->registry()->add(Registry::VALIDATORS, new \stdClass());
        $doc = ['format_version' => TRL_FORMAT_VERSION, 'meta' => ['lang' => 'en']];
        $v = $this->pipeline()->validate($doc, new RenderOptions());
        self::assertSame(['trl_style_i', 'trl_seo_short', 'trl_link_broken'], array_column($v['issues'], 'code'));
        self::assertTrue($v['blocking']);
        self::assertSame(['trl_link_broken'], array_column($v['grouped']['errors'], 'code'));
        self::assertSame(['trl_seo_short'], array_column($v['grouped']['warnings'], 'code'));
        self::assertSame(['trl_style_i'], array_column($v['grouped']['info'], 'code'));
        self::assertInstanceOf(RenderResult::class, $v['result']);

        $ok = (new Pipeline($this->c))->validate(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        self::assertTrue($ok['blocking'], 'тот же валидатор — снова ошибка');
        $this->c->instance(Registry::class, new Registry());
        $clean = (new Pipeline($this->c))->validate(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        self::assertFalse($clean['blocking']);
        self::assertSame(['errors' => [], 'warnings' => [], 'info' => [['level' => 'info', 'code' => 'trl_style_i', 'message' => 'I.', 'path' => null, 'entity_id' => null, 'blocking' => false]]], $clean['grouped']);
    }

    public function testRenderContextHelpers(): void
    {
        $state = new ComputedState(['tree' => ['root' => 'r', 'nodes' => ['r' => ['id' => 'r', 'children' => ['x']], 'x' => ['id' => 'x']]], 'seo' => ['t' => 1]]);
        $ctx = new RenderContext($state, new RenderOptions(RenderContext::PUBLIC), $this->c);
        self::assertSame('public', $ctx->mode());
        self::assertFalse($ctx->isPreview());
        self::assertSame('r', $state->rootId());
        self::assertNull((new ComputedState(['tree' => ['root' => 5]]))->rootId());
        self::assertSame(['t' => 1], $state->section('seo'));
        self::assertNull($state->section('nope'));
        self::assertSame([['id' => 'x']], $ctx->children('r'));
        self::assertSame([], $ctx->children('x'));
        self::assertNull($ctx->node('nope'));
        self::assertSame('', $ctx->renderNode('x'), 'без модуля компонентов — пусто');
        self::assertSame('', $ctx->renderChildren('r'));
        self::assertTrue($ctx->hasService(Document::class));
        self::assertFalse($ctx->hasService('nope'));
        self::assertInstanceOf(Document::class, $ctx->service(Document::class));
        self::assertSame('d', $ctx->get('missing', 'd'));
        $ctx->put('k', null);
        self::assertSame('d', $ctx->get('k', 'd'), 'null — как отсутствие');

        foreach (['Events', 'a/b', '1x', '', 'x_y'] as $bad) {
            try {
                $ctx->useScript($bad);
                self::fail("useScript('{$bad}') must fail");
            } catch (\InvalidArgumentException) {
                self::assertSame([], $ctx->scripts());
            }
        }
    }

    // ---------------------------------------------------------------- viewport конвейера

    public function testViewportCanBeReplacedByKeyWithoutDuplicate(): void
    {
        $this->registry()->add(Registry::HEAD, $this->head('style', [HeadTag::meta('viewport', 'width=1200'), HeadTag::title('T')]));
        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        $vp = array_values(array_filter($r->head, static fn (HeadTag $t): bool => $t->key === 'meta:name=viewport'));
        self::assertCount(1, $vp);
        self::assertSame('width=1200', $vp[0]->attrs['content'], 'участник заменил viewport конвейера');
        self::assertSame(1, substr_count($r->html, 'name="viewport"'), 'в HTML один viewport');
        self::assertStringNotContainsString('viewport-fit=cover', $r->html);
    }

    public function testReplacingBuiltInViewportIsNotReportedAsDuplicate(): void
    {
        $this->registry()->add(Registry::HEAD, $this->head('style', [HeadTag::meta('viewport', 'width=1200')]));
        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        self::assertSame([], array_column($r->issues, 'code'), 'встроенное значение заменяется молча');
    }

    public function testSecondViewportOfContributorsIsARealDuplicate(): void
    {
        $this->registry()->add(Registry::HEAD, $this->head('a', [HeadTag::meta('viewport', 'width=1200')]));
        $this->registry()->add(Registry::HEAD, $this->head('b', [HeadTag::meta('viewport', 'width=device-width')]));
        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION], new RenderOptions());
        self::assertSame(['trl_duplicate_head_tag'], array_column($r->issues, 'code'), 'два участника с одним ключом — предупреждение (одно)');
        self::assertSame(1, substr_count($r->html, 'name="viewport"'));
        self::assertStringContainsString('content="width=device-width"', $r->html, 'побеждает поздний');
    }

    // ---------------------------------------------------------------- заголовки ответа и места в <body>

    public function testHeadersAndBodySlotsOfContributorsReachTheResult(): void
    {
        $this->c->instance(BodyRendererInterface::class, new class implements BodyRendererInterface {
            public function render(ComputedState $state, RenderContext $ctx): string
            {
                $ctx->bodyStart('<a class="skip" href="#main">Skip</a>', 10, 'skip');
                return '<main id="main"></main>';
            }

            public function renderNode(string $nodeId, RenderContext $ctx): string
            {
                return '';
            }
        });
        $this->registry()->add(Registry::HEAD, new class implements HeadContributorInterface {
            public function head(ComputedState $state, RenderContext $ctx): array
            {
                $ctx->header('X-Robots-Tag', 'noindex');
                return [HeadTag::meta('robots', 'noindex')];
            }
        });
        $this->registry()->add(Registry::SCRIPTS, new class implements ScriptContributorInterface {
            public function scripts(ComputedState $state, RenderContext $ctx): void
            {
                $ctx->header('Link', '</a.avif>; rel=preload; as=image');
                $ctx->bodyEnd('<div id="consent"></div>');
            }
        });
        $r = $this->pipeline()->render(['format_version' => TRL_FORMAT_VERSION], new RenderOptions(RenderContext::PUBLIC, 'lnd_1'));
        self::assertSame(['x-robots-tag' => 'noindex', 'link' => '</a.avif>; rel=preload; as=image'], $r->headers, 'RenderResult::$headers — заголовки страницы');
        self::assertStringContainsString("<body class=\"trl-page trl-l-lnd_1\">\n<a class=\"skip\" href=\"#main\">Skip</a>\n<main id=\"main\"></main>\n<div id=\"consent\"></div>\n</body>", $r->html);
        self::assertSame([], (new RenderResult('', '', [], '', [], new ComputedState([]), [], []))->headers, 'по умолчанию — без заголовков');
    }

    // ---------------------------------------------------------------- validate() и общий контекст

    public function testValidatorsGetTheContextOfTheRender(): void
    {
        $this->c->instance(BodyRendererInterface::class, new class implements BodyRendererInterface {
            public function render(ComputedState $state, RenderContext $ctx): string
            {
                $ctx->put('anchors', ['hero', 'hero', 'faq']);
                $ctx->addIssue(Issues::info('trl_body_i', 'Body.'));
                return '<main></main>';
            }

            public function renderNode(string $nodeId, RenderContext $ctx): string
            {
                return '';
            }
        });
        $seen = new \ArrayObject();
        $this->registry()->add(Registry::VALIDATORS, new class ($seen) implements ValidatorContributorInterface {
            public function __construct(private \ArrayObject $seen)
            {
            }

            public function validate(ComputedState $state, RenderContext $ctx): array
            {
                $this->seen['ctx'] = $ctx;
                $this->seen['state'] = $state;
                $anchors = (array) $ctx->get('anchors', []);
                $ctx->addIssue(Issues::warning('trl_added_to_ctx', 'Added.'));
                return count($anchors) !== count(array_unique($anchors))
                    ? [Issues::error('trl_anchor_duplicate', 'Duplicate anchor.', '/tree')]
                    : [];
            }
        });
        $opts = new RenderOptions(RenderContext::PREVIEW, 'lnd_1');
        $v = $this->pipeline()->validate(['format_version' => TRL_FORMAT_VERSION], $opts);

        self::assertSame(['trl_body_i', 'trl_added_to_ctx', 'trl_anchor_duplicate'], array_column($v['issues'], 'code'),
            'замечания контекста (рендер + добавленные валидатором через addIssue) и возвращённые — без повторов');
        self::assertTrue($v['blocking'], 'валидатор увидел put() из рендера');
        self::assertSame($opts, $seen['ctx']->options, 'тот же контекст: те же параметры рендера');
        self::assertSame($v['result']->state, $seen['state']);
        self::assertSame(['hero', 'hero', 'faq'], $seen['ctx']->get('anchors'));
        self::assertSame(['trl_body_i'], array_column($v['result']->issues, 'code'), 'результат рендера — замечания на момент рендера');
    }

    // ---------------------------------------------------------------- RenderContext: дерево

    /** Рендерер, который выводит узел и его детей через контекст (как модуль компонентов). */
    private function treeRenderer(): BodyRendererInterface
    {
        return new class implements BodyRendererInterface {
            public int $calls = 0;

            public function render(ComputedState $state, RenderContext $ctx): string
            {
                return $ctx->renderNode((string) $state->rootId());
            }

            public function renderNode(string $nodeId, RenderContext $ctx): string
            {
                if (++$this->calls > 100) {
                    throw new \LogicException('runaway recursion');
                }
                return '<' . $nodeId . '>' . $ctx->renderChildren($nodeId) . '</' . $nodeId . '>';
            }
        };
    }

    private function treeCtx(array $nodes, string $root = 'r'): RenderContext
    {
        $this->c->instance(BodyRendererInterface::class, $this->treeRenderer());
        return new RenderContext(new ComputedState(['tree' => ['root' => $root, 'nodes' => $nodes]]), new RenderOptions(), $this->c);
    }

    public function testCycleInTreeIsCutWithBlockingIssue(): void
    {
        $ctx = $this->treeCtx([
            'r' => ['children' => ['a']],
            'a' => ['children' => ['b']],
            'b' => ['children' => ['a', 'c']],
            'c' => [],
        ]);
        self::assertSame('<r><a><b><c></c></b></a></r>', $ctx->renderNode('r'), 'повторный вход в «a» — пустая строка, остальное выводится');
        $cycles = array_values(array_filter($ctx->issues(), static fn (array $i): bool => $i['code'] === 'trl_tree_cycle'));
        self::assertCount(1, $cycles);
        self::assertSame(Issues::ERROR, $cycles[0]['level']);
        self::assertTrue($cycles[0]['blocking']);
        self::assertSame('/tree/nodes/a', $cycles[0]['path']);
        self::assertStringContainsString('a', $cycles[0]['message']);
    }

    public function testSelfReferenceIsACycle(): void
    {
        $ctx = $this->treeCtx(['r' => ['children' => ['r', 'x']], 'x' => []]);
        self::assertSame('<r><x></x></r>', $ctx->renderNode('r'));
        self::assertSame(['trl_tree_cycle'], array_column($ctx->issues(), 'code'));
        self::assertSame('/tree/nodes/r', $ctx->issues()[0]['path']);
    }

    public function testSharedNodeWithoutCycleRendersEveryTime(): void
    {
        $ctx = $this->treeCtx([
            'r' => ['children' => ['x', 'y', 'x']],
            'x' => ['children' => ['z']],
            'y' => ['children' => ['z']],
            'z' => [],
        ]);
        self::assertSame('<r><x><z></z></x><y><z></z></y><x><z></z></x></r>', $ctx->renderNode('r'), 'общий узел и повтор среди соседей — не цикл');
        self::assertSame([], $ctx->issues());
    }

    public function testCycleGuardIsReleasedWhenRendererThrows(): void
    {
        $this->c->instance(BodyRendererInterface::class, new class implements BodyRendererInterface {
            public bool $fail = true;

            public function render(ComputedState $state, RenderContext $ctx): string
            {
                return '';
            }

            public function renderNode(string $nodeId, RenderContext $ctx): string
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new \RuntimeException('component failed');
                }
                return '<' . $nodeId . '>';
            }
        });
        $ctx = new RenderContext(new ComputedState(['tree' => ['root' => 'a', 'nodes' => ['a' => []]]]), new RenderOptions(), $this->c);
        try {
            $ctx->renderNode('a');
            self::fail('exception expected');
        } catch (\RuntimeException) {
        }
        self::assertSame('<a>', $ctx->renderNode('a'), 'после исключения узел не считается «в работе»');
        self::assertSame([], $ctx->issues());
    }

    public function testRenderChildrenUsesIdsFromChildrenList(): void
    {
        $ctx = $this->treeCtx([
            'r' => ['id' => 'r', 'children' => ['k1', 'gone', ['k2'], null, 'k2']],
            'k1' => ['id' => 'other'],
            'k2' => ['id' => 'k1'],
        ]);
        self::assertSame('<k1></k1><k2></k2>', $ctx->renderChildren('r'), 'ID — из списка children (ключ узла), не из поля id; не строки и несуществующие пропущены');
        self::assertSame('', $ctx->renderChildren('nope'), 'нет узла — пусто');
        self::assertSame('', $ctx->renderChildren('k1'), 'нет children — пусто');
    }

    // ---------------------------------------------------------------- RenderContext: слияние конфигов скриптов

    public function testUseScriptConcatenatesListsAndMergesMapsRecursively(): void
    {
        $ctx = new RenderContext(new ComputedState([]), new RenderOptions(), $this->c);
        $ctx->useScript('components', ['sliders' => [['id' => 's1', 'autoplay' => true]], 'opts' => ['lazy' => true, 'deep' => ['a' => 1]]]);
        $ctx->useScript('components', ['sliders' => [['id' => 's2']], 'opts' => ['deep' => ['b' => 2]]]);
        $ctx->useScript('components', ['sliders' => [['id' => 's3']], 'opts' => ['lazy' => false]]);
        self::assertSame(['components' => [
            'sliders' => [['id' => 's1', 'autoplay' => true], ['id' => 's2'], ['id' => 's3']],
            'opts' => ['lazy' => false, 'deep' => ['a' => 1, 'b' => 2]],
        ]], $ctx->scripts(), 'два компонента со слайдерами — оба в списке; словари сливаются, скаляры заменяются');

        $ctx->useScript('events', ['a', 'b']);
        $ctx->useScript('events', ['b', 'c']);
        self::assertSame(['a', 'b', 'b', 'c'], $ctx->scripts()['events'], 'списки верхнего уровня — конкатенация, без схлопывания');
    }

    public function testUseScriptMergeEdgeCases(): void
    {
        $ctx = new RenderContext(new ComputedState([]), new RenderOptions(), $this->c);
        $ctx->useScript('m');
        self::assertSame(['m' => []], $ctx->scripts(), 'модуль без конфига');
        $ctx->useScript('m', []);
        self::assertSame([], $ctx->scripts()['m']);
        $ctx->useScript('m', ['x' => ['k' => 1]]);
        $ctx->useScript('m', ['x' => []]);
        self::assertSame(['x' => ['k' => 1]], $ctx->scripts()['m'], 'пустой массив не стирает словарь');
        $ctx->useScript('m', ['x' => 'scalar']);
        self::assertSame(['x' => 'scalar'], $ctx->scripts()['m'], 'скаляр заменяет массив');
        $ctx->useScript('m', ['x' => ['k' => 2]]);
        self::assertSame(['x' => ['k' => 2]], $ctx->scripts()['m'], 'массив заменяет скаляр');
        $ctx->useScript('m', ['l' => []]);
        $ctx->useScript('m', ['l' => [1]]);
        $ctx->useScript('m', ['l' => [2]]);
        self::assertSame([1, 2], $ctx->scripts()['m']['l'], 'пустой список + список — список');
    }

    // ---------------------------------------------------------------- RenderResult::jsonld()

    public function testJsonldFindsBlocksCaseInsensitivelyAndSkipsUndecodable(): void
    {
        $head = [
            HeadTag::jsonld(['@type' => 'Organization'], 'jsonld:org'),
            new HeadTag('script', ['type' => 'Application/LD+JSON'], '{"@type":"WebPage"}'),
            new HeadTag('script', ['TYPE' => 'APPLICATION/LD+JSON'], '[{"@type":"FAQPage"}]'),
            new HeadTag('script', ['type' => 'application/ld+json'], '{"@type":'),
            new HeadTag('script', ['type' => 'application/ld+json'], '"just a string"'),
            new HeadTag('script', ['type' => 'application/ld+json'], '42'),
            new HeadTag('script', ['type' => 'application/ld+json'], ''),
            new HeadTag('script', ['type' => 'application/json', 'id' => 'cfg'], '{"@type":"NotLd"}'),
            HeadTag::meta('description', '{"@type":"Meta"}'),
        ];
        $r = new RenderResult('', '', $head, '', [], new ComputedState([]), [], []);
        self::assertSame([['@type' => 'Organization'], ['@type' => 'WebPage'], [['@type' => 'FAQPage']]], $r->jsonld(),
            'тип без учёта регистра; нераскодированное и не-объекты отброшены; application/json — не JSON-LD');
    }
}
