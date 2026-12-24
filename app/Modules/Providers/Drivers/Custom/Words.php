<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Support\PanelSecrets;

/** A panel's own words in an answer that refused something: what a failure quotes, cut short. */
final class Words
{
    /** The most of the panel's words a failure quotes. */
    public const MOST = 200;

    /**
     * The words at the recipe's `errors.message` path in `$answer` when it is JSON and has them, else the readable start
     * of a body that is no JSON; nothing of a JSON body otherwise (it may carry users' secrets), nor of one cut short. What
     * `$hide` masks is masked before the words are cut: a cut through a secret would leave a part no mask finds.
     *
     * @param \Closure(string): string $hide
     */
    public static function of(Answer $answer, ?string $path, \Closure $hide): string
    {
        if ($answer->isJson) {
            if ($path === null) {
                return '';
            }
            [$found, $value] = Paths::get($answer->json, $path);

            return $found ? mb_substr($hide(PanelSecrets::hide(trim(Paths::text($value)))), 0, self::MOST) : '';
        }

        return $answer->excerpt($hide);
    }
}
