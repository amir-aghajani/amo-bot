<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Support\JalaliMonth;
use App\Support\Persian;
use App\Support\Prices\PriceStyle;

/**
 * An agent's terms of selling as the bot words them (Agency\Services\AgencyStanding), a line each — the agency group's
 * «پایان نمایندگی», «کف خرید ماهانه» or «خرید این ماه», and «فروش متوقف» — and, under their account, «درخواست تمدید در
 * حال بررسی»: under a notice of their terms (CustomerNotifier) and under their account (AgencyHandler). In the main shop,
 * whose texts they are.
 */
final class AgencyTermLines
{
    public function __construct(private readonly BotTexts $texts) {}

    /**
     * Under a notice of the agent's terms (approved, changed): their agency's end and their minimum, in `$style` (the
     * message style the agent reads; full Toman without one); '' for neither.
     */
    public function terms(?Bot $bot, ?PriceStyle $style = null): Html|string
    {
        if ($bot === null) {
            return '';
        }
        $style ??= PriceStyle::canonical();

        return $this->lines($bot, $bot->monthly_minimum === null ? null : $this->texts->part(BotText::AgencyMinimumLine, ['minimum' => $style->format($bot->monthly_minimum)]));
    }

    /**
     * Under the agent's account: their agency's end — and, `$renewalPending`, that their request for it to be moved on
     * waits —, `$month`'s traffic bought (`$purchased`) against their minimum, in `$style` as terms(), and why their bot
     * sells nothing now; '' while there is none of these.
     */
    public function standing(Bot $bot, JalaliMonth $month, string $purchased, bool $renewalPending = false, ?PriceStyle $style = null): Html
    {
        $suspension = $bot->sellingSuspension();
        $style ??= PriceStyle::canonical();

        return $this->lines(
            $bot,
            $renewalPending ? $this->texts->part(BotText::AgencyRenewalPending) : null,
            $bot->monthly_minimum === null ? null : $this->texts->part(BotText::AgencyMonthLine, ['month' => $month->name(), 'purchased' => $style->format($purchased), 'minimum' => $style->format($bot->monthly_minimum)]),
            $suspension === null ? null : $this->texts->part(BotText::AgencySellingLine, ['reason' => $suspension->words()]),
        );
    }

    /** The end's line, then `$more` that are given. */
    private function lines(Bot $bot, ?Html ...$more): Html
    {
        return Html::lines(...array_filter([
            $bot->agency_expires_at === null ? null : $this->texts->part(BotText::AgencyExpiryLine, ['date' => Persian::date($bot->agency_expires_at, withTime: true)]),
            ...$more,
        ]));
    }
}
