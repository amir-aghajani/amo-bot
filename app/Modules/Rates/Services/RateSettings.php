<?php

declare(strict_types=1);

namespace App\Modules\Rates\Services;

use App\Core\Drivers\Registry;
use App\Core\Exceptions\SettingsChangedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\OpenedSettings;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Contracts\RateSource;
use App\Modules\Rates\Drivers\ManualSource;
use App\Modules\Rates\Drivers\NobitexSource;
use App\Modules\Rates\Drivers\SarfeSource;
use App\Modules\Rates\Drivers\TgjuSource;
use App\Modules\Rates\Drivers\WallexSource;
use App\Modules\Rates\DTO\CurrencyConfig;
use App\Modules\Rates\DTO\RateConfig;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateSide;
use App\Modules\Rates\Support\Converter;
use App\Modules\Rates\Support\Decimal;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Settings\Services\Settings;
use App\Support\Input;
use App\Support\Validation;

/**
 * «نرخ ارز»'s settings (RateConfig), the owner's, kept as one value with the main shop: one set of rates for the whole
 * installation. Read leniently — a value no field would take reads as its default, a source no longer registered is
 * dropped — and saved strictly, a part at a time (a PATCH): every refusal at once, each under its field
 * (`currencies.USDT.sources`, `sources.tgju.base_url`), nothing kept until all of it passes.
 */
final class RateSettings
{
    /** Where it is kept, with the main shop. */
    public const KEY = 'rates.settings';

    /** The steps Toman prices may be rounded up to (as the bulk price change's). */
    public const ROUNDINGS = [1, 100, 1000, 10000];

    /** The defaults: what a shop that set nothing runs with. */
    public const ROUNDING = 1000;
    public const THRESHOLD = '1';
    public const MAX_AGE_HOURS = 6;
    public const SPIKE = '20';
    public const AGREEMENT = '3';

    /** The bounds the owner's numbers are held to, as its refusals word them. */
    private const THRESHOLD_BOUNDS = ['0', '50'];
    private const SPIKE_BOUNDS = ['1', '100'];
    private const AGREEMENT_BOUNDS = ['0.1', '20'];
    private const MARKUP_BOUNDS = ['-50', '100'];
    private const MAX_AGE_MOST = 72;

    /** A symbol a source names a market or an item by. */
    private const SYMBOL = '~^[A-Za-z0-9._/-]{1,64}$~D';

    /** The order a currency's sources are asked in by default: the two exchanges, then Sarfe — those that price it. */
    private const CHAIN = [NobitexSource::KEY, WallexSource::KEY, SarfeSource::KEY];

    /** @param Registry<RateSource> $sources */
    public function __construct(
        private readonly Settings $settings,
        private readonly Registry $sources,
        private readonly Scheduler $scheduler,
    ) {}

    public function read(): RateConfig
    {
        $kept = $this->settings->get(self::KEY, null, Bot::MAIN);

        return $this->config(is_array($kept) ? $kept : []);
    }

    /**
     * Check what the owner sent — any part of the settings: a currency's fields, the global numbers, a source's form —
     * against the settings as they stand, and keep the whole; the settings as kept.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException|SettingsChangedException
     */
    public function save(array $input): RateConfig
    {
        $before = $this->read();
        $sources = [];
        foreach ($this->sources->all() as $source) {
            $sources[$source->key()] = $this->values($source, $before);
        }
        OpenedSettings::ask($input, ['sources' => $sources] + $before->toArray(), fn(array $sent): array => $this->readings($sent, $before));
        $config = $this->check($input, $before);
        $this->settings->set(self::KEY, $config->toArray(), Bot::MAIN);

        return $config;
    }

    /**
     * The currencies `$source` reads, by code — every one of the catalog, or those of `$only` —: the owner's symbol where
     * they named one, else the source's own.
     *
     * @param list<Currency>|null $only
     * @return array<string, string>
     */
    public function symbols(RateSource $source, RateConfig $config, ?array $only = null): array
    {
        $symbols = [];
        foreach ($only ?? Currency::foreign() as $currency) {
            $symbol = $config->currency($currency)->symbols[$source->key()] ?? $source->symbols()[$currency->value] ?? null;
            if ($symbol !== null) {
                $symbols[$currency->value] = $symbol;
            }
        }

        return $symbols;
    }

