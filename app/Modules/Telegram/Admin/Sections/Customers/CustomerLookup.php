<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Customers;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Support\Text;

/**
 * One of the shop's customers named to the bot («🛡 مدیران ربات», a payment method's lists) — «#number», a Telegram id or a
 * @username —, looked up through the users list's search (GET /users): who is exactly what was typed, else whoever the
 * search found by a part of it. The screen says what it came to: one goes on, several are offered (shown()), none is
 * refused.
 */
final class CustomerLookup
{
    /**
     * The most pages of the search (the panel's 25 a page) read for the one typed exactly: it finds by a part, newest
     * first, so a whole @username may be past its first page.
     */
    private const PAGES_MOST = 4;

    /** The most customers offered as buttons when several are found. */
    private const SHOWN_MOST = 10;

    /**
     * @param list<array<string, mixed>> $matches The users list's rows
     */
    private function __construct(
        public readonly array $matches,
        /** How many there are: more than `$matches` when the search found more than its first page. */
        public readonly int $total,
    ) {}

    /** What was typed, as it is looked for: Latin digits, without the direction marks a copied «#12» or handle carries. */
    public static function term(Answer $answer): string
    {
        return mb_substr(trim(Text::undirected($answer->latin())), 0, 100);
    }

    /**
     * The customers `$term` (term()) names.
     *
     * @throws ApiRefusal
     */
    public static function find(Admin $admin, string $term): self
    {
        return self::search($admin, $term, static fn(array $rows): array => self::exact($rows, $term), true);
    }

    /**
     * The customer whose Telegram id is `$id` (a forwarded message's sender): that one alone, or none.
     *
     * @throws ApiRefusal
     */
    public static function byTelegram(Admin $admin, int $id): self
    {
        return self::search($admin, (string) $id, static fn(array $rows): array => array_values(array_filter($rows, static fn(array $row): bool => ($row['telegram_id'] ?? null) === $id)), false);
    }

    /** Whether more than one was found: to be picked among (shown()). */
    public function isSeveral(): bool
    {
        return $this->total > 1;
    }

    /**
     * The found ones offered as buttons.
     *
     * @return list<array<string, mixed>>
     */
    public function shown(): array
    {
        return array_slice($this->matches, 0, self::SHOWN_MOST);
    }

    /** Whether some of those found are not among shown(). */
    public function isCut(): bool
    {
        return $this->total > self::SHOWN_MOST;
    }

    /**
     * The search read page after page, up to PAGES_MOST, until `$exact` picks some of a page's rows; none picked, the
     * first page's rows, if `$parts` will do.
     *
     * @param \Closure(list<array<string, mixed>>): list<array<string, mixed>> $exact
     * @throws ApiRefusal
     */
    private static function search(Admin $admin, string $term, \Closure $exact, bool $parts): self
    {
        $first = [];
        $total = 0;
        for ($page = 1; $page <= self::PAGES_MOST; $page++) {
            $found = $admin->api->get('/users', ['search' => $term, 'page' => $page]);
            $rows = Json::rows($found, 'users');
            $meta = Json::part($found, 'meta');
            if ($page === 1) {
                [$first, $total] = [$rows, max(count($rows), (int) ($meta['total'] ?? 0))];
            }
            $matches = $exact($rows);
            if ($matches !== []) {
                return new self($matches, count($matches));
            }
            if ($page >= (int) ($meta['last_page'] ?? 1)) {
                break;
            }
        }

        return $parts ? new self($first, $total) : new self([], 0);
    }

    /**
     * The rows that are exactly what was typed: «#number» a customer's number alone, a bare number a customer's number or
     * Telegram id, a handle the whole username.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function exact(array $rows, string $term): array
    {
        if (str_starts_with($term, '#')) {
            // The search's «#12» is row 12 alone; a «#» before anything else found what it found by a part.
            $digits = substr($term, 1);

            return ctype_digit($digits) ? array_values(array_filter($rows, static fn(array $row): bool => ($row['id'] ?? null) === (int) $digits)) : [];
        }
        $number = ctype_digit($term) ? (int) $term : null;
        $handle = mb_strtolower(ltrim($term, '@'));

        return array_values(array_filter($rows, static fn(array $row): bool => ($number !== null && (($row['id'] ?? null) === $number || ($row['telegram_id'] ?? null) === $number))
            || ($handle !== '' && is_string($row['username'] ?? null) && mb_strtolower($row['username']) === $handle)));
    }
}
