<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests;

use Closure;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;

trait AhAssertions
{
    /**
     * Runs the callback, expects an AhException with the given reason and returns it for further assertions.
     */
    private function assertAhError(Reason $reason, Closure $callback): AhException
    {
        try {
            $callback();
        } catch (AhException $exception) {
            $this->assertSame($reason, $exception->reason, $exception->getMessage());

            return $exception;
        }

        $this->fail('Expected AhException with reason '.$reason->value.'.');
    }
}
