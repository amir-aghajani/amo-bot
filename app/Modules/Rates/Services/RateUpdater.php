<?php

declare(strict_types=1);

namespace App\Modules\Rates\Services;

use App\Core\Drivers\Registry;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Support\FileLock;
use App\Core\Support\Sleeper;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Contracts\PricingRateListener;
use App\Modules\Rates\Contracts\RateSource;
use App\Modules\Rates\Drivers\ManualSource;
use App\Modules\Rates\DTO\CurrencyConfig;
use App\Modules\Rates\DTO\RateConfig;
use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Exceptions\RateRefusedException;
use App\Modules\Rates\Exceptions\RateSourceException;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Support\Decimal;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Reports\ShopReports;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * Reads the exchange rates from their sources and keeps them — the only one that asks a source: the task
 * (UpdateRatesTask), the owner's «دریافت دوباره» (refresh()) and «تست» (test(), which keeps nothing). One run at a time,
 * and the owner's saves and acceptances between runs (its lock). A run reads the settings anew, then asks each switched-on
 * currency's first source whatever the time — the most needed and the healthiest first —, and its fallbacks only while
 * OPEN_SECONDS last; each source once a run, for the currencies that read it, its failure its own — as is each
 * currency's step: one that fails is logged, and the run goes on. A currency's rate is its first source that priced it,
 * on its side:
 * - a first rate — never read, the manual rate given up, or the accepted one older than the owner's limit — stands once
 *   a second source of its chain agrees within the owner's agreement, or the owner accepts it (accept()); until then it
 *   waits, and nothing priced in it sells;
 * - after that, a rate further than the spike bound from the live rate, or from the rate the guard's window began at
 *   (a ramp of steps each within the bound), is held — the accepted one stands until the owner accepts the new one, or
 *   the rate comes back; one within both is the live rate, and the pricing rate follows it once it moved the owner's
 *   threshold or more;
 * - a manual rate is the owner's number as it is.
 * The report group is told once an episode, and of a source down or a rate held at most once in ALERT_COOLDOWN_HOURS: a
 * rate too old, one held or waiting, a source failing FAILURES_ALERT runs in a row — and that it is over. The listeners
 * (`rates.listeners`) are told every usable currency's pricing rate after every run and every change of the owner's.
 */
final class RateUpdater
{
    /** Runs in a row a source gives nothing before the report group is told. */
    public const FAILURES_ALERT = 3;

    /** Days a change is kept in `exchange_rate_history`: past the longest max age, which the spike guard's window reads. */
    public const HISTORY_DAYS = 4;

    /** Hours after the group was told of a source down, or of a rate held, before it is told of another: a flap is news once. */
    public const ALERT_COOLDOWN_HOURS = 6;

    /** Seconds the owner's save waits for a run at it before it is refused. */
    public const LOCK_WAIT_SECONDS = 60;

    /** Where how each source fared is kept, with the main shop. */
    private const HEALTH = 'rates.sources';

    /** The most of a run's reasons a row keeps. */
    private const ERROR_MOST = 500;

    /** Seconds after its start a run still opens a fallback source: each currency's first is always asked. */
    private const OPEN_SECONDS = 25;

    /** Microseconds between two tries of the lock while a save waits for it. */
    private const LOCK_POLL_MICROSECONDS = 250_000;

    /** Minutes a source's time may be ahead of the server's clock: past it, the time is no time. */
    private const AHEAD_MINUTES = 5;

    /** The history's events that set a live rate; and those after which the spike guard's window counts anew. */
    private const LIVE_EVENTS = ['live', 'accepted', 'manual'];
    private const FRESH_STARTS = ['accepted', 'manual'];

    /** @var array<string, list<RateQuote>|RateSourceException|null> This run's answers by source: null for one not asked */
    private array $answers = [];

    /**
     * @param Registry<RateSource> $sources
     * @param list<PricingRateListener> $listeners
     */
    public function __construct(
        private readonly Registry $sources,
        private readonly RateSettings $settings,
        private readonly ExchangeRates $rates,
        private readonly Settings $store,
        private readonly ShopReports $reports,
        private readonly ConnectionInterface $db,
        private readonly Sleeper $sleeper,
        private readonly LoggerInterface $logger,
        private readonly array $listeners,
        private readonly string $lock,
    ) {}

