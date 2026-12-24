<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;

/**
 * A plan as the bot's plan form holds it while it is being made or edited (PlanEditScreen keeps it in the chat): the
 * panel's request, field by field — the prices as typed in the plan's currency (`price_currency`: Toman unless the panel
 * set another, its prices then as written in it, `base_prices`, and its fixed prices kept as they are), the term in
 * hours, the server entries, the plan's own extras price list (null: the shop's; in the plan's currency) — and what it
 * was opened from. Sent whole in one save, as the panel's form is. Moved to another currency, every price written in the
 * one it leaves is emptied, to be typed anew (inCurrency()).
 *
 * A plan is by the term («زمانی») or by usage («پرداخت به ازای مصرف», `billing`): a usage plan's price is its one-time
 * creation fee («هزینه ساخت») and its price per GB (`gb_price`, in the plan's currency as its prices) what the wallet
 * pays for each GB its service uses — no term, no traffic, no renewals, no extras of its own (asKind()). The kind is
 * picked while no order or service points at the plan (`billing_fixed`, never sent: the save would refuse it).
 */
final class PlanDraft
{
    /** The panel's form tabs, each its fields' home: a refused field points at its tab. */
    public const TABS = ['details' => '🏷 مشخصات', 'quota' => '💰 قیمت و سهمیه', 'servers' => Icons::SERVERS . ' سرورها', 'extras' => Icons::EXTRAS . ' خرید اضافه'];

    /** Each field in the panel's words. */
    public const LABELS = [
        'name' => 'نام پلن',
        'billing' => 'نوع پلن',
        'emoji_id' => 'ایموجی پرمیوم نام',
        'category_id' => 'دسته',
        'description' => 'توضیحات',
        'checkout_note' => 'یادداشت پیش‌فاکتور',
        'button_style' => 'رنگ دکمه',
        'button_row' => 'پهنای دکمه',
        'badge' => 'برچسب',
        'is_active' => 'فعال',
        'for_purchase' => 'در خرید',
        'for_renewal' => 'در تمدید',
        'price' => 'قیمت',
        'gb_price' => 'قیمت هر گیگابایت',
        'first_purchase_price' => 'قیمت خرید اول',
        'agent_price' => 'قیمت نماینده',
        'price_currency' => 'ارز قیمت',
        'fixed_prices' => 'قیمت ثابت ارزی',
        'traffic_gb' => 'حجم',
        'duration_hours' => 'مدت اعتبار',
        'ip_limit' => 'تعداد کاربر',
        'servers' => 'سرورها',
        'extras' => 'خرید اضافه',
    ];

    /** The tab of each field the server may refuse (the panel's SECTION_OF); anything else is the servers'. */
    private const TAB_OF = [
        'updated_at' => 'details',
        'name' => 'details', 'billing' => 'details', 'emoji_id' => 'details', 'category_id' => 'details', 'description' => 'details', 'checkout_note' => 'details',
        'button_style' => 'details', 'button_row' => 'details', 'badge' => 'details', 'is_active' => 'details',
        'for_purchase' => 'details', 'for_renewal' => 'details',
        'price' => 'quota', 'gb_price' => 'quota', 'first_purchase_price' => 'quota', 'agent_price' => 'quota', 'price_currency' => 'quota', 'fixed_prices' => 'quota',
        'traffic_gb' => 'quota', 'duration_hours' => 'quota',
        'ip_limit' => 'quota',
        'servers' => 'servers',
        'extras' => 'extras',
    ];

    /** A plan's term the form starts from: 30 days. */
    private const TERM = 720;

    /** A usage plan's price, as its form names it: paid once, as its service is made. */
    public const FEE = 'هزینه ساخت';

    /** The prices of a usage plan in their own words: each its creation fee, for everyone, a first purchase, an agent. */
    private const USAGE_LABELS = ['price' => self::FEE, 'first_purchase_price' => self::FEE . ' خرید اول', 'agent_price' => self::FEE . ' نماینده'];

    /**
     * A new plan's draft: by the term, nothing typed, sold once saved — in purchases and renewals —, one device for 30
     * days, its button a whole row.
     *
     * @return array<string, mixed>
     */
    public static function fresh(): array
    {
        return [
            'name' => '',
            'billing' => PlanBilling::Term->value,
            'billing_fixed' => false,
            'emoji_id' => null,
            'category_id' => 0,
            'description' => '',
            'checkout_note' => '',
            'button_style' => null,
            'button_row' => 1,
            'badge' => null,
            'is_active' => true,
            'for_purchase' => true,
            'for_renewal' => true,
            'price' => null,
            'first_purchase_price' => null,
            'agent_price' => null,
            'gb_price' => null,
            'price_currency' => 'IRT',
            'fixed_prices' => [],
            'traffic_gb' => null,
            'duration_hours' => self::TERM,
            'ip_limit' => 1,
            'servers' => [],
            'extras' => null,
            'extras_kept' => null,
        ];
    }

