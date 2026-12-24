<?php

declare(strict_types=1);

namespace App\Modules\Rates\Enums;

/**
 * Which of a source's prices a currency's rate is read from: the last trade, the best bid (buy) or ask (sell) of an
 * exchange's book, their middle — or, of a source that gives two prices without saying which is which (Sarfe's money),
 * the higher or the lower, named by value alone. A quote without the side asked gives its last price, else its middle
 * (RateQuote::price()).
 */
enum RateSide: string
{
    case Last = 'last';
    case Buy = 'buy';
    case Sell = 'sell';
    case Mid = 'mid';
    case Higher = 'higher';
    case Lower = 'lower';

    /** Its name on the owner's screens. */
    public function label(): string
    {
        return match ($this) {
            self::Last => 'آخرین معامله',
            self::Buy => 'بهترین پیشنهاد خریداران (قیمتی که صرافی از شما می‌خرد)',
            self::Sell => 'بهترین پیشنهاد فروشندگان (قیمتی که صرافی به شما می‌فروشد)',
            self::Mid => 'میانه پیشنهاد خریداران و فروشندگان',
            self::Higher => 'قیمت بالاتر',
            self::Lower => 'قیمت پایین‌تر',
        };
    }
}
