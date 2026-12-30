<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Panel\Backups;

use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;

/**
 * What a backup holds, as the panel words it (components/backups/table-names.ts): each table by the name the panel gives
 * what it keeps — one a later version adds shown as the database names it —, and a backup's shop in a sentence.
 */
final class Tables
{
    /** Every table a backup holds, by its name in the panel (a shop's own, a shop's by their parent, the owner's). */
    private const NAMES = [
        'settings' => 'تنظیمات',
        'users' => 'کاربران',
        'wallet_transactions' => 'تراکنش‌های کیف پول',
        'wallet_transfers' => 'انتقال‌های موجودی',
        'customer_groups' => 'گروه‌های کاربران',
        'websites' => 'وب‌سایت',
        'mini_apps' => 'مینی‌اپ',
        'account_merges' => 'حساب‌های ادغام‌شده',
        'notifications' => 'اعلان‌های مشتری‌ها',
        'plan_categories' => 'دسته‌بندی‌ها',
        'plans' => 'پلن‌ها',
        'subscriptions' => 'اشتراک‌ها',
        'test_accounts' => 'اکانت‌های تست',
        'payment_methods' => 'روش‌های پرداخت',
        'payment_cards' => 'کارت‌های بانکی',
        'payment_method_users' => 'لیست سفید و سیاه روش‌های پرداخت',
        'discount_codes' => 'کدهای تخفیف',
        'sales' => 'فروش‌های ویژه',
        'loyalty_tiers' => 'سطوح وفاداری',
        'cashback_rules' => 'قوانین کش‌بک',
        'wheel_prizes' => 'جوایز گردونه',
        'gift_offers' => 'هدیه‌های همراه خرید',
        'orders' => 'سفارش‌ها',
        'order_gifts' => 'هدیه‌های سفارش‌ها',
        'gift_codes' => 'کدهای هدیه',
        'wheel_spins' => 'چرخش‌های گردونه',
        'cashbacks' => 'کش‌بک‌ها',
        'lottery_draws' => 'قرعه‌کشی‌ها',
        'payments' => 'پرداخت‌ها',
        'usage_charges' => 'برداشت‌های مصرف',
        'deposits' => 'واریزهای پیامکی',
        'referral_commissions' => 'پورسانت‌ها',
        'referral_bonuses' => 'هدیه‌های شروع',
        'referral_rewards' => 'جایزه‌های دعوت',
        'referral_alerts' => 'هشدارهای زیرمجموعه فیک',
        'tickets' => 'تیکت‌ها',
        'reviews' => 'نظرات',
        'tutorial_platforms' => 'دستگاه‌های آموزش',
        'tutorial_guides' => 'آموزش‌ها',
        'tutorial_media' => 'رسانه‌های آموزش',
        'bot_channels' => 'کانال‌ها',
        'broadcasts' => 'پیام‌های همگانی',
        'report_chats' => 'گروه گزارش‌ها',
        'report_topics' => 'تاپیک‌های گروه گزارش‌ها',
        'custom_emojis' => 'ایموجی‌های پرمیوم',
        'import_links' => 'آنچه از ربات قبلی آمده',
        'customer_group_user' => 'اعضای گروه‌های کاربران',
        'payment_card_groups' => 'گروه‌های کارت‌های بانکی',
        'plan_servers' => 'سرورهای پلن‌ها',
        'plan_server_inbounds' => 'اینباندهای پلن‌ها',
        'gift_items' => 'موارد هدیه‌های همراه خرید',
        'lottery_winners' => 'برنده‌های قرعه‌کشی',
        'ticket_messages' => 'پیام‌های تیکت',
        'broadcast_pins' => 'پین‌های پیام همگانی',
        'bots' => 'ربات‌ها',
        'sequences' => 'شماره‌گذاری‌ها',
        'agency_levels' => 'سطح‌های نمایندگی',
        'agency_requests' => 'درخواست‌های نمایندگی',
        'servers' => 'سرورها',
        'server_inbounds' => 'اینباندهای سرورها',
        'bot_hidden_servers' => 'سرورهای پنهان از نماینده‌ها',
        'grants' => 'هدیه‌های همگانی',
        'grant_parts' => 'بخش‌های هدیه‌های همگانی',
        'grant_shares' => 'سرویس‌های هدیه‌های همگانی',
        'server_migrations' => 'انتقال سرویس‌ها',
        'migration_failures' => 'سرویس‌های منتقل‌نشده',
        'migration_leftovers' => 'باقی‌مانده‌های انتقال',
        'traffic_transactions' => 'تراکنش‌های ترافیک',
        'imports' => 'انتقال‌ها از ربات دیگر',
        'import_problems' => 'آنچه در انتقال‌ها نیامد',
        'exchange_rates' => 'نرخ ارزها',
        'chain_wallets' => 'کیف پول‌های واریز مستقیم',
        'chain_transfers' => 'واریزهای دیده‌شده در شبکه',
        'chain_asks' => 'مبلغ‌های مخصوص پرداخت‌های مستقیم',
    ];

    /** A table by its name in the panel (HTML); one it has no name for, as the database names it. */
    public static function name(string $table): string
    {
        return isset(self::NAMES[$table]) ? Fmt::e(self::NAMES[$table]) : Fmt::code($table);
    }

    /**
     * A shop a backup is of, in a sentence (HTML): its bot's @username, else its title in quotes, else «این فروشگاه».
     *
     * @param array<string, mixed>|null $shop
     */
    private static function shop(?array $shop): string
    {
        if (is_string($shop['username'] ?? null) && $shop['username'] !== '') {
            return Fmt::ltr('@' . $shop['username']);
        }
        $title = $shop['title'] ?? $shop['name'] ?? null;

        return is_string($title) && $title !== '' ? '«' . Fmt::e($title) . '»' : 'این فروشگاه';
    }

    /**
     * What a backup of this scope holds, as a sentence's end (HTML).
     *
     * @param array<string, mixed> $status GET /backups's `backups` (or an inspection)
     */
    public static function holds(array $status): string
    {
        return self::subject($status) . (self::whole($status)
            ? ': همه فروشگاه‌ها، سرورها و نماینده‌ها'
            : ': فقط داده‌های همین فروشگاه، بدون فروشگاه‌های دیگر و سرورها');
    }

    /**
     * What a backup of this scope is of, named (HTML): «کل نصب», «فروشگاه @…».
     *
     * @param array<string, mixed> $status GET /backups's `backups` (or an inspection)
     */
    public static function subject(array $status): string
    {
        return self::whole($status) ? 'کل نصب' : 'فروشگاه ' . self::shop(Json::object($status, 'shop'));
    }

    /**
     * Whether it is of the whole installation, not of one shop.
     *
     * @param array<string, mixed> $status GET /backups's `backups` (or an inspection)
     */
    public static function whole(array $status): bool
    {
        return ($status['scope'] ?? '') === 'installation';
    }
}
