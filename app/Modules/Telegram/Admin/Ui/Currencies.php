<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Support\Converter;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Unit;

/**
 * Prices in a currency as the management's screens read and say them: the currencies a price may be written in as the
 * panel's forms get them (GET /currencies: each with whether its rate is usable now, why not, and the pricing rate; the
 * owner's rounding step), an amount of a foreign one in Latin, set apart in a Persian line («5.00 USD»), Toman as the
 * bot says it, a rate in Toman a unit as it stands (its decimals too), an amount typed in a currency read as the panel
 * reads it (Amounts::typed()), and what an amount comes to in Toman at the pricing rate now — a plan's up to the owner's
 * step, an extra's and the builder's to whole Toman (Converter::toToman()). bcmath only: never a float.
 *
 * @phpstan-type Catalog array{currencies: array<string, array{code: Currency, name: string, scale: int, usable: bool, reason: string|null, rate: string|null}>, step: int}
 */
final class Currencies
{
    /** What a currency's line says of a rate not usable now, beside its reason. */
    public const UNUSABLE = '⚠️';

    /**
     * The currencies a price may be written in (GET /currencies), IRT first, by code — each its name, decimals, whether
     * its rate is usable now, why not (the owner's words), and its pricing rate (null while not usable; "1" for IRT) —,
     * and the owner's rounding step (`step`). One the panel does not answer is left out.
     *
     * @return Catalog
     */
    public static function read(Admin $admin): array
    {
        $answer = $admin->api->get('/currencies');
        $currencies = [];
        foreach (Json::rows($answer, 'currencies') as $row) {
            $code = Currency::listed((string) ($row['code'] ?? ''));
            if ($code === null) {
                continue;
            }
            $currencies[$code->value] = [
                'code' => $code,
                'name' => is_string($row['name'] ?? null) ? $row['name'] : $code->title(),
                'scale' => $code->scale(),
                'usable' => $code->isBase() || Json::on($row, 'usable'),
                'reason' => Json::text($row, 'reason'),
                'rate' => Json::text($row, 'pricing_rate'),
            ];
        }
        $step = (int) ($answer['rounding_step'] ?? 1);

        return ['currencies' => $currencies, 'step' => max(1, $step)];
    }

    /**
     * Every currency of the catalog by its code, with its name: what a settings card's «ارز قیمت» may hold.
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $names = [];
        foreach (Currency::catalog() as $currency) {
            $names[$currency->value] = $currency->title();
        }

        return $names;
    }

    /**
     * A currency as a choice of «ارز قیمت» (plain text): the one in force (`$now`) marked ✅, another with its rate now, one
     * whose rate is not usable with ⚠️ (tapped, it says why).
     *
     * @param array{code: Currency, name: string, scale: int, usable: bool, reason: string|null, rate: string|null} $currency One of read()'s
     */
    public static function choice(array $currency, Currency $now): string
    {
        return match (true) {
            $currency['code'] === $now => Words::PICKED . $currency['name'],
            !$currency['usable'] => self::UNUSABLE . ' ' . $currency['name'],
            $currency['code']->isBase() => $currency['name'],
            default => $currency['name'] . ' · ' . Fmt::plain(self::rate($currency['rate'])),
        };
    }

    /**
     * The currency a price is written in, of `$code` as a row keeps it ("USDT"); Toman for none, or one the catalog has
     * not. Not for a payment's, which may be asked in one outside it (the Telegram Star).
     */
    public static function of(mixed $code): Currency
    {
        return is_string($code) ? Currency::listed(strtoupper(trim($code))) ?? Currency::IRT : Currency::IRT;
    }

    /**
     * `$amount` of `$currency` as a line says it (HTML): Toman as the bot says money («۱۲۰٬۰۰۰ تومان»); another in Latin —
     * every place of its decimals, its unit after it («5.00 USD») — set apart from the Persian around it; «—» for none.
     */
    public static function amount(string|int|null $amount, Currency $currency): string
    {
        if ($currency->isBase()) {
            return Fmt::money($amount);
        }
        $latin = self::latin($amount, $currency);

        return $latin === null ? Fmt::NONE : Fmt::ltr($latin);
    }

