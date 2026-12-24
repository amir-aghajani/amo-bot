<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Rewards\Services\Cashback;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\OnlinePaymentHandler;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Enums\WalletTransactionType;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakeCubePay;

/**
 * A purchase in the bot followed to its end, whatever its messages say: from the wallet, by a card's receipt, on an online
 * gateway's page and for nothing, each makes one client on the panel with the plan's terms and one service of it, moves the
 * money to the Rial in every wallet it touches (the buyer's, their cashback, their referrer's commission) and is reported
 * once. And each way it goes wrong — the panel refuses, gives no answer, or is full by then; the money comes after the
 * order closed; the price moved since the checkout; several orders made as a first purchase and all paid —: nothing
 * delivered twice, and the money where the wiki says it is (docs/Orders-And-Payments.md, docs/Bot-Guide.md).
 */
final class BotPurchaseMoneyTest extends BotTestCase
{
    private const FRIEND = 7070;

    private Server $server;
    private Plan $plan;
    private User $ali;
    private User $referrer;
    private PaymentMethod $wallet;
    private FakeCubePay $cubePay;

    protected function setUp(): void
    {
        parent::setUp();

        // Half past midnight in Tehran, still the day before in UTC.
        Carbon::setTestNow('2026-10-13 21:00:00');
        $this->withoutQr();
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay = $this->cubePay();
        $this->reportGroup();
        $this->referralProgram();
        $this->cashbackOn();
        $this->cashbackRule(5);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['ip_limit' => 2], $this->server);
        $this->referrer = $this->customer(['telegram_id' => self::FRIEND, 'first_name' => 'Sara']);
        $this->ali = $this->wallet($this->customer(['username' => 'ali', 'referred_by' => $this->referrer->id]), '200000.00');
        $this->wallet = $this->walletMethod();
    }

    public function testFromTheWallet(): void
    {
        $this->pay($this->wallet);

        $this->assertDelivered('120000.00');
        self::assertSame([
            ['-120000.00', '80000.00', WalletService::describePayment(Payment::query()->sole())],
            ['6000.00', '86000.00', sprintf(Cashback::LINE, Order::query()->sole()->id)],
        ], $this->movedIn($this->ali), 'its price once, and 5% back');
        self::assertSame([], $this->movedIn($this->referrer), "the wallet's money earned when it was topped up");
    }

    public function testByACardOnceSupportApprovedItsReceipt(): void
    {
        $this->pay($this->cardMethod());
        $this->send($this->message(null, ['photo' => [['file_id' => 'receipt-1']]]));
        self::assertSame([[], []], [FakeProvider::$created, $this->movedIn($this->ali)], 'nothing before the review');

        $this->telegram()->reset();
        $this->service(PaymentActions::class)->approve(Payment::query()->sole(), $this->panelActor());

        $this->assertDelivered('120000.00');
        $this->assertPaidWithMoneyFromOutside();
    }

    public function testOnAnOnlineGatewaysPage(): void
    {
        $this->pay($this->cubePayMethod());
        $payment = Payment::query()->sole();
        $this->cubePay->pay((string) $payment->reference);
        self::assertSame([], FakeProvider::$created, "nothing before the gateway's word");

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));

        $this->assertDelivered('120000.00');
        $this->assertPaidWithMoneyFromOutside();
    }

    public function testTwoTapsServedInTheSameMomentPayAndDeliverOnce(): void
    {
        // Enough for both: nothing but the checkout itself keeps the second from paying.
        $this->wallet($this->ali, '500000.00');
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $pay = $this->payButton($this->plan, $this->server, $this->wallet);

        $this->whileAnotherUpdateArrives('telegram_sessions', fn() => $this->bot()->dispatch($this->tap($pay)), fn() => $this->send($this->tap($pay)));

        $this->assertDelivered('120000.00');
        self::assertSame('386000.00', $this->ali->balance());
    }

    public function testAFreePlanMovesNoMoneyAtAll(): void
    {
        $this->plan->forceFill(['price' => '0.00'])->save();
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        self::assertSame(self::text(BotText::CheckoutFree), $this->inlineKeyboard(0)[0][0]['text']);
        $take = $this->callbacks(0)[0];

        $this->send($this->tap($take));
        $this->assertDelivered('0.00');
        self::assertSame([[], []], [$this->movedIn($this->ali), $this->movedIn($this->referrer)], 'nothing paid, nothing earned');

        $this->send($this->tap($take));
        self::assertCount(1, FakeProvider::$created, 'the same button again takes no second one');
    }

    public function testAPanelThatRefusesKeepsTheMoneyWithTheOrderAndSupportsRetryDeliversIt(): void
    {
        FakeProvider::$refusing = [$this->server->id => ['createClient']];

        $this->pay($this->wallet);

        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Failed, PaymentStatus::Paid], [$order->status, Payment::query()->sole()->status]);
        self::assertSame([self::text(BotText::PayProvisionFailed)], $this->said(), 'paid, and support finishes it: nothing to pay again');
        self::assertSame([['-120000.00', '80000.00', WalletService::describePayment(Payment::query()->sole())]], $this->movedIn($this->ali), 'kept with the order, no cashback yet');
        self::assertSame([0, 1, 0], [Subscription::query()->count(), $this->reports(Topic::Errors), $this->reports(Topic::Purchases)]);

        // The customer taps again: that checkout was paid.
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->wallet)));
        self::assertSame([1, '80000.00'], [Order::query()->count(), $this->ali->balance()], 'not charged again');

        FakeProvider::$refusing = [];
        $this->telegram()->reset();
        $this->service(OrderActions::class)->retry($order->refresh());

        $this->assertDelivered('120000.00');
        self::assertSame('86000.00', $this->ali->balance(), 'the retry takes nothing, and its cashback comes now');
    }

    public function testAClientThePanelMadeWithoutAnAnswerIsTheServiceNeverMadeTwice(): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['createClient']];

        $this->pay($this->wallet);

        $this->assertDelivered('120000.00');
        self::assertSame('86000.00', $this->ali->balance());
    }

    public function testAPanelThatCouldNotBeAskedWhatItMadeIsAskedByTheRetryAndItsClientIsTheService(): void
    {
        $logs = $this->logs();
        FakeProvider::$unanswered = [$this->server->id => ['createClient']];
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout, 'deleteClient' => ConnectionFailure::Timeout]];

        $this->pay($this->wallet);

        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Failed, '80000.00', 0], [$order->status, $this->ali->balance(), Subscription::query()->count()]);
        self::assertSame([self::text(BotText::PayProvisionFailed)], $this->said(), 'never that it was not paid');
        [$made] = array_keys(FakeProvider::$clients[$this->server->id]);
        self::assertTrue($logs->hasWarningThatContains("did not say whether it made client {$made}; the order's next try looks for it there"));

        FakeProvider::$unanswered = FakeProvider::$failing = [];
        $this->service(OrderActions::class)->retry($order);

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame([1, '86000.00'], [Subscription::query()->count(), $this->ali->balance()], 'one service, paid once');
        self::assertSame([$made, [$made]], [Subscription::query()->sole()->remote_name, array_keys(FakeProvider::$clients[$this->server->id])], 'the client it made, no other');
    }

    public function testMoneyPaidOnThePageAfterTheOrderClosedGoesToTheWalletAndDeliversNothing(): void
    {
        $this->pay($this->cubePayMethod());
        $payment = Payment::query()->sole();
        $order = Order::query()->sole();
        $this->service(PaymentService::class)->cancel($payment, 'root', null);
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->cubePay->pay((string) $payment->reference);

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));

        self::assertSame([OrderStatus::Cancelled, PaymentStatus::Paid], [$order->refresh()->status, $payment->refresh()->status]);
        self::assertSame([['120000.00', '320000.00', WalletService::describeLatePayment($payment)]], $this->movedIn($this->ali));
        self::assertSame([[], 0], [FakeProvider::$created, Subscription::query()->count()]);

        Carbon::setTestNow(now()->addSeconds(6));
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame('320000.00', $this->ali->balance(), 'once');
    }

    public function testAPriceChangedSinceTheCheckoutIsSeenBeforeTheWalletPaysItAndIsWhatACardAsks(): void
    {
        $card = $this->cardMethod();
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $this->plan->forceFill(['price' => '150000.00'])->save();

        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->wallet)));
        self::assertStringContainsString(Money::format('150000'), $this->lastSaid(), 'the checkout again, at its price now');
        self::assertSame([0, '200000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing taken unseen');

        // The card's screen says what it asks before anything is transferred.
        $this->send($this->tap($this->payButton($this->plan, $this->server, $card)));
        self::assertSame([$this->cardInstructions('150000')], $this->said());

        // Changed again while its receipt is with support: the order keeps the price it asked, and brings its plan.
        $this->plan->forceFill(['price' => '900000.00'])->save();
        $this->send($this->message(null, ['photo' => [['file_id' => 'receipt-1']]]));
        $this->service(PaymentActions::class)->approve(Payment::query()->sole(), $this->panelActor());
        $this->assertDelivered('150000.00');
    }

    public function testAServerFilledSinceTheCheckoutSellsNothingAndOnePaidForMeanwhileWaitsForSupport(): void
    {
        $card = $this->cardMethod();
        $this->pay($card);
        $this->send($this->message(null, ['photo' => [['file_id' => 'receipt-1']]]));
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        // Its last place taken by someone else.
        $this->server->forceFill(['capacity' => 1])->save();
        $this->subscription($this->referrer, $this->plan, $this->server, 'sara_1');

        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->wallet)));
        self::assertSame([self::text(BotText::PlanNoServer)], $this->said());
        self::assertSame([1, '200000.00'], [Order::query()->count(), $this->ali->balance()], 'the wallet ordered nothing');

        $this->telegram()->reset();
        $this->service(PaymentActions::class)->approve(Payment::query()->sole(), $this->panelActor());
        self::assertSame(OrderStatus::Failed, Order::query()->sole()->status);
        self::assertSame([], FakeProvider::$created, 'no client past the room it has');
        self::assertSame([self::text(BotText::PayProvisionFailed)], $this->telegram()->sentTo(self::CHAT));

        $this->service(PaymentActions::class)->refund(Payment::query()->sole(), $this->panelActor(), null);
        self::assertSame('320000.00', $this->ali->balance(), 'its money to the wallet once support gives it back');
    }

    /**
     * Several plans' pages opened while none is paid, each at a newcomer's price; every one paid, then «بررسی پرداخت»
     * tapped on each, a second apart or within one: whichever way, one of them is the first purchase.
     */
    #[TestWith([false, 1], 'the oldest first, a second apart')]
    #[TestWith([true, 1], 'the newest first, a second apart')]
    #[TestWith([false, 0], 'the oldest first, within one second')]
    #[TestWith([true, 0], 'the newest first, within one second')]
    public function testOfSeveralPagesOpenedAtTheFirstPurchasePriceAndAllPaidOneIsDelivered(bool $newestFirst, int $secondsApart): void
    {
        $online = $this->cubePayMethod();
        $payments = [];
        foreach (['یک‌ماهه ویژه', 'دوماهه', 'یک‌ساله'] as $name) {
            $plan = $this->plan(['name' => $name, 'price' => '150000.00', 'first_purchase_price' => '50000.00'], $this->server);
            $this->send($this->tap($this->payButton($plan, $this->server, $online)));
            $order = Order::query()->where('plan_id', $plan->id)->sole();
            self::assertSame(['50000.00', OrderPricing::FirstPurchase], [$order->amount, $order->pricing], 'none of them paid: each may be their first');
            $payments[] = $payment = $order->payments()->sole();
            $this->cubePay->pay((string) $payment->reference);
        }

        foreach ($newestFirst ? array_reverse($payments) : $payments as $payment) {
            $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
            Carbon::setTestNow(now()->addSeconds($secondsApart));
        }

        $first = ($newestFirst ? array_reverse($payments) : $payments)[0];
        self::assertSame([$first->order_id], Order::query()->where('status', OrderStatus::Fulfilled->value)->pluck('id')->all(), 'the one asked about first');
        self::assertSame([2, 1], [Order::query()->where('status', OrderStatus::Cancelled->value)->count(), count(FakeProvider::$created)]);
        self::assertStringContainsString(self::text(BotText::PayFirstPurchaseUsed, ['order' => $payment->order_id]), implode("\n", $this->said()), 'the others are told why');
    }

    /** What a purchase left of the shop's own: its one order, payment, client, service and report, on the plan's terms. */
    private function assertDelivered(string $amount): void
    {
        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Fulfilled, $amount, $this->plan->id, $this->server->id], [$order->status, $order->amount, $order->plan_id, $order->server_id], (string) $order->notes);
        $payment = Payment::query()->sole();
        self::assertSame([PaymentStatus::Paid, $amount], [$payment->status, $payment->amount]);

        self::assertCount(1, FakeProvider::$created, 'one client');
        $spec = FakeProvider::$created[0]['spec'];
        self::assertSame([Traffic::bytesOfGb(30), 30 * 86400, 2], [$spec->totalBytes, $spec->expiry->pendingSeconds(), $spec->ipLimit], "the plan's traffic, its days from the first connection, its devices");

        $service = Subscription::query()->sole();
        self::assertSame(
            [$this->ali->id, $order->subscription_id, $this->plan->id, $this->server->id, SubscriptionStatus::Active, Traffic::bytesOfGb(30), 30 * 24, null, 2, 'https://fake.test/sub/sub-1'],
            [$service->user_id, $service->id, $service->plan_id, $service->server_id, $service->status, $service->traffic_limit_bytes, $service->duration_hours, $service->expires_at, $service->ip_limit, $service->subscription_url],
        );
        self::assertSame($service->remote_name, $spec->name);
        self::assertCount(1, array_filter($this->telegram()->sentTo(self::CHAT), static fn(string $said): bool => str_contains($said, 'https://fake.test/sub/sub-1')), 'its link sent once');
        self::assertSame(1, $this->reports(Topic::Purchases), "reported to the admins' group once");
    }

    /** The money of a card or a gateway: none out of the buyer's wallet, their cashback into it, the referrer's 10%. */
    private function assertPaidWithMoneyFromOutside(): void
    {
        $order = Order::query()->sole();
        self::assertSame([['6000.00', '206000.00', sprintf(Cashback::LINE, $order->id)]], $this->movedIn($this->ali), '5% back alone');
        self::assertSame([['12000.00', '12000.00', WalletService::describeReferral($order->payments()->sole())]], $this->movedIn($this->referrer), '10% of 120,000');
        self::assertSame('12000.00', ReferralCommission::query()->sole()->commission);
    }

    /** The checkout of the plan opened, and `$method` picked there. */
    private function pay(PaymentMethod $method): void
    {
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $this->send($this->tap($this->payButton($this->plan, $this->server, $method)));
    }

    /** @return list<array{string, string, string}> The customer's wallet lines but the fixture's: the amount («-» for one taken), the balance after it, its words */
    private function movedIn(User $user): array
    {
        return WalletTransaction::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->reject(static fn(WalletTransaction $line): bool => $line->description === 'test')
            ->map(static fn(WalletTransaction $line): array => [($line->type === WalletTransactionType::Debit ? '-' : '') . $line->amount, $line->balance_after, $line->description])->values()->all();
    }

    private function reports(Topic $topic): int
    {
        return ReportMessage::query()->where('topic', $topic->value)->count();
    }
}
