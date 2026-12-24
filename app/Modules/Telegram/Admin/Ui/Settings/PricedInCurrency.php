<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui\Settings;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * «ارز قیمت» of a settings card whose prices are written in one currency (the shop's extras, the custom services): its
 * field CURRENCY picked among the catalog's — one whose rate is not usable said why, never picked —, and a change that
 * empties every price written in the other currency in the same save, asked first while there is one. The card's act()
 * hands `c` on that field to repriced(), and its action() `cury` (code: picked, asked).
 */
trait PricedInCurrency
{
    /**
     * `$values` with every price written in the card's currency emptied.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    abstract private function unpriced(array $values): array;

    /**
     * Whether `$values` has a price to lose: a change of the currency is asked first.
     *
     * @param array<string, mixed> $values
     */
    abstract private function isPriced(array $values): bool;

    /**
     * The question before a change that empties prices: what of the card's (after «ارز قیمت»), and what the change does.
     *
     * @return array{0: string, 1: string} Plain text
     */
    abstract private function repricing(Currency $now, Currency $to): array;

    /**
     * «ارز قیمت» set to `$code`: the one in force, or one while the field is hidden, the card; one whose rate is not
     * usable said why, the choices again; another asked first while isPriced(), then saved in one save with the prices
     * emptied — those it was asked of: ones written since are asked about anew.
     *
     * @param array<string, mixed> $values
     * @param list<string>|null $yes The yes's arguments; null: picked just now, not asked yet
     * @throws ApiRefusal
     */
    private function repriced(Admin $admin, array $values, string $code, ?array $yes = null): View
    {
        $to = Currency::tryFrom($code);
        $field = $this->named([self::CURRENCY]);
        $now = Currencies::of($values[self::CURRENCY] ?? null);
        if ($to === null || $field === null || !$field->shown($values) || $to === $now) {
            return $this->card($admin, $values);
        }
        $this->focus($admin, $field);
        $known = Currencies::read($admin)['currencies'][$to->value] ?? null;
        if ($known === null || !$known['usable']) {
            $admin->alert('«' . $to->title() . '» الان انتخاب نمی‌شود: ' . ($known['reason'] ?? 'نرخ آن آماده نیست.'));

            return $this->currencyPicker($admin, $field, $now);
        }
        $emptied = (string) json_encode([$now->value, array_intersect_key($values, $this->unpriced([]))]);
        if ($this->isPriced($values) && ($yes === null || !$admin->stillAbout($yes, $emptied))) {
            [$of, $what] = $this->repricing($now, $to);

            return $admin->confirm(
                'ارز قیمت ' . $of . ' ' . $to->title() . ' شود؟',
                Button::to(Words::yes($to->title() . ' شود'), $this->screen(), 'cury', $to->value)->about($emptied),
                Button::to(Words::CANCEL, $this->screen(), self::VIEW),
                Fmt::e($what),
                danger: true,
            );
        }

        return $this->store($admin, $field, $this->unpriced($values), $to->value);
    }

    /**
     * «ارز قیمت»'s choices (`c`, as any choice's): every currency of the catalog, the one in force marked ✅, each other
     * usable one with its rate, one not usable with ⚠️ (tapped, it says why).
     */
    private function currencyPicker(Admin $admin, FieldDef $field, Currency $now): View
    {
        $codes = array_keys($field->options);
        $buttons = [];
        foreach (Currencies::read($admin)['currencies'] as $code => $currency) {
            $at = array_search($code, $codes, true);
            if ($at !== false) {
                $buttons[] = Button::to(Currencies::choice($currency, $now), $this->screen(), 'c', $field->name, $at);
            }
        }

        return View::make($field->label, ...$this->within())->line(Fmt::e($field->hint))->grid(2, ...$buttons)->back($this->screen(), self::VIEW);
    }
}
