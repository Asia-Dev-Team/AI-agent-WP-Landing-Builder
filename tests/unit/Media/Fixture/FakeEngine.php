<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Tests\Media\Fixture;

use AsiaDevTeam\LandingBuilder\Media\Engine\EngineInterface;

/** Движок производных без обработки картинок: пишет маркер «FAKE mime WxH», считает вызовы. */
final class FakeEngine implements EngineInterface
{
    /** @var list<array> */
    public array $rendered = [];

    public int $calls = 0;

    /** @param list<string> $formats */
    public function __construct(public array $formats = ['image/avif', 'image/webp', 'image/jpeg', 'image/png'], public ?string $failWith = null)
    {
    }

    public function name(): string
    {
        return 'fake';
    }

    public function supports(string $mime): bool
    {
        return in_array($mime, $this->formats, true);
    }

    public function render(string $src, array $outputs, float $deadline): array
    {
        $this->calls++;
        $out = [];
        foreach ($outputs as $o) {
            if (microtime(true) >= $deadline) {
                $out[$o['key']] = ['ok' => false, 'skipped' => true];
                continue;
            }
            if ($this->failWith !== null) {
                $out[$o['key']] = ['ok' => false, 'error' => $this->failWith];
                continue;
            }
            $data = "FAKE {$o['mime']} {$o['w']}x{$o['h']} q{$o['q']} crop " . implode(',', $o['crop']);
            file_put_contents($o['tmp'], $data);
            $this->rendered[] = $o;
            $out[$o['key']] = ['ok' => true, 'w' => $o['w'], 'h' => $o['h'], 'bytes' => strlen($data)];
        }
        return $out;
    }
}
