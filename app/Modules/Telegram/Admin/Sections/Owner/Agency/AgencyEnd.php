<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Owner\Agency;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Support\Words as SupportWords;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Moment;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Input;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * An agency's end as the bot asks it and the API takes it: a day and an hour on the shop's clock ("2026-10-12T18:00",
 * Moment's) — some days from now, or a Jalali day typed («۱۴۰۵/۰۷/۲۰», ending at its last hour, as the panel's field
 * does) —, or none. Asked the same wherever an end is picked (prompt()): an agent's terms, a renewal approved.
 */
final class AgencyEnd
{
    /** What an agency without an end is said as, wherever its end is shown or asked. */
    public const NONE = 'بدون پایان';

    /** The ends a tap sets, in days from now. */
    private const DAYS = [30, 90, 180, 365];

    /** The hour a typed day ends at (the panel's: a day's last hour). */
    private const DAY_ENDS = 23;

    /** An end typed as neither days nor a Jalali day. */
    private const NOT_TYPED = 'روزهای مانده را به عدد بنویسید (مثل ۳۰)، یا تاریخ شمسی را مثل ۱۴۰۵/۰۷/۲۰.';

    /**
     * The question of an end, `$screen`'s: `$question`, the end now (`$current`, plain text), typed as days from now or a
     * Jalali day (its `ex`, read()), or a tap — `$first` ahead of «بدون پایان» (its `exn`) and some days from now (its
     * `exd`, DAYS), what they are said after the hint (`$more`, HTML).
     */
    public static function prompt(string $screen, string $question, string $current, string $more = '', Button ...$first): Prompt
    {
        $hint = 'روزهای مانده از امروز، یا روز پایان به تاریخ شمسی. بعد از آن فروش رباتش متوقف می‌شود.' . ($more === '' ? '' : ' ' . $more);

        return (new Prompt($question, $screen, 'ex', [], $hint, Button::to(Words::CANCEL, $screen)))
            ->current($current, false)
            ->example('۳۰ یا ۱۴۰۵/۰۷/۲۰')
            ->choices(...$first, ...[Button::to(self::NONE, $screen, 'exn')], ...array_map(static fn(int $days): Button => Button::to(Fmt::number($days) . ' روز دیگر', $screen, 'exd', $days), self::DAYS));
    }

    /**
     * The answer to prompt(): the end typed.
     *
     * @throws ApiRefusal 422 neither days nor a Jalali day
     */
    public static function read(string $text): string
    {
        return self::typed($text) ?? throw new ApiRefusal(422, self::NOT_TYPED);
    }

    /** An agent's end now as a card says it (HTML): «۲۰ مهر ۱۴۰۵، ۱۸:۰۰ (۵ روز مانده)», «… (تمام شده)»; NONE for none. */
    public static function current(?string $iso): string
    {
        return Fmt::moment($iso) === null ? self::NONE : Fmt::date($iso, true) . ' (' . SupportWords::left($iso) . ')';
    }

    /** `$days` from now, to the hour, on the shop's clock. */
    public static function in(int $days): string
    {
        return LocalTime::of(Carbon::now()->addDays($days))->format('Y-m-d\TH:00');
    }

    /** What was typed: a number of days from now (up to 999: four digits are a year's), or a Jalali day; null for neither. */
    public static function typed(string $text): ?string
    {
        $days = Input::integerOf($text);
        if ($days !== null && $days > 0 && $days <= 999) {
            return self::in($days);
        }

        return Moment::parse($text, self::DAY_ENDS);
    }

    /** The moment as a person reads it: «۲۰ مهر ۱۴۰۵، ۲۳:۰۰»; «بدون پایان» (NONE) for none. */
    public static function words(?string $moment): string
    {
        return $moment === null || $moment === '' ? self::NONE : Moment::words($moment);
    }
}
