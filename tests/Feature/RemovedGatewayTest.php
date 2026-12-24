<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Sorting;
use App\Core\Security\Encrypter;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RequestKey;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\Settings;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * A shop that had a Plisio method when Plisio's driver was taken out of AmoBot (0.11.5): its row, switched on, and a
 * payment still pending on its page, as Plisio's form and gateway left them. Nothing of Plisio's is left to read them:
 * the row is listed as any of a driver no longer installed — no kind, no summary, no settings shown —, only switched
 * off or deleted (not while a payment was made with it); no checkout offers it, in the bot or on the website, not even
 * to a customer on its allow list, and its open order is paid another way as any is; no new one can be added; its
 * webhooks are not heard; the online task never asks about its payment, whose order goes once the review hours after
 * its page closed are over. Asking about the payment itself (OnlinePayments::check()) is OnlinePaymentsTest's.
 */
final class RemovedGatewayTest extends HttpTestCase
{
    /** The merchant's secret key Plisio's form kept, encrypted. */
    private const KEY = 'pl_sk_7Hq2Xw9Lm4Rt8Vb3Nc6Zd1Fg5Jk0Ps';

    private User $ali;
    private PaymentMethod $plisio;
    private Payment $payment;
    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->telegram();
        $this->t0 = Carbon::now()->startOfMinute();
        Carbon::setTestNow($this->t0);
        $this->ali = $this->customer(['username' => 'ali_r']);
        $this->plisio = $this->plisioRow('رمزارز (Plisio)');
        // Opened on Plisio's 60-minute invoice before the driver went.
        $this->payment = Payment::query()->create([
            'order_id' => $this->topUpOrder($this->ali, '150000.00')->id,
            'payment_method_id' => $this->plisio->id,
            'status' => PaymentStatus::Pending,
            'amount' => '150000.00',
            'reference' => '6f0b2c9a1e4d7f3b5a8c0e2d',
            'link' => 'https://plisio.net/invoice/6f0b2c9a1e4d7f3b5a8c0e2d',
            'link_expires_at' => $this->t0->copy()->addMinutes(60),
            'invoice' => ['txn_id' => '6f0b2c9a1e4d7f3b5a8c0e2d', 'usd' => '1.58', 'rate' => 95000],
        ]);
    }

    public function testTheRowIsListedWithNothingOfItsSettingsAndIsOnlySwitchedOffOrDeleted(): void
    {
        $this->loginAsAdmin();

        $list = $this->get('/api/admin/payment-methods');
        $row = array_column($this->decode($list)['methods'], null, 'id')[$this->plisio->id];
        self::assertSame(['plisio', 'plisio', null, false, true, 1], [$row['driver'], $row['driver_label'], $row['kind'], $row['builtin'], $row['enabled'], $row['counts']['payments']], 'listed as a driver no longer installed: no descriptor to name it');
        self::assertSame([null, [], false], [$row['summary'], $row['config'], $row['registers_webhook']], 'no driver says which of its settings are secrets: none shown');
        self::assertStringNotContainsString(self::KEY, (string) $list->getBody());
        self::assertStringNotContainsString((string) $this->plisio->config['api_key'], (string) $list->getBody(), 'not even encrypted');

        $edited = $this->putJson("/api/admin/payment-methods/{$this->plisio->id}", ['label' => 'رمزارز']);
        self::assertSame(['driver'], array_keys($this->decode($edited)['errors'] ?? []), 'its form has no driver to check it');

        $switched = $this->patchJson("/api/admin/payment-methods/{$this->plisio->id}", ['enabled' => false]);
        self::assertSame(200, $switched->getStatusCode(), (string) $switched->getBody());
        self::assertSame([false, null], [$this->decode($switched)['method']['enabled'], $this->decode($switched)['method']['kind']]);
        self::assertFalse($this->plisio->refresh()->enabled);

        self::assertSame(409, $this->deleteJson("/api/admin/payment-methods/{$this->plisio->id}")->getStatusCode(), 'its payment is read through it');
        self::assertNotNull(PaymentMethod::query()->find($this->plisio->id));
        $unused = $this->plisioRow('Plisio 2');
        self::assertSame(204, $this->deleteJson("/api/admin/payment-methods/{$unused->id}")->getStatusCode(), 'one nobody paid with goes');
        self::assertNull(PaymentMethod::query()->find($unused->id));
    }

    public function testNoPlisioMethodCanBeAddedAnyMore(): void
    {
        $this->loginAsAdmin();

        self::assertNotContains('plisio', array_column($this->decode($this->get('/api/admin/payment-methods/drivers'))['drivers'], 'key'));

        $added = $this->unchecked()->postJson('/api/admin/payment-methods', ['driver' => 'plisio', 'label' => 'Plisio', 'api_key' => self::KEY, 'clear_api_key' => false, 'usd_rate' => '95000', 'currencies' => '']);
        self::assertSame(422, $added->getStatusCode());
        self::assertArrayHasKey('driver', $this->decode($added)['errors']);
        self::assertSame(1, PaymentMethod::query()->where('driver', 'plisio')->count(), 'nothing added');
    }

    /**
     * The payments screen shows its payment as one of a driver gone — no label, kind or summary —: nothing to approve or
     * remind of; still an online payment (it has a page), so «استعلام از درگاه» is offered — what asking it does is
     * OnlinePaymentsTest's — and it may be cancelled.
     */
    public function testItsPaymentIsShownAsAnOnlineOneOfADriverGone(): void
    {
        $this->loginAsAdmin();

        $row = array_column($this->decode($this->get('/api/admin/payments'))['payments'], null, 'id')[$this->payment->id];
        self::assertSame(['plisio', null, null, null, 'pending'], [$row['gateway'], $row['gateway_label'], $row['kind'], $row['summary'], $row['status']]);
        $shown = $this->decode($this->get("/api/admin/payments/{$this->payment->id}"))['payment'];
        self::assertSame(['approve' => false, 'cancel' => true, 'remind' => false, 'check' => true], array_intersect_key($shown['actions'], ['approve' => true, 'cancel' => true, 'remind' => true, 'check' => true]));
    }

    /** Switched on, it is offered to nobody: not in the bot's checkout (PaymentMethods::forOrder()), not on the website. */
    public function testNoCheckoutOffersIt(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        foreach (OrderType::cases() as $type) {
            self::assertNotContains($this->plisio->id, array_map(static fn(PaymentMethod $method): int => $method->id, $this->service(PaymentMethods::class)->forOrder($type, '150000.00', $this->ali)), "not for {$type->value}");
        }

        $website = $this->website();
        $this->bearer($this->customerSession($this->ali));
        foreach (['purchase', 'renewal', 'wallet_topup'] as $for) {
            self::assertNotContains($this->plisio->id, array_column($this->decode($this->get($this->storeApi($website, "/payment-methods?for={$for}")))['methods'], 'id'), $for);
        }
        $placed = $this->placeOrder($website, $plan, $server, $this->plisio);
        self::assertSame(422, $placed->getStatusCode());
        self::assertArrayHasKey('method_id', $this->decode($placed)['errors']);
        self::assertSame(0, Order::query()->where('type', OrderType::Purchase->value)->count(), 'nothing ordered');

        // Its open order as the website reads it: no page to pay on.
        $order = $this->decode($this->get($this->storeApi($website, "/orders/{$this->payment->order_id}")))['order'];
        self::assertSame([[$this->payment->id, 'pending', null]], array_map(static fn(array $payment): array => [$payment['id'], $payment['status'], $payment['link']], $order['payments']));
    }

    /** A customer on its allow list is listed so on their card, but offered it no more than anyone: it takes nobody. */
    public function testItsAllowListLetsNobodyIn(): void
    {
        $this->loginAsAdmin();

        $put = $this->putJson("/api/admin/users/{$this->ali->id}/payment-methods/{$this->plisio->id}", ['rule' => 'allow']);
        self::assertSame(200, $put->getStatusCode(), (string) $put->getBody());
        $row = array_column($this->decode($this->get("/api/admin/users/{$this->ali->id}/payment-methods"))['methods'], null, 'id')[$this->plisio->id];
        self::assertSame(['plisio', null, 'allow', 'off'], [$row['driver'], $row['kind'], $row['rule'], $row['state']]);
        foreach (OrderType::cases() as $type) {
            self::assertNotContains($this->plisio->id, array_map(static fn(PaymentMethod $method): int => $method->id, $this->service(PaymentMethods::class)->forOrder($type, '150000.00', $this->ali)), "not for {$type->value}");
        }
    }

    /** Its open order is paid another way as any is: the website's top-up finds it again and shows a card for it. */
    public function testItsOpenOrderIsPaidAnotherWay(): void
    {
        $card = $this->cardMethod();
        $website = $this->website();
        $this->bearer($this->customerSession($this->ali));

        $answer = $this->placeTopUp($website, '150000', $card);

        self::assertSame(200, $answer->getStatusCode(), 'an order found again, not made');
        $checkout = $this->decode($answer)['checkout'];
        self::assertSame(['transfer', $this->payment->order_id, '150000.00'], [$checkout['outcome'], $checkout['order']['id'], $checkout['transfer']['amount'] ?? null], 'the same order, by card');
        self::assertSame(PaymentStatus::Pending, $this->payment->refresh()->status, 'its Plisio payment left as it was');
    }

    public function testItsWebhooksAreNotHeard(): void
    {
        $answer = $this->unchecked()->send('POST', '/payments/webhooks/plisio', ['txn_id' => $this->payment->reference, 'status' => 'completed']);

        self::assertSame(404, $answer->getStatusCode());
        self::assertSame(PaymentStatus::Pending, $this->payment->refresh()->status);
    }

    /**
     * The online task never asks about its payment — its gateway is no online one the shop knows —, so it stays pending
     * past the late hours; the order waits out the review hours after its page closed, then goes with it.
     */
    public function testTheOnlineTaskSkipsItsPaymentWhoseOrderGoesAfterTheReviewHours(): void
    {
        $logs = $this->logs();
        // Another gateway of the shop's, whose payments the task does look for.
        $this->zarinpalMethod();
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 10, Bot::MAIN);
        $closes = $this->payment->link_expires_at;
        self::assertNotNull($closes);

        Carbon::setTestNow($closes->copy()->addHours(3));
        $this->service(OnlinePaymentsTask::class)->run();
        $this->service(ExpireOrdersTask::class)->run();
        $this->payment->refresh();
        self::assertSame([PaymentStatus::Pending, false], [$this->payment->status, OnlinePayments::isHeld($this->payment)], 'never asked, never closed for it');
        self::assertSame([], array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'could not be asked')), 'nothing tried');
        self::assertSame(OrderStatus::Pending, $this->payment->order->refresh()->status, 'kept within the review hours');

        Carbon::setTestNow($closes->copy()->addHours(48)->addMinute());
        $this->service(ExpireOrdersTask::class)->run();
        $order = $this->payment->order->refresh();
        self::assertSame([OrderStatus::Cancelled, OrderService::NOTE_EXPIRED, PaymentStatus::Cancelled], [$order->status, $order->notes, $this->payment->refresh()->status]);
    }

    /** Its switch only goes off: switched on again it would still be offered to nobody, so that is refused as its form is. */
    public function testItIsNeverSwitchedOnAgain(): void
    {
        $this->loginAsAdmin();
        $this->plisio->forceFill(['enabled' => false])->save();

        $switched = $this->patchJson("/api/admin/payment-methods/{$this->plisio->id}", ['enabled' => true]);

        self::assertSame(422, $switched->getStatusCode());
        self::assertSame([PaymentMethods::NOT_INSTALLED], $this->decode($switched)['errors']['enabled'] ?? null);
        self::assertFalse($this->plisio->refresh()->enabled);
    }

    /**
     * Asked about by support, its payment is held with a note that says why — its driver gone, not a gateway's word that
     * did not fit —, which «استعلام از درگاه» then says; its customer reads the held words instead, never support's note.
     */
    public function testAskedAboutItsPaymentIsHeldForItsDriverGone(): void
    {
        $actions = $this->service(PaymentActions::class);
        try {
            $actions->check($this->payment, $this->panelActor());
            self::fail('nothing can ask its gateway');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }

        $this->payment->refresh();
        self::assertSame([PaymentStatus::Pending, PaymentService::NOTE_GATEWAY_GONE], [$this->payment->status, $this->payment->note]);
        self::assertSame(PaymentService::NOTE_GATEWAY_GONE . '.', $actions->refusal($this->payment, 'check'));

        $website = $this->website();
        $this->bearer($this->customerSession($this->ali));
        $order = $this->decode($this->get($this->storeApi($website, "/orders/{$this->payment->order_id}")))['order'];
        self::assertSame([sprintf(PaymentHeldException::MESSAGE, $this->payment->order_id)], array_column($order['payments'], 'note'));
    }

    /**
     * One its gateway would not open (no page, failed) is still worded as the online payment it was, never as the
     * wallet's: nothing to approve by hand, nothing opened to ask about.
     */
    public function testItsPaymentNeverOpenedIsWordedAsAnOnlineOne(): void
    {
        $failed = Payment::query()->create(['order_id' => $this->payment->order_id, 'payment_method_id' => $this->plisio->id, 'status' => PaymentStatus::Failed, 'amount' => '150000.00']);
        $actions = $this->service(PaymentActions::class);

        self::assertSame(['approve' => false, 'check' => false], array_intersect_key($actions->allowed($failed), ['approve' => true, 'check' => true]));
        self::assertSame('پرداخت آنلاین تایید دستی ندارد؛ نتیجه‌اش را درگاه می‌گوید.', $actions->refusal($failed, 'approve'));
        self::assertSame('این پرداخت در درگاه باز نشد؛ چیزی برای استعلام ندارد.', $actions->refusal($failed, 'check'));
        self::assertSame('پرداخت آنلاین رسیدی ندارد؛ نتیجه‌اش را درگاه می‌گوید.', $actions->refusal($failed, 'reject'));
    }

    /**
     * A website request made again with its key, its order no longer payable by it (a renewal of a service handed to
     * another customer since), is answered by its order as it stands — and its payment of the removed driver shows no page:
     * nothing to pay on, never a failure for want of its driver.
     */
    public function testAnOrderStandingOnItsPaymentAloneIsAnsweredWithNoPage(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        $service = $this->subscription($this->customer(['username' => 'bob_k', 'telegram_id' => 7711]), $plan, $server, 'bob-1');
        $renewal = Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Pending, 'subscription_id' => $service->id, 'plan_id' => $plan->id, 'amount' => $plan->price]);
        Payment::query()->create([
            'order_id' => $renewal->id,
            'payment_method_id' => $this->plisio->id,
            'status' => PaymentStatus::Pending,
            'amount' => $renewal->amount,
            'reference' => '8a1c3e5f7b9d0f2a4c6e8a0b',
            'link' => 'https://plisio.net/invoice/8a1c3e5f7b9d0f2a4c6e8a0b',
            'link_expires_at' => $this->t0->copy()->addMinutes(60),
        ]);
        $card = $this->cardMethod();
        RequestKey::query()->create(['user_id' => $this->ali->id, 'key' => 'renew-1', 'order_id' => $renewal->id, 'payment_method_id' => $card->id]);

        $result = $this->service(Checkout::class)->pay($this->ali, $card, OrderType::Renewal, $renewal->amount, static fn(): Order => $renewal, 'renew-1');

        self::assertSame(CheckoutOutcome::Closed, $result->outcome);
        self::assertSame(OrderStatus::Pending, $renewal->refresh()->status);
        self::assertSame(1, $renewal->payments()->count(), 'nothing paid, nothing opened');
    }

    /**
     * The shop's page leading on to a gateway's own (`?go=1`, as AqayePardakht's payments are shown) leads nobody on to
     * a gateway whose driver is gone, its page open or not: the address answers as any ask of the payment does — held.
     */
    public function testItsPaymentsAddressLeadsNobodyOnToItsGateway(): void
    {
        $this->payment->forceFill(['invoice' => ['page' => 'https://plisio.net/pay/6f0b2c9a1e4d7f3b5a8c0e2d'] + $this->payment->invoice])->save();
        $path = (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($this->payment), PHP_URL_PATH);

        $page = $this->send('GET', $path . '?go=1', null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);

        self::assertSame(200, $page->getStatusCode());
        self::assertStringNotContainsString('plisio.net/pay', (string) $page->getBody());
        self::assertStringContainsString('پرداخت شما به بررسی پشتیبانی رسید', (string) $page->getBody());
        self::assertTrue(OnlinePayments::isHeld($this->payment->refresh()));
    }

    /** A Plisio row as Plisio's form kept it: its secret key encrypted, its dollar's rate and coins as they were. */
    private function plisioRow(string $label): PaymentMethod
    {
        return PaymentMethod::query()->create([
            'driver' => 'plisio',
            'label' => $label,
            'config' => ['api_key' => 'encrypted:' . $this->service(Encrypter::class)->encrypt(self::KEY), 'usd_rate' => 95000, 'currencies' => 'USDT_TRX,TRX'],
            'enabled' => true,
            'sort' => Sorting::next(PaymentMethod::class),
        ]);
    }
}
