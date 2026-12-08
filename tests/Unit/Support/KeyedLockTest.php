<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Support;

use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\KeyedLock;
use NiekNijland\AlbertHeijn\Support\ProfileName;
use NiekNijland\AlbertHeijn\Support\SystemClock;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KeyedLockTest extends TestCase
{
    use AhAssertions;

    public function test_runs_the_callback_and_releases_the_key(): void
    {
        $lock = new KeyedLock;

        $this->assertSame(1, $lock->run('a', static fn (): int => 1, 'busy'));
        $this->assertSame(2, $lock->run('a', static fn (): int => 2, 'busy'));
    }

    public function test_reentry_for_the_same_key_fails_fast_but_other_keys_are_free(): void
    {
        $lock = new KeyedLock;

        $result = $lock->run('a', function () use ($lock): string {
            $this->assertSame('ok', $lock->run('b', static fn (): string => 'ok', 'busy'));
            $error = $this->assertAhError(Reason::TokenBusy, static fn (): mixed => $lock->run('a', static fn (): null => null, 'Try later.'));
            $this->assertSame('Try later.', $error->getMessage());

            return 'done';
        }, 'busy');

        $this->assertSame('done', $result);
    }

    public function test_the_key_is_released_after_an_exception(): void
    {
        $lock = new KeyedLock;

        try {
            $lock->run('a', static fn (): never => throw new RuntimeException('boom'), 'busy');
        } catch (RuntimeException) {
        }

        $this->assertTrue($lock->run('a', static fn (): bool => true, 'busy'));
    }

    public function test_profile_names_are_validated(): void
    {
        ProfileName::assertValid('personal_1-x');
        ProfileName::assertPersonal('personal');

        foreach (['', 'a b', 'é', str_repeat('a', 65), "a\n", 'a/b'] as $name) {
            $this->assertAhError(Reason::InvalidArgument, static fn () => ProfileName::assertValid($name));
        }

        $this->assertAhError(Reason::InvalidArgument, static fn () => ProfileName::assertPersonal('anonymous'));
    }

    public function test_system_clock_reports_time_and_sleeps_only_for_positive_durations(): void
    {
        $clock = new SystemClock;
        $before = time();

        $clock->sleepMilliseconds(0);
        $clock->sleepMilliseconds(-5);
        $clock->sleepMilliseconds(1);

        $this->assertGreaterThanOrEqual($before, $clock->now());
        $this->assertLessThanOrEqual($before + 2, $clock->now());
    }
}
