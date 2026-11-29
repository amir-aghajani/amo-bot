<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Discounts\Services\Loyalty;
use App\Modules\Discounts\Services\LoyaltyTiers;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Services\Lottery;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Reports\DailyReport;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * Around a prorated refund (RefundQuotes): a sync read before a renewal never invents usage, an agent's pool gets nothing
 * back for a client left working on its panel, the service's other orders are closed with it, who gave it and how much is
 * kept, the delete notice never loses the amount, and spending, the draw and the daily report count what an order kept.
 * The scenarios are the R5 and R6 review's probes.
 */
final class RefundSeamsTest extends HttpTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->withoutQr();
        $this->loginAsAdmin();

        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali_r']);
        $this->server = $this->sellingServer();
        // 120,000 Toman for 30 days and 30 GB.
        $this->plan = $this->plan([], $this->server);
    }

    public function testASyncReadBeforeAResetTrafficRenewalKeepsNothingAsUsed(): void
    {
        // R5 P1 (M1): a panel that cannot list its clients; ali_1 renewed (reset traffic) while the sync asks about sara_1.
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $this->mirrored($this->subscription($sara, $this->plan, $this->server, 'sara_1'));
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 20);

        FakeProvider::$lists = false;
        FakeProvider::$onCall = function (int $server, string $call) use ($service): void {
            if ($call !== 'findClient') {
                return;
            }
            FakeProvider::$onCall = null;
            $this->renewBy(Subscription::query()->findOrFail($service->id), RenewalMethod::ResetTraffic);
            // The sync reaches ali_1 a moment later, with the copy it read before the renewal.
            Carbon::setTestNow(Carbon::now()->addSecond());
        };
        $this->service(ProvisioningService::class)->syncServer($this->server);

        $row = Subscription::query()->findOrFail($service->id);
        self::assertSame([0, 0], [$row->prior_used_bytes, $row->usedBytes()], 'the renewal\'s count starts at 0: the stale copy\'s 20 GB are not taken for a reset on the panel (before: 20 GB kept as used)');
        $this->used($row, 1);
        self::assertSame('116000.00', $this->service(RefundQuotes::class)->quote($row->refresh())->amount, 'the renewal\'s 29 GB of 30 (before: 36,000)');

        // The next sync, with a fresh copy, writes as before.
        FakeProvider::mirror((clone $row)->forceFill(['download_bytes' => 2 * Traffic::GIGABYTE]));
        $this->service(ProvisioningService::class)->syncServer($this->server);
        self::assertSame(2 * Traffic::GIGABYTE, $row->refresh()->usedBytes());
    }

    public function testAStaleSyncLeavesTheTermAndQueueARenewalWroteAlone(): void
    {
        // V2 #1: as above, the renewal by Extend (queued behind day 30) or by ResetTime (its clock from day 10).
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $this->mirrored($this->subscription($sara, $this->plan, $this->server, 'sara_1'));
        foreach ([RenewalMethod::Extend, RenewalMethod::ResetTime] as $n => $method) {
            Carbon::setTestNow('2026-11-01 12:00:00');
            $service = $this->running('ali_' . ($n + 1));
            $this->sold($service);
            $this->day(10, $service, usedGb: 5);
            $renewed = null;
            FakeProvider::$lists = false;
            FakeProvider::$onCall = function (int $server, string $call) use ($service, $method, &$renewed): void {
                if ($call !== 'findClient') {
                    return;
                }
                FakeProvider::$onCall = null;
                $this->renewBy(Subscription::query()->findOrFail($service->id), $method);
                $renewed = Subscription::query()->findOrFail($service->id)->only(['expires_at', 'starts_at', 'period_ends_at', 'next_period_bytes']);
                Carbon::setTestNow(Carbon::now()->addSecond());
            };
            $this->service(ProvisioningService::class)->syncServer($this->server);
            self::assertNotNull($renewed);
            self::assertEquals($renewed, Subscription::query()->findOrFail($service->id)->only(['expires_at', 'starts_at', 'period_ends_at', 'next_period_bytes']), "{$method->value}: what the renewal wrote stands (before: the queued period's end, or the clock's start, put back)");
        }

        // The queued period begins when its end passes; the reset-time renewal's clock runs from day 10.
        [$extended, $restarted] = [Subscription::query()->where('remote_name', 'ali_1')->firstOrFail(), Subscription::query()->where('remote_name', 'ali_2')->firstOrFail()];
        self::assertSame('2026-12-01 12:00:00', $extended->period_ends_at?->toDateTimeString());
        Carbon::setTestNow('2026-11-21 12:00:00');
        self::assertSame('80000.00', $this->service(RefundQuotes::class)->quote($restarted)->amount, 'the reset-time renewal\'s 20 days of 30 (before: 40,000)');
        Carbon::setTestNow('2026-12-02 12:00:00');
        $this->service(ProvisioningService::class)->startNextPeriod($extended);
        self::assertSame([null, null], [$extended->refresh()->period_ends_at, $extended->next_period_bytes], 'begun (before: nothing to begin, the cap never applied)');
    }

    public function testAQuoteThatGivesNothingShowsNoOrderWorthAnything(): void
    {
        // V5 #1: ended 60 days ago with 27 GB unused, by traffic; and the rule counting the time of extra traffic alone.
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $expired = $this->running('ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDays(60), 'starts_at' => now()->subDays(90)]);
        $sold = $this->sold($expired, ['fulfilled_at' => now()->subDays(90), 'created_at' => now()->subDays(90)]);
        $this->used($expired, 3);

        $quote = $this->service(RefundQuotes::class)->quote($expired->refresh())->toArray();
        self::assertSame(['ended', 0.0, '0.00'], [$quote['reason'], $quote['fraction'], $quote['amount']]);
        self::assertSame([['id' => $sold->id, 'type' => 'purchase', 'amount' => '120000.00', 'left' => '0.0000', 'worth' => '0.00']], $quote['orders'], 'the worths add up to paid × fraction: nothing (before: 0.9000, 108,000)');
    }

    public function testAnAgentsPoolGetsNothingBackForAClientLeftOnItsPanel(): void
    {
        // R5 P4 / R6 P2 (M2): the panel out of reach, the agent deletes «without the panel», 1,000 Toman back.
        $bot = $this->agentBot(traffic: 10);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $order = $this->buy($reza, $this->plan(['price' => '50000.00', 'traffic_gb' => 4], $this->server), $this->server);
            $service = $order->subscription ?? self::fail('No service delivered.');
            $service->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours(720), 'download_bytes' => Traffic::GIGABYTE])->save();
            $this->mirrored($service);
            $pool = $bot->trafficBalance();
            $this->server->forceFill(['last_error' => 'Connection timed out', 'last_checked_at' => now()])->save();
            FakeProvider::$down = [$this->server->id];
            $quote = $this->service(RefundQuotes::class)->quote($service->refresh());

            $this->service(SubscriptionActions::class)->delete($service, $this->panelActor('agent', PrincipalKind::Agent), null, true, giveBack: '1000', fingerprint: $quote->fingerprint);

            self::assertSame([[], false, '1000.00'], [FakeProvider::$deleted, Subscription::query()->whereKey($service->id)->exists(), $reza->refresh()->balance()], 'the row gone and the money given, the client left on the panel');
            self::assertSame($pool, $bot->trafficBalance(), 'the client keeps using that traffic: none of it back to the pool (before: 6 GB to 9)');
            self::assertSame('1000.00', Order::query()->findOrFail($order->id)->refunded_amount);
        });
    }

    public function testTheServicesOtherOrdersAreClosedWithAProratedDelete(): void
    {
        // R5 P7 (M3): by traffic — a purchase, a reset-traffic renewal on day 25; deleted with its prorated refund.
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $purchase = $this->buy($this->ali, $this->plan, $this->server);
        $service = $purchase->subscription ?? self::fail('No service delivered.');
        $service->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours(720)])->save();
        $this->mirrored($service);
        $this->day(25, $service->refresh(), usedGb: 25);
        $renewal = $this->renewBy($service->refresh(), RenewalMethod::ResetTraffic);
        $this->day(26, $service->refresh(), usedGb: 3);
        $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
        self::assertSame(['120000.00', '108000.00', [$renewal->id], [$purchase->id]], [$quote->paid, $quote->amount, array_map(static fn(array $row): int => $row['order']->id, $quote->orders), $quote->others]);
        self::assertArrayNotHasKey('others', $quote->toArray());

        $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, false, giveBack: $quote->amount, fingerprint: $quote->fingerprint);

        self::assertSame(['0.00', '108000.00'], [$purchase->refresh()->refunded_amount, $renewal->refresh()->refunded_amount], 'the purchase the rule did not count closed at a share of nothing');
        $payment = Payment::query()->where('order_id', $purchase->id)->firstOrFail();
        self::assertFalse($this->service(PaymentActions::class)->allowed($payment)['refund']);
        try {
            $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);
            self::fail('The purchase was refunded in full after the prorated delete.');
        } catch (ValidationException $e) {
            self::assertSame([PaymentActions::CLOSED_WITH_SERVICE], $e->errors()['status'] ?? null);
        }
        self::assertSame('108000.00', $this->ali->refresh()->balance(), 'before: 228,000 for 240,000 paid, 25 days and 28 GB used');

        // A delete without money given back closes nothing, as before 0.11.1.
        $other = $this->buy($this->ali, $this->plan, $this->server);
        $this->service(SubscriptionActions::class)->delete($other->subscription ?? self::fail('No service delivered.'), $this->panelActor(), null, false);
        self::assertNull($other->refresh()->refunded_amount);
        self::assertTrue($this->service(PaymentActions::class)->allowed(Payment::query()->where('order_id', $other->id)->firstOrFail())['refund']);
    }

    public function testTheRefundKeepsWhoGaveItAndTheLogSaysHowMuch(): void
    {
        // R6-6.
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 3);
        $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
        $actor = $this->panelActor();
        $logs = $this->logs();

        $this->service(SubscriptionActions::class)->delete($service, $actor, null, false, giveBack: '50000', fingerprint: $quote->fingerprint);

        $line = WalletTransaction::query()->where('user_id', $this->ali->id)->latest('id')->firstOrFail();
        self::assertSame([sprintf(RefundQuotes::LINE, 'ali_1', Money::format('120000')), $actor->reviewer], [$line->description, $line->reviewer]);
        self::assertNotNull($actor->reviewer);
        self::assertTrue($logs->hasInfoThatContains("Gave 50000.00 back to the wallet of user {$this->ali->id} with the delete of subscription {$service->id} (ali_1), by {$actor->label()}"));
    }

    public function testTheDeleteNoticeKeepsTheAmountWhenTheShopsWordingHasNoNote(): void
    {
        // R7-5: the shop reworded «حذف سرویس» without %note%.
        $this->service(BotTexts::class)->save(BotText::ServiceDeletedBySupport, '🗑️ سرویس <code>%client%</code> حذف شد.');
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 3);
        $quote = $this->service(RefundQuotes::class)->quote($service->refresh());

        $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), 'درخواست خود مشتری', false, giveBack: '60000', fingerprint: $quote->fingerprint);

        self::assertSame(["🗑️ سرویس <code>ali_1</code> حذف شد.\n\n" . ltrim(self::text(BotText::ServiceDeletedRefund, ['amount' => Money::format('60000')]), "\n")], $this->telegram()->sentTo(1001), 'the amount after the message (before: never mentioned)');
    }

    public function testSpendingTheDrawAndTheDailyReportCountWhatAnOrderKept(): void
    {
        // R6 P1 (R6-1): the same purchase given all back, by a prorated delete (Ali) and by its payment's refund (Reza).
        $gold = LoyaltyTier::query()->create(['name' => 'طلایی', 'min_spent' => '100000', 'discount_percent' => 10, 'cashback_percent' => 0]);
        $reza = $this->customer(['telegram_id' => 1002, 'username' => 'reza_r']);
        $bought = $this->buy($this->ali, $this->plan, $this->server);
        $service = $bought->subscription ?? self::fail('No service delivered.');
        $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
        self::assertSame('120000.00', $quote->amount, 'never connected: all of it left');
        $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, false, giveBack: $quote->amount, fingerprint: $quote->fingerprint);
        $refunded = $this->buy($reza, $this->plan, $this->server);
        $this->service(PaymentActions::class)->refund($refunded->payments()->firstOrFail(), $this->panelActor(), null);

        $loyalty = $this->service(Loyalty::class);
        $entries = $this->service(Lottery::class)->entries(now()->subDay(), now()->addDay());
        $figures = $this->service(DailyReport::class)->figures(now());
        self::assertSame([OrderStatus::Fulfilled, '120000.00'], [$bought->refresh()->status, $bought->refunded_amount]);
        self::assertSame(['0.00', null, false], [$loyalty->spent($this->ali), $loyalty->tierOf($this->ali)?->name, isset($entries[$this->ali->id])], 'nothing kept: no spending, no tier, no draw entry (before: 120,000, «طلایی», 1)');
        self::assertSame(['0.00', null, false], [$loyalty->spent($reza), $loyalty->tierOf($reza)?->name, isset($entries[$reza->id])], 'as a full refund');
        self::assertSame([1, '0.00'], [$figures->sales['purchase']['count'] ?? null, $figures->sales['purchase']['amount'] ?? null], 'the day\'s sale counted at what it kept (before: 120,000)');
        self::assertTrue(Order::boughtBy($this->ali->id)->exists(), 'first-purchase prices still see the purchase (decided: unchanged)');

        $tiers = $this->service(LoyaltyTiers::class);
        self::assertSame(0, $tiers->presentOne($gold)['customers'], 'before: 1');

        // Ali buys again with the money that came back: on no tier, at full price; what he spent counts once.
        $again = $this->service(OrderService::class)->openPurchase($this->ali, $this->plan, $this->server);
        $this->service(PaymentService::class)->createForOrder($again, $this->walletMethod());
        self::assertSame([OrderStatus::Fulfilled, '120000.00'], [$again->refresh()->status, $again->amount], 'before: 108,000, at «طلایی»\'s 10% off');
        self::assertSame(['120000.00', 'طلایی', 'طلایی', 1], [$loyalty->spent($this->ali), $loyalty->tierOf($this->ali)?->name, $loyalty->promotedBy($again)?->name, $tiers->presentOne($gold)['customers']], 'this purchase is what moves him up (before: 240,000 spent, no promotion)');
    }

    /** @param array<string, mixed> $overrides */
    private function running(string $name = 'ali_1', array $overrides = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name, $overrides));
    }

    /**
     * The purchase that sold the service, delivered now at its plan's price, with what its delivery keeps of the package.
     *
     * @param array<string, mixed> $overrides
     */
    private function sold(Subscription $service, array $overrides = []): Order
    {
        return $this->purchaseOrder($this->ali, $this->plan, $this->server, $overrides + [
            'type' => OrderType::Purchase,
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'amount' => $this->plan->price,
            'fulfilled_at' => now(),
            'delivered_bytes' => $this->plan->trafficBytes(),
            'delivered_hours' => $this->plan->duration_hours,
        ]);
    }

    /** `$days` days after the test began, the service having used `$usedGb` GB of its traffic count by then. */
    private function day(int $days, Subscription $service, int $usedGb): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00')->addDays($days));
        $this->used($service, $usedGb);
    }

    /** The service having used `$gb` GB of its traffic count — its row and its client on the fake panel. */
    private function used(Subscription $service, int $gb): void
    {
        $service->forceFill(['upload_bytes' => 0, 'download_bytes' => $gb * Traffic::GIGABYTE])->save();
        FakeProvider::mirror($service);
    }

    /** A renewal of the service on the shop's plan by `$method`, paid from the wallet and delivered; the service read again. */
    private function renewBy(Subscription $service, RenewalMethod $method): Order
    {
        $this->service(WalletService::class)->credit($service->user, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $this->plan, $method);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }
}
