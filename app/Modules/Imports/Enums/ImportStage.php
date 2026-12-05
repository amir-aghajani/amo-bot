<?php

declare(strict_types=1);

namespace App\Modules\Imports\Enums;

/**
 * The stages an import writes in, in this order: the servers its panels are added as, the customer groups, the
 * customers (then, once they all are, who brought whom), the plans, the services, the tests the customers took, the
 * codes, the channels, the cards, the payment methods with who may use them and their cashback, the settings, the
 * tutorials, the tickets and the premium emoji — each thing after what it names.
 */
enum ImportStage: string
{
    case Servers = 'servers';
    case Groups = 'groups';
    case Customers = 'customers';
    case Referrals = 'referrals';
    case Plans = 'plans';
    case Services = 'services';
    case TestUsage = 'test_usage';
    case DiscountCodes = 'discount_codes';
    case GiftCodes = 'gift_codes';
    case Channels = 'channels';
    case Cards = 'cards';
    case PaymentMethods = 'payment_methods';
    case MethodRules = 'method_rules';
    case Cashback = 'cashback';
    case Settings = 'settings';
    case Tutorials = 'tutorials';
    case Tickets = 'tickets';
    case Emojis = 'emojis';

    /** The stage after this one; null after the last. */
    public function next(): ?self
    {
        $cases = self::cases();
        $at = array_search($this, $cases, true);

        return $cases[$at + 1] ?? null;
    }

    /** In the owner's words, as the progress shows it. */
    public function label(): string
    {
        return match ($this) {
            self::Servers => 'سرورها',
            self::Groups => 'گروه‌های مشتری',
            self::Customers => 'مشتری‌ها',
            self::Referrals => 'معرفی‌ها',
            self::Plans => 'پلن‌ها',
            self::Services => 'سرویس‌ها',
            self::TestUsage => 'تست‌های گرفته‌شده',
            self::DiscountCodes => 'کدهای تخفیف',
            self::GiftCodes => 'کدهای هدیه',
            self::Channels => 'کانال‌های اجباری',
            self::Cards => 'کارت‌های بانکی',
            self::PaymentMethods => 'روش‌های پرداخت',
            self::MethodRules => 'دسترسی به روش‌های پرداخت',
            self::Cashback => 'کش‌بک',
            self::Settings => 'تنظیمات ربات',
            self::Tutorials => 'آموزش‌ها',
            self::Tickets => 'تیکت‌ها',
            self::Emojis => 'ایموجی‌های پرمیوم',
        };
    }
}
