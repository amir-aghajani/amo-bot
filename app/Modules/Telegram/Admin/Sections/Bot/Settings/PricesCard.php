<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Settings;

use App\Modules\Settings\Services\PriceSettings;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use App\Support\Prices\PriceSurface;

/**
 * «نمایش قیمت» (`prices`): how customers read prices — two styles, «نمایش سفارشی» and «نمایش اصلی», each a currency, the
 * zeros it drops and the words after the number —, and which of them the bot's messages, the bot's buttons and the mini
 * app and websites show («اصلی» / «سفارشی»), each switched at a tap on the card — the panel's words throughout. Each
 * style is a part of its own: its currency switched at a tap, its zeros tapped 0 to 6 (each saying what 880,000 Toman
 * becomes) or typed, its unit typed or emptied. The card says what 880,000 Toman reads as in each style, and warns as
 * the panel does — nothing refused — where a unit's words say other than its numbers (disagreements()). Admins read full
 * Toman everywhere: this sets what customers see alone. Everything is worded from the values loaded — the shop the seat
 * works —, never PriceDisplay, which answers for the shop the bot runs in.
 *
 * Actions besides the card's: `z` (i, n: field i, a style's zeros, set to n at a tap of its question).
 */
final class PricesCard extends BotCard
{
    public const ID = 'bsd';

    public const TITLE = '💲 نمایش قیمت';

    /** The amount the examples show, in Toman. */
    private const EXAMPLE = 880_000;

    /** Each style's part: its label and its fields — currency, zeros, unit —, the custom one first, as the panel leads with it. */
    private const STYLES = [
        PriceSettings::CUSTOM => ['✨ نمایش سفارشی', 'price_custom_currency', 'price_custom_zeros', 'price_custom_unit'],
        PriceSettings::MAIN => ['🔹 نمایش اصلی', 'price_main_currency', 'price_main_zeros', 'price_main_unit'],
    ];

    /** What a style's zeros question offers at a tap: 0 to the most. */
    private const ZEROS_ACTION = 'z';

    /** @var array<string, string> Each unit's value it comes with, by its field (the panel's own form), read once */
    private array $units = [];

    /** @var array<string, PriceStyle> Each style's defaults, by its key (PriceSettings::MAIN, ::CUSTOM), read once */
    private array $defaults = [];

    /** The scale words a customer reads a number by, as powers of ten (PriceStyle::read()'s). */
    private const SCALES = ['هزار' => 3, 'میلیون' => 6];

    /** Words of each currency in a unit: Toman's (Unit::Toman's, «ت» a word alone) and Rial's, as the panel finds them. */
    private const CURRENCY_WORDS = [
        'toman' => '/تومان|تومن|toman|(?:^|[\s\x{200C}])ت(?:\z|[\s\x{200C}])/iu',
        'rial' => '/ریال|rial|irr/iu',
    ];

    protected function group(): string
    {
        return 'prices';
    }

    protected function screen(): string
    {
        return self::ID;
    }

    protected function title(): string
    {
        return self::TITLE;
    }

    protected function intro(): string
    {
        return 'قیمت‌ها را برای مشتری کوتاه‌تر یا با واحد دلخواه نشان دهید، مثلا «۸۸۰ هزار تومان» به جای «۸۸۰٬۰۰۰ تومان». مبلغ‌ها همچنان به تومان نگه داشته و حساب می‌شوند؛ فقط نمایششان عوض می‌شود.';
    }

    protected function fields(): array
    {
        $styles = [PriceSettings::MAIN => 'اصلی', PriceSettings::CUSTOM => 'سفارشی'];
        $fields = [
            FieldDef::choice('price_' . PriceSurface::BotMessages->value, PriceSurface::BotMessages->label(), $styles, 'متن پیام‌ها، اعلان‌ها، یادآوری‌ها و مبلغ‌های شارژ کیف پول؛ مبلغی که مشتری تایپ می‌کند هم به همین واحد خوانده می‌شود.'),
            FieldDef::choice('price_' . PriceSurface::BotButtons->value, PriceSurface::BotButtons->label(), $styles, 'دکمه پلن‌ها، تمدید، خریدهای اضافه و حجم نمایندگی.'),
            FieldDef::choice('price_' . PriceSurface::Web->value, PriceSurface::Web->label(), $styles, "مینی‌اپ تلگرام، وب‌سایت فروشگاه و هر سایتی که با \u{2068}API\u{2069} فروشگاه کار می‌کند."),
        ];
        $currencies = [];
        foreach (PriceCurrency::cases() as $currency) {
            $currencies[$currency->value] = $currency->label();
        }
        // The panel's words, each naming its style: the same three fields twice, a question opened by a search says which.
        foreach (self::STYLES as [$label, $currency, $zeros, $unit]) {
            $named = Fmt::bare($label);
            $fields[] = FieldDef::choice($currency, 'واحد پول', $currencies, "واحد پول {$named}؛ هر تومان ده ریال است.");
            $fields[] = FieldDef::number($zeros, 'صفرهای حذف‌شده', hint: "چند صفر از آخر عدد {$named} برداشته شود: با ۳، مبلغ ۸۸۰٬۰۰۰ تومان «۸۸۰» نوشته می‌شود و ۱٬۲۵۰٬۵۰۰ تومان «۱٬۲۵۰٫۵». مبلغی که مشتری تایپ می‌کند هم به همین واحد خوانده می‌شود.")->example('۳');
            $fields[] = FieldDef::text($unit, 'واحد نمایشی', "نوشته بعد از عدد {$named}. خالی یعنی فقط خود عدد.")
                ->nullable()
                ->example('ت')
                ->limits('حداکثر ' . Fmt::number(PriceStyle::UNIT_MAX) . ' کاراکتر')
                ->byDefault($this->units[$unit] ??= (string) ($this->settings->field($unit)->default ?? ''));
        }

        return $this->described($fields);
    }

