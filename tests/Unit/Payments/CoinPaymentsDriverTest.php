<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Drivers\CoinPayments\CoinPaymentsDriver;
use App\Modules\Payments\Drivers\CoinPayments\CoinPaymentsGateway;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakeCoinPayments;
use Tests\Support\PlainPersian;
use Tests\TestCase;

/**
 * The CoinPayments driver: an online gateway asked in dollars, of an instance, a client id and a client secret; and the
 * gateway it makes, which signs each call as CoinPayments' documentation says, over the bytes it sends, and opens
 * nothing it cannot ask in dollars or be called back about over https.
 */
final class CoinPaymentsDriverTest extends TestCase
{
    use PlainPersian;

    private const CLIENT = '4f8b9d2e-1234-5678-9abc-def012345678';
    private const CALLBACK = 'https://shop.example/payments/callback/17/abc';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app(); // the models' casts
    }

    public function testItIsAnOnlineGatewayAskedInDollarsOfAnInstanceAndTwoCredentials(): void
    {
        $driver = self::driver();
        $described = $driver->describe()->toArray();

        self::assertSame(['coinpayments', 'CoinPayments'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['instance' => 'choice', 'client_id' => 'text', 'client_secret' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertSame(Currency::USD, $driver->currency([]));
        self::assertNull($driver->summary(['instance' => 'a', 'client_id' => FakeCoinPayments::CLIENT, 'client_secret' => FakeCoinPayments::SECRET]));

        // The owner reads first whom CoinPayments takes no account from.
        self::assertStringContainsString('از جمله ایران', $described['notes'][0]);
        self::assertStringContainsString('LTCT', implode("\n", $described['notes']));
        self::assertStringContainsString('مشتری باید از همان ایمیل پولش را پس بگیرد', implode("\n", $described['notes']), 'a refund is the customer\'s to claim');
        foreach ([$described['description'], ...$described['notes'], ...array_column($described['fields'], 'label'), ...array_column($described['fields'], 'hint')] as $text) {
            self::assertPlainPersian($text, $text);
            self::assertLatinSetApart($text, $text);
        }
    }

    public function testItsFormRefusesEveryFieldAtOnce(): void
    {
        $form = self::driver()->describe()->form;
        $nothing = static fn(Field $field): mixed => null;
        $refused = static function (array $typed) use ($form, $nothing): array {
            try {
                $form->check($typed, $nothing);
            } catch (ValidationException $e) {
                return $e->errors();
            }

            return [];
        };

        $typed = ['instance' => 'c', 'client_id' => FakeCoinPayments::CLIENT, 'client_secret' => FakeCoinPayments::SECRET];
        self::assertSame($typed, $form->check($typed, $nothing));
        self::assertSame([
            'instance' => ['سرور حساب را از فهرست انتخاب کنید.'],
            'client_id' => ["شناسه \u{2068}Client ID\u{2069} را وارد کنید."],
            'client_secret' => ["\u{2068}Client Secret\u{2069} درگاه \u{2068}CoinPayments\u{2069} را وارد کنید."],
        ], $refused([]));
        self::assertSame([
            'instance' => ['سرور حساب را از فهرست انتخاب کنید.'],
            'client_id' => ["\u{2068}Client ID\u{2069} را همان‌طور که داشبورد \u{2068}CoinPayments\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد."],
            'client_secret' => ["\u{2068}Client Secret\u{2069} را همان‌طور که داشبورد \u{2068}CoinPayments\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد."],
        ], $refused(['instance' => 'https://evil.example', 'client_id' => 'two words', 'client_secret' => 'کلید من']));
    }

    /** The signature worked out apart from this code from the documented formula, for an ask with no body. */
    public function testAnAskIsSignedAsTheDocumentationSays(): void
    {
        Carbon::setTestNow('2026-12-01T09:30:00Z');
        $sent = [];
        $payment = (new Payment())->forceFill(['invoice' => ['invoice_id' => 'abc', 'usd' => '5.00']]);

        try {
            self::gateway([new Response(401)], $sent)->check($payment);
            self::fail('no verdict in a refusal');
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->held);
            foreach (['client id or client secret', 'instance', 'clock', 'not verified', 'Allowed IPs'] as $cause) {
                self::assertStringContainsString($cause, $e->detail, 'its 401 does not say which');
            }
        }

        self::assertSame('https://a-api.coinpayments.net/api/v2/merchant/invoices/abc', (string) $sent[0]->getUri());
        self::assertSame(self::CLIENT, $sent[0]->getHeaderLine('X-CoinPayments-Client'));
        self::assertSame('2026-12-01T09:30:00', $sent[0]->getHeaderLine('X-CoinPayments-Timestamp'));
        self::assertSame('r8Y+0FNRf5ZYXKHImJEepXZCOKnnEFl0FAOIbgYI6vQ=', $sent[0]->getHeaderLine('X-CoinPayments-Signature'));
    }

    public function testAnOpeningIsSignedOverTheBytesItSendsAndNeverCarriesTheSecret(): void
    {
        $sent = [];
        $made = new Response(200, [], (string) json_encode(['invoices' => [['id' => 'abc', 'checkoutLink' => 'https://a-checkout.coinpayments.net/checkout/?invoice-id=abc']]]));
        $invoice = self::gateway([$made], $sent)->open(new Payment(), self::request());

        self::assertSame(['https://a-checkout.coinpayments.net/checkout/?invoice-id=abc', 'abc'], [$invoice->url, $invoice->reference]);
        $body = (string) $sent[0]->getBody();
        $signed = "\xEF\xBB\xBF" . 'POSThttps://a-api.coinpayments.net/api/v2/merchant/invoices' . self::CLIENT . $sent[0]->getHeaderLine('X-CoinPayments-Timestamp') . $body;
        self::assertSame(base64_encode(hash_hmac('sha256', $signed, 'test-secret', true)), $sent[0]->getHeaderLine('X-CoinPayments-Signature'));
        self::assertStringNotContainsString('test-secret', $body . json_encode($sent[0]->getHeaders()));
    }

    public function testNothingIsAskedOfItWithoutDollarsAnHttpsAddressOrItsAccount(): void
    {
        $asked = [
            'switch «دلار آمریکا» on' => [self::gateway([]), new OnlineRequest('A-17', 50000, self::CALLBACK, 'سفارش')],
            'APP_URL must start with https://' => [self::gateway([]), self::request('http://shop.example/payments/callback/17/abc')],
            'has no client id, client secret or instance' => [self::driver()->gateway([]), self::request()],
        ];
        foreach ($asked as $why => [$gateway, $request]) {
            self::assertInstanceOf(CoinPaymentsGateway::class, $gateway);
            try {
                $gateway->open(new Payment(), $request);
                self::fail($why);
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString($why, $e->detail);
            }
        }
    }

    public function testAnOpeningItCannotBelieveIsRefused(): void
    {
        $page = 'https://a-checkout.coinpayments.net/checkout/?invoice-id=abc';
        foreach ([
            'no invoice' => ['invoices' => []],
            'an invoice that is no object' => ['invoices' => ['abc']],
            'no id' => ['invoices' => [['checkoutLink' => $page]]],
            'an id that would move the address' => ['invoices' => [['id' => '../x', 'checkoutLink' => $page]]],
            'another site\'s page' => ['invoices' => [['id' => 'abc', 'checkoutLink' => 'https://coinpayments.net.evil.example/']]],
        ] as $case => $answer) {
            try {
                self::gateway([new Response(200, [], (string) json_encode($answer))])->open(new Payment(), self::request());
                self::fail($case);
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString('opened an invoice it did not describe', $e->detail, $case);
            }
        }
    }

    /** The account is its instance and its client id: a new secret of the same integration still knows its invoices. */
    public function testAnAccountIsItsInstanceAndItsClientId(): void
    {
        $print = static function (string $instance, string $client, string $secret): ?string {
            $gateway = self::driver()->gateway(['instance' => $instance, 'client_id' => $client, 'client_secret' => $secret]);
            self::assertInstanceOf(CoinPaymentsGateway::class, $gateway);

            return $gateway->credentialPrint();
        };

        $own = $print('a', self::CLIENT, 'test-secret');
        self::assertNotNull($own);
        self::assertSame($own, $print('a', self::CLIENT, 'another-secret'));
        self::assertNotSame($own, $print('b', self::CLIENT, 'test-secret'));
        self::assertNotSame($own, $print('a', FakeCoinPayments::OTHER_CLIENT, 'test-secret'));
        self::assertNull($print('a', '', 'test-secret'));
    }

    private static function request(string $callback = self::CALLBACK): OnlineRequest
    {
        return new OnlineRequest('A-17', 500000, $callback, "سفارش \u{200E}#17", currency: Currency::USD, currencyAmount: '5.00', currencyRate: '100000');
    }

    private static function driver(): CoinPaymentsDriver
    {
        return new CoinPaymentsDriver(new Client(), self::encrypter(), new NullLogger());
    }

    /**
     * A gateway whose CoinPayments gives these answers in turn — one more call than there are answers fails the test —,
     * each request it is sent kept in `$sent`.
     *
     * @param list<Response> $answers
     * @param list<RequestInterface> $sent
     */
    private static function gateway(array $answers, array &$sent = []): CoinPaymentsGateway
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$sent): RequestInterface {
            $sent[] = $request;

            return $request;
        }));

        return new CoinPaymentsGateway('a', self::CLIENT, 'test-secret', new Client(['handler' => $stack]), self::encrypter(), new NullLogger());
    }

    private static function encrypter(): Encrypter
    {
        return new Encrypter(str_repeat('k', 32));
    }
}
