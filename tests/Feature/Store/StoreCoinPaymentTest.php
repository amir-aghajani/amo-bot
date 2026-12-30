<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\MoneyPlace;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerOnlinePayments;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\QrSvg;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\ChainDriver;
use Tests\Support\ChainGateway;
use Tests\Support\PaysOnChain;

/**
 * A payment made straight on a blockchain through the Store API: its page says what to send and where (`link.coin`), and
 * `POST /payments/{id}/transaction` takes the hash of the customer's own transfer — answered as a check is: paid, found
 * and not final (`money_in`), not found, over —, refusing what is no hash, another customer's payment, one of another
 * kind and one held for support; throttled as checks are, and a few a payment.
 */
final class StoreCoinPaymentTest extends HttpTestCase
{
    use PaysOnChain;

    private ChainDriver $chain;
    private Website $website;
    private User $customer;
    private PaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chain = $this->onChain();
        $this->telegram();
        $this->config(['app.url' => 'https://shop.example']);
        $this->website = $this->website();
        $this->customer = $this->customer();
        $this->method = $this->chainMethod();
        $this->bearer($this->customerSession($this->customer));
    }

    /** A coin payment has no gateway: a checkout that opens none speaks of the way to pay, as the payment does from then on. */
    public function testACheckoutThatOpensNoPaymentSpeaksOfTheWayToPay(): void
    {
        $this->chain->isOut = true;

        $words = (string) PaymentService::noteWords(GatewayUnavailableException::UNAVAILABLE, MoneyPlace::Network);
        $this->assertRefusedUnder('method_id', $words, $this->placeTopUp($this->website, 50000, $this->method));
        self::assertStringNotContainsString('درگاه', $words);
    }

    public function testTheCheckoutAnswersWhatToSendAndWhere(): void
    {
        $this->chain->memo = '48213705';
        $this->chain->uri = 'ton://transfer/UQ';

        $checkout = $this->decode($this->placeTopUp($this->website, 50000, $this->method))['checkout'];
        $payment = Payment::query()->sole();

        self::assertSame('link', $checkout['outcome']);
        self::assertSame([
            'currency' => 'USDT',
            'network' => ChainGateway::NETWORK,
            'address' => ChainGateway::ADDRESS,
            'amount' => self::units($payment),
            'memo' => '48213705',
            'uri' => 'ton://transfer/UQ',
            'qr' => QrSvg::dataUri(ChainGateway::ADDRESS),
        ], $checkout['link']['coin']);
        self::assertSame($payment->link, $checkout['link']['url'], 'the shop\'s own page');
        self::assertSame([true, false], [$checkout['order']['payments'][0]['takes_transaction'], $checkout['order']['payments'][0]['money_in']]);
    }

    public function testAHashThatFitsPaysThePayment(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);

        $check = $this->decode($this->give($payment, 'https://tronscan.org/#/transaction/' . self::HASH))['check'];

        self::assertSame(['paid', true, 'fulfilled', self::HASH, false], [$check['state'], $check['asked'], $check['order']['status'], $check['order']['payments'][0]['reference'], $check['order']['payments'][0]['takes_transaction']]);
        self::assertSame('50000.00', $this->customer->refresh()->balance());

        // Given again once paid (its answer lost): paid, nothing asked again.
        $asked = count($this->chain->asked);
        self::assertSame('paid', $this->decode($this->give($payment))['check']['state']);
        self::assertCount($asked, $this->chain->asked);
    }

    public function testAHashFoundIsToldFromOneNotFoundAndFromOneTooLate(): void
    {
        $payment = $this->opened();
        $said = fn(): array => (static fn(array $check): array => [$check['state'], $check['order']['payments'][0]['money_in'], $check['order']['payments'][0]['takes_transaction']])($this->decode($this->give($payment))['check']);

        self::assertSame(['waiting', false, true], $said());
        self::assertSame([['tx' => self::HASH]], $payment->refresh()->invoice['heard'] ?? null);

        Carbon::setTestNow(now()->addHours(2));
        self::assertSame(['closed', false, true], $said(), 'its time up, another hash may still be given');

        $other = $this->opened('top-up-2');
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        $check = $this->decode($this->give($other))['check'];
        self::assertSame(['waiting', true], [$check['state'], $check['order']['payments'][0]['money_in']]);
    }

    public function testWhatIsNoHashAndWhatTakesNoneAreRefused(): void
    {
        $payment = $this->opened();
        foreach (['', ChainGateway::ADDRESS] as $typed) {
            $this->assertRefusedUnder('transaction', CoinTransfers::NOT_A_HASH, $this->give($payment, $typed));
        }
        $this->assertRefusedUnder('transaction', CoinTransfers::NOT_A_HASH, $this->unchecked()->give($payment, str_repeat('a ', CoinTransfers::TYPED_MOST) . self::HASH));
        self::assertSame([], $this->chain->asked);

        $card = $this->cardPayment($this->topUpOrder($this->customer, '30000.00'), $this->cardMethod());
        $this->assertRefusedUnder('status', CustomerOnlinePayments::NOT_ONLINE, $this->give($card));
        $this->cubePay();
        $online = $this->decode($this->placeTopUp($this->website, 40000, $this->cubePayMethod(), 'top-up-3'))['checkout']['link'];
        $this->assertRefusedUnder('status', CoinTransfers::NOT_TAKEN, $this->give(Payment::query()->findOrFail($online['payment_id'])));
        self::assertNull($online['coin']);

        $this->bearer($this->customerSession($this->customer(['telegram_id' => 4242])));
        self::assertSame(404, $this->give($payment)->getStatusCode());
    }

    public function testANetworkOutOfReachSaysTheHashWasKept(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');

        $answer = $this->give($payment);

        $said = $this->decode($answer);
        self::assertSame([503, CheckoutRefusedException::HASH_KEPT, true, false], [$answer->getStatusCode(), $said['message'], $said['kept'] ?? null, isset($said['errors'])]);
        self::assertSame([['tx' => self::HASH]], $payment->refresh()->invoice['heard'] ?? null);
        self::assertArrayNotHasKey('kept', $this->decode($this->check($payment)), 'of a check, nothing of a hash');
    }

    /** Other calls kept theirs each time: to be given again, so refused under its field too. */
    public function testAHashThatCouldNotBeKeptIsSaidSo(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');
        // Another's hash kept between each read of the payment and this one's write.
        $written = 0;
        $others = static function (QueryExecuted $query) use (&$written, $payment): void {
            if ($written >= 12 || !str_starts_with(strtolower($query->sql), 'select *') || !str_contains($query->sql, 'payments')) {
                return;
            }
            $written++;
            $stored = json_decode((string) Payment::query()->whereKey($payment->id)->toBase()->value('invoice'), true);
            $stored['heard'] = [...array_slice($stored['heard'] ?? [], -3), ['tx' => hash('sha256', (string) $written)]];
            $stored['heard_dropped'] = $written;
            Payment::query()->whereKey($payment->id)->toBase()->update(['invoice' => json_encode($stored, JSON_THROW_ON_ERROR)]);
        };

        $answer = $this->whileListening(QueryExecuted::class, $others, fn(): ResponseInterface => $this->give($payment));

        $said = $this->decode($answer);
        self::assertSame([503, CheckoutRefusedException::HASH_UNKEPT, false, [CheckoutRefusedException::HASH_UNKEPT]], [$answer->getStatusCode(), $said['message'], $said['kept'] ?? null, $said['errors']['transaction'] ?? null]);
    }

    public function testAHashOfAnotherAmountIsSupports(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('another amount', held: true);

        self::assertSame(422, $this->give($payment)->getStatusCode());
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));
        $asked = count($this->chain->asked);
        self::assertSame(422, $this->give($payment)->getStatusCode());
        self::assertCount($asked, $this->chain->asked, 'held: asked about no more');
        $shown = $this->decode($this->get($this->storeApi($this->website, "/orders/{$payment->order_id}")))['order']['payments'][0];
        self::assertSame([true, false, null], [$shown['held'], $shown['takes_transaction'], $shown['link']]);
    }

    /** Held after its order closed: both doors say it is with support and not to be paid again, whatever is typed. */
    public function testAPaymentHeldAfterItsOrderClosedSaysSoToAHashAsToACheck(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->expire($payment->order, now()->addDay());
        $payment->refresh();
        $payment->forceFill(['status' => PaymentStatus::Cancelled, 'reviewer' => null, 'note' => PaymentService::NOTE_HELD, 'invoice' => ['held' => 'another amount'] + ($payment->invoice ?? [])])->save();
        self::assertTrue(OnlinePayments::awaitsDecision($payment));

        $words = sprintf(PaymentHeldException::MESSAGE, $payment->order_id);
        $this->assertRefusedUnder('status', $words, $this->check($payment));
        $this->assertRefusedUnder('status', $words, $this->give($payment));
        $this->assertRefusedUnder('status', $words, $this->give($payment, 'no hash'));
        self::assertSame([], $this->chain->asked);
    }

    /** The mark of money in stays on a payment: once support settled its hold, nothing is waited for any more. */
    public function testAPaymentHeldThenCancelledBySupportHasNoMoneyAwaited(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        self::assertSame([false, true], $this->standing($payment));
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('another amount', held: true);
        self::assertSame(422, $this->check($payment)->getStatusCode());
        self::assertSame([true, false], $this->shown($payment), 'held: said by `held` alone');

        $this->service(PaymentService::class)->cancelWithOrder($payment->refresh(), 'admin', null);

        self::assertSame([false, false], $this->shown($payment));
    }

    /** Never held, so its network is still asked: a transfer found after support's cancel is waited for. */
    public function testMoneySeenOnAPaymentSupportCancelledIsAwaited(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);

        self::assertSame([false, true], $this->standing($payment));
        self::assertSame([PaymentStatus::Cancelled, 'admin'], [$payment->refresh()->status, $payment->reviewer]);
    }

    /** Its transfer found, the address and the amount are offered no more, on its order or by the same checkout again. */
    public function testATransferFoundIsNeverAskedForAgain(): void
    {
        $payment = $this->opened();
        $link = fn(): ?array => $this->decode($this->get($this->storeApi($this->website, "/orders/{$payment->order_id}")))['order']['payments'][0]['link'];
        self::assertSame(ChainGateway::ADDRESS, $link()['coin']['address'] ?? null);

        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        self::assertSame([false, true], $this->standing($payment));

        self::assertNull($link());
        $words = sprintf(PaymentConfirmingException::NETWORK, $payment->order_id);
        foreach ([0, 70] as $minutes) {
            Carbon::setTestNow(now()->addMinutes($minutes));
            $again = $this->placeTopUp($this->website, 50000, $this->method, 'top-up-1');
            $this->assertRefusedUnder('status', $words, $again);
            self::assertStringNotContainsString(ChainGateway::ADDRESS, (string) $again->getBody());
        }
        self::assertSame(1, Payment::query()->count());
    }

    /** Final and less than the sum, or not final yet: the payment says which, and the checkout in its words. */
    public function testATransferOfLessThanTheSumIsToldFromOneNotFinal(): void
    {
        $payment = $this->opened();
        $told = function () use ($payment): array {
            $shown = $this->decode($this->check($payment))['check']['order']['payments'][0];

            return [$shown['money_in'], $shown['money_short'], $shown['link']['coin']['address'] ?? null];
        };
        $again = fn(): ResponseInterface => $this->placeTopUp($this->website, 50000, $this->method, 'top-up-1');
        self::assertSame([false, false, ChainGateway::ADDRESS], $told());

        // The one payment with money in that is to be paid again: its address stays, and its checkout answers the same page.
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);
        self::assertSame([true, true, ChainGateway::ADDRESS], $told());
        $checkout = $this->decode($again())['checkout'];
        self::assertSame(['link', $payment->id, self::units($payment)], [$checkout['outcome'], $checkout['link']['payment_id'], $checkout['link']['coin']['amount']]);

        // A hash given on it while the network is silent: kept, and nothing that forbids sending the whole sum.
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered', moneyIn: true);
        $kept = $this->decode($this->give($payment));
        self::assertSame([CheckoutRefusedException::HASH_KEPT_SHORT, true], [$kept['message'], $kept['kept'] ?? null]);
        self::assertStringNotContainsString('دوباره پرداخت نکنید', CheckoutRefusedException::HASH_KEPT_SHORT);
        $unread = $this->check($payment);
        self::assertSame([503, CheckoutRefusedException::SHORT_UNREAD], [$unread->getStatusCode(), $this->decode($unread)['message']]);
        self::assertSame('link', $this->decode($again())['checkout']['outcome'], 'its page, the network silent or not');

        // The whole sum on its way since.
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true);
        self::assertSame([true, false, null], $told());
        $this->assertRefusedUnder('status', sprintf(PaymentConfirmingException::NETWORK, $payment->order_id), $again());

        // Short to the end: support's, nothing more to send; then held, which speaks of it.
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true);
        $told();
        Carbon::setTestNow(now()->addMinutes(61));
        self::assertSame([true, true, null], $told());
        $this->assertRefusedUnder('status', sprintf(PaymentConfirmingException::SHORT, $payment->order_id), $again());
        self::assertSame(1, Payment::query()->count());
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('short', held: true);
        $this->check($payment);
        $shown = $this->decode($this->get($this->storeApi($this->website, "/orders/{$payment->order_id}")))['order']['payments'][0];
        self::assertSame([true, false, false], [$shown['held'], $shown['money_in'], $shown['money_short']]);
    }

    public function testACheckOfASilentNetworkSaysNotToPayAgain(): void
    {
        $payment = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');

        $answer = $this->check($payment);

        self::assertSame([503, BotText::PayCoinUnreachable->spec()->default], [$answer->getStatusCode(), $this->decode($answer)['message']], 'the bot\'s words');
    }

    public function testAFewHashesAPaymentThenA429(): void
    {
        $payment = $this->opened();
        for ($try = 0; $try < CoinTransfers::TRIES; $try++) {
            self::assertSame(200, $this->give($payment, substr(self::HASH, 1) . $try)->getStatusCode());
        }

        $refused = $this->give($payment);

        self::assertSame(429, $refused->getStatusCode());
        self::assertGreaterThan(0, (int) $refused->getHeaderLine('Retry-After'));
        self::assertCount(CoinTransfers::TRIES, $payment->refresh()->invoice['heard'] ?? []);
    }

    private function opened(string $key = 'top-up-1'): Payment
    {
        $this->placeTopUp($this->website, 50000, $this->method, $key);

        return Payment::query()->latest('id')->firstOrFail();
    }

    private function check(Payment $payment): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, "/payments/{$payment->id}/check"), []);
    }

    /** @return array{bool, bool} The payment's `held` and `money_in` as a check answers them */
    private function standing(Payment $payment): array
    {
        $shown = $this->decode($this->check($payment))['check']['order']['payments'][0];

        return [$shown['held'], $shown['money_in']];
    }

    /** @return array{bool, bool} Its `held` and `money_in` on its order */
    private function shown(Payment $payment): array
    {
        $shown = $this->decode($this->get($this->storeApi($this->website, "/orders/{$payment->order_id}")))['order']['payments'][0];

        return [$shown['held'], $shown['money_in']];
    }

    private function give(Payment $payment, string $typed = self::HASH): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, "/payments/{$payment->id}/transaction"), ['transaction' => $typed]);
    }
}
