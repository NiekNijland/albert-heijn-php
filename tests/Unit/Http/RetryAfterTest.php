<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Http;

use NiekNijland\AlbertHeijn\Http\RetryAfter;
use PHPUnit\Framework\TestCase;

final class RetryAfterTest extends TestCase
{
    public function test_seconds_are_returned_as_they_are(): void
    {
        $this->assertSame(0, RetryAfter::parse('0', 100));
        $this->assertSame(120, RetryAfter::parse('120', 100));
    }

    public function test_http_dates_are_measured_against_the_injected_clock(): void
    {
        $now = gmmktime(12, 0, 0, 9, 14, 2026);

        $this->assertSame(120, RetryAfter::parse('Mon, 14 Sep 2026 12:02:00 GMT', $now));
        $this->assertSame(0, RetryAfter::parse('Mon, 14 Sep 2026 11:00:00 GMT', $now));
    }

    public function test_anything_else_is_ignored(): void
    {
        foreach (['', 'soon', '-5', '1.5', ' 5', 'Tue, 14 Sep 2026 12:02:00 GMT', 'Mon, 14 Sep 2026 12:02:00 UTC', '5 seconds'] as $header) {
            $this->assertNull(RetryAfter::parse($header, 0), $header);
        }
    }
}
