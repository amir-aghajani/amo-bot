<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Exceptions\ValidationException;
use App\Support\Input;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An edit form's save, never over someone else's: the form sends back the `updated_at` its row had when it was opened,
 * and a row saved by anyone since refuses it whole. The row's model stamps every save apart (StampsEachSave), and what no
 * form holds (its place in the list, a usage count, what a sync read of a server) is written without touching `updated_at`.
 * A form on a few of a row's columns, whose `updated_at` moves with much else (an agent's terms, on the customer's row),
 * has a column of its own instead (`$column`), sent and refused as `updated_at` too and stamped by its saves (stamp()).
 */
final class OpenedRow
{
    /** What a form is refused with, under `updated_at`: another person's save stands. */
    public const CHANGED_SINCE = 'بعد از باز شدن این فرم، کس دیگری همین مورد را تغییر داده است؛ برای همین چیزی ذخیره نشد. فرم را ببندید، دوباره باز کنید و تغییرتان را از نو وارد کنید.';

    /**
     * Run `$save` in a transaction, `$row` locked and read again in place as it is now. A form that sends no `updated_at`
     * (an older client's) is not asked; null or blank is a row that had none when it was opened.
     *
     * @template T
     * @param array<string, mixed> $input The form
     * @param \Closure(): T $save
     * @param-immediately-invoked-callable $save
     * @param string $column Where the row keeps when the form's own was last saved
     * @return T
     * @throws ValidationException on `updated_at` alone, the row changed since
     */
    public static function save(Model $row, array $input, \Closure $save, string $column = 'updated_at'): mixed
    {
        return $row->getConnection()->transaction(static function () use ($row, $input, $save, $column): mixed {
            $row->setRawAttributes($row->newQuery()->lockForUpdate()->findOrFail($row->getKey())->getAttributes(), sync: true);
            self::ask($row, $input, $column);

            return $save();
        });
    }

    /**
     * save()'s question alone, of `$row` as it was just read: for a save that does something slow before it writes (a
     * server's asks its panel), refused before that rather than after. save() asks it again, on the locked row.
     *
     * @param array<string, mixed> $input The form
     * @throws ValidationException on `updated_at` alone, the row changed since
     */
    public static function ask(Model $row, array $input, string $column = 'updated_at'): void
    {
        if (array_key_exists('updated_at', $input) && !self::isAsOpened($row->getAttribute($column), Input::text($input, 'updated_at'))) {
            throw ValidationException::on('updated_at', self::CHANGED_SINCE);
        }
    }

    /** The time of a save made now, after the one of `$last`: never the same, though both are made in one second. */
    public static function stamp(?Carbon $last): Carbon
    {
        $now = Carbon::now();
        $next = $last?->copy()->addSecond();

        return $next !== null && $next->isAfter($now) ? $next : $now;
    }

    /** Whether the row's last save is still the one of `$opened`, to the second: the column keeps no less. */
    private static function isAsOpened(?Carbon $saved, string $opened): bool
    {
        if ($opened === '' || $saved === null) {
            return $opened === '' && $saved === null;
        }

        return (date_create_immutable($opened) ?: null)?->getTimestamp() === $saved->getTimestamp();
    }
}