    /**
     * A plan as the panel lists it, as its form opens it.
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    public static function of(array $plan): array
    {
        $category = Json::object($plan, 'category');
        $servers = [];
        foreach (Json::part($plan, 'servers') as $entry) {
            if (!is_array($entry) || !is_array($entry['server'] ?? null)) {
                continue;
            }
            $all = (bool) ($entry['all_inbounds'] ?? false);
            $servers[] = [
                'server_id' => (int) ($entry['server']['id'] ?? 0),
                'all_inbounds' => $all,
                'inbound_ids' => $all ? [] : array_values(array_map(static fn(mixed $inbound): int => is_array($inbound) ? (int) ($inbound['id'] ?? 0) : 0, Json::part($entry, 'inbounds'))),
            ];
        }
        // A plan priced in another currency is edited in it: its prices as written, never the Toman they come to — its own
        // extras prices too. Written prices that cannot be read leave its prices blank, to be typed again: its Toman would
        // be saved as so many units of the currency.
        $currency = is_string($plan['price_currency'] ?? null) ? $plan['price_currency'] : 'IRT';
        $prices = match (true) {
            $currency === 'IRT' => $plan,
            is_array($plan['base_prices'] ?? null) => $plan['base_prices'],
            default => [],
        };
        $extras = is_array($plan['extras'] ?? null) ? self::extrasOf($plan['extras'], $currency !== 'IRT') : null;
        // Its kind fixed once an order or a service points at it, as the save refuses a change then (counts: every shop's).
        $counts = is_array($plan['counts'] ?? null) ? $plan['counts'] : [];
        $billing = PlanBilling::tryFrom(is_string($plan['billing'] ?? null) ? $plan['billing'] : '') ?? PlanBilling::Term;

        return [
            // When it was last saved, sent back with the save: refused once anyone has saved it since (OpenedRow).
            'updated_at' => $plan['updated_at'] ?? null,
            'name' => (string) ($plan['name'] ?? ''),
            'billing' => $billing->value,
            'billing_fixed' => (int) ($counts['orders'] ?? 0) + (int) ($counts['subscriptions'] ?? 0) > 0,
            'emoji_id' => is_string($plan['emoji_id'] ?? null) ? $plan['emoji_id'] : null,
            'category_id' => $category === null ? 0 : (int) ($category['id'] ?? 0),
            'description' => (string) ($plan['description'] ?? ''),
            'checkout_note' => (string) ($plan['checkout_note'] ?? ''),
            'button_style' => is_string($plan['button_style'] ?? null) ? $plan['button_style'] : null,
            'button_row' => (int) ($plan['button_row'] ?? 1),
            'badge' => is_string($plan['badge'] ?? null) ? $plan['badge'] : null,
            'is_active' => (bool) ($plan['is_active'] ?? true),
            'for_purchase' => (bool) ($plan['for_purchase'] ?? true),
            'for_renewal' => (bool) ($plan['for_renewal'] ?? true),
            'price' => self::amountOf($prices['price'] ?? null, $currency !== 'IRT'),
            'first_purchase_price' => self::amountOf($prices['first_purchase_price'] ?? null, $currency !== 'IRT'),
            'agent_price' => self::amountOf($prices['agent_price'] ?? null, $currency !== 'IRT'),
            'gb_price' => $billing === PlanBilling::Usage ? self::amountOf($prices['gb_price'] ?? null, $currency !== 'IRT') : null,
            'price_currency' => $currency,
            'fixed_prices' => is_array($plan['fixed_prices'] ?? null) ? $plan['fixed_prices'] : [],
            'traffic_gb' => is_numeric($plan['traffic_gb'] ?? null) ? self::decimal($plan['traffic_gb']) : null,
            'duration_hours' => (int) ($plan['duration_hours'] ?? self::TERM),
            'ip_limit' => (int) ($plan['ip_limit'] ?? 1),
            'servers' => $servers,
            'extras' => $extras,
            'extras_kept' => $extras,
        ];
    }

    /**
     * The draft as the panel's request sends it: the optional prices and checkout note null while blank, no category
     * as "", the plan's own extras list or null for the shop's — its currency and fixed prices as they were opened. A
     * draft begun before it held them sends none: a Toman plan keeps its own, and a plan priced in another currency is
     * refused (PlanService::OUT_OF_DATE) rather than read the draft's Toman in it. Its kind is sent as the draft holds
     * it (none for a draft begun before kinds: the plan keeps its own), a usage plan's price per GB with it.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public static function request(array $draft): array
    {
        $note = (string) ($draft['checkout_note'] ?? '');
        $currency = array_intersect_key($draft, ['price_currency' => true, 'fixed_prices' => true]);
        // A new plan's draft has no `updated_at`, nor one begun before it was kept: it is not asked then.
        $kind = array_intersect_key($draft, ['billing' => true, 'updated_at' => true]);
        if (self::usage($draft)) {
            $kind['gb_price'] = (string) ($draft['gb_price'] ?? '');
        }

        return $currency + $kind + [
            'name' => (string) ($draft['name'] ?? ''),
            'emoji_id' => $draft['emoji_id'] ?? null,
            'category_id' => (int) ($draft['category_id'] ?? 0) > 0 ? (string) $draft['category_id'] : '',
            'description' => (string) ($draft['description'] ?? ''),
            'price' => (string) ($draft['price'] ?? ''),
            'first_purchase_price' => $draft['first_purchase_price'] ?? null,
            'agent_price' => $draft['agent_price'] ?? null,
            'checkout_note' => trim($note) === '' ? null : $note,
            'button_style' => $draft['button_style'] ?? null,
            'button_row' => (int) ($draft['button_row'] ?? 1),
            'badge' => $draft['badge'] ?? null,
            'duration_hours' => (string) ($draft['duration_hours'] ?? ''),
            'traffic_gb' => (string) ($draft['traffic_gb'] ?? ''),
            'ip_limit' => (string) ($draft['ip_limit'] ?? ''),
            'servers' => array_values(Json::part($draft, 'servers')),
            'is_active' => (bool) ($draft['is_active'] ?? true),
            'for_purchase' => (bool) ($draft['for_purchase'] ?? true),
            'for_renewal' => (bool) ($draft['for_renewal'] ?? true),
            'extras' => Json::object($draft, 'extras'),
        ];
    }

    /** The tab a refused field points at (by its head: `extras.traffic_price` is the extras'). */
    public static function tab(string $field): string
    {
        return self::TAB_OF[explode('.', $field)[0]] ?? 'servers';
    }