    /** The task's run; nothing while another run (the owner's «دریافت دوباره») or a save is at it. */
    public function run(): void
    {
        $lock = FileLock::take($this->lock);
        if ($lock === null) {
            return;
        }

        try {
            $this->fetch();
        } finally {
            $lock->release();
        }
    }

    /**
     * «دریافت دوباره»: a run now.
     *
     * @throws RateRefusedException 409 while another run is at it
     */
    public function refresh(): void
    {
        $lock = FileLock::take($this->lock) ?? throw RateRefusedException::busy();

        try {
            $this->fetch();
        } finally {
            $lock->release();
        }
    }

    /**
     * The owner's save of any part of the settings (RateSettings::save()), under the runs' lock — waited for
     * LOCK_WAIT_SECONDS at most, so no run writes back what it read before —: from the settings as they are now, a manual
     * rate used at once, and the listeners told.
     *
     * @param array<string, mixed> $input
     * @throws RateRefusedException 409 while a run held the lock all that time
     * @throws ValidationException
     */
    public function configure(array $input): void
    {
        $lock = $this->lockWithin(self::LOCK_WAIT_SECONDS) ?? throw RateRefusedException::busy();

        try {
            $this->store->refresh();
            $config = $this->settings->save($input);
            foreach ($config->enabled() as $currency) {
                $mine = $config->currency($currency);
                if ($mine->isManual()) {
                    $this->guarded("the manual rate of {$currency->value}", fn() => $this->manual($this->row($currency), $mine));
                }
            }
            $this->rates->forget();
            $this->tell($config);
        } finally {
            $lock->release();
        }
    }

