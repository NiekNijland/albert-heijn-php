<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Auth;

use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\AhException;

interface TokenStoreInterface
{
    /**
     * @throws AhException with reason token_storage when the stored value is unreadable
     */
    public function get(string $profile): ?TokenSet;

    /**
     * @throws AhException with reason token_storage when the value cannot be stored
     */
    public function put(string $profile, TokenSet $token): void;

    public function forget(string $profile): void;
}
