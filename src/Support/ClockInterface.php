<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

interface ClockInterface
{
    /**
     * Current unix time in whole seconds.
     */
    public function now(): int;

    public function sleepMilliseconds(int $milliseconds): void;
}
