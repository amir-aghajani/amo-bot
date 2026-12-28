<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;

/**
 * A panel's users read page by page, for the panels that answer a page as `{users, total}` with each user's `username`
 * (Marzban, PasarGuard, Rebecca, Remnawave, Zagros; W-UI's, Marzneshin's and wg-easy's pages, reshaped to it by
 * their connectors).
 */
final class UserPages
{
    /** How many times smaller a page is asked for anew when its answer was too large for the host's memory. */
    private const SMALLER = 5;

    /** The fewest users a page is asked for. */
    private const FEWEST = 20;

    /**
     * Every user, until a short page or the total the answer reports (an answer without one pages on). A page larger than
     * the host's memory has room for is asked for in smaller ones. A panel past `$most` pages of `$size` — one that never
     * stops answering full pages, or whose fewest users are too large — is not listed at once: the caller then asks for
     * each service on its own. A page without its list is a failure, never the end (PanelHttp::rows()).
     *
     * @param \Closure(int $offset, int $size): array<mixed> $page The answer to the page of `$size` users from this one on
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past `$most` pages
     * @throws ProviderException
     */
    public static function each(string $panel, int $size, int $most, \Closure $page): \Generator
    {
        $names = [];
        $asked = $size;
        $offset = 0;
        while ($offset < $most * $size) {
            try {
                $answer = $page($offset, $asked);
            } catch (ResponseTooLargeException $e) {
                if ($asked <= self::FEWEST) {
                    throw new UnsupportedOperationException(sprintf('The %s panel answers %d users with more than this host\'s memory holds; its clients are read one by one.', $panel, $asked), 0, $e);
                }
                $asked = max(self::FEWEST, intdiv($asked, self::SMALLER));

                continue;
            }
            $users = PanelHttp::rows($answer, 'users');
            foreach ($users as $user) {
                $names[Raw::string($user, 'username')] = true;

                yield $user;
            }
            if (count($users) < $asked || count($names) >= Raw::int($answer, 'total', PHP_INT_MAX)) {
                return;
            }
            $offset += $asked;
        }

        throw new UnsupportedOperationException(sprintf('The %s panel lists more than %d users; its clients are read one by one.', $panel, $most * $size));
    }
}
