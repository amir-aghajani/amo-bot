<?php

declare(strict_types=1);

namespace App\Support\Prices;

/**
 * Where a customer reads a price, each shown in the style the shop chose for it («نمایش قیمت»: its main or its custom
 * one): the bot's messages, the bot's buttons, and the web — the mini app, the shop's website and the Store API they
 * read, one display. Admins read full Toman everywhere (Money::format()).
 */
enum PriceSurface: string
{
    case BotMessages = 'bot_messages';
    case BotButtons = 'bot_buttons';
    case Web = 'web';

    public function label(): string
    {
        return match ($this) {
            self::BotMessages => 'پیام‌های ربات',
            self::BotButtons => 'دکمه‌های ربات',
            self::Web => 'مینی‌اپ و وب‌سایت',
        };
    }
}
