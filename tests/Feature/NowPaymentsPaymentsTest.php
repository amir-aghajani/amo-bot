<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Forms\Fields\Field;
use App\Core\Http\Urls;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Controllers\GatewayWebhookController;
use App\Modules\Payments\Drivers\NowPayments\NowPaymentsDriver;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakeNowPayments;

/**
 * NOWPayments, an online gateway for crypto: a checkout opens an invoice in US dollars — here the order's Toman at the
 * method's own rate, a cent rounded up (the shop's rate and an exact dollar price: NowPaymentsRatesTest) —, its notices
 * (IPN) sent to the shop's one address for it and the customer's browser back to the payment's own; the key alone asks
 * only about a payment by its id, which only a notice signed with the method's IPN secret names — kept on the payment,
 * each payment of the invoice once —, and the shop then asks NOWPayments about it, never taking the notice's word:
 * finished in full is paid; confirming, confirmed and sending are money in; partially_paid, finished short, a deposit sent
 * again, or an answer for another invoice, order, currency or fewer dollars is held; expired or failed with money on it is
 * held, without it — or refunded — waits while the page is open and closes after; a late notice still settles it.
 */
final class NowPaymentsPaymentsTest extends HttpTestCase
{
    private User $customer;
    private PaymentMethod $method;
    private FakeNowPayments $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->now = $this->nowPayments();
        $this->customer = $this->customer();
        $this->method = $this->nowPaymentsMethod();
    }

    public function testItIsAnOnlineGatewayOfAKeyAnIpnSecretARateAndACoin(): void
    {
        $driver = $this->service(NowPaymentsDriver::class);
        $described = $driver->describe()->toArray();
        self::assertSame(['nowpayments', 'NOWPayments'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['api_key' => 'secret', 'ipn_secret' => 'secret', 'usd_rate' => 'number', 'coin' => 'text'], array_column($described['fields'], 'type', 'name'));
        self::assertStringContainsString(' https://shop.example/payments/webhooks/nowpayments ', $described['notes'][1], 'where its notices come, set apart to be read whole');
        self::assertSame('هر دلار ۱۰۰٬۰۰۰ تومان', $driver->summary(['usd_rate' => 100_000, 'coin' => '']));
        self::assertSame("هر دلار ۹۵٬۰۰۰ تومان · \u{2068}usdttrc20\u{2069}", $driver->summary(['usd_rate' => 95_000, 'coin' => 'usdttrc20']));

        // Its coin as NOWPayments writes it: lower case.
        $coin = array_values(array_filter($driver->describe()->form->fields, static fn(Field $field): bool => $field->name === 'coin'))[0];
        self::assertSame('usdttrc20', $coin->read(['coin' => ' USDTTRC20 '], null));
    }

    public function testTomanAreDollarsAtTheRateACentRoundedUp(): void
    {
        self::assertSame('0.50', Money::dollars(50_000, 100_000));
        self::assertSame('1.24', Money::dollars(123_456, 100_000));
        self::assertSame('1.00', Money::dollars(100_000, 100_000));
        self::assertSame('0.01', Money::dollars(1, 100_000), 'never nothing');
    }

    public function testACheckoutOpensAnInvoiceInDollarsWhoseNoticesComeToTheShopsAddress(): void
    {
        $result = $this->topUp('123456');

        self::assertSame(CheckoutOutcome::Link, $result->outcome);
        $id = $this->now->onlyInvoice();
        self::assertSame("https://nowpayments.io/payment/?iid={$id}", $result->payLink()->url);
        self::assertSame(['123456.00', null, null], [$result->payLink()->amount, $result->payLink()->fee, $result->payLink()->card], 'the order\'s own sum: the coin\'s is NOWPayments\' to show');
        self::assertSame(now()->addMinutes(60)->getTimestamp(), $result->payLink()->expiresAt?->getTimestamp());

        $payment = $result->payment()->refresh();
        $invoices = $this->service(OnlineInvoices::class);
        self::assertSame([
            'price_amount' => 1.24,
            'price_currency' => 'usd',
            'order_id' => $invoices->orderId($payment),
            'order_description' => "Order #{$payment->order_id}",
            'ipn_callback_url' => 'https://shop.example/payments/webhooks/nowpayments',
            'success_url' => $invoices->callbackUrl($payment),
            'cancel_url' => $invoices->callbackUrl($payment),
            'partially_paid_url' => $invoices->callbackUrl($payment),
        ], $this->now->invoices[$id], 'in dollars at the owner\'s rate, a cent rounded up; its description in Latin letters alone');
        self::assertSame(FakeNowPayments::KEY, $this->now->calls[0]['key'], 'the key in x-api-key');
        self::assertSame([$id, PaymentStatus::Pending], [$payment->reference, $payment->status]);
        self::assertSame(['invoice_id' => $id, 'ref' => $invoices->orderId($payment), 'usd' => '1.24', 'rate' => '100000', 'coin' => null], $payment->invoice);
        self::assertSame(['123456.00', Currency::USD, '1.24', '100000'], [$payment->amount, $payment->currency, $payment->currency_amount, $payment->currency_rate], 'the order\'s Toman, and the dollars asked beside it at the method\'s own rate');

        // A coin the owner set: the only one its page asks for.
        $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments USDT', coin: 'usdttrc20'));
        self::assertSame('usdttrc20', end($this->now->invoices)['pay_currency']);
    }

    public function testASignedNoticeNamesThePaymentTheShopAsksNowPaymentsAboutAndItIsPaidOnce(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick($this->now->onlyInvoice());

        // Back before any notice came: nothing to ask about yet, and NOWPayments is not asked.
        self::assertStringContainsString('هنوز تایید نشده است', (string) $this->browse($payment)->getBody());
        self::assertSame([], $this->now->callsTo("/payment/{$id}"));

        // Its notice of the coin picked: the payment's id kept, NOWPayments asked about it.
        $answer = $this->webhook($this->now->ipn($id));
        self::assertSame([200, ['received' => true]], [$answer->getStatusCode(), $this->decode($answer)]);
        $payment->refresh();
        self::assertSame([PaymentStatus::Pending, [['payment_id' => (string) $id]]], [$payment->status, $payment->invoice['heard']]);
        self::assertCount(1, $this->now->callsTo("/payment/{$id}"));

        // A notice saying it finished while NOWPayments says it waits: NOWPayments' word, not the notice's.
        self::assertSame(200, $this->webhook($this->now->ipn($id, ['payment_status' => 'finished', 'actually_paid' => 999]))->getStatusCode());
        self::assertSame([PaymentStatus::Pending, '0.00'], [$payment->refresh()->status, $this->customer->balance()]);
        self::assertSame([['payment_id' => (string) $id]], $payment->invoice['heard'], 'one payment, kept once');

        $this->now->confirming($id);
        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()), 'on its chain, being confirmed: money in');

        $this->now->finish($id);
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, (string) $id, OrderStatus::Fulfilled], [$payment->status, $payment->reference, $payment->order->status], 'the paid payment\'s id is its reference');
        self::assertSame('50000.00', $this->customer->balance(), 'the order\'s own sum');

        // Sent again (NOWPayments sends one at every step, and again on an error): heard, nothing more.
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        self::assertSame('50000.00', $this->customer->balance());
        self::assertStringContainsString('پرداخت شما تایید شد', (string) $this->browse($payment)->getBody());
    }

    public function testANoticeSignedTheNodeWayOrWithPersianTextIsBelievedToo(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $first = $this->now->pick($this->now->onlyInvoice());
        $second = $this->now->pick($this->now->onlyInvoice(), 'trx');

        self::assertSame(200, $this->webhook($this->now->ipn($first, ['order_description' => 'سفارش ۱۲', 'payment_extra_ids' => [5513339153, 5513339154]], way: 'node'))->getStatusCode());
        self::assertSame(200, $this->webhook($this->now->ipn($second, ['order_description' => 'سفارش ۱۲ / تتر']))->getStatusCode());

        self::assertSame([['payment_id' => (string) $first], ['payment_id' => (string) $second]], $payment->refresh()->invoice['heard']);
    }

    /**
     * Its numbers as NOWPayments writes them — JSON.stringify's 0.00001234, a few dollars of Bitcoin, where PHP would
     * write 1.234e-5 —: the signature is over the notice's own, written here by hand and never through PHP.
     */
    public function testANoticeIsSignedOverItsOwnNumbersAsJavaScriptWritesThem(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference, 'btc');
        $order = $this->service(OnlineInvoices::class)->orderId($payment);
        $body = '{"payment_id":' . $id . ',"invoice_id":' . $payment->reference . ',"payment_status":"waiting","pay_address":"bc1q/x",'
            . '"price_amount":0.5,"price_currency":"usd","pay_amount":0.00001234,"actually_paid":0,"pay_currency":"btc",'
            . '"order_id":"' . $order . '","outcome_amount":1e-7,"payment_extra_ids":[1,2],'
            . '"fee":{"currency":"btc","depositFee":0.000001,"withdrawalFee":0,"serviceFee":0}}';
        $sorted = '{"actually_paid":0,"fee":{"currency":"btc","depositFee":0.000001,"serviceFee":0,"withdrawalFee":0},'
            . '"invoice_id":' . $payment->reference . ',"order_id":"' . $order . '","outcome_amount":1e-7,"pay_address":"bc1q/x",'
            . '"pay_amount":0.00001234,"pay_currency":"btc","payment_extra_ids":[1,2],"payment_id":' . $id . ','
            . '"payment_status":"waiting","price_amount":0.5,"price_currency":"usd"}';

        $answer = $this->webhook(['body' => $body, 'headers' => ['Content-Type' => 'application/json', 'x-nowpayments-sig' => hash_hmac('sha512', $sorted, FakeNowPayments::IPN_SECRET)]]);

        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        self::assertSame([['payment_id' => (string) $id]], $payment->refresh()->invoice['heard']);
    }

    /**
     * A list signed the Node.js way is an object of its indexes, and JavaScript writes those by their number — "2" before
     * "10" —, never as text: a notice naming eleven payments, its signed string written here by hand as JSON.stringify
     * writes it, and one the fake signs that way.
     */
    public function testAListOfElevenSignedTheNodeWayIsBelieved(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $extra = range(101, 111);
        $body = '{"payment_id":' . $id . ',"invoice_id":' . $payment->reference . ',"payment_status":"waiting","payment_extra_ids":' . json_encode($extra) . '}';
        $indexes = implode(',', array_map(static fn(int $at, int $value): string => "\"{$at}\":{$value}", array_keys($extra), $extra));
        $sorted = '{"invoice_id":' . $payment->reference . ',"payment_extra_ids":{' . $indexes . '},"payment_id":' . $id . ',"payment_status":"waiting"}';
        self::assertStringContainsString('"9":110,"10":111}', $sorted, 'by their number');

        $answer = $this->webhook(['body' => $body, 'headers' => ['x-nowpayments-sig' => hash_hmac('sha512', $sorted, FakeNowPayments::IPN_SECRET)]]);
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());

        $other = $this->now->pick((string) $payment->reference);
        self::assertSame(200, $this->webhook($this->now->ipn($other, ['payment_extra_ids' => range(1, 12)], way: 'node'))->getStatusCode());
        self::assertSame([['payment_id' => (string) $id], ['payment_id' => (string) $other]], $payment->refresh()->invoice['heard']);
    }

    public function testANoticeNoMethodSignsChangesNothing(): void
    {
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick($this->now->onlyInvoice());
        $this->now->finish($id);

        $forged = $this->webhook($this->now->ipn($id, secret: 'not-the-ipn-secret'));
        self::assertSame([400, GatewayWebhookController::UNSIGNED], [$forged->getStatusCode(), $this->decode($forged)['message']]);
        self::assertTrue($logs->hasWarningThatContains('A nowpayments webhook came whose signature no method checks'));

        // Signed, then changed on the way; or no signature at all.
        $signed = $this->now->ipn($id);
        $changed = ['body' => str_replace('"payment_status":"finished"', '"payment_status":"waiting"', $signed['body'])] + $signed;
        self::assertNotSame($signed['body'], $changed['body']);
        self::assertSame(400, $this->webhook($changed)->getStatusCode());
        $bare = $this->now->ipn($id);
        unset($bare['headers']['x-nowpayments-sig']);
        self::assertSame(400, $this->webhook($bare)->getStatusCode());

        $payment->refresh();
        self::assertSame([PaymentStatus::Pending, false], [$payment->status, isset($payment->invoice['heard'])]);
        self::assertSame([], $this->now->callsTo("/payment/{$id}"), 'nothing asked on a word nobody signed');
    }

    public function testEachStateOfAPaymentComesToWhatItMeansForTheShop(): void
    {
        $cases = [
            'waiting' => [fn(int $id) => null, PaymentStatus::Pending, false, false],
            'confirming' => [fn(int $id) => $this->now->confirming($id), PaymentStatus::Pending, true, false],
            'confirmed' => [fn(int $id) => $this->now->confirmed($id), PaymentStatus::Pending, true, false],
            'sending' => [fn(int $id) => $this->now->sending($id), PaymentStatus::Pending, true, false],
            'finished' => [fn(int $id) => $this->now->finish($id), PaymentStatus::Paid, false, false],
            'partially_paid' => [fn(int $id) => $this->now->payShort($id, 0.2), PaymentStatus::Pending, false, true],
            'failed with money' => [fn(int $id) => $this->now->fail($id, withMoney: true), PaymentStatus::Pending, false, true],
            'expired with money' => [fn(int $id) => $this->now->expire($id, withMoney: true), PaymentStatus::Pending, false, true],
            // Over with nothing on it: the customer may still pay on the page, in another coin, while it is open.
            'failed' => [fn(int $id) => $this->now->fail($id), PaymentStatus::Pending, false, false],
            'expired' => [fn(int $id) => $this->now->expire($id), PaymentStatus::Pending, false, false],
            'refunded' => [function (int $id): void {
                $this->now->finish($id);
                $this->now->refund($id);
            }, PaymentStatus::Pending, false, false],
        ];
        $n = 0;
        foreach ($cases as $case => [$move, $status, $moneyIn, $held]) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
            $id = $this->now->pick((string) $payment->reference);
            $move($id);

            self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode(), $case);
            $payment->refresh();
            self::assertSame([$status, $moneyIn, $held], [$payment->status, OnlinePayments::hasMoneyIn($payment), OnlinePayments::awaitsSupport($payment)], $case);
            if ($held) {
                self::assertSame($case === 'partially_paid' ? PaymentService::NOTE_HELD : PaymentService::NOTE_HELD_UNCONFIRMED, $payment->note, "{$case}: over is no confirmation");
            }
        }

        // Over with nothing on it, once its page closed: closed.
        Carbon::setTestNow(now()->addMinutes(61));
        foreach (Payment::query()->where('status', PaymentStatus::Pending->value)->whereNull('invoice->held')->whereNull('invoice->money_in')->with('method')->get() as $payment) {
            $state = $this->now->payments[(int) $payment->invoice['heard'][0]['payment_id']]['payment_status'];
            self::assertSame($state === 'waiting' ? OnlineState::Waiting : OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment), $state);
        }

        // A state NOWPayments has that the shop does not know: not answered, and nothing changes.
        $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->now->state($id, 'wrong_asset_confirmed');
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        try {
            $this->service(OnlinePayments::class)->check($payment);
            self::fail('a state the shop does not know');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString("said payment {$id} is in a state the shop does not know (HTTP 200): wrong_asset_confirmed", $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        // The same with money on it — a coin or network NOWPayments calls wrong —: held, never closed in time.
        $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->now->finish($id);
        $this->now->state($id, 'wrong_asset_confirmed');
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $payment->refresh();
        self::assertTrue(OnlinePayments::awaitsSupport($payment));
        self::assertStringContainsString("NOWPayments said payment {$id} is in a state the shop does not know (wrong_asset_confirmed) with money on it (" . $this->now->payments[$id]['actually_paid'] . ' usdttrc20)', (string) $payment->invoice['held']);
        self::assertSame(PaymentService::NOTE_HELD_UNCONFIRMED, $payment->note);
    }

    /** A deposit sent again is held whatever it came to; that NOWPayments confirmed it is said only of one it did. */
    public function testADepositSentAgainIsHeldAsConfirmedOnlyWhenItIs(): void
    {
        $cases = [
            'finished' => [fn(int $id) => null, PaymentService::NOTE_HELD],
            'partially_paid' => [fn(int $id) => $this->now->payShort($id, 0.2), PaymentService::NOTE_HELD],
            'expired with money' => [fn(int $id) => $this->now->expire($id, withMoney: true), PaymentService::NOTE_HELD_UNCONFIRMED],
            'a state the shop does not know' => [fn(int $id) => $this->now->state($id, 'wrong_asset_confirmed'), PaymentService::NOTE_HELD_UNCONFIRMED],
        ];
        $n = 0;
        foreach ($cases as $case => [$move, $note]) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
            $parent = $this->now->pick((string) $payment->reference);
            $this->now->expire($parent);
            $child = $this->now->repeat($parent, 0.6);
            $move($child);

            self::assertSame(200, $this->webhook($this->now->ipn($child))->getStatusCode(), $case);
            self::assertStringContainsString("payment {$child} of invoice {$payment->refresh()->reference} is a deposit sent again", (string) ($payment->invoice['held'] ?? ''), $case);
            self::assertSame($note, $payment->note, $case);
        }
    }

    /**
     * Dollars NOWPayments answers as a JSON number, read as it wrote them: $33.33 is never the 33.329999999999998 a float
     * holds, so a payment in full is paid — at every cent —, and one a cent short is held, said as it is.
     */
    public function testDollarsAnsweredAsANumberAreReadAsWritten(): void
    {
        $n = 0;
        foreach (['3333000', '803000', '123457000', '199999900'] as $toman) {
            $payment = $this->topUp($toman, $this->nowPaymentsMethod('NOWPayments ' . ++$n))->payment()->refresh();
            $id = $this->now->pick((string) $payment->reference);
            self::assertIsFloat($this->now->payments[$id]['price_amount'], 'a JSON number');
            $this->now->finish($id);
            self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
            $payment->refresh();
            self::assertSame(PaymentStatus::Paid, $payment->status, $payment->invoice['usd'] . ': ' . json_encode($payment->invoice['held'] ?? null));
        }

        // The coin's amount asked as text, the amount paid as a number: compared as written.
        $payment = $this->topUp('2500000', $this->nowPaymentsMethod('NOWPayments ' . ++$n))->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->now->finish($id, 25.25);
        $this->now->payments[$id]['pay_amount'] = '25.25';
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);

        $short = $this->topUp('3334000', $this->nowPaymentsMethod('NOWPayments ' . ++$n))->payment()->refresh();
        $id = $this->now->pick((string) $short->reference);
        $this->now->finish($id);
        $notice = $this->now->ipn($id);
        $this->now->payments[$id]['price_amount'] = 33.33;
        self::assertSame(200, $this->webhook($notice)->getStatusCode());
        $short->refresh();
        self::assertTrue(OnlinePayments::awaitsSupport($short));
        self::assertStringContainsString('for 33.33 usd — not payment #' . $short->id . '\'s invoice ' . $short->reference . ', order ', (string) $short->invoice['held']);
        self::assertStringEndsWith(', 33.34 usd', (string) $short->invoice['held']);
    }

    public function testAFinishedPaymentOfNothingIsHeldNotPaid(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->now->payments[$id]['pay_amount'] = 0;
        $this->now->finish($id, 0);

        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $payment->refresh();
        self::assertSame([PaymentStatus::Pending, true, '0.00'], [$payment->status, OnlinePayments::awaitsSupport($payment), $this->customer->balance()]);
        self::assertStringContainsString("NOWPayments finished payment {$id} for less than it asked (0 of 0 usdttrc20)", (string) $payment->invoice['held']);
    }

    /** Ten payments of one invoice heard, and an eleventh: it may be the one paid, so the payment is support's, said in the log. */
    public function testAnInvoiceNamingMoreThanTenPaymentsIsHeldForSupport(): void
    {
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(200, $this->webhook($this->now->ipn($this->now->pick((string) $payment->reference)))->getStatusCode());
        }
        self::assertCount(10, $payment->refresh()->invoice['heard']);
        self::assertFalse(OnlinePayments::isHeld($payment));

        $eleventh = $this->now->pick((string) $payment->reference);
        $this->now->finish($eleventh);
        self::assertSame(200, $this->webhook($this->now->ipn($eleventh))->getStatusCode());
        $payment->refresh();
        self::assertSame([PaymentStatus::Pending, true, 10], [$payment->status, OnlinePayments::awaitsSupport($payment), count($payment->invoice['heard'])]);
        self::assertStringContainsString("named more than 10 of its own payments for payment #{$payment->id} (its reference there {$payment->reference})", (string) $payment->invoice['held']);
        self::assertSame(PaymentService::NOTE_UNFOLLOWED, $payment->note, 'no gateway\'s word that did not fit: what it named could not be followed up');
        self::assertTrue($logs->hasErrorThatContains('named more than 10 of its own payments'));
    }

    /**
     * Two notices of one invoice's payments at once, the turn not had (a lock's folder not writable): the word another
     * call kept between this one's reading and its writing is read afresh and kept beside it, never written over.
     */
    public function testAWordKeptMeanwhileIsNeverWrittenOver(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $first = $this->now->pick((string) $payment->reference);
        $second = $this->now->pick((string) $payment->reference);
        $armed = true;
        // Once the payment was read afresh for this word, the other call writes its own.
        $other = function (QueryExecuted $query) use (&$armed, $payment, $first): void {
            if (!$armed || !str_starts_with(strtolower($query->sql), 'select') || !str_contains($query->sql, 'payments')) {
                return;
            }
            $armed = false;
            Payment::query()->whereKey($payment->id)->toBase()->update(['invoice' => json_encode(['heard' => [['payment_id' => (string) $first]]] + $payment->invoice, JSON_THROW_ON_ERROR)]);
        };

        $this->whileListening(QueryExecuted::class, $other, fn() => $this->service(OnlinePayments::class)->hear($payment, ['payment_id' => (string) $second], true));

        self::assertFalse($armed, 'the other call wrote');
        self::assertSame([['payment_id' => (string) $first], ['payment_id' => (string) $second]], $payment->refresh()->invoice['heard']);
    }

    public function testAnAnswerForAnotherInvoiceOrderCurrencyOrFewerDollarsIsHeld(): void
    {
        $changes = [
            'fewer dollars' => ['price_amount' => 0.4],
            'another currency' => ['price_currency' => 'eur'],
            'another invoice' => ['invoice_id' => 1234567890],
            'another order' => ['order_id' => 'amo-1-0000000000'],
            'no dollars said' => ['price_amount' => null],
        ];
        $n = 0;
        foreach ($changes as $case => $change) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
            $id = $this->now->pick((string) $payment->reference);
            $this->now->finish($id);
            $notice = $this->now->ipn($id);
            $this->now->payments[$id] = $change + $this->now->payments[$id];

            self::assertSame(200, $this->webhook($notice)->getStatusCode(), $case);
            $payment->refresh();
            self::assertSame([PaymentStatus::Pending, true], [$payment->status, OnlinePayments::awaitsSupport($payment)], $case);
            self::assertStringContainsString("NOWPayments said payment {$id} is of invoice", (string) $payment->invoice['held'], $case);
        }
        self::assertSame('0.00', $this->customer->balance());
    }

    /** Of a payment not as it was asked: confirmed is said only of one NOWPayments confirmed, and one with no money on it holds nothing. */
    public function testAnAnswerForAnotherInvoiceIsHeldForWhatNowPaymentsSaysOfItsMoney(): void
    {
        $cases = [
            'finished' => [fn(int $id) => $this->now->finish($id), PaymentService::NOTE_HELD],
            'partially_paid' => [fn(int $id) => $this->now->payShort($id, 0.2), PaymentService::NOTE_HELD],
            'confirming' => [fn(int $id) => $this->now->confirmed($id), PaymentService::NOTE_HELD_UNCONFIRMED],
            'expired with money' => [fn(int $id) => $this->now->expire($id, withMoney: true), PaymentService::NOTE_HELD_UNCONFIRMED],
            'refunded' => [function (int $id): void {
                $this->now->finish($id);
                $this->now->refund($id);
            }, PaymentService::NOTE_HELD_MONEY_BACK],
            'waiting' => [static fn(int $id) => null, null],
            'expired' => [fn(int $id) => $this->now->expire($id), null],
        ];
        $n = 0;
        foreach ($cases as $case => [$move, $note]) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
            $id = $this->now->pick((string) $payment->reference);
            $move($id);
            $notice = $this->now->ipn($id);
            $this->now->payments[$id] = ['invoice_id' => 1234567890] + $this->now->payments[$id];

            self::assertSame(200, $this->webhook($notice)->getStatusCode(), $case);
            self::assertSame([PaymentStatus::Pending, $note, $note !== null], [$payment->refresh()->status, $payment->note, OnlinePayments::isHeld($payment)], $case);
        }
    }

    public function testAPaymentFinishedShortOrADepositSentAgainIsHeld(): void
    {
        $short = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $short->reference);
        $this->now->finish($id, paid: 0.3);
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $short->refresh();
        self::assertTrue(OnlinePayments::awaitsSupport($short), 'finished for less of its coin than it asked: the merchant\'s word, support\'s to check');
        self::assertStringContainsString("NOWPayments finished payment {$id} for less than it asked (0.3 of 0.505 usdttrc20)", (string) $short->invoice['held']);

        // Paid short, then the rest sent again to its address: a payment of its own, never delivered by itself.
        $again = $this->topUp('40000', $this->nowPaymentsMethod('NOWPayments 2'))->payment()->refresh();
        $parent = $this->now->pick((string) $again->reference);
        $this->now->expire($parent);
        self::assertSame(200, $this->webhook($this->now->ipn($parent))->getStatusCode());
        $child = $this->now->repeat($parent, 0.404);
        self::assertSame(200, $this->webhook($this->now->ipn($child))->getStatusCode());
        $again->refresh();
        self::assertTrue(OnlinePayments::awaitsSupport($again));
        self::assertStringContainsString("NOWPayments' payment {$child} of invoice {$again->reference} is a deposit sent again", (string) $again->invoice['held']);
        self::assertSame('0.00', $this->customer->balance());
    }

    public function testACoinPickedAgainIsPaidByThatPaymentOfTheInvoice(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $first = $this->now->pick($this->now->onlyInvoice(), 'btc');
        self::assertSame(200, $this->webhook($this->now->ipn($first))->getStatusCode());

        $other = $this->now->pick($this->now->onlyInvoice(), 'usdttrc20');
        self::assertSame(200, $this->webhook($this->now->ipn($other))->getStatusCode());
        $this->now->finish($other);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment), 'the first still waits: the other is paid');
        self::assertSame([PaymentStatus::Paid, (string) $other], [$payment->refresh()->status, $payment->reference]);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testNothingHeardWaitsWhileThePageIsOpenThenClosesAndALateNoticeStillSettles(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment), 'the customer may still be paying');

        Carbon::setTestNow(now()->addMinutes(61));
        self::assertSame(OnlineState::Closed, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED], [$payment->refresh()->status, $payment->note]);
        self::assertSame([], $this->now->callsTo('/payment/'), 'nothing to ask about without a notice');

        // The coin came late, and its notice with it: still the customer's money.
        $id = $this->now->pick($this->now->onlyInvoice());
        $this->now->finish($id);
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAWrongKeyNoRateNoSecretAnHttpShopOrASumBelowTheCoinsLeastOpensNothingAndTheKeyIsNeverInAMessage(): void
    {
        $logs = $this->logs();

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments', key: 'NPWRONG-WRONGWR-ONGWRON-GWRONGW'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('NOWPayments would not open an invoice (HTTP 403, INVALID_API_KEY): Invalid api key — the API key is wrong'));

        // No rate of its own and none of the shop's («دلار آمریکا» off in «نرخ ارز»): refused before anything is ordered.
        $orders = Order::query()->count();
        try {
            $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments 2', rate: 0));
            self::fail('A method with no dollar rate took an order.');
        } catch (MethodUnavailableException $e) {
            self::assertSame('«NOWPayments 2» به دلار آمریکا پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.', $e->getMessage());
        }
        self::assertSame($orders, Order::query()->count(), 'nothing ordered');

        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments 3', secret: ''))->outcome);
        self::assertTrue($logs->hasWarningThatContains('has no IPN secret'));

        $this->now->least = '5.00';
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments 4'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('(HTTP 400, AMOUNT_MINIMAL_ERROR): amountTo is too small — less than the least NOWPayments takes'));
        $this->now->least = '0.10';

        $this->config(['app.url' => 'http://shop.example']);
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments 5'))->outcome);
        self::assertTrue($logs->hasWarningThatContains('APP_URL must start with https://'));
        self::assertSame([], $this->now->invoices, 'none opened');
        $this->config(['app.url' => 'https://shop.example']);

        // Out of reach: the shop's message never carries the key.
        $payment = $this->topUp('50000', $this->nowPaymentsMethod('NOWPayments 6'))->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->webhook($this->now->ipn($id));
        $this->now->down();
        try {
            $this->service(OnlinePayments::class)->check($payment->refresh());
            self::fail('out of reach');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString('NOWPayments is out of reach: cURL error 28', $e->detail);
            self::assertStringNotContainsString(FakeNowPayments::KEY, $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    /** An amount paid that NOWPayments writes as nothing the shop reads is money on it all the same: never taken for none. */
    public function testAnAmountPaidThatCannotBeReadIsMoneyOnIt(): void
    {
        $expired = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $expired->reference);
        $this->now->expire($id);
        $this->now->payments[$id]['actually_paid'] = '5.05e-1';
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $expired->refresh();
        self::assertSame([PaymentStatus::Pending, true], [$expired->status, OnlinePayments::awaitsSupport($expired)]);
        self::assertStringContainsString("NOWPayments' payment {$id} is expired with money on it (\"5.05e-1\" usdttrc20)", (string) $expired->invoice['held']);

        $finished = $this->topUp('40000', $this->nowPaymentsMethod('NOWPayments 2'))->payment()->refresh();
        $id = $this->now->pick((string) $finished->reference);
        $this->now->finish($id);
        $this->now->payments[$id]['actually_paid'] = 'all of it';
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $finished->refresh();
        self::assertSame([PaymentStatus::Pending, true, '0.00'], [$finished->status, OnlinePayments::awaitsSupport($finished), $this->customer->balance()]);
        self::assertStringContainsString("NOWPayments finished payment {$id} for less than it asked (\"all of it\" of 0.404 usdttrc20)", (string) $finished->invoice['held']);

        // None said at all: nothing on it.
        $none = $this->topUp('30000', $this->nowPaymentsMethod('NOWPayments 3'))->payment()->refresh();
        $id = $this->now->pick((string) $none->reference);
        $this->now->expire($id);
        $this->now->payments[$id]['actually_paid'] = null;
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        self::assertFalse(OnlinePayments::isHeld($none->refresh()));
    }

    /** An IPN secret of spaces alone would sign with none: it believes nothing. */
    public function testAnIpnSecretOfSpacesBelievesNothing(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->now->finish($id);
        $this->nowPaymentsMethod('NOWPayments spaces', secret: "  \t ");

        self::assertSame(400, $this->webhook($this->now->ipn($id, secret: ''))->getStatusCode(), 'signed with no key at all');
        self::assertSame(CheckoutOutcome::Refused, $this->topUp('40000', PaymentMethod::query()->where('label', 'NOWPayments spaces')->firstOrFail())->outcome, 'and opens nothing it could not hear of');
    }

    /** A body far past any notice is never read: a 400, however it is signed. */
    public function testABodyFarPastANoticeIsNeverRead(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        $this->now->finish($id);

        $big = $this->now->ipn($id, ['order_description' => str_repeat('x', 70_000)]);
        self::assertSame(400, $this->webhook($big)->getStatusCode(), 'signed, but past any notice');
        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, isset($payment->invoice['heard'])]);
        self::assertSame(200, $this->webhook($this->now->ipn($id, ['order_description' => str_repeat('x', 60_000)]))->getStatusCode(), 'a long one within it');
    }

    /**
     * JSON.stringify leaves the line and paragraph separators (U+2028, U+2029) as they are, where PHP escapes them even
     * with its letters unescaped: a notice signed the Node.js way with one in it, its signed string written here by hand
     * as the documentation's example writes it — the one it signs byte for byte —, and one the fake signs that way.
     */
    public function testALineSeparatorSignedTheNodeWayIsBelieved(): void
    {
        $body = '{"payment_id":5745459419,"invoice_id":4522625843,"payment_status":"finished","pay_address":"bc1q/x","price_amount":1.24,'
            . '"price_currency":"usd","pay_amount":0.00001234,"actually_paid":0.00001234,"pay_currency":"btc","order_id":"amo-1-x",'
            . "\"outcome_amount\":1e-7,\"order_description\":\"a\u{2028}b\"}";
        $signed = '{"actually_paid":0.00001234,"invoice_id":4522625843,"order_description":"a' . "\u{2028}" . 'b","order_id":"amo-1-x",'
            . '"outcome_amount":1e-7,"pay_address":"bc1q/x","pay_amount":0.00001234,"pay_currency":"btc","payment_id":5745459419,'
            . '"payment_status":"finished","price_amount":1.24,"price_currency":"usd"}';
        $answer = $this->webhook(['body' => $body, 'headers' => ['x-nowpayments-sig' => hash_hmac('sha512', $signed, FakeNowPayments::IPN_SECRET)]]);
        self::assertSame([200, ['received' => true]], [$answer->getStatusCode(), $this->decode($answer)], 'signed: an invoice not the shop\'s');

        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        self::assertSame(200, $this->webhook($this->now->ipn($id, ['order_description' => "a\u{2028}b\u{2029}c"], way: 'node'))->getStatusCode());
        self::assertSame([['payment_id' => (string) $id]], $payment->refresh()->invoice['heard']);
    }

    /**
     * More than ten payments named on a payment whose order closed meanwhile: held for support, the customer told nothing
     * — no money came that they would need telling of.
     */
    public function testTooManyPaymentsNamedOnAClosedOrderTellTheCustomerNothing(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        Payment::query()->whereKey($payment->id)->update(['status' => PaymentStatus::Cancelled->value]);
        for ($i = 0; $i < 11; $i++) {
            self::assertSame(200, $this->webhook($this->now->ipn($this->now->pick((string) $payment->reference)))->getStatusCode());
        }

        $payment->refresh();
        self::assertTrue(OnlinePayments::isHeld($payment) && OnlinePayments::awaitsDecision($payment));
        self::assertSame(0, Notification::query()->where('type', NoticeType::PaymentHeld->value)->count());
        self::assertNotContains(self::text(BotText::PaymentHeld, ['order' => $payment->order_id]), $this->telegram()->sentTo((int) $this->customer->telegram_id));
    }

    /**
     * A deposit sent again to a payment's address, as only its notice says — NOWPayments' answer about it not —, is held
     * all the same; and the mark a later notice adds to a payment heard before is kept beside it, never dropped as a
     * notice sent again.
     */
    public function testADepositSentAgainAsOnlyItsNoticeSaysIsHeld(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $parent = $this->now->pick((string) $payment->reference);
        $this->now->expire($parent);
        self::assertSame(200, $this->webhook($this->now->ipn($parent))->getStatusCode());
        $child = $this->now->repeat($parent, 0.505);
        $notice = $this->now->ipn($child);
        unset($this->now->payments[$child]['parent_payment_id'], $this->now->payments[$child]['origin_type']);

        self::assertSame(200, $this->webhook($notice)->getStatusCode());
        $payment->refresh();
        self::assertSame([PaymentStatus::Pending, true, '0.00'], [$payment->status, OnlinePayments::awaitsSupport($payment), $this->customer->balance()]);
        self::assertSame(['payment_id' => (string) $child, 'parent_payment_id' => (string) $parent, 'origin_type' => 'REPEATED'], $payment->invoice['heard'][1]);
        self::assertStringContainsString("NOWPayments' payment {$child} of invoice {$payment->reference} is a deposit sent again, or in another coin (of payment {$parent})", (string) $payment->invoice['held']);

        // Heard first unmarked, being confirmed; its next notice marks it: kept beside, and held.
        $later = $this->topUp('40000', $this->nowPaymentsMethod('NOWPayments 2'))->payment()->refresh();
        $first = $this->now->pick((string) $later->reference);
        $this->now->expire($first);
        self::assertSame(200, $this->webhook($this->now->ipn($first))->getStatusCode());
        $again = $this->now->repeat($first, 0.404);
        unset($this->now->payments[$again]['parent_payment_id'], $this->now->payments[$again]['origin_type']);
        $this->now->confirming($again);
        self::assertSame(200, $this->webhook($this->now->ipn($again))->getStatusCode());
        self::assertTrue(OnlinePayments::hasMoneyIn($later->refresh()));

        $this->now->finish($again);
        $marked = $this->now->ipn($again, ['parent_payment_id' => $first, 'origin_type' => 'REPEATED']);
        self::assertSame(200, $this->webhook($marked)->getStatusCode());
        $later->refresh();
        self::assertSame([['payment_id' => (string) $first], ['payment_id' => (string) $again], ['payment_id' => (string) $again, 'parent_payment_id' => (string) $first, 'origin_type' => 'REPEATED']], $later->invoice['heard']);
        self::assertSame([PaymentStatus::Pending, true], [$later->status, OnlinePayments::awaitsSupport($later)]);
        self::assertSame(200, $this->webhook($marked)->getStatusCode());
        self::assertCount(3, $later->refresh()->invoice['heard'], 'sent again: kept once');
    }

    /**
     * A notice of another payment of an invoice whose payment is held for support (paid short, then the rest sent again):
     * a 200 — nothing more is kept on a payment that is support's, and nothing is to be sent again.
     */
    public function testANoticeOfAnotherPaymentOnAHeldOneIsAnswered200(): void
    {
        $logs = $this->logs();
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $short = $this->now->pick((string) $payment->reference);
        $this->now->payShort($short, 0.2);
        self::assertSame(200, $this->webhook($this->now->ipn($short))->getStatusCode());
        self::assertTrue(OnlinePayments::awaitsSupport($payment->refresh()));

        $rest = $this->now->repeat($short, 0.305);
        $other = $this->now->pick((string) $payment->reference, 'btc');
        foreach ([$rest, $other] as $id) {
            self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        }
        $payment->refresh();
        self::assertSame([PaymentStatus::Pending, true, [['payment_id' => (string) $short]]], [$payment->status, OnlinePayments::awaitsSupport($payment), $payment->invoice['heard']]);
        self::assertFalse($logs->hasErrorThatContains('was not kept'));
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), 'held, told once');
    }

    /**
     * A deposit sent again to a paid payment's address: being confirmed, it is said in the log alone; once it came to
     * something (finished, here), the report group is told — once for that notice.
     */
    public function testADepositSentAgainAfterAPaymentWasPaidIsToldOnceItCameToSomething(): void
    {
        $logs = $this->logs();
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->now->pick((string) $payment->reference);
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);

        $again = $this->now->repeat($paid, 0.505);
        foreach (['confirming', 'confirmed', 'sending'] as $step) {
            $this->now->{$step}($again);
            self::assertSame(200, $this->webhook($this->now->ipn($again))->getStatusCode(), $step);
        }
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
        self::assertTrue($logs->hasWarningThatContains("its gateway has money in on \"{$again}\" as well"));

        $this->now->finish($again);
        self::assertSame(200, $this->webhook($this->now->ipn($again))->getStatusCode());
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(1, $reports);
        self::assertStringContainsString("payment {$again} of invoice {$payment->invoice['invoice_id']} is a deposit sent again, or in another coin (of payment {$paid}), &quot;finished&quot;", $reports[0]);
        self::assertSame([PaymentStatus::Paid, '50000.00', false], [$payment->refresh()->status, $this->customer->balance(), OnlinePayments::isHeld($payment)]);
    }

    /**
     * Each payment heard is asked about by itself: one NOWPayments no longer answers about keeps none of the others from
     * counting — one paid pays it —; alone, it waits to be asked again, never closed, and is held for support once the
     * shop gives up on it. Every one over is closed then all the same.
     */
    public function testOnePaymentNowPaymentsCannotAnswerAboutBlocksNoneOfTheOthers(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->now->pick((string) $payment->reference);
        $gone = $this->now->pick((string) $payment->reference, 'btc');
        self::assertSame(200, $this->webhook($this->now->ipn($gone))->getStatusCode());
        unset($this->now->payments[$gone]);
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());
        self::assertSame([PaymentStatus::Paid, (string) $paid, '50000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);

        // Alone, beside one over: asked again — never closed while its page is past —, and held once the shop gives up.
        $alone = $this->topUp('40000', $this->nowPaymentsMethod('NOWPayments 2'))->payment()->refresh();
        $lost = $this->now->pick((string) $alone->reference);
        $over = $this->now->pick((string) $alone->reference, 'btc');
        self::assertSame(200, $this->webhook($this->now->ipn($lost))->getStatusCode());
        $this->now->expire($over);
        self::assertSame(200, $this->webhook($this->now->ipn($over))->getStatusCode());
        unset($this->now->payments[$lost]);
        $quiet = $this->topUp('30000', $this->nowPaymentsMethod('NOWPayments 3'))->payment()->refresh();
        $expired = $this->now->pick((string) $quiet->reference);
        $this->now->expire($expired);
        self::assertSame(200, $this->webhook($this->now->ipn($expired))->getStatusCode());

        Carbon::setTestNow(now()->addMinutes(61));
        try {
            $this->service(OnlinePayments::class)->check($alone->refresh());
            self::fail('one not answered about is asked about again');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            self::assertStringContainsString("NOWPayments did not say what came of payment {$lost} (HTTP 404, NOT_FOUND)", $e->detail);
        }
        self::assertSame(PaymentStatus::Pending, $alone->refresh()->status);

        Carbon::setTestNow(now()->addDays(10));
        $this->service(OnlinePaymentsTask::class)->run();
        $alone->refresh();
        self::assertSame([PaymentStatus::Pending, true], [$alone->status, OnlinePayments::awaitsSupport($alone)]);
        self::assertStringContainsString("the gateway could not say what came of what its signed webhooks named on payment #{$alone->id} by the time the shop gives up on it: NOWPayments did not say what came of payment {$lost}", (string) $alone->invoice['held']);
        self::assertSame(PaymentService::NOTE_UNFOLLOWED, $alone->note);
        self::assertSame([PaymentStatus::Failed, false], [$quiet->refresh()->status, OnlinePayments::isHeld($quiet)], 'every one over: closed');
    }

    /**
     * Other calls keeping their words on the payment each time this one tried (the turn not had): its notice is answered
     * 503, said in the log, for NOWPayments to send it again — and kept when it does.
     */
    public function testANoticeNotKeptAfterEveryTryIsAnswered503AndKeptWhenSentAgain(): void
    {
        $logs = $this->logs();
        $payment = $this->topUp('50000')->payment()->refresh();
        $mine = $this->now->pick((string) $payment->reference);
        $written = 0;
        // Each time the payment is read whole, another call keeps a word of its own after (its own read is of the invoice alone).
        $others = function (QueryExecuted $query) use (&$written, $payment): void {
            if ($written >= 8 || !str_starts_with(strtolower($query->sql), 'select *') || !str_contains($query->sql, 'payments')) {
                return;
            }
            $written++;
            $stored = json_decode((string) Payment::query()->whereKey($payment->id)->toBase()->value('invoice'), true);
            $stored['heard'] = [...($stored['heard'] ?? []), ['payment_id' => (string) (1_000_000_000 + $written)]];
            Payment::query()->whereKey($payment->id)->toBase()->update(['invoice' => json_encode($stored, JSON_THROW_ON_ERROR)]);
        };

        $answer = $this->whileListening(QueryExecuted::class, $others, fn() => $this->webhook($this->now->ipn($mine)));
        self::assertSame(503, $answer->getStatusCode());
        self::assertSame(GatewayWebhookController::BUSY, $this->decode($answer)['message']);
        self::assertTrue($logs->hasErrorThatContains("Online payment {$payment->id}'s signed webhook was not kept"));
        self::assertNotContains(['payment_id' => (string) $mine], $payment->refresh()->invoice['heard']);

        self::assertSame(200, $this->webhook($this->now->ipn($mine))->getStatusCode());
        self::assertContains(['payment_id' => (string) $mine], $payment->refresh()->invoice['heard']);
    }

    /**
     * A mark the shop writes — money in, a hold — after reading the payment never writes over a payment another call heard
     * meanwhile (the turn not had): written again over the payment as it is then.
     */
    public function testAMarkNeverWritesOverAPaymentHeardMeanwhile(): void
    {
        $this->reportGroup();
        $cases = ['money in' => fn(int $id) => $this->now->confirming($id), 'held' => fn(int $id) => $this->now->payShort($id, 0.2)];
        $n = 0;
        foreach ($cases as $case => $move) {
            $payment = $this->topUp((string) (50_000 + 1_000 * ++$n), $this->nowPaymentsMethod('NOWPayments ' . $n))->payment()->refresh();
            $first = $this->now->pick((string) $payment->reference);
            self::assertSame(200, $this->webhook($this->now->ipn($first))->getStatusCode(), $case);
            $move($first);
            $second = (string) $this->now->pick((string) $payment->reference, 'btc');
            $armed = true;
            // Once NOWPayments was asked, the other call keeps its word.
            $other = function (QueryExecuted $query) use (&$armed, $payment, $second): void {
                if (!$armed || !str_starts_with(strtolower($query->sql), 'update') || !str_contains($query->sql, 'checked_at')) {
                    return;
                }
                $armed = false;
                $stored = json_decode((string) Payment::query()->whereKey($payment->id)->toBase()->value('invoice'), true);
                $stored['heard'][] = ['payment_id' => $second];
                Payment::query()->whereKey($payment->id)->toBase()->update(['invoice' => json_encode($stored, JSON_THROW_ON_ERROR)]);
            };
            try {
                $this->whileListening(QueryExecuted::class, $other, fn() => $this->service(OnlinePayments::class)->check($payment->refresh()));
            } catch (GatewayUnavailableException $e) {
                self::assertTrue($e->held, $case);
            }

            $payment->refresh();
            self::assertFalse($armed, $case);
            self::assertSame([['payment_id' => (string) $first], ['payment_id' => $second]], $payment->invoice['heard'], $case);
            self::assertSame($case === 'money in' ? [true, false] : [false, true], [OnlinePayments::hasMoneyIn($payment), OnlinePayments::isHeld($payment)], $case);
        }
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count(), 'the hold told once');
    }

    /**
     * Money NOWPayments has on a payment besides what paid it — another payment of its invoice with money in when it was
     * settled, or one paid or held after (its notice finds the payment by the invoice's id) — is told to the report group's
     * «خطاها» and the log, never settled nor held, the customer told nothing. The paid one heard again, one waiting, or
     * money in yet: nothing told; one NOWPayments cannot be asked about now: a 503, sent again.
     */
    public function testMoneyBesidesWhatPaidAPaymentIsToldToTheReportGroup(): void
    {
        $logs = $this->logs();
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->now->pick((string) $payment->reference);
        $confirming = $this->now->pick((string) $payment->reference, 'btc');
        self::assertSame(200, $this->webhook($this->now->ipn($confirming))->getStatusCode());
        $this->now->confirming($confirming);
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());
        self::assertSame([PaymentStatus::Paid, (string) $paid, '50000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->balance()]);
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(1, $reports);
        self::assertStringContainsString(sprintf("پول دیگری روی پرداخت آنلاین تسویه‌شده</b> · پرداخت \u{200E}#%d", $payment->id), $reports[0]);
        self::assertStringContainsString("NOWPayments has more on invoice {$payment->invoice['invoice_id']} than payment {$paid}, which paid payment #{$payment->id}: payment {$confirming} has money in, being confirmed", $reports[0]);
        self::assertTrue($logs->hasErrorThatContains("Online payment {$payment->id} was paid, and its gateway has more money on it"));

        // After: the paid one's notice again, one waiting, one with money in yet — nothing told.
        $sent = count($this->telegram()->sentTo((int) $this->customer->telegram_id));
        $invoice = (string) $payment->invoice['invoice_id'];
        $waiting = $this->now->pick($invoice);
        $coming = $this->now->pick($invoice, 'trx');
        $this->now->sending($coming);
        foreach ([$paid, $waiting, $coming] as $id) {
            self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        }
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
        self::assertTrue($logs->hasWarningThatContains("its gateway has money in on \"{$coming}\" as well"));

        // One paid in full after, found by its invoice's id: told, never settled again.
        $this->now->finish($coming);
        self::assertSame(200, $this->webhook($this->now->ipn($coming))->getStatusCode());
        $reports = ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        self::assertCount(2, $reports);
        self::assertStringContainsString("the gateway says {$coming}, which its signed webhook named after payment #{$payment->id} was paid by {$paid}, was paid in full too", $reports[1]);

        // One held after: told. One NOWPayments cannot be asked about now: a 503, told once it can.
        $short = $this->now->pick($invoice, 'ltc');
        $this->now->payShort($short, 0.1);
        self::assertSame(200, $this->webhook($this->now->ipn($short))->getStatusCode());
        self::assertStringContainsString("payment {$short} was paid short (0.1 of 0.505 ltc)", (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text'));
        $late = $this->now->pick($invoice, 'doge');
        $this->now->finish($late);
        $this->now->down();
        self::assertSame(503, $this->webhook($this->now->ipn($late))->getStatusCode());
        self::assertTrue($logs->hasWarningThatContains("Online payment {$payment->id} was paid; what its signed webhook named after could not be asked about"));
        $this->now->up();
        self::assertSame(200, $this->webhook($this->now->ipn($late))->getStatusCode());
        self::assertSame(4, ReportMessage::query()->where('topic', Topic::Errors->value)->count());

        $payment->refresh();
        self::assertSame([PaymentStatus::Paid, (string) $paid, '50000.00', false], [$payment->status, $payment->reference, $this->customer->balance(), OnlinePayments::isHeld($payment)]);
        self::assertSame($sent, count($this->telegram()->sentTo((int) $this->customer->telegram_id)), 'the customer told nothing');
    }

    /** Found paid by the shop's last ask before giving up on it (the task's own ask lost a moment earlier): the customer is told. */
    public function testAPaymentFoundPaidWhenTheShopGivesUpOnItTellsTheCustomer(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        Carbon::setTestNow(now()->addDays(2));
        $this->now->finish($id);
        $sent = count($this->telegram()->sentTo((int) $this->customer->telegram_id));

        self::assertFalse($this->service(OnlinePayments::class)->close($payment->refresh(), ScheduleSettings::REVIEW_HOURS));

        self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $this->customer->balance()]);
        self::assertGreaterThan($sent, count($this->telegram()->sentTo((int) $this->customer->telegram_id)), 'told, as check() tells');
    }

    /**
     * NOWPayments out of reach the moment the shop gives up on a payment it named things on (a coin picked, nothing sent):
     * no hold — asked again at the next late check, and closed once it says.
     */
    public function testAMomentsOutageWhenTheShopGivesUpOnAPaymentIsNoHold(): void
    {
        $payment = $this->topUp('50000')->payment()->refresh();
        $id = $this->now->pick((string) $payment->reference);
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        $this->now->expire($id);
        $closed = $payment->link_expires_at->copy();

        Carbon::setTestNow($closed->copy()->addHours(ScheduleSettings::LATE_HOURS + 1));
        $this->now->down();
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);

        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES + 1));
        $this->now->up();
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Failed, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);
    }

    /** A payment of the invoice NOWPayments does not answer about beside the one that paid is no money known: not reported. */
    public function testAnUnansweredPaymentBesideTheOneThatPaidIsNotReportedAsMoreMoney(): void
    {
        $logs = $this->logs();
        $this->reportGroup();
        $payment = $this->topUp('50000')->payment()->refresh();
        $paid = $this->now->pick((string) $payment->reference);
        $gone = $this->now->pick((string) $payment->reference, 'btc');
        self::assertSame(200, $this->webhook($this->now->ipn($gone))->getStatusCode());
        unset($this->now->payments[$gone]);
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertFalse($logs->hasErrorThatContains('more money'));
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
    }

    private function topUp(string $amount, ?PaymentMethod $method = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method ?? $this->method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    /** The customer's browser back at the payment's callback address. */
    private function browse(Payment $payment): ResponseInterface
    {
        return $this->send('GET', (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH), null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);
    }

    /**
     * NOWPayments' notice as it posts it, its raw body as signed, to the shop's address for its driver.
     *
     * @param array{body: string, headers: array<string, string>} $notice
     */
    private function webhook(array $notice): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . str_replace('{driver:[a-z0-9]+}', 'nowpayments', Urls::PAYMENT_WEBHOOK))
            ->withBody((new StreamFactory())->createStream($notice['body']));
        foreach ($notice['headers'] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->http()->handle($request);
    }
}
