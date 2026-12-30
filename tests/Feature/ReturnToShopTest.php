<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Users\Models\User;
use Tests\HttpTestCase;
use Tests\Support\FakePayStar;

/**
 * A gateway that confirms a payment with what its customer's return names (PayStar gives back what is not confirmed in
 * ten minutes): the shop's own pages ask the customer to come back — before they pay, and once the money is in with no
 * return kept —, and ask it of no other gateway's customer.
 */
final class ReturnToShopTest extends HttpTestCase
{
    private const BEFORE = 'صفحه درگاه را نبندید';
    private const STILL_THERE = 'اگر صفحه درگاه هنوز باز است، از همان صفحه به فروشگاه برگردید';

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->customer = $this->customer();
    }

    public function testThePageLeadingOnAsksForTheReturnTheGatewayNeeds(): void
    {
        $this->outgoingFake(FakePayStar::class);

        $html = $this->browse($this->topUp($this->payStarMethod()), '?go=1');

        self::assertStringContainsString('core.paystar.ir', $html, 'the page leading on');
        self::assertStringContainsString(self::BEFORE, $html);
    }

    public function testNoOtherGatewaysCustomerIsAskedForIt(): void
    {
        $zibal = $this->zibal();
        $payment = $this->topUp($this->zibalMethod());

        $html = $this->browse($payment, '?go=1');

        self::assertStringContainsString('gateway.zibal.ir', $html, 'the page leading on');
        self::assertStringNotContainsString(self::BEFORE, $html, 'Zibal is asked by its track id, whoever came back');
        self::assertCount(1, $zibal->payments);
    }

    public function testMoneyInWithNoReturnKeptAsksWhoeverIsStillThereToComeBack(): void
    {
        $paystar = $this->outgoingFake(FakePayStar::class);
        $payment = $this->topUp($this->payStarMethod());
        $this->browse($payment, '?go=1');
        $word = $paystar->pay($paystar->onlyPayment());
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));

        // Its old «پرداخت» link, and the address asked by itself.
        foreach (['?go=1', ''] as $query) {
            $html = $this->browse($payment, $query);
            self::assertStringContainsString('دوباره پرداخت نکنید', $html);
            self::assertStringContainsString(self::STILL_THERE, $html);
        }

        // Come back, though what their return named confirmed nothing: nothing more to ask of them.
        $this->service(OnlinePayments::class)->keepReturn($payment->refresh(), ['card_number' => '111111******1111'] + $word);
        $html = $this->browse($payment, '');
        self::assertStringContainsString('دوباره پرداخت نکنید', $html);
        self::assertStringNotContainsString(self::STILL_THERE, $html);
    }

    /** A wallet top-up of 50,000 Toman with `$method`: its payment, opened. */
    private function topUp(PaymentMethod $method): Payment
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, 50000, $key))->payment()->refresh();
    }

    /** What the payment's address shows in the customer's browser. */
    private function browse(Payment $payment, string $query): string
    {
        return (string) $this->send('GET', parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH) . $query, null, ['Accept' => 'text/html'])->getBody();
    }
}
