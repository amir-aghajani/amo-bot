<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * What the 0.11.1 upgrade fills in for a service from before it, read by a prorated refund (RefundQuotes) as for the same
 * service lived through since: the quote comes to the same. Plan 120,000 / 30 days / 30 GB.
 */
final class UpgradeRefundFillsTest extends HttpTestCase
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
        $this->plan = $this->plan([], $this->server);
    }

    /**
     * Unused traffic carried on: its time ran out on day 30 with 10 GB used, an extend renewal on day 32 brought it back
     * (20 GB left + 30), and by day 40 it used 5 GB more — by traffic the renewal has 25 of its 30 GB left: 100,000. From
     * before 0.11.1, the upgrade finds when it came back (the renewal) and, the renewal having carried the count on, what
     * the count had used then (what it used before the counters started afresh: 10 GB) — 100,000 too, not 60,000.
     */
    public function testAServiceBroughtBackBeforeTheUpgradeByARenewalThatCarriedItsTrafficIsQuotedAsOneBroughtBackSince(): void
    {
        $this->botSettings('renewal', ['carry_traffic' => true]);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'type' => OrderType::Purchase, 'status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'amount' => $this->plan->price,
            'fulfilled_at' => now(), 'delivered_bytes' => $this->plan->trafficBytes(), 'delivered_hours' => $this->plan->duration_hours,
        ]);
        $this->day(29, $service, 10);
        $this->day(32, $service->refresh(), 10);
        $renewal = $this->renewed($service->refresh());
        $lived = $service->refresh()->only(['counted_from', 'counted_used_bytes', 'prior_used_bytes']);
        $this->day(40, $service, 5);
        self::assertSame('100000.00', $this->quote($service));

        // As 0.11.0 left it: none of what 0.11.1 keeps.
        $service->refresh()->forceFill(['counted_from' => null, 'counted_used_bytes' => 0, 'prior_used_bytes' => 0])->save();
        Order::query()->whereKey([$purchase->id, $renewal->id])->update(['delivered_bytes' => null, 'delivered_hours' => null]);
        $db = $this->service(ConnectionInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        (require dirname(__DIR__, 2) . '/database/upgrades/0.11.1.php')($db->getSchemaBuilder(), $db);

        self::assertEquals($lived, $service->refresh()->only(['counted_from', 'counted_used_bytes', 'prior_used_bytes']), 'filled in as the renewal wrote them');
        self::assertSame(10 * Traffic::GIGABYTE, $service->counted_used_bytes);
        self::assertSame('100000.00', $this->quote($service));
    }

    private function day(int $days, Subscription $service, int $usedGb): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00')->addDays($days));
        $service->forceFill(['upload_bytes' => 0, 'download_bytes' => $usedGb * Traffic::GIGABYTE])->save();
        FakeProvider::mirror($service);
    }

    /** The service renewed (extend) from its customer's wallet. */
    private function renewed(Subscription $service): Order
    {
        $this->service(WalletService::class)->credit($service->user, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $this->plan, RenewalMethod::Extend);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);

        return $order;
    }

    private function quote(Subscription $service): string
    {
        return $this->service(RefundQuotes::class)->quote($service->refresh())->toArray()['amount'];
    }
}
