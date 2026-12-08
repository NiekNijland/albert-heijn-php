<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

use Closure;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;

/**
 * In-process mutual exclusion per key. PHP runs one call at a time, so the only way to interleave two operations on
 * the same key is re-entrancy (for example Fibers inside a custom transport). A second entry fails fast instead of
 * waiting. Cross-process locking is out of scope.
 */
final class KeyedLock
{
    /** @var array<string, true> */
    private array $held = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $key, Closure $callback, string $busyMessage): mixed
    {
        if (isset($this->held[$key])) {
            throw new AhException(Reason::TokenBusy, $busyMessage);
        }

        $this->held[$key] = true;

        try {
            return $callback();
        } finally {
            unset($this->held[$key]);
        }
    }
}
