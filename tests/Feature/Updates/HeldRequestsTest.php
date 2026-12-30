<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Core\Http\Urls;
use App\Core\Installation;
use App\Core\Scheduling\Scheduler;
use App\Core\Support\Files;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Contracts\NamingWebhook;
use App\Modules\Payments\Contracts\SignedWebhook;
use App\Modules\Payments\Deposits\Sources\ForApp;
use App\Modules\Payments\Deposits\Sources\Rikhtam;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Updates\HeldRequests;
use App\Modules\Updates\Http\UpdatingPage;
use App\Modules\Updates\Tasks\HearHeldRequestsTask;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\FakeBitPayIr;
use Tests\Support\FakeVariza;
use Tests\Support\FakeZarinpal;

/**
 * Payments made while an update holds the shop: what a gateway says, or a customer's browser brings back, meanwhile is kept
 * as it came and heard once the shop is open, by the controller that answers it any other day — once, in order, a forged one
 * refused there —; and the time the shop was held is no part of the hours a payment is asked about.
 */
final class HeldRequestsTest extends UpdateTestCase
{
    private const BROWSER = ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'];

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->customer = $this->customer();
    }

    /** Variza's one word on a payment, sent while the shop is held: taken, so it is not sent again, and heard after. */
    public function testASignedWebhookSentToAHeldShopSettlesItsPaymentOnceItIsOpen(): void
    {
        $variza = $this->outgoingFake(FakeVariza::class);
        $payment = $this->topUp($this->varizaMethod());
        $webhook = $variza->webhook($variza->onlyLink());

        $this->hold();
        foreach (range(1, 3) as $sent) {
            $answer = $this->webhook('variza', $webhook['body'], $webhook['headers']);
            self::assertSame([200, ['received' => true]], [$answer->getStatusCode(), $this->decode($answer)]);
        }
        self::assertCount(1, $this->requests()->kept(), 'sent again, it is the one kept');
        self::assertStringNotContainsString($variza->onlyLink(), (string) file_get_contents($this->requests()->kept()[0]), 'encrypted');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'nothing done on the database under repair');

        // Hours later: its page and its late hours over.
        Carbon::setTestNow(now()->addHours(9));
        $this->open();
        $this->service(Scheduler::class)->run();

        self::assertSame([PaymentStatus::Paid, '50000.00', []], [$payment->refresh()->status, $this->customer->balance(), $this->requests()->kept()]);
        $this->service(Scheduler::class)->run(force: true);
        self::assertSame('50000.00', $this->customer->balance(), 'once');
    }

    /** BitPay.ir's transaction id is in the customer's return alone: kept, should the customer close the page before the shop opens. */
    public function testAReturnToAHeldShopSettlesItsPaymentThoughTheCustomerLeft(): void
    {
        $bitpay = $this->outgoingFake(FakeBitPayIr::class);
        $payment = $this->topUp($this->bitPayIrMethod());
        $id = (string) $payment->reference;
        $query = '?trans_id=' . $bitpay->pay($id) . "&id_get={$id}";

        $this->hold();
        foreach (range(1, 3) as $asked) {
            $page = $this->browse($payment, $query);
            self::assertSame([503, UpdatingPage::html(UpdatingPage::PAYMENT)], [$page->getStatusCode(), (string) $page->getBody()], 'a page, asking again by itself');
        }
        self::assertCount(1, $this->requests()->kept());

        Carbon::setTestNow(now()->addHours(9));
        $this->open();
        $this->service(Scheduler::class)->run();

        self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $this->customer->balance()]);
    }

    /** The page still open as the shop opens: the address it asks again is the return itself; the kept copy then does nothing more. */
    public function testAReturnAskedAgainOnceTheShopIsOpenSettlesItAtOnce(): void
    {
        $bitpay = $this->outgoingFake(FakeBitPayIr::class);
        $payment = $this->topUp($this->bitPayIrMethod());
        $id = (string) $payment->reference;
        $query = '?trans_id=' . $bitpay->pay($id) . "&id_get={$id}";
        $this->hold();
        $this->browse($payment, $query);
        $this->open();

        self::assertSame(200, $this->browse($payment, $query)->getStatusCode());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);

        $this->service(HearHeldRequestsTask::class)->run();
        self::assertSame(['50000.00', []], [$this->customer->balance(), $this->requests()->kept()]);
    }

    /** Nobody reads the answer to a return heard after the update: what it holds for support is told to its customer, as any hold they were not there for. */
    public function testAPaymentHeldAsItsReturnIsHeardIsToldToItsCustomer(): void
    {
        $zarinpal = $this->outgoingFake(FakeZarinpal::class);
        $payment = $this->topUp($this->zarinpalMethod());
        $authority = (string) $payment->reference;
        $zarinpal->pay($authority);
        $zarinpal->payments[$authority]['amount'] = 200000;

        $this->hold();
        $this->browse($payment, "?Authority={$authority}&Status=OK");
        $this->open();
        $this->telegram()->reset();
        $this->service(HearHeldRequestsTask::class)->run();

        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));
        self::assertSame([self::text(BotText::PaymentHeld, ['order' => $payment->order_id])], $this->telegram()->sentTo((int) $this->customer->telegram_id));
    }

    public function testAForgedWebhookIsKeptAndRefusedAsItIsHeard(): void
    {
        $variza = $this->outgoingFake(FakeVariza::class);
        $payment = $this->topUp($this->varizaMethod());
        $forged = $variza->webhook($variza->onlyLink(), secret: 'whsec_a_stranger');

        $this->hold();
        self::assertSame(200, $this->webhook('variza', $forged['body'], $forged['headers'])->getStatusCode());
        $this->open();
        $logs = $this->logs();
        $this->service(HearHeldRequestsTask::class)->run();

        self::assertSame([PaymentStatus::Pending, []], [$payment->refresh()->status, $this->requests()->kept()], 'refused, and over');
        self::assertTrue($logs->hasInfoThatContains('was heard'));
        foreach ($logs->getRecords() as $record) {
            self::assertStringNotContainsString($variza->onlyLink(), json_encode($record->toArray(), JSON_THROW_ON_ERROR), 'nothing of it is logged');
        }
    }

    /** What is no gateway's word is refused as any request of a held shop, and kept nowhere. */
    public function testOnlyTheGatewaysAddressesAreKept(): void
    {
        $this->outgoingFake(FakeZarinpal::class);
        $payment = $this->topUp($this->zarinpalMethod());
        $callback = $this->returnAddress($payment);
        $this->hold();

        self::assertSame(503, $this->send('GET', substr($callback, 0, -1) . (str_ends_with($callback, '0') ? '1' : '0'))->getStatusCode(), 'another secret');
        self::assertSame(503, $this->send('GET', $callback . '?go=1')->getStatusCode(), 'the link that leads on to pay');
        self::assertSame(503, $this->webhook('nogateway', '{}')->getStatusCode());
        self::assertSame(503, $this->webhook('variza', str_repeat('x', HeldRequests::BYTES + 1))->getStatusCode(), 'larger than any webhook');
        self::assertSame([], $this->requests()->kept());

        $answer = $this->send('POST', $callback);
        self::assertSame([200, ['paid' => false]], [$answer->getStatusCode(), $this->decode($answer)]);
        self::assertCount(1, $this->requests()->kept());
    }

    public function testTheKeptAreBoundedAndTheOwnerIsToldOfTheRest(): void
    {
        $this->reportGroup();
        $this->hold();
        $folder = (string) $this->app()->container()->get('held.requests');
        self::assertSame(200, $this->webhook('variza', '{"n":0}')->getStatusCode());
        $sample = $this->requests()->kept()[0];
        for ($i = 1; $i < HeldRequests::MOST; $i++) {
            copy($sample, sprintf('%s/webhook-variza/%016d-%032x.0', $folder, $i, $i));
        }

        self::assertSame(503, $this->webhook('variza', '{"n":1}')->getStatusCode(), 'no room: the gateway sends it again');
        self::assertSame(200, $this->webhook('nowpayments', '{"n":1}')->getStatusCode(), 'another gateway\'s have their own');
        self::assertCount(HeldRequests::MOST + 1, $this->requests()->kept());

        foreach (Files::in($folder . '/webhook-variza') as $file) {
            unlink($file);
        }
        $this->open();
        $this->service(HearHeldRequestsTask::class)->run();
        self::assertSame([HearHeldRequestsTask::NO_ROOM], $this->errors());
    }

    /** One the shop fails at is heard again by the next runs, never without end, and then said to the owner. */
    public function testOneThatFailsIsTriedAgainThenSaid(): void
    {
        $variza = $this->outgoingFake(FakeVariza::class);
        $payment = $this->topUp($this->varizaMethod());
        $webhook = $variza->webhook($variza->onlyLink());
        $this->reportGroup();
        $this->hold();
        $this->webhook('variza', $webhook['body'], $webhook['headers']);
        $this->open();
        $this->db()->getSchemaBuilder()->rename('payment_methods', 'payment_methods_away');

        for ($run = 1; $run < HearHeldRequestsTask::TRIES; $run++) {
            $this->service(HearHeldRequestsTask::class)->run();
            self::assertCount(1, $this->requests()->kept(), "still there after run {$run}");
        }
        self::assertSame([], $this->errors());
        $this->service(HearHeldRequestsTask::class)->run();
        $this->db()->getSchemaBuilder()->rename('payment_methods_away', 'payment_methods');

        self::assertSame([[], [sprintf(HearHeldRequestsTask::GIVEN_UP, 'webhook-variza', '۱۰')]], [$this->requests()->kept(), $this->errors()]);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    /** Half a file, or one kept under another APP_KEY: nothing was tried, and the owner is told what is true. */
    public function testOneWhoseFileCannotBeReadIsSaidToBeSo(): void
    {
        $variza = $this->outgoingFake(FakeVariza::class);
        $this->topUp($this->varizaMethod());
        $webhook = $variza->webhook($variza->onlyLink());
        $this->reportGroup();
        $this->hold();
        $this->webhook('variza', $webhook['body'], $webhook['headers']);
        $this->open();
        file_put_contents($this->requests()->kept()[0], 'half a file');

        $this->service(HearHeldRequestsTask::class)->run();

        self::assertSame([[], [sprintf(HearHeldRequestsTask::UNREADABLE, 'webhook-variza')]], [$this->requests()->kept(), $this->errors()]);
    }

    /**
     * A gateway that can be asked, its payment's page and late hours over long before the owner finished the update — and
     * out of reach as the shop opens: neither the payment nor its order is given up on, and it is asked again.
     */
    public function testNoPaymentIsTooOldToAskAboutForAnUpdate(): void
    {
        $zarinpal = $this->outgoingFake(FakeZarinpal::class);
        $payment = $this->topUp($this->zarinpalMethod());
        $zarinpal->pay((string) $payment->reference);
        $late = $this->service(ScheduleSettings::class)->lateHours();

        $this->hold();
        self::assertSame([], $this->service(Scheduler::class)->run());
        Carbon::setTestNow(now()->addHours(60));
        $this->open();
        $this->answerLost('/inquiry.json');
        $this->service(Scheduler::class)->run();
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'unanswered once is no verdict');

        Carbon::setTestNow(now()->addMinutes(30));
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame([PaymentStatus::Paid, '50000.00'], [$payment->refresh()->status, $this->customer->balance()]);

        Carbon::setTestNow(now()->addHours($late + 1));
        self::assertSame($late, $this->service(ScheduleSettings::class)->lateHours(), 'the owner\'s hours again once theirs have passed since');
    }

    /** The addresses kept are every driver's that takes a webhook, and every app's that forwards a deposit (Rikhtam's has its own). */
    public function testEveryGatewayWithAWebhookIsKeptFor(): void
    {
        $webhooks = [];
        foreach ($this->app()->container()->get('payment.drivers')->all() as $driver) {
            $folder = dirname((string) (new \ReflectionClass($driver))->getFileName());
            foreach (Files::in($folder, 'Gateway.php') as $file) {
                $gateway = substr($driver::class, 0, (int) strrpos($driver::class, '\\')) . '\\' . basename($file, '.php');
                if (is_subclass_of($gateway, SignedWebhook::class) || is_subclass_of($gateway, NamingWebhook::class)) {
                    $webhooks[] = $driver->key();
                }
            }
        }
        sort($webhooks);
        self::assertSame($webhooks, HeldRequests::WEBHOOKS);
        self::assertNotNull($this->service(GatewayRegistry::class)->find($webhooks[0]));

        $sources = [];
        foreach (Files::in($this->app()->basePath('app/Modules/Payments/Deposits/Sources'), '.php') as $file) {
            $sources[] = 'App\Modules\Payments\Deposits\Sources\\' . basename($file, '.php');
        }
        self::assertEqualsCanonicalizing([ForApp::class, Rikhtam::class], $sources);
        self::assertSame([ForApp::KEY], HeldRequests::DEPOSITS);
    }

    private function hold(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
    }

    private function open(): void
    {
        $this->service(Installation::class)->moveTo(self::CURRENT);
    }

    private function requests(): HeldRequests
    {
        return $this->service(HeldRequests::class);
    }

    /** @return list<string> The main shop's reports in «خطاها» */
    private function errors(): array
    {
        return array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->orderBy('id')->pluck('text')->all());
    }

    private function topUp(PaymentMethod $method): Payment
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, 50000, $key))->payment()->refresh();
    }

    private function returnAddress(Payment $payment): string
    {
        return (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);
    }

    private function browse(Payment $payment, string $query): ResponseInterface
    {
        return $this->send('GET', $this->returnAddress($payment) . $query, null, self::BROWSER);
    }

    /** @param array<string, string> $headers */
    private function webhook(string $driver, string $body, array $headers = []): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . str_replace('{driver:[a-z0-9]+}', $driver, Urls::PAYMENT_WEBHOOK))
            ->withBody((new StreamFactory())->createStream($body));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->http()->handle($request);
    }
}
