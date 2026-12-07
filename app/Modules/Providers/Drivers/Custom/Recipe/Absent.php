<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * How a panel is told "no limit" — a traffic quota that is none, a term that never ends (the recipe's `values`): as 0, as
 * null, or with the key that would hold it left out of a JSON body (a query or form parameter that is that placeholder
 * alone left out too).
 */
enum Absent: string
{
    case Zero = 'zero';
    case Null = 'null';
    case Omit = 'omit';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn(self $case): string => $case->value, self::cases());
    }
}
