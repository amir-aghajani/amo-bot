<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Drivers\UnknownDriverException;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\DTO\CardTransfer;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Users\Models\User;
use Tests\TestCase;

/**
 * GatewayRegistry: a method row read through its driver — its kind and built-in trait, its summary and gateway made from
 * its settings, the gateway showing a payment its card — and a row whose driver is no longer installed, which has none
 * of them.
 */
final class GatewayRegistryTest extends TestCase
{
    private GatewayRegistry $gateways;

    protected function setUp(): void
    {
        parent::setUp();

        $gateways = $this->service(GatewayRegistry::class);
        self::assertInstanceOf(GatewayRegistry::class, $gateways);
        $this->gateways = $gateways;
    }

    public function testAMethodIsReadThroughItsDriver(): void
    {
        [$card, $wallet, $gone] = self::methods();

        self::assertSame(['wallet', 'outside', 'manual', 'cubepay', 'zarinpal', 'atlaspay', 'abangateway', 'aqayepardakht', 'variza', 'bluepal', 'rialit', 'rikhtam', 'nowpayments', 'nextpay', 'vandar', 'payping', 'bitpayir', 'zibal', 'cryptopay', 'paystar', 'oxapay', 'coinpayments', 'stars', 'tronchain', 'bscchain', 'tonchain'], array_map(static fn(GatewayDriver $driver): string => $driver->key(), $this->gateways->all()));
        self::assertSame([GatewayKind::Manual, GatewayKind::Instant, GatewayKind::Online, null], [$this->gateways->kind('manual'), $this->gateways->kind('wallet'), $this->gateways->kind('cubepay'), $this->gateways->kind('paypal')]);
        self::assertSame([false, true, false], [$this->gateways->builtin('manual'), $this->gateways->builtin('wallet'), $this->gateways->builtin('paypal')]);
        self::assertSame([true, false, false], [$this->gateways->isManual($card), $this->gateways->isManual($wallet), $this->gateways->isManual($gone)]);
        self::assertSame([null, null, null], [$this->gateways->summary($card), $this->gateways->summary($wallet), $this->gateways->summary($gone)], 'a card method\'s cards are rows of their own: its settings say nothing of them');
        self::assertSame([true, false, false, false], [$this->gateways->namedByHand('bitpayir'), $this->gateways->namedByHand('payping'), $this->gateways->namedByHand('zibal'), $this->gateways->namedByHand('paypal')], 'only BitPay.ir takes a transaction id by hand; never a driver no longer installed');
    }

    /**
     * Asked only with a word named on the payment: a gateway whose word support alone may give by hand (BitPay.ir) — not
     * one whose payer may give it too, whose network is read without it, nor one that takes no such word.
     */
    public function testOnlyAGatewayWhoseWordSupportAloneGivesIsAskedWithNothingElse(): void
    {
        $asked = static fn(string $driver, GatewayRegistry $gateways): array => [$gateways->namedByHand($driver), $gateways->namedByPayer($driver), $gateways->asksOnlyNamed($driver)];

        self::assertSame([true, false, true], $asked('bitpayir', $this->gateways));
        self::assertSame([true, true, false], $asked('tronchain', $this->gateways));
        foreach (['zibal', 'payping', 'manual', 'paypal'] as $driver) {
            self::assertSame([false, false, false], $asked($driver, $this->gateways), $driver);
        }
    }

    /**
     * A customer's return from the gateway's page names what the gateway is asked with: BitPay.ir and PayStar need it,
     * PayPing is helped by it. A payment straight on a blockchain has no page to come back from, though its payer names one.
     */
    public function testAGatewayAskedWithWhatItsCustomersReturnNamesIsToldFromOneThatIsNot(): void
    {
        $online = array_filter(array_map(static fn(GatewayDriver $driver): string => $driver->key(), $this->gateways->all()), $this->gateways->namedByReturn(...));

        self::assertEqualsCanonicalizing(['bitpayir', 'payping', 'paystar'], array_values($online));
        self::assertFalse($this->gateways->namedByReturn('paypal'), 'a driver no longer installed');
    }

