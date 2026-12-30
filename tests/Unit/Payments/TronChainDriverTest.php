<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Drivers\Chain\Ask;
use App\Modules\Payments\Drivers\Chain\Transfer;
use App\Modules\Payments\Drivers\Chain\Tron\TronAddress;
use App\Modules\Payments\Drivers\Chain\Tron\TronChainDriver;
use App\Modules\Payments\Drivers\Chain\Tron\TronNetwork;
use App\Modules\Payments\Drivers\Chain\Units;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeTronGrid;
use Tests\TestCase;

/**
 * The TRON driver: an online gateway of a wallet's address, a coin and an optional key, its form's refusals and its line;
 * the readers of an address and of amounts, on the live network's own; and what a payment keeps of its ask.
 */
final class TronChainDriverTest extends TestCase
{
    public function testItIsAnOnlineGatewayInTheCoinTheOwnerPicks(): void
    {
        $driver = $this->service(TronChainDriver::class);
        $described = $driver->describe()->toArray();

        self::assertSame('tronchain', $described['key']);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['address' => 'text', 'coin' => 'choice', 'api_key' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertSame([Currency::USDT, Currency::TRX, Currency::USDT], [$driver->currency([]), $driver->currency(['coin' => 'TRX']), $driver->currency(['coin' => 'BTC'])]);
        self::assertSame([null, "\u{2068}TRX · TNXoiA…TXc32G\u{2069}"], [$driver->summary([]), $driver->summary(['address' => FakeTronGrid::WALLET, 'coin' => 'TRX', 'api_key' => FakeTronGrid::KEY])]);
    }

    public function testTheNotesSayWhatAnOwnerMustKnow(): void
    {
        $notes = implode("\n", $this->service(TronChainDriver::class)->describe()->toArray()['notes']);

        foreach (['خودتان یک پرداخت کوچک', 'برنمی‌گردد', 'جدا نصب شده', 'تا پایان همین دو روز خودش دنبال واریز می‌گردد', 'هش تراکنش را روی همین پرداخت ثبت می‌کنید', 'تا ۳ درصد کمتر', 'نرخ پایین‌تری برای آن در «نرخ ارز» نگه داشته شده باشد', 'نه آدرس واریز یک صرافی', "کمی \u{2068}TRX\u{2069}", 'هر دقیقه', 'دقیقا همان مبلغی', 'نه اینکه چه کسی', 'کمترین مبلغ برداشتی', '«نرخ ارز»', '۶۰ دقیقه'] as $said) {
            self::assertStringContainsString($said, $notes);
        }
    }

    public function testTheFormTakesAnAddressOfTheNetworkAlone(): void
    {
        $form = $this->service(TronChainDriver::class)->describe()->form;
        $nothing = static fn(Field $field): mixed => null;
        self::assertSame(['address' => FakeTronGrid::WALLET, 'coin' => 'USDT', 'api_key' => ''], $form->check(['address' => FakeTronGrid::WALLET . ' ', 'coin' => 'USDT'], $nothing));

        foreach (['', 'سلام', '0x55d398326f99059fF775485246999027B3197955', strtolower(FakeTronGrid::WALLET), substr(FakeTronGrid::WALLET, 0, -1) . 'H', TronNetwork::USDT] as $typed) {
            try {
                $form->check(['address' => $typed, 'coin' => 'USDT'], $nothing);
                self::fail("«{$typed}» is no wallet of TRON");
            } catch (ValidationException $e) {
                self::assertSame(['address'], array_keys($e->errors()), $typed);
                if ($typed !== '') {
                    self::assertStringContainsString('یکی از حرف‌ها یا رقم‌هایش اشتباه است', implode(' ', $e->errors()['address']), 'one of the right length says more than its length');
                }
            }
        }
    }

    #[DataProvider('addresses')]
    public function testAnAddressIsReadToItsBytes(string $address, ?string $hex): void
    {
        self::assertSame($hex, TronAddress::hex($address));
    }

    /** @return iterable<string, array{string, string|null}> The live network's, as its lists and its nodes write them */
    public static function addresses(): iterable
    {
        yield 'USDT' => [TronNetwork::USDT, '41a614f803b6fd780986a42c78ec9c7f77e6ded13c'];
        yield 'a wallet' => [FakeTronGrid::WALLET, '4189cbcb2372e1c2fbc00f24895a406a0c722c89f3'];
        yield 'a sender' => [FakeTronGrid::SENDER, '412a68baf67f1c497d9a4a609276a90dcd6ea77444'];
        yield 'one letter off' => ['TNXoiAJ3dct8Fjg4M9fkLFh9S2v9TXc32H', null];
        yield 'two swapped' => ['TNXoiAJ3dct8Fjg4M9fkLFh9S2v9TXc3G2', null];
        yield 'a letter base58 has not' => ['TNXoiAJ3dct8Fjg4M9fkLFh9S2v9TXc30G', null];
        yield 'a line break after it' => [FakeTronGrid::WALLET . "\n", null];
        yield 'too large a number' => ['T' . str_repeat('z', 33), null];
        yield 'nothing' => ['', null];
    }

    public function testAmountsAreDigitsWhateverTheirSize(): void
    {
        self::assertSame(['10000000', '10000000000000000000', '0'], [Units::of('10.00', 6), Units::of('10', 18), Units::of('0', 6)]);
        self::assertSame(['48170676.589111', '2.665154039503270726', '10'], [Units::written('48170676589111', 6), Units::written('2665154039503270726', 18), Units::written('10000000', 6)]);
        self::assertSame(['48170676589111', '2665154039503270726', '0'], [Units::ofHex('00000000000000000000000000000000000000000000000000002bcf9c111237'), Units::ofHex(str_pad('24fc877a744a3346', 64, '0', STR_PAD_LEFT)), Units::ofHex(str_repeat('0', 64))]);
        self::assertSame([null, null, null, null], [Units::ofHex('0x12'), Units::ofHex(''), Units::ofHex(null), Units::ofHex(str_repeat('f', 65))]);
        self::assertSame(['7', '7', null, null, null, null], [Units::read(7), Units::read('007'), Units::read(7.0), Units::read('7.5'), Units::read(-7), Units::read(null)]);
        self::assertSame([true, true, false], [Units::atLeast('10000000000000000001', '10000000000000000000'), Units::atLeast('5', '5'), Units::atLeast('9', '10')]);
    }

    public function testATransferPaysOnlyWithinItsPaymentsTime(): void
    {
        $ask = new Ask('tron', Currency::USDT, FakeTronGrid::WALLET, '10000000', '10002300', null, 1000, 1500, 2000, 1000, 1500);
        $pays = static fn(string $units, int $at): bool => $ask->isPaidBy(new Transfer('a', $units, $at));

        self::assertSame([true, true, true], [$pays('10002300', 1000), $pays('10002300', 1500), $pays('10002300', 2000)]);
        self::assertSame([false, false, false, false], [$pays('10002300', 999), $pays('10002300', 2001), $pays('10002299', 1500), $pays('10002301', 1500)]);
        self::assertEquals($ask, Ask::of((new Payment())->forceFill(['invoice' => $ask->details()])));
        self::assertNull(Ask::of((new Payment())->forceFill(['invoice' => ['units' => 'ten'] + $ask->details()])));
    }

    public function testNothingIsOpenedWithoutAnAddressOrAnAmountOfItsCoin(): void
    {
        $this->outgoingFake(FakeTronGrid::class);
        $driver = $this->service(TronChainDriver::class);
        $request = new OnlineRequest('amo-1-abc', 1_000_000, 'https://shop.example/cb', 'سفارش', currency: Currency::USDT, currencyAmount: '10.00', currencyRate: '100000');
        foreach ([[[], 'has no wallet address'], [['address' => FakeTronGrid::WALLET, 'coin' => 'TRX'], 'has no TRX amount to ask']] as [$settings, $said]) {
            $gateway = $driver->gateway($settings);
            self::assertInstanceOf(OnlineGateway::class, $gateway);
            try {
                $gateway->open(new Payment(), $request);
                self::fail($said);
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString($said, $e->detail);
            }
        }
        self::assertSame([], $this->outgoingFake(FakeTronGrid::class)->calls);
    }
}
