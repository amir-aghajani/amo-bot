<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Rates;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Text;

/**
 * One currency of «نرخ ارز» (a row of the panel's page): where its rate stands — its state and why, the rate its prices
 * come to Toman at, its source's last reading and when, when it grows too old, a new rate held back or its first rate
 * waiting with «پذیرفتن» (asked first; it accepts the rate the screen showed and none other: its button carries a mark
 * of it, the rate kept in the screen's state, and a rate that moved meanwhile is said and shown anew) — and how it is
 * made: on or off (off asked first: what is priced in it stops selling), its sources in the order they are asked (each
 * ticked on or off, one moved up — or the owner's own number, the manual rate, alone), the symbol each reads it by, the
 * side of a source's prices, the markup. Each change saved at once, alone (PATCH /rates/settings), the server's checks
 * answering it.
 *
 * Actions, each with the currency's code: `on` (1|0, `y` once asked), `acc` (mark: asks) → `accy` (mark), `src` (the
 * sources) → `sad` / `srm` / `sup` (source: added at the end, taken out, moved up), `sym` (the symbols) → `sy` (source:
 * asks) / `syx` (source: back to the source's own), `side` → `sd` (side), `mk` (asks the markup), `man` (asks the manual
 * rate).
 */
final class RateCurrencyScreen extends BaseScreen
{
    public const ID = 'fxc';

    /** The screen's state of the rate each currency's «پذیرفتن» was drawn under, by code. */
    private const SEEN = 'seen';

    /** A switch's third argument once its question was answered yes. */
    private const ASKED = 'y';

    /** How a chain of sources is read. */
    private const IN_TURN = 'نرخ به ترتیب از منبع‌ها خوانده می‌شود: از هر منبع فقط وقتی که قبلی‌ها نرخی نداده باشند.';

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        return $this->view($admin, Rates::read($admin), (string) ($args[0] ?? ''));
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $code = (string) ($args[0] ?? '');
        $rates = Rates::read($admin);
        $currency = Rates::currency($rates, $code);
        if ($currency === null) {
            return $admin->open(RatesScreen::ID);
        }
        $name = (string) ($currency['name'] ?? $code);
        $arg = (string) ($args[1] ?? '');
        $settings = Rates::settings($currency);

