<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Support\FakeAban;
use Tests\Support\FakeAqayePardakht;
use Tests\Support\FakeAtlasPay;
use Tests\Support\FakeBitPayIr;
use Tests\Support\FakeBluepal;
use Tests\Support\FakeBscNodes;
use Tests\Support\FakeCoinPayments;
use Tests\Support\FakeCryptoPay;
use Tests\Support\FakeCubePay;
use Tests\Support\FakeNextPay;
use Tests\Support\FakeNowPayments;
use Tests\Support\FakeOxaPay;
use Tests\Support\FakePayPing;
use Tests\Support\FakePayStar;
use Tests\Support\FakeRialit;
use Tests\Support\FakeRikhtam;
use Tests\Support\FakeStars;
use Tests\Support\FakeTelegram;
use Tests\Support\FakeToncenter;
use Tests\Support\FakeTronGrid;
use Tests\Support\FakeVandar;
use Tests\Support\FakeVariza;
use Tests\Support\FakeZarinpal;
use Tests\Support\FakeZibal;

/**
 * Every online gateway, its answer lost on the way — nothing in time, nothing at all, a proxy's page, JSON cut short or
 * another site's, an error after the work was done, too many requests —: of a payment made on it, such an answer is no
 * word (never waiting, paid, closed nor held), the next ask settles it once, though the gateway verified it at the lost
 * one; an opening unanswered so leaves the order open for another try; and a yes without what the gateway says beside
 * one delivers nothing.
 */
final class GatewayAnswersLostTest extends DatabaseTestCase
{
    /** Each online gateway, by its name in the fixtures (`<name>Method()`), and the stand-in for its API. */
    private const GATEWAYS = [
        'aban' => FakeAban::class,
        'aqayePardakht' => FakeAqayePardakht::class,
        'atlasPay' => FakeAtlasPay::class,
        'bitPayIr' => FakeBitPayIr::class,
        'bluepal' => FakeBluepal::class,
        'bscChain' => FakeBscNodes::class,
        'coinPayments' => FakeCoinPayments::class,
        'cryptoPay' => FakeCryptoPay::class,
        'cubePay' => FakeCubePay::class,
        'nextPay' => FakeNextPay::class,
        'nowPayments' => FakeNowPayments::class,
        'oxaPay' => FakeOxaPay::class,
        'payPing' => FakePayPing::class,
        'payStar' => FakePayStar::class,
        'rialit' => FakeRialit::class,
        'rikhtam' => FakeRikhtam::class,
        'stars' => FakeStars::class,
        'tonChain' => FakeToncenter::class,
        'tronChain' => FakeTronGrid::class,
        'vandar' => FakeVandar::class,
        'variza' => FakeVariza::class,
        'zarinpal' => FakeZarinpal::class,
        'zibal' => FakeZibal::class,
    ];

    /** The credential the shop asks each with, as its stand-in knows it. */
    private const KEYS = [
        'aban' => FakeAban::KEY,
        'aqayePardakht' => FakeAqayePardakht::PIN,
        'atlasPay' => FakeAtlasPay::KEY,
        'bitPayIr' => FakeBitPayIr::API,
        'bluepal' => FakeBluepal::KEY,
        'bscChain' => FakeBscNodes::KEY,
        'coinPayments' => FakeCoinPayments::SECRET,
        'cryptoPay' => FakeCryptoPay::TOKEN,
        'cubePay' => FakeCubePay::TOKEN,
        'nextPay' => FakeNextPay::KEY,
        'nowPayments' => FakeNowPayments::KEY,
        'oxaPay' => FakeOxaPay::KEY,
        'payPing' => FakePayPing::TOKEN,
        'payStar' => FakePayStar::GATEWAY,
        'rialit' => FakeRialit::KEY,
        'rikhtam' => FakeRikhtam::KEY,
        'stars' => FakeTelegram::TOKEN,
        'tonChain' => FakeToncenter::KEY,
        'tronChain' => FakeTronGrid::KEY,
        'vandar' => FakeVandar::KEY,
        'variza' => FakeVariza::KEY,
        'zarinpal' => FakeZarinpal::MERCHANT,
        'zibal' => FakeZibal::MERCHANT,
    ];

