<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Drivers\AtlasPay\AtlasPayGateway;
use App\Modules\Payments\Drivers\CubePay\CubePayGateway;
use App\Modules\Payments\Drivers\Zarinpal\ZarinpalGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\PaymentInitiation;
use App\Modules\Payments\DTO\PaymentResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentDirectory;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Store\Services\CustomerOnlinePayments;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;

/**
 * The online payments' engine through the gateways OnlinePaymentsTest's CubePay does not show it on: one page per
 * payment — Zarinpal makes a new authority for every request, so two openings of one payment at once both show the one
 * the shop kept —, a page's end past what the shop keeps held to its last moment, and money a gateway holds on a payment
 * still under way (AtlasPay's review, Aban's part paid) marked on it once, its payment never given up on while the
 * gateway may still settle it — and a payment of an agent's shop settled in that shop alone.
 */
final class OnlineGatewaysEngineTest extends HttpTestCase
{
    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example']);
        $this->telegram();
        $this->customer = $this->customer(['username' => 'ali_1']);
    }

    public function testTwoOpeningsOfOnePaymentAtOnceShowTheOnePageTheShopKeeps(): void
    {
        $logs = $this->logs();
        $zarinpal = $this->zarinpal();
        $method = $this->zarinpalMethod();
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 50000);
        $payment = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $method->id, 'status' => PaymentStatus::Pending, 'amount' => $order->amount]);
        $gateway = $this->service(GatewayRegistry::class)->forMethod($method);
        self::assertInstanceOf(OnlineGateway::class, $gateway);

        // Both read the payment before either kept a page; the one whose answer came first is kept.
        $slow = Payment::query()->with('order.user', 'method')->findOrFail($payment->id);
        $fast = Payment::query()->with('order.user', 'method')->findOrFail($payment->id);
        $invoices = $this->service(OnlineInvoices::class);
        $invoices->open($fast, $gateway);
        $invoices->open($slow, $gateway);

        self::assertCount(2, $zarinpal->payments, 'Zarinpal made an authority for each');
        $kept = $payment->refresh();
        self::assertSame([$kept->link, $kept->reference], [$fast->link, $fast->reference]);
        self::assertSame([$kept->link, $kept->reference], [$slow->link, $slow->reference], 'the slow one answers with the page kept');
        self::assertSame($kept->link, $gateway->initiate($slow)->link?->url);
        self::assertTrue($logs->hasInfoThatContains('was opened on zarinpal twice at once'));

        // The customer pays the page they were shown: the shop's.
        $zarinpal->pay((string) $kept->reference);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($kept->load('method')));
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAPageTheGatewaySaysLastsPastWhatTheShopKeepsIsKeptToItsLastMoment(): void
    {
        $this->zarinpal();
        $method = $this->zarinpalMethod();
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 50000);
        $payment = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $method->id, 'status' => PaymentStatus::Pending, 'amount' => $order->amount]);
        $zarinpal = $this->service(GatewayRegistry::class)->forMethod($method);
        self::assertInstanceOf(OnlineGateway::class, $zarinpal);
        // A gateway answering a page open until 2100: past MySQL's TIMESTAMP, it would be refused on saving.
        $gateway = new class ($zarinpal) implements OnlineGateway {
            public function __construct(private readonly OnlineGateway $inner) {}

            public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
            {
                $invoice = $this->inner->open($payment, $request);

                return new OnlineInvoice($invoice->url, new \DateTimeImmutable('2100-01-01T00:00:00Z'), $invoice->reference, $invoice->details);
            }

            public function check(Payment $payment): OnlineVerdict
            {
                return $this->inner->check($payment);
            }

            public function initiate(Payment $payment): PaymentInitiation
            {
                return $this->inner->initiate($payment);
            }

            public function settle(Payment $payment): PaymentResult
            {
                return $this->inner->settle($payment);
            }
        };

        $this->service(OnlineInvoices::class)->open(Payment::query()->with('order.user', 'method')->findOrFail($payment->id), $gateway);

        $kept = $payment->refresh();
        self::assertNotNull($kept->link);
        self::assertSame(LocalTime::last()->getTimestamp(), $kept->link_expires_at?->getTimestamp());
    }

    public function testARequestMadeAgainWhileTheFirstWaitsOnTheGatewayAnswersTheSamePage(): void
    {
        $zarinpal = $this->zarinpal();
        $method = $this->zarinpalMethod();
        $again = null;
        // The website's request made again with its key reaches the shop while Zarinpal has yet to answer the first.
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(function (RequestInterface $request, array $options) use ($zarinpal, $method, &$again): PromiseInterface {
            $answer = $zarinpal($request, $options);
            if ($again === null && str_ends_with((string) $request->getUri(), ZarinpalGateway::REQUEST)) {
                $again = false;
                $again = $this->topUp($method, 'same-key');
            }

            return $answer;
        });

        $first = $this->topUp($method, 'same-key');

        self::assertInstanceOf(CheckoutResult::class, $again);
        self::assertSame(1, Payment::query()->count());
        self::assertCount(2, $zarinpal->payments);
        $kept = Payment::query()->sole();
        self::assertSame($kept->link, $first->payLink()->url);
        self::assertSame($kept->link, $again->payLink()->url, 'both answers are the page the shop asks about');
    }

    public function testMoneyInReviewAtTheGatewayIsMarkedOnceAndNeverGivenUpOn(): void
    {
        $logs = $this->logs();
        // An http shop: AtlasPay is given no address to call, the task is all that asks.
        $this->config(['app.url' => 'http://shop.example']);
        $atlas = $this->atlasPay();
        $payment = $this->topUp($this->atlasPayMethod())->payment();
        $atlas->review($atlas->onlyOrder());
        $online = $this->service(OnlinePayments::class);

        self::assertSame(OnlineState::Waiting, $online->check($payment->refresh()));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
        self::assertSame(OnlineState::Waiting, $online->check($payment));
        self::assertCount(1, array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'has money in at its gateway')), 'marked once');

        // Hours after its page closed, still AtlasPay's to decide: asked, never closed.
        $task = $this->service(OnlinePaymentsTask::class);
        foreach (range(1, 20) as $step) {
            Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES));
            $task->run();
        }
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        // AtlasPay confirms it: the task finds it.
        $atlas->pay($atlas->onlyOrder());
        Carbon::setTestNow(now()->addMinutes(ScheduleSettings::LATE_CHECK_MINUTES));
        $task->run();
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('50000.00', $this->customer->balance());
    }

    public function testAnInvoicePaidInPartIsMarkedAsMoneyIn(): void
    {
        $aban = $this->aban();
        $payment = $this->topUp($this->abanMethod())->payment();
        $aban->payPart($aban->onlyInvoice());

        self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment->refresh()));
        self::assertTrue(OnlinePayments::hasMoneyIn($payment->refresh()));
        self::assertSame(PaymentStatus::Pending, $payment->status);
    }

    /** A sum paid in part is finished on the same page alone: the shop's page and the website's check say so while it is open. */
    public function testOneWhoPaidAPartIsToldToPayTheRestOnTheSamePage(): void
    {
        $aban = $this->aban();
        $payment = $this->topUp($this->abanMethod())->payment();
        $aban->payPart($aban->onlyInvoice());
        $rest = 'اگر فقط بخشی از مبلغ را پرداخت کرده‌اید، بقیه آن را در همان صفحه درگاه پرداخت کنید.';
        $page = fn(): string => (string) $this->send('GET', $this->callbackPath($payment), null, ['Accept' => 'text/html'])->getBody();
        $refused = function () use ($payment): string {
            try {
                $this->service(CustomerOnlinePayments::class)->check($this->customer, $payment->id);
            } catch (CheckoutRefusedException $e) {
                return $e->getMessage();
            }
            self::fail('answered');
        };

        self::assertStringContainsString($rest, $page());
        self::assertNotNull($this->service(OrderPresenter::class)->payment($payment->refresh())['link'], 'the page stays');
        $aban->down();
        self::assertStringContainsString($rest, $page());
        self::assertSame(CheckoutRefusedException::MONEY_IN_UNREACHABLE . ' ' . $rest, $refused());

        // Its page over, nothing more is paid there.
        Payment::query()->whereKey($payment->id)->update(['link_expires_at' => now()->subMinute()]);
        self::assertStringContainsString('دوباره پرداخت نکنید', $page());
        self::assertStringNotContainsString($rest, $page());
        self::assertSame(CheckoutRefusedException::MONEY_IN_UNREACHABLE, $refused());
    }

    /**
     * With money in and its page open, only a gateway that takes a sum in parts is one to go back to: every other one's
     * page is given to nobody again, and nothing is said of a rest.
     */
    #[TestWith(['abanMethod', true])]
    #[TestWith(['atlasPayMethod', true])]
    #[TestWith(['coinPaymentsMethod', true])]
    #[TestWith(['nowPaymentsMethod', false])]
    #[TestWith(['oxaPayMethod', false])]
    #[TestWith(['payPingMethod', false])]
    #[TestWith(['payStarMethod', false])]
    #[TestWith(['vandarMethod', false])]
    #[TestWith(['starsMethod', false])]
    #[TestWith(['cryptoPayMethod', false])]
    public function testTheRestIsPaidOnlyWhereAPageTakesASumInParts(string $method, bool $takes): void
    {
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 50000);
        $payment = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $this->{$method}()->id, 'status' => PaymentStatus::Pending, 'amount' => $order->amount]);
        $payment->forceFill(['link' => 'https://pay.example/1', 'link_expires_at' => now()->addHour(), 'invoice' => []])->save();
        self::assertNotNull($this->service(OrderPresenter::class)->payment($payment)['link'], 'open, nothing paid yet');

        $payment->forceFill(['invoice' => ['money_in' => true]])->save();

        self::assertSame($takes, $this->service(OnlinePayments::class)->takesRest($payment));
        self::assertSame($takes, $this->service(OrderPresenter::class)->payment($payment)['link'] !== null);
    }

    /**
     * What a return, its payer or support named on a payment is support's to look up; what a signed webhook said is the
     * gateway's own.
     *
     * @param array<array-key, mixed> $heard
     * @param list<string> $named
     */
    #[TestWith(['bitPayIrMethod', [['trans_id' => '25000'], ['trans_id' => '25001']], ['25000', '25001']])]
    #[TestWith(['payPingMethod', [['paymentRefId' => '7001']], ['7001']])]
    #[TestWith(['payStarMethod', [['tracking_code' => 'TR-1', 'card_number' => '6037'], ['tracking_code' => 'TR-1', 'card_number' => '5022']], ['TR-1']])]
    #[TestWith(['cryptoPayMethod', [['invoice_id' => '12']], []])]
    #[TestWith(['varizaMethod', ['status' => 'paid'], []])]
    public function testThePaymentsRowSaysWhatWasNamedOnIt(string $method, array $heard, array $named): void
    {
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 50000);
        $payment = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $this->{$method}()->id, 'status' => PaymentStatus::Pending, 'amount' => $order->amount]);
        $payment->forceFill(['link' => 'https://pay.example/1', 'link_expires_at' => now()->addHour(), 'invoice' => ['heard' => $heard]])->save();

        $row = $this->service(PaymentDirectory::class)->present($payment);

        self::assertSame([$named, [], false], [$row['named_transactions'], $row['held_transfers'], $row['money_short']]);
    }

    /** Long after its page, its gateway out of reach: nothing will ask of itself, so nothing is promised. */
    public function testAGatewayThatDoesNotAnswerPromisesNoConfirmation(): void
    {
        $atlas = $this->atlasPay();
        $payment = $this->topUp($this->atlasPayMethod())->payment();
        $atlas->down();
        Carbon::setTestNow(now()->addHours(6));

        $html = (string) $this->send('GET', $this->callbackPath($payment), null, ['Accept' => 'text/html'])->getBody();

        self::assertStringNotContainsString('خودکار', $html);
        foreach (['دوباره پرداخت نکنید', 'این صفحه را دوباره باز کنید', 'با شماره سفارش به پشتیبانی پیام بدهید'] as $said) {
            self::assertStringContainsString($said, $html);
        }
    }

    public function testATapTheGatewayRefusedAsAnotherOpenedThePageLeavesThatPageLive(): void
    {
        $atlas = $this->atlasPay();
        $method = $this->atlasPayMethod();
        $second = null;
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        // The second tap arrives while AtlasPay makes the first's order: AtlasPay refuses its repeated reference.
        $transport->setHandler(function (RequestInterface $request, array $options) use ($atlas, $method, &$second): PromiseInterface {
            $answer = $atlas($request, $options);
            if ($second === null && (string) $request->getUri() === AtlasPayGateway::ORDERS) {
                $second = false;
                $second = $this->topUp($method);
            }

            return $answer;
        });

        $first = $this->topUp($method);

        self::assertInstanceOf(CheckoutResult::class, $second);
        self::assertSame([CheckoutOutcome::Link, CheckoutOutcome::Refused], [$first->outcome, $second->outcome]);
        $payment = Payment::query()->sole();
        self::assertSame([PaymentStatus::Pending, null, true], [$payment->status, $payment->note, $payment->hasOpenPage()], 'the page shown is the payment\'s, open');

        $atlas->pay($atlas->onlyOrder());
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($payment));
        self::assertSame('50000.00', $this->customer->balance());
    }

    /**
     * A payment made in an agent's bot, on that shop's own method: its callback comes to the one address every shop has,
     * and settles it in its own shop — its customer's wallet, told by its bot. The secret of another shop's payment opens
     * nothing, and each shop's task asks about its own payments alone.
     */
    public function testAPaymentOfAnAgentsShopIsSettledInThatShopAlone(): void
    {
        $cubePay = $this->cubePay();
        $mine = $this->topUp($this->cubePayMethod())->payment()->refresh();
        $bot = $this->agentBot();
        [$reza, $theirs, $lost] = CurrentBot::run($bot, function (): array {
            $reza = $this->customer(['telegram_id' => 7003]);
            $method = $this->cubePayMethod();

            return [$reza, $this->topUp($method, customer: $reza)->payment()->refresh(), $this->topUp($method, customer: $reza, amount: 70000)->payment()->refresh()];
        });
        self::assertSame([1, $bot->id, $bot->id], [$mine->bot_id, $theirs->bot_id, $lost->bot_id]);
        $asked = fn(): array => array_column(array_column($cubePay->callsTo(CubePayGateway::VERIFY), 'body'), 'authority');

        foreach ([[$mine, $theirs], [$theirs, $mine]] as [$payment, $other]) {
            self::assertSame(404, $this->send('POST', "/payments/callback/{$payment->id}/" . basename($this->callbackPath($other)))->getStatusCode(), 'another payment\'s secret');
        }
        self::assertSame([], $asked());

        // Paid both in the agent's shop; one calls back, the other's callback is lost.
        $cubePay->pay((string) $theirs->reference);
        $cubePay->pay((string) $lost->reference);
        $this->telegram()->reset();
        self::assertSame(['paid' => true], $this->decode($this->send('POST', $this->callbackPath($theirs))));
        self::assertSame([PaymentStatus::Paid, '50000.00', '0.00'], [$theirs->refresh()->status, $reza->balance(), $this->customer->balance()]);
        self::assertSame([FakeTelegram::AGENT_TOKEN, '7003'], [$this->telegram()->tokenOf(0), $this->telegram()->params(0)['chat_id']], 'told by the bot they pay in');
        self::assertCount(1, $this->telegram()->calls());

        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([$theirs->invoice['authority'], $mine->reference], $asked(), 'the main shop\'s run asks about its own');
        self::assertSame([PaymentStatus::Pending, PaymentStatus::Pending], [$mine->refresh()->status, $lost->refresh()->status]);

        CurrentBot::run($bot, fn() => $this->service(OnlinePaymentsTask::class)->run());
        self::assertSame([PaymentStatus::Paid, '120000.00', '0.00', PaymentStatus::Pending], [$lost->refresh()->status, $reza->balance(), $this->customer->balance(), $mine->refresh()->status]);
        self::assertCount(3, $asked());
    }

    private function topUp(PaymentMethod $method, ?string $key = null, ?User $customer = null, int $amount = 50000): CheckoutResult
    {
        $orders = $this->service(OrderService::class);
        $customer ??= $this->customer;

        return $this->service(Checkout::class)->pay($customer, $method, OrderType::WalletTopUp, (string) $amount, static fn(?OrderKey $key): Order => $orders->openTopUp($customer, $amount, $key), $key);
    }

    private function callbackPath(Payment $payment): string
    {
        return (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);
    }
}
