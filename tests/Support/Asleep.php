<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;

/**
 * A process asleep past its hold of a service while a panel had its call, others at work on the service meanwhile, that
 * wakes and goes on: two processes played in one.
 */
trait Asleep
{
    /**
     * The next `$call` to a panel takes an hour, `$meanwhile` done by others by then — once the panel carried it out, before
     * what the shop next writes on a service, or, `$before`, just before the panel gets it. Once; the answer says whether
     * it came to that.
     *
     * @param \Closure(): mixed $meanwhile
     * @return \Closure(): bool
     */
    private function asleepOn(string $call, \Closure $meanwhile, bool $before = false): \Closure
    {
        $asked = $slept = false;
        $sleep = static function () use (&$slept, $meanwhile): void {
            $slept = true;
            FakeProvider::$onCall = null;
            Carbon::setTestNow(now()->addHour());
            $meanwhile();
        };
        FakeProvider::$onCall = static function (int $server, string $made) use ($call, $before, &$asked, $sleep): void {
            $asked = $asked || $made === $call;
            if ($asked && $before) {
                $sleep();
            }
        };
        $write = 'update ' . self::sqlTable('subscriptions');
        $this->db()->beforeExecuting(static function (string $query) use (&$asked, &$slept, $write, $sleep): void {
            if ($asked && !$slept && str_starts_with($query, $write)) {
                $sleep();
            }
        });

        return static function () use (&$slept): bool {
            return $slept;
        };
    }
}
