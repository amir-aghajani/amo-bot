<?php

declare(strict_types=1);

namespace App\Support;

use Psr\Http\Message\UploadedFileInterface;

/** The validation sentences every form repeats, worded once. */
final class Validation
{
    /** A settings switch that did not arrive as on/off. */
    public const NOT_A_SWITCH = 'مقدار این گزینه باید روشن یا خاموش باشد.';

    /** The stars a rating gives (a review's, a closed ticket's): RATING_MIN to RATING_MAX. */
    public const RATING_MIN = 1;
    public const RATING_MAX = 5;

    /** A rating that is not RATING_MIN to RATING_MAX stars. */
    public const RATING_RANGE = 'امتیاز باید عددی بین 1 تا 5 باشد.';

    /** A share taken off a price, or given of one, in whole percents: PERCENT_MIN to PERCENT_MAX — from 0 where none is a choice. */
    public const PERCENT_MIN = 1;
    public const PERCENT_MAX = 100;

    /** «درصد تخفیف باید عددی بین 1 تا 100 باشد.» — a percent outside `$least` to PERCENT_MAX. */
    public static function percentRange(string $label, int $least = self::PERCENT_MIN): string
    {
        return sprintf('%s باید عددی بین %d تا %d باشد.', $label, $least, self::PERCENT_MAX);
    }

    /** A rating's stars, RATING_MIN to RATING_MAX (Persian digits too); null for anything else. */
    public static function rating(mixed $value): ?int
    {
        $rating = Input::integerOf($value);

        return $rating !== null && $rating >= self::RATING_MIN && $rating <= self::RATING_MAX ? $rating : null;
    }

    /** «نام حداکثر 60 کاراکتر است.» — the limit keeps Latin digits, like every numeric guidance. */
    public static function tooLong(string $label, int $max): string
    {
        return "{$label} حداکثر {$max} کاراکتر است.";
    }

    /** «نام باید یک خط متن باشد، بدون کاراکترهای کنترلی.» — a one-line field that came with a line break or a control character. */
    public static function oneLine(string $label): string
    {
        return "{$label} باید یک خط متن باشد، بدون کاراکترهای کنترلی.";
    }

    /** «یادداشت نباید کاراکتر کنترلی داشته باشد.» — a few lines that came with a control character other than a line break or a tab. */
    public static function noControl(string $label): string
    {
        return "{$label} نباید کاراکتر کنترلی داشته باشد.";
    }

    /** An amount of Toman typed that is none, is not above zero, or is past `$most`. */
    public static function notAnAmount(int $most): string
    {
        return 'مبلغ باید عددی بیشتر از صفر به تومان و بدون اعشار باشد؛ حداکثر ' . Money::format($most) . '.';
    }

    /**
     * «سقف روزانه را به تومان و بدون اعشار بنویسید؛ خالی یعنی بدون سقف.» — money typed that is no whole Toman; `$blank`
     * says what leaving it blank means, where it may be.
     */
    public static function notWholeToman(string $label, ?string $blank = null): string
    {
        return "{$label} را به تومان و بدون اعشار بنویسید" . ($blank === null ? '.' : "؛ خالی یعنی {$blank}.");
    }

    /** Why PHP did not take an uploaded file whole (past php.ini's limit, or cut short); null when it did. */
    public static function uploadFailure(UploadedFileInterface $file): ?string
    {
        return match ($file->getError()) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'فایل بزرگ‌تر از حد مجاز سرور است.',
            default => 'آپلود فایل ناتمام ماند؛ دوباره تلاش کنید.',
        };
    }
}
