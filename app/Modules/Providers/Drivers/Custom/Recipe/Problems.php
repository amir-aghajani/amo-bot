<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Support\Text;

/**
 * What a recipe check found wrong, each in the owner's words and naming where («درخواست ساخت کاربر › مسیر: …»), and the
 * readers the recipe's parts share: a value of the kind asked for, or a problem noted and null. A part read with problems
 * is still read as far as it goes, so one check reports every problem at once.
 */
final class Problems
{
    /** The longest text a recipe keeps in one place: a template, a path, a word. */
    private const TEXT_MAX = 2000;

    /** The longest dot path. */
    private const PATH_MAX = 200;

    /** The longest name of a row: a query parameter's, a header's, a form field's. */
    private const NAME_MAX = 200;

    /** The most values an answer's value is compared with. */
    private const SCALARS_MOST = 20;

    /** @var list<string> */
    private array $found = [];

    /** Note a problem of `$where` (a part of the recipe, in Persian). */
    public function add(string $where, string $what): void
    {
        $this->found[] = "{$where}: {$what}";
    }

    public function any(): bool
    {
        return $this->found !== [];
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->found;
    }

    /**
     * The object at `$raw` as an array by key, its keys only those listed; null (noted) for anything else.
     *
     * @param list<string> $keys
     * @return array<string, mixed>|null
     */
    public function object(mixed $raw, string $where, array $keys): ?array
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            $this->add($where, 'باید یک شیء JSON باشد.');

            return null;
        }
        foreach (array_keys($raw) as $key) {
            if (!in_array((string) $key, $keys, true)) {
                $this->add($where, sprintf('کلید ناشناخته «%s».', self::latin((string) $key)));
            }
        }

        /** @var array<string, mixed> $raw */
        return $raw;
    }

    /** A line of text without control characters, at most `$max` long; `$required` refuses an empty one. */
    public function text(mixed $raw, string $where, bool $required = true, int $max = self::TEXT_MAX): ?string
    {
        if ($raw === null && !$required) {
            return '';
        }
        if (!is_string($raw)) {
            $this->add($where, 'باید متن باشد.');

            return null;
        }
        if ($required && trim($raw) === '') {
            $this->add($where, 'خالی است.');

            return null;
        }
        if (mb_strlen($raw) > $max) {
            $this->add($where, sprintf('حداکثر %d کاراکتر است.', $max));

            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            $this->add($where, 'نباید خط تازه یا کاراکتر کنترلی داشته باشد.');

            return null;
        }

        return $raw;
    }

    /**
     * A dot path into an answer ("data.user.name"; "" is the whole answer): segments of anything but a dot, none empty.
     */
    public function path(mixed $raw, string $where, bool $required = false): ?string
    {
        $path = $this->text($raw ?? '', $where, required: false, max: self::PATH_MAX);
        if ($path === null) {
            return null;
        }
        if ($required && $path === '') {
            $this->add($where, 'مسیر در جواب داده نشده است.');

            return null;
        }
        if ($path !== '' && in_array('', explode('.', $path), true)) {
            $this->add($where, sprintf('مسیر «%s» درست نیست: بخش‌ها با یک نقطه از هم جدا می‌شوند (مثل data.user.name).', self::latin($path)));

            return null;
        }

        return $path;
    }

    /** A whole number within `$min` and `$max`. */
    public function whole(mixed $raw, string $where, int $min, int $max): ?int
    {
        if (!is_int($raw) || $raw < $min || $raw > $max) {
            $this->add($where, sprintf('باید عدد صحیح بین %d و %d باشد.', $min, $max));

            return null;
        }

        return $raw;
    }

    public function bool(mixed $raw, string $where, bool $default = false): bool
    {
        if ($raw === null) {
            return $default;
        }
        if (!is_bool($raw)) {
            $this->add($where, 'باید true یا false باشد.');

            return $default;
        }

        return $raw;
    }

    /**
     * One of `$allowed`.
     *
     * @template T of string
     * @param list<T> $allowed
     * @return T|null
     */
    public function choice(mixed $raw, string $where, array $allowed): ?string
    {
        foreach ($allowed as $value) {
            if ($raw === $value) {
                return $value;
            }
        }
        $this->add($where, 'باید یکی از این‌ها باشد: ' . implode('، ', array_map(self::latin(...), $allowed)) . '.');

        return null;
    }

    /**
     * The JSON scalars a list holds: one at least, SCALARS_MOST at most; null (noted, `$asked` saying what to give) for
     * anything else.
     *
     * @return list<mixed>|null
     */
    public function scalars(mixed $raw, string $where, string $asked): ?array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::SCALARS_MOST) {
            $this->add($where, sprintf('%s، حداکثر %d تا.', $asked, self::SCALARS_MOST));

            return null;
        }
        $before = count($this->found);
        $scalars = array_map(fn(mixed $value): mixed => $this->scalar($value, $where), $raw);

        return count($this->found) > $before ? null : $scalars;
    }

    /** A JSON scalar (a string, a number, true/false or null) — what an answer's value is compared with. */
    public function scalar(mixed $raw, string $where): mixed
    {
        if ($raw !== null && !is_scalar($raw)) {
            $this->add($where, 'باید یک مقدار ساده باشد (متن، عدد، true/false یا null).');

            return null;
        }
        if (is_string($raw) && mb_strlen($raw) > self::TEXT_MAX) {
            $this->add($where, sprintf('حداکثر %d کاراکتر است.', self::TEXT_MAX));

            return null;
        }

        return $raw;
    }

    /**
     * Rows of [name, template]: at most `$most`, each name a line within NAME_MAX (and of `$namePattern` when given).
     *
     * @return list<array{string, string}>
     */
    public function pairs(mixed $raw, string $where, int $most, ?string $namePattern = null, string $nameRefusal = ''): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            $this->add($where, 'باید فهرستی از ردیف‌های [نام، مقدار] باشد.');

            return [];
        }
        if (count($raw) > $most) {
            $this->add($where, sprintf('حداکثر %d ردیف است.', $most));

            return [];
        }
        $pairs = [];
        foreach ($raw as $index => $row) {
            $at = sprintf('%s، ردیف %d', $where, $index + 1);
            if (!is_array($row) || !array_is_list($row) || count($row) !== 2) {
                $this->add($at, 'باید [نام، مقدار] باشد.');

                continue;
            }
            $name = $this->text($row[0], "{$at}، نام", max: self::NAME_MAX);
            $value = $this->text($row[1], "{$at}، مقدار", required: false);
            if ($name !== null && $namePattern !== null && preg_match($namePattern, $name) !== 1) {
                $this->add("{$at}، نام", $nameRefusal);

                continue;
            }
            if ($name !== null && $value !== null) {
                $pairs[] = [$name, $value];
            }
        }

        return $pairs;
    }

    /** Latin text set apart in a right-to-left line (Unicode isolates), so «/api» never reads «api/». */
    public static function latin(string $text): string
    {
        return Text::isolated(mb_substr($text, 0, 100));
    }
}
