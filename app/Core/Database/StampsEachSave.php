<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A row edited through a form (OpenedRow): the `updated_at` of a save is never that of the save before it, made in the
 * same second — it is how a form knows the one it was opened on. "Before it" is the save this copy of the row was read
 * after: a switch saved from a copy read without a lock, in the very second a form saves the row, may carry the form's
 * own time, and a form opened between the two then misses the switch's save.
 *
 * @phpstan-require-extends Model
 */
trait StampsEachSave
{
    public function freshTimestamp(): Carbon
    {
        $last = $this->getRawOriginal('updated_at');

        return OpenedRow::stamp($last === null ? null : $this->asDateTime($last));
    }
}