    /** Those with no question to ask: Variza's signed webhook is its one word. */
    private const NEVER_ASKED = ['variza'];

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->customer = $this->customer();
        // The shop's dollar, for the gateways asked in dollars at it.
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
    }

    #[DataProvider('asks')]
    public function testAPaidPaymentWhoseAnswerIsLostIsAskedAgainAndSettledOnce(string $gateway, string $path): void
    {
        [$method, $pay] = $this->gateway($gateway);

        $paid = 0;
        foreach (self::lost() as $how => $instead) {
            $payment = $this->topUp($method)['payment'];
            $ask = $pay((string) $payment->reference, $payment) ?? fn() => $this->service(OnlinePayments::class)->check($payment->refresh());

            $this->answerLost($path, $instead);
            try {
                $ask();
                self::fail("{$how}: taken for the gateway's word");
            } catch (GatewayUnavailableException $e) {
                self::assertFalse($e->held, "{$how}: {$e->detail}");
            }
            self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, $how);

            $this->service(OnlinePayments::class)->check($payment);
            self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, $how);
            self::assertSame(OrderStatus::Fulfilled, $payment->order->status, $how);
            self::assertSame(++$paid * 50_000 . '.00', $this->customer->balance(), "{$how}: credited once");
        }
    }

    /** @return iterable<string, array{string, string}> The gateway, and which of an ask's calls loses its answer */
    public static function asks(): iterable
    {
        yield 'Aban: its state' => ['aban', '/invoices/'];
        yield 'Aban: the claim' => ['aban', '/verify'];
        yield 'AqayePardakht' => ['aqayePardakht', '/verify'];
        yield 'AtlasPay' => ['atlasPay', '/verify'];
        yield 'BitPay.ir' => ['bitPayIr', '/gateway-result-second'];
        yield 'Bluepal' => ['bluepal', '/payments/verify/'];
        yield 'BNB Smart Chain: the owner\'s node' => ['bscChain', '/v1/'];
        yield 'CoinPayments' => ['coinPayments', '/merchant/invoices/'];
        yield 'Crypto Pay' => ['cryptoPay', '/getInvoices'];
        yield 'CubePay' => ['cubePay', '/verify-payment.php'];
        yield 'NextPay' => ['nextPay', '/verify'];
        yield 'NOWPayments' => ['nowPayments', '/payment/'];
        yield 'OxaPay' => ['oxaPay', '/payment/'];
        yield 'PayPing: its report' => ['payPing', '/v3/report/'];
        yield 'PayPing: the verify' => ['payPing', '/v3/pay/verify'];
        yield 'PayStar: its state' => ['payStar', '/inquiry'];
        yield 'PayStar: the verify' => ['payStar', '/verify'];
        yield 'Rialit' => ['rialit', '/status/'];
        yield 'Rikhtam' => ['rikhtam', '/api.php'];
        yield 'Telegram Stars' => ['stars', '/getStarTransactions'];
        yield 'TON: the wallet\'s list' => ['tonChain', '/transactions'];
        yield 'TRON: how far its index has come' => ['tronChain', '/v1/contracts/'];
        yield 'TRON: the wallet\'s list' => ['tronChain', '/transactions/trc20'];
        yield 'TRON: the transfer read once more' => ['tronChain', '/walletsolidity/gettransactioninfobyid'];
        yield 'Vandar: its state' => ['vandar', '/transaction'];
        yield 'Vandar: the verify' => ['vandar', '/verify'];
        yield 'Zarinpal: its state' => ['zarinpal', '/inquiry.json'];
        yield 'Zarinpal: the verify' => ['zarinpal', '/verify.json'];
        yield 'Zibal: its state' => ['zibal', '/v1/inquiry'];
        yield 'Zibal: the verify' => ['zibal', '/v1/verify'];
    }

    #[DataProvider('openings')]
    public function testAnOpeningWhoseAnswerIsLostLeavesTheOrderOpenForAnotherTry(string $gateway): void
    {
        [$method] = $this->gateway($gateway);

        // Another sum each time: a page still open for the last one would be shown again.
        $amount = 50_000;
        foreach (self::lost() as $how => $instead) {
            $amount += 1_000;
            $this->answerLost('/', $instead);
            $lost = $this->topUp($method, $amount);
            self::assertSame(CheckoutOutcome::Refused, $lost['outcome'], $how);
            self::assertSame(PaymentStatus::Failed, $lost['payment']->status, $how);
            self::assertSame(OrderStatus::Pending, $lost['payment']->order->status, $how);

            $again = $this->topUp($method, $amount);
            self::assertSame(CheckoutOutcome::Link, $again['outcome'], $how);
            self::assertSame($lost['payment']->order_id, $again['payment']->order_id, "{$how}: the same order");
        }
    }

    /** A gateway that writes the shop's own key back — «bad key …», a page quoting the request — tells it to no log line: what is logged is what a hold tells the report group too. */
    #[DataProvider('openings')]
    public function testAKeyTheGatewayRepeatsIsNeverLogged(string $gateway): void
    {
        [$method] = $this->gateway($gateway);
        $key = self::KEYS[$gateway];
        $quoting = "bad key {$key}, sent as " . rawurlencode("Bearer {$key}");
        $logs = $this->logs();

        $this->answerLost('/', self::json([400, (string) json_encode(['message' => $quoting, 'detail' => $quoting, 'title' => $quoting, 'error' => ['code' => 'bad_key', 'message' => $quoting], 'errors' => [$quoting], 'status' => $quoting, 'code' => -99])]));
        self::assertSame(CheckoutOutcome::Refused, $this->topUp($method)['outcome']);

        self::assertNotSame([], $logs->getRecords(), 'the refusal is logged');
        foreach ($logs->getRecords() as $record) {
            self::assertStringNotContainsStringIgnoringCase($key, (string) json_encode([$record->message, $record->context['detail'] ?? null, (string) ($record->context['exception'] ?? '')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function openings(): iterable
    {
        foreach (array_keys(self::GATEWAYS) as $gateway) {
            yield $gateway => [$gateway];
        }
    }

    public function testEveryOnlineGatewayTheShopHasIsAskedHere(): void
    {
        $registry = $this->service(GatewayRegistry::class);
        $online = [];
        foreach ($registry->all() as $driver) {
            if ($registry->kind($driver->describe()->key) === GatewayKind::Online) {
                $online[] = $driver->describe()->key;
            }
        }
        $keys = array_map(fn(string $gateway): string => $this->method($gateway)->driver, array_combine(array_keys(self::GATEWAYS), array_keys(self::GATEWAYS)));

        self::assertEqualsCanonicalizing($online, array_values($keys), 'an online gateway no opening is lost for: give it a line in GATEWAYS');
        $asked = array_unique(array_column(iterator_to_array(self::asks()), 0));
        self::assertEqualsCanonicalizing(array_diff(array_keys(self::GATEWAYS), self::NEVER_ASKED), $asked, 'an online gateway no ask is lost for: give it a line in asks()');
    }

    /** @param array<string, mixed> $said */
    #[DataProvider('bareYeses')]
    public function testABareYesDeliversNothing(string $gateway, string $path, array $said, bool $held): void
    {
        [$method, $pay] = $this->gateway($gateway);
        $payment = $this->topUp($method)['payment'];
        $pay((string) $payment->reference, $payment);

        $this->answerLost($path, self::json([200, (string) json_encode($said)]));
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh());
            self::fail('delivered for it');
        } catch (GatewayUnavailableException $e) {
            self::assertSame($held, $e->held, $e->detail);
        }
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, bool}> A yes without what its gateway says beside one, and whether support has it: held, or not the gateway's word at all — asked again */
    public static function bareYeses(): iterable
    {
        yield 'AqayePardakht: no status beside the code' => ['aqayePardakht', '/verify', ['code' => 1, 'msg' => 'ok'], false];
        yield 'Bluepal: paid now, no amount' => ['bluepal', '/payments/verify/', ['result' => 100, 'status' => 'success'], true];
        yield 'Bluepal: paid before, no amount' => ['bluepal', '/payments/verify/', ['result' => 201, 'status' => 'success', 'amount' => null], true];
        yield 'BNB Smart Chain: an envelope with a bare yes' => ['bscChain', '/v1/', ['jsonrpc' => '2.0', 'id' => 1, 'result' => true], false];
        yield 'CoinPayments: completed, no currency and no total' => ['coinPayments', '/merchant/invoices/', ['id' => '0a1b2c3d-0000-4000-8000-000000000001', 'status' => 'completed'], true];
        yield 'CoinPayments: a state that names no invoice' => ['coinPayments', '/merchant/invoices/', ['status' => 'completed'], false];
        yield 'Crypto Pay: no invoice' => ['cryptoPay', '/getInvoices', ['ok' => true, 'result' => ['items' => []]], false];
        yield 'NextPay: no amount' => ['nextPay', '/verify', ['code' => 0, 'message' => 'success'], true];
        yield 'OxaPay: no order and no price' => ['oxaPay', '/payment/', ['data' => ['track_id' => '193139644', 'status' => 'paid'], 'status' => 200], true];
        yield 'OxaPay: a state that names no payment' => ['oxaPay', '/payment/', ['data' => ['status' => 'paid'], 'status' => 200], false];
        yield 'PayPing: a code that is no payment\'s' => ['payPing', '/v3/pay/verify', ['code' => 0, 'message' => 'success'], false];
        yield 'TON: a transaction of no account' => ['tonChain', '/transactions', ['transactions' => [['finality' => 'finalized', 'hash' => 'paid']]], false];
        yield 'TRON: an index that does not say how far it has come' => ['tronChain', '/v1/contracts/', ['success' => true, 'data' => []], false];
        yield 'TRON: a list without its clock' => ['tronChain', '/transactions/trc20', ['success' => true, 'data' => []], false];
        yield 'TRON: a transaction without its receipt' => ['tronChain', '/walletsolidity/gettransactioninfobyid', ['id' => 'paid', 'result' => 'SUCCESS'], false];
        yield 'Telegram Stars: no transactions' => ['stars', '/getStarTransactions', ['ok' => true, 'result' => true], false];
        yield 'PayStar: paid, no payment named' => ['payStar', '/inquiry', ['status' => 1, 'data' => ['status' => 'SUCCEED']], false];
    }

    /** @return array<string, Response|null> What comes of an answer lost on its way; null: nothing in time */
    private static function lost(): array
    {
        return [
            'nothing in time' => null,
            'an empty 200' => new Response(200),
            'a page' => new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><html><body>درگاه در دست تعمیر است</body></html>'),
            'JSON cut short' => new Response(200, ['Content-Type' => 'application/json'], '{"status": 1, "result": 100, "code": 0, "am'),
            'an error after the work' => new Response(500, ['Content-Type' => 'application/json'], '{"message": "Server Error"}'),
            'a gateway in front of it' => new Response(504, ['Content-Type' => 'text/html'], '<html><h1>504 Gateway Time-out</h1></html>'),
            'too many requests' => new Response(429, ['Content-Type' => 'application/json'], '{"message": "Too Many Attempts."}'),
        ] + array_map(self::json(...), [
            // JSON that is not the gateway's: something else answering at its address.
            'another site' => [200, '{"status": "ok", "message": "It works"}'],
            'another site\'s success' => [200, '{"success": true, "ok": true, "data": {}}'],
            'nothing under each name' => [200, '{"success": null, "ok": null, "status": null, "paymentStatus": null, "result": null, "code": null, "amount": null, "message": null, "errors": null, "data": null, "paymentRefId": null, "clientRefId": null}'],
            'another site\'s payment required' => [402, '{"message": "Payment Required"}'],
            'another site\'s not found' => [404, '{"message": "Not Found"}'],
            'another site\'s conflict' => [409, '{"message": "Conflict"}'],
            'another site\'s gone' => [410, '{"message": "Gone"}'],
            'another site\'s refusal' => [422, '{"message": "Unprocessable Entity"}'],
        ]);
    }

    /** @param array{int, string} $answer */
    private static function json(array $answer): Response
    {
        return new Response($answer[0], ['Content-Type' => 'application/json'], $answer[1]);
    }

    /**
     * The gateway's method, and how its customer pays there: given the payment's reference, it leaves the payment paid at
     * the gateway — and answers how the shop is made to ask of it, for one asked only once its customer's return named it.
     *
     * @return array{PaymentMethod, \Closure(string, Payment): ?\Closure}
     */
    private function gateway(string $name): array
    {
        $fake = $this->outgoingFake(self::GATEWAYS[$name]);
        if ($fake instanceof FakeStars) {
            // The gateway is the shop's bot: its calls go where the outgoing ones do, for one to be lost.
            $this->telegramAsOutgoing();
        }
        if ($fake instanceof FakeBscNodes) {
            // Another node takes the place of one whose answer is lost: the owner's alone is there.
            $fake->ownAlone();
        }

        return [$this->method($name), function (string $reference, Payment $payment) use ($fake): ?\Closure {
            if ($fake instanceof FakeBitPayIr) {
                $word = ['trans_id' => $fake->pay($reference)];

                return fn() => $this->service(OnlinePayments::class)->heardReturn($payment, $word);
            }
            if ($fake instanceof FakePayStar) {
                $word = $fake->pay($reference);

                return fn() => $this->service(OnlinePayments::class)->heardReturn($payment, $word);
            }
            if ($fake instanceof FakeNowPayments) {
                // Asked only about a payment its signed notice named: of the coin picked, before it is paid.
                $id = $fake->pick($reference);
                self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->hear($payment, ['payment_id' => (string) $id], each: true));
                $fake->finish($id);

                return null;
            }
            match (true) {
                $fake instanceof FakeTronGrid, $fake instanceof FakeBscNodes, $fake instanceof FakeToncenter => $fake->pay($payment),
                $fake instanceof FakeAtlasPay => $fake->pay((int) ($payment->invoice['order_id'] ?? 0)),
                $fake instanceof FakeZibal => $fake->pay((int) $reference),
                $fake instanceof FakeAban, $fake instanceof FakeAqayePardakht, $fake instanceof FakeBluepal, $fake instanceof FakeCoinPayments, $fake instanceof FakeCryptoPay, $fake instanceof FakeCubePay, $fake instanceof FakeNextPay, $fake instanceof FakeOxaPay,
                $fake instanceof FakeStars, $fake instanceof FakePayPing, $fake instanceof FakeRialit, $fake instanceof FakeRikhtam, $fake instanceof FakeVandar, $fake instanceof FakeZarinpal => $fake->pay($reference),
                default => throw new \LogicException($fake::class . ' has no payment to make here.'),
            };

            return null;
        }];
    }

    /** A method of the gateway, as Tests\Support\Fixtures makes it. */
    private function method(string $gateway): PaymentMethod
    {
        $method = $this->{"{$gateway}Method"}();
        self::assertInstanceOf(PaymentMethod::class, $method);

        return $method;
    }

    /** @return array{outcome: CheckoutOutcome, payment: Payment} The customer pays `$amount` Toman into their wallet with the method: what the checkout came to */
    private function topUp(PaymentMethod $method, int $amount = 50_000): array
    {
        $orders = $this->service(OrderService::class);
        $result = $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, (string) $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, $amount, $key));

        return ['outcome' => $result->outcome, 'payment' => $result->payment()->refresh()];
    }
}