    /** The same as plain text, for a button's label or a popup: the foreign one isolated as amount() isolates it. */
    public static function plain(string|int|null $amount, Currency $currency): string
    {
        return Fmt::plain(self::amount($amount, $currency));
    }

    /**
     * `$amount` of a foreign `$currency` in Latin with its unit (Currency::unit(): «5.00 USD», «0.00012000 BTC», «250
     * Stars»): every place of its decimals written, a price per GB's more («0.025 USD») among them; null for none, or text
     * that is no amount.
     */
    private static function latin(string|int|null $amount, Currency $currency): ?string
    {
        $text = self::numeric($amount);

        return $text === null ? null : self::written($text, $currency) . ' ' . $currency->unit();
    }

    /**
     * The amount's digits, trimmed; null for none, or text that is no plain amount (a sign, a word, an exponent).
     *
     * @return numeric-string|null
     */
    private static function numeric(string|int|null $amount): ?string
    {
        $text = trim((string) $amount);

        return is_numeric($text) && preg_match('/^[0-9]{1,15}(?:\.[0-9]{1,12})?$/D', $text) === 1 ? $text : null;
    }

    /**
     * A price of a list in `$currency` (an extra's, a tier's) as kept or typed: above zero — whole Toman (Input's reading,
     * «۵۰ هزار تومان» too), or another currency at most its decimals (Amounts::typed()) —; null for anything else.
     *
     * @return numeric-string|null
     */
    public static function price(mixed $value, Currency $currency): ?string
    {
        if (!$currency->isBase()) {
            return Amounts::typed($value, $currency);
        }
        $amount = Input::amountOf($value, Unit::Toman);

        return $amount === null || $amount < 1 ? null : (string) $amount;
    }

    /**
     * An amount as kept, the way an answer gives it back (a question's value now, to copy), in Latin: Toman whole
     * («120000»), another currency every place of its decimals («5.25»); null for none.
     */
    public static function typedBack(mixed $amount, Currency $currency): ?string
    {
        $kept = Amounts::kept($amount);
        if ($kept === null) {
            return is_scalar($amount) && preg_match('/^0+(?:\.0+)?$/D', (string) $amount) === 1 ? '0' : null;
        }

        return $currency->isBase() ? bcadd($kept, '0', 0) : self::written($kept, $currency);
    }

    /**
     * `$amount` of a foreign `$currency` with every place of its decimals — and those it has past them (a plan's price per
     * GB: Amounts::perGbScale()), never cut off: "0.025" dollars is no "0.02".
     */
    private static function written(string $amount, Currency $currency): string
    {
        $canonical = Amounts::canonical($amount, $currency);

        return str_contains($amount, '.') && bccomp($canonical, $amount, 12) !== 0 ? rtrim($amount, '0') : $canonical;
    }

    /**
     * What an answer to a price in `$currency` looks like: «۱۲۰۰۰۰» in Toman, else an amount with as many decimals as it
     * takes («5.25», «2.5», «0.0012»).
     */
    public static function example(Currency $currency): string
    {
        return match (true) {
            $currency->isBase() => '۱۲۰۰۰۰',
            $currency->scale() >= 8 => '0.0012',
            $currency->scale() >= 4 => '2.5',
            default => '5.25',
        };
    }

    /**
     * How a price in `$currency` is typed (plain text): «به تومان و بدون اعشار», or «به {name}، حداکثر با n رقم اعشار» —
     * its own decimals, or `$places` (a price per GB's: Amounts::perGbScale()).
     */
    public static function howTyped(Currency $currency, ?int $places = null): string
    {
        return $currency->isBase() ? 'به تومان و بدون اعشار' : sprintf('به %s، حداکثر با %s رقم اعشار', $currency->title(), Persian::digits($places ?? $currency->scale()));
    }

