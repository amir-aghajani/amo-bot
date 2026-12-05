<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedTest;
use App\Modules\Imports\Records\ImportedTestUse;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Support\LocalTime;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;

/**
 * The test usage stage, after the services: the tests a customer had spent of their quota in the other bot, each a
 * `test_accounts` row of theirs — what TestAccounts::admit() counts against `test.per_user` —, so one who had used theirs
 * gets none afresh here and one with tests left keeps as many (while the shop's allowance is the other bot's). Each row is
 * an issued test, on the day it was taken, its panel's server, its terms and — while it lives — its service; one the
 * other bot kept no trace of at the end of the day before yesterday (the shop's clock), as is one taken later: the
 * shop's cap a day (`test.daily_limit`) counts today's tests, and the daily report still to come yesterday's
 * (DailyReport::sendIfDue()) — only those the shop gives itself. A customer's rows and their link are written together,
 * once.
 */
final class TestUsageWriter
{
    private const KIND = 'test_usage';

    /** The most tests a customer may be allowed here (TestAccountSettings' `test.per_user`): more spent would never count. */
    private const MOST = 100;

    public function __construct(
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedTestUse $use): void
    {
        if ($use->reseller !== null && !$run->choices->on('resellers')) {
            $run->skipped(self::KIND, $use->key, ProblemReason::Reseller);

            return;
        }
        if ($run->broughtBefore(Links::TEST_USE, self::KIND, $use->key, TestAccount::class)) {
            return;
        }
        $user = $this->links->customer($run->import, $use->customerKey);
        if ($user === null) {
            // A customer brought and deleted by the owner since takes their tests with them (brought once).
            $run->skipped(self::KIND, $use->key, $this->links->brought($run->import, Links::CUSTOMER, $use->customerKey) ? ProblemReason::Removed : ProblemReason::NoCustomer);

            return;
        }

        // The last second of the day before yesterday on the shop's clock: a day back by the calendar, never 24 hours.
        $latest = LocalTime::midnight(LocalTime::midnight()->subSecond())->subSecond();
        $rows = [];
        for ($i = 0; $i < min($use->used, self::MOST); $i++) {
            $rows[] = $this->row($run, $user, $use->tests[$i] ?? null, $latest);
        }
        // The oldest first, as the shop numbers the tests it gives.
        usort($rows, static fn(array $a, array $b): int => $a['created_at'] <=> $b['created_at']);
        $this->db->transaction(function () use ($run, $use, $rows): void {
            $last = null;
            foreach ($rows as $row) {
                $last = (new TestAccount())->forceFill($row);
                $last->save();
            }
            $this->links->add($run->import, Links::TEST_USE, $use->key, $last?->id);
        });
        $run->created(self::KIND);
    }

    /**
     * A spent test as the shop keeps one it gave: issued on its day — never after the day before yesterday (`$latest`) —,
     * its panel's server, its terms, and its service while it lives (the one the import brought for this customer).
     *
     * @return array<string, mixed>
     */
    private function row(Run $run, int $user, ?ImportedTest $test, Carbon $latest): array
    {
        $at = $test?->takenAt === null ? $latest : Carbon::instance($test->takenAt)->min($latest);
        $server = $test?->panelKey === null ? null : $run->server($test->panelKey);
        $service = $test?->serviceKey === null ? null : $this->links->row($run->import, Links::SERVICE, $test->serviceKey, Subscription::class);

        return [
            'user_id' => $user,
            'server_id' => $server?->id,
            'subscription_id' => $service !== null && Subscription::query()->whereKey($service)->where('user_id', $user)->exists() ? $service : null,
            'traffic_bytes' => max(0, $test->trafficBytes ?? 0),
            'duration_hours' => max(0, $test->durationHours ?? 0),
            'on_hold' => $test->onHold ?? false,
            'issued_at' => $at,
            'created_at' => $at,
        ];
    }
}
