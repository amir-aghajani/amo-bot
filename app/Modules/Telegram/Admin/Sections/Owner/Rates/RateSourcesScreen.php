<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Rates;

use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Panel\Access;
use App\Modules\Telegram\Admin\Sections\Support\Words as SupportWords;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Currencies;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Persian;

/**
 * The sources of «نرخ ارز» (the panel's page's sources): each with how it fared in the readings — its last answer, its
 * failures in a row and why, until when it is left alone because it asked to wait —, the currencies that read it, its
 * form's values (tgju's address: typed, or emptied), and «تست»: the source asked now and what it answered — its prices
 * of each currency, or why it gave none — with nothing kept; a value typed to try (an address not saved yet) is tried the
 * same way and saved from its result only when asked to.
 *
 * Actions: `t` (source: tried with its saved values), `tv` (source, field n: asks a value to try) → its result, `sv`
 * (source, field n: the value tried saved), `f` (source, field n: asks), `fx` (source, field n: emptied — one the source
 * does not need).
 */
final class RateSourcesScreen extends BaseScreen
{
    public const ID = 'fxs';

    public const TITLE = '🔌 منبع‌ها';

    /** The screen's state of the value last tried: [source, field, value]. */
    private const TRIED = 'tried';

    /** The most of a test's prices the result says. */
    private const QUOTES_MOST = 20;

    public function allows(AdminSeat $seat): bool
    {
        return Access::main($seat);
    }

    public function show(Admin $admin, array $args): View
    {
        $rates = Rates::read($admin);
        $view = View::make(self::TITLE, ...Rates::under());
        $buttons = [];
        foreach (Rates::sources($rates) as $key => $source) {
            if ($key === Rates::MANUAL) {
                continue;
            }
            $label = Rates::label($rates, $key);
            $view->section('🔌 ' . $label)->lines(...self::fared($source));
            $using = self::using($rates, $key);
            $view->line('ارزها: ' . ($using === [] ? 'هیچ‌کدام' : Fmt::e(implode('، ', $using))));
            foreach (self::fields($source) as $n => $field) {
                $value = Json::text(Json::part($source, 'values'), (string) ($field['name'] ?? ''));
                $view->line(Fmt::e((string) ($field['label'] ?? '')) . ': ' . Fmt::ltr($value));
                $buttons[] = Button::to(Words::edit((string) ($field['label'] ?? '')), self::ID, 'f', $key, $n);
            }
            $buttons[] = Button::to('🧪 تست ' . $label, self::ID, 't', $key);
        }

        return $view->tiles(...$buttons)
            ->help('«تست» همین حالا قیمت‌ها را از منبع می‌گیرد و نشان می‌دهد؛ چیزی ذخیره یا عوض نمی‌شود. اگر منبعی سه بار پشت سر هم جواب ندهد، در گروه گزارش‌ها («خطاها») خبرتان می‌کنیم. نرخ فقط از منبعی خوانده می‌شود که ارز روشنی به آن نیاز دارد.')
            ->back(RatesScreen::ID)
            ->refresh(self::ID);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        $key = (string) ($args[0] ?? '');
        $rates = Rates::read($admin);
        $source = Rates::sources($rates)[$key] ?? null;
        if ($source === null || $key === Rates::MANUAL) {
            return $this->show($admin, []);
        }
        $n = self::id($args, 1);
        $field = self::fields($source)[$n] ?? null;
        $label = Rates::label($rates, $key);

        switch ($action) {
            case 't':
                return $this->tried($admin, $rates, $key, null);
            case 'tv':
            case 'f':
                if ($field === null) {
                    break;
                }
                $value = Json::text(Json::part($source, 'values'), (string) ($field['name'] ?? ''));
                $prompt = (new Prompt(
                    ($action === 'tv' ? 'امتحان ' : '') . (string) ($field['label'] ?? '') . ' (' . $label . ')',
                    self::ID,
                    $action,
                    [$key, $n],
                    Fmt::e($action === 'tv' ? 'این مقدار فقط امتحان می‌شود؛ بعد از دیدن نتیجه می‌توانید ذخیره‌اش کنید.' : (string) ($field['hint'] ?? '')),
                    Button::to(Words::CANCEL, self::ID),
                ))->current($value)->example((string) ($field['placeholder'] ?? ''));
                // A field the source needs (tgju's address) is changed, never emptied.
                if ($action === 'f' && $value !== null && ($field['required'] ?? false) !== true) {
                    $prompt->clearable(self::ID, 'fx', $key, $n);
                }

                return $admin->ask($prompt);
            case 'fx':
                if ($field !== null && ($field['required'] ?? false) !== true) {
                    return $this->saved($admin, $key, (string) ($field['name'] ?? ''), '');
                }
                break;
            case 'sv':
                $tried = (array) ($admin->state(self::ID)[self::TRIED] ?? []);
                if ($field !== null && ($tried[0] ?? null) === $key && ($tried[1] ?? null) === ($field['name'] ?? null) && is_string($tried[2] ?? null)) {
                    // Dropped once saved: a save refused can be tapped again.
                    $view = $this->saved($admin, $key, (string) $field['name'], $tried[2]);
                    $admin->remember(self::ID, [self::TRIED => null]);

                    return $view;
                }
                break;
        }

        return $this->show($admin, []);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        $key = (string) ($args[0] ?? '');
        $rates = Rates::read($admin);
        $field = self::fields(Rates::sources($rates)[$key] ?? [])[self::id($args, 1)] ?? null;
        if ($field === null || !in_array($action, ['f', 'tv'], true)) {
            return $this->show($admin, []);
        }
        $name = (string) ($field['name'] ?? '');
        if ($action === 'f') {
            return $this->saved($admin, $key, $name, trim($answer->latin()));
        }
        $admin->remember(self::ID, [self::TRIED => [$key, $name, trim($answer->latin())]]);

        return $this->tried($admin, $rates, $key, [$name => trim($answer->latin())], self::id($args, 1));
    }

