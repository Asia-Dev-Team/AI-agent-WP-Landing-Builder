<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Каталог кодов ошибок, элемент ошибки и перевод TrlException в WP_Error
 * ({ code, message, data: { status, errors } } + extra).
 */
#[CoversClass(Errors::class)]
#[CoversClass(TrlException::class)]
final class ErrorsTest extends CoreTestCase
{
    public function testCatalogHasCoreCodesWithStatusAndRetryable(): void
    {
        $cat = Errors::catalog();
        $expected = [
            'trl_invalid_json' => [400, false], 'trl_bad_request' => [400, false], 'trl_confirm_required' => [400, false],
            'trl_forbidden' => [403, false], 'trl_not_found' => [404, false], 'trl_revision_conflict' => [409, true],
            'trl_idempotency_in_progress' => [409, true], 'trl_conflict' => [409, false], 'trl_dependency_conflict' => [409, false],
            'trl_payload_too_large' => [413, false], 'trl_unsupported_media_type' => [415, false], 'trl_validation_failed' => [422, false],
            'trl_patch_failed' => [422, false], 'trl_idempotency_mismatch' => [422, false], 'trl_batch_failed' => [422, false],
            'trl_locked_default' => [422, false], 'trl_precondition_required' => [428, true], 'trl_internal' => [500, true],
        ];
        foreach ($expected as $code => [$status, $retryable]) {
            self::assertArrayHasKey($code, $cat);
            self::assertSame($status, $cat[$code]['status'], $code);
            self::assertSame($retryable, $cat[$code]['retryable'], $code);
            self::assertSame('core', $cat[$code]['module'], $code);
            self::assertNotSame('', $cat[$code]['message'], $code);
            self::assertSame($status, Errors::status($code));
            self::assertSame($retryable, Errors::retryable($code));
            self::assertSame($cat[$code]['message'], Errors::message($code));
        }
        $keys = array_keys($cat);
        $sorted = $keys;
        sort($sorted);
        self::assertSame($sorted, $keys, 'каталог отсортирован по коду');
    }

    public function testUnknownCodeFallsBackTo500(): void
    {
        self::assertSame(500, Errors::status('trl_nope'));
        self::assertSame('Error.', Errors::message('trl_nope'));
        self::assertFalse(Errors::retryable('trl_nope'));
    }

    public function testRegisterAddsModuleCodeAndRejectsForeignPrefix(): void
    {
        Errors::register('trl_media_too_big', 413, 'File is too big.', false, 'media');
        self::assertSame(['status' => 413, 'message' => 'File is too big.', 'retryable' => false, 'module' => 'media'], Errors::catalog()['trl_media_too_big']);
        self::assertSame(413, (new TrlException('trl_media_too_big'))->status());

        $this->expectException(\InvalidArgumentException::class);
        Errors::register('media_too_big', 413, 'x', false, 'media');
    }

    public function testSameModuleMayRegisterItsCodeAgain(): void
    {
        Errors::register('trl_media_too_big', 413, 'File is too big.', false, 'media');
        Errors::register('trl_media_too_big', 413, 'File is larger than allowed.', true, 'media');
        self::assertSame(['status' => 413, 'message' => 'File is larger than allowed.', 'retryable' => true, 'module' => 'media'], Errors::catalog()['trl_media_too_big'], 'повтор своим модулем обновляет запись');
    }

    public function testCodeOfAnotherModuleCannotBeTaken(): void
    {
        Errors::register('trl_media_too_big', 413, 'File is too big.', false, 'media');
        try {
            Errors::register('trl_media_too_big', 400, 'Hijacked.', true, 'seo');
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertStringContainsString('trl_media_too_big', $e->getMessage());
            self::assertStringContainsString('media', $e->getMessage(), 'сообщение называет модуль-владельца');
        }
        self::assertSame(['status' => 413, 'message' => 'File is too big.', 'retryable' => false, 'module' => 'media'], Errors::catalog()['trl_media_too_big'], 'запись не изменена');
    }

    public function testCoreCodeCannotBeRedefinedByModule(): void
    {
        $before = Errors::catalog()['trl_not_found'];
        try {
            Errors::register('trl_not_found', 200, 'OK.', true, 'routing');
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertStringContainsString('core', $e->getMessage());
        }
        self::assertSame($before, Errors::catalog()['trl_not_found']);
        self::assertSame(404, Errors::status('trl_not_found'));
        self::assertSame(404, TrlException::notFound('Landing', 'lnd_1')->status(), 'статус ошибок ядра не подменить');
    }

