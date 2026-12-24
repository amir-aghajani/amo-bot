<?php

declare(strict_types=1);

namespace App\Modules\Rates\Enums;

/**
 * The currencies a price may be written in, or a payment method may ask in: Toman (IRT) — the shop's base, its ledger —
 * and the foreign ones the owner may switch on in «نرخ ارز», each with its Persian name, its Latin sign, the decimals an
 * amount of it carries (its scale: what a customer pays is rounded up to it) and its kind. The dollar (the cash market's)
 * and Tether are two currencies. The value is stored (`exchange_rates.currency`, a price's currency), so it never
 * changes. Not Support\Prices\PriceCurrency: that is how Toman is shown.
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
            self::TON => 'تون‌کوین',
            self::LTC => 'لایت‌کوین',
            self::DOGE => 'دوج‌کوین',
        };
    }

    /** Its sign in Latin script, beside an amount («5.00 $»); a crypto's is its ticker. */
    public function symbol(): string
    {
        return match ($this) {
            self::IRT => 'IRT',
            self::USD => '$',
            self::EUR => '€',
            self::GBP => '£',
            self::TRY => '₺',
            default => $this->value,
        };
    }

    /** Decimals an amount of it carries: none for Toman, cents for money, a coin's own. */
    public function scale(): int
    {
        return match ($this) {
            self::IRT => 0,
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
            default => CurrencyKind::Crypto,
        };
    }

    public function isBase(): bool
    {
        return $this === self::IRT;
    }

    /** The most whole units an amount typed in it has, in digits: Toman twelve, the others nine. */
    public function wholeDigits(): int
    {
        return $this->isBase() ? 12 : self::WHOLE_DIGITS;
    }

    /**
     * Every currency but Toman, in the catalog's order: the ones the owner may switch on.
     *
     * @return list<self>
     */
    public static function foreign(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $currency): bool => !$currency->isBase()));
    }
}
