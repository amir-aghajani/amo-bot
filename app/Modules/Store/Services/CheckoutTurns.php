<?php

declare(strict_types=1);

namespace App\Modules\Store\Services;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Core\Support\Sleeper;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Store\Contracts\Door;
use App\Modules\Users\Models\User;

/**
 * An ordering request begun: one at a time for each Idempotency-Key, and through the mini app held to the bot's gates
 * (CustomerGates::holdBackOrder()). A request made again while the first is still under way (its answer lost, a price or a
 * gift changed since) would else be judged before the first has paid: refused, its caller makes a new attempt under a new
 * key — and the first pays all the same, so one wish is paid twice. It waits its turn instead, and is judged by what the
 * first did.
 *
 * A turn is a RateLimiter window of one attempt: a process that died in it holds it HELD seconds at most.
 */
final class CheckoutTurns
{
    public const UNDER_WAY = 'درخواست قبلی همین سفارش هنوز در حال انجام است؛ چند ثانیه دیگر دوباره امتحان کنید.';

    /** The longest a turn is held, in seconds: far past what a request takes to pay. */
    private const HELD = 120;

    /** How often a waiting request asks for its turn, how many times, and when it is told to come back (seconds). */
    private const EVERY_MICROSECONDS = 250_000;
    private const TRIES = 20;
    private const RETRY_AFTER = 5;

    public function __construct(
        private readonly RateLimiter $limiter,
        private readonly OrderService $orders,
        private readonly CustomerGates $gates,
        private readonly Sleeper $sleeper,
    ) {}

    /**
     * `$step` — the order of `$type` made and paid — in the turn of the customer's key, once the bot's gates let them
     * order through `$door`. A key whose order can be paid no more asks neither: that order is the answer (its delivery
     * may take its panel a while), whatever a gate says since.
     *
     * @template T
     * @param \Closure(): T $step
     * @return T
     * @throws TooManyAttemptsException 429: the first is still under way; nothing is known of it yet
     * @throws ValidationException 422 on `status`: a gate
     */
    public function take(Door $door, User $customer, OrderType $type, string $key, \Closure $step): mixed
    {
        $turn = 'checkout|turn|' . $customer->id . '|' . $key;
        for ($try = 1; $this->limiter->hit($turn, self::HELD) !== 1; $try++) {
            if ($this->decided($customer, $key) !== null) {
                return $step();
            }
            if ($try === self::TRIES) {
                throw new TooManyAttemptsException(self::UNDER_WAY, self::RETRY_AFTER);
            }
            $this->sleeper->usleep(self::EVERY_MICROSECONDS);
        }

        try {
            if ($this->decided($customer, $key) === null) {
                $this->gates->holdBackOrder($door, $customer, $type);
            }

            return $step();
        } finally {
            // The window forgotten, not one attempt given back: those who waited counted theirs in it.
            $this->limiter->clear($turn);
        }
    }

    /** The order the customer's key came to once it can be paid no more (paid, with support, or closed); null before. */
    public function decided(User $customer, string $key): ?Order
    {
        $order = $this->orders->keyed($customer, $key);

        return $order === null || Order::payable()->whereKey($order->id)->exists() ? null : $order;
    }
}