    /**
     * «تست»: one source asked now with its settings — or with `$values` for its form, not saved yet (tgju's address) —
     * for every currency it reads; its quotes, or its failure in the owner's words. Nothing is kept.
     *
     * @param array<string, mixed>|null $values
     * @return array{quotes: list<RateQuote>, error: string|null}
     * @throws RateRefusedException for a source that is none, or the manual rate
     * @throws ValidationException for `$values` its form refuses (under `values.<field>`)
     */
    public function test(string $key, ?array $values): array
    {
        $source = $this->sources->find($key);
        if ($source === null || $key === ManualSource::KEY) {
            throw RateRefusedException::noSuchSource($key === ManualSource::KEY);
        }
        $config = $this->settings->read();
        $form = $source->describe()->form;
        if ($values === null) {
            $read = $this->settings->values($source, $config);
        } else {
            try {
                $kept = $form->check($values, static fn(): mixed => null);
            } catch (ValidationException $e) {
                throw new ValidationException(array_combine(array_map(static fn(string $field): string => "values.{$field}", array_keys($e->errors())), $e->errors()));
            }
            $read = $form->values(static fn(Field $field): mixed => $kept[$field->key] ?? null);
        }

        try {
            return ['quotes' => $source->quotes($read, $this->settings->symbols($source, $config)), 'error' => null];
        } catch (RateSourceException $e) {
            return ['quotes' => [], 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->logger->error('The rate source {source} failed its test: {message}', ['source' => $key, 'message' => $e->getMessage(), 'exception' => $e]);

            return ['quotes' => [], 'error' => self::unforeseen($this->settings->label($key))];
        }
    }

    /**
     * «پذیرفتن»: the rate held, or the first rate waiting, accepted — the one the owner saw, `$rate`, or the one a run
     * read since if it is within the owner's agreement of it —: the live rate and the pricing rate both, dated when it was
     * read (or priced, if earlier). Under the runs' lock — a run in flight would write back the row as it read it before —
     * and a compare-and-swap on the rate; the listeners told.
     *
     * @throws RateRefusedException a currency switched off or none, nothing to accept, one older than the limit (422);
     *                              another rate there now, or a run at it (409)
     */
    public function accept(Currency $currency, string $rate): void
    {
        if ($currency->isBase()) {
            throw RateRefusedException::noSuchCurrency();
        }
        $lock = FileLock::take($this->lock) ?? throw RateRefusedException::busy();

        try {
            $this->store->refresh();
            $this->rates->forget();
            $config = $this->settings->read();
            if (!$config->currency($currency)->enabled) {
                throw RateRefusedException::off();
            }
            $this->acceptHeld($currency, $rate, $config);
            $this->rates->forget();
            $this->tell($config);
        } finally {
            $lock->release();
        }
    }

    /**
     * How each source fared in the runs, by source key: failures in a row, whether the report group was told of this
     * failing (and when it last was), its last failure, when it last failed and answered, and until when it is left alone
     * (a rate limit), as timestamps.
     *
     * @return array<string, array{failures: int, alerted: bool, alerted_at: int|null, error: string|null, failed_at: int|null, ok_at: int|null, wait_until: int|null}>
     */
    public function health(): array
    {
        $kept = $this->store->get(self::HEALTH, [], Bot::MAIN);
        $health = [];
        foreach (is_array($kept) ? $kept : [] as $key => $one) {
            if (!is_string($key) || !is_array($one)) {
                continue;
            }
            $health[$key] = [
                'failures' => is_int($one['failures'] ?? null) ? $one['failures'] : 0,
                'alerted' => ($one['alerted'] ?? false) === true,
                'alerted_at' => is_int($one['alerted_at'] ?? null) ? $one['alerted_at'] : null,
                'error' => is_string($one['error'] ?? null) ? $one['error'] : null,
                'failed_at' => is_int($one['failed_at'] ?? null) ? $one['failed_at'] : null,
                'ok_at' => is_int($one['ok_at'] ?? null) ? $one['ok_at'] : null,
                'wait_until' => is_int($one['wait_until'] ?? null) ? $one['wait_until'] : null,
            ];
        }

        return $health;
    }

    /**
     * A run, from the settings as they are now (another process may have saved since this one read them): nothing at
     * all — no source asked, no table read — while no currency is switched on.
     */
    private function fetch(): void
    {
        $this->store->refresh();
        $this->rates->forget();
        $config = $this->settings->read();
        $enabled = $config->enabled();
        if ($enabled === []) {
            return;
        }

        $this->answers = [];
        $deadline = microtime(true) + self::OPEN_SECONDS;
        $health = $this->health();
        foreach ($this->firsts($enabled, $config, $health) as $key) {
            $this->answer($key, $config, $health, null);
        }
        foreach ($enabled as $currency) {
            $mine = $config->currency($currency);
            $this->guarded("the rate of {$currency->value}", fn() => $mine->isManual()
                ? $this->manual($this->row($currency), $mine)
                : $this->read($this->row($currency), $currency, $mine, $config, $health, $deadline));
        }
        $this->rates->forget();
        $this->guarded('the sources\' health', fn() => $this->sourcesFared($health));
        foreach ($enabled as $currency) {
            $this->guarded("the staleness of {$currency->value}", fn() => $this->staleness($currency));
        }
        $this->tell($config);
        $this->guarded('the history\'s pruning', fn() => $this->db->table('exchange_rate_history')->where('created_at', '<', Carbon::now()->subDays(self::HISTORY_DAYS))->delete());
    }

    /**
     * The sources that are a switched-on currency's first, in the order they are asked: the one most currencies need
     * first, then the one that failed least lately.
     *
     * @param list<Currency> $enabled
     * @param array<string, array<string, mixed>> $health
     * @return list<string>
     */
    private function firsts(array $enabled, RateConfig $config, array $health): array
    {
        $need = [];
        foreach ($enabled as $currency) {
            $mine = $config->currency($currency);
            if (!$mine->isManual() && $mine->sources !== []) {
                $need[$mine->sources[0]] = ($need[$mine->sources[0]] ?? 0) + 1;
            }
        }
        $keys = array_keys($need);
        usort($keys, static fn(string $a, string $b): int => [$need[$b], $health[$a]['failures'] ?? 0] <=> [$need[$a], $health[$b]['failures'] ?? 0]);

        return $keys;
    }

    /**
     * One currency's run: its sources asked in order — only the first that priced it while its accepted rate stands,
     * every one when it needs a first rate —, then its rate moved, held or left.
     *
     * @param array<string, array<string, mixed>> $health
     */
    private function read(ExchangeRate $row, Currency $currency, CurrencyConfig $mine, RateConfig $config, array $health, float $deadline): void
    {
        $standing = $this->standing($row, $config);
        $now = Carbon::now()->getTimestamp();
        $oldest = $now - $config->maxAgeHours * 3600;
        $candidates = [];
        $why = [];
        foreach ($mine->sources as $key) {
            $answer = $this->answer($key, $config, $health, $deadline);
            $label = $this->settings->label($key);
            if (!is_array($answer)) {
                $why[] = $answer?->getMessage() ?? "منبع {$label} این بار پرسیده نشد.";

                continue;
            }
            $quote = array_values(array_filter($answer, static fn(RateQuote $quote): bool => $quote->currency === $currency))[0] ?? null;
            $price = $quote?->price($mine->side);
            if ($quote === null || $price === null) {
                $why[] = "منبع {$label} نرخی برای {$currency->title()} نداد.";

                continue;
            }
            // A time ahead of the clock (any year past what a database keeps among them) is no time: the read's own stands.
            $time = $quote->sourceTime;
            if ($time !== null && $time->getTimestamp() > $now + self::AHEAD_MINUTES * 60) {
                $time = null;
            }
            if ($time !== null && $time->getTimestamp() < $oldest) {
                $why[] = "نرخ منبع {$label} برای {$currency->title()} قدیمی بود.";

                continue;
            }
            $candidates[] = ['source' => $key, 'rate' => $price, 'time' => $time];
            if ($standing) {
                break;
            }
        }

        if ($candidates === []) {
            $row->fill(['last_error' => self::words($why)]);
            if ($row->isDirty() || !$row->exists) {
                $row->save();
            }

            return;
        }

        $standing ? $this->next($row, $candidates[0], $config, $why) : $this->first($row, $currency, $candidates, $config);
    }

    /**
     * Whether the row's accepted rate stands as the guard's reference: one read from the sources (not the manual rate the
     * currency no longer has), not waiting, and no older than the owner's limit — else it needs a first rate again.
     */
    private function standing(ExchangeRate $row, RateConfig $config): bool
    {
        if ($row->live_rate === null || $row->pricing_rate === null || $row->status === RateStatus::Waiting || $row->source === ManualSource::KEY) {
            return false;
        }
        $times = array_filter([$row->fetched_at?->getTimestamp(), $row->source_time?->getTimestamp()], is_int(...));

        return $times !== [] && min($times) >= Carbon::now()->getTimestamp() - $config->maxAgeHours * 3600;
    }

    /**
     * A rate read for a currency whose accepted rate stands: held past the spike bound — from the live rate, or from the
     * rate the guard's window began at (anchor()), so a ramp of steps each within it is held too —, whichever source it
     * came from (a real move and one exchange's glitch look alike; a hold keeps the accepted rate selling and tells the
     * owner). Else the live rate, and the pricing rate too once the move from it reaches the threshold.
     *
     * @param array{source: string, rate: string, time: \DateTimeImmutable|null} $candidate
     * @param list<string> $why Sources before it in the chain that gave nothing
     */
    private function next(ExchangeRate $row, array $candidate, RateConfig $config, array $why): void
    {
        $live = (string) $row->live_rate;
        $anchor = $this->anchor($row->currency, $config) ?? $live;
        $reference = match (true) {
            Decimal::compareApart($candidate['rate'], $live, $config->spike) > 0 => $live,
            Decimal::compareApart($candidate['rate'], $anchor, $config->spike) > 0 => $anchor,
            default => null,
        };
        if ($reference !== null) {
            $this->hold($row, $candidate, $reference);

            return;
        }

        $now = Carbon::now();
        $liveMoved = $row->live_rate !== $candidate['rate'];
        $pricing = (string) $row->pricing_rate;
        $priced = $pricing !== $candidate['rate'] && Decimal::compareApart($candidate['rate'], $pricing, $config->threshold) >= 0;
        $row->fill([
            'live_rate' => $candidate['rate'],
            'source' => $candidate['source'],
            'fetched_at' => $now,
            'source_time' => $candidate['time'],
            'status' => RateStatus::Fresh,
            'held_rate' => null,
            'held_source' => null,
            'held_at' => null,
            'held_alerted' => false,
            'last_error' => $why === [] ? null : self::words($why),
        ]);
        if ($priced) {
            $row->fill(['pricing_rate' => $candidate['rate'], 'priced_at' => $now]);
        }
        $this->db->transaction(function () use ($row, $candidate, $liveMoved, $priced): void {
            $row->save();
            if ($liveMoved) {
                $this->history($row->currency, 'live', $candidate['rate'], $candidate['source']);
            }
            if ($priced) {
                $this->history($row->currency, 'pricing', $candidate['rate'], $candidate['source']);
            }
        });
    }

    /**
     * The rate the spike guard's window began at: the one in force max-age hours ago — or, when the currency's rates
     * started anew since (a first rate accepted, the owner's acceptance, a manual rate), the one they started at; null
     * while the history holds none.
     */
    private function anchor(Currency $currency, RateConfig $config): ?string
    {
        $history = fn(): Builder => $this->db->table('exchange_rate_history')->where('currency', $currency->value);
        $start = Carbon::now()->subHours($config->maxAgeHours)->format('Y-m-d H:i:s');
        $started = $history()->whereIn('event', self::FRESH_STARTS)->orderByDesc('created_at')->orderByDesc('id')->first(['rate', 'created_at']);
        if ($started !== null && (string) $started->created_at >= $start) {
            return (string) $started->rate;
        }
        $rate = $history()->whereIn('event', self::LIVE_EVENTS)->where('created_at', '<=', $start)->orderByDesc('created_at')->orderByDesc('id')->value('rate')
            ?? $history()->whereIn('event', self::LIVE_EVENTS)->where('created_at', '>', $start)->orderBy('created_at')->orderBy('id')->value('rate');

        return is_string($rate) ? $rate : null;
    }

    /**
     * A rate past the spike bound of `$reference`, held — the accepted one standing, its time not moved, so it still
     * grows too old; the held one dated when it was read, or priced if earlier — the report group told once a hold, and
     * at most once in ALERT_COOLDOWN_HOURS.
     *
     * @param array{source: string, rate: string, time: \DateTimeImmutable|null} $candidate
     */
    private function hold(ExchangeRate $row, array $candidate, string $reference): void
    {
        $starts = $row->status !== RateStatus::Held;
        $row->fill(['status' => RateStatus::Held, 'held_rate' => $candidate['rate'], 'held_source' => $candidate['source'], 'held_at' => self::readAt($candidate['time']), 'last_error' => null]);
        $this->db->transaction(function () use ($row, $candidate, $starts, $reference): void {
            $row->save();
            if ($starts) {
                $this->history($row->currency, 'held', $candidate['rate'], $candidate['source']);
            }
            if ($this->alertOnce($row, cooldown: true)) {
                $this->reports->rateHeld($row->currency, $candidate['rate'], $this->settings->label($candidate['source']), $reference, Decimal::percentApart($candidate['rate'], $reference));
            }
        });
    }

    /**
     * A currency's first rate: accepted when another source of its chain is within the agreement of the first's —
     * both live and pricing rate —, else waiting for the owner, the report group told once (at most once in
     * ALERT_COOLDOWN_HOURS).
     *
     * @param non-empty-list<array{source: string, rate: string, time: \DateTimeImmutable|null}> $candidates
     */
    private function first(ExchangeRate $row, Currency $currency, array $candidates, RateConfig $config): void
    {
        $first = $candidates[0];
        $now = Carbon::now();
        foreach (array_slice($candidates, 1) as $other) {
            if (Decimal::compareApart($other['rate'], $first['rate'], $config->agreement) <= 0) {
                $row->fill([
                    'live_rate' => $first['rate'],
                    'pricing_rate' => $first['rate'],
                    'source' => $first['source'],
                    'fetched_at' => $now,
                    'source_time' => $first['time'],
                    'priced_at' => $now,
                    'status' => RateStatus::Fresh,
                    'held_rate' => null,
                    'held_source' => null,
                    'held_at' => null,
                    'held_alerted' => false,
                    'last_error' => null,
                ]);
                $this->db->transaction(function () use ($row, $first): void {
                    $row->save();
                    $this->history($row->currency, 'accepted', $first['rate'], $first['source']);
                });

                return;
            }
        }

        $why = count($candidates) === 1
            ? "فقط منبع {$this->settings->label($first['source'])} نرخ داد؛ اولین نرخ وقتی خودکار پذیرفته می‌شود که منبع دیگری از فهرست این ارز با آن بخواند."
            : 'منبع‌ها با هم نمی‌خوانند: ' . implode('، ', array_map(fn(array $one): string => $this->settings->label($one['source']) . ' ' . Money::format($one['rate']), $candidates)) . ' — بیش از ' . Persian::digits(str_replace('.', '٫', $config->agreement)) . ' درصد فاصله.';
        $starts = $row->status !== RateStatus::Waiting;
        $row->fill(['status' => RateStatus::Waiting, 'held_rate' => $first['rate'], 'held_source' => $first['source'], 'held_at' => self::readAt($first['time']), 'last_error' => Text::fit($why, self::ERROR_MOST)]);
        if ($starts) {
            // Another episode than a hold before it: the owner is told of this one (cooldown allowing).
            $row->fill(['held_alerted' => false]);
        }
        $this->db->transaction(function () use ($row, $currency, $first, $starts, $why): void {
            $row->save();
            if ($starts) {
                $this->history($currency, 'waiting', $first['rate'], $first['source']);
            }
            if ($this->alertOnce($row, cooldown: false)) {
                $this->reports->rateWaiting($currency, $first['rate'], $this->settings->label($first['source']), $why);
            }
        });
    }

    /** A manual rate used as it is, unless it already is. */
    private function manual(ExchangeRate $row, CurrencyConfig $mine): void
    {
        $rate = $mine->manualRate;
        if ($rate === null || ($row->source === ManualSource::KEY && $row->live_rate === $rate && $row->pricing_rate === $rate && $row->status === RateStatus::Fresh)) {
            return;
        }

        $now = Carbon::now();
        $row->fill([
            'live_rate' => $rate,
            'pricing_rate' => $rate,
            'source' => ManualSource::KEY,
            'fetched_at' => $now,
            'source_time' => null,
            'priced_at' => $now,
            'status' => RateStatus::Fresh,
            'held_rate' => null,
            'held_source' => null,
            'held_at' => null,
            'held_alerted' => false,
            'last_error' => null,
        ]);
        $this->db->transaction(function () use ($row, $rate): void {
            $row->save();
            $this->history($row->currency, 'manual', $rate, ManualSource::KEY);
        });
    }

    /**
     * The compare-and-swap of accept(), under its lock: the held or waiting rate as it is now — the one shown, or one a
     * run read since within the agreement of it —, no older than the owner's limit.
     *
     * @throws RateRefusedException
     */
    private function acceptHeld(Currency $currency, string $rate, RateConfig $config): void
    {
        $row = ExchangeRate::query()->whereKey($currency->value)->first();
        if ($row === null || $row->held_rate === null || !in_array($row->status, [RateStatus::Held, RateStatus::Waiting], true)) {
            throw RateRefusedException::nothingToAccept();
        }
        $shown = Decimal::of($rate);
        if ($shown === null || ($shown !== $row->held_rate && Decimal::compareApart($row->held_rate, $shown, $config->agreement) > 0)) {
            throw RateRefusedException::moved();
        }
        if ($row->held_at === null || $row->held_at->getTimestamp() < Carbon::now()->getTimestamp() - $config->maxAgeHours * 3600) {
            throw RateRefusedException::tooOld();
        }

        $now = Carbon::now();
        $accepted = $this->db->transaction(function () use ($row, $currency, $now): bool {
            $moved = ExchangeRate::query()->whereKey($currency->value)->where('held_rate', $row->held_rate)->whereIn('status', [RateStatus::Held->value, RateStatus::Waiting->value])->update([
                'live_rate' => $row->held_rate,
                'pricing_rate' => $row->held_rate,
                'source' => $row->held_source,
                // held_at is when it was read, or priced if earlier: its age counts from there.
                'fetched_at' => $row->held_at,
                'source_time' => null,
                'priced_at' => $now,
                'status' => RateStatus::Fresh->value,
                'held_rate' => null,
                'held_source' => null,
                'held_at' => null,
                'held_alerted' => false,
                'last_error' => null,
                'updated_at' => $now,
            ]);
            if ($moved === 1) {
                $this->history($currency, 'accepted', (string) $row->held_rate, $row->held_source);
            }

            return $moved === 1;
        });
        if (!$accepted) {
            throw RateRefusedException::moved();
        }
    }

    /**
     * A source's answer this run, asked the first time a currency needs it, for the switched-on currencies that read it:
     * null for one left alone — a rate limit not over, or a fallback after the run's OPEN_SECONDS (`$deadline`; null for
     * a currency's first source, always asked).
     *
     * @param array<string, array<string, mixed>> $health
     * @return list<RateQuote>|RateSourceException|null
     */
    private function answer(string $key, RateConfig $config, array $health, ?float $deadline): array|RateSourceException|null
    {
        if (array_key_exists($key, $this->answers)) {
            return $this->answers[$key];
        }
        $source = $this->sources->find($key);
        $wait = $health[$key]['wait_until'] ?? null;
        if ($source === null || (is_int($wait) && $wait > Carbon::now()->getTimestamp()) || ($deadline !== null && microtime(true) >= $deadline)) {
            return $this->answers[$key] = null;
        }
        $reading = array_values(array_filter($config->enabled(), static fn(Currency $currency): bool => in_array($key, $config->currency($currency)->sources, true)));

        try {
            return $this->answers[$key] = $source->quotes($this->settings->values($source, $config), $this->settings->symbols($source, $config, $reading));
        } catch (RateSourceException $e) {
            $this->logger->warning('The rate source {source} gave no prices: {detail}', ['source' => $key, 'detail' => $e->detail]);

            return $this->answers[$key] = $e;
        } catch (\Throwable $e) {
            $this->logger->error('The rate source {source} failed: {message}', ['source' => $key, 'message' => $e->getMessage(), 'exception' => $e]);

            return $this->answers[$key] = new RateSourceException(self::unforeseen($this->settings->label($key)), $e->getMessage(), previous: $e);
        }
    }

    /**
     * How each source asked this run fared, kept: one that answered starts over (the report group told it answers again,
     * if it was told it did not); one that failed counts a run more, the group told once it reaches FAILURES_ALERT —
     * unless it was told of this source within ALERT_COOLDOWN_HOURS: a source that flaps is news once; one that asked to
     * wait is left alone until then.
     *
     * @param array<string, array{failures: int, alerted: bool, alerted_at: int|null, error: string|null, failed_at: int|null, ok_at: int|null, wait_until: int|null}> $health
     */
    private function sourcesFared(array $health): void
    {
        $before = $health;
        $now = Carbon::now()->getTimestamp();
        foreach ($this->answers as $key => $answer) {
            if ($answer === null) {
                continue;
            }
            $was = $health[$key] ?? ['failures' => 0, 'alerted' => false, 'alerted_at' => null, 'error' => null, 'failed_at' => null, 'ok_at' => null, 'wait_until' => null];
            if (is_array($answer)) {
                if ($was['alerted']) {
                    $this->reports->rateSourceUp($this->settings->label($key));
                }
                $health[$key] = ['failures' => 0, 'alerted' => false, 'alerted_at' => $was['alerted_at'], 'error' => null, 'failed_at' => $was['failed_at'], 'ok_at' => $now, 'wait_until' => null];

                continue;
            }
            $failures = $was['failures'] + 1;
            $quiet = $was['alerted_at'] !== null && $was['alerted_at'] > $now - self::ALERT_COOLDOWN_HOURS * 3600;
            $alert = $failures >= self::FAILURES_ALERT && !$was['alerted'] && !$quiet;
            if ($alert) {
                $this->reports->rateSourceDown($this->settings->label($key), $answer->getMessage(), $failures);
            }
            $health[$key] = [
                'failures' => $failures,
                'alerted' => $was['alerted'] || $alert,
                'alerted_at' => $alert ? $now : $was['alerted_at'],
                'error' => $answer->getMessage(),
                'failed_at' => $now,
                'ok_at' => $was['ok_at'],
                'wait_until' => $answer->retryAfter === null ? null : $now + $answer->retryAfter,
            ];
        }
        if ($health !== $before) {
            $this->store->set(self::HEALTH, $health, Bot::MAIN);
        }
    }

    /**
     * The report group told when a currency's rate grew too old, and when it is usable again — once each, by a
     * compare-and-swap on the row's flag.
     */
    private function staleness(Currency $currency): void
    {
        $state = $this->rates->state($currency);
        $stale = $state->status === RateStatus::Stale;
        if (!$stale && !$state->usable()) {
            return;
        }
        $this->db->transaction(function () use ($currency, $state, $stale): void {
            $flipped = ExchangeRate::query()->whereKey($currency->value)->where('stale_alerted', !$stale)->update(['stale_alerted' => $stale]) === 1;
            if (!$flipped) {
                return;
            }
            if ($stale) {
                $this->reports->rateStale($currency, $state->fetchedAt, $state->lastError);
            } else {
                $this->reports->rateFresh($currency);
            }
        });
    }

    /**
     * The listeners told every usable currency's pricing rate (the markup in it) and the rounding step — after every run
     * and every change of the owner's, whether or not anything moved: a listener puts prices right by what it is told now,
     * so a call it failed, or a change it never heard of (a process killed, a backup restored), is set right at the next
     * run. A currency switched off or not usable is never told. Each currency, and each listener, apart: one that throws
     * is logged and the rest are told.
     */
    private function tell(RateConfig $config): void
    {
        foreach ($config->enabled() as $currency) {
            $this->guarded("telling {$currency->value}'s pricing rate", function () use ($currency, $config): void {
                $state = $this->rates->state($currency);
                if (!$state->usable() || $state->pricingRate === null) {
                    return;
                }
                foreach ($this->listeners as $listener) {
                    try {
                        $listener->pricingRateChanged($currency, $state->pricingRate, $config->roundingStep);
                    } catch (\Throwable $e) {
                        $this->logger->error('A listener of {currency}\'s pricing rate failed: {message}', ['currency' => $currency->value, 'message' => $e->getMessage(), 'exception' => $e]);
                    }
                }
            });
        }
    }

    /** One step of a run, or of a save, its failure its own: logged, and the rest goes on. */
    private function guarded(string $step, \Closure $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->error('The rates could not do {step}: {message}', ['step' => $step, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * The group told of the row's hold or waiting first rate, if no one told it of this one yet — and, for a hold
     * (`$cooldown`), of none within ALERT_COOLDOWN_HOURS: a rate that flaps is held over and over. A first rate waiting is
     * no flap: told whatever came before it. Whether this call is to tell it (a compare-and-swap on the row).
     */
    private function alertOnce(ExchangeRate $row, bool $cooldown): bool
    {
        $now = Carbon::now();
        $told = ExchangeRate::query()
            ->whereKey($row->currency->value)
            ->where('held_alerted', false)
            ->when($cooldown, static fn($held) => $held->where(static fn($quiet) => $quiet->whereNull('held_alerted_at')->orWhere('held_alerted_at', '<', $now->copy()->subHours(self::ALERT_COOLDOWN_HOURS))))
            ->update($cooldown ? ['held_alerted' => true, 'held_alerted_at' => $now] : ['held_alerted' => true]) === 1;
        if ($told) {
            $row->setAttribute('held_alerted', true);
            $row->syncOriginalAttribute('held_alerted');
            if ($cooldown) {
                $row->setAttribute('held_alerted_at', $now);
                $row->syncOriginalAttribute('held_alerted_at');
            }
        }

        return $told;
    }

    /**
     * The lock, tried every LOCK_POLL_MICROSECONDS for `$seconds`; null when a run held it all that time.
     */
    private function lockWithin(int $seconds): ?FileLock
    {
        $tries = intdiv($seconds * 1_000_000, self::LOCK_POLL_MICROSECONDS);
        for ($try = 0; ; $try++) {
            $lock = FileLock::take($this->lock);
            if ($lock !== null || $try >= $tries) {
                return $lock;
            }
            $this->sleeper->usleep(self::LOCK_POLL_MICROSECONDS);
        }
    }

    private function row(Currency $currency): ExchangeRate
    {
        return ExchangeRate::query()->whereKey($currency->value)->first() ?? new ExchangeRate(['currency' => $currency]);
    }

    private function history(Currency $currency, string $event, string $rate, ?string $source): void
    {
        $this->db->table('exchange_rate_history')->insert(['currency' => $currency->value, 'event' => $event, 'rate' => $rate, 'source' => $source, 'created_at' => Carbon::now()]);
    }

    /** When a rate read now dates from: now, or when its source priced it if that is earlier. */
    private static function readAt(?\DateTimeImmutable $time): Carbon
    {
        $now = Carbon::now();

        return $time !== null && $time->getTimestamp() < $now->getTimestamp() ? Carbon::instance($time) : $now;
    }

    /** A source that failed in a way no driver words (a bug), in the owner's words: the log has the rest. */
    private static function unforeseen(string $label): string
    {
        return "منبع {$label} خطای پیش‌بینی‌نشده داد.";
    }

    /** @param list<string> $why A run's reasons, one line for the owner, cut to what a row keeps */
    private static function words(array $why): string
    {
        return Text::fit(implode(' ', $why), self::ERROR_MOST);
    }
}
