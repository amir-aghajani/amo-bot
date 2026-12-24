<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Catalog;

use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;

/**
 * The plan form's «ارز قیمت» and «قیمت ثابت ارزی» (the draft PlanEditScreen keeps). «ارز قیمت»: the currency the plan's
 * prices are written in — Toman, or one whose rate is usable now (one not usable said why, never picked; the draft's own
 * stays) —, each with the rate its prices come to Toman at; a change asked first while any price is written (every
 * price written in the old one is emptied, to be typed in the new: PlanDraft::inCurrency()), then on to the price — a
 * new plan's next question, an edit's price tab. «قیمت ثابت ارزی»: the plan's regular price in other currencies, each
 * charged as it is by a method in that currency — added in a currency picked (not Toman, not the plan's own, one not
 * usable now too: a method with its own rate charges it all the same, the others wait for the rate), its amount typed
 * at that currency's decimals, changed, taken out; one set aside by a change of currency comes back when the plan
 * leaves that currency again. Kept in the draft until the plan is saved.
 *
 * Actions: `v` (code: picked; asks first when prices would be emptied) → `vy` (code), `fp` (the fixed prices), `fa`
 * (the currencies to add one in), `fe` (code: asks its amount), `fx` (code: taken out).
 */
final class PlanCurrencyScreen extends BaseScreen
{
    public const ID = 'plc';

    public const TITLE = '💱 ارز قیمت';

    /** «قیمت ثابت ارزی»'s screen. */
    public const FIXED = '💵 قیمت ثابت ارزی';

    public function show(Admin $admin, array $args): View
    {
        $draft = PlanEditScreen::draft($admin);
        if ($draft === null) {
            return $admin->open(PlansScreen::ID);
        }

        return $this->picker($admin, $draft);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $draft = PlanEditScreen::draft($admin);
        if ($draft === null) {
            return $admin->open(PlansScreen::ID);
        }
        $code = (string) ($args[0] ?? '');

        switch ($action) {
            case 'v':
            case 'vy':
                return $this->picked($admin, $draft, $code, $action === 'vy');
            case 'fp':
                return $this->fixed($admin, $draft);
            case 'fa':
                return $this->adding($admin, $draft);
            case 'fe':
                $currency = self::fixable($draft, $code);
                if ($currency === null) {
                    return $this->fixed($admin, $draft);
                }
                $now = PlanDraft::fixed($draft)[$currency->value] ?? null;

                return $admin->ask((new Prompt(
                    'قیمت ثابت به ' . $currency->title(),
                    self::ID,
                    'fe',
                    [$currency->value],
                    Fmt::e('قیمت عادی این پلن به ' . $currency->title() . '؛ روش پرداختی که به ' . $currency->title() . ' می‌گیرد، درست همین مبلغ را می‌خواهد.'),
                    Button::to(Words::CANCEL, self::ID, 'fp'),
                ))->current($now)->example(Currencies::example($currency))->limits('بیشتر از صفر، ' . Currencies::howTyped($currency)));
            case 'fx':
                $fixed = PlanDraft::fixed($draft);
                if (isset($fixed[$code])) {
                    unset($fixed[$code]);
                    PlanEditScreen::put($admin, ['fixed_prices' => $fixed], 'fixed_prices');
                    $admin->notice('🗑 از پیش‌نویس پلن برداشته شد');
                }

                return $this->fixed($admin, PlanEditScreen::draft($admin) ?? $draft);
        }

        return $this->picker($admin, $draft);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $draft = PlanEditScreen::draft($admin);
        if ($draft === null) {
            return $admin->open(PlansScreen::ID);
        }
        $currency = $action === 'fe' ? self::fixable($draft, (string) ($args[0] ?? '')) : null;
        if ($currency === null) {
            return $this->fixed($admin, $draft);
        }
        $amount = Amounts::typed($answer->text(), $currency)
            ?? throw ApiRefusal::typed('fixed_prices.' . $currency->value, 'مبلغ را ' . Currencies::howTyped($currency) . ' بنویسید، بیشتر از صفر؛ مثل ' . Currencies::example($currency) . '.');
        PlanEditScreen::put($admin, ['fixed_prices' => [$currency->value => $amount] + PlanDraft::fixed($draft)], 'fixed_prices');
        $admin->notice('✅ در پیش‌نویس پلن نوشته شد');

        return $this->fixed($admin, PlanEditScreen::draft($admin) ?? $draft);
    }

