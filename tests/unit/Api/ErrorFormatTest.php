<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Api\ErrorFormat;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Формат ошибок пространства ai-landing/v1 (фильтр rest_post_dispatch): ошибки самого WordPress
 * (неверный JSON, нет маршрута, метод, неверные и недостающие параметры, авторизация) и шлюза AI-agent WP Access получают
 * data.errors[]; коды ядра WordPress переводятся в коды модуля (исходный — data.wp_code), прочие остаются;
 * 429 и 5xx — retryable. Чужие пространства, успешные ответы и уже готовый формат не трогаются.
 */
#[CoversClass(ErrorFormat::class)]
final class ErrorFormatTest extends CoreTestCase
{
    private static function req(string $route = '/ai-landing/v1/landings'): \WP_REST_Request
    {
        return new \WP_REST_Request('POST', $route);
    }

    /** Ответ WordPress-ошибки: тело { code, message, data }. */
    private static function wpError(string $code, string $message, int $status, array $data = [], array $additional = []): \WP_REST_Response
    {
        $body = ['code' => $code, 'message' => $message, 'data' => ['status' => $status] + $data];
        if ($additional !== []) {
            $body['additional_errors'] = $additional;
        }
        return new \WP_REST_Response($body, $status);
    }

    private static function filtered(\WP_REST_Response $r, ?\WP_REST_Request $req = null): mixed
    {
        $out = ErrorFormat::filter($r, rest_get_server(), $req ?? self::req());
        self::assertSame($r, $out, 'тот же объект ответа');
        self::assertSame($r->get_status(), $out->get_status(), 'статус не меняется');
        return $out->get_data();
    }

    public function testBootRegistersPostDispatchFilter(): void
    {
        ErrorFormat::boot();
        self::assertSame(20, has_filter('rest_post_dispatch', [ErrorFormat::class, 'filter']));
        self::assertSame(3, $GLOBALS['trl_test_wp']['filters']['rest_post_dispatch'][20][ErrorFormat::class . '::filter'][1], 'ответ, сервер, запрос');
    }

    /** @return iterable<string, array{string, int, string, string, bool}> */
    public static function mappedCodes(): iterable
    {
        yield 'rest_invalid_json' => ['rest_invalid_json', 400, 'trl_invalid_json', 'invalid_json', false];
        yield 'rest_no_route' => ['rest_no_route', 404, 'trl_not_found', 'no_route', false];
        yield 'rest_method_not_allowed' => ['rest_method_not_allowed', 405, 'trl_method_not_allowed', 'method_not_allowed', false];
        yield 'rest_forbidden' => ['rest_forbidden', 401, 'trl_forbidden', 'forbidden', false];
        yield 'rest_not_logged_in' => ['rest_not_logged_in', 401, 'trl_forbidden', 'not_logged_in', false];
        yield 'rest_cookie_invalid_nonce' => ['rest_cookie_invalid_nonce', 403, 'trl_forbidden', 'invalid_nonce', false];
    }

    #[DataProvider('mappedCodes')]
    public function testWordPressCodesAreMappedToModuleCodes(string $wp, int $status, string $code, string $reason, bool $retryable): void
    {
        $d = self::filtered(self::wpError($wp, 'WordPress said so.', $status));
        self::assertSame($code, $d['code']);
        self::assertSame('WordPress said so.', $d['message'], 'сообщение WordPress сохраняется');
        self::assertSame($status, $d['data']['status']);
        self::assertSame($wp, $d['data']['wp_code']);
        self::assertSame([['code' => $code, 'message' => 'WordPress said so.', 'entity_id' => null, 'path' => null, 'reason' => $reason, 'allowed' => null, 'retryable' => $retryable]], $d['data']['errors']);
    }

    public function testEmptyMessageFallsBackToCatalog(): void
    {
        $d = self::filtered(self::wpError('rest_no_route', '', 404));
        self::assertSame('Entity not found.', $d['message']);
        self::assertSame('Entity not found.', $d['data']['errors'][0]['message']);
    }

