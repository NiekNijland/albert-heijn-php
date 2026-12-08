<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Support;

use NiekNijland\AlbertHeijn\Exception\AhException;

final class ProfileName
{
    public const string ANONYMOUS = 'anonymous';

    public static function assertValid(string $profile): void
    {
        if (preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $profile) !== 1) {
            throw AhException::invalidArgument('Profile names must contain 1–64 letters, digits, underscores or hyphens.');
        }
    }

    public static function assertPersonal(string $profile): void
    {
        self::assertValid($profile);

        if ($profile === self::ANONYMOUS) {
            throw AhException::invalidArgument('The anonymous profile is reserved for public browsing.');
        }
    }
}
