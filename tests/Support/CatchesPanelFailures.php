<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Providers\Exceptions\ProviderException;

/** What a call to a panel throws, for a test of a connector; one that throws nothing fails the test. */
trait CatchesPanelFailures
{
    /** @param \Closure(): mixed $call */
    private static function failure(\Closure $call, string $case = ''): ProviderException
    {
        try {
            $call();
        } catch (ProviderException $e) {
            return $e;
        }

        self::fail(ltrim("{$case}: expected a ProviderException", ': '));
    }
}
