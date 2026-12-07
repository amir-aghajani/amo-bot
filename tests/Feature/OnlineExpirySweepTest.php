<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Enums\CancelOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PayDeadline;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;

/**
 * «مهلت سفارش پرداخت‌نشده» at 10 and 30 minutes beside the online gateways: no callback reaches the shop (lost, or the
 * customer never came back through a browser return), so the scheduler's asks are all that tell it what came of a
 * payment. Each case runs minute by minute — the online task every minute, the expiry on its 10-minute grid at every
 * phase against the order —: no order is dropped while the shop still asks its gateway, so money that comes after the
 * page closed buys the order, never the wallet. A held answer that comes after its order closed is support's to see.
 */
final class OnlineExpirySweepTest extends HttpTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;
    private Carbon $t0;
    private int $phase = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // The fakes stamp page ends with the real clock (time()): the test clock starts at the real minute.
        $this->t0 = Carbon::now()->startOfMinute();
        Carbon::setTestNow($this->t0);
        $this->fakePanel();
        $this->telegram();
        $this->withoutQr();
        $this->reportGroup();
        $this->ali = $this->customer(['username' => 'ali_expiry']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['price' => '150000.00'], $this->server);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function runs(): iterable
    {
        foreach (['atlas-review', 'zarinpal', 'nowpayments', 'aban', 'cubepay-late', 'rikhtam-late'] as $scenario) {
            foreach ([10, 30] as $lifetime) {
                foreach (range(0, 9) as $phase) {
                    yield "{$scenario} L{$lifetime} p{$phase}" => [$scenario, $lifetime, $phase];
                }
            }
        }
    }

    /**
     * - atlas-review: AtlasPay's 20-minute page, the transfer at 19:30 (after the last ask while it was open), a receipt
     *   AtlasPay reviews, confirmed at minute 50;
     * - zarinpal: paid at 14:30 of the 15 minutes the shop gives its page, the customer never back through the return;
     * - nowpayments: the coin on its chain at 58:30 of the 60-minute invoice, NOWPayments' one notice naming the payment
     *   then (the only way it names one), finished at minute 80 with no notice;
     * - aban: paid at 29:30;
     * - cubepay-late: CubePay matches the bank's text at minute 33, after its 30-minute page closed (its late receipts);
     * - rikhtam-late: a coin picked at minute 55 of Rikhtam's 60-minute page, its address taking money until minute 90,
     *   paid at minute 70 — within the shop's late hours.
     */
    #[DataProvider('runs')]
    public function testMoneyThatComesAfterThePageClosedBuysTheOrder(string $scenario, int $lifetime, int $phase): void
    {
        $payment = $this->scenario($scenario, $lifetime, $phase);

        $order = $payment->order->refresh();
        self::assertSame(
            [OrderStatus::Fulfilled, PaymentStatus::Paid, false, 1, '0.00', 0],
            [$order->status, $payment->status, $payment->wentToWallet(), Subscription::query()->count(), $this->ali->refresh()->balance(), ReportMessage::query()->where('topic', Topic::Wallet->value)->count()],
            'delivered, never dropped into the wallet',
        );
    }

    /** @return iterable<string, array{int, int}> */
    public static function phases(): iterable
    {
        foreach ([10, 30] as $lifetime) {
            foreach (range(0, 9) as $phase) {
                yield "L{$lifetime} p{$phase}" => [$lifetime, $phase];
            }
        }
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function lastLateMinutes(): iterable
    {
        foreach ([10, 30] as $lifetime) {
            foreach ([110, 118, 119] as $after) {
                foreach ([0, 3, 6, 9] as $phase) {
                    yield "L{$lifetime} paid close+{$after} p{$phase}" => [$lifetime, $after, $phase];
                }
            }
        }
    }

    /**
     * Zarinpal, no callback: the gateway confirms the money `$after` minutes after the page closed — in the last minutes of
     * the two late hours, after the task's last ask while they ran found it still pending. The order waits for the task's
     * ask after the late hours (it is still pending), which finds the money.
     */
    #[DataProvider('lastLateMinutes')]
    public function testMoneyConfirmedInTheLastLateMinutesBuysTheOrder(int $lifetime, int $after, int $phase): void
    {
        $this->phase = $phase;
        $this->lifetime($lifetime);
        $this->config(['app.url' => 'http://shop.example']);
        $zarinpal = $this->zarinpal();
        $payment = $this->buyNow($this->zarinpalMethod());
        $closes = (int) round($this->t0->diffInMinutes($payment->refresh()->link_expires_at));
        $this->tick($closes + 140, [$closes + $after => fn() => $zarinpal->pay($zarinpal->onlyPayment())]);

        $payment->refresh();
        self::assertSame([OrderStatus::Fulfilled, PaymentStatus::Paid, false], [$payment->order->refresh()->status, $payment->status, $payment->wentToWallet()]);
    }

    /**
     * A renewal of a service support handed to another customer while its page was open (the transfer left it): once the
     * page closed, no money can buy it — the task drops it at once, not after the late hours, and money that comes after
     * goes to the wallet instead of to a delivery that would fail.
     */
    public function testARenewalOfAServiceHandedOnGoesOnceItsPageClosed(): void
    {
        $this->lifetime(10);
        $this->config(['app.url' => 'http://shop.example']);
        $zarinpal = $this->zarinpal();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_expiry_1'));
        $order = Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Pending, 'plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'subscription_id' => $service->id, 'amount' => '150000.00']);
        $payment = $this->service(PaymentService::class)->createForOrder($order, $this->zarinpalMethod())['payment'];
        $closes = (int) round($this->t0->diffInMinutes($payment->refresh()->link_expires_at));

        Carbon::setTestNow($this->t0->copy()->addMinutes(5));
        $bob = $this->customer(['username' => 'bob_expiry', 'telegram_id' => 777001]);
        Subscription::query()->whereKey($service->id)->update(['user_id' => $bob->id]);
        self::assertFalse($this->service(PaymentService::class)->expire($order->refresh(), now()), 'its page open: left by the transfer');

        Carbon::setTestNow($this->t0->copy()->addMinutes($closes + 5));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status, 'its page closed: no money can buy it');

        Carbon::setTestNow($this->t0->copy()->addMinutes($closes + 6));
        $zarinpal->pay($zarinpal->onlyPayment());
        Carbon::setTestNow($this->t0->copy()->addMinutes($closes + 20));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([true, '150000.00'], [$payment->refresh()->wentToWallet(), $this->ali->refresh()->balance()], 'the late money is the customer\'s, in the wallet');
    }

    /** @return iterable<string, array{int, int}> */
    public static function somePhases(): iterable
    {
        foreach ([10, 30] as $lifetime) {
            foreach ([0, 3, 6, 9] as $phase) {
                yield "L{$lifetime} p{$phase}" => [$lifetime, $phase];
            }
        }
    }

    /**
     * Rikhtam: a coin picked at minute 55 of its 60-minute page, its address taking money until minute 300 — past the
     * page and the shop's two late hours —, paid at minute 250. Rikhtam's own end becomes the page's: the shop asks on,
     * and the order waits for the money.
     */
    #[DataProvider('somePhases')]
    public function testRikhtamsOwnLaterEndKeepsTheOrderPastTheLateHours(int $lifetime, int $phase): void
    {
        $payment = $this->scenario('rikhtam-beyond', $lifetime, $phase);

        self::assertSame(
            [OrderStatus::Fulfilled, PaymentStatus::Paid, false, 1, '0.00'],
            [$payment->order->refresh()->status, $payment->status, $payment->wentToWallet(), Subscription::query()->count(), $this->ali->refresh()->balance()],
        );
    }

    /** AtlasPay confirms less than asked at 19:30 (an underpayment its customer accepted): held for support, its order kept. */
    #[DataProvider('phases')]
    public function testAnUnderpaymentIsHeldWithItsOrderKept(int $lifetime, int $phase): void
    {
        $payment = $this->scenario('atlas-short', $lifetime, $phase);

        self::assertSame([OrderStatus::Pending, true, 1, '0.00', 0], [
            $payment->order->refresh()->status,
            OnlinePayments::awaitsSupport($payment),
            Payment::whereHeld(Payment::query())->count(),
            $this->ali->refresh()->balance(),
            // Its order still waits: the customer hears of it as they ask or pay again, never unprompted.
            Notification::query()->where('type', NoticeType::PaymentHeld->value)->count(),
        ]);
    }

    /** After the page closed, while the shop still asks its gateway, the order has no deadline: nothing drops it meanwhile. */
    public function testAClosedPageStillAskedAboutHasNoDeadline(): void
    {
        $this->lifetime(10);
        $this->zarinpal();
        $payment = $this->buyNow($this->zarinpalMethod());
        $deadline = $this->service(PayDeadline::class);

        foreach ([5, 16, 60, 134] as $minute) {
            Carbon::setTestNow($this->t0->copy()->addMinutes($minute));
            self::assertNull($deadline->of(Order::query()->with('payments.method')->findOrFail($payment->order_id)), "minute {$minute}");
        }
        // Past the late hours, still pending: its last ask is due (the task closes it then), so the order still waits.
        Payment::query()->whereKey($payment->id)->update(['checked_at' => $this->t0->copy()->addMinutes(130)]);
        Carbon::setTestNow($this->t0->copy()->addMinutes(140));
        self::assertNull($deadline->of(Order::query()->with('payments.method')->findOrFail($payment->order_id)));
        // That ask closed it: the shop asks no more, and the order may go.
        Payment::query()->whereKey($payment->id)->update(['status' => PaymentStatus::Failed->value]);
        self::assertNotNull($deadline->of(Order::query()->with('payments.method')->findOrFail($payment->order_id)));
    }

    /**
     * The order paid from the wallet while its AtlasPay page was open (that payment cancelled with nobody's name on it);
     * AtlasPay then confirms an underpayment on that page: support's queue lists it, the dashboard counts it, the customer
     * who asks is told it is with support, and «لغو پرداخت» — support's word that it is settled — takes it off the queue.
     */
    public function testAHeldAnswerAfterItsOrderClosedIsListedForSupport(): void
    {
        $this->config(['app.url' => 'http://shop.example']);
        $atlas = $this->atlasPay();
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $payment = $this->service(PaymentService::class)->createForOrder($order, $this->atlasPayMethod())['payment'];
        $this->wallet($this->ali, '150000.00');
        $this->service(PaymentService::class)->createForOrder($order->refresh(), $this->walletMethod());
        self::assertSame([PaymentStatus::Cancelled, null], [$payment->refresh()->status, $payment->reviewer]);

        Carbon::setTestNow($this->t0->copy()->addMinutes(5));
        $atlas->payShort($atlas->onlyOrder(), 140000);
        $this->service(OnlinePaymentsTask::class)->run();

        $payment->refresh();
        self::assertTrue(OnlinePayments::isHeld($payment));
        self::assertContains(self::text(BotText::PaymentHeld, ['order' => $order->id]), $this->telegram()->sentTo((int) $this->ali->telegram_id), 'the customer is told unprompted that support is checking it');
        self::assertSame(1, Notification::query()->where('type', NoticeType::PaymentHeld->value)->count(), 'and their notices on the website keep it');
        self::assertSame(1, Payment::whereHeld(Payment::query())->count(), 'the held tab lists it');
        $this->loginAsAdmin();
        self::assertSame(1, $this->decode($this->get('/api/admin/dashboard'))['attention']['held_payments'], 'the dashboard counts it');
        $actions = $this->service(PaymentActions::class);
        self::assertTrue($actions->allowed($payment)['cancel'], '«لغو پرداخت» settles it for support');
        $report = (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
        self::assertStringContainsString('پیش‌تر بسته شده بود', $report, 'the report says its order had closed');

        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('the customer who asks is told it is with support');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        // On the website: the payment shows held, and its check sends the customer to support.
        $website = $this->website();
        $this->bearer($this->customerSession($this->ali));
        $shown = $this->decode($this->get($this->storeApi($website, '/orders')))['orders'][0]['payments'];
        self::assertSame([true], array_column(array_filter($shown, static fn(array $row): bool => $row['id'] === $payment->id), 'held'));
        $this->assertRefusedUnder('status', sprintf(PaymentHeldException::MESSAGE, $order->id), $this->send('POST', $this->storeApi($website, "/payments/{$payment->id}/check")));
        $this->bearer(null);

        self::assertSame(CancelOutcome::Alone, $this->service(PaymentService::class)->cancel($payment, 'root', null));
        $payment->refresh();
        self::assertSame([PaymentStatus::Cancelled, 'root', 0], [$payment->status, $payment->reviewer, Payment::whereHeld(Payment::query())->count()]);
        self::assertFalse($actions->allowed($payment)['cancel']);
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment), 'support settled it: a closed page now');
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, 'what the wallet paid stands');
    }

    /**
     * Runs a scenario with the unpaid lifetime `$lifetime` minutes and the expiry's grid at `$phase`; the payment as it
     * ends, read afresh.
     */
    private function scenario(string $scenario, int $lifetime, int $phase): Payment
    {
        $this->phase = $phase;
        $this->lifetime($lifetime);
        $this->config(['app.url' => in_array($scenario, ['cubepay-late', 'rikhtam-late', 'rikhtam-beyond', 'nowpayments'], true) ? 'https://shop.example' : 'http://shop.example', 'telegram.username' => 'amo_shop_bot']);
        switch ($scenario) {
            case 'rikhtam-late':
                $rikhtam = $this->rikhtam();
                $payment = $this->buyNow($this->rikhtamMethod());
                $until = $this->t0->copy()->addMinutes(90)->getTimestamp();
                $this->tick(100, [55 => fn() => $rikhtam->pick($rikhtam->onlyInvoice(), 'usdt_ton', $until), 70 => fn() => $rikhtam->pay($rikhtam->onlyInvoice())]);
                break;
            case 'rikhtam-beyond':
                $rikhtam = $this->rikhtam();
                $payment = $this->buyNow($this->rikhtamMethod());
                $until = $this->t0->copy()->addMinutes(300)->getTimestamp();
                $this->tick(270, [55 => fn() => $rikhtam->pick($rikhtam->onlyInvoice(), 'usdt_ton', $until), 250 => fn() => $rikhtam->pay($rikhtam->onlyInvoice())]);
                break;
            case 'atlas-review':
                $atlas = $this->atlasPay();
                $payment = $this->buyNow($this->atlasPayMethod());
                $this->tick(75, [19 => fn() => $atlas->review($atlas->onlyOrder()), 50 => fn() => $atlas->pay($atlas->onlyOrder())]);
                break;
            case 'atlas-short':
                $atlas = $this->atlasPay();
                $payment = $this->buyNow($this->atlasPayMethod());
                $this->tick(60, [19 => fn() => $atlas->payShort($atlas->onlyOrder(), 140000)]);
                break;
            case 'zarinpal':
                $zarinpal = $this->zarinpal();
                $payment = $this->buyNow($this->zarinpalMethod());
                $this->tick(60, [14 => fn() => $zarinpal->pay($zarinpal->onlyPayment())]);
                break;
            case 'nowpayments':
                $now = $this->nowPayments();
                $payment = $this->buyNow($this->nowPaymentsMethod());
                $this->tick(110, [58 => function () use ($now): void {
                    $id = $now->pick($now->onlyInvoice());
                    $now->confirming($id);
                    self::assertSame(200, $this->notice($now->ipn($id))->getStatusCode());
                }, 80 => fn() => $now->finish((int) array_key_first($now->payments))]);
                break;
            case 'aban':
                $aban = $this->aban();
                $payment = $this->buyNow($this->abanMethod());
                $this->tick(60, [29 => fn() => $aban->pay($aban->onlyInvoice())]);
                break;
            default:
                $cube = $this->cubePay();
                $payment = $this->buyNow($this->cubePayMethod());
                $this->tick(70, [33 => fn() => $cube->pay($cube->onlyOrder())]);
        }

        return $payment->refresh();
    }

    /**
     * NOWPayments' notice of one of its payments, posted to the shop's address for its notices as it sends it.
     *
     * @param array{body: string, headers: array<string, string>} $notice
     */
    private function notice(array $notice): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . str_replace('{driver:[a-z0-9]+}', 'nowpayments', Urls::PAYMENT_WEBHOOK))
            ->withBody((new StreamFactory())->createStream($notice['body']));
        foreach ($notice['headers'] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->http()->handle($request);
    }

    private function lifetime(int $minutes): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', $minutes, Bot::MAIN);
    }

    private function buyNow(PaymentMethod $method): Payment
    {
        return $this->service(PaymentService::class)->createForOrder($this->purchaseOrder($this->ali, $this->plan, $this->server), $method)['payment'];
    }

    /**
     * Minutes 1..`$to` after t0: the online task each minute, then that minute's event 30 s later (after the ask), then
     * the expiry on its 10-minute grid shifted by the phase.
     *
     * @param array<int, \Closure(): void> $events
     */
    private function tick(int $to, array $events): void
    {
        for ($minute = 1; $minute <= $to; $minute++) {
            Carbon::setTestNow($this->t0->copy()->addMinutes($minute));
            $this->service(OnlinePaymentsTask::class)->run();
            if (isset($events[$minute])) {
                Carbon::setTestNow($this->t0->copy()->addMinutes($minute)->addSeconds(30));
                ($events[$minute])();
                Carbon::setTestNow($this->t0->copy()->addMinutes($minute));
            }
            if (($minute + $this->phase) % 10 === 0) {
                $this->service(ExpireOrdersTask::class)->run();
            }
        }
    }
}
