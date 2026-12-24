<?php

declare(strict_types=1);

namespace App\Modules\Metering\Services;

use App\Core\Database\Transitions;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Enums\NoticeSubject;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Support\Money;
use App\Support\Traffic;
use Psr\Log\LoggerInterface;

/**
 * What a metered service's customer is told of their wallet («پرداخت به ازای مصرف»), for the meter to call after its
 * commits: the low-balance reminder (check(): once the wallet pays for fewer GB than the shop's «یادآوری کم شدن موجودی»
 * at the service's price, told once — `meter_warned_at` — and again only after the balance rose past that by the least
 * charge, so a small credit and the next charge never tell it back and forth), and the service switched off for the
 * balance and on again (switchedOff(), switchedOn(): the meter decides when, as its panel takes the switch). What the
 * doors show beside it asks the same rule (isLow()). Each is read and told in the service's shop, and never breaks the
 * meter: a failure is logged.
 */
final class UsageWarnings
{
    public function __construct(
        private readonly MeteringSettings $settings,
        private readonly CustomerNotifier $notifier,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * After a charge (Meter::settle()): the service's customer told, once, that their wallet pays for little more of it —
     * while it runs, and something is left to pay with: none left, the switch-off's notice follows —, or the reminder made
     * ready to be told again, the balance having risen past it by the least charge.
     */
    public function check(Subscription $subscription): void
    {
        $this->safely($subscription, 'low-balance reminder', function () use ($subscription): void {
            $service = Subscription::query()->with(['plan', 'user'])->find($subscription->id);
            $line = $service !== null && $service->isMetered() ? $this->line($service) : null;
            $price = $service !== null ? Meter::priceOf($service) : null;
            if ($service === null || $line === null || $price === null) {
                return;
            }
            $room = $this->room(Meter::walletLeft($service->user));
            $warned = $service->meter_warned_at;

            if (self::low($room, $line)) {
                if ($warned === null && $service->status === SubscriptionStatus::Active && $service->meter_off_at === null && Transitions::claim($service, 'meter_warned_at')) {
                    $this->notifier->usageLow($service, $price, self::covered($room, $price));
                }
            } elseif ($warned !== null && Money::compare($room, Money::add($line, $this->settings->leastCharge())) > 0) {
                Subscription::query()->whereKey($service->id)->where('meter_warned_at', $warned)->update(['meter_warned_at' => null]);
            }
        });
    }

    /**
     * Whether the metered service runs and its customer's wallet runs low for it, by the reminder's rule (check()); never
     * with the reminder off. `$left`: their wallet as a list worked it out (Meter::walletsLeft()), else read now.
     *
     * @param numeric-string|null $left
     */
    public function isLow(Subscription $subscription, ?string $left = null): bool
    {
        if (!$subscription->isMetered() || $subscription->status !== SubscriptionStatus::Active || $subscription->meter_off_at !== null) {
            return false;
        }

        return CurrentBot::run((int) $subscription->bot_id, function () use ($subscription, $left): bool {
            $line = $this->line($subscription);
            $left ??= $line === null ? null : Meter::customerLeft($subscription);

            return $left !== null && $line !== null && self::low($this->room($left), $line);
        });
    }

    /**
     * What a wallet with `$left` in it once its services' unpaid traffic is taken (Meter::walletsLeft()) still pays before
     * the current shop stops them.
     *
     * @param numeric-string $left
     * @return numeric-string
     */
    public function room(string $left): string
    {
        return Money::subtract($left, $this->settings->stopBalance());
    }

    /**
     * Something left to pay with, but under the reminder's line.
     *
     * @param numeric-string $room
     * @param numeric-string $line
     */
    private static function low(string $room, string $line): bool
    {
        return Money::isPositive($room) && Money::compare($room, $line) < 0;
    }

    /**
     * What the wallet must pay for the service's «یادآوری کم شدن موجودی» GB at its price — null with the reminder off, or
     * no price to charge at.
     *
     * @return numeric-string|null
     */
    private function line(Subscription $subscription): ?string
    {
        $price = Meter::priceOf($subscription->loadMissing('plan'));
        $gb = $this->settings->warnGb();

        return $price === null || $gb <= 0 ? null : Money::times($price, $gb);
    }

    /**
     * The meter switched the service off, or it is off now for another reason (`meter_off_reason`): its customer is told
     * their wallet ran out, with a top-up button where their shop takes top-ups — or, off for the agent's traffic (no
     * top-up of theirs helps), that it is off for a while. Not `$decided` just now (its panel took a switch decided
     * earlier — or one of the panel's own was put right, which is no news of theirs): only while they were not told of it.
     */
    public function switchedOff(Subscription $subscription, bool $decided = true): void
    {
        $this->safely($subscription, 'switch-off notice', function () use ($subscription, $decided): void {
            $told = $decided ? null : self::lastTold($subscription);
            $since = $subscription->meter_off_at;
            if ($told?->type !== NoticeType::UsageOff || ($since !== null && $told->created_at?->lt($since) === true)) {
                $this->notifier->usageOff($subscription, wallet: Meter::reasonOf($subscription) !== Meter::POOL);
            }
        });
    }

    /**
     * The meter switched it back on once the balance paid for it again: they are told. Not `$decided` just now, only when
     * the last they were told is that it is off: a client its panel had switched off by itself is switched on unsaid.
     */
    public function switchedOn(Subscription $subscription, bool $decided = true): void
    {
        $this->safely($subscription, 'switch-on notice', function () use ($subscription, $decided): void {
            if ($decided || self::lastTold($subscription)?->type === NoticeType::UsageOff) {
                $this->notifier->usageOn($subscription);
            }
        });
    }

    /** The last notice its customer was sent of its switch: off, or on again; null for none (kept: Notices). */
    private static function lastTold(Subscription $subscription): ?Notification
    {
        return Notification::query()
            ->where('user_id', $subscription->user_id)
            ->whereIn('type', [NoticeType::UsageOff->value, NoticeType::UsageOn->value])
            ->where('subject_type', NoticeSubject::Subscription->value)
            ->where('subject_id', $subscription->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The bytes `$room` Toman pays for at `$price` a GB, whole bytes down (none for none).
     *
     * @param numeric-string $room
     * @param numeric-string $price
     */
    public static function covered(string $room, string $price): int
    {
        if (!Money::isPositive($room) || !Money::isPositive($price)) {
            return 0;
        }

        return (int) bcdiv(bcmul($room, (string) Traffic::GIGABYTE, Money::SCALE), $price, 0);
    }

    /**
     * `$work` in the service's shop; what breaks logged, never thrown at the meter.
     *
     * @param \Closure(): void $work
     */
    private function safely(Subscription $subscription, string $what, \Closure $work): void
    {
        try {
            CurrentBot::run((int) $subscription->bot_id, $work);
        } catch (\Throwable $e) {
            $this->logger->error('The {what} of service {id} failed: {message}', ['what' => $what, 'id' => $subscription->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }
}
