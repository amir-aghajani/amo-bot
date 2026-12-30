<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Drivers\CryptoPay\CryptoPayDriver;
use App\Modules\Payments\Drivers\CryptoPay\CryptoPayGateway;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

/**
 * The Crypto Pay driver: an online gateway in dollars of the test switch, the app's token and the coins an invoice takes
 * — its form's refusals, its summary —; and the gateway it makes, which opens nothing it cannot ask or believe and
 * hears only what its token signed.
 */
final class CryptoPayDriverTest extends TestCase
{
    private const TOKEN = '123456789:AAzQcZWQqQAbsfgPnOLr4FHC8Doa4L7KryC';

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example']);
    }

    public function testItIsAnOnlineGatewayInDollarsOfATestSwitchATokenAndTheCoins(): void
    {
        $described = $this->driver()->describe()->toArray();

        self::assertSame(['cryptopay', 'کریپتوبات (Crypto Pay)'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['testnet' => 'toggle', 'token' => 'secret', 'assets' => 'text'], array_column($described['fields'], 'type', 'name'));
        self::assertSame(Currency::USD, $this->driver()->currency([]));
        $notes = implode("\n", $described['notes']);
        self::assertStringContainsString(' https://shop.example/payments/webhooks/cryptopay ', $notes, 'the address to paste, set apart to be copied whole');
        self::assertStringContainsString('ایران را جزو مناطقی آورده که به آن‌ها خدمات نمی‌دهد', $described['notes'][0], 'said first');
        foreach (['نوبیتکس', 'والکس', 'بیت‌پین', 'رمزینکس'] as $exchange) {
            self::assertStringContainsString($exchange, $notes, 'an exchange Crypto Bot takes no coins from');
        }
    }

    public function testItsSummaryIsTheTestModeOrTheCoins(): void
    {
        self::assertNull($this->driver()->summary(['testnet' => false, 'token' => self::TOKEN, 'assets' => '']), 'no screen shows the token');
        self::assertSame("\u{2068}USDT, TON\u{2069}", $this->driver()->summary(['assets' => 'USDT,TON']));
        self::assertSame(GatewayDriver::TEST_MODE, $this->driver()->summary(['testnet' => true, 'assets' => 'USDT,TON']));
    }

    public function testItsFormRefusesWhatCryptoPayWouldAndTidiesTheCoins(): void
    {
        $form = $this->driver()->describe()->form;
        $nothing = static fn(Field $field): mixed => null;

        self::assertSame(['testnet' => false, 'token' => self::TOKEN, 'assets' => 'USDT,TON'], $form->check(['testnet' => false, 'token' => self::TOKEN, 'assets' => ' usdt، Ton,USDT '], $nothing));
        foreach (['', '123456789', self::TOKEN . ' x', 'توکن'] as $typed) {
            self::assertSame(['token'], $this->refused(['testnet' => false, 'token' => $typed, 'assets' => '']), $typed);
        }
        self::assertSame(['assets'], $this->refused(['testnet' => false, 'token' => self::TOKEN, 'assets' => 'USDT,DOGE']));
        self::assertSame(['testnet', 'token', 'assets'], $this->refused(['testnet' => 'maybe', 'token' => 'x', 'assets' => 'x']), 'all at once');
    }

    /** The form's hint and its refusal write the coins between direction marks, which nobody sees and a copy carries. */
    public function testCoinsCopiedFromTheFormsOwnWordsAreTaken(): void
    {
        $form = $this->driver()->describe()->form;
        $copied = ["\u{2068}USDT,TON\u{2069}" => 'USDT,TON', "\u{2068}USDT\u{2069}، \u{2068}TON\u{2069}، \u{2068}USDT\u{2069}" => 'USDT,TON', "\u{200F}usdt\u{200E}" => 'USDT', "\u{2068}\u{2069}" => ''];

        foreach ($copied as $typed => $kept) {
            self::assertSame($kept, $form->check(['testnet' => false, 'token' => self::TOKEN, 'assets' => $typed], static fn(Field $field): mixed => null)['assets'], (string) json_encode($typed));
        }
    }

    /** A payment is asked with the token of the network it was opened on, or not at all: whichever way the switch moved. */
    public function testAPaymentOpenedOnTheOtherNetworkIsNotCalledAbout(): void
    {
        foreach (['main' => false, 'test' => true] as $network => $test) {
            $payment = (new Payment())->forceFill(['id' => 7, 'invoice' => ['invoice_id' => '42', 'test' => $test]]);
            try {
                (new CryptoPayGateway(self::TOKEN, !$test, '', new Client(['handler' => new MockHandler()]), $this->service(Encrypter::class)))->check($payment);
                self::fail($network);
            } catch (GatewayUnavailableException $e) {
                self::assertStringStartsWith("Payment #7 was opened on Crypto Pay's {$network} network", $e->detail);
                self::assertFalse($e->held, $network);
            }
        }
    }

    /** The credential a payment is bound to is the network and the app, told by what stands before the token's «:». */
    public function testItsCredentialIsTheNetworkAndTheAppOfTheToken(): void
    {
        $print = fn(string $token, bool $testnet = false): ?string => (new CryptoPayGateway($token, $testnet, '', new Client(), $this->service(Encrypter::class)))->credentialPrint();
        $app = $print(self::TOKEN);

        self::assertNotNull($app);
        self::assertSame($app, $print('123456789:BBnEwZWQqQAbsfgPnOLr4FHC8Doa4L7nEw1'), 'the same app\'s token made anew');
        self::assertNotSame($app, $print('987654321:AAzQcZWQqQAbsfgPnOLr4FHC8Doa4L7KryC'), 'another app');
        self::assertNotSame($app, $print(self::TOKEN, true), 'the other network');
        self::assertNull($print(''), 'no token');
    }

    /** A token is one network's: the kept one is asked for again when the switch moves. */
    public function testAKeptTokenIsNeverTakenToTheOtherNetwork(): void
    {
        $kept = static fn(Field $field): mixed => ['testnet' => false, 'token' => self::TOKEN, 'assets' => ''][$field->name];

        self::assertSame(self::TOKEN, $this->driver()->describe()->form->check(['testnet' => false, 'token' => '', 'assets' => 'TON'], $kept)['token']);
        self::assertSame(['token'], $this->refused(['testnet' => true, 'token' => '', 'assets' => ''], $kept));
    }

    public function testAnOpeningItCannotAskOrBelieveIsRefused(): void
    {
        $made = ['invoice_id' => 42, 'bot_invoice_url' => 'https://t.me/CryptoBot?start=IVabc', 'expiration_date' => 'soon'];
        $answers = [
            'an address elsewhere' => ['ok' => true, 'result' => ['bot_invoice_url' => 'https://evil.example/t.me/'] + $made],
            'an address over http' => ['ok' => true, 'result' => ['bot_invoice_url' => 'http://t.me/CryptoBot?start=IVabc'] + $made],
            'no id' => ['ok' => true, 'result' => ['invoice_id' => null] + $made],
            'an id that is none' => ['ok' => true, 'result' => ['invoice_id' => '42,43'] + $made],
            'not done' => ['ok' => false, 'result' => $made],
            'done, nothing made' => ['ok' => true, 'result' => true],
        ];
        foreach ($answers as $case => $answer) {
            try {
                $this->gateway(new Response(200, [], (string) json_encode($answer)))->open(new Payment(), self::request('1.00'));
                self::fail($case);
            } catch (GatewayUnavailableException $e) {
                self::assertStringStartsWith('Crypto Pay ', $e->detail, $case);
            }
        }

        $opened = $this->gateway(new Response(200, [], (string) json_encode(['ok' => true, 'result' => $made])))->open(new Payment(), self::request('1.00'));
        self::assertSame(['42', now()->addMinutes(60)->getTimestamp()], [$opened->reference, $opened->expiresAt?->getTimestamp()], 'an end it cannot read is the shop\'s own');

        // Nothing to ask, or nothing to ask with: Crypto Pay is not called.
        foreach ([[self::TOKEN, null], ['', '1.00']] as [$token, $dollars]) {
            try {
                (new CryptoPayGateway($token, false, '', new Client(['handler' => new MockHandler()]), $this->service(Encrypter::class)))->open(new Payment(), self::request($dollars));
                self::fail('opened');
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString($token === '' ? 'has no token' : 'has no dollar amount', $e->detail);
            }
        }
    }

    public function testItSaysWhatARefusalMeansAndNeverQuotesWhatIsNoName(): void
    {
        $said = function (int $status, mixed $name): string {
            try {
                $this->gateway(new Response($status, [], (string) json_encode(['ok' => false, 'error' => ['code' => $status, 'name' => $name]])))->open(new Payment(), self::request('1.00'));
            } catch (GatewayUnavailableException $e) {
                return $e->detail;
            }
            self::fail('opened');
        };

        self::assertStringStartsWith('Crypto Pay would not open an invoice (HTTP 401, UNAUTHORIZED) — the token is wrong', $said(401, 'UNAUTHORIZED'));
        self::assertStringContainsString('suspended', $said(423, null));
        self::assertStringContainsString('too many requests', $said(429, 'TOO_MANY_REQUESTS'));
        self::assertSame('Crypto Pay would not open an invoice (HTTP 400)', $said(400, 'bad token ' . self::TOKEN));
    }

    public function testAPaymentNeverOpenedThereHasNothingToPayOn(): void
    {
        self::assertNull($this->gateway()->initiate(new Payment())->link);
        self::assertTrue($this->gateway()->settle((new Payment())->forceFill(['reference' => '42']))->success);

        $this->expectException(GatewayUnavailableException::class);
        $this->gateway()->check(new Payment());
    }

    /** The documentation's signature, worked out apart from the shop's code: the body as it came, keyed with the token's hash. */
    public function testItHearsOnlyWhatItsTokenSigned(): void
    {
        $body = '{"update_id":1,"update_type":"invoice_paid","request_date":"2026-12-29T10:00:00.000Z","payload":{"invoice_id":42,"status":"paid","payload":"order-1"}}';
        $signature = '7522d070cb13967e51a8fb0cfdd35e28b6bf77dc17e03a5e75aaf422f6c408f7';

        $word = $this->gateway()->hear($body, ['crypto-pay-api-signature' => $signature]);
        self::assertSame(['42', ['invoice_id' => '42'], true], [$word?->reference, $word?->word, $word?->each]);
        self::assertNull($this->gateway()->hear($body . "\n", ['crypto-pay-api-signature' => $signature]));
        self::assertNull($this->gateway()->hear($body, []));

        // A method whose token is gone would sign with a key anyone knows: it hears nothing.
        $none = new CryptoPayGateway('', false, '', new Client(), $this->service(Encrypter::class));
        self::assertNull($none->hear($body, ['crypto-pay-api-signature' => hash_hmac('sha256', $body, hash('sha256', '', true))]));
    }

    /**
     * @param array<string, mixed> $typed
     * @param (\Closure(Field<mixed>): mixed)|null $kept
     * @return list<string> The fields refused
     */
    private function refused(array $typed, ?\Closure $kept = null): array
    {
        try {
            $this->driver()->describe()->form->check($typed, $kept ?? static fn(Field $field): mixed => null);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }
        self::fail('taken: ' . json_encode($typed));
    }

    private function driver(): CryptoPayDriver
    {
        return $this->service(CryptoPayDriver::class);
    }

    private function gateway(Response ...$answers): CryptoPayGateway
    {
        return new CryptoPayGateway(self::TOKEN, false, '', new Client(['handler' => HandlerStack::create(new MockHandler(array_values($answers)))]), $this->service(Encrypter::class));
    }

    /** @param numeric-string|null $dollars */
    private static function request(?string $dollars): OnlineRequest
    {
        return new OnlineRequest('amo-1-0123456789', 100_000, 'https://shop.example/payments/callback/1/abc', 'Order 1', currency: Currency::USD, currencyAmount: $dollars, currencyRate: '100000');
    }
}
