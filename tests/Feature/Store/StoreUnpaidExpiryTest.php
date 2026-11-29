<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Store\Models\Website;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;

/**
 * An unpaid order on the website at a short «مهلت سفارش پرداخت‌نشده» (30 minutes): a receipt that loses to the expiry in
 * the same moment is told the deadline passed, as a late one is; `pay_until` is none once it is past.
 */
final class StoreUnpaidExpiryTest extends HttpTestCase
{
    /** A PNG of one pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private Website $website;
    private Server $server;
    private Plan $plan;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $customer = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->card = $this->cardMethod();
        $this->bearer($this->customerSession($customer));
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
    }

    public function testAReceiptThatLosesToTheExpiryInTheSameMomentIsToldTheDeadlinePassed(): void
    {
        $payment = $this->transfer();
        Carbon::setTestNow(now()->addMinutes(31));

        // The expiry drops the order once the receipt was found awaited, before it is taken.
        $dropped = false;
        $response = $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$dropped, $payment): void {
            if (!$dropped && str_contains($query->sql, 'payment_method_users')) {
                $dropped = true;
                self::assertTrue($this->service(PaymentService::class)->expire(Order::query()->findOrFail($payment->order_id), now()->subMinutes(30)));
            }
        }, fn(): ResponseInterface => $this->sendReceipt($payment));

        self::assertTrue($dropped);
        $this->assertRefusedUnder('status', PaymentService::RECEIPT_ORDER_EXPIRED, $response);
        self::assertSame([PaymentStatus::Cancelled, null], [$payment->refresh()->status, $payment->receipt_path]);
    }

    public function testPayUntilIsNoneOnceItIsPast(): void
    {
        $this->transfer();

        self::assertSame('2026-11-14T10:30:00+00:00', $this->order()['pay_until']);
        Carbon::setTestNow(now()->addMinutes(35));
        self::assertSame(OrderStatus::Pending->value, $this->order()['status'], 'the expiry has not run yet');
        self::assertNull($this->order()['pay_until'], 'a deadline already past is none');
    }

    /** @return array<string, mixed> The customer's latest order as the Store API presents it. */
    private function order(): array
    {
        return $this->decode($this->get($this->storeApi($this->website, '/orders')))['orders'][0];
    }

    private function transfer(): Payment
    {
        $response = $this->placeOrder($this->website, $this->plan, $this->server, $this->card, key: 'card-' . random_int(1, 1_000_000));
        $id = $this->decode($response)['checkout']['transfer']['payment_id'] ?? self::fail((string) $response->getBody());

        return Payment::query()->findOrFail($id);
    }

    private function sendReceipt(Payment $payment): ResponseInterface
    {
        return $this->upload($this->storeApi($this->website, "/payments/{$payment->id}/receipt"), 'file', 'receipt.png', (string) base64_decode(self::PNG));
    }
}
