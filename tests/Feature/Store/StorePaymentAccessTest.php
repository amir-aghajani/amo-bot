<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Exceptions\ReceiptBlockedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Store\Models\Website;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeCubePay;

/**
 * The website and the mini app follow who may use a payment method (MethodAccess) as the bot does: the methods listed for
 * the customer, the checkout (a blocked one refused in words of its own, an allowed one paid while it is off — an online
 * gateway's page too), a receipt for a blocked customer's open payment refused, one sent after its order was dropped
 * unpaid told so; and an unpaid order says until when it may be paid (`pay_until`).
 */
final class StorePaymentAccessTest extends HttpTestCase
{
    /** A PNG of one pixel. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** The block list's refusal, naming the method — the one wording of the website and the mini app. */
    private const BLOCKED = '«کارت به کارت (ملت)» برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام دهید.';
    private const NOT_PAYABLE = 'این روش پرداخت برای این سفارش در دسترس نیست.';

    private Website $website;
    private User $customer;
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
        $this->customer = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->card = $this->cardMethod();
        $this->bearer($this->customerSession($this->customer));
    }

    public function testTheMethodsListedAreThoseTheCustomerMayUse(): void
    {
        $off = $this->cardMethod('کارت ویژه', overrides: ['enabled' => false]);
        $aged = $this->cardMethod('کارت قدیمی‌ها', overrides: ['min_account_days' => 30]);
        $this->rule($off, MethodRule::Allow);

        self::assertSame([$this->walletMethod()->id, $this->card->id, $off->id], $this->listed(), 'their account is new: not the one asking 30 days');

        $this->rule($this->card, MethodRule::Block);
        $this->customer->forceFill(['created_at' => now()->subDays(31)])->save();
        self::assertSame([$this->walletMethod()->id, $off->id, $aged->id], $this->listed());
    }

    public function testACheckoutWithABlockedMethodIsRefusedAndAnAllowedOneIsPaidWhileItIsOff(): void
    {
        $this->rule($this->card, MethodRule::Block);
        $this->assertRefusedUnder('method_id', self::BLOCKED, $this->placeOrder($this->website, $this->plan, $this->server, $this->card));
        self::assertSame(0, Order::query()->count());

        // Each refusal in words of its own, naming the method.
        $off = $this->cardMethod('کارت ویژه', overrides: ['enabled' => false, 'min_account_days' => 400]);
        $this->assertRefusedUnder('method_id', '«کارت ویژه» فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.', $this->placeOrder($this->website, $this->plan, $this->server, $off, key: 'key-2'));
        $aged = $this->cardMethod('کارت قدیمی‌ها', overrides: ['min_account_days' => 30]);
        $this->assertRefusedUnder('method_id', '«کارت قدیمی‌ها» برای حساب‌های تازه فعال نیست؛ روش دیگری انتخاب کنید.', $this->placeOrder($this->website, $this->plan, $this->server, $aged, key: 'key-4'));
        $outside = PaymentMethod::query()->where('driver', 'outside')->firstOrFail();
        $this->assertRefusedUnder('method_id', self::NOT_PAYABLE, $this->placeOrder($this->website, $this->plan, $this->server, $outside, key: 'key-5'));
        self::assertSame(0, Order::query()->count());

        $this->rule($off, MethodRule::Allow);
        $response = $this->placeOrder($this->website, $this->plan, $this->server, $off, key: 'key-3');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('transfer', $this->decode($response)['checkout']['outcome']);
        self::assertSame($off->id, Payment::query()->sole()->payment_method_id);
    }

    /**
     * A free order never fails on who may use a method: listed at 0 and taken whatever the customer's block list and
     * account age — the wallet settles it, switched off or not (the mini app's «دریافت رایگان»).
     */
    public function testAFreeOrderIsTakenWhateverTheCustomersRulesWhileTheWalletIsOff(): void
    {
        $free = $this->plan(['name' => 'رایگان', 'price' => '0.00'], $this->server);
        $this->walletMethod()->forceFill(['enabled' => false])->save();
        $this->card->forceFill(['min_account_days' => 30])->save();
        $off = $this->cardMethod('کارت خاموش', overrides: ['enabled' => false]);
        $this->customer->forceFill(['created_at' => now()->subDay()])->save();

        $atZero = fn(): array => array_column($this->decode($this->get($this->storeApi($this->website, '/payment-methods?for=purchase&amount=0')))['methods'], 'id');
        self::assertSame([], $this->listed(), 'any amount: nothing open to a day-old account');
        self::assertSame([$this->card->id], $atZero(), 'a free order: every way switched on, the switched-off one not');

        $response = $this->placeOrder($this->website, $free, $this->server, $this->card, ['expected_amount' => '0']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('settled', $this->decode($response)['checkout']['outcome']);

        $this->rule($this->card, MethodRule::Block);
        self::assertSame([$this->card->id], $atZero(), 'blocked: still named for nothing to pay');
        $response = $this->placeOrder($this->website, $free, $this->server, $this->card, ['expected_amount' => '0'], key: 'key-2');
        self::assertSame('settled', $this->decode($response)['checkout']['outcome'], (string) $response->getBody());
        self::assertSame(0, Payment::query()->where('payment_method_id', $this->card->id)->count(), 'the wallet settled both');
        self::assertSame(2, Order::query()->count());
        self::assertNotContains($off->id, $atZero());
    }

    public function testAnOnlineGatewaysPageOpensForAnAllowedCustomerWhileItIsOffAndNeverForABlockedOne(): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $gateway = $this->cubePayMethod(overrides: ['enabled' => false]);

        $this->assertRefusedUnder('method_id', '«پرداخت آنلاین» فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.', $this->placeTopUp($this->website, 50000, $gateway));

        $this->rule($gateway, MethodRule::Allow);
        $response = $this->placeTopUp($this->website, 50000, $gateway, 'top-up-2');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('link', $this->decode($response)['checkout']['outcome']);

        $this->rule($gateway, MethodRule::Block);
        $order = $this->topUpOrder($this->customer, '60000');
        try {
            $this->service(PaymentService::class)->createForOrder($order, $gateway);
            self::fail('a blocked customer gets no page');
        } catch (MethodUnavailableException $e) {
            self::assertTrue($e->isBlocked());
        }
        self::assertSame(0, $order->payments()->count(), 'nothing opened on the gateway');
        self::assertInstanceOf(FakeCubePay::class, $this->cubePay());
    }

    public function testABlockedCustomersReceiptForAnOpenPaymentIsRefusedAndTheirReceiptInReviewWaits(): void
    {
        $payment = $this->transfer();
        $this->rule($this->card, MethodRule::Block);

        $this->assertRefusedUnder('status', sprintf(ReceiptBlockedException::MESSAGE, $payment->order_id), $this->sendReceipt($payment));
        self::assertSame([PaymentStatus::Pending, null], [$payment->refresh()->status, $payment->receipt_path]);

        // However it comes, the payment takes no receipt of theirs.
        try {
            $this->service(PaymentService::class)->submitUpload($payment, 'x.png', null, null);
            self::fail('refused as it is taken too');
        } catch (ReceiptBlockedException) {
            self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        }
    }

    public function testAReceiptSentAfterItsOrderWasDroppedUnpaidIsToldTheDeadlinePassed(): void
    {
        $payment = $this->transfer();
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);

        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(ExpireOrdersTask::class)->run();

        $this->assertRefusedUnder('status', PaymentService::RECEIPT_ORDER_EXPIRED, $this->sendReceipt($payment));
    }

    public function testAnUnpaidOrderSaysUntilWhenItMayBePaid(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $payment = $this->transfer();
        Carbon::setTestNow(now()->addMinutes(10));
        $payment->touch();

        $order = $this->decode($this->get($this->storeApi($this->website, '/orders')))['orders'][0];
        self::assertSame('2026-11-14T10:40:00+00:00', $order['pay_until'], 'thirty minutes after it was last touched');

        // A receipt in review keeps it: nothing drops it meanwhile.
        $this->sendReceipt($payment);
        self::assertNull($this->decode($this->get($this->storeApi($this->website, '/orders')))['orders'][0]['pay_until']);
    }

    /** @return list<int> The ids of the ways to pay a purchase the website lists for the customer. */
    private function listed(): array
    {
        $response = $this->get($this->storeApi($this->website, '/payment-methods?for=purchase'));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return array_column($this->decode($response)['methods'], 'id');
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

    private function rule(PaymentMethod $method, MethodRule $rule): void
    {
        PaymentMethodUser::query()->updateOrCreate(['payment_method_id' => $method->id, 'user_id' => $this->customer->id], ['rule' => $rule, 'note' => null, 'created_by' => 'admin']);
    }
}
