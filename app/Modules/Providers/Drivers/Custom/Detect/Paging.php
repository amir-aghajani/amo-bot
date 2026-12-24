<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * What a list's parameter pages by, as its name says it: the page (`page`, `page_number`), the first item (`offset`,
 * `skip`) or the page's size (`limit`, `per_page`, `pageSize`, `itemsPerPage`) — the size decided first, so a name
 * with both words is a size.
 */
final class Paging
{
    public const PAGE = 'page';
    public const OFFSET = 'offset';
    public const SIZE = 'size';

    /** A token of where the next page starts: a list paged so the recipe cannot follow. */
    public const CURSOR = 'cursor';

    /** The largest page the builder asks for: a search's, a list's. */
    public const MOST = 100;

    /** What `$parameter` pages by; null for none. */
    public static function of(Parameter $parameter): ?string
    {
        if ($parameter->in !== 'query') {
            return null;
        }
        $words = Lexicon::words($parameter->name);

        return match (true) {
            in_array($words, [['limit'], ['take'], ['size'], ['perpage'], ['pagesize'], ['max', 'result']], true),
            in_array('page', $words, true) && Lexicon::any($words, ['per', 'size']) => self::SIZE,
            in_array($words, [['page'], ['page', 'number'], ['page', 'no'], ['page', 'index'], ['page', 'num']], true) => self::PAGE,
            in_array($words, [['offset'], ['skip'], ['start']], true) => self::OFFSET,
            in_array('cursor', $words, true) || in_array($words, [['after'], ['continuation'], ['next'], ['page', 'token'], ['next', 'token'], ['starting', 'after']], true) => self::CURSOR,
            default => null,
        };
    }

    /** Whether a page parameter counts from 0, as its least value or its default says. */
    public static function fromZero(Parameter $parameter): bool
    {
        return ($parameter->schema['minimum'] ?? null) === 0 || ($parameter->schema['default'] ?? null) === 0;
    }

    /** The page size to ask for by a size parameter: its maximum, at most MOST; MOST where it says none. */
    public static function size(Parameter $parameter): int
    {
        return min(self::maximum($parameter) ?? self::MOST, self::MOST);
    }

    /** The largest page the description says the panel gives; null when it says none. */
    public static function maximum(Parameter $parameter): ?int
    {
        $most = $parameter->schema['maximum'] ?? null;

        return is_int($most) && $most > 0 ? $most : null;
    }
}
