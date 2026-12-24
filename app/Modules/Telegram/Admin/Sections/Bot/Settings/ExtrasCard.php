<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Settings;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Subscriptions\Forms\ExtraOptions;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\PricedAmounts;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\Settings\PricedInCurrency;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;

/**
 * «حجم، زمان و کاربر اضافه» (`extras`, «خرید اضافه» in the menu): whether customers may buy extra traffic, time and
 * devices for a service, and the shop's price list — per extra the unit price, the amounts offered as buttons (each at
 * its own price or the unit price: typed «۱۰=۳۰۰۰۰، ۲۰»), and the least and most a customer may type —, shown while
 * extras are sold, as the panel holds them while not. The list is written in its «ارز قیمت» (`extras_currency`, Toman at
 * first), its prices typed and said in it (another currency in Latin, at its decimals), sold in Toman at its rate. The
 * currency is picked among the catalog's — one whose rate is not usable said why, never picked — and a change empties
 * the list's prices and amounts offered in the same save, asked first while it has any: the server refuses a price sent as
 * it was written in the other currency, and an amount offered with no price.
 *
 * Actions besides BotCard's: `c` on «ارز قیمت» (its choice n: asks first while prices would be emptied), `cury` (code).
 */
final class ExtrasCard extends BotCard
{
    use PricedInCurrency;

    public const ID = 'bsx';

    public const TITLE = Icons::EXTRAS . ' حجم، زمان و کاربر اضافه';

    /** «ارز قیمت»: the currency the list's prices are written in. */
    public const CURRENCY = 'extras_currency';

    /** Each extra's words: [title, unit price, amounts offered, least, most, unit, its part's emoji]. */
    private const KINDS = [
        'traffic' => ['حجم اضافه', 'قیمت هر گیگابایت', 'حجم‌های پیشنهادی', 'کمترین حجم دلخواه', 'بیشترین حجم دلخواه', 'گیگابایت', '📶'],
        'time' => ['زمان اضافه', 'قیمت هر روز', 'زمان‌های پیشنهادی', 'کمترین زمان دلخواه', 'بیشترین زمان دلخواه', 'روز', '⏳'],
        'devices' => ['کاربر اضافه', 'قیمت هر کاربر برای ۳۰ روز', 'تعدادهای پیشنهادی', 'کمترین تعداد دلخواه', 'بیشترین تعداد دلخواه', 'کاربر', '👤'],
    ];

    protected function group(): string
    {
        return 'extras';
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
        return 'مشتری برای سرویسی که دارد، جدا از تمدید، حجم، زمان یا کاربر بیشتر می‌خرد؛ هر کدام جدا، از صفحه همان سرویس در ربات و وب‌سایت. قیمت‌های اینجا برای همه پلن‌هاست، مگر پلنی که قیمت‌های خودش را دارد (فرم پلن، بخش «خرید اضافه»).';
    }

    protected function fields(): array
    {
        $fields = [FieldDef::toggle('extras_enabled', 'فروش حجم، زمان و کاربر اضافه', 'خاموش که باشد، هیچ‌کدام فروخته نمی‌شود: نه با این قیمت‌ها و نه با قیمت‌های خود پلن‌ها.')];
        foreach (self::KINDS as $kind => [, $price, $options, $least, $most, $unit]) {
            $fields[] = FieldDef::money("extra_{$kind}_price", $price, "خالی: فقط {$options} با قیمت خودشان فروخته می‌شوند و مشتری مقدار دلخواه نمی‌نویسد.")->nullable()->when('extras_enabled', [true]);
            $fields[] = FieldDef::text("extra_{$kind}_options", $options, "دکمه‌هایی که مشتری می‌بیند؛ مقداری که قیمت ندارد به {$price} فروخته می‌شود.")->nullable()->when('extras_enabled', [true]);
            $fields[] = FieldDef::number("extra_{$kind}_min", $least, $unit)->when('extras_enabled', [true]);
            $fields[] = FieldDef::number("extra_{$kind}_max", $most, $unit, "نمی‌تواند از «{$least}» کمتر باشد.")->when('extras_enabled', [true]);
        }
        $fields[] = FieldDef::choice(self::CURRENCY, 'ارز قیمت', Currencies::names(), 'قیمت‌های این فهرست به این ارز نوشته می‌شوند و مشتری به تومان می‌پردازد: قیمت هر واحد با «نرخ فعلی» ارز حساب و به تومان کامل گرد می‌شود. قیمت‌های خود پلن‌ها به ارز همان پلن است. با تغییر ارز، قیمت‌ها و مقدارهای پیشنهادی این فهرست پاک می‌شوند تا به ارز تازه بنویسید.')->when('extras_enabled', [true]);

        return $this->described($fields);
    }

