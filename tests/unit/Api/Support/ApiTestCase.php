<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api\Support;

use AsiaDevTeam\LandingBuilder\Api\Controller;
use AsiaDevTeam\LandingBuilder\Api\Routes;
use AsiaDevTeam\LandingBuilder\Core\Capabilities;
use AsiaDevTeam\LandingBuilder\Core\Container;
use AsiaDevTeam\LandingBuilder\Tests\Api\Fixtures\TestController;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Основа тестов API: контейнер ядра, TestController с маршрутами, пользователь-агент с правом trl_manage,
 * dispatch() — как REST-сервер WordPress: найти маршрут, проверить права, вызвать обработчик.
 */
abstract class ApiTestCase extends CoreTestCase
{
    protected Container $c;

    protected TestController $ctrl;

    protected function setUp(): void
    {
        parent::setUp();
        mt_srand(self::seedWithoutCleanup());
        $this->c = $this->container();
        $this->ctrl = new TestController($this->c);
        $this->ctrl->register();
        trl_tests_set_user(new \WP_User(7, 'ai-agent', ['ai-agent'], []));
        $GLOBALS['trl_test_wp']['caps'][Capabilities::MANAGE] = true;
    }

    protected function tearDown(): void
    {
        mt_srand();
        parent::tearDown();
    }

    /**
     * Зерно mt_rand, при котором первые 50 значений mt_rand(1, 100) не равны 1: Idempotency с вероятностью 1%
     * чистит устаревшие ключи — в обычных тестах это лишний запрос.
     */
    protected static function seedWithoutCleanup(): int
    {
        for ($seed = 1; ; $seed++) {
            mt_srand($seed);
            $ok = true;
            for ($i = 0; $i < 50; $i++) {
                if (mt_rand(1, 100) === 1) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return $seed;
            }
        }
    }

    /** Зерно, при котором первое mt_rand(1, 100) равно 1 (Idempotency чистит устаревшие ключи). */
    protected static function seedWithCleanup(): int
    {
        for ($seed = 1; ; $seed++) {
            mt_srand($seed);
            if (mt_rand(1, 100) === 1) {
                return $seed;
            }
        }
    }

    /**
     * Запрос к маршруту модуля, как его выполнит REST-сервер: права, затем обработчик (обёрнутый Controller::wrap).
     * $body — массив (кодируется в JSON) или строка как есть.
     */
    protected function dispatch(string $method, string $path, array $headers = [], array $query = [], array|string|null $body = null): \WP_REST_Response
    {
        $match = $this->c->get(Routes::class)->match($method, $path);
        self::assertNotNull($match, "route {$method} {$path}");
        [$route, $params] = $match;
        $r = new \WP_REST_Request($method, '/' . Controller::NS . $path);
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
        return self::toResponse(($route['callback'])($r));
    }

    protected static function toResponse(mixed $result): \WP_REST_Response
    {
        return $result instanceof \WP_Error ? rest_convert_error_to_response($result) : rest_ensure_response($result);
    }

    /** Код ошибки из тела ответа-ошибки. */
    protected static function code(\WP_REST_Response $r): ?string
    {
        $d = $r->get_data();
        return is_array($d) ? ($d['code'] ?? null) : null;
    }
}
