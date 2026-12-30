<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Handlers\OnlinePaymentHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\TransactionHashHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\BotTestCase;
use Tests\Support\ChainDriver;
use Tests\Support\ChainGateway;
use Tests\Support\FakeTelegram;
use Tests\Support\PaysOnChain;

/**
 * A payment made straight on a blockchain in the bot: the coin, its network, the exact amount and the address (with the
 * comment where there is one), each with its copy button, the shop's page with the QR code, «🔄 بررسی پرداخت» in words of
 * its own and «🔎 ثبت هش تراکنش» — the hash or an explorer's link typed, kept and asked with, and what came of it told:
 * paid, found and not final, not found, no hash at all, held for support, the network silent. A few tries a payment, and
 * nobody else's payment.
 */
final class BotCoinPaymentTest extends BotTestCase
{
    use PaysOnChain;

    private ChainDriver $chain;
    private Server $server;
    private Plan $plan;
    private PaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chain = $this->onChain();
        $this->config(['app.url' => 'https://shop.example']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->customer();
        $this->method = $this->chainMethod();
    }

    public function testThePaymentSaysWhatToSendWhereWithACopyButtonForEach(): void
    {
        $payment = $this->opened();

        self::assertSame('1.2017', self::units($payment), 'a part of a cent over the 1.20 the order comes to');
        self::assertSame([$this->page($payment)], $this->said());
        self::assertStringNotContainsString('1.20 USDT', $this->said()[0], 'never the rounder sum beside the one to send');
        self::assertSame([
            [
                ['text' => self::text(BotText::PayCoinCopyAddress), 'copy_text' => ['text' => ChainGateway::ADDRESS]],
                ['text' => self::text(BotText::PayCoinCopyAmount), 'copy_text' => ['text' => '1.2017']],
            ],
            [['text' => self::text(BotText::PayCoinPage), 'url' => (string) $payment->link]],
            [['text' => self::text(BotText::PayOnlineCheck), 'callback_data' => OnlinePaymentHandler::checkCallback($payment)]],
            [['text' => self::text(BotText::PayCoinHash), 'callback_data' => TransactionHashHandler::stateFor($payment)]],
            [['text' => self::text(BotText::Back), 'callback_data' => $this->checkoutOf($this->plan, $this->server)]],
        ], $this->inlineKeyboard(0));
        self::assertStringEndsWith('?go=1', (string) $payment->link, 'the shop\'s own page');
        self::assertNull($this->state(), 'nothing awaited until the hash is asked for');
    }

    public function testACommentTheTransferMustCarryComesWithItsOwnCopyButton(): void
    {
        $this->chain->memo = '48213705';

        $payment = $this->opened();

        self::assertSame([$this->page($payment, '48213705')], $this->said());
        self::assertSame([['text' => self::text(BotText::PayCoinCopyMemo), 'copy_text' => ['text' => '48213705']]], $this->inlineKeyboard(0)[1]);
    }

