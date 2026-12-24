<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\Enums\PlanBadge;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Traffic;

/**
 * How the catalogue's screens say a plan's things — its price («رایگان» for none to pay), traffic, term and devices, its
 * category, its button and badge, whose extras prices it sells at, in the panel's words — and the little they share: the
 * shop menu they are under, a row's chip, a currency to pick, a name's premium emoji (whether it has one, the one typed),
 * a row moved among its neighbours.
 */
final class CatalogFmt
{
    /** The shop menu the catalogue is in («📦 فروشگاه», the home's): its screen, its lists' way back. */
    public const HUB = Screens::SHOP;

    /** The shop menu's title. */
    public const SHOP = Icons::SHOP . ' فروشگاه';

    /** A plan's button colour in the bot's plan list: the client's own, or one of Telegram's styles. */
    public const STYLES = ['' => 'پیش‌فرض (رنگ خودکار)', 'primary' => 'اصلی (آبی)', 'success' => 'موفقیت (سبز)', 'danger' => 'خطر (قرمز)'];

    /** A price of nothing to pay, as the screens say it (price()) and the plan form reads it back. */
    public const FREE = 'رایگان';

    /** How many buttons share a plan's button's row in the bot's plan list. */
    public const ROWS = [1 => 'یک ردیف کامل', 2 => 'دو در ردیف', 3 => 'سه در ردیف'];

    /**
     * The path of a screen under the shop menu — «مدیریت › فروشگاه» and the sections `$more` between.
     *
     * @return list<string>
     */
    public static function under(string ...$more): array
    {
        return [Words::ROOT, Fmt::bare(self::SHOP), ...array_values($more)];
    }

    /**
     * The labels a plan's card may wear in the mini app and on the website, by their values, «VIP» set apart as Latin is.
     *
     * @return array<string, string>
     */
    public static function badges(): array
    {
        $badges = [];
        foreach (PlanBadge::cases() as $badge) {
            $badges[$badge->value] = $badge === PlanBadge::Vip ? Text::isolated($badge->label()) : $badge->label();
        }

        return $badges;
    }

    /**
     * A row's state as a button's leading chip (its emoji alone, the label being short): active 🟢, inactive ⏸ — and ⚠️
     * for one active that the customer does not see now.
     */
    public static function dot(bool $active, bool $unseen = false): string
    {
        return self::emoji(match (true) {
            !$active => Words::INACTIVE,
            $unseen => '⚠️',
            default => Words::ACTIVE,
        });
    }

    /** A chip's emoji, its word left out: «🟢 فعال» → «🟢». */
    public static function emoji(string $chip): string
    {
        return explode(' ', $chip)[0];
    }

    /** What a plan costs: its amount, «رایگان» (FREE) for 0, «—» for none. */
    public static function price(string|int|null $amount): string
    {
        if ($amount === null || $amount === '') {
            return Fmt::NONE;
        }

        return Amounts::isNothing((string) $amount) ? self::FREE : Fmt::money($amount);
    }

    /** A plan's traffic in gigabytes as it holds them (decimals allowed): «۳۰ گیگابایت», «نامحدود» for 0. */
    public static function traffic(string|int|float|null $gigabytes): string
    {
        return Fmt::quota(Traffic::bytesOfGb($gigabytes ?? 0));
    }

    /** Devices at once: «۲ کاربر», «نامحدود» for 0. */
    public static function devices(int|string|null $count): string
    {
        return Messages::devices((int) $count);
    }

    /**
     * A plan's category as its card says it (plain text): its name (Fmt::name()), «(غیرفعال)» after it while customers do not
     * see it.
     *
     * @param array<string, mixed> $category
     */
    public static function category(array $category): string
    {
        return Fmt::name((string) ($category['name'] ?? '')) . ((bool) ($category['is_active'] ?? true) ? '' : ' (' . Fmt::bare(Words::INACTIVE) . ')');
    }

    /** Whose prices a plan's extras are sold at: «قیمت‌های این پلن» for its own list, else «قیمت‌های فروشگاه». */
    public static function extras(bool $own): string
    {
        return $own ? 'قیمت‌های این پلن' : 'قیمت‌های فروشگاه';
    }

    /**
     * Whether a plan the panel lists is paid for as its service is used («پرداخت به ازای مصرف», `billing`): its price a
     * creation fee, its price per GB (`gb_price`) what the wallet pays.
     *
     * @param array<string, mixed> $plan
     */
    public static function usage(array $plan): bool
    {
        return ($plan['billing'] ?? null) === 'usage';
    }

    /**
     * Where a plan the panel lists is sold, when it is not both: «فقط تمدید» (`for_purchase` off) or «فقط خرید»
     * (`for_renewal` off); null for one sold in purchases and renewals — and for a usage plan, which is never renewed
     * (usage()): its kind says it.
     *
     * @param array<string, mixed> $plan
     */
    public static function soldOnly(array $plan): ?string
    {
        if (self::usage($plan) && (bool) ($plan['for_purchase'] ?? true)) {
            return null;
        }

        return match (false) {
            (bool) ($plan['for_purchase'] ?? true) => 'فقط تمدید',
            (bool) ($plan['for_renewal'] ?? true) => 'فقط خرید',
            default => null,
        };
    }

    /** An amount the API wrote ("120000.00") as a form starts from it ("120000"); null for none. */
    public static function amount(mixed $amount): ?string
    {
        if (!is_scalar($amount) || $amount === '') {
            return null;
        }
        $text = (string) $amount;

        return preg_match('/^(-?\d+)(?:\.0+)?$/D', $text, $match) === 1 ? $match[1] : $text;
    }

    /**
     * The row of `$id` among `$rows` (a list the panel answered whole); null for none.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>|null
     */
    public static function find(array $rows, int $id): ?array
    {
        foreach ($rows as $row) {
            if ((int) ($row['id'] ?? 0) === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The ids in their order with `$id` moved one place as its button says (`up` or `down`), among the rows `$same` says
     * are its kind (a plan among its category's; all of them by default): swapped with its neighbour there, the others
     * where they were; null when it has none that way.
     *
     * @param list<array<string, mixed>> $rows In their order
     * @param (\Closure(array<string, mixed>): bool)|null $same
     * @return list<int>|null
     */
    public static function moved(array $rows, int $id, string $action, ?\Closure $same = null): ?array
    {
        $by = $action === 'up' ? -1 : 1;
        $ids = array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $rows);
        $at = array_search($id, $ids, true);
        if ($at === false) {
            return null;
        }
        for ($i = $at + $by; $i >= 0 && $i < count($rows); $i += $by) {
            if ($same === null || $same($rows[$i])) {
                [$ids[$at], $ids[$i]] = [$ids[$i], $ids[$at]];

                return $ids;
            }
        }

        return null;
    }

    /**
     * Row `$id`'s place, from 1, among the rows `$same` says are its kind (a plan among its category's; all of them by
     * default) — what its 🔼/🔽 carry, so a tap from another place (a double tap, an older window) moves nothing —; null
     * for a row not there.
     *
     * @param list<array<string, mixed>> $rows In their order
     * @param (\Closure(array<string, mixed>): bool)|null $same
     */
    public static function placeOf(array $rows, int $id, ?\Closure $same = null): ?int
    {
        $ids = array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $same === null ? $rows : array_values(array_filter($rows, $same)));
        $at = array_search($id, $ids, true);

        return $at === false ? null : $at + 1;
    }

    /** «۳ از ۸»: a row's place in its list. */
    public static function place(int $at, int $of): string
    {
        return Persian::number($at) . ' از ' . Persian::number($of);
    }
}
