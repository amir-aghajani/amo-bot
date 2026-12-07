<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

/** A panel's own words in an answer that refused something: what a failure quotes, cut short. */
final class Words
{
    /** The most of the panel's words a failure quotes. */
    public const MOST = 200;

    /**
     * The words at the recipe's `errors.message` path in `$answer` when it is JSON and has them, else the readable start
     * of a body that is no JSON; nothing of a JSON body otherwise (it may carry users' secrets).
     */
    public static function of(Answer $answer, ?string $path): string
    {
        if ($answer->isJson) {
            if ($path === null) {
                return '';
            }
            [$found, $value] = Paths::get($answer->json, $path);

            return $found ? mb_substr(trim(Paths::text($value)), 0, self::MOST) : '';
        }

        return $answer->excerpt();
    }
}
