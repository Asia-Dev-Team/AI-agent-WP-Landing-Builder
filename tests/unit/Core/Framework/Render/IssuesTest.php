<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Render;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;

/**
 * Замечания проверки и рендера: форма { level, code, message, path, entity_id, blocking } (+ extra),
 * блокирующие — только ошибки (по умолчанию), группировка.
 */
#[CoversClass(Issues::class)]
final class IssuesTest extends TestCase
{
    public function testFactories(): void
    {
        self::assertSame(['level' => 'error', 'code' => 'trl_x', 'message' => 'M.', 'path' => '/a', 'entity_id' => 'lnd_1', 'blocking' => true], Issues::error('trl_x', 'M.', '/a', 'lnd_1'));
        self::assertSame(['level' => 'warning', 'code' => 'trl_x', 'message' => 'M.', 'path' => null, 'entity_id' => null, 'blocking' => false], Issues::warning('trl_x', 'M.'));
        self::assertSame(['level' => 'info', 'code' => 'trl_x', 'message' => 'M.', 'path' => '/b', 'entity_id' => null, 'blocking' => false], Issues::info('trl_x', 'M.', '/b'));
    }

    public function testMakeDefaultsBlockingByLevelAndKeepsExtra(): void
    {
        self::assertTrue(Issues::make(Issues::ERROR, 'c', 'm')['blocking']);
        self::assertFalse(Issues::make(Issues::WARNING, 'c', 'm')['blocking']);
        self::assertFalse(Issues::make(Issues::ERROR, 'c', 'm', null, null, false)['blocking'], 'неблокирующая ошибка');
        self::assertTrue(Issues::make(Issues::WARNING, 'c', 'm', null, null, true)['blocking']);
        $i = Issues::make(Issues::INFO, 'c', 'm', '/p', 'e', null, ['allowed' => [1, 2], 'level' => 'error']);
        self::assertSame([1, 2], $i['allowed']);
        self::assertSame('info', $i['level'], 'extra не перебивает основные поля');
    }

    public function testHasBlocking(): void
    {
        self::assertFalse(Issues::hasBlocking([]));
        self::assertFalse(Issues::hasBlocking([Issues::warning('a', 'b'), Issues::info('a', 'b'), Issues::make(Issues::ERROR, 'a', 'b', null, null, false)]));
        self::assertTrue(Issues::hasBlocking([Issues::info('a', 'b'), Issues::error('a', 'b')]));
        self::assertFalse(Issues::hasBlocking([['level' => 'error']]), 'без поля blocking — не блокирует');
    }

    public function testGroup(): void
    {
        $e = Issues::error('e', 'E');
        $w = Issues::warning('w', 'W');
        $n = Issues::info('n', 'N');
        $odd = ['code' => 'no-level'];
        $unknown = ['level' => 'fatal', 'code' => 'u'];
        self::assertSame(['errors' => [$e, $odd, $unknown], 'warnings' => [$w], 'info' => [$n]], Issues::group([$e, $w, $odd, $n, $unknown]));
        self::assertSame(['errors' => [], 'warnings' => [], 'info' => []], Issues::group([]));
    }
}
