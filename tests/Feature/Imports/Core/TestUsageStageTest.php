<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Core\Security\Encrypter;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Links;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Records\ImportedTest;
use App\Modules\Imports\Records\ImportedTestUse;
use App\Modules\Imports\Writers\Run;
use App\Modules\Imports\Writers\TestUsageWriter;
use App\Modules\Subscriptions\Enums\TestRefusal;
use App\Modules\Subscriptions\Exceptions\TestAccountRefusedException;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Telegram\Reports\DailyReport;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;

/**
 * The test usage stage: each test a customer spent of the other bot's allowance a test of theirs here — on its day, never
 * today, on its panel's server, with its terms and its service while it is theirs —, all of a customer's at once and
 * once; a reseller bot's customer's only when chosen, a customer who did not come none.
 */
final class TestUsageStageTest extends ImportTestCase
{
    private const MB = 1048576;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-13 12:00:00');
    }

    public function testEachSpentTestIsATestOfTheCustomersOnItsDayItsServerAndItsService(): void
    {
        $server = $this->fakeServer();
        $plan = $this->plan([], $server);
        $ali = $this->customer(['telegram_id' => 1001]);
        $sara = $this->customer(['telegram_id' => 1002]);
        $import = $this->reviewed();
        $this->brought($import, ['ali' => $ali, 'sara' => $sara]);
        $links = $this->service(Links::class);
        $links->add($import, Links::SERVICE, 'inv-ali', $this->subscription($ali, $plan, $server, 'ali_test')->id);
        $links->add($import, Links::SERVICE, 'inv-sara', $this->subscription($sara, $plan, $server, 'sara_test')->id);
        $run = $this->runOf($import, ['panels' => ['p-de' => ['action' => Choices::SERVER, 'server_id' => $server->id]]]);

        $this->write($run, new ImportedTestUse('u1', 'ali', 3, [
            new ImportedTest(new \DateTimeImmutable('2026-11-13 09:00:00'), 'p-gone', 'inv-sara', 50 * self::MB, 1, false),
            new ImportedTest(new \DateTimeImmutable('2026-11-01 08:00:00'), 'p-de', 'inv-ali', 100 * self::MB, 24, true),
        ]));

        $latest = LocalTime::midnight(LocalTime::midnight()->subSecond())->subSecond()->utc()->format('Y-m-d H:i:s');
        self::assertSame([
            // [customer, server, service, traffic, hours, on hold, issued]
            [1001, $server->id, 'ali_test', 100 * self::MB, 24, true, '2026-11-01 08:00:00'],
            [1001, null, null, 50 * self::MB, 1, false, $latest],
            [1001, null, null, 0, 0, false, $latest],
        ], $this->tests(), 'the oldest first; one taken today at the end of the day before yesterday (the shop\'s cap a day and the daily report still to come count its own); a panel that did not come no server; another\'s service none; one the bot kept no trace of there too');
        self::assertSame(['created' => 1], $run->counts()['test_usage']);
        self::assertSame(0, $this->service(DailyReport::class)->figures(Carbon::now()->subDay())->tests, 'the daily report still to come — yesterday\'s — counts none of them');
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 3, 'test_period_days' => 0, 'test_daily_limit' => 1, 'test_newcomers_only' => false, 'test_cleanup' => true, 'test_cleanup_hours' => 24, 'test_unused_days' => 7]);
        self::assertSame(TestRefusal::Used, $this->refusal($ali), 'all three of the shop\'s allowance spent');
        self::assertSame(TestRefusal::NoServer, $this->refusal($sara), 'the shop\'s cap a day (1) not reached: none of them is today\'s');

        $again = $this->runOf($import, []);
        $this->write($again, new ImportedTestUse('u1', 'ali', 3));
        self::assertCount(3, $this->tests(), 'once');
        self::assertSame(['linked' => 1], $again->counts()['test_usage']);
    }

    public function testTheDayBeforeYesterdayIsCountedByTheCalendarAcrossAClockChange(): void
    {
        // Europe/Berlin falls back on 2026-10-25 (03:00 CEST to 02:00 CET): that day has 25 hours. Now: the 26th, noon.
        LocalTime::use('Europe/Berlin');
        Carbon::setTestNow(Carbon::parse('2026-10-26 12:00:00', 'Europe/Berlin'));
        $ali = $this->customer(['telegram_id' => 1001]);
        $import = $this->reviewed();
        $this->brought($import, ['ali' => $ali]);

        $this->write($this->runOf($import, []), new ImportedTestUse('u1', 'ali', 1, [new ImportedTest(new \DateTimeImmutable('2026-10-26 09:00:00'))]));

        self::assertSame(['2026-10-24 23:59:59'], TestAccount::query()->get()->map(static fn(TestAccount $test): string => (string) $test->created_at?->setTimezone('Europe/Berlin')->format('Y-m-d H:i:s'))->all(), 'the last second of the 24th on the shop\'s clock, not 24 hours before the 26th began');
        self::assertSame(0, $this->service(DailyReport::class)->figures(Carbon::parse('2026-10-25 12:00:00', 'Europe/Berlin'))->tests, 'the daily report still to come — the 25th\'s — counts none of them');
    }

    public function testNoCustomerSpendsMoreThanTheMostAShopAllows(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        $import = $this->reviewed();
        $this->brought($import, ['ali' => $ali]);

        $this->write($this->runOf($import, []), new ImportedTestUse('u1', 'ali', 250));

        self::assertSame(100, TestAccount::query()->where('user_id', $ali->id)->count(), 'test.per_user is at most 100: more would never count');
    }

    public function testATestOfADayAheadOrOfTermsBelowZeroStillCountsAsOne(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        $import = $this->reviewed();
        $this->brought($import, ['ali' => $ali]);

        $this->write($this->runOf($import, []), new ImportedTestUse('u1', 'ali', 2, [
            new ImportedTest(new \DateTimeImmutable('2095-01-01 00:00:00'), null, null, -5, -1),
            new ImportedTest(new \DateTimeImmutable('@1')),
        ]));

        self::assertSame([
            [1001, null, null, 0, 0, false, '1970-01-01 00:00:01'],
            [1001, null, null, 0, 0, false, '2026-11-11 20:29:59'],
        ], $this->tests(), 'the last second of the day before yesterday on the shop\'s clock: no test of a day to come, which every day\'s cap would meet; none lost');
    }

    public function testAResellerBotsCustomerOnlyWhenChosenAndACustomerWhoDidNotComeNone(): void
    {
        $ali = $this->customer(['telegram_id' => 1001]);
        $gone = $this->customer(['telegram_id' => 1002]);
        $import = $this->reviewed();
        $this->brought($import, ['ali' => $ali, 'gone' => $gone]);
        User::query()->whereKey($gone->id)->delete();
        $run = $this->runOf($import, []);

        $this->write($run, new ImportedTestUse('u1', 'ali', 1, reseller: '@agent_shop_bot'));
        $this->write($run, new ImportedTestUse('u2', 'gone', 1));
        $this->write($run, new ImportedTestUse('u3', 'never', 1));

        self::assertSame([], $this->tests());
        self::assertSame(['skipped' => 3], $run->counts()['test_usage']);
        self::assertSame(['reseller' => 1, 'removed' => 1], $run->counts()['reasons']);
        self::assertSame([['u3', 'no_customer']], array_map(static fn(array $row): array => [$row['source_key'], $row['reason']], $run->problems()));

        $chosen = $this->runOf($import, ['resellers' => true]);
        $this->write($chosen, new ImportedTestUse('u1', 'ali', 1, reseller: '@agent_shop_bot'));
        self::assertCount(1, $this->tests());
    }

    /** Why the shop gives the customer no test now. */
    private function refusal(User $user): ?TestRefusal
    {
        try {
            $this->service(TestAccounts::class)->offer($user);
        } catch (TestAccountRefusedException $e) {
            return $e->reason;
        }

        return null;
    }

    /** @param array<string, User> $customers The import's customers by their keys */
    private function brought(Import $import, array $customers): void
    {
        foreach ($customers as $key => $user) {
            $this->service(Links::class)->add($import, Links::CUSTOMER, $key, $user->id);
        }
    }

    /** @param array<string, mixed> $choices */
    private function runOf(Import $import, array $choices): Run
    {
        return new Run($import, Choices::of($choices), 'ربات آزمایشی', $this->service(Links::class), $this->service(Encrypter::class));
    }

    private function write(Run $run, ImportedTestUse $use): void
    {
        $this->service(TestUsageWriter::class)->write($run, $use);
    }

    /** @return list<array{int|null, int|null, string|null, int, int, bool, string|null}> The shop's tests, in order */
    private function tests(): array
    {
        return array_values(TestAccount::query()->with(['user', 'subscription'])->orderBy('id')->get()->map(static fn(TestAccount $test): array => [
            $test->user->telegram_id,
            $test->server_id,
            $test->subscription?->remote_name,
            (int) $test->traffic_bytes,
            (int) $test->duration_hours,
            (bool) $test->on_hold,
            $test->created_at?->utc()->format('Y-m-d H:i:s'),
        ])->all());
    }
}
