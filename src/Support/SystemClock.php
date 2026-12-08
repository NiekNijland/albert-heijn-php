<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

final class SystemClock implements ClockInterface
{
    public function now(): int
    {
        return time();
    }

    public function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        usleep($milliseconds * 1000);
    }
}
