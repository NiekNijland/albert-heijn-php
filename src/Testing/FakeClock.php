<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use NiekNijland\AlbertHeijn\Support\ClockInterface;

/**
 * Clock that never sleeps: it records every sleep and advances its own time instead.
 */
final class FakeClock implements ClockInterface
{
    /** @var list<int> */
    private array $sleeps = [];

    private int $milliseconds;

    public function __construct(int $now = 1_800_000_000)
    {
        $this->milliseconds = $now * 1000;
    }

    public function now(): int
    {
        return intdiv($this->milliseconds, 1000);
    }

    public function sleepMilliseconds(int $milliseconds): void
    {
        $this->sleeps[] = $milliseconds;
        $this->milliseconds += $milliseconds;
    }

    public function setNow(int $now): void
    {
        $this->milliseconds = $now * 1000;
    }

    /**
     * Sleep durations in milliseconds, in call order.
     *
     * @return list<int>
     */
    public function sleeps(): array
    {
        return $this->sleeps;
    }
}
