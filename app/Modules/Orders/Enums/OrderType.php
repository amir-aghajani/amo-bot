<?php

declare(strict_types=1);

namespace App\Modules\Orders\Enums;

use App\Support\Persian;

/** What an order buys. */
enum OrderType: string
{
    case Purchase = 'purchase';         // a new service from a plan
    case Renewal = 'renewal';           // another term of a service the customer has
    case WalletTopUp = 'wallet_topup';  // Toman for the wallet
    case Traffic = 'traffic';           // an agent's traffic, for the services their own bot sells (main bot only)
    case ExtraTraffic = 'extra_traffic'; // traffic bought on top of a service the customer has
    case ExtraTime = 'extra_time';       // days bought on top of a service the customer has
    case ExtraDevices = 'extra_devices'; // devices (its IP limit) bought on top of a service the customer has
    case Usage = 'usage';               // a customer's month of «پرداخت به ازای مصرف» wallet charges, gathered in one

    /**
     * What a customer buys for themselves: what discounts apply to, and what loyalty, cashback and the nightly draw count.
     * Never a wallet top-up (its amount is what it buys) nor an agent's traffic (their level's price is the price) — nor a
     * month's usage, which no discount sees (it was charged as it was used).
     */
    public const FOR_THEMSELVES = [self::Purchase->value, self::Renewal->value, self::ExtraTraffic->value, self::ExtraTime->value, self::ExtraDevices->value];

    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'خرید',
            self::Renewal => 'تمدید',
            self::WalletTopUp => 'شارژ کیف پول',
            self::Traffic => 'خرید حجم نمایندگی',
            self::ExtraTraffic => 'حجم اضافه',
            self::ExtraTime => 'زمان اضافه',
            self::ExtraDevices => 'کاربر اضافه',
            self::Usage => 'پرداخت به ازای مصرف',
        };
    }

    /**
     * What a checkout or a delivery that meets a month's usage order throws: its rollup writes it fulfilled, with its
     * payment (Metering\Services\UsageRollup), so neither ever has one.
     */
    public static function usageNotDelivered(): \LogicException
    {
        return new \LogicException("A month's usage order is written fulfilled by its rollup: it is never paid at a checkout, nor delivered.");
    }

    /** Whether the customer buys it for themselves (FOR_THEMSELVES). */
    public function forThemselves(): bool
    {
        return in_array($this->value, self::FOR_THEMSELVES, true);
    }

    /** FOR_THEMSELVES in words, for a refusal: «خرید، تمدید، حجم اضافه، زمان اضافه یا کاربر اضافه». */
    public static function forThemselvesInWords(): string
    {
        return Persian::either(array_map(static fn(string $type): string => self::from($type)->label(), self::FOR_THEMSELVES));
    }

    /**
     * Types as an API takes them, for its refusal: «purchase، renewal یا extra_traffic».
     *
     * @param list<self> $types
     */
    public static function valuesInWords(array $types): string
    {
        return Persian::either(array_map(static fn(self $type): string => $type->value, $types));
    }

    /**
     * An order for a service the customer already has — a renewal, or extra traffic, time or devices —: its
     * `subscription_id` is set from the start and its server is the service's.
     */
    public function forService(): bool
    {
        return match ($this) {
            self::Renewal, self::ExtraTraffic, self::ExtraTime, self::ExtraDevices => true,
            self::Purchase, self::WalletTopUp, self::Traffic, self::Usage => false,
        };
    }
}