    /**
     * «ارز قیمت»: every currency of the catalog, the draft's marked ✅, each usable one with its rate now, each other with
     * a ⚠️ (tapped, it says why).
     *
     * @param array<string, mixed> $draft
     */
    private function picker(Admin $admin, array $draft): View
    {
        $now = PlanEditScreen::currencyOf($draft);
        $catalog = Currencies::read($admin);
        $view = View::make(self::TITLE, ...PlanEditScreen::under())
            ->line('قیمت، قیمت خرید اول و قیمت نماینده پلن به این ارز نوشته می‌شوند؛ قیمت تومانی آن با «نرخ فعلی» ارز حساب می‌شود و با تغییر نرخ خودکار عوض می‌شود.');
        $buttons = [];
        foreach ($catalog['currencies'] as $code => $currency) {
            $buttons[] = Button::to(Currencies::choice($currency, $now), self::ID, 'v', $code);
        }
        $view->grid(2, ...$buttons);
        $unusable = 'ارزی که نرخش آماده نیست (خاموش، قدیمی یا منتظر تایید در «نرخ ارز») انتخاب نمی‌شود؛ ⚠️ را بزنید تا دلیلش را ببینید.';
        if (PlanEditScreen::asking($admin)) {
            // A new plan's question: kept as it is, on to the price.
            return $view->row(Button::to(Words::SKIP, PlanEditScreen::ID, 'skip', 'price_currency'))->transient()->help($unusable)->back(PlanEditScreen::ID, 'sum');
        }

        return $view->help($unusable . ' با تغییر ارز، همه قیمت‌های پلن — و قیمت‌های خرید اضافه خود پلن — پاک می‌شوند تا به ارز تازه بنویسید؛ همان عددهای قبلی به ارز تازه پذیرفته نمی‌شوند.')
            ->back(PlanEditScreen::ID, 'sum', 'quota');
    }

    /**
     * Currency `$code` picked: the draft's own goes on as it is; one not usable said why, nothing changed; another asked
     * first while a price would be emptied (`$sure` once asked), then put in the draft — on to the price.
     *
     * @param array<string, mixed> $draft
     * @throws ApiRefusal
     */
    private function picked(Admin $admin, array $draft, string $code, bool $sure): View
    {
        $to = Currency::tryFrom($code);
        if ($to === null) {
            return $this->picker($admin, $draft);
        }
        if ($to !== PlanEditScreen::currencyOf($draft)) {
            $currency = Currencies::read($admin)['currencies'][$to->value] ?? null;
            if ($currency === null || !$currency['usable']) {
                $admin->alert('«' . $to->title() . '» الان انتخاب نمی‌شود: ' . ($currency['reason'] ?? 'نرخ آن آماده نیست.'));

                return $this->picker($admin, $draft);
            }
            if (!$sure && PlanDraft::priced($draft)) {
                return $admin->confirm(
                    'ارز قیمت ' . $to->title() . ' شود؟',
                    Button::to(Words::yes($to->title() . ' شود'), self::ID, 'vy', $to->value),
                    Button::to(Words::CANCEL, self::ID),
                    Fmt::e('همه قیمت‌های پلن، و قیمت‌های خرید اضافه خودش، به ' . PlanEditScreen::currencyOf($draft)->title() . ' نوشته شده‌اند و پاک می‌شوند تا آن‌ها را به ' . $to->title() . ' بنویسید؛ همان عددهای قبلی به ارز تازه پذیرفته نمی‌شوند. تا ذخیره پلن، چیزی در خود پلن عوض نمی‌شود.'),
                );
            }
            PlanEditScreen::put($admin, PlanDraft::inCurrency($draft, $to), 'price_currency');
            $admin->notice('💱 ارز قیمت: ' . $to->title() . ($to->isBase() ? '' : '؛ قیمت‌ها را به ' . $to->title() . ' بنویسید'));
        }

        // On to the price: a new plan's next question, an edit's price tab.
        return PlanEditScreen::asking($admin) ? $admin->open(PlanEditScreen::ID, 'next', ['price_currency']) : $admin->open(PlanEditScreen::ID, 'sum', ['quota']);
    }

