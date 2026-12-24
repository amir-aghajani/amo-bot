<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\UserPages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A panel's users read page by page: every one of them, no page asked past the last — known by a short page or by the
 * total —, a panel past the pages allowed left to be asked user by user, and a page without its list a failure.
 */
final class UserPagesTest extends TestCase
{
    /** @var list<int> The offsets asked */
    private array $asked = [];

    /** @return iterable<string, array{list<array<string, mixed>>, list<string>, list<int>}> The pages, the names read, the offsets asked */
    public static function panels(): iterable
    {
        yield 'a short page is the last' => [[self::page('a', 'b'), self::page('c')], ['a', 'b', 'c'], [0, 2]];
        yield 'none at all' => [[self::page()], [], [0]];
        yield 'the total reached with a full page: no empty one asked' => [[self::page('a', 'b') + ['total' => 4], self::page('c', 'd') + ['total' => 4]], ['a', 'b', 'c', 'd'], [0, 2]];
        yield 'no total: on until a page is short' => [[self::page('a', 'b'), self::page('c', 'd'), self::page()], ['a', 'b', 'c', 'd'], [0, 2, 4]];
        yield 'a user moved onto the next page counts once towards the total' => [[self::page('a', 'b') + ['total' => 3], self::page('b', 'c') + ['total' => 3]], ['a', 'b', 'b', 'c'], [0, 2]];
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @param list<string> $names
     * @param list<int> $offsets
     */
    #[DataProvider('panels')]
    public function testEveryUserIsReadAndNoPagePastTheLast(array $pages, array $names, array $offsets): void
    {
        self::assertSame([$names, $offsets], [$this->read($pages), $this->asked]);
    }

    public function testAPanelPastThePagesAllowedIsNotListed(): void
    {
        $this->expectException(UnsupportedOperationException::class);
        $this->expectExceptionMessage('The Marzban panel lists more than 6 users');

        $this->read([self::page('a', 'b'), self::page('c', 'd'), self::page('e', 'f'), self::page('g')]);
    }

    /** A page larger than the host's memory has room for is asked for in smaller ones, from where the reading was. */
    public function testAPageTooLargeIsAskedForInSmallerOnes(): void
    {
        $all = array_map(static fn(int $i): array => ['username' => "u{$i}"], range(1, 230));
        $asked = [];
        $page = static function (int $offset, int $size) use ($all, &$asked): array {
            $asked[] = [$offset, $size];

            return $size > 40 && $offset > 0 ? throw new ResponseTooLargeException(1024 * 1024) : ['users' => array_slice($all, $offset, $size), 'total' => count($all)];
        };

        $names = array_column(iterator_to_array(UserPages::each('Marzban', 100, 5, $page), false), 'username');

        self::assertSame(array_column($all, 'username'), $names, 'each once, in order');
        self::assertSame([[0, 100], [100, 100], [100, 20], [120, 20]], array_slice($asked, 0, 4));

        $this->expectException(UnsupportedOperationException::class);
        iterator_to_array(UserPages::each('Marzban', 100, 5, static fn(): array => throw new ResponseTooLargeException(1024 * 1024)), false);
    }

    public function testAPageWithoutItsListIsAFailureNeverTheEnd(): void
    {
        $this->expectException(UnexpectedResponseException::class);

        $this->read([self::page('a', 'b'), ['detail' => 'busy']]);
    }

    /**
     * @param list<array<string, mixed>> $pages Of two users, three pages allowed
     * @return list<string>
     */
    private function read(array $pages): array
    {
        $names = [];
        $page = function (int $offset) use ($pages): array {
            $this->asked[] = $offset;

            return $pages[intdiv($offset, 2)] ?? self::fail("Page {$offset} was asked.");
        };
        foreach (UserPages::each('Marzban', 2, 3, $page) as $user) {
            $names[] = $user['username'];
        }

        return $names;
    }

    /** @return array<string, mixed> */
    private static function page(string ...$names): array
    {
        return ['users' => array_map(static fn(string $name): array => ['username' => $name], array_values($names))];
    }
}
