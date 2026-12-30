<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Drivers\OxaPay\OxaPayDriver;
use App\Modules\Payments\Drivers\OxaPay\OxaPayGateway;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The OxaPay driver: an online gateway asked in US dollars, of a merchant API key and a test switch, its form's refusals
 * and its summary line; and the gateway it makes, which opens an invoice only for dollars, believes an opening only in
 * OxaPay's own envelope with a page on its host, and shows and settles what it kept.
 */
final class OxaPayDriverTest extends TestCase
{
    private const KEY = 'K7Q2XW-9LM4RT-VB3NC6-D1FG5J';

    protected function setUp(): void
    {
        parent::setUp();

        $this->app(); // the models' casts
    }

    public function testItIsAnOnlineGatewayInDollarsOfAKeyAndATestSwitch(): void
    {
        $driver = self::driver();
        $described = $driver->describe()->toArray();

        self::assertSame(['oxapay', 'OxaPay'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['api_key' => 'secret', 'sandbox' => 'toggle'], array_column($described['fields'], 'type', 'name'));
        self::assertSame(Currency::USD, $driver->currency([]));
        self::assertNull($driver->summary(['api_key' => self::KEY, 'sandbox' => false]), 'no screen shows the key');
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $driver->summary(['api_key' => self::KEY, 'sandbox' => true]));
    }

    public function testTheNotesTellTheOwnerWhatADashboardSettingDoesNotChange(): void
    {
        $notes = implode("\n", self::driver()->describe()->toArray()['notes']);

        foreach (['«نرخ ارز»', 'هیچ‌وقت خودکار تحویل نمی‌شود', '۶۰ دقیقه', 'از مبلغی که به حساب شما می‌رسد کم می‌شود', 'پیش از عوض کردن کلید بگذارید پرداخت‌های باز تمام شوند'] as $said) {
            self::assertStringContainsString($said, $notes);
        }
    }

    public function testTheKeyIsRequiredAndLatinWithoutSpaces(): void
    {
        $form = self::driver()->describe()->form;
        $nothing = static fn(Field $field): mixed => null;

        self::assertSame(['api_key' => self::KEY, 'sandbox' => true], $form->check(['api_key' => self::KEY, 'sandbox' => true], $nothing));
        $missing = "کلید \u{2068}Merchant API\u{2069} درگاه \u{2068}OxaPay\u{2069} را وارد کنید.";
        $mismatch = "کلید \u{2068}Merchant API\u{2069} را همان‌طور که داشبورد \u{2068}OxaPay\u{2069} نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.";
        foreach (['' => $missing, 'کلید مرچنت اکساپی من' => $mismatch, 'K7Q2XW 9LM4RT VB3NC6' => $mismatch, 'short' => $mismatch] as $typed => $refusal) {
            try {
                $form->check(['api_key' => $typed, 'sandbox' => false], $nothing);
                self::fail("«{$typed}» is no key");
            } catch (ValidationException $e) {
                self::assertSame(['api_key' => [$refusal]], $e->errors());
            }
        }
    }

    public function testAnOpeningItCannotBelieveIsRefused(): void
    {
        $page = ['track_id' => '193139644', 'payment_url' => 'https://pay.oxapay.com/13355044/193139644'];
        $answers = [
            'a page on another host' => ['data' => ['payment_url' => 'https://pay.oxapay.com.evil.example/1'] + $page, 'status' => 200],
            'a page over http' => ['data' => ['payment_url' => 'http://pay.oxapay.com/1'] + $page, 'status' => 200],
            'no track id' => ['data' => ['track_id' => null] + $page, 'status' => 200],
            'a refusal under HTTP 200' => ['data' => $page, 'status' => 400, 'error' => ['key' => 'amount', 'message' => 'Too small.']],
            'no envelope' => $page,
        ];
        foreach ($answers as $case => $answer) {
            try {
                self::gateway(new Response(200, [], (string) json_encode($answer)))->open(new Payment(), self::request());
                self::fail($case);
            } catch (GatewayUnavailableException $e) {
                self::assertSame(GatewayUnavailableException::UNAVAILABLE, $e->getMessage(), $case);
                self::assertFalse($e->held, $case);
            }
        }
        self::assertSame(
            'OxaPay would not open an invoice (HTTP 200, status 400, amount): Too small. — a field OxaPay would not take, the amount perhaps out of its bounds',
            self::refused(self::gateway(new Response(200, [], (string) json_encode($answers['a refusal under HTTP 200']))), self::request()),
        );
    }

