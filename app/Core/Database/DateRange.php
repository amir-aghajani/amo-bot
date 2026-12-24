<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Support\LocalTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A range of whole days in the shop's time zone (LocalTime), both ends included, either optional — applied to a query
 * as UTC moments, from the midnight starting the first day to the one ending the last.
 */
final class DateRange
{
    /** A day as the panels send it: a Gregorian calendar date. */
    public const FORMAT = 'Y-m-d';

    private function __construct(
        /** The first moment of the range (UTC); null when it has no start. */
        public readonly ?Carbon $from,
        /** The first moment past it (UTC); null when it has no end. */
        public readonly ?Carbon $until,
    ) {}

    /** The days from `$from` to `$to` (FORMAT); a bound that is not a date is no bound. */
    public static function of(string $from, string $to): self
    {
        return new self(self::isDate($from) ? LocalTime::dayStart($from) : null, self::isDate($to) ? LocalTime::dayStart($to, 1) : null);
    }

    /**
     * The rows whose `$column` (a moment) falls on one of the days.
     *
     * @template TModel of Model
     * @param Builder<TModel> $query
     */
    public function apply(Builder $query, string $column): void
    {
        if ($this->from !== null) {
            $query->where($query->qualifyColumn($column), '>=', $this->from);
        }
        if ($this->until !== null) {
            $query->where($query->qualifyColumn($column), '<', $this->until);
        }
    }

    /** Whether `$date` is a real date in FORMAT (2026-02-31 is none). */
    private static function isDate(string $date): bool
    {
        // MySQL takes no year 0.
        return preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $date, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