    public function testInvalidParamGivesOneItemPerParameter(): void
    {
        $d = self::filtered(self::wpError('rest_invalid_param', 'Invalid parameter(s): per_page, a/b~c', 400, [
            'params' => ['per_page' => 'per_page must be between 1 (inclusive) and 100 (inclusive)', 'a/b~c' => 'Bad.', 'weird' => ['not a string']],
            'details' => ['per_page' => ['code' => 'rest_out_of_bounds']],
        ]));
        self::assertSame('trl_validation_failed', $d['code']);
        self::assertSame(400, $d['data']['status'], 'статус WordPress сохраняется');
        self::assertSame([
            ['trl_validation_failed', 'per_page must be between 1 (inclusive) and 100 (inclusive)', '/per_page', 'invalid_param', false],
            ['trl_validation_failed', 'Bad.', '/a~1b~0c', 'invalid_param', false],
            ['trl_validation_failed', 'Invalid parameter(s): per_page, a/b~c', '/weird', 'invalid_param', false],
        ], array_map(static fn (array $i): array => [$i['code'], $i['message'], $i['path'], $i['reason'], $i['retryable']], $d['data']['errors']),
            'путь — JSON Pointer имени параметра; не строка — общее сообщение');
        self::assertSame(['per_page' => ['code' => 'rest_out_of_bounds']], $d['data']['details'], 'прочие данные WordPress сохраняются');
        self::assertSame('rest_invalid_param', $d['data']['wp_code']);
    }

    public function testMissingParamsListNamesParameters(): void
    {
        $d = self::filtered(self::wpError('rest_missing_callback_param', 'Missing parameter(s): type, params', 400, ['params' => ['type', 'params']]));
        self::assertSame('trl_validation_failed', $d['code']);
        self::assertSame([['Missing parameter: type', '/type', 'required'], ['Missing parameter: params', '/params', 'required']],
            array_map(static fn (array $i): array => [$i['message'], $i['path'], $i['reason']], $d['data']['errors']));
    }

    public function testAdditionalErrorsBecomeItems(): void
    {
        $d = self::filtered(self::wpError('rest_forbidden', 'No.', 403, [], [
            ['code' => 'rest_cookie_invalid_nonce', 'message' => 'Cookie check failed', 'data' => ['status' => 403]],
            ['code' => 'ai_agent_access_custom', 'message' => null],
            ['message' => 'no code — skipped'],
            'garbage',
        ]));
        self::assertSame([
            ['trl_forbidden', 'No.', 'forbidden'],
            ['trl_forbidden', 'Cookie check failed', 'invalid_nonce'],
            ['ai_agent_access_custom', 'Error.', 'ai_agent_access_custom'],
        ], array_map(static fn (array $i): array => [$i['code'], $i['message'], $i['reason']], $d['data']['errors']));
    }

    public function testForeignCodesStayAndRateLimitOrServerErrorIsRetryable(): void
    {
        $rate = self::filtered(self::wpError('ai_agent_access_rate', 'Too many requests: 120 per minute.', 429, ['retry_after' => 30]));
        self::assertSame('ai_agent_access_rate', $rate['code'], 'код шлюза AI-agent WP Access не переводится');
        self::assertArrayNotHasKey('wp_code', $rate['data']);
        self::assertSame(30, $rate['data']['retry_after']);
        self::assertSame([['code' => 'ai_agent_access_rate', 'message' => 'Too many requests: 120 per minute.', 'entity_id' => null, 'path' => null, 'reason' => 'ai_agent_access_rate', 'allowed' => null, 'retryable' => true]], $rate['data']['errors']);

        $gate = self::filtered(self::wpError('ai_agent_access_forbidden', 'Agent only.', 403));
        self::assertFalse($gate['data']['errors'][0]['retryable']);

        $fatal = self::filtered(self::wpError('internal_server_error', 'There has been a critical error on this website.', 500));
        self::assertTrue($fatal['data']['errors'][0]['retryable']);
        self::assertSame('internal_server_error', $fatal['code']);

        $busy = self::filtered(self::wpError('trl_revision_conflict', 'Conflict.', 409));
        self::assertTrue($busy['data']['errors'][0]['retryable'], 'код модуля без errors[] — retryable из каталога');
    }

