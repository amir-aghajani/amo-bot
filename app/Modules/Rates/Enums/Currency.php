<?php

declare(strict_types=1);

namespace App\Modules\Rates\Enums;

/**
 * The currencies a price may be written in, or a payment method may ask in: Toman (IRT) — the shop's base, its ledger —
 * and the foreign ones the owner may switch on in «نرخ ارز», each with its Persian name, its Latin sign, the decimals an
 * amount of it carries (its scale: what a customer pays is rounded up to it) and its kind. The dollar (the cash market's)
 * and Tether are two currencies. The Telegram Star (XTR) is none of that catalog (isListed()): a payment in the shop's
 * bot is asked in it, at a rate its method works out (Payments\Drivers\Stars), and nothing is priced in it. The value is
 * stored (`exchange_rates.currency`, a price's currency), so it never changes. Not Support\Prices\PriceCurrency: that is
 * how Toman is shown.
 */
enum Currency: string
{
    case IRT = 'IRT';
    case USD = 'USD';
    case EUR = 'EUR';
    case GBP = 'GBP';
    case AED = 'AED';
    case TRY = 'TRY';
    case USDT = 'USDT';
    case USDC = 'USDC';
    case BTC = 'BTC';
    case ETH = 'ETH';
    case TRX = 'TRX';
    case TON = 'TON';
    case LTC = 'LTC';
    case DOGE = 'DOGE';
    case XTR = 'XTR';

    /** The most whole units an amount typed in a foreign currency has: nine digits (Toman's twelve, Input::AMOUNT_MOST). */
    private const WHOLE_DIGITS = 9;

    /** Its name, as the owner and customers read it. */
    public function title(): string
    {
        return match ($this) {
            self::IRT => 'تومان',
            self::USD => 'دلار آمریکا',
            self::EUR => 'یورو',
            self::GBP => 'پوند',
            self::AED => 'درهم امارات',
            self::TRY => 'لیر ترکیه',
            self::USDT => 'تتر',
            self::USDC => 'یو اس دی کوین',
            self::BTC => 'بیت‌کوین',
            self::ETH => 'اتریوم',
            self::TRX => 'ترون',
            self::TON => 'گرام',
            self::LTC => 'لایت‌کوین',
            self::DOGE => 'دوج‌کوین',
            self::XTR => 'ستاره تلگرام',
        };
    }

    /** Its sign in Latin script, beside an amount («5.00 $»); a crypto's is its ticker, as exchanges list it now (TON's is GRAM). */
    public function symbol(): string
    {
        return match ($this) {
            self::IRT => 'IRT',
            self::USD => '$',
            self::EUR => '€',
            self::GBP => '£',
            self::TRY => '₺',
            self::TON => 'GRAM',
            default => $this->value,
        };
    }

    /**
     * What follows an amount of it in Latin script («5.00 USD»): its code — but for the two nobody knows by it: a Star's
     * («250 Stars»), and that of TON's coin, renamed since («1.2345 GRAM»).
     */
    public function unit(): string
    {
        return match ($this) {
            self::XTR => 'Stars',
            self::TON => $this->symbol(),
            default => $this->value,
        };
    }

    /** Decimals an amount of it carries: none for Toman and the Star, cents for money, a coin's own. */
    public function scale(): int
    {
        return match ($this) {
            self::IRT, self::XTR => 0,
            self::TON => 4,
            self::BTC, self::ETH, self::LTC => 8,
            default => 2,
        };
    }

    public function kind(): CurrencyKind
    {
        return match ($this) {
            self::IRT => CurrencyKind::Base,
            self::USD, self::EUR, self::GBP, self::AED, self::TRY => CurrencyKind::Fiat,
            self::XTR => CurrencyKind::InApp,
            default => CurrencyKind::Crypto,
        };
    }

    public function isBase(): bool
    {
        return $this === self::IRT;
    }

    /** Whether it is of the catalog: Toman, or one the owner may switch on in «نرخ ارز» and price in — not the Telegram Star. */
    public function isListed(): bool
    {
        return $this->kind() !== CurrencyKind::InApp;
    }

    /** The currency of the catalog with that code; null for none, the Telegram Star's among them. */
    public static function listed(string $code): ?self
    {
        $currency = self::tryFrom($code);

        return $currency?->isListed() === true ? $currency : null;
    }

    /** The most whole units an amount typed in it has, in digits: Toman twelve, the others nine. */
    public function wholeDigits(): int
    {
        return $this->isBase() ? 12 : self::WHOLE_DIGITS;
    }

    /**
     * The currencies a price may be written in: Toman first, then foreign().
     *
     * @return list<self>
     */
    public static function catalog(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $currency): bool => $currency->isListed()));
    }

    /**
     * Every currency of the catalog but Toman, in its order: the ones the owner may switch on.
     *
     * @return list<self>
     */
    public static function foreign(): array
    {
        return array_values(array_filter(self::catalog(), static fn(self $currency): bool => !$currency->isBase()));
    }
}