    /**
     * `$source`'s form values by field name, as it works with them (Form::values()).
     *
     * @return array<string, mixed>
     */
    public function values(RateSource $source, RateConfig $config): array
    {
        $kept = $config->sources[$source->key()] ?? [];

        return $source->describe()->form->values(static fn(Field $field): mixed => $kept[$field->key] ?? null);
    }

    /**
     * Every source, in the order the owner's screen offers them.
     *
     * @return list<RateSource>
     */
    public function sources(): array
    {
        return $this->sources->all();
    }

    /** The source's name as the owner reads it. */
    public function label(string $key): string
    {
        return $this->sources->find($key)?->describe()->label ?? $key;
    }

    /** @param array<array-key, mixed> $kept */
    private function config(array $kept): RateConfig
    {
        $currencies = [];
        foreach (Currency::foreign() as $currency) {
            $mine = $kept['currencies'][$currency->value] ?? null;
            $currencies[$currency->value] = $this->currencyOf(is_array($mine) ? $mine : [], $currency);
        }
        $sources = [];
        foreach ($this->sources->all() as $source) {
            $values = $kept['sources'][$source->key()] ?? null;
            if (is_array($values) && $values !== []) {
                $sources[$source->key()] = $values;
            }
        }

        return new RateConfig(
            $currencies,
            self::orDefault(self::rounding($kept['rounding_step'] ?? null), self::ROUNDING),
            self::orDefault(self::percent($kept['threshold'] ?? null, self::THRESHOLD_BOUNDS), self::THRESHOLD),
            self::orDefault(self::hours($kept['max_age_hours'] ?? null), self::MAX_AGE_HOURS),
            self::orDefault(self::percent($kept['spike'] ?? null, self::SPIKE_BOUNDS), self::SPIKE),
            self::orDefault(self::percent($kept['agreement'] ?? null, self::AGREEMENT_BOUNDS), self::AGREEMENT),
            $sources,
        );
    }

    /**
     * A currency's settings as kept, each part that does not read as one its default.
     *
     * @param array<array-key, mixed> $kept
     */
    private function currencyOf(array $kept, Currency $currency): CurrencyConfig
    {
        $sources = is_array($kept['sources'] ?? null) ? array_values(array_unique(array_filter($kept['sources'], fn(mixed $key): bool => is_string($key) && $this->sources->has($key)))) : null;
        $symbols = [];
        foreach (is_array($kept['symbols'] ?? null) ? $kept['symbols'] : [] as $source => $symbol) {
            if (is_string($source) && $this->sources->has($source) && is_string($symbol) && preg_match(self::SYMBOL, $symbol) === 1) {
                $symbols[$source] = $symbol;
            }
        }

        return new CurrencyConfig(
            ($kept['enabled'] ?? false) === true,
            $sources ?? $this->chain($currency),
            $symbols,
            RateSide::tryFrom(is_string($kept['side'] ?? null) ? $kept['side'] : '') ?? RateSide::Last,
            self::orDefault(self::percent($kept['markup'] ?? null, self::MARKUP_BOUNDS), '0'),
            self::orDefault(self::manualRate($kept['manual_rate'] ?? null), null),
        );
    }

    /**
     * The sources a currency is read from by default: those of CHAIN that price it.
     *
     * @return list<string>
     */
    private function chain(Currency $currency): array
    {
        return array_values(array_filter(self::CHAIN, fn(string $key): bool => isset($this->sources->find($key)?->symbols()[$currency->value])));
    }

