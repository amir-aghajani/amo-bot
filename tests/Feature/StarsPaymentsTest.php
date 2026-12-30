<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Stars\StarsDriver;
use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\Drivers\Stars\StarsLog;
use App\Modules\Payments\Drivers\Stars\StarsPayments;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\BotState;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\StarsHandler;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Services\BotLifecycle;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Update\ReceivedUpdates;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Support\FakeStars;
use Tests\Support\FakeTelegram;

/**
 * Telegram Stars through the shop's own bot: whole Stars asked at the shop's dollar, on a link the bot makes; Telegram's
 * question before they move answered from the shop's own rows — yes to one payer at a time, for the open payment and the
 * Stars it asks, a word to anyone else —; what came of a payment read from the bot's transactions alone, after where they
 * ended as it was opened, whatever Telegram's word (or a forged one) says; paid twice, short, given back, late or never;
 * each shop's Stars its own bot's; and a webhook from before the bot listened for them registered again.
 */
final class StarsPaymentsTest extends BotTestCase
{
    private const PAYER = FakeStars::PAYER;

    private FakeStars $stars;
    private PaymentMethod $method;
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.webhook_secret' => 's3cret']);
        $this->stars = FakeStars::under($this->telegram());
        // 100,000 Toman a dollar, 0.013 dollars a Star: 1,300 Toman a Star.
        $this->dollar('100000');
        $this->method = $this->starsMethod();
        $this->customer = $this->customer();
    }

    public function testAPaymentAsksWholeStarsOnALinkOfTheShopsBot(): void
    {
        $this->stars->fill(3);

        $payment = $this->open();

        // 50,000 ÷ 1,300 = 38.46…
        self::assertSame([Currency::XTR, '39', '1300', '50000.00', '50000.00'], [$payment->currency, $payment->currency_amount, $payment->currency_rate, $payment->amount, $payment->getAttribute('worth')]);
        self::assertSame('https://t.me/$Slug_1-x', $payment->link);
        self::assertEquals(now()->addMinutes(StarsGateway::PAGE_MINUTES)->getTimestamp(), $payment->link_expires_at?->getTimestamp());
        self::assertSame(['payload' => $payment->reference, 'stars' => 39, 'since' => 3], array_intersect_key($payment->invoice ?? [], ['payload' => 1, 'stars' => 1, 'since' => 1]));
        $link = $this->stars->links[0];
        self::assertSame(['XTR', $payment->reference], [$link['currency'], $link['payload']]);
        self::assertSame(39, json_decode($link['prices'], true)[0]['amount'], 'whole Stars, never hundredths');
        self::assertSame([], array_intersect(['subscription_period', 'provider_token'], array_keys($link)), 'never a recurring charge');
    }

    /** Telegram asks that a buyer agree to the shop's terms before they pay: its own sheet says so, wherever it was opened. */
    public function testTheInvoiceSaysThatPayingAcceptsTheShopsTerms(): void
    {
        $payment = $this->open();

        $link = $this->stars->links[0];
        self::assertSame("سفارش \u{200E}#{$payment->order_id}", $link['title']);
        self::assertStringStartsWith("پرداخت سفارش \u{200E}#{$payment->order_id}", $link['description']);
        self::assertStringContainsString('پذیرش شرایط فروشگاه', $link['description']);
        self::assertStringContainsString("\u{200E}/terms", $link['description']);
    }

    /** An order is named by its number alone, so the longest an invoice says is the largest number's. */
    public function testTheInvoiceOfTheLargestOrderKeepsToTelegramsLimits(): void
    {
        $payment = $this->open();
        $request = new OnlineRequest(orderId: (string) $payment->reference, amount: 50_000, callbackUrl: 'https://shop.example/x', description: sprintf("سفارش \u{200E}#%d", PHP_INT_MAX), currency: Currency::XTR, currencyAmount: '39');

        $gateway = $this->service(StarsDriver::class)->gateway([]);
        self::assertInstanceOf(StarsGateway::class, $gateway);
        $gateway->open($payment, $request);

        $link = $this->stars->links[1];
        self::assertStringContainsString((string) PHP_INT_MAX, $link['title']);
        self::assertStringContainsString('/terms', $link['description']);
        self::assertLessThanOrEqual(32, mb_strlen($link['title']));
        self::assertLessThanOrEqual(255, mb_strlen($link['description']));
    }

    public function testItIsOfferedOnlyWhileTheShopsDollarIsUsable(): void
    {
        $methods = $this->service(PaymentMethods::class);
        self::assertNotNull($methods->payable($this->method->id, OrderType::WalletTopUp, '50000', $this->customer));

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);

        self::assertNull($methods->payable($this->method->id, OrderType::WalletTopUp, '50000', $this->customer));
        $this->expectException(MethodUnavailableException::class);
        $this->expectExceptionMessage('به ستاره تلگرام پرداخت می‌شود و نرخ آن فعلا در دسترس نیست');
        $methods->allow($this->method, OrderType::WalletTopUp, '50000', $this->customer);
    }

    public function testAPaymentMadeInTelegramSettlesItsOrderOnceAndLeavesTheChatWhereItIs(): void
    {
        $payment = $this->open();
        $session = $this->service(SessionStore::class)->load(self::CHAT);
        $session->enter('topup.amount');
        $session->save();

        self::assertNull($this->ask($payment), 'let through');
        $charge = $this->stars->pay((string) $payment->reference);
        $told = $this->paid($payment, $charge, self::CHAT);
        $this->send($told);

        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, $charge, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status]);
        self::assertSame('50000.00', $this->customer->balance());
        self::assertCount(1, $this->telegram()->sentTo(self::CHAT), 'the notice of the payment alone: no menu');
        self::assertSame('topup.amount', TelegramSession::of(self::CHAT)?->state, 'the step stays');

        // The same update sent again is not served; the same word in another tells nothing new.
        $this->stars->read = [];
        $this->send($told);
        self::assertSame([], $this->stars->read);
        $this->send($this->paid($payment, $charge, self::CHAT));
        $this->check($payment);
        self::assertSame(['50000.00', []], [$this->customer->balance(), $this->telegram()->sentTo(self::CHAT)]);
        self::assertSame(StarsPayments::PAID, $this->ask($payment), 'its link still opens, and is refused');
    }

    public function testTheCheckoutsPageInTheBotNamesTheStars(): void
    {
        $this->withoutQr();
        $server = $this->sellingServer();
        $plan = $this->plan(on: $server);

        $this->send($this->tap($this->payButton($plan, $server, $this->method)));

        $payment = Payment::query()->sole();
        self::assertStringContainsString('93 Stars', $this->said()[0], '120,000 ÷ 1,300 = 92.3…');
        self::assertStringEndsWith("\n\n" . StarsGateway::TERMS, $this->said()[0], 'what paying accepts, right above the button');
        self::assertSame($payment->link, $this->inlineKeyboard($this->buttonsCall())[0][0]['url'] ?? null);
    }

    /** Stars have no gateway: why nothing opened is said of the way to pay, as its payment says it from then on. */
    public function testTheBotSaysThatTheWayToPayIsNotAvailable(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(on: $server);
        $this->telegram()->on('createInvoiceLink', static fn(): Response => FakeTelegram::error(401, 'Unauthorized'));

        $this->send($this->tap($this->payButton($plan, $server, $this->method)));

        $words = (string) PaymentService::noteWords(GatewayUnavailableException::UNAVAILABLE, MoneyPlace::Telegram);
        self::assertSame([self::text(BotText::PayFailed, ['reason' => $words])], $this->said());
        self::assertStringNotContainsString('درگاه', $this->said()[0]);
    }

    /** Stars are never paid in part: with a word of them in, its invoice still open, there is no rest to pay and no button to pay it. */
    public function testNoButtonIsLeftOnceStarsAreIn(): void
    {
        $this->withoutQr();
        $server = $this->sellingServer();
        $plan = $this->plan(on: $server);
        $this->send($this->tap($this->payButton($plan, $server, $this->method)));
        $payment = Payment::query()->sole();
        $this->send($this->paid($payment, 'stx-not-there-yet'));
        self::assertTrue($payment->refresh()->hasOpenPage() && OnlinePayments::hasMoneyIn($payment));

        $this->send($this->tap(PurchaseHandler::reopenCallback($payment->order_id)));
        $this->send($this->tap($this->payButton($plan, $server, $this->method)));

        self::assertSame([htmlspecialchars(self::text(BotText::PayOnlineReviewing))], $this->said());
        self::assertSame([null, null], array_map(static fn(array $row): ?string => $row[0]['url'] ?? null, $this->inlineKeyboard(0)));
    }

    /** No gate, ban or crowd keeps the shop from hearing of money that moved — nor makes a customer of who paid. */
    public function testAPaymentIsHeardWhoeverMadeItAndWhateverTheGatesSay(): void
    {
        $payment = $this->open();
        $this->customer->forceFill(['status' => UserStatus::Banned])->save();

        self::assertNull($this->ask($payment, payer: self::PAYER), 'a stranger may pay for the customer');
        $this->send($this->paid($payment, $this->stars->pay((string) $payment->reference), self::PAYER));

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertFalse(User::query()->where('telegram_id', self::PAYER)->exists());
        self::assertSame([], $this->telegram()->sentTo(self::PAYER));

        // In a group.
        $second = $this->open(60_000);
        $raw = $this->paid($second, $this->stars->pay((string) $second->reference), self::PAYER)->raw;
        $raw['message']['chat'] = ['id' => self::REPORT_GROUP, 'type' => 'supergroup'];
        $this->send(new Update($raw));
        self::assertSame(PaymentStatus::Paid, $second->refresh()->status);
    }

    public function testAPaymentIsHeardFromAChatThatFloodsTheBot(): void
    {
        $payment = $this->open();
        $this->floods = true;
        for ($i = 0; $i <= ReceivedUpdates::FLOOD_UPDATES; $i++) {
            $this->send($this->message('سلام', [], self::PAYER));
        }
        self::assertSame([], $this->calls(), 'its messages are left unanswered');

        $this->send($this->paid($payment, $this->stars->pay((string) $payment->reference), self::PAYER));

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function testAQuestionSentAgainIsNotAnsweredAgain(): void
    {
        $question = $this->question($this->open());
        $this->send($question);
        self::assertNull($this->answered());

        $this->send($question);

        self::assertSame([], $this->calls());
    }

    public function testAWordTheBotsListDoesNotHaveIsMoneyInAndNeverPaid(): void
    {
        $payment = $this->open();

        // Telegram's own word a moment before its list — or one posted to an agent's webhook.
        $this->send($this->paid($payment, 'stx-not-there-yet'));
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);
        self::assertTrue(OnlinePayments::hasMoneyIn($payment));

        // Never closed as unpaid: support has it once the review hours pass.
        Carbon::setTestNow(now()->addHours(49 + 1));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));
        self::assertSame('0.00', $this->customer->balance());
    }

    public function testTheListCatchingUpSettlesIt(): void
    {
        $payment = $this->open();
        $this->send($this->paid($payment, 'stx' . str_pad('1', 40, 'Zk9_', STR_PAD_LEFT)));
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->stars->pay((string) $payment->reference);
        self::assertSame(OnlineState::Paid, $this->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAPaymentWhoseWordNeverCameIsFoundByTheScheduler(): void
    {
        $payment = $this->open();
        $this->stars->fill(230);
        $this->stars->pay((string) $payment->reference);
        $this->stars->fill(5);

        $this->service(OnlinePaymentsTask::class)->run();

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'on the third page after it was opened');
    }

    public function testOneNotPaidWaitsAndIsClosedWithItsPageButNotWhileAPayerIsBeingServed(): void
    {
        $payment = $this->open();
        $this->stars->fill(2);
        self::assertSame(OnlineState::Waiting, $this->check($payment));

        Carbon::setTestNow(now()->addMinutes(StarsGateway::PAGE_MINUTES)->subSeconds(10));
        self::assertNull($this->ask($payment));
        Carbon::setTestNow(now()->addSeconds(20));
        self::assertSame(OnlineState::Waiting, $this->check($payment), 'let through ten seconds before the end: the Stars may be moving');
        self::assertSame(StarsPayments::CLOSED, $this->ask($payment));

        Carbon::setTestNow(now()->addMinute());
        self::assertSame(OnlineState::Closed, $this->check($payment));

        // The Stars moved after all: settled late.
        $this->send($this->paid($payment, $this->stars->pay((string) $payment->reference)));
        self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $this->customer->balance()]);
    }

    public function testStarsPaidAfterTheOrderClosedGoToTheWallet(): void
    {
        $payment = $this->open();
        self::assertNull($this->ask($payment));
        $this->service(OrderService::class)->cancel($payment->order, 'لغو شد');

        $this->send($this->paid($payment, $this->stars->pay((string) $payment->reference)));

        self::assertTrue($payment->refresh()->wentToWallet());
        self::assertSame('50000.00', $this->customer->balance());
    }

    /** @return iterable<string, array{\Closure(self, Payment): mixed, string}> */
    public static function refusals(): iterable
    {
        yield 'its order closed' => [static fn(self $test, Payment $payment) => $test->service(OrderService::class)->cancel($payment->order, 'لغو شد'), StarsPayments::CLOSED];
        yield 'its page over' => [static fn(self $test, Payment $payment) => Carbon::setTestNow($payment->link_expires_at), StarsPayments::CLOSED];
        yield 'given up on' => [static fn(self $test, Payment $payment) => $payment->forceFill(['status' => PaymentStatus::Failed])->save(), StarsPayments::CLOSED];
        yield 'its order paid another way' => [static fn(self $test, Payment $payment) => $payment->order->forceFill(['status' => OrderStatus::Fulfilled])->save(), StarsPayments::PAID];
        yield 'held for support' => [static fn(self $test, Payment $payment) => $payment->forceFill(['invoice' => ['held' => 'why'] + ($payment->invoice ?? [])])->save(), StarsPayments::HELD];
        yield 'a receipt of its order in review' => [static fn(self $test, Payment $payment) => Payment::query()->create(['order_id' => $payment->order_id, 'payment_method_id' => $test->cardMethod()->id, 'status' => PaymentStatus::AwaitingReview, 'amount' => '50000.00']), StarsPayments::HELD];
        yield 'opened by another bot' => [static fn(self $test, Payment $payment) => $payment->forceFill(['invoice' => [StarsGateway::PRINT => 'another'] + ($payment->invoice ?? [])])->save(), StarsPayments::CLOSED];
    }

    /** @param \Closure(self, Payment): mixed $change */
    #[DataProvider('refusals')]
    public function testAPayerIsRefusedBeforeTheStarsMove(\Closure $change, string $words): void
    {
        $payment = $this->open();
        $change($this, $payment);

        self::assertSame($words, $this->ask($payment));
    }

    public function testOnlyTheStarsAskedForAPaymentOfTheShopAreTaken(): void
    {
        $payment = $this->open();

        self::assertSame(StarsPayments::UNKNOWN, $this->ask($payment, stars: 1), 'a copied payload at a price of one\'s own');
        self::assertSame(StarsPayments::UNKNOWN, $this->ask($payment, stars: 40));
        self::assertSame(StarsPayments::UNKNOWN, $this->ask($payment, currency: 'USD'));
        foreach (['', 'nope', "amo-{$payment->id}-0000000000", 'amo-999999-0123456789', 'amo-99999999999999999999-0'] as $payload) {
            self::assertSame(StarsPayments::UNKNOWN, $this->ask($payment, payload: $payload), $payload);
        }
        $wallet = Payment::query()->create(['order_id' => $payment->order_id, 'payment_method_id' => $this->walletMethod()->id, 'status' => PaymentStatus::Pending, 'amount' => '50000.00']);
        self::assertSame(StarsPayments::UNKNOWN, $this->ask($payment, payload: "amo-{$wallet->id}-0123456789"));
        self::assertNull($this->ask($payment), 'none of them took its turn');
    }

    public function testOnePayerAtATimeIsLetThrough(): void
    {
        $payment = $this->open();
        $updated = $payment->updated_at;

        self::assertNull($this->ask($payment));
        self::assertSame(StarsPayments::BUSY, $this->ask($payment, payer: self::PAYER));
        Carbon::setTestNow(now()->addSeconds(StarsGateway::APPROVAL_SECONDS));
        self::assertNull($this->ask($payment, payer: self::PAYER), 'the first did not pay: another may');
        self::assertEquals($updated, $payment->refresh()->updated_at, 'no news of the payment');
    }

    /** What the shop writes to a payment meanwhile writes its invoice back whole: the turn is not kept there. */
    public function testAPayersTurnOutlivesAWriteOverThePayment(): void
    {
        $payment = $this->open();
        $invoice = $payment->invoice;
        self::assertNull($this->ask($payment));

        $payment->forceFill(['invoice' => ['another mark' => true] + ($invoice ?? [])])->save();

        self::assertArrayNotHasKey(StarsGateway::APPROVED_AT, $payment->refresh()->invoice ?? []);
        self::assertSame(StarsPayments::BUSY, $this->ask($payment, payer: self::PAYER));
    }

    /** Telegram said the Stars moved: whoever presses after, on this link or another of the order, would pay twice. */
    public function testNobodyIsLetThroughOnceTelegramSaidItWasPaid(): void
    {
        $listed = $this->open();
        $this->send($this->paid($listed, 'stx-not-listed-yet'));
        self::assertTrue(OnlinePayments::hasMoneyIn($listed->refresh()));

        // Heard and kept, and the shop broke before it could ask.
        $heard = $this->open(60_000);
        $this->telegram()->on('getStarTransactions', static fn(): never => throw new \LogicException('a fault of the shop\'s own'));
        $this->send($this->paid($heard, 'stx-heard-alone'));
        self::assertSame([false, [['charge_id' => 'stx-heard-alone']]], [OnlinePayments::hasMoneyIn($heard->refresh()), $heard->invoice['heard'] ?? null]);
        $another = $heard->replicate();
        $another->save();
        $another->forceFill(['invoice' => ['payload' => $this->service(OnlineInvoices::class)->orderId($another)] + array_diff_key($heard->invoice ?? [], ['heard' => 1])])->save();

        Carbon::setTestNow(now()->addSeconds(StarsGateway::APPROVAL_SECONDS + 1));
        foreach (['money in' => $listed, 'a word heard' => $heard, 'another link of the order' => $another] as $case => $payment) {
            self::assertSame(StarsPayments::HELD, $this->ask($payment, payer: self::PAYER), $case);
        }
    }

    /**
     * A link closed as unpaid holds nothing back, a sale of it given back neither — until Telegram's late word of one the
     * bot's list has not got: closed as unpaid is what the shop knew before it.
     */
    public function testALateWordOnAClosedLinkStopsTheOrdersNextOne(): void
    {
        [$closed, $next] = $this->closedAndNext();
        $back = $this->stars->pay((string) ($closed->invoice['payload'] ?? ''));
        $this->stars->refund($back);
        $this->send($this->paid($closed->refresh(), $back));
        self::assertNull($this->ask($next), 'given back: the order may be paid');

        $this->send($this->paid($closed->refresh(), 'stx-late-word'));

        self::assertTrue(OnlinePayments::hasMoneyIn($closed->refresh()));
        Carbon::setTestNow(now()->addSeconds(StarsGateway::APPROVAL_SECONDS));
        self::assertSame(StarsPayments::HELD, $this->ask($next));
    }

    /** @return iterable<string, array{\Closure(): mixed}> Why the bot's list could not be read */
    public static function unread(): iterable
    {
        yield 'Telegram out of reach' => [static fn(): Response => FakeTelegram::error(502, 'Bad Gateway')];
        yield 'an answer with no list' => [static fn(): array => ['nothing' => true]];
        yield 'a list with no end' => [static fn(): array => ['transactions' => [['id' => 'stx-other', 'amount' => 5, 'date' => 1, 'source' => ['type' => 'user']]]]];
    }

    /** Telegram's word is a sign of money whether or not its list can be read that moment. */
    #[DataProvider('unread')]
    public function testALateWordIsMoneyInThoughTheListCannotBeRead(\Closure $answer): void
    {
        [$closed, $next] = $this->closedAndNext();
        $this->telegram()->on('getStarTransactions', $answer);

        $this->send($this->paid($closed, 'stx-late-word'));

        self::assertSame([true, PaymentStatus::Failed, '0.00'], [OnlinePayments::hasMoneyIn($closed->refresh()), $closed->status, $this->customer->balance()]);
        self::assertSame(StarsPayments::HELD, $this->ask($next));

        // Never confirmed: support's, not closed as unpaid.
        Carbon::setTestNow(now()->addHours(50));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertTrue(OnlinePayments::isHeld($closed->refresh()));
    }

    /** Money in that turns out given back is support's to look at, as any money a gateway takes back is. */
    public function testMoneyInFoundGivenBackIsHeld(): void
    {
        [$closed] = $this->closedAndNext();
        $payload = (string) ($closed->invoice['payload'] ?? '');
        $charge = $this->stars->pay($payload);
        $read = $this->listDown();
        $this->send($this->paid($closed, $charge));
        self::assertTrue(OnlinePayments::hasMoneyIn($closed->refresh()));

        $this->stars->refund($charge);
        $this->telegram()->on('getStarTransactions', $read);
        try {
            $this->check($closed);
            self::fail('closed with nobody told');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        self::assertSame('0.00', $this->customer->balance());
    }

    /** What the list once showed given back stays so: the list out of reach later makes no money of it. */
    public function testAWordOfASaleGivenBackIsNoMoneyInWhenTheListCannotBeReadLater(): void
    {
        $payment = $this->open();
        $updated = $payment->updated_at;
        $charge = $this->stars->pay((string) $payment->reference);
        $this->stars->refund($charge);
        $this->send($this->paid($payment, $charge));

        $this->listDown();
        try {
            $this->check($payment);
            self::fail('the list could not be read');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->moneyIn);
        }
        self::assertFalse(OnlinePayments::hasMoneyIn($payment->refresh()));
        self::assertEquals($updated, $payment->updated_at);

        // Another sale told of meanwhile is money in.
        $this->send($this->paid($payment, 'stx-another'));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
    }

    /** Nobody was let through, so the press after is not told that someone is paying. */
    public function testATurnWhoseNoteCouldNotBeWrittenIsGivenBack(): void
    {
        $payment = $this->open();
        $failing = static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'invoice')) {
                throw new \RuntimeException('Deadlock found');
            }
        };

        self::assertSame(StarsHandler::TROUBLE, $this->whileListening(QueryExecuted::class, $failing, fn(): ?string => $this->ask($payment)));

        self::assertNull($this->ask($payment));
    }

    /** @return iterable<string, array{Response, string|null}> What Telegram answers a yes, and what the next press is told */
    public static function answersNotTaken(): iterable
    {
        yield 'too old' => [FakeTelegram::error(400, 'Bad Request: query is too old'), null];
        yield 'too many' => [FakeTelegram::flood(2), null];
        yield 'nobody can say' => [FakeTelegram::error(504, 'Gateway Timeout'), StarsPayments::BUSY];
    }

    /** A yes Telegram certainly did not take lets nobody pay: the press after a dead one is not told to wait for it. */
    #[DataProvider('answersNotTaken')]
    public function testAYesTelegramRefusedGivesTheTurnBack(Response $refusal, ?string $next): void
    {
        $payment = $this->open();
        $this->telegram()->on('answerPreCheckoutQuery', static fn(): Response => $refusal);
        $this->send($this->question($payment));
        self::assertSame(['answerPreCheckoutQuery'], $this->calls(), 'asked once: a flood is not waited out');

        $this->telegram()->on('answerPreCheckoutQuery', static fn(): bool => true);
        self::assertSame($next, $this->ask($payment));

        // A no that Telegram did not take gives nobody else's turn back.
        $this->telegram()->on('answerPreCheckoutQuery', static fn(): Response => FakeTelegram::error(400, 'Bad Request: query is too old'));
        $this->send($this->question($payment));
        $this->telegram()->on('answerPreCheckoutQuery', static fn(): bool => true);
        self::assertSame(StarsPayments::BUSY, $this->ask($payment));
    }

    public function testAQuestionIsAnsweredInTimeWhateverBreaks(): void
    {
        $payment = $this->open();

        $answer = $this->whileListening('eloquent.retrieved: ' . Payment::class, static fn(): never => throw new \RuntimeException('the database is down'), fn(): ?string => $this->ask($payment));
        self::assertSame(StarsHandler::TROUBLE, $answer);

        $call = array_search('answerPreCheckoutQuery', $this->calls(), true);
        self::assertSame(BotApi::PRE_CHECKOUT_TIMEOUT, $this->telegram()->history[$call]['options']['timeout'] ?? null);

        // Telegram out of reach for the answer: said in the log, nothing else.
        $logs = $this->logs();
        $this->telegram()->on('answerPreCheckoutQuery', static fn(): Response => FakeTelegram::error(400, 'Bad Request: query is too old'));
        $this->send($this->question($payment));
        self::assertTrue($logs->hasWarningThatContains('did not take the answer'));
    }

    /** The first the shop asks of its database is whether the update is new: that failing is no silence either. */
    public function testAQuestionIsAnsweredWhenItCannotBeToldNew(): void
    {
        $payment = $this->open();
        $down = static fn(): never => throw new \RuntimeException('the database is down');

        $answer = $this->whileListening(QueryExecuted::class, $down, fn(): ?string => $this->ask($payment));

        self::assertSame(StarsHandler::TROUBLE, $answer);
    }

    /** An agent can post their bot anything: what names no payment of the shop is said short, and a few times. */
    public function testWordsOfNoPaymentDoNotFillTheLog(): void
    {
        $logs = $this->logs();
        $bot = $this->agentBot();
        $payment = $this->open();
        $this->telegram()->on('answerPreCheckoutQuery', static fn(): Response => FakeTelegram::error(400, 'Bad Request: query is too old'));
        $this->floods = true;
        for ($i = 0; $i < 30; $i++) {
            $this->sendTo($bot, $this->paid($payment, "stx{$i}", payload: "a\nb" . str_repeat('ی', 10_000)));
            $this->sendTo($bot, $this->question($payment));
        }

        $said = array_values(array_filter($logs->getRecords(), static fn(LogRecord $record): bool => isset($record->context['payload'])));
        self::assertCount(StarsLog::LOGGED + 1, $said);
        self::assertStringContainsString('go unlogged', $said[StarsLog::LOGGED]->message);
        self::assertStringNotContainsString("\n", $said[0]->context['payload']);
        self::assertLessThan(1_000, strlen($said[0]->context['payload']));
        self::assertCount(StarsLog::LOGGED + 1, array_filter($logs->getRecords(), static fn(LogRecord $record): bool => str_contains($record->message, 'did not take the answer')));

        // Another bot's lines are its own.
        $this->send($this->paid($payment, 'stx-main', payload: 'nope'));
        self::assertSame('"stx-main"', $logs->getRecords()[count($logs->getRecords()) - 1]->context['charge'] ?? null);
    }

    public function testPaidTwiceSettlesOnceAndTellsSupportOfTheOther(): void
    {
        $this->reportGroup();
        $logs = $this->logs();
        $payment = $this->open();
        $first = $this->stars->pay((string) $payment->reference);
        $second = $this->stars->pay((string) $payment->reference);

        $this->send($this->paid($payment, $first));
        self::assertSame([PaymentStatus::Paid, $first, '50000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);
        self::assertTrue($logs->hasErrorThatContains($second) || $this->loggedDetail($second), 'the other said beside it');

        // One paid after, by somebody else — a link is anyone's to pay —: its own word tells of it, and who paid.
        $payload = (string) ($payment->invoice['payload'] ?? '');
        $this->stars->pay($payload, payer: 727272);
        // As long as Telegram's ids are: the report, which cuts what it quotes, still has the payer and the whole id.
        $third = $this->stars->transactions[array_key_last($this->stars->transactions)]['id'] = 'stx' . str_repeat('Zk9_', 45);
        $this->send($this->paid($payment, $third, payer: 727272, payload: $payload));
        self::assertTrue($this->loggedDetail($third));
        self::assertSame([$first, '50000.00'], [$payment->refresh()->reference, $this->customer->balance()], 'never settled again');
        self::assertStringContainsString("Telegram user 727272 paid {$payment->invoice['stars']} Stars, transaction {$third}", $this->reported()[1], 'that sale, not the one that paid, and whose Stars they are');
    }

    /** Stars have no gateway company and no panel: what support reads of them sends them to the bot's transactions in Telegram. */
    public function testSupportIsSentToTheBotsTransactionsInTelegram(): void
    {
        $this->reportGroup();
        $held = $this->open();
        $this->stars->pay((string) $held->reference, 5);
        try {
            $this->check($held);
            self::fail('other Stars than asked');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
        $paid = $this->open(60_000);
        $payload = (string) $paid->reference;
        $this->send($this->paid($paid, $this->stars->pay($payload)));
        $this->send($this->paid($paid, $this->stars->pay($payload), payload: $payload));
        $closed = $this->open(70_000);
        $this->service(ShopReports::class)->unansweredPayment($closed, $payload, 'Bad Gateway');

        self::assertCount(3, $this->reported());
        foreach ($this->reported() as $report) {
            self::assertStringContainsString('در تراکنش‌های ستاره ربات در تلگرام بررسی', $report);
            self::assertStringNotContainsString('پنل درگاه', $report);
            self::assertStringNotContainsString('شناسه در درگاه', $report);
        }
        $words = PaymentService::noteWords(PaymentService::NOTE_HELD, MoneyPlace::Telegram);
        self::assertStringContainsString((string) $words, $this->reported()[0]);
        self::assertSame($words . '.', $this->service(PaymentActions::class)->refusal($held->refresh(), 'check'));
    }

    /** A word after the payment settled is about the sale it names: said as that one, or not at all when it was given back. */
    public function testAWordAfterItWasPaidIsToldOfTheSaleItNames(): void
    {
        $this->reportGroup();
        $payment = $this->open();
        $payload = (string) $payment->reference;
        $first = $this->stars->pay($payload);
        $this->send($this->paid($payment, $first));

        $back = $this->stars->pay($payload);
        $this->stars->refund($back);
        $this->send($this->paid($payment, $back));
        self::assertSame([], $this->reported(), 'given back already: nothing to look for');

        $this->send($this->paid($payment, 'stx-not-listed-yet'));
        self::assertCount(1, $this->reported());
        self::assertStringContainsString('stx-not-listed-yet', $this->reported()[0]);

        $short = $this->stars->pay($payload, 5);
        $this->send($this->paid($payment, $short));
        self::assertStringContainsString("paid 5 Stars, transaction {$short}", $this->reported()[1]);
        self::assertSame([$first, '50000.00'], [$payment->refresh()->reference, $this->customer->balance()]);
    }

    public function testASaleToldOfAndNotListedIsSaidBesideTheOneThatPaid(): void
    {
        $this->reportGroup();
        $payment = $this->open();
        $this->send($this->paid($payment, 'stx-not-listed-yet'));
        $listed = $this->stars->pay((string) $payment->reference);

        self::assertSame(OnlineState::Paid, $this->check($payment));

        self::assertSame($listed, $payment->refresh()->reference);
        self::assertCount(1, $this->reported());
        self::assertStringContainsString('stx-not-listed-yet', $this->reported()[0]);
    }

    /** Telegram says it once: a word nothing will follow up is support's to look at. */
    public function testAWordThatCouldNotBeFollowedUpIsToldToSupport(): void
    {
        $this->reportGroup();
        $this->logs();
        $settled = $this->open();
        $first = $this->stars->pay((string) $settled->reference);
        $this->send($this->paid($settled, $first));
        $open = $this->open(60_000);
        $this->telegram()->on('getStarTransactions', static fn(): Response => FakeTelegram::error(500, 'Internal Server Error'));

        $this->send($this->paid($settled, 'stx-after'));

        self::assertCount(1, $this->reported());
        self::assertStringContainsString('پول دیگری روی پرداخت آنلاین تسویه‌شده', $this->reported()[0]);
        self::assertStringContainsString('stx-after', $this->reported()[0]);

        // Other calls keep a word of theirs each time this one is to be kept: the payment is open, so the shop goes on
        // reading the bot's list for it, and support has nothing to do.
        $written = 0;
        $others = static function (QueryExecuted $query) use (&$written, $open): void {
            if ($written >= 8 || !str_starts_with(strtolower($query->sql), 'select *') || !str_contains($query->sql, 'payments')) {
                return;
            }
            $written++;
            $stored = json_decode((string) Payment::query()->whereKey($open->id)->toBase()->value('invoice'), true);
            $stored['heard'] = [...($stored['heard'] ?? []), ['charge_id' => "stx-other-{$written}"]];
            Payment::query()->whereKey($open->id)->toBase()->update(['invoice' => json_encode($stored, JSON_THROW_ON_ERROR)]);
        };
        $this->whileListening(QueryExecuted::class, $others, fn() => $this->send($this->paid($open, 'stx-not-kept')));

        self::assertSame(PaymentStatus::Pending, $open->refresh()->status);
        self::assertNotContains(['charge_id' => 'stx-not-kept'], $open->invoice['heard'] ?? []);
        self::assertCount(1, $this->reported());
        self::assertNotSame([], array_filter($this->logs()->getRecords(), static fn(LogRecord $record): bool => ($record->context['charge'] ?? null) === 'stx-not-kept'), 'said in the log');
    }

    public function testOtherStarsThanAskedAreHeld(): void
    {
        $payment = $this->open();
        $charge = $this->stars->pay((string) $payment->reference, 38);

        try {
            $this->check($payment);
            self::fail('delivered for less');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
            self::assertStringContainsString($charge, $e->detail);
        }
        self::assertSame('0.00', $this->customer->balance());
        self::assertSame(StarsPayments::HELD, $this->ask($payment->refresh()));
    }

    public function testAFractionOfAStarOrAnotherKindOfSaleIsHeldToo(): void
    {
        foreach ([['nanostar_amount' => 500], ['source' => ['transaction_type' => 'gift_purchase']]] as $i => $said) {
            $payment = $this->open(50_000 + $i * 1_000);
            $this->stars->pay((string) $payment->reference);
            $last = array_key_last($this->stars->transactions);
            $this->stars->transactions[$last] = array_replace_recursive($this->stars->transactions[$last], $said);
            try {
                $this->check($payment);
                self::fail('delivered for it');
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held);
            }
        }
    }

    public function testAPaymentGivenBackPaysNothing(): void
    {
        $payment = $this->open();
        $charge = $this->stars->pay((string) $payment->reference);
        $this->stars->refund($charge);

        $this->send($this->paid($payment, $charge));

        self::assertSame([PaymentStatus::Pending, false, '0.00'], [$payment->refresh()->status, OnlinePayments::hasMoneyIn($payment), $this->customer->balance()]);
    }

    /** @return iterable<string, array{int}> */
    public static function lists(): iterable
    {
        foreach ([0, 1, 99, 100, 101, 200, 300, 399, 750, 1_000, 1_234] as $count) {
            yield "{$count} transactions" => [$count];
        }
    }

    /** The list's end found from nothing, then from where the last payment left it — and what is paid after it seen. */
    #[DataProvider('lists')]
    public function testAPaymentIsLookedForAfterWhereTheListEndedAsItWasOpened(int $count): void
    {
        $this->stars->fill($count);

        $payment = $this->open();
        self::assertSame($count, $payment->invoice['since'] ?? null);

        $this->stars->fill(7);
        $this->stars->read = [];
        $second = $this->open(60_000);
        self::assertSame([$count + 7, [$count, $count + 100]], [$second->invoice['since'] ?? null, $this->stars->read], 'from the last one\'s end to an empty page');

        $this->stars->pay((string) $payment->reference);
        self::assertSame([OnlineState::Paid, OnlineState::Waiting], [$this->check($payment), $this->check($second)]);
    }

    /** The shop's bot replaced by another, whose own list is far shorter: the old one's end is no place in it. */
    public function testAnotherBotsListIsReadFromItsOwnStart(): void
    {
        $this->stars->fill(300);
        $this->open();

        $this->config(['telegram.token' => '5353:another-bots-token']);
        $this->stars->transactions = [];
        $this->stars->fill(4);
        $payment = $this->open(60_000);
        self::assertSame(4, $payment->invoice['since'] ?? null);

        $this->stars->pay((string) $payment->reference);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    /** Telegram leaves out what it cannot read, so a page short of its most is not the last: the list ends at an empty one. */
    public function testATransactionLeftOutOfAPageIsNotTheListsEnd(): void
    {
        $this->stars->fill(1_030);
        $this->stars->leftOut = [50, 250, 1_010];

        $payment = $this->open();
        self::assertSame(1_029, $payment->invoice['since'] ?? null, 'a few less than there are, never more');

        $this->stars->fill(150);
        $this->stars->leftOut[] = 1_100;
        $this->stars->pay((string) $payment->reference);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    public function testATelegramThatWouldNotOpenItLeavesTheOrderOpen(): void
    {
        $logs = $this->logs();
        // 13,000,001 Toman is 10,001 Stars.
        $result = $this->topUp(13_000_001);
        self::assertSame(CheckoutOutcome::Refused, $result->outcome);
        self::assertTrue($this->loggedDetail('lower the method\'s most amount'));

        $this->telegram()->on('createInvoiceLink', static fn(): string => 'https://evil.example/$abc');
        self::assertSame(CheckoutOutcome::Refused, $this->topUp(50_000)->outcome);
        $this->telegram()->on('createInvoiceLink', static fn(): Response => FakeTelegram::error(401, 'Unauthorized'));
        $refused = $this->topUp(50_000);
        self::assertSame([CheckoutOutcome::Refused, OrderStatus::Pending], [$refused->outcome, $refused->payment()->order->status]);
        self::assertNotSame([], $logs->getRecords());
    }

    public function testEachShopsStarsAreItsOwnBots(): void
    {
        $main = $this->open();
        $agentBot = $this->agentBot();
        [$payment, $customer] = CurrentBot::run($agentBot, function (): array {
            $method = $this->starsMethod();
            $customer = $this->customer(['telegram_id' => 7373]);

            return [$this->topUp(50_000, $method, $customer)->payment()->refresh(), $customer];
        });
        $made = array_values(array_filter(array_keys($this->telegram()->calls()), fn(int $i): bool => $this->telegram()->calls()[$i] === 'createInvoiceLink'));
        self::assertSame([FakeTelegram::TOKEN, FakeTelegram::AGENT_TOKEN], array_map($this->telegram()->tokenOf(...), $made));
        self::assertNotSame($main->invoice[StarsGateway::PRINT] ?? null, $payment->invoice[StarsGateway::PRINT] ?? null);

        $this->sendTo($agentBot, $this->question($main));
        self::assertSame(StarsPayments::UNKNOWN, $this->answered(), 'the main shop\'s payment is none of the agent\'s');
        $this->sendTo($agentBot, $this->question($payment));
        self::assertNull($this->answered());
        $this->sendTo($agentBot, $this->paid($payment, $this->stars->pay((string) $payment->reference)));
        CurrentBot::run($agentBot, static function () use ($payment, $customer): void {
            self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $customer->balance()]);
        });
        self::assertSame(PaymentStatus::Pending, $main->refresh()->status);
    }

    public function testOneOpenedByAnotherBotIsLeftUnasked(): void
    {
        $payment = $this->open();
        $this->stars->pay((string) $payment->reference);

        $this->config(['telegram.token' => '5353:another-bots-token']);
        $this->stars->read = [];
        try {
            $this->check($payment);
            self::fail('asked of another bot');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
        }
        self::assertSame([], $this->stars->read);

        // The bot's own token made anew is the same bot.
        $this->config(['telegram.token' => FakeTelegram::BOT_ID . ':a-new-token']);
        self::assertSame(OnlineState::Paid, $this->check($payment));
    }

    public function testAWebhookFromBeforeStarsIsRegisteredAgainWhereItIs(): void
    {
        $url = 'https://tunnel.example/webhooks/telegram/s3cret';
        // As the version before kept it: the address alone.
        $this->service(Settings::class)->set('telegram.webhook_url', 'https://tunnel.example/webhooks/telegram/***');
        $this->telegram()->on('getWebhookInfo', static fn(): array => ['url' => $url, 'pending_update_count' => 2]);

        $this->open();

        $call = (int) array_search('setWebhook', $this->calls(), true);
        self::assertSame([$url, 's3cret', 'false'], [$this->params($call)['url'], $this->params($call)['secret_token'], $this->params($call)['drop_pending_updates']]);
        self::assertContains('pre_checkout_query', json_decode($this->params($call)['allowed_updates'], true));
        self::assertLessThan(array_search('createInvoiceLink', $this->calls(), true), $call, 'before anyone can pay');
        self::assertSame('https://tunnel.example/webhooks/telegram/***', $this->service(BotState::class)->webhookUrl());

        $this->telegram()->reset();
        $this->open(60_000);
        self::assertSame(['getStarTransactions', 'createInvoiceLink'], $this->calls(), 'once');
    }

    public function testAnAgentsWebhookIsRegisteredAgainAsAnAgentsIs(): void
    {
        $bot = $this->agentBot(overrides: ['webhook_secret' => 'agent-secret']);
        $url = "https://shop.example/webhooks/telegram/bot/{$bot->id}/agent-secret";
        $this->telegram()->on('getWebhookInfo', static fn(): array => ['url' => $url]);
        CurrentBot::run($bot, function (): void {
            $this->service(BotState::class)->webhookSet('https://shop.example/x', ['message', 'callback_query', 'my_chat_member']);
            self::assertTrue($this->service(BotLifecycle::class)->hearEverything());
        });

        $call = (int) array_search('setWebhook', $this->calls(), true);
        self::assertSame([$url, 'agent-secret', (string) BotLifecycle::AGENT_CONNECTIONS, FakeTelegram::AGENT_TOKEN], [$this->params($call)['url'], $this->params($call)['secret_token'], $this->params($call)['max_connections'], $this->telegram()->tokenOf($call)]);
        self::assertNull($this->service(BotState::class)->webhookUrl(), 'the main bot polls');
    }

    /** A webhook Telegram would not register anew still brings no question: no link meanwhile, and the next opening tries again. */
    public function testAWebhookTelegramWouldNotRegisterIsNotTakenAsHearing(): void
    {
        $this->service(Settings::class)->set('telegram.webhook_url', 'https://shop.example/webhooks/telegram/***');
        $this->telegram()->on('getWebhookInfo', static fn(): array => ['url' => 'https://shop.example/webhooks/telegram/s3cret']);
        $this->telegram()->on('setWebhook', static fn(): Response => FakeTelegram::error(400, 'Bad Request: bad webhook'));

        self::assertSame(CheckoutOutcome::Refused, $this->topUp(50_000)->outcome);
        self::assertNotContains('createInvoiceLink', $this->calls());
        self::assertNull($this->service(BotState::class)->webhookUpdates());

        $this->telegram()->on('setWebhook', static fn(): bool => true);
        $this->telegram()->reset();
        $this->open(60_000);
        self::assertSame(['getWebhookInfo', 'setWebhook'], array_slice($this->calls(), 0, 2));
        self::assertContains('pre_checkout_query', $this->service(BotState::class)->webhookUpdates() ?? []);
    }

    /** The main bot's token replaced by another bot's: what the first bot's webhook hears says nothing of the second's. */
    public function testAnotherBotsWebhookIsNotTakenAsThisOnes(): void
    {
        $this->service(BotLifecycle::class)->enableWebhook(null, dropPending: false);
        self::assertTrue($this->service(BotLifecycle::class)->hearEverything());

        $this->config(['telegram.token' => FakeTelegram::BOT_ID . ':a-new-token']);
        self::assertTrue($this->service(BotLifecycle::class)->hearEverything(), 'the same bot');
        self::assertNotContains('getWebhookInfo', $this->calls());

        $this->config(['telegram.token' => '5353:another-bots-token']);
        $this->telegram()->on('getWebhookInfo', static fn(): array => ['url' => '']);
        self::assertFalse($this->service(BotLifecycle::class)->hearEverything(), 'it has no webhook');
    }

    public function testNoLinkIsMadeWhileTheBotsUpdatesGoElsewhere(): void
    {
        $this->service(Settings::class)->set('telegram.webhook_url', 'https://shop.example/webhooks/telegram/***');
        foreach (['', 'https://another.example/webhooks/telegram/other'] as $url) {
            $this->telegram()->on('getWebhookInfo', static fn(): array => ['url' => $url]);
            self::assertSame(CheckoutOutcome::Refused, $this->topUp(50_000)->outcome);
        }
        self::assertSame([], array_intersect(['setWebhook', 'createInvoiceLink'], $this->calls()), 'another program\'s webhook is not taken from it');
    }

    /**
     * A bot on no webhook that no poller serves is deaf: whoever pressed pay would wait in vain. One polled is heard,
     * however busy its poller is, or while it starts again.
     */
    public function testABotNobodyHearsSellsNoStarsAndOnePolledDoes(): void
    {
        // «برداشتن Webhook» on a host with no poller.
        $this->service(BotLifecycle::class)->enableWebhook(null, dropPending: false);
        $this->service(BotLifecycle::class)->disableWebhook(dropPending: false);
        $this->nobodyPolls();
        self::assertSame(CheckoutOutcome::Refused, $this->topUp(50_000)->outcome);
        self::assertNotContains('createInvoiceLink', $this->calls());

        $this->telegram()->reset();
        $this->service(BotState::class)->heartbeat();
        $this->open(60_000);
        Carbon::setTestNow(now()->addMinutes(55));
        $this->open(70_000);
        self::assertNotContains('getWebhookInfo', $this->calls(), 'nothing asked of Telegram for a bot that polls');

        Carbon::setTestNow(now()->addMinutes(6));
        self::assertSame(CheckoutOutcome::Refused, $this->topUp(80_000)->outcome, 'its poller stopped an hour ago');
    }

    /** The shop on webhooks, an agent's bot whose own Telegram would not register as it was handed over. */
    public function testAnAgentsBotLeftWithoutAWebhookSellsNoStars(): void
    {
        $this->service(BotLifecycle::class)->enableWebhook(null, dropPending: false);
        $bot = $this->agentBot();
        $this->telegram()->on('setWebhook', static fn(array $params, string $token): mixed => $token === FakeTelegram::AGENT_TOKEN ? FakeTelegram::error(502, 'Bad Gateway') : true);
        $this->service(BotLifecycle::class)->follow($bot);
        $customer = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 7373]));
        $method = CurrentBot::run($bot, fn(): PaymentMethod => $this->starsMethod());
        CurrentBot::run($bot, $this->nobodyPolls(...));

        self::assertSame(CheckoutOutcome::Refused, CurrentBot::run($bot, fn() => $this->topUp(50_000, $method, $customer)->outcome));

        $this->telegram()->on('setWebhook', static fn(): bool => true);
        $this->service(BotLifecycle::class)->follow($bot);
        self::assertSame(CheckoutOutcome::Link, CurrentBot::run($bot, fn() => $this->topUp(60_000, $method, $customer)->outcome));
    }

    /** Telegram took the webhook and its answer was lost on the way: the shop keeps no address, and the bot hears all the same. */
    public function testAWebhookWhoseAnswerWasLostIsFoundAtTelegram(): void
    {
        $this->nobodyPolls();
        $kept = '';
        $this->telegram()->on('setWebhook', static function (array $params) use (&$kept): Response {
            $kept = (string) $params['url'];

            return FakeTelegram::error(504, 'Gateway Timeout');
        });
        $this->telegram()->on('getWebhookInfo', static function () use (&$kept): array {
            return ['url' => $kept];
        });
        try {
            $this->service(BotLifecycle::class)->enableWebhook(null, dropPending: false);
            self::fail('its answer was lost');
        } catch (TelegramApiException) {
            self::assertNull($this->service(BotState::class)->webhookUrl());
        }

        $this->telegram()->on('setWebhook', static fn(): bool => true);
        $this->open(50_000);
        self::assertContains('pre_checkout_query', $this->service(BotState::class)->webhookUpdates() ?? [], 'registered again, and kept');
    }

    public function testPaySupportOpensTheShopsSupport(): void
    {
        $this->send($this->message('/paysupport'));

        self::assertSame([self::text(BotText::SupportUnavailable)], $this->said());
        self::assertContains('ticket:new', $this->callbacks($this->buttonsCall()));
    }

    /** No poller serves the current shop's bot, nor ever did. */
    private function nobodyPolls(): void
    {
        $this->service(Settings::class)->forget('telegram.poll_heartbeat_at');
    }

    private function dollar(string $toman): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $toman]]]);
    }

    /** The customer pays `$amount` Toman into their wallet in Stars: the payment, its link open. */
    private function open(int $amount = 50_000): Payment
    {
        $result = $this->topUp($amount);
        self::assertSame(CheckoutOutcome::Link, $result->outcome);

        return $result->payment()->refresh();
    }

    /**
     * An order's link closed as unpaid, and its next one open.
     *
     * @return array{Payment, Payment}
     */
    private function closedAndNext(): array
    {
        $closed = $this->open();
        $next = Payment::query()->create(['order_id' => $closed->order_id, 'payment_method_id' => $this->method->id, 'status' => PaymentStatus::Pending, 'amount' => '50000.00']);
        Carbon::setTestNow(now()->addMinutes(StarsGateway::PAGE_MINUTES + 1));
        self::assertSame(OnlineState::Closed, $this->check($closed));
        $payload = $this->service(OnlineInvoices::class)->orderId($next);
        $next->forceFill(['link' => 'https://t.me/$next', 'link_expires_at' => now()->addHour(), 'reference' => $payload, 'invoice' => ['payload' => $payload] + ($closed->invoice ?? [])])->save();

        return [$closed->refresh(), $next];
    }

    /**
     * Telegram stops answering for the bot's list; what answers for it again is given back.
     *
     * @return \Closure(array<string, string>): array{transactions: list<array<string, mixed>>}
     */
    private function listDown(): \Closure
    {
        $this->telegram()->on('getStarTransactions', static fn(): Response => FakeTelegram::error(502, 'Bad Gateway'));

        return fn(array $params): array => ['transactions' => array_slice($this->stars->transactions, (int) $params['offset'], (int) $params['limit'])];
    }

    private function topUp(int $amount, ?PaymentMethod $method = null, ?User $customer = null): CheckoutResult
    {
        $customer ??= $this->customer;
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($customer, $method ?? $this->method, OrderType::WalletTopUp, (string) $amount, static fn(?OrderKey $key): Order => $orders->openTopUp($customer, $amount, $key));
    }

    private function check(Payment $payment): OnlineState
    {
        return $this->service(OnlinePayments::class)->check($payment->refresh());
    }

    /** Someone presses pay: what the bot answers Telegram — null for a yes, else the words the payer reads. */
    private function ask(Payment $payment, int $payer = self::CHAT, ?int $stars = null, string $currency = 'XTR', ?string $payload = null): ?string
    {
        $this->send($this->question($payment, $payer, $stars, $currency, $payload));

        return $this->answered();
    }

    private function answered(): ?string
    {
        $call = array_search('answerPreCheckoutQuery', $this->calls(), true);
        self::assertNotFalse($call, 'the question was answered');
        $answer = $this->params((int) $call);
        self::assertSame('98765432109876543', $answer['pre_checkout_query_id']);
        self::assertSame(isset($answer['error_message']) ? 'false' : 'true', $answer['ok']);

        return $answer['error_message'] ?? null;
    }

    private function question(Payment $payment, int $payer = self::CHAT, ?int $stars = null, string $currency = 'XTR', ?string $payload = null): Update
    {
        return new Update(['update_id' => $this->message(null)->id(), 'pre_checkout_query' => [
            'id' => '98765432109876543',
            'from' => ['id' => $payer, 'is_bot' => false, 'first_name' => 'Payer'],
            'currency' => $currency,
            'total_amount' => $stars ?? $payment->invoice['stars'] ?? 0,
            'invoice_payload' => $payload ?? $payment->invoice['payload'] ?? '',
        ]]);
    }

    /** Telegram's word that a payment was made, in the payer's chat with the bot. */
    private function paid(Payment $payment, string $charge, int $payer = self::PAYER, ?string $payload = null): Update
    {
        return $this->message(null, ['successful_payment' => [
            'currency' => 'XTR',
            'total_amount' => $payment->invoice['stars'] ?? 0,
            'invoice_payload' => $payload ?? $payment->invoice['payload'] ?? '',
            'telegram_payment_charge_id' => $charge,
            'provider_payment_charge_id' => '',
        ]], $payer);
    }

    /** @return list<string> What the report group is told of the shop's errors, the first first */
    private function reported(): array
    {
        return array_map(strval(...), array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->orderBy('id')->pluck('text')->all()));
    }

    private function loggedDetail(string $words): bool
    {
        foreach ($this->logs()->getRecords() as $record) {
            if (str_contains((string) ($record->context['detail'] ?? ''), $words)) {
                return true;
            }
        }

        return false;
    }
}
