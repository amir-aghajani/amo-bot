<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\MoveStep;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Support\Deadlocks;

/**
 * A renewal counts the period in use and the one it buys (ProvisioningService::renew(), renewed()): a renewal ahead —
 * delivered, its period not begun — is replaced by the next one, taken back as its refund would take it back, its money
 * kept by the shop; a reset of the time or of the traffic replaces it too. Never one its checkout did not show: then
 * nothing is renewed and the payment goes to the wallet. The preview works it out as the delivery does, the window opens
 * on the period in use, and automatic renewal never replaces a paid renewal.
 */
final class RenewalReplaceTest extends BotTestCase
{
    use Deadlocks;

    private User $ali;
    private Server $server;
    /** 120,000 Toman for 30 days and 30 GB. */
    private Plan $month;
    /** 60,000 Toman for 15 days and 15 GB. */
    private Plan $half;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->month = $this->plan(['name' => 'یک‌ماهه'], $this->server);
        $this->half = $this->plan(['name' => 'پانزده‌روزه', 'price' => '60000.00', 'duration_hours' => 360, 'traffic_gb' => 15], $this->server);
    }

    public function testAmirsExampleARunningPeriodOfThirtyDaysRenewedForThirtyThenForFifteenRunsFortyFiveByEitherMethod(): void
    {
        foreach ([RenewalMethod::Extend, RenewalMethod::ResetTraffic] as $i => $method) {
            Carbon::setTestNow('2026-10-10 12:00:00');
            // Thirty days left of thirty, and 10 GB of 30 used.
            $service = $this->newService('ali_' . $i, ['download_bytes' => 10 * Traffic::GIGABYTE]);
            $first = $this->renewOn($service, $this->month, $method);
            self::assertSame(['2026-12-09 12:00:00', '2026-11-09 12:00:00'], [self::at($service->expires_at), self::at($service->period_ends_at)], "{$method->value}: sixty days, the second thirty queued");
            self::assertSame([$first->id], CustomerRenewal::ahead($service)->modelKeys(), "{$method->value}: ahead of the period in use");

            $balance = $this->ali->balance();
            $second = $this->renewOn($service, $this->half, $method);

            self::assertSame(['2026-11-24 12:00:00', '2026-11-09 12:00:00', 720 + 360], [self::at($service->expires_at), self::at($service->period_ends_at), $service->duration_hours], "{$method->value}: the period in use and the fifteen days bought — forty-five");
            $first->refresh();
            self::assertSame([$second->id, true, OrderStatus::Fulfilled], [$first->replaced_by, $first->taken_back_at !== null, $first->status], "{$method->value}: the thirty days ahead replaced, taken back, its order standing");
            self::assertSame(PaymentStatus::Paid, $first->payments()->sole()->status, "{$method->value}: its money kept by the shop");
            self::assertSame($balance, $this->ali->balance(), "{$method->value}: nothing back to the wallet");
            self::assertSame([$second->id], CustomerRenewal::ahead($service)->modelKeys(), "{$method->value}: the fifteen days ahead now");
        }

        // By extension the traffic left is queued behind the period in use; by a reset of the traffic it is counted afresh.
        $extended = Subscription::query()->where('remote_name', 'ali_0')->sole();
        self::assertSame([45 * Traffic::GIGABYTE, 15 * Traffic::GIGABYTE], [$extended->traffic_limit_bytes, $extended->next_period_bytes], 'the 30 GB of the period in use and the 15 bought, those queued');
        $reset = Subscription::query()->where('remote_name', 'ali_1')->sole();
        self::assertSame([15 * Traffic::GIGABYTE, 0], [$reset->traffic_limit_bytes, $reset->usedBytes()], 'the 15 GB bought, counted afresh');
    }

    public function testAmirsExampleAServiceWaitingForItsFirstConnectionByEitherMethod(): void
    {
        foreach ([RenewalMethod::Extend, RenewalMethod::ResetTraffic] as $i => $method) {
            $service = $this->newService('ali_' . $i, ['starts_at' => null, 'expires_at' => null]);
            $first = $this->renewOn($service, $this->month, $method);
            self::assertSame([null, 1440, [$first->id]], [$service->expires_at, $service->duration_hours, CustomerRenewal::ahead($service)->modelKeys()], "{$method->value}: its first term is the period in use, the renewal ahead of it");

            $second = $this->renewOn($service, $this->half, $method);

            self::assertSame([null, 720 + 360], [$service->expires_at, $service->duration_hours], "{$method->value}: forty-five days, still waiting");
            self::assertSame($second->id, $first->refresh()->replaced_by);
        }
    }

    public function testARenewalWhosePeriodBeganOrWhoseTermStartedIsInUseNotAhead(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        // The period in use over (NextPeriodTask yet to run): the first renewal's period is the one in use.
        Carbon::setTestNow('2026-11-10 12:00:00');
        $second = $this->renewOn($service, $this->half);
        self::assertSame([null, [$second->id]], [$first->refresh()->replaced_by, CustomerRenewal::ahead($service)->modelKeys()], 'the first in use, the second ahead of it');
        $third = $this->renewOn($service, $this->half);
        self::assertSame([null, $third->id], [$first->refresh()->replaced_by, $second->refresh()->replaced_by]);

        // Waiting for its first connection: a renewal that started its term afresh is its period in use.
        $waiting = $this->newService('ali_2', ['starts_at' => null, 'expires_at' => null]);
        $reset = $this->renewOn($waiting, $this->month, RenewalMethod::ResetTime);
        $extension = $this->renewOn($waiting, $this->half);
        self::assertSame([null, [$extension->id], 720 + 360], [$reset->refresh()->replaced_by, CustomerRenewal::ahead($waiting)->modelKeys(), $waiting->duration_hours]);
    }

    public function testAResetOfTheTimeReplacesTheRenewalAheadExplicitly(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);

        $reset = $this->renewOn($service, $this->half, RenewalMethod::ResetTime);

        self::assertSame(['2026-10-25 12:00:00', null], [self::at($service->expires_at), $service->period_ends_at], 'fifteen days from now, nothing queued');
        self::assertSame([$reset->id, true], [$first->refresh()->replaced_by, $first->taken_back_at !== null], 'the ledger says what it dropped');
        self::assertSame(360 - 720, $reset->refresh()->given_hours, 'it replaced the thirty days of the period in use — not the sixty with the one ahead');
    }

    public function testTheTrafficTheRenewalAheadGaveAndTheCustomerUsedLeavesThePeriodInUseOutOfTraffic(): void
    {
        // 50 GB for 30 days; renewed with 100 GB (the traffic left not carried: queued behind the period in use); 80 GB
        // used — 30 of the 100 —; renewed again with 10 GB onto a plan of 10 days.
        $fifty = $this->plan(['name' => 'پنجاه', 'traffic_gb' => 50], $this->server);
        $hundred = $this->plan(['name' => 'صد', 'traffic_gb' => 100], $this->server);
        $ten = $this->plan(['name' => 'ده', 'price' => '20000.00', 'duration_hours' => 240, 'traffic_gb' => 10], $this->server);
        $service = $this->buy($this->ali, $fifty, $this->server)->subscription ?? self::fail('No service delivered.');
        $this->running($service);
        Carbon::setTestNow('2026-10-11 12:00:00');
        $big = $this->renewOn($service, $hundred);
        self::assertSame([150 * Traffic::GIGABYTE, 100 * Traffic::GIGABYTE], [$service->traffic_limit_bytes, $service->next_period_bytes]);
        Carbon::setTestNow('2026-10-20 12:00:00');
        $service->forceFill(['download_bytes' => 80 * Traffic::GIGABYTE])->save();
        $this->mirrored($service);

        $preview = $this->service(CustomerRenewal::class)->preview($service->refresh(), $ten->id) ?? self::fail('No preview.');
        self::assertSame([$big->id], $preview->replaces->ids());
        self::assertSame([720, 100 * Traffic::GIGABYTE], [$preview->replaces->hours, $preview->replaces->takenBytes()], 'what the warning says goes');
        $small = $this->renewOn($service, $ten);

        $shown = [$preview->after->traffic_limit_bytes, self::at($preview->after->expires_at), $preview->after->period_ends_at, $preview->after->next_period_bytes, $preview->after->ip_limit];
        self::assertSame([90 * Traffic::GIGABYTE, '2026-11-19 12:00:00', null, null, 1], $shown, 'its 50 GB spent, the 10 GB bought go on top at once; ten days after the period in use');
        self::assertSame($shown, [$service->traffic_limit_bytes, self::at($service->expires_at), $service->period_ends_at, $service->next_period_bytes, $service->ip_limit], 'delivered as previewed');
        self::assertSame([SubscriptionStatus::Active, 10 * Traffic::GIGABYTE], [$service->status, $service->remainingBytes()], 'running on the 10 GB bought');
        self::assertSame([$small->id, $fifty->id, $ten->id], [$big->refresh()->replaced_by, $small->refresh()->plan_was, $service->plan_id], 'the hundred replaced: the plan it gave back to fifty, then ten');

        // A prorated refund counts the 10 GB as the new renewal's, all of it left.
        $counted = array_column(array_map(static fn(array $row): array => [$row['order']->id, $row['bytes_left']], $this->service(RefundQuotes::class)->quote($service)->orders), 1, 0);
        self::assertSame(10 * Traffic::GIGABYTE, $counted[$small->id] ?? null);
    }

    public function testDaysAndTrafficGivenBetweenStayWithThePeriodInUse(): void
    {
        $service = $this->newService('ali_1');
        $this->extrasOnSale();
        $first = $this->renewOn($service, $this->month);
        $this->paidExtra($service, ExtraKind::Time, 3, '3000');
        $this->service(ProvisioningService::class)->grant($service, 2, 0);
        $this->paidExtra($service, ExtraKind::Traffic, 10, '18000');
        $service->refresh();
        self::assertSame(['2026-12-14 12:00:00', '2026-11-14 12:00:00'], [self::at($service->expires_at), self::at($service->period_ends_at)], 'the days moved both');
        $queued = $service->period_ends_at;

        $preview = $this->service(CustomerRenewal::class)->preview($service, $this->half->id) ?? self::fail('No preview.');
        $this->renewOn($service, $this->half);

        // The oracle: with the renewal ahead taken off, the deadline is the queued period's end — days given included.
        self::assertSame([self::at($queued?->copy()->addDays(15)), self::at($queued)], [self::at($service->expires_at), self::at($service->period_ends_at)]);
        self::assertSame(self::at($service->expires_at), self::at($preview->after->expires_at));
        self::assertSame([55 * Traffic::GIGABYTE, 25 * Traffic::GIGABYTE], [$service->traffic_limit_bytes, $service->next_period_bytes], 'the 10 GB bought stay, the 30 GB ahead go; the 15 bought and the 10 queued');
        self::assertSame($first->id, Order::query()->whereNotNull('replaced_by')->sole()->id, 'only the renewal ahead replaced');
    }

    public function testARenewalAheadItsCheckoutDidNotShowLandsItsPaymentInTheWalletAndDropsNothing(): void
    {
        $service = $this->newService('ali_1');
        $orders = $this->service(OrderService::class);
        // Two checkouts open at once: the second drawn while nothing was ahead.
        $this->service(WalletService::class)->credit($this->ali, $this->half->price, 'test');
        $late = $orders->openRenewal($this->ali, $service, $this->half, RenewalMethod::Extend);
        $first = $this->renewOn($service, $this->month);
        $before = [self::at($service->expires_at), $service->traffic_limit_bytes, $service->next_period_bytes];
        $this->telegram()->reset();

        $this->service(PaymentService::class)->createForOrder($late, $this->walletMethod());

        self::assertSame([OrderStatus::Cancelled, RenewalAheadUnseenException::REASON], [$late->refresh()->status, $late->notes]);
        $payment = $late->payments()->sole();
        self::assertSame([PaymentStatus::Paid, true], [$payment->status, $payment->wentToWallet()], 'paid, and gone to the wallet: nothing of the order');
        self::assertSame('60000.00', $this->ali->balance(), 'its price back');
        self::assertSame($before, [self::at($service->refresh()->expires_at), $service->traffic_limit_bytes, $service->next_period_bytes], 'nothing renewed');
        self::assertSame([null, null], [$first->refresh()->replaced_by, $first->taken_back_at], 'nothing replaced');
        self::assertSame([self::text(BotText::RenewalNotDelivered, ['client' => 'ali_1', 'order' => $late->id])], $this->said(), 'and the customer told');

        // Shown it, the next one replaces it.
        $this->renewOn($service, $this->half);
        self::assertNotNull($first->refresh()->replaced_by);
    }

    public function testADeliveryResumedAfterItsPanelTookTheChangeRecordsItAsKept(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $late = $this->paying($service, $this->half, [$first->id]);
        // The panel takes the change; the transaction that would record it never commits (the database went away).
        try {
            $this->whileListening('eloquent.saving: ' . Order::class, static function (Order $saved): void {
                if ($saved->isDirty('replaced_by') && $saved->replaced_by !== null) {
                    throw new \RuntimeException('the database went away');
                }
            }, fn() => $this->service(PaymentService::class)->createForOrder($late, $this->walletMethod()));
        } catch (\RuntimeException) {
        }
        self::assertSame([OrderStatus::Failed, '2026-11-24 12:00:00', null], [$late->refresh()->status, FakeProvider::$clients[$this->server->id]['ali_1']->expiry->deadline()?->format('Y-m-d H:i:s'), $first->refresh()->replaced_by], 'on the panel, not recorded');
        self::assertSame([$first->id], $late->sending['replaces'] ?? null, 'kept before the panel was asked');

        $this->service(PaymentActions::class)->retry($late->payments()->firstOrFail());

        self::assertSame(OrderStatus::Fulfilled, $late->refresh()->status, (string) $late->notes);
        self::assertSame(['2026-11-24 12:00:00', '2026-11-09 12:00:00'], [self::at($service->refresh()->expires_at), self::at($service->period_ends_at)], 'recorded as kept: the thirty days ahead dropped once');
        self::assertSame([$late->id, null], [$first->refresh()->replaced_by, $late->sending]);
        self::assertSame(2, count(array_keys(FakeProvider::updatedNames(), 'ali_1')), 'the panel not asked again: the first renewal and this one, once');
    }

    public function testAChangeOfTheServiceSettlesARenewalItsPanelTookFirst(): void
    {
        $this->extrasOnSale();
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $late = $this->halfApplied($service, $this->half, [$first->id]);
        $this->telegram()->reset();

        // Three days bought before support retries it.
        $this->paidExtra($service, ExtraKind::Time, 3, '3000');

        self::assertSame([OrderStatus::Fulfilled, null, $late->id], [$late->refresh()->status, $late->sending, $first->refresh()->replaced_by], 'recorded first, as its retry would have');
        self::assertSame(['2026-11-27 12:00:00', '2026-11-12 12:00:00'], [self::at($service->refresh()->expires_at), self::at($service->period_ends_at)], 'the fifteen days after the period in use, the three on the period in use');
        self::assertStringContainsString('ali_1', implode("\n", $this->said()), 'its customer told, as a retry tells them');
    }

    public function testAChangeWaitsWhileAnUnrecordedRenewalMayStillBeDelivered(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $late = $this->halfApplied($service, $this->half, [$first->id]);
        // Its process may still be at it: processing, touched just now.
        $late->forceFill(['status' => OrderStatus::Processing])->save();

        try {
            $this->service(ProvisioningService::class)->grant($service, 2, 0);
            self::fail('The grant went through.');
        } catch (ServiceBusyException) {
        }
        self::assertSame(['2026-11-24 12:00:00', OrderStatus::Processing], [FakeProvider::$clients[$this->server->id]['ali_1']->expiry->deadline()?->format('Y-m-d H:i:s'), $late->refresh()->status], 'the panel as the renewal left it');
    }

    public function testReadsKeepTheQueuedPeriodWhileARenewalIsUnrecordedAndTheBoundaryTaskSettlesIt(): void
    {
        $service = $this->newService('ali_1', ['download_bytes' => 5 * Traffic::GIGABYTE]);
        $first = $this->renewOn($service, $this->month);
        $late = $this->halfApplied($service, $this->half, [$first->id]);

        $this->service(ProvisioningService::class)->inspect($service);
        self::assertSame(['2026-11-24 12:00:00', '2026-11-09 12:00:00'], [self::at($service->refresh()->expires_at), self::at($service->period_ends_at)], 'the deadline the panel has; the queued period where it is');
        Carbon::setTestNow('2026-10-26 12:00:00');
        $this->service(ProvisioningService::class)->startNextPeriod($service);

        self::assertSame([OrderStatus::Fulfilled, $late->id], [$late->refresh()->status, $first->refresh()->replaced_by]);
        self::assertSame(['2026-11-24 12:00:00', '2026-11-09 12:00:00', 25 * Traffic::GIGABYTE + 15 * Traffic::GIGABYTE], [self::at($service->refresh()->expires_at), self::at($service->period_ends_at), $service->remainingBytes()], 'its period still ahead: nothing began early, nothing capped');
    }

    public function testASecondCheckoutPaidBeforeTheRetryNeverDropsTheRenewalAheadTwice(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $other = $this->paying($service, $this->half, [$first->id], RenewalMethod::ResetTraffic);
        $late = $this->halfApplied($service, $this->half, [$first->id]);

        $this->service(PaymentService::class)->createForOrder($other, $this->walletMethod());

        self::assertSame([OrderStatus::Fulfilled, OrderStatus::Cancelled], [$late->refresh()->status, $other->refresh()->status], 'the one its panel took recorded; the other, shown what is ahead no more, lands in the wallet');
        self::assertSame(['2026-11-24 12:00:00', $late->id], [self::at($service->refresh()->expires_at), $first->refresh()->replaced_by]);
        self::assertSame($this->half->price, $this->ali->balance(), 'of the two prices paid, the second is back');
    }

    public function testADeliveryRetriedAfterItsPanelRefusedWorksItOutAfresh(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $late = $this->paying($service, $this->half, [$first->id]);
        FakeProvider::$refusing[$this->server->id] = ['updateClient'];
        $this->service(PaymentService::class)->createForOrder($late, $this->walletMethod());
        self::assertSame([OrderStatus::Failed, '2026-12-09 12:00:00'], [$late->refresh()->status, FakeProvider::$clients[$this->server->id]['ali_1']->expiry->deadline()?->format('Y-m-d H:i:s')], 'the panel kept what it had');
        self::assertNotNull($late->sending);
        FakeProvider::$refusing = [];

        $this->service(PaymentActions::class)->retry($late->payments()->firstOrFail());

        self::assertSame(OrderStatus::Fulfilled, $late->refresh()->status, (string) $late->notes);
        self::assertSame(['2026-11-24 12:00:00', '2026-11-24 12:00:00'], [self::at($service->refresh()->expires_at), FakeProvider::$clients[$this->server->id]['ali_1']->expiry->deadline()?->format('Y-m-d H:i:s')], 'sent, then recorded');
        self::assertSame($late->id, $first->refresh()->replaced_by);
    }

    public function testARenewalsOwnReadLeavesTheQueuedPeriodWhereItIs(): void
    {
        $service = $this->newService('ali_1');
        $this->extrasOnSale();
        $this->renewOn($service, $this->month);
        $this->paidExtra($service, ExtraKind::Traffic, 10, '18000');
        // Five days added on the panel by hand since the shop last read it.
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];
        FakeProvider::put($this->server, new ClientInfo(name: 'ali_1', enabled: true, totalBytes: $client->totalBytes, expiry: Expiry::at(new \DateTimeImmutable('2026-12-14 12:00:00')), subscriptionUrl: $client->subscriptionUrl, ipLimit: $client->ipLimit));

        $this->renewOn($service, $this->half);

        self::assertSame('2026-11-09 12:00:00', self::at($service->period_ends_at), 'not moved with the deadline the panel moved: the queued period begins where it did');
    }

    public function testAnAgentsPoolGetsBackOnlyWhatTheCustomerDidNotUseOfTheRenewalReplaced(): void
    {
        $bot = $this->agentBot(traffic: 300);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $fifty = $this->plan(['traffic_gb' => 50], $this->server);
            $hundred = $this->plan(['traffic_gb' => 100], $this->server);
            $ten = $this->plan(['duration_hours' => 240, 'traffic_gb' => 10, 'price' => '20000.00'], $this->server);
            $service = $this->buy($reza, $fifty, $this->server)->subscription ?? self::fail('No service delivered.');
            $this->running($service);
            $big = $this->renewOn($service, $hundred);
            $service->forceFill(['download_bytes' => 80 * Traffic::GIGABYTE])->save();
            $this->mirrored($service);

            $this->renewOn($service, $ten);

            self::assertSame(Traffic::bytesOfGb(300 - 90), $bot->trafficBalance(), 'the 90 GB the service may use drawn: 30 GB of the hundred were used, 70 come back');
            $back = TrafficTransaction::query()->where('bot_id', $bot->id)->where('order_id', $big->id)->latest('id')->firstOrFail();
            self::assertSame([sprintf(TrafficPool::LINE_REPLACED, $big->id), Traffic::bytesOfGb(70)], [$back->description, (int) $back->bytes]);
        });
    }

    public function testAnAgentsTrafficShortOfTheRenewalAloneCountsWhatTheReplacedOneGivesBack(): void
    {
        $bot = $this->agentBot(traffic: 60);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $plan = $this->plan(['traffic_gb' => 30], $this->server);
            $short = $this->plan(['duration_hours' => 360, 'traffic_gb' => 15, 'price' => '60000.00'], $this->server);
            $service = $this->buy($reza, $plan, $this->server)->subscription ?? self::fail('No service delivered.');
            $this->running($service);
            $this->renewOn($service, $plan);
            self::assertSame(0, $bot->trafficBalance(), 'nothing left in the pool');

            self::assertNotNull($this->service(CustomerRenewal::class)->preview($service, $short->id), 'the 30 GB the renewal ahead gives back cover the 15');
            $this->renewOn($service, $short);

            self::assertSame(Traffic::bytesOfGb(15), $bot->trafficBalance());
        });
    }

    public function testAFirstPeriodsRenewalIsNeverAheadAgainOnceThatPeriodEnded(): void
    {
        $this->extrasOnSale();
        $service = $this->newService('ali_1', ['starts_at' => null, 'expires_at' => null]);
        $first = $this->renewOn($service, $this->month);
        Carbon::setTestNow('2026-10-10 13:00:00');
        $this->connect($service);
        Carbon::setTestNow('2026-11-10 12:00:00');
        $this->service(ProvisioningService::class)->startNextPeriod($service);
        self::assertSame('2026-11-09 13:00:00', self::at($service->refresh()->ip_limit_reset_at), 'its end recorded');
        // A renewal queued behind the renewed period, extra traffic, the renewal refunded: a cap left queued.
        Carbon::setTestNow('2026-11-11 12:00:00');
        $second = $this->renewOn($service, $this->month);
        $this->paidExtra($service, ExtraKind::Traffic, 10, '18000');
        $this->service(PaymentActions::class)->refund($second->payments()->firstOrFail(), $this->panelActor(), null);

        $this->renewOn($service->refresh(), $this->half);

        self::assertSame(['2026-12-24 13:00:00', null], [self::at($service->expires_at), $first->refresh()->replaced_by], 'the renewal in use stays: the fifteen days go after it');
    }

    public function testAFirstConnectionSeenByAChangeThatReadsNothingFirstStillGetsItsFirstPeriod(): void
    {
        $service = $this->newService('ali_1', ['starts_at' => null, 'expires_at' => null]);
        $first = $this->renewOn($service, $this->month);
        Carbon::setTestNow('2026-10-10 13:00:00');
        $this->connect($service, read: false);

        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertSame(['2026-11-09 13:00:00', [$first->id]], [self::at($service->refresh()->period_ends_at), CustomerRenewal::ahead($service)->modelKeys()], 'its first period, seen by the link\'s rotation');
    }

    public function testAnAgentsPoolNeverEndsBelowNothingOnTrafficTheRowDidNotKnowWasUsed(): void
    {
        $bot = $this->agentBot(traffic: 65);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $plan = $this->plan(['traffic_gb' => 30], $this->server);
            $short = $this->plan(['duration_hours' => 360, 'traffic_gb' => 15, 'price' => '60000.00'], $this->server);
            $service = $this->buy($reza, $plan, $this->server)->subscription ?? self::fail('No service delivered.');
            $this->running($service);
            $this->renewOn($service, $plan);
            // The panel has 55 GB used — 25 of the renewal ahead's —; the row last read 20.
            $service->forceFill(['download_bytes' => 55 * Traffic::GIGABYTE])->save();
            $this->mirrored($service);
            $service->forceFill(['download_bytes' => 20 * Traffic::GIGABYTE])->save();
            $before = FakeProvider::$clients[$this->server->id][$service->remote_name]->expiry->deadline();
            $this->service(WalletService::class)->credit($reza, $short->price, 'test');
            $order = $this->service(OrderService::class)->openRenewal($reza, $service->refresh(), $short, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());

            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

            self::assertSame(OrderStatus::Failed, $order->refresh()->status);
            self::assertStringStartsWith('حجم نمایندگی کافی نیست', (string) $order->notes);
            self::assertSame([Traffic::bytesOfGb(5), $before], [$bot->trafficBalance(), FakeProvider::$clients[$this->server->id][$service->remote_name]->expiry->deadline()], 'nothing drawn, nothing sent');
        });
    }

    public function testAResetOfTheTrafficWhoseCountersAloneWereResetIsRetriedOnTheCountItHad(): void
    {
        $states = [];
        foreach (['clean' => false, 'partial' => true] as $name => $partial) {
            Carbon::setTestNow('2026-10-10 12:00:00');
            $service = $this->newService($name, ['download_bytes' => 10 * Traffic::GIGABYTE]);
            $first = $this->renewOn($service, $this->month);
            Carbon::setTestNow('2026-10-12 12:00:00');
            $service->forceFill(['download_bytes' => 25 * Traffic::GIGABYTE])->save();
            $this->mirrored($service);
            $order = $this->paying($service->refresh(), $this->half, [$first->id], RenewalMethod::ResetTraffic);
            if ($partial) {
                // The counters reset on the panel; the terms refused.
                FakeProvider::$refusing[$this->server->id] = ['updateClient'];
                $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
                FakeProvider::$refusing = [];
                self::assertSame(OrderStatus::Failed, $order->refresh()->status);
                $this->service(PaymentActions::class)->retry($order->payments()->firstOrFail());
            } else {
                $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
            }
            $service->refresh();
            $order->refresh();
            $states[$name] = [$order->status, self::at($service->expires_at), $service->traffic_limit_bytes, $service->remainingBytes(), $service->prior_used_bytes, $order->given_bytes, $order->used_before_bytes];
        }

        self::assertSame($states['clean'], $states['partial']);
    }

    /** A rescue asks the old panel nothing, a renewal unrecorded there included; its retry is worked out on the new one. */
    public function testARescueIsNotHeldUpByARenewalItsDeadPanelMayHold(): void
    {
        $service = $this->newService('ali_1', ['download_bytes' => 10 * Traffic::GIGABYTE]);
        $first = $this->renewOn($service, $this->month);
        $late = $this->paying($service, $this->half, [$first->id], RenewalMethod::ResetTraffic);
        FakeProvider::$refusing[$this->server->id] = ['updateClient'];
        $this->service(PaymentService::class)->createForOrder($late, $this->walletMethod());
        FakeProvider::$refusing = [];
        self::assertNotNull($late->refresh()->sending);
        $target = $this->sellingServer('هلند');
        FakeProvider::$down = [$this->server->id];

        try {
            $this->service(ProvisioningService::class)->move($service->refresh(), $target, leavePrevious: false);
            self::fail('The old panel is out of reach.');
        } catch (MoveException $e) {
            self::assertSame(MoveStep::Previous, $e->step);
        }
        $this->service(ProvisioningService::class)->move($service->refresh(), $target, leavePrevious: true);

        self::assertSame([$target->id, null, OrderStatus::Failed], [$service->refresh()->server_id, $late->refresh()->sending, $late->status]);
        $this->service(PaymentActions::class)->retry($late->payments()->firstOrFail());
        self::assertSame(OrderStatus::Fulfilled, $late->refresh()->status, (string) $late->notes);
        self::assertSame([15 * Traffic::GIGABYTE, -5 * Traffic::GIGABYTE], [$service->refresh()->remainingBytes(), $late->given_bytes], 'in place of the twenty left of the period in use, as the new client has them');
    }

    /** The panel has the change, so its record is tried again: its order's retry would make it twice. */
    public function testAChangeWhoseRecordMeetsADeadlockIsRecordedAsItWouldHaveBeen(): void
    {
        $this->swap(ConnectionInterface::class, $this->outermost(), ProvisioningService::class, OrderService::class);
        $orders = 'update ' . self::sqlTable('orders');
        $states = [];
        foreach (['clean' => 0, 'met' => 1] as $name => $times) {
            $service = $this->newService($name);
            $first = $this->renewOn($service, $this->month);
            $met = $this->deadlockOn("{$orders} set \"status\" = ?, \"fulfilled_at\"", $times);
            $renewal = $this->paying($service, $this->half, [$first->id]);
            $this->delivered($renewal);
            $states[$name][] = $this->stateOf($service, $first, $renewal);
            self::assertSame($times, $met());

            $met = $this->deadlockOn("{$orders} set \"status\" = ?, \"fulfilled_at\"", $times);
            $extra = $this->service(OrderService::class)->openExtra($this->ali, $service->refresh(), ExtraKind::Time, 3, '3000');
            $this->delivered($extra);
            $states[$name][] = $this->stateOf($service, $renewal, $extra);
            self::assertSame($times, $met());

            $met = $this->deadlockOn("{$orders} set \"sending\" = ?, \"taken_back_at\"", $times);
            self::assertTrue($this->service(ProvisioningService::class)->undo($renewal, $service));
            $states[$name][] = $this->stateOf($service, $renewal, $extra);
            self::assertSame($times, $met());
            self::assertCount(4, array_keys(FakeProvider::updatedNames(), $name), 'the panel asked once for each');
        }

        self::assertSame($states['clean'], $states['met']);
    }

    public function testAWalletLandingClearsWhatItsDeliveryKept(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $late = $this->paying($service, $this->half, [$first->id]);
        FakeProvider::$refusing[$this->server->id] = ['updateClient'];
        $this->service(PaymentService::class)->createForOrder($late, $this->walletMethod());
        FakeProvider::$refusing = [];
        self::assertNotNull($late->refresh()->sending);
        // Another renewal delivered meanwhile replaces the one ahead: the retry finds one ahead its checkout never showed.
        $this->renew($service, $this->month, replacing: true);

        $this->service(PaymentActions::class)->retry($late->payments()->firstOrFail());

        self::assertSame([OrderStatus::Cancelled, null], [$late->refresh()->status, $late->sending]);
    }

    public function testAWaitingTermWhoseStartWasRefundedKeepsItsEarliestRenewalAsThePeriodInUse(): void
    {
        $service = $this->newService('ali_1');
        $old = $this->renewOn($service, $this->month);
        // Both periods used up; renewed afresh — a term waiting for the first connection —, renewed again while it waits.
        Carbon::setTestNow('2026-12-15 12:00:00');
        $restart = $this->renewOn($service, $this->month);
        $merged = $this->renewOn($service, $this->half);
        $this->service(PaymentActions::class)->refund($restart->payments()->firstOrFail(), $this->panelActor(), null);
        $service->refresh();
        self::assertSame([null, 360], [$service->expires_at, $service->duration_hours]);

        self::assertSame([], CustomerRenewal::ahead($service)->modelKeys(), 'the renewal used in November is no part of it; the last one standing is its term');
        $this->renewOn($service, $this->half);

        self::assertSame([null, 720, null, null], [$service->expires_at, $service->duration_hours, $old->refresh()->replaced_by, $merged->refresh()->replaced_by], 'the term waits on: fifteen days and fifteen');
    }

    public function testRenewalsBoughtWhileItWaitedAreAheadOfItsFirstPeriodOnceItConnects(): void
    {
        $service = $this->newService('ali_1', ['starts_at' => null, 'expires_at' => null]);
        $first = $this->renewOn($service, $this->month);
        // Its first connection an hour later: the panel starts the sixty days.
        Carbon::setTestNow('2026-10-10 13:00:00');
        $this->connect($service);
        self::assertSame(['2026-12-09 13:00:00', '2026-11-09 13:00:00', [$first->id]], [self::at($service->expires_at), self::at($service->period_ends_at), CustomerRenewal::ahead($service)->modelKeys()], 'its first thirty days the period in use');

        $second = $this->renewOn($service, $this->half);

        self::assertSame(['2026-11-24 13:00:00', $second->id], [self::at($service->expires_at), $first->refresh()->replaced_by], 'thirty in use and fifteen bought — forty-five, not seventy-five');

        // Once the first period ended, the renewal bought while it waited would be in use: not ahead.
        $other = $this->newService('ali_2', ['starts_at' => null, 'expires_at' => null]);
        $kept = $this->renewOn($other, $this->month);
        $this->connect($other);
        Carbon::setTestNow('2026-11-10 13:00:00');
        $this->service(NextPeriodTask::class)->run();
        self::assertSame([], CustomerRenewal::ahead($other->refresh())->modelKeys());
        $this->renewOn($other, $this->half);
        self::assertNull($kept->refresh()->replaced_by);
    }

    public function testRenewalsAheadAreTheServicesWhoeverPaidForThem(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        $this->transfersOn();
        $this->service(ServiceTransfers::class)->transfer($service, $reza, $this->panelActor());

        $preview = $this->service(CustomerRenewal::class)->preview($service->refresh(), $this->half->id) ?? self::fail('No preview.');
        self::assertSame([$first->id], $preview->replaces->ids(), 'its new owner is warned of the renewal ahead Ali paid for');
        $second = $this->renewOn($service, $this->half);

        self::assertSame([$second->id, $this->ali->id], [$first->refresh()->replaced_by, $first->user_id], 'replaced as the new owner\'s own');
    }

    public function testAWalletLandingAnswersAsACancelledOrderTakesBackTheCommissionAndIsReported(): void
    {
        $this->referralProgram();
        $this->reportGroup();
        $referrer = $this->customer(['telegram_id' => 7004, 'username' => 'nima']);
        $this->ali->forceFill(['referred_by' => $referrer->id])->save();
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        // A card checkout drawn before the renewal ahead: its commission paid at the approval, its delivery refused.
        $late = $this->service(OrderService::class)->openRenewal($this->ali, $service, $this->half, RenewalMethod::Extend);
        $this->service(WalletService::class)->credit($this->ali, '1', 'test');
        $this->paidByCard($late);
        self::assertSame([OrderStatus::Cancelled, '0.00', 0], [$late->refresh()->status, $referrer->refresh()->balance(), ReferralCommission::query()->count()], 'no sale: the commission taken back');
        self::assertStringContainsString('تمدید انجام نشد؛ مبلغ به کیف پول رفت', (string) ReportMessage::query()->where('topic', Topic::Wallet->value)->latest('id')->value('text'));
        self::assertNull($first->refresh()->replaced_by);

        // Paid from the wallet through the checkout: answered as its replay would be.
        [$orders, $ali, $month] = [$this->service(OrderService::class), $this->ali, $this->month];
        $this->service(WalletService::class)->credit($ali, $month->price, 'test');
        $result = $this->service(Checkout::class)->pay($ali, $this->walletMethod(), OrderType::Renewal, $month->price, static fn(?OrderKey $key): Order => $orders->openRenewal($ali, $service, $month, RenewalMethod::Extend, $key));
        self::assertSame(CheckoutOutcome::Cancelled, $result->outcome);
    }

    public function testTheTrafficAWarningSaysIsNeverLessThanNothing(): void
    {
        // 30 GB left: a reset of the traffic to 15 GB replaced more than it gave.
        $service = $this->newService('ali_1');
        $reset = $this->renewOn($service, $this->half, RenewalMethod::ResetTraffic);
        $replaces = RenewalReplaces::of([$reset->refresh()]);

        self::assertSame([-15 * Traffic::GIGABYTE, 0], [$reset->given_bytes, $replaces->takenBytes()], 'it gave less than nothing; the warning says nothing is taken');
    }

    public function testTheWindowsTrafficShareIsThePeriodInUses(): void
    {
        $this->botSettings('renewal', ['renew_window_percent' => 20]);
        $service = $this->newService('ali_1');
        $this->renewOn($service, $this->month);
        // 25 GB used of the 30 in use: 5 GB left of them, 35 of the 60 — the 30 ahead aside.
        $service->forceFill(['download_bytes' => 25 * Traffic::GIGABYTE])->save();

        self::assertTrue($this->service(CustomerRenewal::class)->window($service->refresh())->open);
    }

    public function testAnOpenRenewalKeepsWhatItsLatestCheckoutShowed(): void
    {
        $service = $this->newService('ali_1');
        $first = $this->renewOn($service, $this->month);
        $orders = $this->service(OrderService::class);

        $unaware = $orders->openRenewal($this->ali, $service, $this->half, RenewalMethod::Extend);
        self::assertNull($unaware->replaces_seen, 'a door that shows nothing: nothing replaced');
        $shown = $orders->openRenewal($this->ali, $service, $this->half, RenewalMethod::Extend, replacesSeen: [$first->id, $first->id]);
        self::assertSame([$unaware->id, [$first->id]], [$shown->id, $shown->refresh()->replaces_seen], 'the open order found takes what its latest checkout showed');

        $key = new OrderKey('renew-seen', $this->walletMethod()->id);
        $keyed = $orders->openRenewal($this->ali, $service, $this->month, RenewalMethod::Extend, $key, replacesSeen: [$first->id]);
        $again = $orders->openRenewal($this->ali, $service, $this->month, RenewalMethod::Extend, $key);
        self::assertSame([$keyed->id, [$first->id]], [$again->id, $again->refresh()->replaces_seen], 'made again with its key: its order as it was');
    }

    public function testTheFingerprintIsOfWhatIsAheadNow(): void
    {
        $service = $this->newService('ali_1');
        $renewals = $this->service(CustomerRenewal::class);
        self::assertSame(['', ''], [$renewals->fingerprint($service), RenewalReplaces::none()->fingerprint]);

        $first = $this->renewOn($service, $this->month);

        self::assertSame(substr(sha1((string) $first->id), 0, 8), $renewals->fingerprint($service));
        self::assertSame($renewals->fingerprint($service), $renewals->preview($service)?->replaces->fingerprint);
        $a = Order::query()->findOrFail($first->id);
        $b = (new Order())->forceFill(['id' => $first->id + 7]);
        self::assertSame(substr(sha1($a->id . ',' . $b->id), 0, 8), RenewalReplaces::of([$b, $a])->fingerprint, 'of the ids sorted, whatever their order');
    }

    public function testTheWindowOpensOnThePeriodInUse(): void
    {
        $this->botSettings('renewal', ['renew_window_days' => 3]);
        $service = $this->newService('ali_1');
        $renewals = $this->service(CustomerRenewal::class);
        self::assertFalse($renewals->window($service)->open);
        $this->renewOn($service, $this->month);

        Carbon::setTestNow('2026-11-07 12:00:00');

        self::assertTrue($renewals->window($service->refresh())->open, 'two days before the period in use ends — thirty-two before its deadline');
        self::assertNotNull($renewals->preview($service, $this->half->id), 'renewed again, onto another plan');
    }

    public function testAutomaticRenewalNeverReplacesARenewalAhead(): void
    {
        // A renewal ahead of a period in use a day long, its deadline in the window (a row from before, or one changed by hand).
        $service = $this->newService('ali_1', ['auto_renew' => true, 'expires_at' => now()->addHours(36), 'period_ends_at' => now()->addHours(12), 'next_period_ip_limit' => 1]);
        $ahead = Order::query()->create([
            'user_id' => $this->ali->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Fulfilled, 'plan_id' => $this->month->id, 'subscription_id' => $service->id,
            'amount' => '120000.00', 'renewal_method' => RenewalMethod::Extend, 'ip_limit_queued' => true, 'given_hours' => 24, 'fulfilled_at' => now()->subDay(),
        ]);
        self::assertSame([$ahead->id], CustomerRenewal::ahead($service)->modelKeys());
        $this->wallet($this->ali, '300000');

        $this->service(AutoRenewal::class)->renew($service->refresh());

        self::assertSame(1, Order::query()->count(), 'no automatic renewal ordered');
        self::assertSame('300000.00', $this->ali->balance());

        // It is the renewal ahead that holds it back: without it, the same service is renewed.
        $ahead->delete();
        $this->service(AutoRenewal::class)->renew($service->refresh());
        self::assertSame(['180000.00', OrderStatus::Fulfilled], [$this->ali->balance(), Order::query()->sole()->status]);
    }

    public function testAnAgentsPoolGetsBackTheTrafficOfTheRenewalReplaced(): void
    {
        $bot = $this->agentBot(traffic: 100);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $plan = $this->plan(['traffic_gb' => 30], $this->server);
            $short = $this->plan(['duration_hours' => 360, 'traffic_gb' => 15], $this->server);
            $service = $this->buy($reza, $plan, $this->server)->subscription ?? self::fail('No service delivered.');
            $this->running($service);
            $first = $this->renewOn($service, $plan);
            self::assertSame(Traffic::bytesOfGb(40), $bot->trafficBalance(), 'the purchase\'s 30 GB and the renewal\'s');

            $this->renewOn($service, $short);

            self::assertSame(Traffic::bytesOfGb(55), $bot->trafficBalance(), 'the replaced renewal\'s 30 GB back, the new one\'s 15 drawn');
            $back = TrafficTransaction::query()->where('bot_id', $bot->id)->where('order_id', $first->id)->latest('id')->firstOrFail();
            self::assertSame(sprintf(TrafficPool::LINE_REPLACED, $first->id), $back->description);
        });
    }

    /**
     * A renewal a newer one replaced was taken off its service by that one: its refund is the money alone — whatever the
     * service is now (handed to another customer, its panel down, another change of it under way), nothing of it asked or
     * held, and the customer's notice says nothing was taken back. One taken back by an earlier try of its own refund is
     * still said so.
     */
    public function testARefundOfARenewalReplacedGivesTheMoneyAloneWhateverTheServiceIsNow(): void
    {
        $this->transfersOn();
        $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
        foreach (['handed to another customer', 'another change under way', 'its panel down'] as $i => $case) {
            $service = $this->newService('ali_' . $i);
            $replaced = $this->renewOn($service, $this->month);
            $this->renewOn($service, $this->half);
            $lease = null;
            if ($i === 0) {
                $this->service(ServiceTransfers::class)->transfer($service, $reza, $this->panelActor());
            } elseif ($i === 1) {
                $lease = Lease::take($service, 60) ?? self::fail('The service could not be held.');
            } else {
                FakeProvider::$unreachable = true;
            }
            $state = static fn(): array => array_map(static fn(mixed $value): mixed => $value instanceof Carbon ? self::at($value) : $value, $service->refresh()->only(['user_id', 'expires_at', 'period_ends_at', 'traffic_limit_bytes', 'next_period_bytes', 'duration_hours']));
            $row = $state();
            $balance = $this->ali->balance();
            $calls = count(FakeProvider::$updated);
            $this->telegram()->reset();

            $this->service(PaymentActions::class)->refund($replaced->refresh()->payments()->sole(), $this->panelActor(), null);

            self::assertSame(OrderStatus::Refunded, $replaced->refresh()->status, $case);
            self::assertSame(bcadd($balance, $this->month->price, 2), $this->ali->balance(), "{$case}: its money back to the wallet");
            self::assertSame($row, $state(), "{$case}: the service as it was");
            self::assertSame($calls, count(FakeProvider::$updated), "{$case}: its panel not asked");
            $said = implode("\n", $this->telegram()->sentTo(self::CHAT));
            self::assertStringContainsString('#' . $replaced->id, $said, $case);
            self::assertStringNotContainsString('پس گرفته شد', $said, "{$case}: nothing said taken back");
            $lease?->release();
        }

        // An earlier try of its refund took back what it gave, and the money did not go: said taken back, as before.
        FakeProvider::$unreachable = false;
        $service = $this->newService('ali_3');
        $standing = $this->renewOn($service, $this->month);
        $standing->forceFill(['taken_back_at' => now()])->save();
        $this->telegram()->reset();
        $this->service(PaymentActions::class)->refund($standing->payments()->sole(), $this->panelActor(), null);
        self::assertStringEndsWith(self::text(BotText::PaymentRefundedTakenBack, ['client' => 'ali_3']), $this->telegram()->sentTo(self::CHAT)[0]);
    }

    /**
     * A free renewal (a plan at no price) whose checkout did not show a renewal ahead lands as a paid one does — the order
     * cancelled with the reason, its payment marked as gone to the wallet and as not renewed —, but no wallet line: it
     * paid nothing. The doors word it by the payment's amount and its flags.
     */
    public function testAFreeRenewalThatLandsWritesNoWalletLine(): void
    {
        $free = $this->plan(['name' => 'رایگان', 'price' => '0.00'], $this->server);
        $service = $this->newService('ali_1');
        $this->renewOn($service, $this->month);
        [$orders, $ali] = [$this->service(OrderService::class), $this->ali];
        $balance = $ali->balance();
        $lines = WalletTransaction::query()->where('user_id', $ali->id)->count();

        // Its checkout drawn before the renewal ahead: what it was shown is nothing.
        $result = $this->service(Checkout::class)->pay($ali, $this->walletMethod(), OrderType::Renewal, '0.00', static fn(?OrderKey $key): Order => $orders->openRenewal($ali, $service, $free, RenewalMethod::Extend, $key));

        self::assertSame(CheckoutOutcome::Cancelled, $result->outcome);
        $order = Order::query()->where('plan_id', $free->id)->sole();
        $payment = $order->payments()->sole();
        self::assertSame([OrderStatus::Cancelled, RenewalAheadUnseenException::REASON], [$order->status, $order->notes]);
        self::assertSame([PaymentStatus::Paid, '0.00', true, true], [$payment->status, $payment->amount, $payment->wentToWallet(), $payment->notRenewed()]);
        self::assertSame([$balance, $lines], [$ali->balance(), WalletTransaction::query()->where('user_id', $ali->id)->count()], 'nothing credited: no line of nothing');
    }

    public function testAServiceOnAPanelThatSellsPackagesHasNothingAhead(): void
    {
        $service = $this->newService('ali_1', ['starts_at' => null, 'expires_at' => null]);
        $first = $this->renewOn($service, $this->month);
        $renewals = $this->service(CustomerRenewal::class);
        self::assertSame([$first->id], $renewals->replaces($service)->ids());

        $this->service(ProviderRegistry::class)->register(new FakePackageDriver());
        $this->server->forceFill(['driver' => FakePackageDriver::KEY])->save();

        try {
            self::assertSame([[], ''], [$renewals->replaces($service->refresh())->ids(), $renewals->fingerprint($service)], 'the panel queues a package itself: nothing of the shop\'s to replace');
        } finally {
            $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);
        }
    }

    /**
     * A renewal on `$plan` by `$method`, paid from the wallet, its customer shown what it replaces (CustomerRenewal::
     * ahead(), as a door that warned passes it on); delivered, or the test stops here.
     */
    private function renewOn(Subscription $service, Plan $plan, RenewalMethod $method = RenewalMethod::Extend): Order
    {
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openRenewal($service->user, $service, $plan, $method, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    /**
     * A renewal on `$plan` its checkout opened with `$seen` shown, its price in the wallet, not paid yet.
     *
     * @param list<int> $seen
     */
    private function paying(Subscription $service, Plan $plan, array $seen, RenewalMethod $method = RenewalMethod::Extend): Order
    {
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');

        return $this->service(OrderService::class)->openRenewal($service->user, $service, $plan, $method, replacesSeen: $seen);
    }

    /**
     * A renewal on `$plan` paid, its change sent to the panel and taken there, but the transaction that would record it
     * never committed (the database went away): failed, its change kept.
     *
     * @param list<int> $seen
     */
    private function halfApplied(Subscription $service, Plan $plan, array $seen): Order
    {
        $order = $this->paying($service, $plan, $seen);
        try {
            $this->whileListening('eloquent.saving: ' . Order::class, static function (Order $saved): void {
                if ($saved->isDirty('replaced_by') && $saved->replaced_by !== null) {
                    throw new \RuntimeException('the database went away');
                }
            }, fn() => $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod()));
        } catch (\RuntimeException) {
        }
        $service->refresh();

        return $order->refresh();
    }

    /** The order paid for, and delivered. */
    private function delivered(Order $order): void
    {
        $order->forceFill(['status' => OrderStatus::Paid])->save();
        $this->service(OrderService::class)->deliver($order);
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
    }

    /** @return list<mixed> What a change leaves of the service, and of the orders it touches. */
    private function stateOf(Subscription $service, Order ...$orders): array
    {
        $service->refresh();

        return [
            self::at($service->expires_at), self::at($service->starts_at), self::at($service->period_ends_at), $service->duration_hours, $service->traffic_limit_bytes, $service->next_period_ip_limit,
            ...array_map(static fn(Order $order): array => [$order->refresh()->status, $order->sending, $order->given_hours, $order->given_bytes, $order->replaced_by !== null, self::at($order->taken_back_at)], array_values($orders)),
        ];
    }

    /** Its client connects: the panel starts the term it waited with, and the shop reads it (unless not `$read`). */
    private function connect(Subscription $service, bool $read = true): void
    {
        $client = FakeProvider::$clients[$this->server->id][$service->remote_name];
        FakeProvider::put($this->server, new ClientInfo(
            name: $client->name,
            enabled: true,
            downloadBytes: 1024,
            totalBytes: $client->totalBytes,
            expiry: Expiry::at(now()->addSeconds((int) $client->expiry->pendingSeconds())->toDateTimeImmutable()),
            subscriptionUrl: $client->subscriptionUrl,
            ipLimit: $client->ipLimit,
        ));
        if ($read) {
            $this->service(ProvisioningService::class)->inspect($service);
        }
        $service->refresh();
    }

    /** A service just bought, its clock started now: thirty days left. */
    private function running(Subscription $service): void
    {
        $service->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours(720)])->save();
        $this->mirrored($service);
    }

    /** @param array<string, mixed> $state */
    private function newService(string $name, array $state = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->month, $this->server, $name, $state));
    }

    private static function at(?Carbon $moment): ?string
    {
        return $moment?->format('Y-m-d H:i:s');
    }
}
