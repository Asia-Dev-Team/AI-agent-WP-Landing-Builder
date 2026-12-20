<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Core\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use AsiaDevTeam\LandingBuilder\Core\Document;
use AsiaDevTeam\LandingBuilder\Core\TrlException;
use AsiaDevTeam\LandingBuilder\Schema\SchemaRegistry;
use AsiaDevTeam\LandingBuilder\Tests\Core\Framework\Support\CoreTestCase;

/**
 * Документ лендинга: разделы модулей (имена — идентификаторы, не format_version), скелет, JSON Schema
 * всего документа, апгрейд формата (format_version — целое ≥ 0, в конце — всегда текущий).
 */
#[CoversClass(Document::class)]
final class DocumentTest extends CoreTestCase
{
    private function document(): Document
    {
        $d = new Document();
        $d->section('meta', ['type' => 'object', 'properties' => ['lang' => ['type' => 'string']]], ['lang' => 'ru'], 'data', 'Landing meta.');
        $d->section('tree', ['type' => 'object'], ['root' => null, 'nodes' => []], 'components', 'Component tree.');
        return $d;
    }

    public function testSectionsAreKeptInDeclarationOrder(): void
    {
        $d = $this->document();
        self::assertSame(['meta', 'tree'], array_keys($d->sections()));
        self::assertSame(['schema' => ['type' => 'object'], 'default' => ['root' => null, 'nodes' => []], 'module' => 'components', 'description' => 'Component tree.'], $d->sections()['tree']);
        self::assertTrue($d->hasSection('meta'));
        self::assertFalse($d->hasSection('seo'));
    }

    public function testSectionCannotBeDeclaredTwice(): void
    {
        $d = $this->document();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('meta (by data)');
        $d->section('meta', [], null, 'seo', 'Again.');
    }

    public function testSkeletonHasFormatVersionAndDefaults(): void
    {
        self::assertSame(['format_version' => TRL_FORMAT_VERSION, 'meta' => ['lang' => 'ru'], 'tree' => ['root' => null, 'nodes' => []]], $this->document()->skeleton());
        self::assertSame(['format_version' => TRL_FORMAT_VERSION], (new Document())->skeleton());
    }