    protected function parts(): array
    {
        return array_values(array_map(static fn(array $style): array => [$style[0], array_slice($style, 1)], self::STYLES));
    }

    protected function notes(): array
    {
        return [
            'مبلغی که مشتری باید دقیق واریز یا کپی کند (کارت به کارت، درگاه، رمزارز) همیشه کامل نوشته می‌شود.',
            'در قدم‌هایی که پول جابه‌جا می‌شود، مثل شارژ کیف پول و انتقال موجودی، اگر نمایش همان مبلغ کامل به تومان نباشد، مبلغ کامل به تومان هم کنارش می‌آید.',
            'مدیرها در پنل، مدیریت ربات، گروه گزارش‌ها و پیام‌های مدیر همیشه مبلغ کامل به تومان می‌بینند.',
        ];
    }

    protected function warnings(Admin $admin, array $values): array
    {
        $warnings = [];
        foreach (self::STYLES as $key => [$label]) {
            array_push($warnings, ...self::disagreements(Fmt::bare($label), $this->style($values, $key)));
        }

        return $warnings;
    }

    /** A style's example, said in its part beside its zeros. */
    protected function explain(FieldDef $field, array $values): ?string
    {
        foreach (self::STYLES as $key => [, , $zeros]) {
            if ($field->name === $zeros) {
                return self::example($this->style($values, $key));
            }
        }

        return null;
    }

    protected function shows(FieldDef $field, mixed $value): ?string
    {
        return $field->type === FieldDef::TEXT && ($value === null || $value === '') ? 'بدون واحد؛ فقط عدد' : null;
    }

    /** What 880,000 Toman reads as in each style, under the styles — and that admins read full Toman whatever is set. */
    protected function extra(View $view, Admin $admin, array $values): void
    {
        $view->section('👁 نمونه');
        foreach (self::STYLES as $key => [$label]) {
            $view->line(Fmt::e(Fmt::bare($label)) . ': ' . Fmt::money(self::EXAMPLE) . ' ← <b>' . Fmt::e($this->style($values, $key)->format(self::EXAMPLE)) . '</b>');
        }
        $view->note('مدیرها همه‌جا مبلغ کامل به تومان می‌بینند؛ اینجا فقط آنچه مشتری می‌بیند تنظیم می‌شود.');
    }

    /** A place's style and a style's currency: switched at a tap to the other (`c`), the button saying what it sets. */
    protected function fieldButton(FieldDef $field, array $values): Button
    {
        if ($field->type !== FieldDef::CHOICE) {
            return parent::fieldButton($field, $values);
        }
        $keys = array_map(strval(...), array_keys($field->options));
        $other = (string) ($values[$field->name] ?? '') === $keys[0] ? 1 : 0;
        $label = in_array($keys[$other], [PriceSettings::MAIN, PriceSettings::CUSTOM], true)
            ? '🔁 نمایش ' . $field->options[$keys[$other]] . ' برای ' . $field->label
            : '💱 تغییر واحد پول به ' . $field->options[$keys[$other]];

        return Button::to($label, self::ID, 'c', $field->name, $other);
    }

    /** A style's zeros: each count a tap away, saying what 880,000 Toman becomes with it — the one in force marked ✅. */
    protected function prompt(FieldDef $field, array $values): Prompt
    {
        $prompt = parent::prompt($field, $values);
        foreach (self::STYLES as $key => [, , $zeros]) {
            if ($field->name !== $zeros) {
                continue;
            }
            $style = $this->style($values, $key);
            $choices = [];
            for ($n = 0; $n <= PriceStyle::ZEROS_MAX; $n++) {
                $choices[] = Button::to(($style->zeros === $n ? Words::PICKED : '') . Fmt::number($n) . ' · ' . (new PriceStyle($style->currency, $n, ''))->number(self::EXAMPLE), self::ID, self::ZEROS_ACTION, $field->name, $n);
            }
            $prompt->choices(...$choices);
        }

        return $prompt;
    }

