<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Rates;

use App\Modules\Telegram\Admin\Sections\Catalog\CatalogFmt;
use App\Modules\Telegram\Admin\Sections\Support\Words as SupportWords;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Support\Persian;

/**
 * «نرخ ارز» as its screens read it (GET /rates: the main shop's, the owner's — one set of rates for the whole
 * installation) and say it: a currency's chip by where its rate stands, a source by its name, its chain of sources in
 * order, how fresh a reading is, the sides a chain's sources give; and every change saved as the panel's page saves it,
 * a part at a time (PATCH /rates/settings: the fields sent alone).
 */
final class Rates
{
    public const TITLE = Icons::RATES . ' نرخ ارز';

    /** The manual rate's source: alone in a chain, no symbol, side nor markup. */
    public const MANUAL = 'manual';

    /** A currency's chip by its status: fresh, held back (a spike), its first rate waiting, too old, none yet, off. */
    private const CHIPS = ['fresh' => '🟢', 'held' => '🟠', 'waiting' => '🆕', 'stale' => '🔴', 'missing' => '⚪️', 'off' => '⏸'];

    /** Each side's name on a button: the panel's long names are said in full on the screen. */
    private const SIDES = [
        'last' => 'آخرین معامله',
        'buy' => 'پیشنهاد خریداران',
        'sell' => 'پیشنهاد فروشندگان',
        'mid' => 'میانه خرید و فروش',
        'higher' => 'قیمت بالاتر',
        'lower' => 'قیمت پایین‌تر',
    ];

    /**
     * The path of a screen of it: «مدیریت › فروشگاه › نرخ ارز» and the sections `$more` between.
     *
     * @return list<string>
     */
    public static function under(string ...$more): array
    {
        return CatalogFmt::under(Fmt::bare(self::TITLE), ...$more);
    }

    /**
     * GET /rates's `rates`: the currencies, the global numbers, the sources, the sides and the rounding steps.
     *
     * @return array<string, mixed>
     */
    public static function read(Admin $admin): array
    {
        return Json::part($admin->api->get('/rates'), 'rates');
    }

    /**
     * Save a part of the settings (PATCH /rates/settings), the rates as they then stand.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function save(Admin $admin, array $changes): array
    {
        return Json::part($admin->api->patch('/rates/settings', $changes), 'rates');
    }

    /**
     * Currency `$code` of the rates; null for one not there.
     *
     * @param array<string, mixed> $rates
     * @return array<string, mixed>|null
     */
    public static function currency(array $rates, string $code): ?array
    {
        foreach (Json::rows($rates, 'currencies') as $currency) {
            if (($currency['code'] ?? null) === $code) {
                return $currency;
            }
        }

        return null;
    }

    /** A currency's chip by its status (its emoji alone). */
    public static function chip(string $status): string
    {
        return self::CHIPS[$status] ?? '⚪️';
    }

    /**
     * The sources the rates have (the manual rate among them), by key: each as GET /rates gives it.
     *
     * @param array<string, mixed> $rates
     * @return array<string, array<string, mixed>>
     */
    public static function sources(array $rates): array
    {
        $sources = [];
        foreach (Json::rows($rates, 'sources') as $source) {
            $key = Json::text(Json::part($source, 'driver'), 'key');
            if ($key !== null) {
                $sources[$key] = $source;
            }
        }

        return $sources;
    }

    /**
     * A source's name as the owner reads it (its driver's); its key for one the rates do not list.
     *
     * @param array<string, mixed> $rates
     */
    public static function label(array $rates, ?string $key): string
    {
        if ($key === null || $key === '') {
            return Fmt::NONE;
        }

        return Json::text(Json::part(self::sources($rates)[$key] ?? [], 'driver'), 'label') ?? $key;
    }

    /**
     * A currency's settings.
     *
     * @param array<string, mixed> $currency
     * @return array<string, mixed>
     */
    public static function settings(array $currency): array
    {
        return Json::part($currency, 'settings');
    }

    /**
     * A currency's chain of sources, in the order they are asked.
     *
     * @param array<string, mixed> $currency
     * @return list<string>
     */
    public static function chain(array $currency): array
    {
        return array_values(array_filter((array) (self::settings($currency)['sources'] ?? []), is_string(...)));
    }

    /**
     * Whether its rate is the owner's own number.
     *
     * @param array<string, mixed> $currency
     */
    public static function manual(array $currency): bool
    {
        return self::chain($currency) === [self::MANUAL];
    }

    /**
     * The chain in words (plain text): «۱. نوبیتکس ← ۲. والکس», «نرخ دستی», «هیچ».
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     */
    public static function chainWords(array $rates, array $currency): string
    {
        $chain = self::chain($currency);
        if ($chain === []) {
            return 'هیچ';
        }
        if (self::manual($currency)) {
            return self::label($rates, self::MANUAL);
        }
        $words = [];
        foreach ($chain as $at => $key) {
            $words[] = Fmt::digits($at + 1) . '. ' . self::label($rates, $key);
        }

        return implode(' ← ', $words);
    }

    /**
     * The sides the chain's sources give (a source without the side asked gives its last price, else its middle), in the
     * rates' order: value → its full name.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     * @return array<string, string>
     */
    public static function sides(array $rates, array $currency): array
    {
        $given = [];
        foreach (self::chain($currency) as $key) {
            $traits = Json::part(Json::part(self::sources($rates)[$key] ?? [], 'driver'), 'traits');
            foreach ((array) ($traits['sides'] ?? []) as $side) {
                $given[(string) $side] = true;
            }
        }
        $sides = [];
        foreach (Json::rows($rates, 'sides') as $side) {
            $value = (string) ($side['value'] ?? '');
            if (isset($given[$value])) {
                $sides[$value] = (string) ($side['label'] ?? $value);
            }
        }

        return $sides;
    }

    /**
     * A side's name: on a button its short one (`$short`), else the rates' own.
     *
     * @param array<string, mixed> $rates
     */
    public static function side(array $rates, string $side, bool $short = false): string
    {
        if ($short && isset(self::SIDES[$side])) {
            return self::SIDES[$side];
        }
        foreach (Json::rows($rates, 'sides') as $each) {
            if (($each['value'] ?? null) === $side) {
                return (string) ($each['label'] ?? $side);
            }
        }

        return self::SIDES[$side] ?? $side;
    }

    /** A moment and how long ago it was: «۲۰ آذر ۱۴۰۵، ۱۶:۳۵ (۵ دقیقه قبل)»; «—» for none. */
    public static function when(?string $iso): string
    {
        return $iso === null ? Fmt::NONE : Fmt::date($iso, true) . ' (' . SupportWords::ago($iso) . ')';
    }

    /**
     * A percent kept as text ("1.5", "-2"), as a line says it: «۱٫۵٪», «-۲٪» — a negative one isolated left to right, or a
     * Persian line draws its sign after it («۲-»).
     */
    public static function percent(mixed $value): string
    {
        if (!is_scalar($value) || !is_numeric((string) $value)) {
            return Fmt::NONE;
        }
        $text = (string) $value;
        $percent = Persian::percent(ltrim($text, '-'));

        return str_starts_with($text, '-') ? "\u{2066}-{$percent}\u{2069}" : $percent;
    }
}