    public function testSchemaRejectsUnknownSectionsAndPinsFormatVersion(): void
    {
        $s = $this->document()->schema();
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $s['$schema']);
        self::assertSame('object', $s['type']);
        self::assertFalse($s['additionalProperties']);
        self::assertSame(['format_version'], $s['required']);
        self::assertSame(['type' => 'integer', 'const' => TRL_FORMAT_VERSION, 'description' => 'Document format version.'], $s['properties']['format_version']);
        self::assertSame(['type' => 'object', 'properties' => ['lang' => ['type' => 'string']], 'description' => 'Landing meta.'], $s['properties']['meta']);
        self::assertSame(['format_version', 'meta', 'tree'], array_keys($s['properties']));
    }

    public function testSchemaDescriptionOfSectionWinsOverModuleDescription(): void
    {
        $d = new Document();
        $d->section('seo', ['type' => 'object', 'description' => 'Own.'], [], 'seo', 'Declared.');
        self::assertSame('Own.', $d->schema()['properties']['seo']['description'], '$s[schema] + [description] — своё описание схемы остаётся');
    }

    public function testSchemaValidatesDocuments(): void
    {
        $d = $this->document();
        $reg = new SchemaRegistry();
        $reg->add(Document::SCHEMA_NAME, static fn (): array => $d->schema());
        self::assertSame([], $reg->validate(Document::SCHEMA_NAME, $d->skeleton()));

        $errors = $reg->validate(Document::SCHEMA_NAME, $d->skeleton() + ['bogus' => 1]);
        self::assertSame('/bogus', $errors[0]['path']);
        self::assertSame('additionalProperties', $errors[0]['reason']);

        $errors = $reg->validate(Document::SCHEMA_NAME, ['format_version' => TRL_FORMAT_VERSION + 1] + $d->skeleton());
        self::assertSame('/format_version', $errors[0]['path']);

        $errors = $reg->validate(Document::SCHEMA_NAME, ['meta' => ['lang' => 'ru']]);
        self::assertSame('/format_version', $errors[0]['path']);
        self::assertSame('required', $errors[0]['reason']);
    }

    public function testUpgradeFillsMissingSectionsAndKeepsPresentOnes(): void
    {
        $doc = $this->document()->upgrade(['format_version' => TRL_FORMAT_VERSION, 'meta' => ['lang' => 'en'], 'custom' => 1]);
        self::assertSame(['format_version' => TRL_FORMAT_VERSION, 'meta' => ['lang' => 'en'], 'custom' => 1, 'tree' => ['root' => null, 'nodes' => []]], $doc);
        $doc = $this->document()->upgrade(['format_version' => TRL_FORMAT_VERSION, 'meta' => null]);
        self::assertNull($doc['meta'], 'присутствующий раздел (даже null) не заменяется');
    }

    public function testUpgradeRunsUpgradersFromOlderFormatInOrder(): void
    {
        $d = $this->document();
        $seen = [];
        // TRL_FORMAT_VERSION = 1: документ формата 0 проходит апгрейдеры версии 0 → 1.
        $from = TRL_FORMAT_VERSION - 1;
        $d->upgrader($from, static function (array $doc) use (&$seen, $from): array {
            $seen[] = ['first', $doc['format_version']];
            $doc['meta'] = ['lang' => $doc['old_lang']];
            unset($doc['old_lang']);
            return $doc;
        });
        $d->upgrader($from, static function (array $doc) use (&$seen): array {
            $seen[] = ['second', array_key_exists('old_lang', $doc)];
            return $doc;
        });
        $d->upgrader(TRL_FORMAT_VERSION, static function (array $doc): array {
            throw new \LogicException('upgrader of the current version must not run');
        });
        $doc = $d->upgrade(['format_version' => $from, 'old_lang' => 'th']);
        self::assertSame([['first', $from], ['second', false]], $seen);
        self::assertSame(TRL_FORMAT_VERSION, $doc['format_version']);
        self::assertSame(['lang' => 'th'], $doc['meta']);
        self::assertSame(['root' => null, 'nodes' => []], $doc['tree']);
    }

    public function testUpgradeRejectsNewerFormat(): void
    {
        try {
            $this->document()->upgrade(['format_version' => TRL_FORMAT_VERSION + 1]);
            self::fail('TrlException expected');
        } catch (TrlException $e) {
            self::assertSame('trl_validation_failed', $e->errorCode);
            self::assertSame(422, $e->status());
            self::assertSame('/format_version', $e->errors[0]['path']);
            self::assertSame('format_too_new', $e->errors[0]['reason']);
            self::assertSame([TRL_FORMAT_VERSION], $e->errors[0]['allowed']);
        }
    }

    /** Документ без format_version читается как формат 1 и после upgrade() проходит свою схему (required: format_version). */
    public function testUpgradeSetsFormatVersionWhenMissing(): void
    {
        $d = $this->document();
        $doc = $d->upgrade(['meta' => ['lang' => 'en']]);
        self::assertSame(TRL_FORMAT_VERSION, $doc['format_version'] ?? null);
        $reg = new SchemaRegistry();
        $reg->add(Document::SCHEMA_NAME, static fn (): array => $d->schema());
        self::assertSame([], $reg->validate(Document::SCHEMA_NAME, $doc));
    }

    public function testUpgradeAlwaysEndsWithCurrentFormatVersion(): void
    {
        $d = $this->document();
        $from = TRL_FORMAT_VERSION - 1;
        $d->upgrader($from, static function (array $doc): array {
            $doc['format_version'] = 'broken by upgrader';
            return $doc;
        });
        self::assertSame(TRL_FORMAT_VERSION, $d->upgrade(['format_version' => $from])['format_version'], 'что бы ни вернул апгрейдер');
        self::assertSame(TRL_FORMAT_VERSION, $d->upgrade(['format_version' => TRL_FORMAT_VERSION])['format_version']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badFormatVersions(): iterable
    {
        yield 'numeric string' => ['1'];
        yield 'float' => [1.0];
        yield 'negative' => [-1];
        yield 'null' => [null];
        yield 'bool' => [true];
        yield 'array' => [[1]];
        yield 'empty string' => [''];
    }

    #[DataProvider('badFormatVersions')]
    public function testUpgradeRejectsFormatVersionThatIsNotANonNegativeInteger(mixed $version): void
    {
        try {
            $this->document()->upgrade(['format_version' => $version, 'meta' => ['lang' => 'en']]);
            self::fail('TrlException expected for ' . var_export($version, true));
        } catch (TrlException $e) {
            self::assertSame('trl_validation_failed', $e->errorCode);
            self::assertSame(422, $e->status());
            self::assertSame('/format_version', $e->errors[0]['path']);
            self::assertSame('type', $e->errors[0]['reason']);
            self::assertSame([TRL_FORMAT_VERSION], $e->errors[0]['allowed']);
        }
    }

    public function testUpgradeAcceptsZero(): void
    {
        self::assertSame(TRL_FORMAT_VERSION, $this->document()->upgrade(['format_version' => 0])['format_version'], 'формат 0 — старый, поднимается до текущего');
    }

    // ---------------------------------------------------------------- имена разделов

    /** @return iterable<string, array{string}> */
    public static function badSectionNames(): iterable
    {
        yield 'format_version' => ['format_version'];
        yield 'empty' => [''];
        yield 'uppercase' => ['Meta'];
        yield 'leading digit' => ['1meta'];
        yield 'leading underscore' => ['_meta'];
        yield 'dash' => ['og-image'];
        yield 'space' => ['a b'];
        yield 'slash (JSON Pointer)' => ['a/b'];
        yield 'tilde' => ['a~0'];
        yield 'dot' => ['seo.og'];
        yield 'trailing newline' => ["meta\n"];
        yield 'cyrillic' => ['мета'];
    }

    #[DataProvider('badSectionNames')]
    public function testSectionNameMustBeLowercaseIdentifierAndNotFormatVersion(string $name): void
    {
        $d = new Document();
        try {
            $d->section($name, ['type' => 'object'], [], 'x', 'X.');
            self::fail('LogicException expected for ' . json_encode($name));
        } catch (\LogicException $e) {
            self::assertStringContainsString('Bad document section name', $e->getMessage());
        }
        self::assertSame([], $d->sections(), 'раздел не объявлен');
        self::assertSame(['format_version' => TRL_FORMAT_VERSION], $d->skeleton(), 'format_version скелета не перебит');
    }

    public function testValidSectionNames(): void
    {
        $d = new Document();
        foreach (['a', 'seo', 'jsonld', 'tree2', 'expiry_rules', 'a_1_b'] as $name) {
            $d->section($name, ['type' => 'object'], [], 'x', 'X.');
        }
        self::assertSame(['a', 'seo', 'jsonld', 'tree2', 'expiry_rules', 'a_1_b'], array_keys($d->sections()));
    }
}