    /**
     * A rate — Toman a unit, as the rates keep it ("296112", "13865.1") — as a line says it: every decimal it has, none
     * rounded away («۱۳٬۸۶۵٫۱ تومان»); «—» for none.
     */
    public static function rate(?string $rate): string
    {
        return $rate === null || !Money::isDecimal($rate) ? Fmt::NONE : Persian::decimal($rate) . ' ' . Money::UNIT;
    }

    /**
     * What `$amount` of `$currency` comes to in Toman at its pricing rate now (`$catalog` as read()): a plan's price up to
     * the owner's step (`$plan`), an extra's or the builder's to whole Toman; Toman itself as it is; null while the rate
     * is not usable, or the amount is none.
     *
     * @param Catalog $catalog
     * @return numeric-string|null
     */
    public static function toman(string|int|null $amount, Currency $currency, array $catalog, bool $plan): ?string
    {
        $text = self::numeric($amount);
        if ($text === null) {
            return null;
        }
        if ($currency->isBase()) {
            return Converter::toToman($text, $currency, '1', 1);
        }
        $known = $catalog['currencies'][$currency->value] ?? null;
        $rate = $known !== null && $known['usable'] ? $known['rate'] : null;
        if ($rate === null || !Money::isDecimal($rate) || bccomp($rate, '0', 8) <= 0) {
            return null;
        }

        return Converter::toToman($text, $currency, $rate, $plan ? $catalog['step'] : 1);
    }

    /**
     * An amount of a list in `$currency` as a line says it (HTML), sold — as an extras list and the builder sell — in whole
     * Toman at the rate now: Toman as money; another currency in Latin and what it comes to («0.24 USDT ≈ ۲۴٬۰۲۴ تومان»):
     * `$toman` when worked out otherwise (a unit's Toman times an amount), else the amount's own. «—» for none.
     *
     * @param Catalog|null $catalog
     */
    public static function listed(string|int|null $amount, Currency $currency, ?array $catalog, ?string $toman = null): string
    {
        if ($currency->isBase() || $catalog === null || self::latin($amount, $currency) === null) {
            return self::amount($amount, $currency);
        }
        $toman ??= self::toman($amount, $currency, $catalog, plan: false);

        return self::amount($amount, $currency) . ($toman === null ? '' : ' ≈ ' . Fmt::money($toman));
    }

    /**
     * What `$quantity` units at `$unit` of `$currency` come to in Toman as a list sells them: the unit's whole Toman times
     * the quantity (as an extra is quoted); null while the rate is not usable.
     *
     * @param Catalog $catalog
     * @return numeric-string|null
     */
    public static function unitsToman(string $unit, int $quantity, Currency $currency, array $catalog): ?string
    {
        $toman = self::toman($unit, $currency, $catalog, plan: false);

        return $toman === null ? null : Money::times($toman, $quantity);
    }

    /**
     * `$amount` of `$currency` with what it comes to now, as a line says it (HTML): «5.00 USD ≈ ۵۲۵٬۰۰۰ تومان با نرخ
     * فعلی», or why it comes to none now («نرخ … الان قابل استفاده نیست»); Toman alone as money.
     *
     * @param Catalog $catalog
     */
    public static function withToman(string|int|null $amount, Currency $currency, array $catalog, bool $plan): string
    {
        $written = self::amount($amount, $currency);
        if ($currency->isBase() || $written === Fmt::NONE) {
            return $written;
        }
        $toman = self::toman($amount, $currency, $catalog, $plan);

        return $written . ($toman === null ? ' · ' . self::UNUSABLE . ' نرخ ' . Fmt::e($currency->title()) . ' الان قابل استفاده نیست' : ' ≈ ' . Fmt::money($toman) . ' با نرخ فعلی');
    }
}