    /**
     * Whether the draft is a usage plan's («پرداخت به ازای مصرف»).
     *
     * @param array<string, mixed> $draft
     */
    public static function usage(array $draft): bool
    {
        return ($draft['billing'] ?? null) === PlanBilling::Usage->value;
    }

    /**
     * A field's name in the draft's words: a usage plan's price is its creation fee («هزینه ساخت»), its special prices
     * that fee's (USAGE_LABELS).
     *
     * @param array<string, mixed> $draft
     */
    public static function label(string $field, array $draft): string
    {
        return (self::usage($draft) ? self::USAGE_LABELS[$field] ?? null : null) ?? self::LABELS[$field] ?? $field;
    }

    /**
     * The draft's changes as its kind becomes `$to`: a usage plan has no term, no traffic and no renewals, sells no
     * extras of its own and is sold in purchases (each refused otherwise) — its price per GB to be typed —; one by the
     * term again starts from the form's own term, its traffic to be typed, sold in renewals too, no price per GB. None
     * while it is of that kind.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public static function asKind(array $draft, PlanBilling $to): array
    {
        if (($draft['billing'] ?? PlanBilling::Term->value) === $to->value) {
            return [];
        }

        return $to === PlanBilling::Usage
            ? ['billing' => $to->value, 'duration_hours' => 0, 'traffic_gb' => '0', 'for_purchase' => true, 'for_renewal' => false, 'extras' => null]
            : ['billing' => $to->value, 'gb_price' => null, 'duration_hours' => self::TERM, 'traffic_gb' => null, 'for_renewal' => true];
    }

    /**
     * The draft's changes when its prices move to `$to` («ارز قیمت»): every price written in the currency it leaves
     * emptied, to be typed in the new one — the server refuses a price sent as it was written in the other (ListCurrency) —:
     * the price, the first-purchase and agent prices, the plan's own extras prices (its amounts offered and bounds kept);
     * and its fixed price in `$to`, if it had one, set aside (`fixed_aside`, never sent): the plan's own currency takes
     * none — and one set aside before comes back once the plan is in another currency again. None while it is in `$to`.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public static function inCurrency(array $draft, Currency $to): array
    {
        if (($draft['price_currency'] ?? 'IRT') === $to->value) {
            return [];
        }
        $aside = is_array($draft['fixed_aside'] ?? null) ? $draft['fixed_aside'] : [];
        $fixed = (is_array($draft['fixed_prices'] ?? null) ? $draft['fixed_prices'] : []) + $aside;
        $aside = isset($fixed[$to->value]) ? [$to->value => $fixed[$to->value]] : [];
        unset($fixed[$to->value]);

        return [
            'price_currency' => $to->value,
            'price' => null,
            'first_purchase_price' => null,
            'agent_price' => null,
            'gb_price' => null,
            'fixed_prices' => $fixed,
            'fixed_aside' => $aside,
            'extras' => is_array($draft['extras'] ?? null) ? self::unpriced($draft['extras']) : null,
            'extras_kept' => is_array($draft['extras_kept'] ?? null) ? self::unpriced($draft['extras_kept']) : null,
        ];
    }

    /**
     * The draft's fixed prices («قیمت ثابت ارزی»): amount by currency code, as typed.
     *
     * @param array<string, mixed> $draft
     * @return array<string, string>
     */
    public static function fixed(array $draft): array
    {
        $fixed = [];
        foreach (is_array($draft['fixed_prices'] ?? null) ? $draft['fixed_prices'] : [] as $code => $amount) {
            if (is_string($code) && Currency::tryFrom($code) !== null && is_scalar($amount) && (string) $amount !== '') {
                $fixed[$code] = (string) $amount;
            }
        }

        return $fixed;
    }

