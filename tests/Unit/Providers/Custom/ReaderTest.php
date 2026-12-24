<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Modules\Providers\Drivers\Custom\Answer;
use App\Modules\Providers\Drivers\Custom\Paths;
use App\Modules\Providers\Drivers\Custom\Reader;
use App\Modules\Providers\Drivers\Custom\Recipe\AnswerMatch;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\UserMap;
use App\Modules\Providers\Support\PanelConnection;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * A user read from a panel's answer by the recipe's dot paths and units; a match of an answer by its status or the words
 * at a path.
 */
final class ReaderTest extends TestCase
{
    private const NOW = '2026-12-07 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testADotPathReadsObjectsAndListItems(): void
    {
        $answer = ['data' => ['users' => [['name' => 'a'], ['name' => 'b', 'tags' => ['x' => null]]]]];

        self::assertSame([true, 'b'], Paths::get($answer, 'data.users.1.name'));
        self::assertSame([true, null], Paths::get($answer, 'data.users.1.tags.x'), 'a null is found');
        self::assertSame([false, null], Paths::get($answer, 'data.users.2.name'));
        self::assertSame([false, null], Paths::get($answer, 'data.users.0.name.first'));
        self::assertSame([true, $answer], Paths::get($answer, ''));
        self::assertTrue(Paths::same('1', 1));
        self::assertTrue(Paths::same(true, 'TRUE'));
        self::assertFalse(Paths::same('active', 'on_hold'));
    }

    public function testAUsersValuesAreReadInTheirUnits(): void
    {
        $map = self::map([
            'root' => '', 'many' => false, 'name' => 'user.name', 'id' => 'id',
            'upload' => ['path' => 'traffic.up', 'unit' => 'mb'], 'download' => ['path' => 'traffic.down', 'unit' => 'kb'],
            'limit' => ['path' => 'quota', 'unit' => 'gb'], 'expire' => ['path' => 'ends', 'unit' => 'iso'],
            'enabled' => ['path' => 'enable', 'on' => [1, 'yes']], 'ip_limit' => ['path' => 'devices'],
            'online' => ['path' => 'seen', 'unit' => 'unix_ms'], 'link' => ['path' => 'sub', 'prefix' => 'https://sub.example.com/'],
            'configs' => ['path' => 'links'],
        ]);
        $user = Reader::user($map, [
            'id' => 17, 'user' => ['name' => 'ali_1'], 'traffic' => ['up' => 2, 'down' => '512'], 'quota' => 1.5, 'ends' => '2026-12-31T20:30:00+03:30',
            'enable' => '1', 'devices' => 3, 'seen' => (Carbon::now()->getTimestamp() - 30) * 1000, 'sub' => '/s/abc',
            'links' => ['vless://u@h.example:443#a', 'http://not-a-config', '', 'trojan://p@h.example:443#b'],
        ], new PanelConnection('https://panel.example:8443/base'));

        self::assertSame('ali_1', $user->client->name);
        self::assertSame(17, $user->id);
        self::assertSame(2 * 1024 ** 2, $user->client->uploadBytes);
        self::assertSame(512 * 1024, $user->client->downloadBytes);
        self::assertSame((int) (1.5 * 1024 ** 3), $user->client->totalBytes);
        self::assertSame('2026-12-31T17:00:00+00:00', $user->client->expiry->deadline()?->format(DATE_ATOM));
        self::assertTrue($user->client->enabled, '"1" is 1');
        self::assertSame(3, $user->client->ipLimit);
        self::assertTrue($user->client->online);
        self::assertSame('https://sub.example.com/s/abc', $user->client->subscriptionUrl, 'a relative link after the prefix');
        self::assertSame(['vless://u@h.example:443#a', 'trojan://p@h.example:443#b'], $user->configs);
        self::assertSame(['name', 'id', 'upload', 'download', 'limit', 'expire', 'enabled', 'link', 'configs', 'online', 'last_online', 'ip_limit'], array_keys($user->read));
    }