    public function testItAsksNothingWithoutDollarsOrAKey(): void
    {
        // No answer queued: a call made would fail the test.
        self::assertStringContainsString('no dollar amount to ask', self::refused(self::gateway(), new OnlineRequest('amo-1-abc', 50000, 'https://shop.example/cb', 'سفارش #1')));
        self::assertStringContainsString('has no merchant API key', self::refused(new OxaPayGateway('', false, new Client(['handler' => new MockHandler()]), self::encrypter()), self::request()));
        try {
            self::gateway()->check((new Payment())->forceFill(['invoice' => ['track_id' => '../balance']]));
            self::fail('a track id that is none');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('keeps no OxaPay track id', $e->detail);
        }
    }

    public function testThePagesEndIsOxaPaysOwnElseTheHourAsked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00:00', 'UTC'));
        $now = now()->getTimestamp();
        // No longer than OxaPay's longest page, two days: milliseconds for seconds would be shown and asked for ages.
        $longest = $now + 2 * 86_400;
        foreach ([[$now + 1800, $now + 1800], [(string) ($now + 1800), $now + 1800], [$longest, $longest], [null, $now + 3600], ['soon', $now + 3600], [0, $now + 3600], [$now - 60, $now + 3600], [$longest + 1, $now + 3600], [($now + 3600) * 1000, $now + 3600]] as [$said, $until]) {
            self::assertSame($until, self::opened($said)->expiresAt?->getTimestamp(), (string) json_encode($said));
        }
    }

    public function testItShowsThePageItKeptAndSettlesWithItsReference(): void
    {
        $invoice = self::opened(null);
        $payment = (new Payment())->forceFill(['amount' => '50000.00', 'link' => $invoice->url, 'link_expires_at' => $invoice->expiresAt, 'invoice' => $invoice->details, 'reference' => $invoice->reference]);

        $link = self::gateway()->initiate($payment)->link;
        self::assertSame(['https://pay.oxapay.com/13355044/193139644', '50000.00'], [$link?->url, $link?->amount]);
        self::assertSame('193139644', self::gateway()->settle($payment)->reference);
    }

    private static function opened(mixed $end): OnlineInvoice
    {
        return self::gateway(new Response(200, [], (string) json_encode(['data' => ['track_id' => '193139644', 'payment_url' => 'https://pay.oxapay.com/13355044/193139644', 'expired_at' => $end], 'status' => 200])))->open(new Payment(), self::request());
    }

    /** What the log says of an opening refused. */
    private static function refused(OxaPayGateway $gateway, OnlineRequest $request): string
    {
        try {
            $gateway->open(new Payment(), $request);
        } catch (GatewayUnavailableException $e) {
            return $e->detail;
        }
        self::fail('opened');
    }

    private static function gateway(Response ...$answers): OxaPayGateway
    {
        return new OxaPayGateway(self::KEY, false, new Client(['handler' => HandlerStack::create(new MockHandler(array_values($answers))), 'http_errors' => false]), self::encrypter());
    }

    private static function driver(): OxaPayDriver
    {
        return new OxaPayDriver(new Client(), self::encrypter());
    }

    private static function encrypter(): Encrypter
    {
        return new Encrypter(str_repeat('k', 32));
    }

    private static function request(): OnlineRequest
    {
        return new OnlineRequest('amo-1-abc', 50000, 'https://shop.example/payments/callback/1/secret', 'سفارش #1', currency: Currency::USD, currencyAmount: '0.50', currencyRate: '100000');
    }
}
