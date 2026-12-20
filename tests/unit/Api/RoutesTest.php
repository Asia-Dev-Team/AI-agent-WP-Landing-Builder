<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Api\Routes;

/**
 * Реестр маршрутов модуля: поиск по методу и пути (для POST /batch) — как REST-сервер WordPress: завершающий «/» и
 * регистр не важны; параметры URL с раскодированием.
 */
#[CoversClass(Routes::class)]
final class RoutesTest extends TestCase
{
    private Routes $routes;

    protected function setUp(): void
    {
        $this->routes = new Routes();
        foreach ([
            ['/landings', ['GET', 'POST'], 'list'],
            ['/landings/(?P<id>[^/]+)', ['GET', 'PUT', 'PATCH', 'DELETE'], 'one'],
            ['/landings/by-external/(?P<external_id>[^/]+)', ['GET'], 'by-external'],
            ['/landings/(?P<id>[^/]+)/publish', ['POST'], 'publish'],
            ['/jobs/(?P<id>job_[0-9a-z]{26})', ['GET'], 'job'],
            ['/', ['GET'], 'root'],
        ] as [$regex, $methods, $name]) {
            $this->routes->add(['template' => $name, 'regex' => $regex, 'methods' => $methods, 'callback' => static fn () => null, 'permission' => static fn () => true, 'batch' => true]);
        }
    }

    private function routeName(string $method, string $path): ?string
    {
        $m = $this->routes->match($method, $path);
        return $m === null ? null : $m[0]['template'];
    }

    public function testAllKeepsRegistrationOrder(): void
    {
        self::assertSame(['list', 'one', 'by-external', 'publish', 'job', 'root'], array_column($this->routes->all(), 'template'));
        self::assertSame([], (new Routes())->all());
        self::assertNull((new Routes())->match('GET', '/'));
    }

    public function testMatchesByMethodCaseInsensitive(): void
    {
        self::assertSame('list', $this->routeName('GET', '/landings'));
        self::assertSame('list', $this->routeName('post', '/landings'));
        self::assertNull($this->routeName('DELETE', '/landings'), 'метод не тот');
        self::assertSame('one', $this->routeName('patch', '/landings/lnd_1'));
        self::assertNull($this->routeName('POST', '/landings/lnd_1'));
        self::assertSame('root', $this->routeName('GET', '/'));
    }

    public function testWholePathMustMatch(): void
    {
        self::assertSame('list', $this->routeName('GET', '/landings/'), 'завершающий «/» не важен, как в REST-сервере WordPress');
        self::assertSame('root', $this->routeName('GET', ''), 'пустой путь — корень');
        self::assertSame('one', $this->routeName('GET', '/LANDINGS/lnd_1'), 'без учёта регистра, как в REST-сервере');
        self::assertNull($this->routeName('GET', '/landings/a/b'));
        self::assertNull($this->routeName('GET', 'x/landings'));
        self::assertNull($this->routeName('GET', '/landingsx'));
        self::assertSame('publish', $this->routeName('POST', '/landings/lnd_1/publish'));
    }

    public function testFirstMatchingRouteWins(): void
    {
        // /landings/by-external/x — и «one» (id = by-external)? нет: [^/]+ не берёт «/»; GET /landings/by-external — «one»
        self::assertSame('by-external', $this->routeName('GET', '/landings/by-external/ext-1'));
        self::assertSame('one', $this->routeName('GET', '/landings/by-external'));
        $this->routes->add(['template' => 'shadow', 'regex' => '/landings', 'methods' => ['GET'], 'batch' => true]);
        self::assertSame('list', $this->routeName('GET', '/landings'), 'раньше зарегистрированный');
    }

    public function testNamedParamsOnlyAndRawurldecoded(): void
    {
        [$route, $params] = $this->routes->match('GET', '/landings/by-external/%D0%BF%D1%80%D0%BE%D0%BC%D0%BE%20%2F%202026%2B');
        self::assertSame('by-external', $route['template']);
        self::assertSame(['external_id' => 'промо / 2026+'], $params, 'только именованные, «+» не пробел (rawurldecode)');

        [, $params] = $this->routes->match('DELETE', '/landings/lnd_01');
        self::assertSame(['id' => 'lnd_01'], $params);
        [, $params] = $this->routes->match('GET', '/landings');
        self::assertSame([], $params);
    }

    public function testCustomParamRegex(): void
    {
        $id = 'job_' . str_repeat('a', 26);
        self::assertSame([['id' => $id]], array_slice($this->routes->match('GET', '/jobs/' . $id) ?? [], 1));
        self::assertNull($this->routeName('GET', '/jobs/job_short'));
        self::assertSame('job', $this->routeName('GET', '/jobs/' . strtoupper($id)), 'регистр не важен и для параметров');
        self::assertNull($this->routeName('GET', '/jobs/' . $id . 'x'));
    }

    public function testMatchDoesNotSeeQueryString(): void
    {
        self::assertNull($this->routeName('GET', '/landings?page=2'), 'запрос отрезает вызывающий (Batch)');
    }
}