    /** `z` (field, n): a style's zeros set at a tap of its question — the panel's check refusing a count past its bounds. */
    protected function action(Admin $admin, string $action, array $args, array $values): View
    {
        $field = $action === self::ZEROS_ACTION && ctype_digit($args[1] ?? '') ? $this->named($args) : null;
        if ($field === null || !in_array($field->name, array_column(self::STYLES, 2), true)) {
            return parent::action($admin, $action, $args, $values);
        }
        $this->focus($admin, $field);

        return $this->store($admin, $field, $values, (int) $args[1]);
    }

    /**
     * The style `$key` (PriceSettings::MAIN or ::CUSTOM) as the values loaded hold it — or, where any of them is one the
     * style does not take (a unit past 16 characters kept from elsewhere), that style's defaults whole, as customers read
     * it then (PriceSettings).
     *
     * @param array<string, mixed> $values
     */
    private function style(array $values, string $key): PriceStyle
    {
        [, $currency, $zeros, $unit] = self::STYLES[$key];
        $default = fn(string $field): mixed => $this->settings->field($field)?->default;
        $this->defaults[$key] ??= PriceStyle::fromArray(['currency' => $default($currency), 'zeros' => $default($zeros), 'unit' => $default($unit)]);

        return PriceStyle::fromArray(['currency' => $values[$currency] ?? null, 'zeros' => $values[$zeros] ?? null, 'unit' => $values[$unit] ?? null], $this->defaults[$key]);
    }

    /** What 880,000 Toman reads as in `$style` (plain text): «۸۸۰٬۰۰۰ تومان ← ۸۸۰ هزار تومان». */
    private static function example(PriceStyle $style): string
    {
        return Money::format(self::EXAMPLE) . ' ← ' . $style->format(self::EXAMPLE);
    }

    /**
     * What the unit of `$style` (the one `$named`) says that its numbers do not, plain text — the panel's warnings
     * (resources/panel/src/lib/price-display.ts, unitProblems()), word for word, each led by the style's name: no unit
     * while the numbers are not the Toman they stand for; a currency named other than the one counted, unless the
     * figures are exactly the amount in it (Rial with one zero dropped under «تومن», with four under «هزار تومان»);
     * «هزار» or «میلیون» with other zeros dropped than they need in the currency the unit names. A unit with no scale
     * word, of the currency counted, is not judged by its zeros: «۸۸۰ تومان» for 880,000 Toman is a shop's own way of
     * writing it.
     *
     * @return list<string>
     */
    private static function disagreements(string $named, PriceStyle $style): array
    {
        $shown = $style->format(self::EXAMPLE);
        $unit = Persian::letters($style->unit);
        if ($unit === '') {
            return $style->number(self::EXAMPLE) !== PriceStyle::canonical()->number(self::EXAMPLE) ? ["{$named}: بدون واحد، مشتری نمی‌داند «{$shown}» یعنی " . Money::format(self::EXAMPLE) . '؛ واحدی بنویسید که مقدار عدد را بگوید.'] : [];
        }
        $seen = Money::format(self::EXAMPLE) . " به شکل «{$shown}» دیده می‌شود";
        $names = array_values(array_filter(PriceCurrency::cases(), static fn(PriceCurrency $currency): bool => preg_match(self::CURRENCY_WORDS[$currency->value], $unit) === 1));
        $scales = array_filter(self::SCALES, static fn(string $word): bool => str_contains($unit, $word), ARRAY_FILTER_USE_KEY);
        $said = [];
        foreach ($names as $says) {
            // The figures are the amount in the currency named — «تومن» over one zero of Rial dropped — or they are not.
            if ($says !== $style->currency && array_sum($scales) + self::exponent($style->currency) - self::exponent($says) !== $style->zeros) {
                $said[] = "{$named}: واحد از {$says->label()} می‌گوید ولی عددها به {$style->currency->label()} شمرده می‌شوند: {$seen}.";
            }
        }
        if ($scales !== []) {
            $counted = count($names) === 1 ? $names[0] : $style->currency;
            $needs = array_sum($scales) + self::exponent($style->currency) - self::exponent($counted);
            if ($needs !== $style->zeros) {
                $shift = $needs - $style->zeros;
                $dropped = $style->zeros === 0 ? 'صفری حذف نمی‌شود' : Fmt::digits($style->zeros) . ' صفر حذف می‌شود';
                $times = Fmt::number(10 ** abs($shift)) . ' برابر' . ($shift < 0 ? ' کمتر' : '');
                $fix = $needs < 0 || $needs > PriceStyle::ZEROS_MAX ? '' : ' با این واحد ' . ($needs === 0 ? 'صفری حذف نکنید' : Fmt::digits($needs) . ' صفر حذف کنید') . '.';
                $said[] = "{$named}: واحد «" . implode(' ', array_keys($scales)) . "» دارد ولی {$dropped}: {$seen} و مشتری مبلغ‌ها را {$times} می‌خواند.{$fix}";
            }
        }

        return $said;
    }

    /** How many of `$currency` a Toman is, as a power of ten. */
    private static function exponent(PriceCurrency $currency): int
    {
        return (int) log10($currency->factor());
    }
}
