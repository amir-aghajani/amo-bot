<?php

declare(strict_types=1);

namespace App\Modules\Metering\Enums;

use App\Modules\Subscriptions\Enums\SubscriptionStatus;

/** Where a service paid as it is used («پرداخت به ازای مصرف») stands (Meter::stateOf()), as every screen says it. */
enum MeterState: string
{
    case Running = 'running';
    /** Off while its customer's wallet does not pay for it; a top-up switches it on. */
    case OffForBalance = 'off_for_balance';
    /** Paused because the traffic of the shop's agent is used up: what support reads of it (asSupport()), never the API's `state`. */
    case PoolOut = 'pool_out';
    /** Off though the wallet would pay: the agent's traffic, or a top-up the next run follows. */
    case Paused = 'paused';
    /** Switched off by support; no top-up switches it on. */
    case Disabled = 'disabled';
    /** Frozen with its server («توقف سرویس‌ها»): on again, if its wallet pays, once the server's services run. */
    case Frozen = 'frozen';

    /** The state as support reads it: a pause told apart by whether the agent's traffic is what it waits for (Meter::poolOut()). */
    public function asSupport(bool $poolOut): self
    {
        return $this === self::Paused && $poolOut ? self::PoolOut : $this;
    }

    /** Its name on the panels and in the mini app (METER_STATE in lib/subscriptions.ts is held to it), and in the bot's management. */
    public function label(): string
    {
        return match ($this) {
            self::Running => 'روشن',
            self::OffForBalance => 'خاموش به‌خاطر موجودی',
            self::PoolOut => 'خاموش به‌خاطر حجم نمایندگی',
            self::Paused => 'موقتا خاموش',
            self::Disabled => SubscriptionStatus::Disabled->label(),
            self::Frozen => SubscriptionStatus::Frozen->label(),
        };
    }
}