    /** The panel's parts of the price list: one for each extra, its four fields. */
    protected function parts(): array
    {
        $parts = [];
        foreach (self::KINDS as $kind => [$title, , , , , , $emoji]) {
            $parts[] = [$emoji . ' ' . $title, ["extra_{$kind}_price", "extra_{$kind}_options", "extra_{$kind}_min", "extra_{$kind}_max"]];
        }

        return $parts;
    }

    protected function notes(): array
    {
        return [
            'حجم اضافه: گیگابایت‌هایی که مشتری روی حجم سرویسش می‌خرد. در فروشگاه نماینده از حجم نمایندگی کم می‌شود، و بیشتر از حجمی که مانده پیشنهاد نمی‌شود.',
            'زمان اضافه: روزهایی که مشتری به زمان سرویسش اضافه می‌کند.',
            'کاربر اضافه: کاربرهایی که مشتری به تعداد کاربر هم‌زمان سرویسش اضافه می‌کند، تا پایان دوره فعلی سرویس؛ قیمتشان هم برای روزهای مانده تا همان روز حساب می‌شود و تمدید، تعداد کاربر پلن را می‌دهد. سرویسی که تعداد کاربرش نامحدود است، یا روی سروری است که پنلش تعداد کاربر را محدود نمی‌کند، کاربر اضافه نمی‌خرد.',
            'قیمت‌های کاربر اضافه برای ۳۰ روز است؛ هر سرویس به نسبت روزهای مانده‌اش می‌پردازد، مثلا سرویسی که ۱۵ روز مانده دارد نصف آن را.',
        ];
    }

    protected function warnings(Admin $admin, array $values): array
    {
        if (($values['extras_enabled'] ?? false) !== true) {
            return [];
        }
        $warnings = [];
        $currency = Currencies::of($values[self::CURRENCY] ?? null);
        if (!$currency->isBase()) {
            $known = Currencies::read($admin)['currencies'][$currency->value] ?? null;
            if ($known === null || !$known['usable']) {
                $warnings[] = 'قیمت‌ها به ' . $currency->title() . ' است و نرخ آن الان آماده نیست؛ تا آماده شود، خرید اضافه با این قیمت‌ها فروخته نمی‌شود. ' . ($known['reason'] ?? '');
            }
        }
        foreach (self::KINDS as $kind => [, $price, , , , $unit]) {
            if (($values["extra_{$kind}_price"] ?? null) !== null) {
                continue;
            }
            foreach (self::rows($values["extra_{$kind}_options"] ?? null) as $row) {
                if ($row['price'] === null) {
                    $warnings[] = self::amount($row['quantity'], $unit) . " قیمت ندارد؛ قیمت آن، یا {$price} را بنویسید.";
                    break;
                }
            }
        }

        return $warnings;
    }

    /**
     * A field's value on the card: a price and an amount's own price in the list's currency — another than Toman in
     * Latin, at its decimals —, the amounts offered each with its own price or the unit's.
     */
    protected function value(FieldDef $field, array $values): string
    {
        $currency = Currencies::of($values[self::CURRENCY] ?? null);
        $value = $values[$field->name] ?? null;
        if (self::kindOf($field, 'price') !== null && !$currency->isBase()) {
            return is_scalar($value) && (string) $value !== '' ? Currencies::amount((string) $value, $currency) : Fmt::NONE;
        }
        $kind = self::kindOf($field, 'options');
        if ($kind === null) {
            return parent::value($field, $values);
        }
        $rows = self::rows($value);
        if ($rows === []) {
            return 'هیچ';
        }

        return implode('، ', array_map(static fn(array $row): string => Fmt::e(self::amount($row['quantity'], self::KINDS[$kind][5])) . ' · ' . ($row['price'] === null ? 'به قیمت واحد' : Currencies::amount((string) $row['price'], $currency)), $rows));
    }

