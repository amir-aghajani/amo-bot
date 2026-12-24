<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Modules\Telegram\Admin\AdminSeat;

/**
 * A screen's defaults: every seat may open it, an action it does not know (a button of an older version of it) shows it
 * again, and a question it never asked is answered by showing it.
 */
abstract class BaseScreen implements Screen
{
    /** The furthest page a button may name (page()). */
    protected const PAGE_MOST = 100_000;

    /**
     * How many of its buttons' first arguments name what show() opens (opensAt()): a row's id. None where they name a part
     * of it instead (a list's own actions), more where it takes more to name it (a keyboard and its button).
     */
    protected const NAMED = 1;

    public function allows(AdminSeat $seat): bool
    {
        return true;
    }

    public function opensAt(array $args): array
    {
        return array_slice($args, 0, static::NAMED);
    }

    public function act(Admin $admin, string $action, array $args): View
    {
        return $this->show($admin, $args);
    }

    public function input(Admin $admin, string $action, array $args, Answer $answer): View
    {
        return $this->show($admin, $args);
    }

    /**
     * The argument at `$index` as a row's id; 0 for none.
     *
     * @param list<string> $args
     */
    protected static function id(array $args, int $index = 0): int
    {
        return isset($args[$index]) && ctype_digit($args[$index]) ? (int) $args[$index] : 0;
    }

    /**
     * The argument at `$index` as a page number, 1 for none — held under PAGE_MOST: a list counts its rows from it, and
     * a number past any list's is its last page all the same.
     *
     * @param list<string> $args
     */
    protected static function page(array $args, int $index = 0): int
    {
        return min(max(1, self::id($args, $index)), self::PAGE_MOST);
    }

    /**
     * Whether a 🔼/🔽 tapped may move its row: the place its button carries (from 1, the argument at `$index`) is the one
     * the row holds now (`$place`, from 1; null for a row not there). A second tap — a double tap, an older window —
     * finds the row moved and moves nothing again, the row shown where it now is; a button of an older version, which
     * carries no place, moves nothing either.
     *
     * @param list<string> $args
     */
    protected static function stillAt(array $args, int $index, ?int $place): bool
    {
        return $place !== null && self::id($args, $index) === $place;
    }

    /**
     * Row `$id`'s «🔼 بالاتر» and «🔽 پایین‌تر» — `$screen`'s `up` and `down` —, each only where there is one that way (its
     * place from 1, null for a row not there, of `$of`), carrying the place it is drawn at (stillAt()).
     *
     * @return array{0: Button|null, 1: Button|null}
     */
    protected static function movers(?int $place, int $of, string $screen, int $id): array
    {
        return [
            $place !== null && $place > 1 ? Button::to(Words::UP . ' بالاتر', $screen, 'up', $id, $place) : null,
            $place !== null && $place < $of ? Button::to(Words::DOWN . ' پایین‌تر', $screen, 'down', $id, $place) : null,
        ];
    }

    /** What is said of a row just moved (`up` or `down`). */
    protected static function movedWords(string $action): string
    {
        return $action === 'up' ? Words::UP . ' یک جا بالاتر رفت' : Words::DOWN . ' یک جا پایین‌تر رفت';
    }
}