    /**
     * The part of the settings a form sends, read over the ones kept, each field under the name it is refused by
     * (`currencies.USD.markup`), for OpenedSettings; what check() would refuse is left out (a currency's own field stays
     * as it is kept).
     *
     * @param array<string, mixed> $sent
     * @return array<string, mixed>
     */
    private function readings(array $sent, RateConfig $before): array
    {
        $refused = [];
        $readings = array_filter([
            'rounding_step' => self::rounding($sent['rounding_step'] ?? null),
            'threshold' => self::percent($sent['threshold'] ?? null, self::THRESHOLD_BOUNDS),
            'max_age_hours' => self::hours($sent['max_age_hours'] ?? null),
            'spike' => self::percent($sent['spike'] ?? null, self::SPIKE_BOUNDS),
            'agreement' => self::percent($sent['agreement'] ?? null, self::AGREEMENT_BOUNDS),
        ], static fn(string|int|false|null $read): bool => $read !== false && $read !== null);
        foreach (self::map($sent['currencies'] ?? []) as $code => $changes) {
            $currency = Currency::tryFrom((string) $code);
            if ($currency === null || $currency->isBase() || !is_array($changes)) {
                continue;
            }
            $read = $this->changed($currency, $before->currency($currency), $changes, $refused)->toArray();
            foreach (array_intersect_key($read, $changes) as $name => $value) {
                $readings["currencies.{$code}.{$name}"] = $value;
            }
        }
        foreach (self::map($sent['sources'] ?? []) as $key => $values) {
            $source = $this->sources->find((string) $key);
            if ($source === null || !is_array($values)) {
                continue;
            }
            $kept = $before->sources[$source->key()] ?? [];
            foreach ($source->describe()->form->readings($values, static fn(Field $field): mixed => $kept[$field->key] ?? null) as $name => $value) {
                $readings["sources.{$key}.{$name}"] = $value;
            }
        }

        return $readings;
    }

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    private function check(array $input, RateConfig $before): RateConfig
    {
        $errors = [];
        foreach (['sources' => 'منبع‌ها را به ازای کلید هر منبع بفرستید.', 'currencies' => 'ارزها را به ازای کد هر ارز بفرستید.'] as $map => $refusal) {
            if (array_key_exists($map, $input) && !self::isMap($input[$map])) {
                $errors[$map] = [$refusal];
            }
        }
        $sources = $before->sources;
        foreach (self::map($input['sources'] ?? []) as $key => $values) {
            $source = $this->sources->find((string) $key);
            if ($source === null || !is_array($values)) {
                $errors["sources.{$key}"] = ["منبع {$key} در فهرست منبع‌ها نیست."];

                continue;
            }
            $kept = $sources[$source->key()] ?? [];
            try {
                $sources[$source->key()] = $source->describe()->form->check($values, static fn(Field $field): mixed => $kept[$field->key] ?? null) + $kept;
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $messages) {
                    $errors["sources.{$key}.{$field}"] = $messages;
                }
            }
        }

        $currencies = $before->currencies;
        foreach (self::map($input['currencies'] ?? []) as $code => $changes) {
            $currency = Currency::tryFrom((string) $code);
            if ($currency === null || $currency->isBase() || !is_array($changes)) {
                $errors["currencies.{$code}"] = ["ارز {$code} در فهرست ارزها نیست."];

                continue;
            }
            $currencies[$currency->value] = $this->changed($currency, $currencies[$currency->value], $changes, $errors);
        }
        foreach (Currency::foreign() as $currency) {
            $this->whole($currency, $currencies[$currency->value], $sources, $errors);
        }

        $rounding = array_key_exists('rounding_step', $input) ? self::rounding($input['rounding_step']) : $before->roundingStep;
        if (!is_int($rounding)) {
            $errors['rounding_step'] = [$rounding === false ? self::commaRefusal('گرد کردن قیمت تومانی') : '«گرد کردن قیمت تومانی» را از فهرست انتخاب کنید.'];
            $rounding = null;
        }
        $maxAge = array_key_exists('max_age_hours', $input) ? self::hours($input['max_age_hours']) : $before->maxAgeHours;
        if ($maxAge === false) {
            $errors['max_age_hours'] = [self::commaRefusal('حداکثر عمر نرخ')];
            $maxAge = null;
        }
        $every = intdiv($this->scheduler->interval(UpdateRatesTask::class), 60);
        if ($maxAge === null && !isset($errors['max_age_hours'])) {
            $errors['max_age_hours'] = ['حداکثر عمر نرخ باید عددی بین 1 تا ' . self::MAX_AGE_MOST . ' ساعت باشد.'];
        } elseif ($maxAge !== null && array_key_exists('max_age_hours', $input) && $maxAge * 60 < 2 * $every) {
            // A rate must be read again at least twice within its age, or it grows too old between two runs.
            $errors['max_age_hours'] = ["حداکثر عمر نرخ باید دست‌کم دو برابر فاصله اجرای «به‌روزرسانی نرخ ارز» باشد که الان هر {$every} دقیقه اجرا می‌شود."];
        }
        $threshold = self::percentField($input, 'threshold', $before->threshold, self::THRESHOLD_BOUNDS, 'آستانه تغییر قیمت', $errors);
        $spike = self::percentField($input, 'spike', $before->spike, self::SPIKE_BOUNDS, 'حد جهش نرخ', $errors);
        $agreement = self::percentField($input, 'agreement', $before->agreement, self::AGREEMENT_BOUNDS, 'توافق منبع‌ها برای اولین نرخ', $errors);
        if ($threshold !== null && $spike !== null && bccomp($threshold, $spike, 2) >= 0) {
            $errors['threshold'] = ['آستانه تغییر قیمت باید کمتر از حد جهش نرخ باشد؛ وگرنه هر نرخ تازه‌ای که قیمت‌ها را جابه‌جا کند، نگه داشته می‌شود.'];
        }
        ValidationException::ifAny($errors);
        if ($rounding === null || $maxAge === null || $threshold === null || $spike === null || $agreement === null) {
            throw new \LogicException('The rates\' settings passed their checks without a number.');
        }

