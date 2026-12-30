<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Admin\Api\PaymentsController;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentDirectory;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Support\Money;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\ChainDriver;
use Tests\Support\ChainGateway;
use Tests\Support\FakeStars;
use Tests\Support\FakeTelegram;
use Tests\Support\PaysOnChain;

/**
 * What support reads about a payment made straight on a blockchain that waits for them: there is no gateway and no panel
 * of one, so every word is of its network, the shop's wallet and the transfer's hash — while the note kept on it is the
 * one every gateway's payment carries.
 */
final class CoinPaymentStaffWordsTest extends HttpTestCase
{
    use PaysOnChain;

    private const DETAIL = 'transaction brought 9 USDT, which is no payment\'s own amount';

    private ChainDriver $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chain = $this->onChain();
        $this->telegram();
        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->reportGroup();
    }

    public function testAHeldPaymentsReportSaysWhatItAskedAndThatAHashNamesNobody(): void
    {
        $this->chain->memo = '48213705';
        $payment = $this->opened();
        $this->holds();
        $this->give($payment);

        $report = $this->report();
        foreach ([self::units($payment), ChainGateway::ADDRESS, ChainGateway::NETWORK, 'کامنت: <code>48213705</code>', 'هش ثبت‌شده: <code>' . self::HASH . '</code>', 'نه اینکه چه کسی آن را فرستاده است', 'تا پشتیبانی آن را در شبکه بررسی نکند', 'اگر پول پیش شماست و مال همین مشتری است، حقش را دستی بدهید (کیف پول یا سفارش دستی)؛ بعد در صفحه «پرداخت‌ها» پنل «لغو پرداخت» را بزنید', 'با مبلغ یا زمان آن جور نیست', '9 USDT'] as $said) {
            self::assertStringContainsString($said, $report);
        }
        self::assertStringNotContainsString('درگاه', $report);

        $payment->refresh();
        self::assertSame(PaymentService::NOTE_HELD, $payment->note, 'kept as every gateway\'s: its words are chosen where they are read');
        self::assertStringNotContainsString('درگاه', $this->service(PaymentActions::class)->refusal($payment, 'check'));
    }

    public function testOneHeldAfterItsOrderClosedIsLookedForOnItsNetwork(): void
    {
        $payment = $this->opened();
        $payment->forceFill(['status' => PaymentStatus::Cancelled])->save();
        $this->holds();
        $this->give($payment);

        $report = $this->report();
        self::assertTrue(OnlinePayments::awaitsDecision($payment->refresh()) && !OnlinePayments::awaitsSupport($payment));
        self::assertStringContainsString('واریز را در شبکه یا کیف پول فروشگاه بررسی کنید؛ اگر رسیده و از همین مشتری است، حقش را دستی بدهید', $report);
        self::assertStringContainsString('«لغو پرداخت» را بزنید', $report);
        self::assertStringNotContainsString('درگاه', $report);
    }

    /**
     * Sent after its time, the coin worth less by now, or nobody knows what: its customer is due what it is worth today,
     * and the payment's sum is not that.
     */
    #[TestWith(['30000.00', PaymentStatus::Pending], 'its order open')]
    #[TestWith([null, PaymentStatus::Pending], 'no rate to say it by')]
    #[TestWith(['30000.00', PaymentStatus::Cancelled], 'its order closed')]
    public function testOneSentLateIsGivenAtWhatItIsWorthNow(?string $now, PaymentStatus $status): void
    {
        $payment = $this->opened();
        $payment->forceFill(['status' => $status])->save();
        $seen = new SeenTransfer(Currency::USDT, self::units($payment), new \DateTimeImmutable('2026-05-01 08:30:00'), self::HASH, null, '50000.00', $now);
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('came late', held: true, unverified: UnverifiedHold::CameLate, seen: $seen);
        $this->give($payment);

        self::assertSame(PaymentService::NOTE_HELD_CAME_LATE, $payment->refresh()->note);
        $report = $this->report();
        foreach ([PaymentService::NOTE_HELD_CAME_LATE, 'هنگام باز شدن پرداخت ' . Money::format('50000'), $now === null ? 'حالا معلوم نیست' : 'حالا ' . Money::format($now), 'حق مشتری را به همان اندازه دستی بدهید', '«لغو پرداخت» را بزنید'] as $said) {
            self::assertStringContainsString($said, $report);
        }
        // How today's worth is found, in the note a shop with no report group has alone, and in the report.
        self::assertStringContainsString('مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز در «نرخ ارز»، یا نرخ نگه‌داشته پایین‌تر آنجا', PaymentService::NOTE_HELD_CAME_LATE);
        self::assertStringContainsString('مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز در «نرخ ارز»؛ اگر آنجا نرخ پایین‌تری نگه داشته شده است، با همان نرخ پایین‌تر، و اگر آنجا نرخ به‌روزی نمی‌بینید', $report);
        self::assertStringNotContainsString('درگاه', $report);
        self::assertStringNotContainsString('حقش را دستی بدهید', $report, 'said once, and at what it is worth');
        foreach (['پس از پایان مهلت پرداخت فرستاده شده است', 'ارزش امروز: '] as $again) {
            self::assertStringNotContainsString($again, $report, 'its own words say both');
        }
    }

    /** Less than the sum, with its comment, and late: held as any short one is, and worth what it is today all the same. */
    #[TestWith(['+30 hours', '30007.00', null], 'its own, less than the sum')]
    #[TestWith(['+30 hours', '30007.00', UnverifiedHold::Unclaimed], 'anybody\'s')]
    #[TestWith(['+10 minutes', null, null], 'in time, and no rate')]
    public function testOneHeldInOtherWordsIsSaidToBeLateAndWhatItIsWorthNow(string $at, ?string $worth, ?UnverifiedHold $why): void
    {
        $payment = $this->opened();
        $seen = new SeenTransfer(Currency::USDT, '0.3', now()->modify($at)->toDateTimeImmutable(), self::HASH, worthNow: $worth);
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('less than it asked', held: true, unverified: $why, seen: $seen);
        $this->give($payment);

        $report = $this->report();
        self::assertStringContainsString('<code>0.3</code>', $report);
        foreach (['ارزش امروز: ' . Money::format($worth ?? '0'), 'پس از پایان مهلت پرداخت فرستاده شده است؛ ارزش امروز آن را ببینید', 'اگر مال همین مشتری است و ارزش امروزش از مبلغ پرداخت کمتر است، حق او به همان اندازه است'] as $said) {
            self::assertSame($worth !== null, str_contains($report, $said), $said);
        }
    }

    /** Its own money come for it once it was held, long after its time: worth what it is today as well. */
    public function testMoneyThatCameLateForAHeldPaymentIsSaidToBeLate(): void
    {
        $payment = $this->opened();
        $this->holds();
        $this->give($payment);
        $said = fn(string $at): string => $this->told(fn() => $this->service(ShopReports::class)->heldMoneyCame($payment->refresh(), 'amo-1', new SeenTransfer(Currency::USDT, self::units($payment), now()->modify($at)->toDateTimeImmutable(), self::HASH, worthNow: '45000.00'), false, false, false));

        self::assertStringNotContainsString('پس از پایان مهلت پرداخت فرستاده شده است', $said('+50 minutes'));
        self::assertStringContainsString('پس از پایان مهلت پرداخت فرستاده شده است؛ ارزش امروز آن را ببینید (مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز', $said('+30 hours'));
        self::assertStringContainsString('ارزش امروز: ' . Money::format('45000'), $this->report());
    }

    /** Never opened, its network or Telegram out of reach: the reason its card and its customer's order give. */
    public function testOneThatCouldNotBeOpenedSpeaksOfNoGateway(): void
    {
        $payment = $this->opened();
        $payment->forceFill(['status' => PaymentStatus::Failed, 'note' => GatewayUnavailableException::UNAVAILABLE])->save();
        $words = 'این روش پرداخت الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید یا روش دیگری را انتخاب کنید.';

        self::assertSame($words, $this->service(PaymentDirectory::class)->present($payment)['description']);
        self::assertSame($words, $this->service(OrderPresenter::class)->payment($payment)['note']);
        self::assertSame($words, PaymentService::noteWords(GatewayUnavailableException::UNAVAILABLE, MoneyPlace::Telegram));
        self::assertSame(GatewayUnavailableException::UNAVAILABLE, PaymentService::noteWords(GatewayUnavailableException::UNAVAILABLE, MoneyPlace::Panel));
    }

    public function testNoOtherReportOfItSpeaksOfAGateway(): void
    {
        $payment = $this->opened();
        $reports = $this->service(ShopReports::class);
        $sent = [
            // More in the very transfer that paid it, or another: whichever, support looks for more than the sum.
            'more than its sum' => [static fn() => $reports->paidBesides($payment, 'amo-1', self::DETAIL), 'بیشتر از مبلغ آن به کیف پول فروشگاه رسیده است: در همان واریز یا با واریز دیگری'],
            // The payment's own worth stands above it, of the day it was opened: the coin may have fallen since.
            'more than its sum, what it is worth' => [static fn() => $reports->paidBesides($payment, 'amo-1', self::DETAIL), 'حقش به اندازه ارزش امروز همان مقدار بیشتر است (مقداری که رسیده است ضرب در «نرخ خوانده‌شده» همان ارز'],
            'more than its sum, in its title' => [static fn() => $reports->paidBesides($payment, 'amo-1', self::DETAIL), 'پول بیشتری روی پرداخت آنلاین تسویه‌شده'],
            'its network never answered' => [static fn() => $reports->unansweredPayment($payment, 'amo-1', 'out of reach'), 'با «ثبت هش تراکنش» ثبت کنید'],
            'a hash not asked about' => [static fn() => $reports->unaskedReturn($payment, 'amo-1', self::HASH, 'dropped', true), 'هش تراکنش: <code>' . self::HASH . '</code>'],
        ];
        foreach ($sent as $case => [$send, $said]) {
            $send();
            $report = $this->report();
            self::assertStringContainsString($said, $report, $case);
            self::assertStringContainsString(self::units($payment), $report, $case);
            self::assertStringNotContainsString('درگاه', $report, $case);
            self::assertStringNotContainsString('amo-1', $report, "{$case}: the shop's own number is nowhere to be looked up");
        }
    }

    public function testThePanelAsksForAHashAndSaysItsNetworkDidNotAnswer(): void
    {
        $payment = $this->opened();
        $this->configureAdmin();
        $this->loginAsAdmin();
        $path = "/api/admin/payments/{$payment->id}";
        foreach (['', 'سلام'] as $typed) {
            $refused = $this->postJson("{$path}/transaction", ['transaction' => $typed]);
            self::assertSame([422, [CoinTransfers::NOT_A_HASH]], [$refused->getStatusCode(), $this->decode($refused)['errors']['transaction'] ?? null], $typed);
        }

        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('out of reach');
        $asked = $this->postJson("{$path}/check");
        self::assertSame([503, PaymentsController::NETWORK_DOWN], [$asked->getStatusCode(), $this->decode($asked)['message']]);
        $given = $this->postJson("{$path}/transaction", ['transaction' => self::HASH]);
        self::assertSame([503, PaymentsController::NETWORK_DOWN_KEPT], [$given->getStatusCode(), $this->decode($given)['message']]);
        self::assertSame([['tx' => self::HASH]], $payment->refresh()->invoice['heard'], 'kept, as it says');
    }

    /** Paid in Telegram Stars, opened by a bot the shop has no more: no merchant code to put back, nor a gateway's panel to look in. */
    public function testAStarsPaymentOfAnotherBotSpeaksOfThatBot(): void
    {
        $payment = Payment::query()->create(['order_id' => $this->topUpOrder($this->customer(['telegram_id' => 7009]), '50000.00')->id, 'payment_method_id' => $this->starsMethod()->id, 'status' => PaymentStatus::Pending, 'amount' => '50000.00']);
        $payment->forceFill(['link' => 'https://t.me/$x', 'link_expires_at' => now()->addHour(), 'invoice' => ['payload' => 'p', 'stars' => 39, 'since' => 0, CredentialBound::PRINT => 'another bot\'s']])->save();
        $this->loginAsAdmin();

        $asked = $this->postJson("/api/admin/payments/{$payment->id}/check");

        self::assertSame([503, PaymentsController::BOT_MOVED], [$asked->getStatusCode(), $this->decode($asked)['message'] ?? null]);
        self::assertSame(MoneyPlace::Telegram->name(), $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment']['money_place'] ?? null);
    }

    /** The bot's own list out of reach: no gateway company went silent, and support is not sent to one. */
    public function testAStarsPaymentTelegramWouldNotAnswerAboutSaysTelegram(): void
    {
        FakeStars::under($this->telegram());
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
        $payment = $this->opened($this->starsMethod());
        $this->telegram()->on('getStarTransactions', static fn() => FakeTelegram::error(502, 'Bad Gateway'));
        $this->loginAsAdmin();

        $asked = $this->postJson("/api/admin/payments/{$payment->id}/check");
        self::assertSame([503, PaymentsController::TELEGRAM_DOWN], [$asked->getStatusCode(), $this->decode($asked)['message'] ?? null]);

        $actions = $this->service(PaymentActions::class);
        foreach (['approve', 'transaction'] as $action) {
            self::assertStringContainsString('تلگرام', $actions->refusal($payment, $action));
            self::assertStringNotContainsString('درگاه', $actions->refusal($payment, $action));
        }
        $this->service(ShopReports::class)->unansweredPayment($payment, 'amo-1', 'Bad Gateway');
        self::assertStringContainsString('«استعلام از تلگرام»', $this->report());
        self::assertStringNotContainsString('درگاه', $this->report());
    }

    /** Each note a payment with no gateway company may carry, in the words of where its money is; any other's as it is kept. */
    public function testANotesWordsAreChosenByWhereThePaymentsMoneyIsSeen(): void
    {
        $both = [PaymentService::NOTE_LINK_CLOSED, PaymentService::NOTE_UNANSWERED, PaymentService::NOTE_HELD, PaymentService::NOTE_HELD_UNCONFIRMED, PaymentService::NOTE_UNSETTLED, PaymentService::NOTE_CLOSED_WITH_MONEY];
        $notes = [
            [MoneyPlace::Network, [...$both, PaymentService::NOTE_UNFOLLOWED_RETURNS, PaymentService::NOTE_HELD_UNCLAIMED, PaymentService::NOTE_HELD_CAME_LATE]],
            [MoneyPlace::Telegram, [...$both, PaymentService::NOTE_UNFOLLOWED]],
        ];
        foreach ($notes as [$place, $carried]) {
            foreach ($carried as $note) {
                self::assertStringNotContainsString('درگاه', (string) PaymentService::noteWords($note, $place), $note);
                self::assertSame($note, PaymentService::noteWords($note, MoneyPlace::Panel));
            }
            self::assertSame(['دلیل پشتیبانی', null], [PaymentService::noteWords('دلیل پشتیبانی', $place), PaymentService::noteWords(null, $place)]);
        }
    }

    /** The panel's row, the bot's card that reads it and the customer's own order: one note, worded alike. */
    public function testAClosedPaymentsNoteIsItsNetworksOnEveryScreen(): void
    {
        $payment = $this->opened();
        $payment->forceFill(['status' => PaymentStatus::Failed, 'note' => PaymentService::NOTE_UNANSWERED])->save();
        $words = PaymentService::noteWords(PaymentService::NOTE_UNANSWERED, MoneyPlace::Network);

        self::assertSame($words, $this->service(PaymentDirectory::class)->present($payment)['description']);
        self::assertSame($words, $this->service(OrderPresenter::class)->payment($payment)['note']);
    }

    /** The network's word from here on: a transfer that is no payment's by its amount. */
    private function holds(): void
    {
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException(self::DETAIL, held: true);
    }

    private function give(Payment $payment): void
    {
        try {
            $this->service(OnlinePayments::class)->heardReturn($payment, ['tx' => self::HASH]);
            self::fail('not held');
        } catch (GatewayUnavailableException $e) {
            self::assertTrue($e->held);
        }
    }

    private function opened(?PaymentMethod $method = null): Payment
    {
        $user = $this->customer();
        $order = $this->topUpOrder($user, '50000.00');

        return $this->service(Checkout::class)->pay($user, $method ?? $this->chainMethod(), OrderType::WalletTopUp, '50000', static fn() => $order)->payment()->refresh();
    }

    /** What `$reports` told the report group. */
    private function told(\Closure $reports): string
    {
        $reports();

        return $this->report();
    }

    private function report(): string
    {
        return (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
    }
}