        switch ($action) {
            case 'on':
                $on = $arg === '1';
                if (($settings['enabled'] ?? false) === $on) {
                    break;
                }
                if (!$on && ($args[2] ?? '') !== self::ASKED) {
                    return $admin->confirm(
                        '«' . $name . '» خاموش شود؟',
                        Button::to(Words::TURN_OFF, self::ID, 'on', $code, 0, self::ASKED),
                        Button::to(Words::CANCEL, self::ID, Nav::SHOW, $code),
                        Fmt::e('تا دوباره روشنش نکنید، هر چه به ' . $name . ' قیمت دارد (پلن، خرید اضافه، سرویس دلخواه) فروخته نمی‌شود و روش پرداختی که مبلغش را با نرخ همین ارز حساب می‌کند پیشنهاد نمی‌شود.'),
                        danger: true,
                    );
                }

                return $this->saved($admin, $code, ['enabled' => $on], ($on ? '✅ ' : '⏸ ') . '«' . $name . '» ' . ($on ? 'روشن' : 'خاموش') . ' شد', 'show');
            case 'acc':
            case 'accy':
                return $this->accept($admin, $rates, $currency, $args, $action === 'accy');
            case 'src':
                return $this->chain($admin, $rates, $currency);
            case 'sad':
            case 'srm':
            case 'sup':
                return $this->chained($admin, $rates, $currency, $action, $arg);
            case 'sym':
                return $this->symbols($rates, $currency);
            case 'sy':
                return $this->askSymbol($admin, $rates, $currency, $arg);
            case 'syx':
                return $this->saved($admin, $code, ['symbols' => [$arg => null]], '✅ نماد خود منبع برگشت', 'sym');
            case 'side':
                return $this->sides($rates, $currency);
            case 'sd':
                if (!isset(Rates::sides($rates, $currency)[$arg])) {
                    return $this->sides($rates, $currency);
                }

                return $this->saved($admin, $code, ['side' => $arg], '✅ قیمت «' . Rates::side($rates, $arg, short: true) . '» انتخاب شد', 'show');
            case 'mk':
                return $admin->ask((new Prompt(
                    'افزایش یا کاهش نرخ ' . $name,
                    self::ID,
                    'mk',
                    [$code],
                    Fmt::e('قیمت‌های تومانی با نرخی این‌قدر درصد بالاتر حساب می‌شوند؛ برای نرخ پایین‌تر، عدد منفی بنویسید. «حد جهش نرخ» بدون این درصد سنجیده می‌شود و مبلغی که روش پرداخت از مشتری می‌خواهد هیچ‌وقت با آن کمتر نمی‌شود.'),
                    Button::to(Words::CANCEL, self::ID, Nav::SHOW, $code),
                ))->current(Fmt::plain(Rates::percent($settings['markup'] ?? '0')))->example('۱٫۵')->limits('از ' . Rates::percent('-50') . ' تا ۱۰۰٪، حداکثر با دو رقم اعشار'));
            case 'man':
                $manual = Rates::manual($currency);

                return $admin->ask((new Prompt(
                    'نرخ دستی ' . $name,
                    self::ID,
                    'man',
                    [$code],
                    Fmt::e('قیمت هر یک ' . $name . ' به تومان. همین عدد به کار می‌رود، بدون افزایش درصدی، حد جهش و تایید اولین نرخ، و تا خودتان عوضش نکنید قدیمی نمی‌شود.' . ($manual ? '' : ' با ذخیره، جای منبع‌های این ارز را می‌گیرد.')),
                    Button::to(Words::CANCEL, self::ID, $manual ? Nav::SHOW : 'src', $code),
                ))->current(Json::text($settings, 'manual_rate') === null ? null : Fmt::plain(Currencies::rate(Json::text($settings, 'manual_rate'))))->example('۹۰۰۰۰')->limits('بیشتر از صفر، حداکثر با هشت رقم اعشار'));
        }

        return $this->view($admin, $rates, $code);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $code = (string) ($args[0] ?? '');
        // As typed — a comma too: the server reads one between groups of three digits as a separator and refuses any
        // other (never «1,5» read as 15) —, but a percent's sign and Toman's name beside it («۱٪۵» is no 15).
        $typed = trim(preg_replace('/^[٪%]|(?:[٪%]|تومان)\z/u', '', trim(Text::undirected($answer->latin()))) ?? '');

