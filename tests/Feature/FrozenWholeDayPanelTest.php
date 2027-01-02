<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Budget;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Subscriptions\Tasks\ServerFreezesTask;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;

/**
 * «توقف سرویس‌ها» on a panel that keeps an end as a day (Hiddify, Eylandoo, X-Panel): after a freeze of some days and hours
 * it rounds the end up, so the service's dates move on by more than it stood still (Subscription::roundedUp()). What the
 * shop kept of it before the freeze is still found by those dates.
 */
final class FrozenWholeDayPanelTest extends DatabaseTestCase
{
    use MeteredServices;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 00:05:00');
        // One run works it through, however slow the machine.
        Budget::setTestNow(microtime(true));
        $this->telegram();
        $this->ali = $this->customer(['telegram_id' => 1001]);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, wholeDays: true, switches: true);
    }

    public function testTheDatesMovedOnByTheRoundingToo(): void
    {
        $service = $this->service1(['expires_at' => '2026-12-03 00:00:00']);
        [$before, $after] = [Carbon::parse('2026-12-01 08:00:00'), Carbon::parse('2026-12-06 20:00:00')];

        $this->standStill('2026-12-01 14:00:00', '2026-12-06 16:00:00');

        self::assertSame('2026-12-09 00:00:00', self::endOf($service), 'a day and ten hours left: to the end of that day');
        self::assertSame(6 * 86400, $service->frozenSeconds($before), 'five days and two hours, and twenty-two hours of rounding');
        self::assertSame(6 * 86400 - 2 * 3600, $service->frozenSeconds(Carbon::parse('2026-12-01 16:00:00')), 'of one while it stood still, what was to come');
        self::assertSame(0, $service->frozenSeconds($after));
        $moments = array_map(static fn(string $date): string => $service->momentOf(Carbon::parse($date))->toDateTimeString(), ['2026-12-07 01:00:00', '2026-12-09 00:00:00']);
        self::assertSame(['2026-12-01 01:00:00', '2026-12-09 00:00:00'], $moments, 'one the freeze moved on came before it, one still to come is itself');

        // A second freeze goes beside the first.
        $this->standStill('2026-12-07 10:00:00', '2026-12-08 10:00:00');
        self::assertSame(['2026-12-10 00:00:00', 7 * 86400, 86400], [self::endOf($service), $service->frozenSeconds($before), $service->frozenSeconds($after)]);
    }

    public function testARefundedAutomaticRenewalIsNotMadeAgain(): void
    {
        $service = $this->service1(['auto_renew' => true, 'expires_at' => '2026-12-03 00:00:00']);
        $this->wallet($this->ali, '1000000');
        $this->service(AutoRenewTask::class)->run();
        Carbon::setTestNow('2026-12-01 02:00:00');
        $this->service(PaymentActions::class)->refund(Payment::query()->where('order_id', Order::query()->sole()->id)->firstOrFail(), $this->panelActor(), null);
        $balance = $this->ali->balance();

        $this->standStill('2026-12-01 14:00:00', '2026-12-06 16:00:00');
        $this->until((string) $service->refresh()->expires_at, AutoRenewTask::class);

        self::assertSame([1, $balance], [Order::query()->count(), $this->ali->balance()], 'renewed once for this deadline');
    }

    public function testAShortWalletIsToldOfOnce(): void
    {
        $service = $this->service1(['auto_renew' => true, 'expires_at' => '2026-12-03 00:00:00']);
        $this->service(AutoRenewTask::class)->run();
        $told = $service->refresh()->renewal_notified_at;
        self::assertNotNull($told);

        $this->standStill('2026-12-01 14:00:00', '2026-12-06 16:00:00');
        $this->until((string) $service->refresh()->expires_at, AutoRenewTask::class);

        self::assertEquals($told, $service->refresh()->renewal_notified_at);
    }

    /** The renewal before was made a day earlier in the term: it is another deadline's, and this one is renewed. */
    public function testADailyServiceIsRenewedForItsNextDeadline(): void
    {
        $this->botSettings('auto_renew', ['auto_renew_days' => 1]);
        $this->plan->update(['duration_hours' => 24]);
        $service = $this->service1(['auto_renew' => true, 'duration_hours' => 24, 'expires_at' => '2026-12-02 00:00:00']);
        $this->wallet($this->ali, '1000000');
        $this->service(AutoRenewTask::class)->run();
        self::assertSame('2026-12-03 00:00:00', self::endOf($service));

        $this->standStill('2026-12-01 23:00:00', '2026-12-06 23:00:00');
        self::assertSame('2026-12-08 00:00:00', self::endOf($service));
        $this->until('2026-12-07 01:00:00', AutoRenewTask::class);

        self::assertSame([2, '2026-12-09 00:00:00'], [Order::query()->count(), self::endOf($service)]);
    }

    public function testAPeriodBegunInTwoTriesStartsItsTrafficOnce(): void
    {
        $gigabyte = Traffic::GIGABYTE;
        $service = $this->service1([
            'expires_at' => '2026-12-31 00:00:00', 'period_ends_at' => '2026-12-01 00:00:00', 'traffic_limit_bytes' => 60 * $gigabyte,
            'next_period_bytes' => 30 * $gigabyte, 'download_bytes' => 20 * $gigabyte,
        ]);
        // The panel empties its counters, and refuses the rest.
        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        $this->service(NextPeriodTask::class)->run();
        FakeProvider::$refusing = [];
        $this->clientUsed($service, 12 * $gigabyte);

        $this->standStill('2026-12-01 14:00:00', '2026-12-06 16:00:00');
        $this->until('2026-12-07 03:00:00', NextPeriodTask::class);

        self::assertSame([['ali_1'], null, 18 * $gigabyte], [FakeProvider::$trafficReset, $service->refresh()->period_ends_at, $service->remainingBytes()]);
    }

    /** @param array<string, mixed> $overrides */
    private function service1(array $overrides): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1', $overrides + ['starts_at' => '2026-11-03 00:00:00']));
    }

    private static function endOf(Subscription $service): ?string
    {
        return $service->refresh()->expires_at?->toDateTimeString();
    }

    /** Its server's services frozen at `$from`, and let run again at `$to`. */
    private function standStill(string $from, string $to): void
    {
        $freezes = $this->service(ServerFreezes::class);
        Carbon::setTestNow($from);
        $freezes->freeze($this->server->refresh(), ['notify' => false], $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();
        Carbon::setTestNow($to);
        $freezes->unfreeze($this->server->refresh(), $this->panelActor());
        $this->service(ServerFreezesTask::class)->run();
    }

    /** @param class-string<AutoRenewTask|NextPeriodTask> $task Run every half hour until `$end` */
    private function until(string $end, string $task): void
    {
        while (now()->lt($end)) {
            Carbon::setTestNow(now()->addMinutes(30));
            $this->service($task)->run();
        }
    }
}