    protected function explain(FieldDef $field, array $values): ?string
    {
        foreach (self::KINDS as $kind => [$title, $price]) {
            if ($field->name !== "extra_{$kind}_max") {
                continue;
            }

            return ($values["extra_{$kind}_price"] ?? null) !== null
                ? "{$title}: مشتری می‌تواند مقدار دلخواهش را هم بنویسد، بین کمترین و بیشترین."
                : "{$title}: تا {$price} خالی است، مشتری مقدار دلخواه نمی‌نویسد و کمترین و بیشترین به کار نمی‌آیند.";
        }

        return null;
    }

    /**
     * «ارز قیمت» picked among the catalog's; a price and the amounts offered asked in the list's currency, the question
     * carrying it (input(): an answer to it is read in no other).
     */
    protected function question(Admin $admin, FieldDef $field, array $values): ?View
    {
        $currency = Currencies::of($values[self::CURRENCY] ?? null);
        if ($field->name === self::CURRENCY) {
            return $this->currencyPicker($admin, $field, $currency);
        }
        if (self::kindOf($field, 'price') !== null) {
            $current = $values[$field->name] ?? null;
            $prompt = (new Prompt($field->label . ($currency->isBase() ? '' : ' (' . $currency->title() . ')'), $this->screen(), 'e', [$field->name, $currency->value], $field->hint, Button::to(Words::CANCEL, $this->screen(), self::VIEW)))
                ->current($currency->isBase() ? $field->current($current) : Currencies::typedBack($current, $currency))
                ->example($currency->isBase() ? $field->exampleOf() : Currencies::example($currency))
                ->limits($currency->isBase() ? $field->limits : 'بیشتر از صفر، ' . Currencies::howTyped($currency));
            if ($current !== null && $current !== '') {
                $prompt->clearable($this->screen(), 'x', $field->name);
            }

            return $admin->ask($prompt);
        }
        $kind = self::kindOf($field, 'options');
        if ($kind === null) {
            return null;
        }
        $unit = self::KINDS[$kind][5];
        $rows = self::rows($values[$field->name] ?? null);
        $hint = implode("\n", [
            $field->hint,
            $currency->isBase()
                ? "هر مقدار در یک خط یا با «،» جدا؛ قیمت اختیاری بعد از «=»، به تومان: «۱۰=۳۰۰۰۰» یعنی ۱۰ {$unit} ۳۰٬۰۰۰ تومان، «۵۰» یعنی ۵۰ {$unit} به قیمت واحد."
                : "هر مقدار در یک خط یا با «،» جدا؛ قیمت اختیاری بعد از «=»، به {$currency->title()} (" . Currencies::howTyped($currency) . '): «10=' . Currencies::example($currency) . "»، و «۵۰» یعنی ۵۰ {$unit} به قیمت واحد.",
        ]);
        $prompt = (new Prompt($field->label, $this->screen(), 'e', [$field->name, $currency->value], $hint, Button::to(Words::CANCEL, $this->screen(), self::VIEW)))
            // The value now in the form an answer takes, so copied it may be sent back changed.
            ->current(implode('، ', array_map(static fn(array $row): string => $row['quantity'] . ($row['price'] === null ? '' : '=' . ($currency->isBase() ? $row['price'] : Currencies::typedBack($row['price'], $currency))), $rows)))
            ->example($currency->isBase() ? '10=30000، 20=55000، 50' : '10=' . Currencies::example($currency) . '، 50')
            ->limits('حداکثر ' . Persian::number(ExtraOptions::MOST) . ' مقدار');
        if ($rows !== []) {
            $prompt->clearable($this->screen(), 'x', $field->name);
        }

        return $admin->ask($prompt);
    }

    /**
     * An answer to a price or the amounts offered, asked in a currency (the question's second argument): read only while
     * the list is still in it — changed meanwhile (the panel, another admin), said and the card shown as it stands now,
     * nothing saved: a number typed in Toman is never kept as Tether.
     */
    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $asked = isset($args[1]) ? Currency::tryFrom($args[1]) : null;
        if ($action === 'e' && $asked !== null) {
            $this->here = $admin;
            $values = $this->source()->load($admin);
            $now = Currencies::of($values[self::CURRENCY] ?? null);
            if ($now !== $asked) {
                $admin->alert('ارز قیمت این فهرست همین حالا ' . $now->title() . ' شد و پاسخ به ' . $asked->title() . ' ذخیره نشد؛ قیمت را دوباره، به ' . $now->title() . '، بنویسید.');

                return $this->card($admin, $values);
            }
        }