    /**
     * Whether the draft has a price written in its currency that a change of currency would empty (inCurrency()).
     *
     * @param array<string, mixed> $draft
     */
    public static function priced(array $draft): bool
    {
        foreach (['price', 'first_purchase_price', 'agent_price', 'gb_price'] as $field) {
            if (($draft[$field] ?? null) !== null && $draft[$field] !== '') {
                return true;
            }
        }
        foreach ([$draft['extras'] ?? null, $draft['extras_kept'] ?? null] as $list) {
            foreach (is_array($list) ? ['traffic', 'time', 'devices'] : [] as $kind) {
                $prices = [$list["{$kind}_price"] ?? '', ...array_map(static fn(mixed $option): mixed => is_array($option) ? $option['price'] ?? '' : '', (array) ($list["{$kind}_options"] ?? []))];
                if (array_filter($prices, static fn(mixed $price): bool => is_scalar($price) && (string) $price !== '') !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A plan's own extras price list with no price in it: each unit price "", each amount offered at none.
     *
     * @param array<string, mixed> $list
     * @return array<string, mixed>
     */
    private static function unpriced(array $list): array
    {
        foreach (['traffic', 'time', 'devices'] as $kind) {
            $list["{$kind}_price"] = '';
            $list["{$kind}_options"] = array_values(array_map(
                static fn(array $option): array => array_replace($option, ['price' => '']),
                array_filter(is_array($list["{$kind}_options"] ?? null) ? $list["{$kind}_options"] : [], is_array(...)),
            ));
        }

        return $list;
    }

    /**
     * A plan's own extras price list as the panel answers it, as its request sends it: amounts as typed ("" for none) —
     * whole Toman, or a foreign currency's as written (`$foreign`) —, each amount offered with its own price or "" for the
     * unit price.
     *
     * @param array<string, mixed> $extras
     * @return array<string, mixed>
     */
    public static function extrasOf(array $extras, bool $foreign = false): array
    {
        $list = [];
        foreach (['traffic', 'time', 'devices'] as $kind) {
            $list["{$kind}_price"] = self::amountOf($extras["{$kind}_price"] ?? null, $foreign) ?? '';
            $options = [];
            foreach (is_array($extras["{$kind}_options"] ?? null) ? $extras["{$kind}_options"] : [] as $option) {
                if (is_array($option)) {
                    $options[] = ['quantity' => (string) ($option['quantity'] ?? ''), 'price' => self::amountOf($option['price'] ?? null, $foreign) ?? ''];
                }
            }
            $list["{$kind}_options"] = $options;
            $list["{$kind}_min"] = (string) ($extras["{$kind}_min"] ?? '1');
            $list["{$kind}_max"] = (string) ($extras["{$kind}_max"] ?? '1');
        }

        return $list;
    }

    /**
     * An amount the API wrote as a form starts from it: whole Toman without its ".00" (CatalogFmt::amount()); a foreign
     * currency's (`$foreign`) as written, every place of its decimals ("5.00"); null for none.
     */
    private static function amountOf(mixed $amount, bool $foreign): ?string
    {
        if (!$foreign) {
            return CatalogFmt::amount($amount);
        }

        return is_scalar($amount) && (string) $amount !== '' ? (string) $amount : null;
    }

    /** A decimal as typed: "30", "0.5" — no trailing zeros. */
    private static function decimal(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '0';

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