    public function testItemShapeAndDefaults(): void
    {
        self::assertSame([
            'code' => 'trl_not_found', 'message' => 'Entity not found.', 'entity_id' => null, 'path' => null,
            'reason' => null, 'allowed' => null, 'retryable' => false,
        ], Errors::item('trl_not_found'));

        self::assertSame([
            'code' => 'trl_validation_failed', 'message' => 'Bad color.', 'entity_id' => 'lnd_1', 'path' => '/styles/color',
            'reason' => 'enum', 'allowed' => ['red', 'blue'], 'retryable' => true,
        ], Errors::item('trl_validation_failed', 'Bad color.', '/styles/color', 'lnd_1', 'enum', ['red', 'blue'], true));

        self::assertTrue(Errors::item('trl_revision_conflict')['retryable'], 'retryable — из каталога');
    }

    public function testExceptionMessageDefaultsToCatalog(): void
    {
        $e = new TrlException('trl_conflict');
        self::assertSame('The operation conflicts with the current state.', $e->getMessage());
        self::assertSame(409, $e->status());
        self::assertSame([], $e->errors);

        $e = new TrlException('trl_conflict', 'Custom.', [], 418, ['x' => 1]);
        self::assertSame('Custom.', $e->getMessage());
        self::assertSame(418, $e->status(), 'httpStatus важнее каталога');
        self::assertSame(['x' => 1], $e->extra);
    }

    public function testFactories(): void
    {
        $v = TrlException::validation([Errors::item('trl_validation_failed', 'A.', '/a')], 'Bad.');
        self::assertSame('trl_validation_failed', $v->errorCode);
        self::assertSame('Bad.', $v->getMessage());
        self::assertSame('/a', $v->errors[0]['path']);
        self::assertSame(422, $v->status());

        $n = TrlException::notFound('Landing', 'lnd_x');
        self::assertSame('trl_not_found', $n->errorCode);
        self::assertSame('Landing not found: lnd_x', $n->getMessage());
        self::assertSame('lnd_x', $n->errors[0]['entity_id']);
        self::assertSame('Landing not found.', $n->errors[0]['message']);
        self::assertSame(404, $n->status());

        $o = TrlException::of('trl_bad_request', '', '/x', 'e1', 'why', [1, 2]);
        self::assertSame('The request is malformed.', $o->getMessage());
        self::assertSame(
            ['code' => 'trl_bad_request', 'message' => 'The request is malformed.', 'entity_id' => 'e1', 'path' => '/x', 'reason' => 'why', 'allowed' => [1, 2], 'retryable' => false],
            $o->errors[0]
        );
        self::assertSame('Custom.', TrlException::of('trl_bad_request', 'Custom.')->errors[0]['message']);
    }

    public function testToWpErrorFormat(): void
    {
        $item = Errors::item('trl_validation_failed', 'A.', '/a');
        $wp = (new TrlException('trl_validation_failed', 'Bad.', [$item], null, ['current_revision' => 7]))->toWpError();
        self::assertInstanceOf(\WP_Error::class, $wp);
        self::assertSame('trl_validation_failed', $wp->get_error_code());
        self::assertSame('Bad.', $wp->get_error_message());
        self::assertSame(['status' => 422, 'errors' => [$item], 'current_revision' => 7], $wp->get_error_data());
    }

    public function testToWpErrorWithoutItemsAddsOneAndExtraCannotOverrideStatusOrErrors(): void
    {
        $wp = (new TrlException('trl_conflict', '', [], null, ['status' => 200, 'errors' => [], 'results' => [1]]))->toWpError();
        $data = $wp->get_error_data();
        self::assertSame(409, $data['status']);
        self::assertSame([Errors::item('trl_conflict', 'The operation conflicts with the current state.')], $data['errors']);
        self::assertSame([1], $data['results']);
    }

    public function testToWpErrorConvertsToRestResponse(): void
    {
        $resp = rest_convert_error_to_response(TrlException::notFound('Job', 'job_1')->toWpError());
        self::assertSame(404, $resp->get_status());
        $body = $resp->get_data();
        self::assertSame('trl_not_found', $body['code']);
        self::assertSame('Job not found: job_1', $body['message']);
        self::assertSame(404, $body['data']['status']);
        self::assertSame('job_1', $body['data']['errors'][0]['entity_id']);
    }
}