        return new RateConfig($currencies, $rounding, $threshold, $maxAge, $spike, $agreement, $sources);
    }

    /**
     * A currency's settings with the owner's changes — only the fields they sent —, each refusal kept in `$errors`.
     *
     * @param array<array-key, mixed> $changes
     * @param array<string, list<string>> $errors
     */
    private function changed(Currency $currency, CurrencyConfig $now, array $changes, array &$errors): CurrencyConfig
    {
        $at = "currencies.{$currency->value}";
        $enabled = $now->enabled;
        if (array_key_exists('enabled', $changes)) {
            if (Input::isBoolean($changes['enabled'])) {
                $enabled = Input::truthy($changes['enabled']);
            } else {
                $errors["{$at}.enabled"] = [Validation::NOT_A_SWITCH];
            }
        }

        $sources = $now->sources;
        if (array_key_exists('sources', $changes)) {
            $sent = is_array($changes['sources']) && array_is_list($changes['sources']) ? $changes['sources'] : null;
            $problem = $sent === null || array_filter($sent, 'is_string') !== $sent ? 'منبع‌ها را از فهرست انتخاب کنید.' : $this->chainProblem($sent);
            if ($problem === null && $sent !== null) {
                $sources = $sent;
            } else {
                $errors["{$at}.sources"] = [(string) $problem];
            }
        }

        $symbols = $now->symbols;
        if (array_key_exists('symbols', $changes) && !self::isMap($changes['symbols'])) {
            $errors["{$at}.symbols"] = ['نمادها را به ازای هر منبع بفرستید.'];
        }
        foreach (self::map($changes['symbols'] ?? []) as $key => $symbol) {
            $key = (string) $key;
            $problem = match (true) {
                !$this->sources->has($key) => "منبع {$key} در فهرست منبع‌ها نیست.",
                $key === ManualSource::KEY => 'نرخ دستی نماد ندارد.',
                $symbol === null => null,
                !is_string($symbol) || trim($symbol) === '' => 'نماد را خالی نگذارید؛ برای نماد خود منبع، آن را بردارید.',
                preg_match(self::SYMBOL, trim($symbol)) !== 1 => 'نماد فقط حرف و رقم لاتین و . _ / - است، حداکثر 64 کاراکتر.',
                default => null,
            };
            if ($problem !== null) {
                $errors["{$at}.symbols.{$key}"] = [$problem];
            } elseif (is_string($symbol)) {
                $symbols[$key] = trim($symbol);
            } else {
                unset($symbols[$key]);
            }
        }

        $side = $now->side;
        if (array_key_exists('side', $changes)) {
            $read = RateSide::tryFrom(is_string($changes['side']) ? $changes['side'] : '');
            if ($read !== null) {
                $side = $read;
            } else {
                $errors["{$at}.side"] = ['قیمتی که نرخ از آن خوانده می‌شود را از فهرست انتخاب کنید.'];
            }
        }

        $markup = $now->markup;
        if (array_key_exists('markup', $changes)) {
            $read = self::percent($changes['markup'] ?? '0', self::MARKUP_BOUNDS);
            if (is_string($read)) {
                $markup = $read;
            } else {
                $errors["{$at}.markup"] = [$read === false ? self::commaRefusal('افزایش یا کاهش نرخ') : "افزایش یا کاهش نرخ باید عددی بین \u{2066}-50\u{2069} تا 100 باشد، حداکثر با دو رقم اعشار؛ عدد منفی از نرخ کم می‌کند."];
            }
        }

        $manual = $now->manualRate;
        if (array_key_exists('manual_rate', $changes)) {
            $sent = $changes['manual_rate'];
            $blank = $sent === null || (is_string($sent) && trim($sent) === '');
            $read = $blank ? null : self::manualRate($sent);
            if ($blank || is_string($read)) {
                $manual = $read;
            } else {
                $errors["{$at}.manual_rate"] = [$read === false ? self::commaRefusal('نرخ دستی') : 'نرخ دستی را به تومان برای یک واحد بنویسید: عددی بیشتر از صفر، حداکثر با هشت رقم اعشار.'];
            }
        }

        return new CurrencyConfig($enabled, $sources, $symbols, $side, $markup, $manual);
    }

    /**
     * Why a chain of sources is refused — a source not registered, one twice, the manual rate with another —; null when
     * it is not.
     *
     * @param list<string> $chain
     */
    private function chainProblem(array $chain): ?string
    {
        foreach ($chain as $key) {
            if (!$this->sources->has($key)) {
                return "منبع {$key} در فهرست منبع‌ها نیست.";
            }
        }

        return match (true) {
            count(array_unique($chain)) !== count($chain) => 'هر منبع یک بار در فهرست می‌آید.',
            in_array(ManualSource::KEY, $chain, true) && count($chain) > 1 => 'نرخ دستی همراه منبع دیگری انتخاب نمی‌شود.',
            default => null,
        };
    }

    /**
     * What a currency switched on needs as a whole: a source, a symbol for each source read, the manual rate when its
     * source is the manual one, tgju's address when tgju is among them.
     *
     * @param array<string, array<string, mixed>> $sources
     * @param array<string, list<string>> $errors
     */
    private function whole(Currency $currency, CurrencyConfig $config, array $sources, array &$errors): void
    {
        $at = "currencies.{$currency->value}";
        if (!$config->enabled || isset($errors["{$at}.sources"])) {
            return;
        }
        if ($config->sources === []) {
            $errors["{$at}.sources"] = ['دست‌کم یک منبع برای این ارز انتخاب کنید.'];

            return;
        }
        if ($config->isManual()) {
            if ($config->manualRate === null && !isset($errors["{$at}.manual_rate"])) {
                $errors["{$at}.manual_rate"] = ['نرخ دستی را وارد کنید.'];
            }

            return;
        }
        foreach ($config->sources as $key) {
            if (!isset($config->symbols[$key]) && !isset($this->sources->get($key)->symbols()[$currency->value])) {
                $errors["{$at}.sources"] = ["منبع {$this->label($key)} برای {$currency->title()} نمادی ندارد؛ نماد را وارد کنید یا منبع دیگری انتخاب کنید."];

                return;
            }
            $url = $sources[TgjuSource::KEY]['base_url'] ?? null;
            if ($key === TgjuSource::KEY && (!is_string($url) || $url === '')) {
                $errors["{$at}.sources"] = ['اول آدرس سرور tgju را در بخش منبع‌ها وارد کنید.'];

                return;
            }
        }
    }

    /**
     * A percent the owner sent under `$name`, or the one kept when they sent none; null (refused into `$errors`) when it
     * is no number from `$bounds[0]` to `$bounds[1]` with at most two decimals.
     *
     * @param array<string, mixed> $input
     * @param array{string, string} $bounds
     * @param array<string, list<string>> $errors
     */
    private static function percentField(array $input, string $name, string $kept, array $bounds, string $label, array &$errors): ?string
    {
        if (!array_key_exists($name, $input)) {
            return $kept;
        }
        $read = self::percent($input[$name], $bounds);
        if (!is_string($read)) {
            $errors[$name] = [$read === false ? self::commaRefusal($label) : "{$label} باید عددی بین {$bounds[0]} تا {$bounds[1]} درصد باشد، حداکثر با دو رقم اعشار."];

            return null;
        }

        return $read;
    }

    /**
     * A number the owner typed — Persian digits, "." or «٫» for the point, a comma or «٬» (or a space) only between
     * groups of three digits («13,865.1», «1,234,567»), a minus sign where `$signed` — as plain digits ("13865.1", "-2");
     * false for one with a comma that is no such separator («13865,1», «1,5»: a decimal comma is refused in its own
     * words, never read as anything), null for anything else.
     *
     * @return numeric-string|false|null
     */
    private static function typed(mixed $value, bool $signed = false): string|false|null
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        $text = Input::numberOf($value);
        if (preg_match('/^(-?)([0-9]{1,3}(?:[, ][0-9]{3})+|[0-9]+)(?:\.([0-9]+))?$/D', $text, $match) !== 1 || ($match[1] === '-' && !$signed)) {
            return str_contains($text, ',') || str_contains($text, '،') ? false : null;
        }
        $number = $match[1] . str_replace([',', ' '], '', $match[2]) . (($match[3] ?? '') === '' ? '' : '.' . $match[3]);

        return is_numeric($number) ? $number : null;
    }

    /**
     * A percent from `$bounds[0]` to `$bounds[1]` with at most two decimals, a minus sign for one below zero, read as
     * typed() reads it, in the kept form ("1.5", "-2", "0"); false for a comma that is no thousands separator, null for
     * anything else.
     *
     * @param array{string, string} $bounds
     */
    private static function percent(mixed $value, array $bounds): string|false|null
    {
        $typed = self::typed($value, signed: true);
        if (!is_string($typed) || Decimal::places($typed) > 2) {
            return $typed === false ? false : null;
        }
        $negative = str_starts_with($typed, '-');
        $magnitude = Decimal::canonical(ltrim($typed, '-'));
        $percent = $negative && $magnitude !== '0' ? '-' . $magnitude : $magnitude;

        return bccomp($percent, $bounds[0], 2) >= 0 && bccomp($percent, $bounds[1], 2) <= 0 ? $percent : null;
    }

    /** Hours a rate may be old: a whole number from 1 to MAX_AGE_MOST, read as typed() reads it; false or null as it says. */
    private static function hours(mixed $value): int|false|null
    {
        $typed = self::typed($value);
        if (!is_string($typed) || Decimal::places($typed) > 0) {
            return $typed === false ? false : null;
        }
        $hours = (int) $typed;

        return strlen(ltrim($typed, '0')) <= 3 && $hours >= 1 && $hours <= self::MAX_AGE_MOST ? $hours : null;
    }

    /** A rounding step of ROUNDINGS («1,000» too), read as typed() reads it; false or null as it says. */
    private static function rounding(mixed $value): int|false|null
    {
        $typed = self::typed($value);
        if (!is_string($typed) || Decimal::places($typed) > 0) {
            return $typed === false ? false : null;
        }
        $step = strlen(ltrim($typed, '0')) <= 9 ? (int) $typed : 0;

        return in_array($step, self::ROUNDINGS, true) ? $step : null;
    }

    /**
     * A manual rate, Toman per unit, read as typed() reads it: above zero, within a rate's places and whole digits
     * (Converter::RATE_SCALE, RATE_DIGITS); false for a comma that is no thousands separator, null for anything else.
     */
    private static function manualRate(mixed $value): string|false|null
    {
        $typed = self::typed($value);
        if (!is_string($typed) || Decimal::places($typed) > Converter::RATE_SCALE) {
            return $typed === false ? false : null;
        }
        $rate = Decimal::canonical($typed);

        return $rate === '0' || strlen(explode('.', $rate)[0]) > Converter::RATE_DIGITS ? null : $rate;
    }

    /**
     * What a kept value reads as, `$default` when it reads as none.
     *
     * @template T
     * @param T $default
     * @return T|string|int
     */
    private static function orDefault(string|int|false|null $read, mixed $default): mixed
    {
        return is_string($read) || is_int($read) ? $read : $default;
    }

    /** A comma that is no thousands separator in `$label`, refused in words: what a comma and the point are for. */
    private static function commaRefusal(string $label): string
    {
        return "در {$label}، «,» فقط رقم‌ها را سه‌تا سه‌تا جدا می‌کند؛ برای جدا کردن اعشار از «.» یا «٫» استفاده کنید.";
    }

    /**
     * What the owner sent as a map (an object); none for anything else, refused by the caller where it matters.
     *
     * @return array<array-key, mixed>
     */
    private static function map(mixed $value): array
    {
        return self::isMap($value) && is_array($value) ? $value : [];
    }

    /** Whether a value is an object (an empty one too): JSON's `{}` and `[]` both arrive as an empty array. */
    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }
}
