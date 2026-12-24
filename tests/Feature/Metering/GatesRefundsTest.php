<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundedDeliveries;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Reports\UserManagement;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * A service the wallet pays as it is used gives nothing back with its delete — it has no period to take a share of,
 * whatever its creation fee was —, and never leaves its client on its panel (what it used last must be read); a month's
 * usage order is never refunded, the wallet having paid it as it was used. The refund of its purchase (the creation fee)
 * is, and takes the service with it.
 */
final class GatesRefundsTest extends HttpTestCase
{
    use MeteredServices;

    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->loginAsAdmin();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server, ['price' => '50000.00']);
    }

    public function testItsDeleteGivesNothingBackWhateverItsCreationFee(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $this->paidPurchaseOf($metered);

        $quote = $this->service(RefundQuotes::class)->quote($metered);
        self::assertSame([RefundReason::Metered, '0.00', '0.00', []], [$quote->reason, $quote->paid, $quote->amount, $quote->orders]);
        self::assertSame(MeteredGates::NO_PERIOD, RefundReason::Metered->label());

        $answer = $this->decode($this->get("/api/admin/subscriptions/{$metered->id}/refund-quote"))['quote'];
        self::assertSame(['metered', '0.00', '0.00'], [$answer['reason'], $answer['paid'], $answer['amount']]);

        $this->assertRefusedUnder('refund_amount', MeteredGates::PRORATED_REFUND, $this->postJson("/api/admin/subscriptions/{$metered->id}/delete", ['refund_amount' => '10000', 'refund_fingerprint' => $quote->fingerprint]));
        self::assertSame(['refund_amount' => [MeteredGates::PRORATED_REFUND]], $this->refusedWith(fn() => $this->service(SubscriptionActions::class)->delete($metered, $this->panelActor(), null, false, giveBack: '10000', fingerprint: $quote->fingerprint)));
        self::assertNotNull(Subscription::query()->find($metered->id), 'it stays');
        self::assertSame([], FakeProvider::$deleted, 'its panel not asked');
    }

    public function testItsClientIsNeverLeftOnItsPanel(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');

        // The owner in the main shop may leave any other service's client: never this one's, whose last usage is unread.
        $this->assertRefusedUnder('leave_panel', MeteredGates::LEAVE_ON_PANEL, $this->postJson("/api/admin/subscriptions/{$metered->id}/delete", ['leave_panel' => true]));
        self::assertNotNull(Subscription::query()->find($metered->id), 'it stays');

        // One whose client the panel lost already leaves nothing there to read.
        $lost = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_lost', ['status' => SubscriptionStatus::Deleted]);
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$lost->id}/delete", ['leave_panel' => true])->getStatusCode());
        self::assertNull(Subscription::query()->find($lost->id));
    }

    public function testSupportReadsThatItsPanelIsDownInItsOwnWords(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        FakeProvider::$down = [$this->server->id];

        $this->assertRefusedUnder('status', MeteredGates::PANEL_DOWN, $this->postJson("/api/admin/subscriptions/{$metered->id}/delete", []));
        self::assertNotNull(Subscription::query()->find($metered->id), 'it stays');
    }

    public function testAMonthsUsageOrderIsNeverRefunded(): void
    {
        $order = Order::query()->create([
            'user_id' => $this->ali->id,
            'type' => OrderType::Usage,
            'status' => OrderStatus::Fulfilled,
            'amount' => '25000.00',
            'fulfilled_at' => now(),
        ]);
        $payment = $this->service(PaymentService::class)->recordUsage($order);
        $payment->load('order', 'method');
        $actions = $this->service(PaymentActions::class);

        self::assertFalse($actions->allowed($payment)['refund']);
        self::assertSame(MeteredGates::USAGE_REFUND, $actions->refusal($payment, 'refund'));
        $this->assertRefusedUnder('status', MeteredGates::USAGE_REFUND, $this->postJson("/api/admin/payments/{$payment->id}/refund", []));
        self::assertSame(MeteredGates::USAGE_REFUND, $this->service(RefundedDeliveries::class)->refusal($order));
        try {
            $this->service(RefundedDeliveries::class)->takeBack($order, $this->panelActor());
            self::fail('taken back');
        } catch (RefundRefusedException $e) {
            self::assertSame(MeteredGates::USAGE_REFUND, $e->getMessage());
        }
        self::assertSame([OrderStatus::Fulfilled, 'paid'], [$order->refresh()->status, $payment->refresh()->status->value], 'nothing refunded');
    }

    public function testAMonthsUsageOrderIsReadInTheListsAndNothingMoreIsDoneWithIt(): void
    {
        $order = Order::query()->create([
            'user_id' => $this->ali->id,
            'type' => OrderType::Usage,
            'status' => OrderStatus::Fulfilled,
            'traffic_bytes' => 5 * 1024 ** 3,
            'amount' => '25000.00',
            'fulfilled_at' => now(),
        ]);
        $payment = $this->service(PaymentService::class)->recordUsage($order);

        $list = $this->decode($this->get('/api/admin/orders?type=usage'));
        self::assertSame([[$order->id, 'usage', '25000.00', 5 * 1024 ** 3, null, null, null]], array_map(static fn(array $row): array => [$row['id'], $row['type'], $row['amount'], $row['traffic_bytes'], $row['plan'], $row['server'], $row['subscription']], $list['orders']));
        self::assertSame([1, 0], [$list['meta']['sold'], $list['meta']['stuck']]);
        self::assertSame('25000.00', $list['meta']['sold_amount']);
        self::assertSame([$payment->id], array_column($this->decode($this->get('/api/admin/payments'))['payments'], 'id'));
        self::assertSame([], array_keys(array_filter($list['orders'][0]['actions'])), 'no retry, no cancel');
        self::assertSame(422, $this->postJson("/api/admin/orders/{$order->id}/retry")->getStatusCode());
        self::assertSame(422, $this->postJson("/api/admin/orders/{$order->id}/cancel", ['note' => 'اشتباه'])->getStatusCode());
        self::assertSame([OrderStatus::Fulfilled, 'paid'], [$order->refresh()->status, $payment->refresh()->status->value]);
        self::assertStringContainsString('سفارش پرداخت‌شده: ۱', $this->service(UserManagement::class)->card($this->ali, $this->admin(['telegram_id' => 4040])));
    }

    public function testTheRefundOfItsPurchaseTakesTheServiceWithIt(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $payment = $this->paidPurchaseOf($metered);
        $open = $this->openCharge($this->ali);
        // A GB used since its last reading.
        $this->clientUsed($metered, Traffic::GIGABYTE);

        $refunded = $this->postJson("/api/admin/payments/{$payment->id}/refund", []);

        self::assertSame(200, $refunded->getStatusCode(), (string) $refunded->getBody());
        self::assertSame([['debit', '5000.00', '-5000.00'], ['credit', '50000.00', '45000.00']], WalletTransaction::query()->where('user_id', $this->ali->id)->orderBy('id')->get()->map(static fn(WalletTransaction $line): array => [$line->type->value, $line->amount, $line->balance_after])->all(), 'what it used last charged first, then its creation fee whole');
        self::assertNull(Subscription::query()->find($metered->id), 'the service went with its purchase');
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_m']], FakeProvider::$deleted, 'its client off its panel');
        $this->assertGathered($this->ali, $open);
    }

    public function testSupportsDeleteOfTheirLastGathersTheirCharges(): void
    {
        $first = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_1');
        $last = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_2');
        $open = $this->openCharge($this->ali);

        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$first->id}/delete", [])->getStatusCode());
        self::assertNull($open->refresh()->order_id, 'one left: its month ends as every month does');

        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$last->id}/delete", [])->getStatusCode());
        $this->assertGathered($this->ali, $open);
    }

    /** The creation fee of the service, paid by card and delivered: its purchase order. */
    private function paidPurchaseOf(Subscription $service): Payment
    {
        $order = $this->purchaseOrder($this->ali, $this->usage, $this->server, [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'fulfilled_at' => now(),
        ]);

        return Payment::query()->create([
            'order_id' => $order->id,
            'payment_method_id' => $this->cardMethod()->id,
            'status' => 'paid',
            'amount' => $order->amount,
            'paid_at' => now(),
        ]);
    }
}
