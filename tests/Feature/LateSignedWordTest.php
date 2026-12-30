<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Stars\StarsPayments;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakeCryptoPay;
use Tests\Support\FakeStars;

/**
 * A gateway's signed word that a payment was paid, come while the gateway itself cannot be asked, on a payment the shop's
 * own asks end without: its order paid another way meanwhile, or given up on before the word came. Followed until the
 * gateway answers, a day at most, and support's then; Crypto Pay stands for every gateway whose webhooks name what to ask
 * about. And one on a payment paid already, sent over and over: told to support once.
 */
final class LateSignedWordTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeCryptoPay $crypto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->reportGroup();
        $this->crypto = $this->outgoingFake(FakeCryptoPay::class);
        $this->customer = $this->customer();
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
        $this->method = $this->cryptoPayMethod();
    }

    public function testOneWhoseOrderWasPaidAnotherWayMeanwhileIsFoundOnceItsGatewayAnswers(): void
    {
        $payment = $this->paidElsewhereThenSigned();

        // Past every hour the shop asks of its own.
        $this->travel(5);
        self::assertSame(PaymentStatus::Cancelled, $payment->refresh()->status);
        $this->crypto->up();
        $this->travel(1);

        self::assertTrue($payment->refresh()->wentToWallet(), 'paid twice: the second is the customer\'s');
        self::assertSame(['100000.00', 1], [$this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentCredited)]);
    }

    public function testOneGivenUpOnBeforeTheWordCameIsFoundOnceItsGatewayAnswers(): void
    {
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        $this->travel(5);
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_UNANSWERED], [$payment->refresh()->status, $payment->note]);

        $this->signed($payment);
        $this->travel(5);
        $this->crypto->up();
        $this->travel(1);

        self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $this->customer->refresh()->balance()]);
    }

    /** The gateway silent for a day after its word: support's, whose word it is that nobody could follow; no word to the customer that money came. */
    public function testOneNeverAnsweredAboutIsSupportsAfterADay(): void
    {
        $payment = $this->paidElsewhereThenSigned();
        $this->travel(OnlinePayments::NAMED_HOURS - 1);
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()));
        self::assertSame([], $this->reported());

        $this->travel(2);

        self::assertSame([PaymentStatus::Cancelled, true, PaymentService::NOTE_UNFOLLOWED], [$payment->refresh()->status, OnlinePayments::awaitsDecision($payment), $payment->note]);
        self::assertSame([1, 0], [count($this->reported()), $this->notices(NoticeType::PaymentHeld)]);

        $this->crypto->up();
        $asked = count($this->crypto->callsTo('/getInvoices'));
        $this->travel(3);
        self::assertCount($asked, $this->crypto->callsTo('/getInvoices'), 'held: asked no more');
        self::assertCount(1, $this->reported());
    }

    /** One still open is held once both are over: its own hours of review, and a day since the word was last said. */
    public function testOneStillOpenWaitsForItsOwnHoursAndADaySinceTheLastWord(): void
    {
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        $this->signed($payment);
        $this->travel(30);
        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)], 'a day is over, its own hours are not');

        $this->signed($payment);
        $this->travel(22);
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()), 'its hours are over, a day since the word is not');
        $this->travel(4);
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));
        self::assertCount(1, $this->reported());
    }

    /** Support's cancel came before the word did: news to them. */
    public function testOneSupportCancelledComesBackToThem(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        $this->signed($payment);

        $this->travel(OnlinePayments::NAMED_HOURS + 1);

        self::assertSame([$payment->id], Payment::whereHeld(Payment::query())->pluck('id')->all());
    }

    /** The word sent again after the gateway answered about the first is followed anew: it may say what the first did not. */
    public function testTheSameWordAgainIsFollowedAnew(): void
    {
        $payment = $this->opened();
        $this->signed($payment);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'asked, and not paid yet');
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        $this->signed($payment);
        self::assertCount(1, $payment->refresh()->invoice['heard']);

        $this->travel(5);
        $this->crypto->up();
        $this->travel(1);

        self::assertTrue($payment->refresh()->wentToWallet());
    }

    /** Answered, whatever it said: the shop's usual hours are all it is asked for. */
    public function testOneAnsweredAboutIsFollowedNoFurther(): void
    {
        $payment = $this->opened();
        $this->signed($payment);
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->travel(4);

        $asked = count($this->crypto->callsTo('/getInvoices'));
        $this->travel(24);

        self::assertCount($asked, $this->crypto->callsTo('/getInvoices'));
        self::assertSame([PaymentStatus::Cancelled, false, []], [$payment->refresh()->status, OnlinePayments::isHeld($payment), $this->reported()]);
    }

    /**
     * Paid short at NOWPayments and held, then cancelled by support: what its signed notices say after that is told to them
     * once, if it is news and money's, and changes nothing they decided.
     */
    public function testMoneyThatCameAfterSupportDecidedIsToldToThemOnce(): void
    {
        $now = $this->nowPayments();
        $this->method = $this->nowPaymentsMethod();
        $payment = $this->opened();
        $coin = $now->pick($now->onlyInvoice());
        $say = function () use ($now, $coin): int {
            self::assertSame(200, $this->post('nowpayments', $now->ipn($coin)));

            return count($this->reported());
        };
        $now->payShort($coin, 0.2);
        self::assertSame(1, $say());
        self::assertTrue(OnlinePayments::awaitsSupport($payment->refresh()));
        // Theirs to decide still: nothing is asked nor told again, whatever comes.
        $now->finish($coin);
        $asked = count($now->callsTo("/payment/{$coin}"));
        self::assertSame([1, $asked], [$say(), count($now->callsTo("/payment/{$coin}"))]);

        $this->service(PaymentService::class)->cancelWithOrder($payment->refresh(), 'admin', 'به کیف پول برگشت');
        $decided = $payment->refresh()->only(['status', 'note', 'reviewer', 'reference', 'paid_at']);
        $told = $this->notices(NoticeType::PaymentHeld);
        $now->payShort($coin, 0.2);
        self::assertSame(1, $say(), 'what they had seen as they cancelled it');
        $now->state($coin, 'waiting');
        self::assertSame(1, $say(), 'no money in');
        // Of another invoice, and handed back to the payer: a hold to one still open, no money to look for here.
        $ours = $now->payments[$coin];
        $now->refund($coin);
        $notice = $now->ipn($coin);
        $now->payments[$coin] = ['invoice_id' => 1234567890] + $now->payments[$coin];
        self::assertSame([200, 1], [$this->post('nowpayments', $notice), count($this->reported())], 'money gone back');
        $now->payments[$coin] = $ours;

        $logs = $this->logs();
        $now->finish($coin);
        self::assertSame([2, 2, 2], [$say(), $say(), $say()]);

        self::assertCount(1, array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'cancelled by support') && str_contains($record->message, (string) $coin)));
        $report = $this->reported()[1];
        foreach (["پرداخت \u{200E}#{$payment->id}", (string) $coin, 'پشتیبانی آن را لغو کرد', 'در پنل درگاه بررسی کنید', 'اگر پولش پیش شماست، مال همین مشتری است و حقش را پیش‌تر نداده‌اید، دستی بدهید'] as $words) {
            self::assertStringContainsString($words, $report);
        }
        self::assertStringNotContainsString('تسویه‌شده', $report);
        self::assertSame([$decided, false, '0.00', $told], [$payment->refresh()->only(array_keys($decided)), OnlinePayments::awaitsDecision($payment), $this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentHeld)]);
    }

    /** Held since nobody could follow the word up, and settled by support: said again, it is asked about at last. Unanswered, it is to be sent again. */
    public function testTheWordSupportSettledUnansweredIsToldOnceItsGatewayAnswers(): void
    {
        $payment = $this->paidElsewhereThenSigned();
        $this->travel(OnlinePayments::NAMED_HOURS + 1);
        $this->service(PaymentService::class)->cancel($payment->refresh(), 'root', null);
        self::assertSame(503, $this->post('cryptopay', $this->crypto->webhook((string) $payment->reference)));
        self::assertCount(1, $this->reported());

        $this->crypto->up();
        $this->signed($payment);
        $this->signed($payment);

        self::assertCount(2, $this->reported());
        self::assertStringContainsString('پشتیبانی آن را لغو کرد', $this->reported()[1]);
        self::assertSame([PaymentStatus::Cancelled, 'root', false], [$payment->refresh()->status, $payment->reviewer, OnlinePayments::awaitsDecision($payment)]);
    }

    /**
     * Whoever knows a bot's webhook secret — an agent's own — may post a word of Stars as often as they like. The same news
     * is told once; what the bot's list says of that sale later is news again.
     */
    public function testTheSameNewsOfAPaidPaymentIsToldOnce(): void
    {
        $stars = FakeStars::under($this->telegram());
        $this->method = $this->starsMethod();
        $payment = $this->opened();
        $words = $this->service(StarsPayments::class);
        $payload = (string) $payment->reference;
        $words->paid($payload, $stars->pay($payload));
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $logs = $this->logs();
        $said = static fn(): int => count(array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'more money on it')));
        $sayOverAndOver = function (string $charge) use ($words, $payload): void {
            for ($minute = 0; $minute < 5; $minute++) {
                $words->paid($payload, $charge);
                $words->paid($payload, $charge);
                Carbon::setTestNow(now()->addSeconds(61));
            }
        };

        // The id its second payer's sale will have, told of before the list has it.
        $sayOverAndOver($second = 'stx' . str_pad('2', 40, 'Zk9_', STR_PAD_LEFT));
        self::assertSame([1, 1], [count($this->reported()), $said()]);

        self::assertSame($second, $stars->pay($payload));
        $sayOverAndOver($second);
        self::assertSame([2, 2], [count($this->reported()), $said()]);
        self::assertCount(2, array_unique($this->reported()));
    }

    /** Paid at the gateway, which said so and then could not be asked; the customer paid the order another way. */
    private function paidElsewhereThenSigned(): Payment
    {
        $payment = $this->opened();
        $this->crypto->pay((string) $payment->reference);
        $this->crypto->down();
        $this->signed($payment);
        $this->service(PaymentService::class)->payBySupport($payment->order, PaymentMethod::query()->where('driver', 'outside')->firstOrFail(), 'support');
        self::assertSame([PaymentStatus::Cancelled, PaymentService::NOTE_PAID_OTHERWISE], [$payment->refresh()->status, $payment->note]);

        return $payment;
    }

    private function opened(): Payment
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, 50000, $key))->payment()->refresh();
    }

    /** Crypto Pay's signed word that the payment's invoice was paid. */
    private function signed(Payment $payment): void
    {
        self::assertSame(200, $this->post('cryptopay', $this->crypto->webhook((string) $payment->reference)));
    }

    /**
     * What the shop answers a gateway's signed webhook.
     *
     * @param array{body: string, headers: array<string, string>} $update
     */
    private function post(string $driver, array $update): int
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . str_replace('{driver:[a-z0-9]+}', $driver, Urls::PAYMENT_WEBHOOK))
            ->withBody((new StreamFactory())->createStream($update['body']));
        foreach ($update['headers'] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->http()->handle($request)->getStatusCode();
    }

    /** The task run every ten minutes for `$hours`, as the scheduler does by itself. */
    private function travel(int $hours): void
    {
        for ($run = 0; $run < $hours * 6; $run++) {
            Carbon::setTestNow(now()->addMinutes(10));
            $this->service(OnlinePaymentsTask::class)->run();
        }
    }

    private function notices(NoticeType $type): int
    {
        return Notification::query()->where('type', $type->value)->count();
    }

    /** @return list<string> */
    private function reported(): array
    {
        return array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->oldest('id')->pluck('text')->all());
    }
}
