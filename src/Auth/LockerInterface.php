<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

/**
 * Optional hook for token stores that are shared between processes. When the store implements it, every token
 * acquisition, refresh, invalidation and logout for a profile runs between lock() and the returned release callback.
 */
interface LockerInterface
{
    /**
     * Blocks (or throws an AhException with reason token_busy) until the profile lock is held.
     *
     * @return callable(): void release callback
     */
    public function lock(string $profile): callable;
}
