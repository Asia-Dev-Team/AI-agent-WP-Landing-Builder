<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\FormatRegistry;
use AsiaDevTeam\LandingBuilder\Schema\ValidationError;
use AsiaDevTeam\LandingBuilder\Schema\Validator;

/**
 * Пределы валидатора: глубина вложенности (too_deep, до opis), сбои PCRE (pattern_error).
 */
#[CoversClass(Validator::class)]
#[CoversClass(ValidationError::class)]
#[CoversClass(FormatRegistry::class)]
final class ValidatorLimitsTest extends TestCase
{
    private const RECURSIVE = ['type' => ['object', 'string'], 'properties' => ['c' => ['$ref' => '#']]];

    // ---------------------------------------------------------------- too_deep

    public function testDepthUpToTheLimitIsChecked(): void
    {
        self::assertSame(200, Validator::MAX_DEPTH);
        self::assertSame([], (new Validator())->validate(self::chain(200, 'leaf'), self::RECURSIVE));
        $errors = (new Validator())->validate(self::chain(200, 5), self::RECURSIVE);
        self::assertSame(['type'], array_map(static fn (ValidationError $e): string => $e->keyword, $errors), 'на глубине 200 значение ещё проверяется');
    }

    public function testDeeperThanTheLimitIsTooDeep(): void
    {
        $path = str_repeat('/c', 201);
        $errors = (new Validator())->validate(self::chain(201, 'leaf'), self::RECURSIVE);
        self::assertCount(1, $errors);
        self::assertSame('too_deep', $errors[0]->keyword);
        self::assertSame($path, $errors[0]->path);
        self::assertStringContainsString('deeper than 200 levels', $errors[0]->message);

        // Глубже, чем разбирает Json::decode (512), — тоже ошибка, а не переполнение стека.
        $lists = (new Validator())->validate(self::nestedLists(600), ['type' => 'array', 'items' => ['$ref' => '#']]);
        self::assertSame(['too_deep'], array_map(static fn (ValidationError $e): string => $e->keyword, $lists));
        self::assertSame(str_repeat('/0', 201), $lists[0]->path);
    }

    public function testDepthIsCheckedWhateverTheSchema(): void
    {
        self::assertSame(['too_deep'], array_map(static fn (ValidationError $e): string => $e->keyword, (new Validator())->validate(self::chain(300, 'x'), [])));
        self::assertSame([], (new Validator())->validate(self::chain(200, 'x'), []));
    }

    public function testNormalizeReportsTooDeep(): void
    {
        self::assertSame(self::chain(200, 'leaf'), (new Validator())->normalize(self::chain(200, 'leaf'), self::RECURSIVE));
        try {
            (new Validator())->normalize(self::chain(201, 'leaf'), self::RECURSIVE);
            self::fail('normalize: нет ошибки');
        } catch (TrlException $e) {
            self::assertSame('trl_validation_failed', $e->errorCode);
            self::assertSame('too_deep', $e->errors[0]['reason']);
            self::assertSame(str_repeat('/c', 201), $e->errors[0]['path']);
        }
    }

    // ---------------------------------------------------------------- pattern_error

    public function testPatternOnMalformedUtf8IsAPatternError(): void
    {
        $errors = (new Validator())->validate("\xFF", ['pattern' => '^a']);
        self::assertSame(['pattern_error@'], self::short($errors));
        self::assertStringContainsString('Malformed UTF-8', $errors[0]->message);
    }

    public function testPatternHittingTheBacktrackLimitIsAPatternError(): void
    {
        self::withLowBacktrackLimit(function (): void {
            $schema = ['properties' => ['v' => ['pattern' => '^(?:q+)+$']]];
            $errors = (new Validator())->validate(['v' => str_repeat('q', 30) . '!'], $schema);
            self::assertSame(['pattern_error@/v'], self::short($errors));
            self::assertStringContainsString('Backtrack limit', $errors[0]->message);
            self::assertSame([], (new Validator())->validate(['v' => 'qqq'], $schema), 'совпадение — без сбоя');
            self::assertSame(['pattern@/v'], self::short((new Validator())->validate(['v' => 'q!'], $schema)), 'короткая строка — обычное несовпадение');
        });
    }

    public function testPropertyNameNotUtf8IsAPatternError(): void
    {
        $schema = ['patternProperties' => ['^a' => ['type' => 'integer']], 'additionalProperties' => false];
        $errors = (new Validator())->validate(["\xFF" => 1, 'ab' => 's'], $schema);
        self::assertSame(['pattern_error@/' . "\xFF"], self::short($errors), 'не уходит в additionalProperties и не пропускается');

        try {
            (new Validator())->normalize(["\xFF" => []], ['patternProperties' => ['^a' => ['type' => 'object']]]);
            self::fail('normalize: нет ошибки');
        } catch (TrlException $e) {
            self::assertSame('pattern_error', $e->errors[0]['reason']);
            self::assertSame('/' . "\xFF", $e->errors[0]['path']);
        }
    }

    public function testFormatCheckFailingInPcreIsAPatternError(): void
    {
        $formats = new FormatRegistry();
        // Сбой «закрыто»: check() вернул false — но причина не «не тот формат», а сбой PCRE.
        $formats->register('trl-closed', static fn (string $v): bool => preg_match('/^(?:w+)+$/', $v) === 1);
        // Сбой «открыто»: check() вернул true только потому, что регулярка не сработала.
        $formats->register('trl-open', static fn (string $v): bool => preg_match('/forbidden/u', $v) !== 1);
        $v = new Validator($formats);

        self::assertSame(['pattern_error@'], self::short($v->validate("\xFF", ['format' => 'trl-open'])));
        self::assertSame([], $v->validate('fine', ['format' => 'trl-open']));
        self::withLowBacktrackLimit(function () use ($v): void {
            $errors = $v->validate(str_repeat('w', 30) . '!', ['format' => 'trl-closed']);
            self::assertSame(['pattern_error@'], self::short($errors));
        });
        self::assertSame(['format@'], self::short($v->validate('w!', ['format' => 'trl-closed'])), 'обычное несовпадение — format');
        self::assertSame([], $v->validate('www', ['format' => 'trl-closed']));
    }

    public function testInvalidRegexValueIsAFormatErrorNotAPatternError(): void
    {
        $v = new Validator();
        self::assertSame(['format@'], self::short($v->validate('(', ['format' => 'regex'])));
        self::assertSame(['format@'], self::short($v->validate('(', ['format' => 'regex'])), 'и из кэша');
        self::assertSame([], $v->validate('^a+$', ['format' => 'regex']));
    }

    // ---------------------------------------------------------------- helpers

    private static function chain(int $depth, mixed $leaf): mixed
    {
        $d = $leaf;
        for ($i = 0; $i < $depth; $i++) {
            $d = ['c' => $d];
        }
        return $d;
    }

    /** @return list<mixed> */
    private static function nestedLists(int $depth): array
    {
        $d = [];
        for ($i = 0; $i < $depth; $i++) {
            $d = [$d];
        }
        return $d;
    }

    private static function withLowBacktrackLimit(\Closure $test): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1000');
        try {
            $test();
        } finally {
            ini_set('pcre.jit', (string) $jit);
            ini_set('pcre.backtrack_limit', (string) $limit);
        }
    }

    /**
     * @param list<ValidationError> $errors
     * @return list<string>
     */
    private static function short(array $errors): array
    {
        return array_map(static fn (ValidationError $e): string => $e->keyword . '@' . $e->path, $errors);
    }
}