    public function testACheckSpeaksOfTheNetworkNotOfAGateway(): void
    {
        $payment = $this->opened();
        $check = $this->tap(OnlinePaymentHandler::checkCallback($payment));

        $this->send($check);
        self::assertSame(self::text(BotText::PayCoinWaiting), $this->popup());
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame(self::text(BotText::PayCoinWaiting), $this->popup(), 'tapped again at once: never that it is asked only by a return');

        $this->later();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame(self::text(BotText::PayCoinUnreachable), $this->popup());

        $this->later();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame(self::text(BotText::PayCoinConfirming), $this->popup());

        // Its checkout opened again: waited for, the address not shown to be sent to twice.
        $this->send($this->tap(PurchaseHandler::reopenCallback($payment->order_id)));
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->method)));
        self::assertSame([self::text(BotText::PayCoinConfirming)], $this->said());
        self::assertSame([OnlinePaymentHandler::checkCallback($payment), $this->checkoutOf($this->plan, $this->server)], $this->callbacks(0));
    }

    /**
     * Final and less than the sum: no waiting completes it, so what to do is said — to the check, the hash and the checkout
     * —, until the whole sum is on its way too.
     */
    public function testATransferOfLessThanTheSumIsNotSaidToBeOnItsWay(): void
    {
        $this->chain->memo = '7391';
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);
        $short = self::text(BotText::PayCoinShort);
        $checkout = function () use ($payment): void {
            $this->send($this->tap(PurchaseHandler::reopenCallback($payment->order_id)));
            $this->send($this->tap($this->payButton($this->plan, $this->server, $this->method)));
        };

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame($short, $this->popup());

        // A hash given on it — of that transfer, or of the whole sum not seen yet — is kept, the network answering or not,
        // and nothing said of it forbids sending what the screen asks for.
        $silent = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered', moneyIn: true);
        foreach ([[$this->chain->verdict, BotText::PayCoinHashShort], [$silent, BotText::PayCoinHashShortKept]] as [$verdict, $words]) {
            $this->chain->verdict = $verdict;
            $this->ask($payment);
            $this->send($this->message(self::HASH));
            self::assertSame([self::text($words)], $this->said());
            self::assertStringNotContainsString('دوباره پرداخت نکنید', $this->said()[0]);
            self::assertContains(PurchaseHandler::reopenCallback($payment->order_id), $this->callbacks(0), 'back to the address');
        }

        // A check the network does not answer: whether the whole sum has come is not known, never that it is on its way.
        $this->later();
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame(self::text(BotText::PayCoinShortUnread), $this->popup());

        // Its checkout again: what to send, and where, with the buttons that copy each and the hash's, under what came.
        $checkout();
        self::assertSame([BotTexts::paragraphs($short, $this->page($payment, '7391'))], $this->said());
        self::assertContains(TransactionHashHandler::stateFor($payment), $this->callbacks(0));
        self::assertSame([ChainGateway::ADDRESS, self::units($payment), '7391'], array_values(array_filter(array_map(static fn(array $button): ?string => $button['copy_text']['text'] ?? null, array_merge(...$this->inlineKeyboard(0))))));

        // The whole sum seen, not final: not to be sent again.
        $this->later();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
        self::assertSame(self::text(BotText::PayCoinConfirming), $this->popup());
        $checkout();
        self::assertSame([self::text(BotText::PayCoinConfirming)], $this->said());

        // Short once more, and the time over: support's, the address shown no more.
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);
        $this->service(OnlinePayments::class)->check($payment->refresh());
        Carbon::setTestNow(now()->addMinutes(61));
        $checkout();
        $over = self::text(BotText::PayCoinShortOver, ['order' => $payment->order_id]);
        self::assertStringContainsString("سفارش \u{200E}#{$payment->order_id} ", $over, 'support asks for the number: it is there to give');
        self::assertSame([$over], $this->said());
        foreach ([$this->chain->verdict, $silent] as $verdict) {
            $this->chain->verdict = $verdict;
            $this->later();
            $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));
            self::assertSame($over, $this->popup());
        }
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);
        $this->ask($payment);
        $this->send($this->message(self::HASH));
        self::assertSame([$over], $this->said());
        self::assertSame(1, Payment::query()->count());
    }

    /** Its order closed and nothing found: whoever sent it is told what the button under it is for. */
    public function testAPaymentWhoseOrderClosedSaysWhatOneWhoSentItDoes(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));

        self::assertSame([BotTexts::paragraphs(self::text(BotText::OrderNotPending), self::text(BotText::PayCoinHashHint))], $this->said());
        self::assertSame([TransactionHashHandler::stateFor($payment), MainMenu::HOME], $this->callbacks($this->buttonsCall()));
    }

    /** The network takes its time: a step the customer began meanwhile is theirs still, whatever came of the hash. */
    #[TestWith(['found'])]
    #[TestWith(['paid'])]
    #[TestWith(['silent'])]
    #[TestWith(['held'])]
    public function testAStepBegunWhileTheNetworkIsAskedIsLeftAsItIs(string $case): void
    {
        $payment = $this->opened();
        $this->ask($payment);
        $this->chain->verdict = static function () use ($case): OnlineVerdict {
            TelegramSession::of(self::CHAT)?->forceFill(['state' => 'topup.amount'])->save();

            return match ($case) {
                'found' => OnlineVerdict::waiting(moneyIn: true),
                'paid' => OnlineVerdict::paid(self::HASH),
                'silent' => throw new GatewayUnavailableException('no node answered'),
                default => throw new GatewayUnavailableException('another amount', held: true),
            };
        };

        $this->send($this->message(self::HASH));

        self::assertNotSame([], $this->said(), 'the hash is answered all the same');
        self::assertSame('topup.amount', $this->state());
    }

    /** Whichever way its checkout is reached — its page open, its time up, closed since —, what to send is shown no more once money is in. */
    public function testNoCheckoutShowsWhatToSendOnceMoneyIsIn(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $this->service(OnlinePayments::class)->check($payment);

        foreach ([[PaymentStatus::Pending, 0], [PaymentStatus::Pending, 70], [PaymentStatus::Failed, 0]] as [$status, $minutes]) {
            $payment->refresh()->forceFill(['status' => $status])->save();
            Carbon::setTestNow(now()->addMinutes($minutes));
            $this->send($this->tap(PurchaseHandler::reopenCallback($payment->order_id)));
            $this->send($this->tap($this->payButton($this->plan, $this->server, $this->method)));
            self::assertSame([self::text(BotText::PayCoinConfirming)], $this->said());
        }
        self::assertSame(1, Payment::query()->count());
    }

    public function testATimeUpStillTakesTheHashOfATransferMade(): void
    {
        $payment = $this->opened();
        Carbon::setTestNow(now()->addHours(2));

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));

        self::assertSame([BotTexts::paragraphs(self::text(BotText::PayCoinClosed, ['order' => $payment->order_id]), self::text(BotText::PayCoinHashHint))], $this->said());
        self::assertSame([TransactionHashHandler::stateFor($payment), PurchaseHandler::reopenCallback($payment->order_id)], $this->callbacks($this->buttonsCall()));

        $this->ask($payment);
        $this->send($this->message(self::HASH));
        self::assertSame([self::text(BotText::PayCoinHashClosed, ['order' => $payment->order_id])], $this->said());
        self::assertSame([TransactionHashHandler::stateFor($payment), PurchaseHandler::reopenCallback($payment->order_id)], $this->callbacks(0));

        // Found after all: settled, late as it is.
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->ask($payment);
        $this->send($this->message(self::HASH));
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function testAHashIsAskedForThenPaysThePaymentItsTransferFits(): void
    {
        $payment = $this->opened();
        $this->ask($payment);
        self::assertSame([self::text(BotText::PayCoinHashAsk, ['order' => $payment->order_id])], $this->said(), 'a message of its own: the address stays above');
        self::assertSame('sendMessage', $this->calls()[0]);
        self::assertSame(TransactionHashHandler::stateFor($payment), $this->state());

        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->send($this->message('https://tronscan.org/#/transaction/' . strtoupper(self::HASH)));

        self::assertSame([self::HASH], end($this->chain->asked), 'asked with the hash in the link');
        self::assertSame([PaymentStatus::Paid, self::HASH], [$payment->refresh()->status, $payment->reference]);
        self::assertNull($payment->reviewer, 'nobody of support named it');
        self::assertSame(OrderStatus::Fulfilled, $payment->order->status);
        self::assertSame(1, Notification::query()->where('type', 'payment_settled')->count(), 'the usual notice, once');
        self::assertSame(self::text(BotText::PayOnlineDone, ['order' => $payment->order_id]), $this->lastSaid());
        self::assertNull($this->state());
    }

    public function testAHashFoundAndNotFinalIsWaitedFor(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $this->ask($payment);

        $this->send($this->message(self::HASH));

        self::assertSame([self::text(BotText::PayCoinConfirming)], $this->said());
        self::assertSame([OnlinePaymentHandler::checkCallback($payment), PurchaseHandler::reopenCallback($payment->order_id)], $this->callbacks(0), 'no other hash asked for');
        self::assertNull($this->state());
    }

    public function testAHashNotFoundIsKeptForTheShopToAskWith(): void
    {
        $payment = $this->opened();
        $this->ask($payment);

        $this->send($this->message(self::HASH));

        self::assertSame([self::text(BotText::PayCoinHashNotFound)], $this->said());
        self::assertSame([['tx' => self::HASH]], $payment->refresh()->invoice['heard'] ?? null);
        self::assertContains(TransactionHashHandler::stateFor($payment), $this->callbacks(0), 'another may be given');
        self::assertNull($this->state(), 'the step is over: what is typed next is no hash');

        // Known a day later, its page long closed: the shop looked by itself all along.
        for ($hour = 0; $hour < OnlinePayments::NAMED_HOURS - 1; $hour++) {
            Carbon::setTestNow(now()->addHour());
            $this->service(OnlinePaymentsTask::class)->run();
        }
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);
        $this->chain->verdict = static fn(Payment $asked): OnlineVerdict => isset($asked->invoice['heard']) ? OnlineVerdict::paid(self::HASH) : OnlineVerdict::closed();
        Carbon::setTestNow(now()->addMinutes(30));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([self::HASH], end($this->chain->asked), 'the shop\'s later asks have it');
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    public function testWhatIsNoHashIsSaidSoAndAnotherAwaited(): void
    {
        $payment = $this->opened();
        $this->ask($payment);
        $asked = count($this->chain->asked);

        foreach ([$this->message(ChainGateway::ADDRESS), $this->message(null, ['photo' => [['file_id' => 'picture-1']]])] as $sent) {
            $this->send($sent);
            self::assertSame([self::text(BotText::PayCoinHashRefused, ['reason' => CoinTransfers::NOT_A_HASH])], $this->said());
            self::assertSame(TransactionHashHandler::stateFor($payment), $this->state());
        }
        self::assertCount($asked, $this->chain->asked, 'the network asked nothing');
        self::assertArrayNotHasKey('heard', $payment->refresh()->invoice ?? []);
    }

    public function testAHashTheNetworkCannotBeAskedAboutIsKept(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');
        $this->ask($payment);

        $this->send($this->message(self::HASH));

        self::assertSame([self::text(BotText::PayCoinHashKept)], $this->said());
        self::assertSame([['tx' => self::HASH]], $payment->refresh()->invoice['heard'] ?? null);
    }

    public function testAHashOfAnotherAmountHoldsThePaymentForSupport(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('asked 1.2017, received 0.2017', held: true);
        $this->ask($payment);

        $this->send($this->message(self::HASH));

        self::assertSame([htmlspecialchars(self::text(BotText::PayOnlineHeld))], $this->said());
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));

        // Held: no hash is taken any more.
        $asked = count($this->chain->asked);
        $this->ask($payment);
        self::assertSame(self::text(BotText::PayOnlineHeld), $this->popup());
        self::assertNull($this->state());
        self::assertCount($asked, $this->chain->asked);
    }

    public function testAFewHashesAPaymentAreAskedAbout(): void
    {
        $payment = $this->opened();
        for ($try = 0; $try < CoinTransfers::TRIES; $try++) {
            $this->ask($payment);
            $this->send($this->message(substr(self::HASH, 1) . $try));
            self::assertSame([self::text(BotText::PayCoinHashNotFound)], $this->said());
            $this->later();
        }
        $asked = count($this->chain->asked);

        $this->ask($payment);
        $this->send($this->message(self::HASH));

        self::assertStringContainsString('دقیقه دیگر دوباره امتحان کنید', $this->said()[0]);
        self::assertCount($asked, $this->chain->asked);
        self::assertSame(TransactionHashHandler::stateFor($payment), $this->state());
    }

    public function testLeavingTheStepLosesNothing(): void
    {
        $payment = $this->opened();
        $this->ask($payment);

        $this->send($this->tap(MainMenu::HOME));
        self::assertNull($this->state());

        $this->send($this->tap(PurchaseHandler::reopenCallback($payment->order_id)));
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->method)));
        self::assertSame([$this->page($payment)], $this->said(), 'the same payment, its amount unchanged');
        self::assertSame(1, Payment::query()->count());
    }

    public function testNobodyElsesPaymentTakesAHash(): void
    {
        $payment = $this->opened();
        $this->customer(['telegram_id' => 4242, 'first_name' => 'Sara']);

        $this->send($this->tap(TransactionHashHandler::stateFor($payment), chat: 4242));

        self::assertSame([self::text(BotText::OrderNotPending)], $this->said());
        self::assertNull(TelegramSession::of(4242)?->state);

        // Nor a payment of another kind: its gateway takes none from its payer.
        $card = $this->cardPayment($this->topUpOrder($payment->order->user, '50000.00'), $this->cardMethod());
        $this->send($this->tap(TransactionHashHandler::stateFor($card)));
        self::assertSame([self::text(BotText::OrderNotPending)], $this->said());
    }

    public function testAnOrderClosedMeanwhileStillTakesTheHashIntoTheWallet(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->ask($payment);

        $this->send($this->message(self::HASH));

        self::assertTrue($payment->refresh()->wentToWallet());
        self::assertSame('120000.00', $payment->order->user->refresh()->balance());
    }

    /** Its page over, the order opens a second payment: each keeps its own amount, and a hash goes to the one it is given on. */
    public function testASecondPaymentOfTheOrderHasItsOwnPageAndTheFirstStillTakesItsHash(): void
    {
        $first = $this->opened();
        Carbon::setTestNow(now()->addHours(2));
        $this->send($this->tap(OnlinePaymentHandler::checkCallback($first)));
        $second = $this->opened();
        self::assertSame([$first->order_id, 2], [$second->order_id, Payment::query()->count()]);
        self::assertSame([$this->page($second)], $this->said());

        // The first page's buttons are still in the chat: its transfer pays the order, and the second takes no hash then.
        $this->chain->verdict = static fn(Payment $asked): OnlineVerdict => $asked->id === $first->id ? OnlineVerdict::paid(self::HASH) : OnlineVerdict::waiting();
        $this->ask($first);
        $this->send($this->message(self::HASH));

        self::assertSame([PaymentStatus::Paid, OrderStatus::Fulfilled], [$first->refresh()->status, $first->order->status]);
        self::assertSame([PaymentStatus::Cancelled, false], [$second->refresh()->status, isset($second->invoice['heard'])]);
    }

    public function testTextSentAfterThePaymentWasPaidOrHeldMeanwhileEndsTheStep(): void
    {
        $paid = $this->opened();
        $this->ask($paid);
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->service(OnlinePayments::class)->check($paid);
        $asked = count($this->chain->asked);
        $this->send($this->message(self::HASH));
        self::assertSame([[self::text(BotText::PayOnlineAlreadyPaid)], null], [$this->said(), $this->state()]);

        $held = $this->opened();
        $this->ask($held);
        $held->forceFill(['invoice' => ['held' => 'another amount'] + ($held->refresh()->invoice ?? []), 'note' => PaymentService::NOTE_HELD])->save();
        $this->send($this->message(self::HASH));
        self::assertSame([[htmlspecialchars(self::text(BotText::PayOnlineHeld))], null], [$this->said(), $this->state()]);
        self::assertCount($asked, $this->chain->asked, 'nothing asked for either');
    }

    /** Settled by the hash or the check, its message refused by Telegram: never «try again» to one who just paid. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAPaymentSettledIsNeverToldAsFailedWhenItsMessageDoesNotGo(bool $byHash): void
    {
        $payment = $this->opened();
        if ($byHash) {
            $this->ask($payment);
        }
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $done = self::text(BotText::PayOnlineDone, ['order' => $payment->order_id]);
        $refused = static fn(array $params): mixed => ($params['text'] ?? '') === $done && ($params['parse_mode'] ?? '') === 'HTML' ? FakeTelegram::error(500, 'Internal Server Error') : ['message_id' => 77];
        $this->telegram()->on('sendMessage', $refused);
        $this->telegram()->on('editMessageText', $refused);

        $this->send($byHash ? $this->message(self::HASH) : $this->tap(OnlinePaymentHandler::checkCallback($payment)));

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame(strip_tags($done), $this->lastSaid());
        self::assertNotContains(self::text(BotText::Error), [$this->popup(), ...$this->said()]);
    }

    public function testATransferFoundForACancelledOrderIsWaitedForNeverCalledClosed(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);

        $this->send($this->tap(OnlinePaymentHandler::checkCallback($payment)));

        self::assertSame(self::text(BotText::PayCoinConfirming), $this->popup());
        self::assertSame([], $this->said());
    }

    /** The plan bought with the coin: its payment, shown. */
    private function opened(): Payment
    {
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->method)));

        return Payment::query()->latest('id')->firstOrFail();
    }

    /** «🔎 ثبت هش تراکنش» tapped. */
    private function ask(Payment $payment): void
    {
        $this->send($this->tap(TransactionHashHandler::stateFor($payment)));
    }

    /** Time enough for another check, as a person takes it. */
    private function later(): void
    {
        Carbon::setTestNow(now()->addSeconds(20));
    }

    private function state(): ?string
    {
        return TelegramSession::of(self::CHAT)?->state;
    }

    private function page(Payment $payment, ?string $memo = null): string
    {
        self::assertNotNull($payment->link_expires_at);

        return BotTexts::paragraphs(self::text(BotText::PayCoin, [
            'order' => $payment->order_id,
            'amount' => Money::format('120000'),
            'deadline' => self::text(BotText::PayOnlineDeadline, ['until' => Persian::date($payment->link_expires_at, withTime: true)]),
            'coin' => 'تتر (USDT)',
            'network' => PremiumText::name(ChainGateway::NETWORK, null),
            'coin_amount' => self::units($payment),
            'coin_address' => ChainGateway::ADDRESS,
            'memo_line' => $memo === null ? '' : self::text(BotText::PayCoinMemo, ['memo' => $memo]),
            'outcome' => self::text(BotText::ReceiptOutcomeSubscription),
        ]), self::text(BotText::PayCoinHashHint));
    }
}
