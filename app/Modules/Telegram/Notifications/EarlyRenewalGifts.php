<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Rewards\Services\EarlyRenewals;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Texts\Html;

/**
 * «تمدید زودهنگام» worded for the bot, where its customer decides — the service's screen and its expiry reminder —: what
 * renewing the service early brings, and until when (Rewards\Services\EarlyRenewals).
 */
final class EarlyRenewalGifts
{
    public function __construct(
        private readonly EarlyRenewals $early,
        private readonly GiftLines $lines,
        private readonly PriceDisplay $prices,
    ) {}

    /** RenewEarlyGifts for the service, in the current shop; '' when an early renewal of it brings nothing now. */
    public function of(Subscription $subscription): Html|string
    {
        $gifts = $this->early->of($subscription);

        return $gifts === null ? '' : $this->lines->early($gifts, $this->prices->messages());
    }
}