    public function testWholeNamespaceIncludingIndexIsCovered(): void
    {
        foreach (['/ai-landing/v1', '/ai-landing/v1/', '/ai-landing/v1/jobs/x'] as $route) {
            $d = self::filtered(self::wpError('rest_no_route', 'No route.', 404), self::req($route));
            self::assertSame('trl_not_found', $d['code'], $route);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function foreignRoutes(): iterable
    {
        yield 'wp/v2' => ['/wp/v2/posts'];
        yield 'похожее пространство' => ['/ai-landing/v10/x'];
        yield 'без «/»' => ['/ai-landing/v1x'];
        yield 'другая версия' => ['/ai-landing/v2/x'];
        yield 'корень' => ['/'];
    }

    #[DataProvider('foreignRoutes')]
    public function testOtherNamespacesAreUntouched(string $route): void
    {
        $r = self::wpError('rest_no_route', 'No route.', 404);
        $before = $r->get_data();
        self::assertSame($before, self::filtered($r, self::req($route)));
    }

    public function testSuccessfulAndAlreadyFormattedAnswersAreUntouched(): void
    {
        $ok = new \WP_REST_Response(['code' => 'not-an-error'], 200);
        self::assertSame(['code' => 'not-an-error'], self::filtered($ok));
        $redirect = new \WP_REST_Response(['code' => 'x'], 302);
        self::assertSame(['code' => 'x'], self::filtered($redirect));

        $module = ['code' => 'trl_validation_failed', 'message' => 'Bad.', 'data' => ['status' => 422, 'errors' => [['code' => 'trl_validation_failed', 'path' => '/n']]]];
        self::assertSame($module, self::filtered(new \WP_REST_Response($module, 422)), 'формат модуля — как есть');

        self::assertSame(['no' => 'code'], self::filtered(new \WP_REST_Response(['no' => 'code'], 500)));
        self::assertNull(self::filtered(new \WP_REST_Response(null, 500)));
        self::assertSame(['code' => 5], self::filtered(new \WP_REST_Response(['code' => 5], 400)), 'code не строка — не ошибка WordPress');
    }

    public function testNonResponseOrNonRequestIsReturnedAsIs(): void
    {
        $err = new \WP_Error('rest_no_route', 'x', ['status' => 404]);
        self::assertSame($err, ErrorFormat::filter($err, null, self::req()));
        self::assertSame(['a' => 1], ErrorFormat::filter(['a' => 1], null, self::req()));
        $r = self::wpError('rest_no_route', 'No route.', 404);
        $before = $r->get_data();
        self::assertSame($r, ErrorFormat::filter($r, null, null));
        self::assertSame($before, $r->get_data(), 'без запроса пространство не определить — не трогаем');
    }

    public function testHttpResponseBaseClassIsAccepted(): void
    {
        $r = new \WP_HTTP_Response(['code' => 'rest_invalid_json', 'message' => 'Invalid JSON body passed.', 'data' => ['status' => 400]], 400);
        $out = ErrorFormat::filter($r, null, self::req());
        self::assertSame('trl_invalid_json', $out->get_data()['code']);
    }

    public function testConvertKeepsExtraDataAndStatusFromArgument(): void
    {
        $c = ErrorFormat::convert(['code' => 'rest_no_route', 'message' => 'm', 'data' => 'not-an-array'], 404);
        self::assertSame(['status' => 404, 'errors' => [['code' => 'trl_not_found', 'message' => 'm', 'entity_id' => null, 'path' => null, 'reason' => 'no_route', 'allowed' => null, 'retryable' => false]], 'wp_code' => 'rest_no_route'], $c['data']);
        self::assertSame(503, ErrorFormat::convert(['code' => 'x', 'data' => ['status' => 400]], 503)['data']['status'], 'статус — из ответа, не из data');
    }

    // ---------------------------------------------------------------- Retry-After

    private static function retryAfter(\WP_REST_Response $r): ?string
    {
        ErrorFormat::filter($r, rest_get_server(), self::req());
        return $r->get_headers()['Retry-After'] ?? null;
    }

    public function testRetryAfterForTryLaterAnswers(): void
    {
        self::assertSame('30', self::retryAfter(self::wpError('ai_agent_access_rate', 'Too many.', 429, ['retry_after' => 30])), '429 — из retry_after');
        $rate = (int) self::retryAfter(self::wpError('ai_agent_access_rate', 'Too many.', 429));
        self::assertGreaterThanOrEqual(1, $rate, '429 без retry_after — до конца минуты');
        self::assertLessThanOrEqual(60, $rate);
        self::assertSame('2', self::retryAfter(self::wpError('trl_busy', 'Busy.', 503, ['errors' => [['code' => 'trl_busy']]])), '503 — 2 с, и для готового формата');
        self::assertSame('2', self::retryAfter(self::wpError('trl_idempotency_in_progress', 'In progress.', 409, ['retry_after' => 2])), 'retry_after при любом статусе');
        self::assertSame('1', self::retryAfter(self::wpError('x', 'X.', 503, ['retry_after' => 0])), 'не меньше 1');
        self::assertNull(self::retryAfter(self::wpError('trl_conflict', 'Conflict.', 409)));
        self::assertNull(self::retryAfter(self::wpError('internal_server_error', 'Fatal.', 500)), '500 — без подсказки');

        $own = self::wpError('ai_agent_access_rate', 'Too many.', 429, ['retry_after' => 30]);
        $own->header('retry-after', '7');
        self::assertSame(['retry-after' => '7'], (ErrorFormat::filter($own, rest_get_server(), self::req()))->get_headers(), 'свой Retry-After ответа не перезаписывается');

        $foreign = self::wpError('ai_agent_access_rate', 'Too many.', 429, ['retry_after' => 30]);
        ErrorFormat::filter($foreign, rest_get_server(), self::req('/wp/v2/posts'));
        self::assertSame([], $foreign->get_headers(), 'чужое пространство не трогается');
    }
}