    /**
     * «قیمت ثابت ارزی»: each fixed price with whether its currency's rate is usable now, a button to change and to take out
     * each, and one to add another.
     *
     * @param array<string, mixed> $draft
     */
    private function fixed(Admin $admin, array $draft): View
    {
        $fixed = PlanDraft::fixed($draft);
        $catalog = $fixed === [] ? null : Currencies::read($admin);
        $view = View::make(self::FIXED, ...PlanEditScreen::under(Fmt::bare(PlanDraft::TABS['quota'])));
        $facts = [];
        $buttons = [];
        foreach ($fixed as $code => $amount) {
            $currency = Currency::from($code);
            $known = $catalog['currencies'][$code] ?? null;
            $facts[$currency->title()] = Currencies::amount($amount, $currency) . ($known !== null && !$known['usable'] ? ' · ' . Currencies::UNUSABLE . ' نرخش الان آماده نیست؛ روشی که نرخ خودش را دارد (مثل NOWPayments با نرخ دلار خودش) باز هم همین مبلغ را می‌خواهد، و بقیه روش‌های این ارز تا آماده شدن نرخ نشان داده نمی‌شوند' : '');
            $buttons[] = Button::to(Words::edit($currency->title()), self::ID, 'fe', $code);
            $buttons[] = Button::to(Words::DELETE . ' ' . $currency->title(), self::ID, 'fx', $code);
        }
        if ($facts === []) {
            $view->line('این پلن قیمت ثابتی به ارز دیگری ندارد: روش پرداختی که به ارز دیگری می‌گیرد، قیمت تومانی را با نرخ همان ارز می‌خواهد.');
        } else {
            $view->card($facts);
        }

        return $view->grid(2, ...$buttons)
            ->row(Button::to(Words::add('قیمت ثابت'), self::ID, 'fa')->success())
            ->help('قیمت عادی این پلن به ارزهای دیگر: روش پرداختی که به همان ارز می‌گیرد (مثل NOWPayments به دلار) درست همین مبلغ را می‌خواهد — نرخ خودش را داشته باشد یا نه —، و بقیه روش‌ها قیمت تومانی را. قیمت خرید اول و قیمت نماینده به همان نسبت از آن حساب می‌شود. ارز خود پلن (' . Fmt::e(PlanEditScreen::currencyOf($draft)->title()) . ') و تومان قیمت ثابت نمی‌گیرند. تا ذخیره پلن در پیش‌نویس می‌ماند.')
            ->back(PlanEditScreen::ID, 'sum', 'quota');
    }

    /**
     * The currencies a fixed price may be added in: not Toman, not the plan's own, not one it has — one not usable now
     * too, marked (a method with its own rate charges it all the same; the others wait for the rate).
     *
     * @param array<string, mixed> $draft
     */
    private function adding(Admin $admin, array $draft): View
    {
        $fixed = PlanDraft::fixed($draft);
        $buttons = [];
        foreach (Currencies::read($admin)['currencies'] as $code => $currency) {
            if (self::fixable($draft, $code) !== null && !isset($fixed[$code])) {
                $buttons[] = Button::to(($currency['usable'] ? '' : Currencies::UNUSABLE . ' ') . $currency['name'], self::ID, 'fe', $code);
            }
        }

        return View::make(Words::add('قیمت ثابت'), ...PlanEditScreen::under(Fmt::bare(self::FIXED)))
            ->line('به کدام ارز؟ ⚠️ یعنی نرخ آن ارز الان آماده نیست: روشی که نرخ خودش را دارد (مثل NOWPayments با نرخ دلار خودش) همین الان هم قیمت ثابت را می‌خواهد، و بقیه روش‌های آن ارز وقتی نرخش آماده شد.')
            ->grid(2, ...$buttons)
            ->back(self::ID, 'fp');
    }

    /**
     * The currency of `$code` while the draft may take a fixed price in it: neither Toman nor the plan's own; null
     * otherwise.
     *
     * @param array<string, mixed> $draft
     */
    private static function fixable(array $draft, string $code): ?Currency
    {
        $currency = Currency::tryFrom($code);

        return $currency === null || $currency->isBase() || $currency === PlanEditScreen::currencyOf($draft) ? null : $currency;
    }
}
