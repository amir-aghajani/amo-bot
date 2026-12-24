<?php

declare(strict_types=1);

namespace App\Modules\Settings\Services;

use App\Support\Prices\PriceStyle;
use App\Support\Prices\PriceSurface;

/**
 * The one door the code asks how a price is shown to a customer here: the style of a place (PriceSurface) in the shop
 * the code runs in (CurrentBot) — code that speaks for another shop runs in it —, read through Settings each time, so a
 * save is seen at once and no shop's style leaks into another's. Admins read full Toman (Money::format()) and never ask.
 */
final class PriceDisplay
{
    public function __construct(private readonly PriceSettings $settings) {}

    public function style(PriceSurface $surface): PriceStyle
    {
        return $this->settings->styleOf($surface);
    }

    /** The style of what the bot says to a customer: its messages, notices, reminders, the bot texts' amounts. */
    public function messages(): PriceStyle
    {
        return $this->style(PriceSurface::BotMessages);
    }

    /** The style of the bot's buttons a customer presses (a plan's, an amount's). */
    public function buttons(): PriceStyle
    {
        return $this->style(PriceSurface::BotButtons);
    }
}