    /**
     * Source `$key` asked now (POST /rates/test) — with its saved values, or `$values` to try —, and what it answered: its
     * prices of each currency, or why it gave none; a value tried may be saved from here. A tap is answered first: a
     * source may take a while (a typed answer has no popup: «…» would be said over the result).
     *
     * @param array<string, mixed> $rates
     * @param array<string, string>|null $values
     * @throws ApiRefusal
     */
    private function tried(Admin $admin, array $rates, string $key, ?array $values, int $field = 0): View
    {
        $label = Rates::label($rates, $key);
        if ($values === null) {
            $admin->notice('⏳ قیمت‌ها از ' . $label . ' خوانده می‌شوند…');
        }
        try {
            $test = Json::part($admin->api->post('/rates/test', ['source' => $key] + ($values === null ? [] : ['values' => $values])), 'test');
        } catch (ApiRefusal $refusal) {
            if (!in_array($refusal->status, [409, 422], true)) {
                throw $refusal;
            }
            $admin->alert($refusal->lines());

            return $this->show($admin, []);
        }
        $view = View::make('🧪 تست ' . $label, ...Rates::under(Fmt::bare(self::TITLE)));
        if ($values !== null) {
            $view->line('امتحان با ' . Fmt::ltr(implode(' ', $values)) . ' (ذخیره نشده)');
        }
        $error = Json::text($test, 'error');
        $quotes = Json::rows($test, 'quotes');
        if ($error !== null) {
            $view->line('⚠️ ' . Fmt::e($error));
        } elseif ($quotes === []) {
            $view->line('منبع جواب داد ولی برای هیچ ارزی قیمتی نداد.');
        } else {
            $view->line('✅ ' . Persian::number(count($quotes)) . ' قیمت داد:');
            foreach (array_slice($quotes, 0, self::QUOTES_MOST) as $quote) {
                $view->line(self::quote($rates, $quote));
            }
            if (count($quotes) > self::QUOTES_MOST) {
                $view->line('و ' . Persian::number(count($quotes) - self::QUOTES_MOST) . ' قیمت دیگر.');
            }
        }
        if ($values !== null) {
            $view->row($error === null ? Button::to('💾 ذخیره همین', self::ID, 'sv', $key, $field)->success() : null, Button::to('🧪 امتحان مقدار دیگر', self::ID, 'tv', $key, $field));
        } else {
            $source = Rates::sources($rates)[$key] ?? [];
            $view->row(Button::to('🔄 تست دوباره', self::ID, 't', $key), self::fields($source) === [] ? null : Button::to('🧪 امتحان مقدار دیگر', self::ID, 'tv', $key, 0));
        }

        return $view->back(self::ID);
    }