        return match ($action) {
            'sy' => $this->saved($admin, $code, ['symbols' => [(string) ($args[1] ?? '') => trim($answer->latin())]], '✅ نماد ذخیره شد', 'sym'),
            'mk' => $this->saved($admin, $code, ['markup' => $typed], '✅ افزایش یا کاهش نرخ ذخیره شد', 'show'),
            'man' => $this->saved($admin, $code, ['sources' => [Rates::MANUAL], 'manual_rate' => $typed], '✅ نرخ دستی ذخیره شد', 'show'),
            default => $this->show($admin, [$code]),
        };
    }

    /**
     * `$changes` of currency `$code` saved; `$done` said and its screen `$then` (`show`, `src`, `sym`) shown as the rates
     * then stand.
     *
     * @param array<string, mixed> $changes
     * @throws ApiRefusal
     */
    private function saved(Admin $admin, string $code, array $changes, string $done, string $then): View
    {
        $rates = Rates::save($admin, ['currencies' => [$code => $changes]]);
        $admin->notice($done);
        $currency = Rates::currency($rates, $code);
        if ($currency === null) {
            return $admin->open(RatesScreen::ID);
        }

        return match ($then) {
            'src' => $this->chain($admin, $rates, $currency),
            'sym' => $this->symbols($rates, $currency),
            default => $this->view($admin, $rates, $code),
        };
    }

    /**
     * The currency's screen.
     *
     * @param array<string, mixed> $rates
     */
    private function view(Admin $admin, array $rates, string $code): View
    {
        $currency = Rates::currency($rates, $code);
        if ($currency === null) {
            return $admin->open(RatesScreen::ID);
        }
        $status = (string) ($currency['status'] ?? '');
        $name = (string) ($currency['name'] ?? $code);
        $settings = Rates::settings($currency);
        $manual = Rates::manual($currency);
        $held = Json::text($currency, 'held_rate');
        $enabled = ($settings['enabled'] ?? false) === true;

        // Beside its name, what follows an amount of it — the panels' word for it —, not the code a row keeps (TON's is GRAM).
        $view = View::make(Rates::chip($status) . ' ' . $name . ' (' . Currencies::of($code)->unit() . ')', ...Rates::under());
        $reason = Json::text($currency, 'reason');
        if ($reason !== null && $status !== 'off') {
            $view->line('⚠️ ' . Fmt::e($reason));
        }
        $error = Json::text($currency, 'last_error');
        if ($error !== null && $status !== 'off' && !str_contains((string) $reason, $error)) {
            $view->line('❗️ آخرین خطا: ' . Fmt::e($error));
        }
        $live = Json::text($currency, 'live_rate');
        $view->card([
            'وضعیت' => Fmt::e((string) ($currency['status_label'] ?? $status)),
            'نرخ قیمت‌ها' => Currencies::rate(Json::text($currency, 'pricing_rate')),
            'نرخ خوانده‌شده' => $live === null ? null : Currencies::rate($live) . ' · ' . Fmt::e(Rates::label($rates, Json::text($currency, 'source'))),
            'خوانده شده' => $live === null ? null : Rates::when(Json::text($currency, 'fetched_at')),
            'زمان قیمت در منبع' => Json::text($currency, 'source_time') === null ? null : Fmt::date(Json::text($currency, 'source_time'), true),
            'قدیمی می‌شود' => Json::text($currency, 'stale_at') === null ? null : Fmt::date(Json::text($currency, 'stale_at'), true),
            ($status === 'waiting' ? 'اولین نرخ منتظر تایید' : 'نرخ تازه نگه‌داشته') => $held === null ? null
                : '<b>' . Currencies::rate($held) . '</b> · ' . Fmt::e(Rates::label($rates, Json::text($currency, 'held_source'))) . ' · ' . Rates::when(Json::text($currency, 'held_at')),
        ]);
        $view->section(Words::SETTINGS)->card([
            'روشن' => Fmt::onOff($enabled),
            'منبع‌ها' => Fmt::e(Rates::chainWords($rates, $currency)),
            'نرخ دستی' => $manual ? Currencies::rate(Json::text($settings, 'manual_rate')) : null,
            'قیمت' => $manual || Rates::chain($currency) === [] ? null : Fmt::e(Rates::side($rates, (string) ($settings['side'] ?? 'last'))),
            'افزایش یا کاهش نرخ' => $manual ? null : Rates::percent($settings['markup'] ?? '0'),
        ]);

        if ($held !== null) {
            // Its acceptance goes with this rate alone: kept, and marked on the button.
            $seen = (array) ($admin->state(self::ID)[self::SEEN] ?? []);
            $admin->remember(self::ID, [self::SEEN => [$code => $held] + $seen]);
            $view->row(Button::to('✔️ پذیرفتن ' . Fmt::plain(Currencies::rate($held)), self::ID, 'acc', $code)->about($held)->success());
        }
        $view->row($enabled ? Button::to(Words::TURN_OFF, self::ID, 'on', $code, 0)->danger() : Button::to(Words::TURN_ON, self::ID, 'on', $code, 1)->success());
        $view->tiles(
            Button::to(Words::edit('منبع‌ها'), self::ID, 'src', $code),
            $manual ? Button::to(Words::edit('نرخ دستی'), self::ID, 'man', $code) : null,
            !$manual && Rates::chain($currency) !== [] ? Button::to(Words::edit('نمادها'), self::ID, 'sym', $code) : null,
            !$manual && Rates::sides($rates, $currency) !== [] ? Button::to(Words::edit('قیمت'), self::ID, 'side', $code) : null,
            $manual ? null : Button::to(Words::edit('افزایش یا کاهش نرخ'), self::ID, 'mk', $code),
        );

        return $view->help('با «نرخ قیمت‌ها»، قیمت تومانی هر چه به ' . Fmt::e($name) . ' قیمت دارد حساب می‌شود و افزایش درصدی شما در آن هست. این نرخ فقط وقتی عوض می‌شود که نرخ منبع به اندازه «آستانه تغییر قیمت» از آن فاصله بگیرد.'
            . "\n\n" . 'نرخ تازه‌ای که بیشتر از «حد جهش نرخ» با نرخ پذیرفته‌شده فاصله دارد نگه داشته می‌شود و نرخ قبلی به کار می‌رود تا آن را بپذیرید یا نرخ به محدوده برگردد. اولین نرخ یک ارز وقتی خودش پذیرفته می‌شود که دو منبع نرخ‌هایی نزدیک به هم بدهند؛ وگرنه منتظر تایید شما می‌ماند.'
            . "\n\n" . self::IN_TURN)
            ->back(RatesScreen::ID)
            ->refresh(self::ID, Nav::SHOW, $code);
    }

    /**
     * «پذیرفتن»: the rate the screen showed (kept, its mark on the button), asked first — said as it is applied: the
     * accepted rate, without the markup; «نرخ قیمت‌ها» that rate plus the owner's markup; a rate a reading put there since,
     * within the agreement, taken instead —, then accepted, the rate applied and «نرخ قیمت‌ها» said. The screen having shown
     * another since (a rate that moved, an older window): said and the screen shown anew. One a reading moved on further
     * meanwhile, or a currency switched off, is refused with the server's words, the screen shown anew.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     * @param list<string> $args The button's: the currency, the rate's mark
     * @throws ApiRefusal
     */
    private function accept(Admin $admin, array $rates, array $currency, array $args, bool $sure): View
    {
        $code = (string) ($currency['code'] ?? '');
        $name = (string) ($currency['name'] ?? $code);
        $seen = ((array) ($admin->state(self::ID)[self::SEEN] ?? []))[$code] ?? null;
        if (!is_string($seen) || !Button::isAbout($args, $seen)) {
            $admin->alert('نرخ پیشنهادی عوض شده است؛ نرخ تازه را ببینید و اگر درست است، دوباره «پذیرفتن» را بزنید.');

            return $this->show($admin, [$code]);
        }
        if (!$sure) {
            $markup = (string) (Rates::settings($currency)['markup'] ?? '0');
            $plus = is_numeric($markup) && bccomp($markup, '0', 2) !== 0 ? 'همین نرخ با افزایش درصدی شما (' . Fmt::plain(Rates::percent($markup)) . ')' : 'همین نرخ (افزایش درصدی ندارد)';

            return $admin->confirm(
                'نرخ ' . Fmt::plain(Currencies::rate($seen)) . ' برای ' . $name . ' پذیرفته شود؟',
                Button::to(Words::yes('پذیرفته شود'), self::ID, 'accy', $code)->about($seen),
                Button::to(Words::CANCEL, self::ID, Nav::SHOW, $code),
                Fmt::e('این نرخ، نرخ پذیرفته‌شده ' . $name . ' می‌شود و «نرخ قیمت‌ها»ی آن ' . $plus . ' است؛ قیمت تومانی هر چه به ' . $name . ' قیمت دارد همین حالا با آن حساب می‌شود.'
                    . ' اگر بعد از باز شدن این صفحه نرخ تازه‌ای تا ' . Fmt::plain(Rates::percent(Json::part($rates, 'settings')['agreement'] ?? '0')) . ' نزدیک به آن خوانده شده باشد، همان پذیرفته می‌شود.'),
            );
        }
        try {
            $rates = Json::part($admin->api->post('/rates/accept', ['currency' => $code, 'rate' => $seen]), 'rates');
        } catch (ApiRefusal $refusal) {
            if (!in_array($refusal->status, [409, 422], true)) {
                throw $refusal;
            }
            $admin->alert($refusal->lines());

            return $this->show($admin, [$code]);
        }
        // The rate applied (the one a reading put there since, within the agreement, maybe) and what prices use now.
        $now = Rates::currency($rates, $code) ?? [];
        $admin->notice('✅ نرخ ' . Fmt::plain(Currencies::rate(Json::text($now, 'live_rate') ?? $seen)) . ' برای ' . $name . ' پذیرفته شد؛ نرخ قیمت‌ها: ' . Fmt::plain(Currencies::rate(Json::text($now, 'pricing_rate'))));

        return $this->view($admin, $rates, $code);
    }

    /**
     * The sources, the chain's ticked in its order — a tap takes one out, «🔼» moves it up —, the others to add at its end,
     * and the manual rate.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     */
    private function chain(Admin $admin, array $rates, array $currency): View
    {
        $code = (string) ($currency['code'] ?? '');
        $name = (string) ($currency['name'] ?? $code);
        $chain = Rates::chain($currency);
        $manual = Rates::manual($currency);
        $own = (array) (Rates::settings($currency)['symbols'] ?? []);
        $view = View::make('🔌 منبع‌های ' . $name, ...Rates::under($name))
            ->card(['منبع‌ها' => Fmt::e(Rates::chainWords($rates, $currency))])
            ->note(self::IN_TURN . ' از منبعی که کنارش «بی‌نماد» نوشته شده، فقط وقتی نرخ این ارز خوانده می‌شود که نمادش را خودتان بنویسید.');
        foreach (Rates::sources($rates) as $key => $source) {
            if ($key === Rates::MANUAL) {
                continue;
            }
            $label = Rates::label($rates, $key) . (isset($own[$key]) || isset(((array) ($source['symbols'] ?? []))[$code]) ? '' : ' · بی‌نماد');
            $at = $manual ? false : array_search($key, $chain, true);
            $view->row(...($at === false
                ? [Button::to(Words::UNTICKED . $label, self::ID, 'sad', $code, $key)]
                : [Button::to(Words::PICKED . Fmt::digits($at + 1) . '. ' . $label, self::ID, 'srm', $code, $key), $at > 0 ? Button::to(Words::UP, self::ID, 'sup', $code, $key) : null]));
        }
        $view->row(Button::to(($manual ? Words::PICKED : '✍️ ') . Rates::label($rates, Rates::MANUAL), self::ID, 'man', $code));

        return $view->back(self::ID, Nav::SHOW, $code);
    }

    /**
     * The chain changed at a tap: source `$key` added at its end (in place of the manual rate), taken out, or moved up —
     * saved, or nothing when it already is so (a second tap).
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     * @throws ApiRefusal
     */
    private function chained(Admin $admin, array $rates, array $currency, string $action, string $key): View
    {
        $code = (string) ($currency['code'] ?? '');
        $chain = Rates::manual($currency) ? [] : Rates::chain($currency);
        $at = array_search($key, $chain, true);
        $next = match (true) {
            $key === Rates::MANUAL || !isset(Rates::sources($rates)[$key]) => null,
            $action === 'sad' => $at === false ? [...$chain, $key] : null,
            $action === 'srm' => $at === false ? null : array_values(array_diff($chain, [$key])),
            default => $at === false || $at === 0 ? null : self::swapped($chain, $at),
        };
        if ($next === null) {
            return $this->chain($admin, $rates, $currency);
        }

        return $this->saved($admin, $code, ['sources' => $next], '✅ منبع‌ها ذخیره شد', 'src');
    }

    /**
     * `$chain` with the source at `$at` a place up.
     *
     * @param list<string> $chain
     * @return list<string>
     */
    private static function swapped(array $chain, int $at): array
    {
        [$chain[$at - 1], $chain[$at]] = [$chain[$at], $chain[$at - 1]];

        return $chain;
    }

    /**
     * The symbol each source of the chain reads the currency by: the owner's, or the source's own.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     */
    private function symbols(array $rates, array $currency): View
    {
        $code = (string) ($currency['code'] ?? '');
        $name = (string) ($currency['name'] ?? $code);
        $own = (array) (Rates::settings($currency)['symbols'] ?? []);
        $sources = Rates::sources($rates);
        $view = View::make('🔤 نمادهای ' . $name, ...Rates::under($name));
        $buttons = [];
        foreach (Rates::manual($currency) ? [] : Rates::chain($currency) as $key) {
            $default = ((array) (($sources[$key] ?? [])['symbols'] ?? []))[$code] ?? null;
            $mine = $own[$key] ?? null;
            $view->line('• ' . Fmt::e(Rates::label($rates, $key)) . ': ' . match (true) {
                is_string($mine) => Fmt::code($mine) . ' (نماد شما' . (is_string($default) ? '؛ نماد خود منبع ' . Fmt::code($default) : '') . ')',
                is_string($default) => Fmt::code($default) . ' (نماد خود منبع)',
                default => '⚠️ ندارد؛ تا نمادش را ننویسید، نرخ این ارز از این منبع خوانده نمی‌شود',
            });
            $buttons[] = Button::to(Words::edit('نماد ' . Rates::label($rates, $key)), self::ID, 'sy', $code, $key);
        }
        if ($buttons === []) {
            $view->line(Rates::manual($currency) ? 'نرخ دستی نماد ندارد.' : 'هنوز منبعی برای این ارز انتخاب نشده است.');
        }

        return $view->tiles(...$buttons)
            ->help('نماد، نامی است که منبع این ارز را با آن می‌شناسد (مثل ' . Fmt::ltr('USDTTMN') . ' در والکس). نماد بیشتر ارزها از قبل آماده است؛ فقط وقتی عوضش کنید که منبع نام دیگری به کار می‌برد.')
            ->back(self::ID, Nav::SHOW, $code);
    }

    /**
     * The question of source `$key`'s symbol for the currency.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     */
    private function askSymbol(Admin $admin, array $rates, array $currency, string $key): View
    {
        $code = (string) ($currency['code'] ?? '');
        if (!in_array($key, Rates::chain($currency), true) || $key === Rates::MANUAL) {
            return $this->symbols($rates, $currency);
        }
        $mine = ((array) (Rates::settings($currency)['symbols'] ?? []))[$key] ?? null;
        $default = ((array) ((Rates::sources($rates)[$key] ?? [])['symbols'] ?? []))[$code] ?? null;
        $prompt = (new Prompt(
            'نماد ' . Rates::label($rates, $key) . ' برای ' . (string) ($currency['name'] ?? $code),
            self::ID,
            'sy',
            [$code, $key],
            Fmt::e('نامی که این منبع ' . (string) ($currency['name'] ?? $code) . ' را با آن می‌شناسد.' . (is_string($default) ? ' «' . Words::CLEAR . '» نماد خود منبع را برمی‌گرداند.' : '')),
            Button::to(Words::CANCEL, self::ID, 'sym', $code),
        ))->current(is_string($mine) ? $mine : (is_string($default) ? $default : null))
            ->example(is_string($default) ? $default : 'USDTTMN')
            ->limits("حرف و رقم لاتین و \u{2068}. _ / -\u{2069}، حداکثر ۶۴ کاراکتر");
        if (is_string($mine)) {
            $prompt->clearable(self::ID, 'syx', $code, $key);
        }

        return $admin->ask($prompt);
    }

    /**
     * The sides the chain's sources give, each said in full; the one in force marked.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $currency
     */
    private function sides(array $rates, array $currency): View
    {
        $code = (string) ($currency['code'] ?? '');
        $name = (string) ($currency['name'] ?? $code);
        $now = (string) (Rates::settings($currency)['side'] ?? 'last');
        $view = View::make('💲 قیمت ' . $name, ...Rates::under($name))
            ->line('نرخ از کدام قیمت منبع خوانده شود؟ اگر منبعی آن را نداشته باشد، آخرین معامله‌اش خوانده می‌شود و اگر آن را هم نداشت، میانه قیمت‌هایش.');
        $buttons = [];
        foreach (Rates::sides($rates, $currency) as $side => $label) {
            $view->line('• <b>' . Fmt::e(Rates::side($rates, $side, short: true)) . '</b>: ' . Fmt::e($label));
            $buttons[] = Button::to(($side === $now ? Words::PICKED : '') . Rates::side($rates, $side, short: true), self::ID, 'sd', $code, $side);
        }

        return $view->grid(2, ...$buttons)->back(self::ID, Nav::SHOW, $code);
    }
}