        return parent::input($admin, $action, $args, $answer);
    }

    /**
     * A price in another currency than Toman, or the amounts offered (PricedAmounts), read in the list's currency: Toman
     * whole, another currency at most its decimals.
     */
    protected function parse(FieldDef $field, Answer $answer): ?array
    {
        $currency = $this->here === null ? Currency::IRT : Currencies::of($this->source()->load($this->here)[self::CURRENCY] ?? null);
        if (self::kindOf($field, 'price') !== null) {
            if ($currency->isBase()) {
                return null;
            }

            return ['value' => Currencies::price($answer->text(), $currency) ?? throw ApiRefusal::typed($field->name, 'مبلغ را ' . Currencies::howTyped($currency) . ' بنویسید، بیشتر از صفر؛ مثل ' . Currencies::example($currency) . '.')];
        }
        if (self::kindOf($field, 'options') === null) {
            return null;
        }

        return ['value' => PricedAmounts::read(
            $answer->text(),
            $currency,
            $field->name,
            static fn(string $part): string => "«{$part}» خوانده نشد؛ هر مقدار یک عدد است، و قیمتش اگر دارد بعد از «=»" . ($currency->isBase() ? '' : '، ' . Currencies::howTyped($currency)) . '.',
        )];
    }

    /** «ارز قیمت» picked among its choices (`c`, as any choice's): its own way — repriced(). */
    public function act(Admin $admin, string $action, array $args): View
    {
        if ($action === 'c' && $this->named($args)?->name === self::CURRENCY && isset($args[1]) && ctype_digit($args[1])) {
            $this->here = $admin;

            return $this->repriced($admin, $this->source()->load($admin), (string) (array_keys(Currencies::names())[(int) $args[1]] ?? ''));
        }

        return parent::act($admin, $action, $args);
    }

    /** `cury` (code: picked, asked); BotCard's else. */
    protected function action(Admin $admin, string $action, array $args, array $values): View
    {
        return $action === 'cury' ? $this->repriced($admin, $values, (string) ($args[0] ?? ''), $args) : parent::action($admin, $action, $args, $values);
    }

    /** Every extra's unit price and the amounts offered. */
    private function unpriced(array $values): array
    {
        foreach (array_keys(self::KINDS) as $kind) {
            $values["extra_{$kind}_price"] = null;
            $values["extra_{$kind}_options"] = [];
        }

        return $values;
    }

    private function isPriced(array $values): bool
    {
        return $this->unpriced($values) !== $values;
    }

    private function repricing(Currency $now, Currency $to): array
    {
        return ['خرید اضافه', 'قیمت هر گیگابایت، هر روز و هر کاربر، و حجم‌ها، زمان‌ها و تعدادهای پیشنهادی این فهرست به ' . $now->title() . ' نوشته شده‌اند و پاک می‌شوند تا آن‌ها را به ' . $to->title() . ' بنویسید؛ تا آن موقع خرید اضافه با قیمت‌های فروشگاه فروخته نمی‌شود. قیمت‌های خود پلن‌ها عوض نمی‌شوند.'];
    }

    /** The extra whose `$part` (its unit `price`, its `options` offered) `$field` is; null for another field. */
    private static function kindOf(FieldDef $field, string $part): ?string
    {
        foreach (array_keys(self::KINDS) as $kind) {
            if ($field->name === "extra_{$kind}_{$part}") {
                return $kind;
            }
        }

        return null;
    }

    /**
     * The amounts offered as the panel answers them: each its quantity and its own price (null: the unit price).
     *
     * @return list<array{quantity: int, price: int|string|null}>
     */
    private static function rows(mixed $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $row) {
            if (is_array($row) && is_numeric($row['quantity'] ?? null)) {
                $price = $row['price'] ?? null;
                $rows[] = ['quantity' => (int) $row['quantity'], 'price' => is_int($price) || is_string($price) ? $price : null];
            }
        }

        return $rows;
    }

    private static function amount(int $quantity, string $unit): string
    {
        return Persian::number($quantity) . ' ' . $unit;
    }
}