    public function testNoQuotaNoDeadlineAndATermWaitingForTheFirstConnection(): void
    {
        $map = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'expire' => ['path' => 'expire', 'unit' => 'unix'], 'on_hold' => ['path' => 'hold', 'unit' => 'days'], 'enabled' => ['path' => 'status', 'on' => ['active']], 'link' => ['path' => 'sub']]);
        $connection = new PanelConnection('https://panel.example:8443/base');

        $waiting = Reader::user($map, ['u' => 'a', 'used' => 10, 'limit' => null, 'expire' => 0, 'hold' => 2, 'status' => 'on_hold', 'sub' => '/sub/x'], $connection);
        self::assertSame(0, $waiting->client->totalBytes);
        self::assertSame(2 * 86400, $waiting->client->expiry->pendingSeconds());
        self::assertFalse($waiting->client->enabled);
        self::assertSame(10, $waiting->client->downloadBytes, 'used is told as download');
        self::assertSame('https://panel.example:8443/sub/x', $waiting->client->subscriptionUrl, 'a relative link on the panel\'s origin');

        $never = Reader::user($map, ['u' => 'a', 'limit' => -1, 'expire' => -1, 'status' => 'active'], $connection);
        self::assertSame(0, $never->client->totalBytes);
        self::assertNull($never->client->expiry->deadline());
        self::assertNull($never->client->expiry->pendingSeconds());
        self::assertNull($never->client->subscriptionUrl);
        self::assertArrayHasKey('expire', $never->read);
        self::assertNull($never->read['expire']);
    }

    public function testDeadlinesInMillisecondsAndDaysLeft(): void
    {
        $ms = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'expire' => ['path' => 'e', 'unit' => 'unix_ms'], 'enabled' => ['path' => 's', 'on' => [true]]]);
        $days = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'expire' => ['path' => 'e', 'unit' => 'days_left'], 'enabled' => ['path' => 's', 'on' => [true]]]);
        $connection = new PanelConnection('https://panel.example');

        self::assertSame(1_800_000_000, Reader::user($ms, ['u' => 'a', 'e' => 1_800_000_000_123, 's' => true], $connection)->client->expiry->deadline()?->getTimestamp());
        self::assertSame(Carbon::now()->getTimestamp() + 3 * 86400, Reader::user($days, ['u' => 'a', 'e' => 3, 's' => true], $connection)->client->expiry->deadline()?->getTimestamp());
        self::assertNull(Reader::user($days, ['u' => 'a', 'e' => '', 's' => true], $connection)->client->expiry->deadline());
    }

    public function testANumberTooLargeForItsColumnIsNoLimitNeverAnOverflow(): void
    {
        $map = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'gb'], 'expire' => ['path' => 'e', 'unit' => 'unix'], 'enabled' => ['path' => 's', 'on' => [true]], 'ip_limit' => ['path' => 'ip'], 'online' => ['path' => 'seen', 'unit' => 'unix_ms']]);
        $days = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'expire' => ['path' => 'e', 'unit' => 'days_left'], 'enabled' => ['path' => 's', 'on' => [true]]]);
        $connection = new PanelConnection('https://panel.example');

        $huge = Reader::user($map, ['u' => 'a', 's' => true, 'used' => PHP_INT_MAX, 'limit' => PHP_INT_MAX, 'e' => 1e20, 'ip' => 1e12, 'seen' => 1e30], $connection);
        self::assertSame(0, $huge->client->totalBytes, 'PHP_INT_MAX gigabytes: no limit');
        self::assertSame(0, $huge->client->downloadBytes);
        self::assertNull($huge->client->expiry->deadline(), 'past the year 9999: never');
        self::assertSame(0, $huge->client->ipLimit);
        self::assertNull($huge->client->lastOnlineAt);
        self::assertNull(Reader::user($days, ['u' => 'a', 's' => true, 'e' => 1e18], $connection)->client->expiry->deadline());

        $fine = Reader::user($map, ['u' => 'a', 's' => true, 'used' => 5, 'limit' => 30, 'e' => 1_800_000_000, 'ip' => 3], $connection);
        self::assertSame([30 * 1024 ** 3, 5, 1_800_000_000, 3], [$fine->client->totalBytes, $fine->client->downloadBytes, $fine->client->expiry->deadline()?->getTimestamp(), $fine->client->ipLimit]);
    }

    public function testTrafficIsReadInEachUnitWholeOrAFraction(): void
    {
        foreach (['bytes' => 1, 'kb' => 1024, 'mb' => 1024 ** 2, 'gb' => 1024 ** 3] as $unit => $bytes) {
            $map = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => $unit], 'limit' => ['path' => 'limit', 'unit' => $unit], 'expire' => ['path' => 'e', 'unit' => 'unix'], 'enabled' => ['path' => 's', 'on' => [true]]]);
            foreach ([[1, 0, $bytes, 0], ['1000000', 1.5, 1_000_000 * $bytes, (int) round(1.5 * $bytes)], [-1, '', 0, 0]] as [$limit, $used, $total, $down]) {
                $client = Reader::user($map, ['u' => 'a', 's' => true, 'limit' => $limit, 'used' => $used], new PanelConnection('https://panel.example'))->client;
                self::assertSame([$total, $down], [$client->totalBytes, $client->downloadBytes], "{$limit} and {$used} in {$unit}");
            }
        }
    }

    /** Days left below none are a deadline gone by, never "no end"; a user the panel calls ended ends now, or when it did. */
    public function testAnEndGoneByIsNeverNoEnd(): void
    {
        $now = Carbon::now()->getTimestamp();
        $shape = ['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'enabled' => ['path' => 's', 'on' => [true]], 'ended' => ['path' => 'over', 'values' => [true]]];
        $end = static fn(string $unit, array $user): ?int => Reader::user(self::map($shape + ['expire' => ['path' => 'e', 'unit' => $unit]]), $user + ['u' => 'a', 's' => true], new PanelConnection('https://panel.example'))->client->expiry->deadline()?->getTimestamp();

        self::assertSame($now - 2 * 86400, $end('days_left', ['e' => -2]));
        self::assertSame($now + 43200, $end('days_left', ['e' => 0.5]));
        self::assertNull($end('days_left', ['e' => 0]), 'none, as a recipe says: a panel that means "ended" says so by `ended`');
        self::assertSame($now, $end('days_left', ['e' => 0, 'over' => true]));
        self::assertSame($now, $end('unix', ['e' => $now + 86400, 'over' => true]), 'ended before its time');
        self::assertSame($now - 86400, $end('unix', ['e' => $now - 86400, 'over' => true]), 'when it did');
        self::assertSame($now + 86400, $end('unix', ['e' => $now + 86400, 'over' => false]));
    }

    public function testAUserSeenWithinTwoMinutesIsOnline(): void
    {
        $now = Carbon::now()->getTimestamp();
        $seen = static fn(string $unit, mixed $value): ?bool => Reader::user(
            self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'expire' => ['path' => 'e', 'unit' => 'unix'], 'enabled' => ['path' => 's', 'on' => [true]], 'online' => ['path' => 'seen', 'unit' => $unit]]),
            ['u' => 'a', 's' => true, 'seen' => $value],
            new PanelConnection('https://panel.example'),
        )->client->online;

        self::assertSame([true, false, false], [$seen('unix', $now - 120), $seen('unix', $now - 121), $seen('unix', 0)]);
        self::assertSame([true, false], [$seen('unix_ms', ($now - 120) * 1000), $seen('unix_ms', ($now - 121) * 1000)]);
        self::assertSame([true, false], [$seen('iso', gmdate('Y-m-d\TH:i:s\Z', $now - 120)), $seen('iso', gmdate('Y-m-d\TH:i:s\Z', $now - 121))]);
        self::assertSame([true, false], [$seen('bool', 'true'), $seen('bool', 0)]);
    }

    public function testTheServersOwnLinksAddressTakesTheLinksLastPart(): void
    {
        $map = self::map(['root' => '', 'many' => false, 'name' => 'u', 'used' => ['path' => 'used', 'unit' => 'bytes'], 'limit' => ['path' => 'limit', 'unit' => 'bytes'], 'expire' => ['path' => 'e', 'unit' => 'unix'], 'enabled' => ['path' => 's', 'on' => [true]], 'link' => ['path' => 'sub']]);
        $user = Reader::user($map, ['u' => 'a', 's' => true, 'sub' => 'https://panel.example/sub/tok123'], new PanelConnection('https://panel.example', subscriptionUrl: 'https://cdn.example/s'));

        self::assertSame('https://cdn.example/s/tok123', $user->client->subscriptionUrl);
    }

    public function testConfigsAreAListOrLinesOrBase64OfLines(): void
    {
        self::assertSame(['vless://a@h.example:443#x'], Reader::configs("vless://a@h.example:443#x\n# a note\n"));
        self::assertSame(['vless://a@h.example:443#x', 'ss://Y2hhY2hhMjA@h.example:8388#y'], Reader::configs(base64_encode("vless://a@h.example:443#x\nss://Y2hhY2hhMjA@h.example:8388#y")));
        self::assertSame([], Reader::configs(null));
    }

    public function testAMatchIsAStatusOrWordsAtAPathInAnyCase(): void
    {
        $problems = new Problems();
        $status = AnswerMatch::read(['status' => [404]], 'm', $problems);
        $words = AnswerMatch::read(['path' => 'detail', 'contains' => 'Not Found'], 'm', $problems);
        $text = AnswerMatch::read(['path' => '', 'contains' => 'no such user'], 'm', $problems);
        self::assertFalse($problems->any());
        self::assertNotNull($status);
        self::assertNotNull($words);
        self::assertNotNull($text);

        self::assertTrue($status->matches(self::answer(404, '{"detail": "x"}')));
        self::assertFalse($status->matches(self::answer(200, '{"detail": "x"}')));
        self::assertTrue($words->matches(self::answer(200, '{"success": false, "detail": "user not found"}')), 'a success that says it');
        self::assertFalse($words->matches(self::answer(200, '{"username": "not found"}')));
        self::assertTrue($text->matches(self::answer(400, 'Error: No such user')), 'the text of an answer that is no JSON');
    }

    /** @param array<string, mixed> $raw */
    private static function map(array $raw): UserMap
    {
        $problems = new Problems();
        $map = UserMap::read($raw, $problems);
        self::assertSame([], $problems->all());
        self::assertNotNull($map);

        return $map;
    }

    private static function answer(int $status, string $body): Answer
    {
        return Answer::of(new Response($status, [], $body));
    }
}