    /**
     * A field of source `$key`'s form saved (`''` empties it), the sources shown as they then stand.
     *
     * @throws ApiRefusal
     */
    private function saved(Admin $admin, string $key, string $name, string $value): View
    {
        Rates::save($admin, ['sources' => [$key => [$name => $value]]]);
        $admin->notice($value === '' ? '🗑 خالی شد' : '✅ ذخیره شد');

        return $this->show($admin, []);
    }

    /**
     * How a source fared in the readings, a line each: its last answer, or its failures in a row and why; until when it
     * is left alone, when it asked to wait; never asked yet.
     *
     * @param array<string, mixed> $source
     * @return list<string>
     */
    private static function fared(array $source): array
    {
        $health = Json::part($source, 'health');
        if ($health === []) {
            return ['⚪️ هنوز نرخی از آن خوانده نشده است'];
        }
        $failures = (int) ($health['failures'] ?? 0);
        $lines = [$failures > 0
            ? '🔴 ' . Persian::number($failures) . ' بار پشت سر هم جواب نداد' . (Json::text($health, 'failed_at') === null ? '' : ' (آخرین بار ' . SupportWords::ago(Json::text($health, 'failed_at')) . ')') . (Json::text($health, 'error') === null ? '' : ': ' . Fmt::e((string) Json::text($health, 'error')))
            : '🟢 آخرین پاسخ: ' . (Json::text($health, 'ok_at') === null ? Fmt::NONE : SupportWords::ago(Json::text($health, 'ok_at')))];
        $wait = Fmt::moment(Json::text($health, 'wait_until'));
        if ($wait !== null && $wait->isFuture()) {
            $lines[] = '⏳ تا ' . Fmt::date(Json::text($health, 'wait_until'), true) . ' نرخی از آن خوانده نمی‌شود؛ خود منبع خواسته است صبر کنیم.';
        }

        return $lines;
    }

    /**
     * The currencies switched on whose chain asks source `$key`, by name.
     *
     * @param array<string, mixed> $rates
     * @return list<string>
     */
    private static function using(array $rates, string $key): array
    {
        $names = [];
        foreach (Json::rows($rates, 'currencies') as $currency) {
            if ((Rates::settings($currency)['enabled'] ?? false) === true && in_array($key, Rates::chain($currency), true)) {
                $names[] = (string) ($currency['name'] ?? '');
            }
        }

        return $names;
    }

    /**
     * A source's form's fields (tgju's address), as its driver describes them.
     *
     * @param array<string, mixed> $source
     * @return list<array<string, mixed>>
     */
    private static function fields(array $source): array
    {
        return Json::rows(Json::part($source, 'driver'), 'fields');
    }

    /**
     * A price a test gave, as its line says it: the currency, the symbol it was read by (crossed with Tether, said so),
     * and its prices by side.
     *
     * @param array<string, mixed> $rates
     * @param array<string, mixed> $quote
     */
    private static function quote(array $rates, array $quote): string
    {
        $code = (string) ($quote['currency'] ?? '');
        $currency = Rates::currency($rates, $code);
        $prices = [];
        foreach (Json::part($quote, 'prices') as $side => $price) {
            $prices[] = Fmt::e(Rates::side($rates, (string) $side, short: true)) . ' ' . Currencies::rate(is_scalar($price) ? (string) $price : null);
        }

        return '• <b>' . Fmt::e((string) ($currency['name'] ?? $code)) . '</b> (' . Fmt::ltr((string) ($quote['symbol'] ?? '')) . ')'
            . (Json::text($quote, 'via') !== null ? ' · ضرب در تتر' : '') . ': ' . implode(' · ', $prices);
    }
}