    /** A gateway whose payer is a Telegram account (Rialit) lacks one in a customer with none; no other gateway asks. */
    public function testOnlyAGatewayPaidByTelegramLacksAPayerInACustomerWithoutTelegram(): void
    {
        $rialit = new PaymentMethod(['driver' => 'rialit', 'config' => []]);
        [$card, , $gone] = self::methods();
        $bySms = new User();
        $inTelegram = (new User())->forceFill(['telegram_id' => 1001]);

        self::assertSame([true, false, false], [$this->gateways->lacksPayer($rialit, $bySms), $this->gateways->lacksPayer($rialit, $inTelegram), $this->gateways->lacksPayer($rialit, null)]);
        self::assertSame([false, false], [$this->gateways->lacksPayer($card, $bySms), $this->gateways->lacksPayer($gone, $bySms)]);
    }

    /**
     * A payment opened in its gateway's test mode, as its invoice says, is shown again only while its method is in that
     * mode; one under another credential than its method has now (Contracts\CredentialBound) never — told by the
     * fingerprint its open() kept, one kept without it shown as before.
     */
    public function testAPageIsOfferedAgainOnlyInItsModeAndUnderItsCredential(): void
    {
        $driver = $this->gateways->find('zibal') ?? throw new \LogicException('Zibal is not registered.');
        $settings = $this->service(MethodSettings::class);
        $zibal = static fn(bool $test, string $merchant): PaymentMethod => (new PaymentMethod(['driver' => 'zibal']))->forceFill(['config' => $settings->write($driver, ['test_mode' => $test, 'merchant' => $merchant])]);
        /** @param array<string, mixed> $invoice */
        $page = static fn(PaymentMethod $method, array $invoice): Payment => (new Payment())->forceFill(['invoice' => $invoice])->setRelation('method', $method);
        $live = $zibal(false, 'merchant-one');
        $print = $this->gateways->forMethod($live);
        self::assertInstanceOf(CredentialBound::class, $print);
        $kept = (string) $print->credentialPrint();

        self::assertSame([true, false, null], [GatewayRegistry::openedInTest($page($live, ['sandbox' => true])), GatewayRegistry::openedInTest($page($live, ['test' => false])), GatewayRegistry::openedInTest($page($live, []))]);
        self::assertTrue($this->gateways->offersAgain($page($live, ['sandbox' => false, 'credential_print' => $kept])));
        self::assertTrue($this->gateways->offersAgain($page($live, ['sandbox' => false])), 'kept without a fingerprint: as before');
        self::assertFalse($this->gateways->offersAgain($page($live, ['sandbox' => true])), 'a test page, the method live');
        self::assertFalse($this->gateways->offersAgain($page($zibal(true, 'merchant-one'), ['sandbox' => false, 'credential_print' => $kept])), 'a live page, the method in test mode');
        self::assertFalse($this->gateways->offersAgain($page($zibal(false, 'merchant-two'), ['sandbox' => false, 'credential_print' => $kept])), 'another merchant code');
        self::assertTrue($this->gateways->credentialMoved($page($zibal(false, 'merchant-two'), ['credential_print' => $kept])));
        self::assertFalse($this->gateways->credentialMoved($page(new PaymentMethod(['driver' => 'paypal', 'config' => []]), ['credential_print' => $kept])), 'a driver no longer installed asks nothing');
    }

    public function testAMethodsGatewayIsItsDriversMadeFromItsSettings(): void
    {
        [$card, $wallet, $gone] = self::methods();

        $payment = (new Payment())->setRelation('card', new PaymentCard(['number' => '6037997700001119', 'holder' => 'AmoBot', 'bank' => 'ملت']));
        self::assertEquals(new CardTransfer('6037997700001119', 'AmoBot', '', 'ملت'), $this->gateways->forMethod($card)->initiate($payment)->transfer, 'the card the payment was shown; its note, kept before there was one, is none');
        self::assertNull($this->gateways->forMethod($wallet)->initiate(new Payment())->transfer, 'the wallet settles at once');

        $this->expectException(UnknownDriverException::class);
        $this->gateways->forMethod($gone);
    }

    /** @return array{PaymentMethod, PaymentMethod, PaymentMethod} A card, the wallet, and a method of a driver no longer installed */
    private static function methods(): array
    {
        return [
            new PaymentMethod(['driver' => 'manual', 'config' => ['card_number' => '6037997700001119', 'card_holder' => 'AmoBot']]),
            new PaymentMethod(['driver' => 'wallet', 'config' => []]),
            new PaymentMethod(['driver' => 'paypal', 'config' => ['card_number' => '6037997700001119']]),
        ];
    }
}
