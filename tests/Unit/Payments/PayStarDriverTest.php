<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Security\Encrypter;
use App\Modules\Payments\Drivers\PayStar\PayStarDriver;
use App\Modules\Payments\Drivers\PayStar\PayStarGateway;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\Support\FakePayStar;
use Tests\TestCase;

/**
 * The PayStar driver: an online gateway of two secrets, the gateway's id and its sign key; and the gateway it makes, which
 * signs what PayStar's documentation says is signed, and holds inquiry's answers to the payment before believing them.
 */
final class PayStarDriverTest extends TestCase
{
    private const REF = 'REF123';
    private const ORDER = 'A-17';
    private const CALLBACK = 'https://shop.example/payments/callback/17/abc';

    /** What a payment whose customer came back keeps. */
    private const HEARD = ['heard' => [['tracking_code' => '987654', 'card_number' => '603799******1234']]];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app(); // the models' casts
    }

    public function testItIsAnOnlineGatewayOfTwoSecrets(): void
    {
        $driver = new PayStarDriver(new Client(), self::encrypter());
        $described = $driver->describe()->toArray();

        self::assertSame(['paystar', 'پی‌استار'], [$described['key'], $described['label']]);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['gateway_id' => 'secret', 'sign_key' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertNull($driver->summary(['gateway_id' => FakePayStar::GATEWAY, 'sign_key' => FakePayStar::SIGN_KEY]), 'nothing but secrets');
    }

    public function testBothCredentialsAreRequiredLatinAndWithoutSpaces(): void
    {
        $form = (new PayStarDriver(new Client(), self::encrypter()))->describe()->form;
        $nothing = static fn(Field $field): mixed => null;
        $refused = static function (array $typed) use ($form, $nothing): array {
            try {
                $form->check($typed, $nothing);
            } catch (ValidationException $e) {
                return $e->errors();
            }

            return [];
        };

        self::assertSame(['gateway_id' => FakePayStar::GATEWAY, 'sign_key' => FakePayStar::SIGN_KEY], $form->check(['gateway_id' => FakePayStar::GATEWAY, 'sign_key' => FakePayStar::SIGN_KEY], $nothing));
        self::assertSame(['gateway_id' => ['شناسه درگاه پی‌استار را وارد کنید.'], 'sign_key' => ['کلید امضای درگاه پی‌استار را وارد کنید.']], $refused([]), 'both at once');
        self::assertSame([
            'gateway_id' => ['شناسه درگاه را همان‌طور که پنل پی‌استار نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.'],
            'sign_key' => ['کلید امضا را همان‌طور که پنل پی‌استار نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.'],
        ], $refused(['gateway_id' => 'two words', 'sign_key' => 'کلید من']));
    }

    /** The signatures worked out by hand from PayStar's documented strings: `amount#order_id#callback`, `amount#ref_num#card_number#tracking_code`. */
    public function testItSignsWhatPayStarsDocumentationSaysIsSigned(): void
    {
        $sent = [];
        $gateway = self::gateway([self::created(), self::inquiry('VERIFY_PENDING'), new Response(200, [], '{"status": 1}'), self::inquiry('SUCCEED')], $sent);

        $invoice = $gateway->open(new Payment(), new OnlineRequest(self::ORDER, 50000, self::CALLBACK, 'سفارش #17'));
        self::assertSame([self::CALLBACK . '?go=1', PayStarGateway::API . '/payment?token=a%2Bb%2F%3D'], [$invoice->url, $invoice->details['page']], 'the shop\'s own page leads on to PayStar\'s, the token as that page reads it back');
        self::assertSame([
            'amount' => 500000,
            'order_id' => self::ORDER,
            'callback' => self::CALLBACK,
            'sign' => '1e8b3c5782c1ed3230a322f961c604ce69f2323855ce2d58981fc3174bd1c21ba3d169c03ac7e2f5fa96d8629216b18f92b0962d9b860d890fb301140ebb8ec5',
            'callback_method' => 1,
            'description' => 'سفارش #17',
        ], $sent[0]);

        $payment = self::opened(['heard' => [['tracking_code' => '987654', 'card_number' => '603799******1234']]]);
        self::assertSame(OnlineState::Paid, $gateway->check($payment)->state);
        self::assertSame([
            'ref_num' => self::REF,
            'amount' => 500000,
            'sign' => '19ff29f394fe116ee7d7a12d204ffe822ae2dd401e8c04fd499332dde7eda13cc2a7184d7c213c1b868b490bf6fb0c46bb34335fdfdc55d34262bfcdc0628fda',
        ], $sent[2]);
    }

    public function testAnOpeningItCannotBelieveIsRefused(): void
    {
        foreach ([
            'no ref_num' => ['ref_num' => null],
            'no token' => ['token' => ''],
            'no sum its page asks' => ['payment_amount' => null],
            'a page that asks less than the order' => ['payment_amount' => 499999],
        ] as $case => $said) {
            try {
                self::gateway([self::created($said)])->open(new Payment(), new OnlineRequest(self::ORDER, 50000, self::CALLBACK, ''));
                self::fail($case);
            } catch (GatewayUnavailableException $e) {
                self::assertFalse($e->held, $case);
            }
        }

        self::assertSame(505000, self::gateway([self::created(['payment_amount' => 505000.0])])->open(new Payment(), new OnlineRequest(self::ORDER, 50000, self::CALLBACK, ''))->details['payment_amount'], 'a sum written as a double');
    }

    #[DataProvider('states')]
    public function testEachStateOfInquiry(string $state, bool $moneyIn, OnlineState $verdict): void
    {
        self::assertSame($verdict, self::ask(self::inquiry($state), $moneyIn)->state);
    }

    /** @return iterable<string, array{string, bool, OnlineState}> */
    public static function states(): iterable
    {
        yield 'paid and verified' => ['SUCCEED', false, OnlineState::Paid];
        yield 'money in, no return kept' => ['VERIFY_PENDING', false, OnlineState::Waiting];
        yield 'not paid yet' => ['INIT', false, OnlineState::Waiting];
        yield 'cancelled' => ['CANCELED', false, OnlineState::Closed];
        yield 'cancelled, spelt with two' => ['CANCELLED', false, OnlineState::Closed];
        yield 'failed' => ['FAILED', false, OnlineState::Closed];
        yield 'reversed' => ['REVERSED', false, OnlineState::Closed];
    }

    public function testMoneyThatGoesBackIsHeldAsThat(): void
    {
        foreach ([['UNVERIFIED', false], ['UNVERIFIED', true], ['FAILED', true], ['REVERSED', true]] as [$state, $moneyIn]) {
            $held = self::refused(self::inquiry($state), $moneyIn);
            self::assertSame([true, UnverifiedHold::MoneyBack], [$held->held, $held->unverified], $state);
        }
    }

    /** Verified by an earlier call whose answer was lost: verify's -6 is only a reason to ask inquiry, which says paid. */
    public function testAVerifyThatSaysVerifiedBeforeLeadsToAnotherInquiry(): void
    {
        $sent = [];
        $verdict = self::gateway([self::inquiry('VERIFY_PENDING'), self::verdict(-6), self::inquiry('SUCCEED')], $sent)->check(self::opened(self::HEARD));

        self::assertSame([OnlineState::Paid, '987654'], [$verdict->state, $verdict->reference]);
        self::assertCount(3, $sent);
    }

    public function testVerifysOwnYesDeliversNothingWhileInquiryStillWaits(): void
    {
        $sent = [];
        $verdict = self::gateway([self::inquiry('VERIFY_PENDING'), self::verdict(1), self::inquiry('VERIFY_PENDING')], $sent)->check(self::opened(self::HEARD));

        self::assertSame([OnlineState::Waiting, true], [$verdict->state, $verdict->moneyIn]);
        self::assertCount(3, $sent);
    }

    public function testARefusedReturnGivesWayToTheNextAndAnyOtherRefusalStopsAtOnce(): void
    {
        $two = ['heard' => [['tracking_code' => '987654', 'card_number' => '603799******1234'], ['tracking_code' => '1', 'card_number' => '111111******1111']]];
        foreach ([-1, -7, -8, -9, -98] as $code) {
            $sent = [];
            self::assertSame(OnlineState::Paid, self::gateway([self::inquiry('VERIFY_PENDING'), self::verdict($code), self::verdict(1), self::inquiry('SUCCEED')], $sent)->check(self::opened($two))->state, "{$code}: the other return's word is tried");
            self::assertCount(4, $sent);
        }
        foreach ([self::verdict(-99), self::verdict(-16), self::verdict(-5), new Response(503, [], '{"status": -9}'), new Response(200, [], '<html>')] as $answer) {
            $sent = [];
            $refusal = self::thrown([self::inquiry('VERIFY_PENDING'), $answer], self::opened($two), $sent);
            self::assertSame([false, true], [$refusal->held, $refusal->moneyIn], 'nothing of what the return named: asked again, its money in');
            self::assertCount(2, $sent, 'the next word is not tried');
        }
    }

    /** PayStar said the money is in: whatever the rest of the ask came to, the shop is told of that. */
    public function testAnAskThatFailsAfterTheMoneyCameInSaysItIsIn(): void
    {
        foreach ([
            'every word refused' => [self::inquiry('VERIFY_PENDING'), self::verdict(-9)],
            'verified, and the second inquiry in trouble' => [self::inquiry('VERIFY_PENDING'), self::verdict(1), new Response(503)],
            'money in, for a sum it does not say' => [self::inquiry('VERIFY_PENDING', ['payment_amount' => null])],
        ] as $case => $answers) {
            $refusal = self::thrown($answers, self::opened(self::HEARD));
            self::assertSame([false, true], [$refusal->held, $refusal->moneyIn], $case);
        }
        self::assertFalse(self::thrown([new Response(503)], self::opened(self::HEARD))->moneyIn, 'out of reach before it said anything');
        self::assertFalse(self::thrown([self::inquiry('PARTIAL')], self::opened(self::HEARD))->moneyIn, 'a state it does not know');

        $held = self::thrown([self::inquiry('VERIFY_PENDING'), self::verdict(1), self::inquiry('FAILED')], self::opened(self::HEARD));
        self::assertSame([true, UnverifiedHold::MoneyBack], [$held->held, $held->unverified], 'given back within the one ask');
    }

    /** With the payer's share of the fee on its page, inquiry may name either sum: the page's, or the order's own. */
    public function testInquiryMayNameThePagesSumOrTheOrdersAndNoOther(): void
    {
        $fee = ['payment_amount' => 505005];
        foreach ([505005, 500000] as $sum) {
            self::assertSame(OnlineState::Paid, self::ask(self::inquiry('SUCCEED', ['payment_amount' => $sum]), false, $fee)->state, (string) $sum);
        }
        foreach ([499999, 500001, 505004, 505006] as $sum) {
            self::assertTrue(self::refused(self::inquiry('SUCCEED', ['payment_amount' => $sum]), false, $fee)->held, (string) $sum);
        }
    }

    public function testMoneyForAnotherSumOrOrderIsHeldAndNeverVerified(): void
    {
        $heard = self::HEARD;
        foreach ([['payment_amount' => 499990], ['payment_amount' => 500010], ['order_id' => 'A-18']] as $said) {
            $waiting = self::refused(self::inquiry('VERIFY_PENDING', $said), false, $heard);
            self::assertSame([true, UnverifiedHold::MoneyBack], [$waiting->held, $waiting->unverified], 'not verified (nothing more was asked), so its money goes back');

            $paid = self::refused(self::inquiry('SUCCEED', $said));
            self::assertSame([true, null], [$paid->held, $paid->unverified], 'PayStar has it');
        }
        foreach ([['payment_amount' => null], ['order_id' => '']] as $said) {
            self::assertFalse(self::refused(self::inquiry('VERIFY_PENDING', $said))->held, 'does not say for what: asked again');
            self::assertTrue(self::refused(self::inquiry('SUCCEED', $said))->held, 'paid, for nothing it says');
        }
    }

    public function testAnAnswerThatIsNoWordOfThisPaymentIsAskedAgain(): void
    {
        foreach ([
            'another payment\'s cancel' => self::inquiry('CANCELED', ['ref_num' => 'REF999']),
            'no ref_num' => self::inquiry('CANCELED', ['ref_num' => null]),
            'a state it does not know' => self::inquiry('PARTIAL'),
            'an unknown ref_num' => new Response(200, [], '{"status": -5, "message": "x", "data": null}'),
            'the string "ok" for a yes' => new Response(200, [], '{"status": "ok", "data": {"ref_num": "REF123", "status": "CANCELED"}}'),
            'an error status' => new Response(500, [], (string) self::inquiry('CANCELED')->getBody()),
        ] as $case => $answer) {
            self::assertFalse(self::refused($answer)->held, $case);
        }
        self::assertStringContainsString('PARTIAL', self::refused(self::inquiry('PARTIAL'))->detail, 'the log says which');
        self::assertTrue(self::refused(self::inquiry('SUCCEED', ['ref_num' => 'REF999']))->held, 'paid, but another payment');
    }

    public function testAReturnIsKeptOnlyForThisPaymentAndAsItCame(): void
    {
        $gateway = self::gateway([]);
        $word = ['tracking_code' => '0987654', 'card_number' => '6037 99** **** 1234'];
        $return = ['status' => '1', 'ref_num' => self::REF, 'order_id' => self::ORDER] + $word;

        self::assertSame($word, $gateway->named(self::opened(), $return), 'its zeros and its mask untouched');
        foreach ([
            'another payment\'s' => ['ref_num' => 'REF999'],
            'no tracking code' => ['tracking_code' => ''],
            'no card' => ['card_number' => null],
            'a card that would move the signature\'s parts' => ['card_number' => '603799#1234'],
            'a list' => ['card_number' => ['603799******1234']],
        ] as $case => $said) {
            self::assertNull($gateway->named(self::opened(), $said + $return), $case);
        }

        $kept = self::opened(['heard' => [$word]]);
        self::assertSame($word, $gateway->named($kept, $return), 'sent again');
        self::assertSame(['tracking_code' => '0987654', 'card_number' => '999999******9999'], $gateway->named($kept, ['card_number' => '999999******9999'] + $return), 'which of two cards is forged, only verify tells');
        self::assertNull($gateway->named(self::opened()->forceFill(['status' => PaymentStatus::Paid]), $return), 'paid: nothing more to learn');
    }

    public function testAPaymentOfAnotherGatewayIdIsNotAsked(): void
    {
        $gateway = self::gateway([]);
        $payment = self::opened(['credential_print' => str_repeat('0', 16)]);

        $this->expectException(GatewayUnavailableException::class);
        $gateway->check($payment);
    }

    /** @param array<string, mixed> $invoice */
    private static function opened(array $invoice = []): Payment
    {
        return (new Payment())->forceFill(['amount' => '50000.00', 'status' => PaymentStatus::Pending, 'link' => PayStarGateway::API, 'link_expires_at' => now()->addMinutes(5), 'invoice' => $invoice + ['ref_num' => self::REF, 'order_id' => self::ORDER, 'amount' => 500000, 'payment_amount' => 500000]]);
    }

    /** @param array<string, mixed> $invoice */
    private static function ask(Response $answer, bool $moneyIn = false, array $invoice = []): OnlineVerdict
    {
        return self::gateway([$answer])->check(self::opened($invoice + ($moneyIn ? ['money_in' => true] : [])));
    }

    /** @param array<string, mixed> $invoice */
    private static function refused(Response $answer, bool $moneyIn = false, array $invoice = []): GatewayUnavailableException
    {
        try {
            self::ask($answer, $moneyIn, $invoice);
        } catch (GatewayUnavailableException $e) {
            return $e;
        }
        self::fail('taken for a verdict: ' . $answer->getBody());
    }

    /**
     * @param list<Response> $answers
     * @param list<array<string, mixed>> $sent
     */
    private static function thrown(array $answers, Payment $payment, array &$sent = []): GatewayUnavailableException
    {
        try {
            self::gateway($answers, $sent)->check($payment);
        } catch (GatewayUnavailableException $e) {
            return $e;
        }
        self::fail('taken for a verdict');
    }

    /** verify's answer of that code. */
    private static function verdict(int $code): Response
    {
        return new Response(200, [], json_encode(['status' => $code, 'message' => '', 'data' => null], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $said */
    private static function created(array $said = []): Response
    {
        return self::answer($said + ['token' => 'a+b/=', 'ref_num' => self::REF, 'order_id' => self::ORDER, 'payment_amount' => 500000]);
    }

    /** @param array<string, mixed> $said */
    private static function inquiry(string $state, array $said = []): Response
    {
        return self::answer($said + ['ref_num' => self::REF, 'status' => $state, 'payment_amount' => 500000, 'order_id' => self::ORDER, 'tracking_code' => $state === 'SUCCEED' ? '987654' : '']);
    }

    /** @param array<string, mixed> $data */
    private static function answer(array $data): Response
    {
        return new Response(200, [], json_encode(['status' => 1, 'message' => '', 'data' => $data], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * A gateway whose PayStar gives these answers in turn — one more ask than there are answers fails the test —, each
     * body it is sent kept in `$sent`. Its sign key is the one the signatures above were worked out with.
     *
     * @param list<Response> $answers
     * @param list<array<string, mixed>> $sent
     */
    private static function gateway(array $answers, array &$sent = []): PayStarGateway
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$sent): RequestInterface {
            $sent[] = (array) json_decode((string) $request->getBody(), true);

            return $request;
        }));

        return new PayStarGateway(FakePayStar::GATEWAY, 'test-sign-key', new Client(['handler' => $stack]), self::encrypter());
    }

    private static function encrypter(): Encrypter
    {
        return new Encrypter(str_repeat('k', 32));
    }
}
