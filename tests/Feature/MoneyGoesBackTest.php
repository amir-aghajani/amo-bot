<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\FakePayStar;

/**
 * Money a gateway hands back, as its customer reads it: a payment asked in Toman was made with a bank card, and its money
 * goes back to the account by itself; one asked in another currency was made in a coin, and may have to be claimed from an
 * email the gateway sends. The website, the shop's own page and the notice say each to its own customer — the bot's check
 * and checkout are BotOnlinePaymentTest's.
 */
final class MoneyGoesBackTest extends HttpTestCase
{
    private const TO_ACCOUNT = 'مبلغ آن را به حساب شما برمی‌گرداند';
    private const BY_EMAIL = 'ایمیلتان را ببینید';

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->customer = $this->customer();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testEachSurfaceTellsWhereTheMoneyGoes(bool $inDollars): void
    {
        [$payment, $method] = $inDollars ? $this->refundedByOxaPay() : $this->givenBackByPayStar();
        self::assertSame([$inDollars ? Currency::USD : null, PaymentService::NOTE_HELD_MONEY_BACK], [$payment->currency, $payment->note]);
        [$said, $other] = $inDollars ? [self::BY_EMAIL, self::TO_ACCOUNT] : [self::TO_ACCOUNT, self::BY_EMAIL];

        $told = $this->telegram()->sentTo((int) $this->customer->telegram_id);
        self::assertSame([self::text($inDollars ? BotText::PaymentMoneyBackEmail : BotText::PaymentMoneyBack, ['order' => $payment->order_id])], $told, 'the notice');

        try {
            $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '50000', static fn(?OrderKey $key): Order => $payment->order);
            self::fail('paid beside it');
        } catch (PaymentHeldException $e) {
            $refusal = $e->getMessage();
        }
        $page = (string) $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH), null, ['Accept' => 'text/html'])->getBody();
        self::assertStringContainsString($inDollars ? '>↩️ مبلغ پرداخت برمی‌گردد<' : '>↩️ مبلغ پرداخت به حساب شما برمی‌گردد<', $page, 'its heading');

        foreach (['notice' => $told[0], 'website' => (string) $this->service(OrderPresenter::class)->payment($payment)['note'], 'checkout' => $refusal, 'page' => $page] as $surface => $words) {
            self::assertStringContainsString($said, $words, $surface);
            self::assertStringNotContainsString($other, $words, $surface);
            self::assertStringContainsString("\u{200E}#{$payment->order_id} ", $words, $surface);
        }
    }

    /** @return array{Payment, PaymentMethod} Paid with a card, its customer never back: PayStar gives it back */
    private function givenBackByPayStar(): array
    {
        $paystar = $this->outgoingFake(FakePayStar::class);
        $method = $this->payStarMethod();
        $payment = $this->topUp($method);
        $paystar->pay($paystar->onlyPayment());
        $paystar->end($paystar->onlyPayment(), 'UNVERIFIED');

        return [$this->held($payment), $method];
    }

    /** @return array{Payment, PaymentMethod} Asked in dollars and paid in a coin: OxaPay gives it back */
    private function refundedByOxaPay(): array
    {
        $oxa = $this->oxaPay();
        $method = $this->oxaPayMethod();
        $payment = $this->topUp($method);
        $oxa->refunding($oxa->onlyInvoice());

        return [$this->held($payment), $method];
    }

    /** `$payment` asked about by the shop itself, which holds it for support and tells its customer. */
    private function held(Payment $payment): Payment
    {
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('not held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held, $e->detail);
        }

        return $payment->refresh();
    }

    /** A wallet top-up of 50,000 Toman with `$method`: its payment, opened. */
    private function topUp(PaymentMethod $method): Payment
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, 50000, $key))->payment()->refresh();
    }
}
