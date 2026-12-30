<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Payments\Drivers\Chain\Ton\TonAddress;
use App\Modules\Payments\Drivers\Chain\Ton\TonCell;
use App\Modules\Payments\Drivers\Chain\Ton\TonChainDriver;
use App\Modules\Payments\Drivers\Chain\Ton\TonHash;
use App\Modules\Payments\Drivers\Chain\Ton\TonNetwork;
use App\Modules\Rates\Enums\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeToncenter;
use Tests\TestCase;

/**
 * The TON driver: an online gateway of a wallet's address, a coin and an optional key, its form's refusals and its line;
 * and the readers of an address, a hash and a cell, on the live network's own.
 */
final class TonChainDriverTest extends TestCase
{
    /** A live transaction's hash as toncenter writes it, and in hex. */
    private const HASH = '9rjJyQECje1bVBUxtUFfVefL/TdDw6UIUriDl1I+yr0=';
    private const HASH_HEX = 'f6b8c9c901028ded5b541531b5415f55e7cbfd3743c3a50852b88397523ecabd';

    public function testItIsAnOnlineGatewayInTheCoinTheOwnerPicks(): void
    {
        $driver = $this->service(TonChainDriver::class);
        $described = $driver->describe()->toArray();

        self::assertSame('tonchain', $described['key']);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['address' => 'text', 'coin' => 'choice', 'api_key' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertSame([Currency::USDT, Currency::TON, Currency::USDT], [$driver->currency([]), $driver->currency(['coin' => 'TON']), $driver->currency(['coin' => 'TRX'])]);
        self::assertSame([null, "\u{2068}USDT · UQCZZc…Z2bT-w\u{2069}"], [$driver->summary([]), $driver->summary(['address' => FakeToncenter::WALLET, 'coin' => 'USDT', 'api_key' => FakeToncenter::KEY])]);
    }

    public function testTheNotesSayWhatAnOwnerMustKnow(): void
    {
        $described = $this->service(TonChainDriver::class)->describe()->toArray();
        $notes = implode("\n", $described['notes']);
        foreach ([$described['description'], $notes] as $text) {
            self::assertStringContainsString("گرام (\u{2068}GRAM\u{2069})", $text);
            self::assertStringContainsString('همان تون‌کوین سابق', $text, 'the name it had, for who knows it by that');
        }

        foreach (['نه آدرس واریز یک صرافی', "کمی \u{2068}GRAM\u{2069}", 'هر دقیقه', 'خودتان یک پرداخت کوچک', 'کامنتی را که نشان داده می‌شود', 'دقیقا همان مبلغ', 'نه اینکه چه کسی', 'کمترین مبلغ برداشتی', '«نرخ ارز»', '۶۰ دقیقه', 'یک‌جا بفرستد، بدون واریز آزمایشی', 'جدا نصب شده', 'تا پایان همین دو روز خودش دنبال واریز می‌گردد', 'هش تراکنش را روی همین پرداخت ثبت می‌کنید', 'تا ۳ درصد کمتر', 'نرخ پایین‌تری برای آن در «نرخ ارز» نگه داشته شده باشد'] as $said) {
            self::assertStringContainsString($said, $notes);
        }
    }

    public function testTheFormTakesAWalletOfTheNetworkAloneAndKeepsItInOneForm(): void
    {
        $form = $this->service(TonChainDriver::class)->describe()->form;
        $nothing = static fn(Field $field): mixed => null;
        foreach ([FakeToncenter::WALLET, ' ' . FakeToncenter::WALLET_BOUNCEABLE . "\n", strtr(FakeToncenter::WALLET_BOUNCEABLE, '-_', '+/')] as $typed) {
            self::assertSame(['address' => FakeToncenter::WALLET, 'coin' => 'TON', 'api_key' => ''], $form->check(['address' => $typed, 'coin' => 'TON'], $nothing));
        }

        $refused = [
            'nothing' => '',
            'words' => 'سلام',
            'a domain' => 'shop.ton',
            'one letter off' => substr(FakeToncenter::WALLET, 0, -1) . 'x',
            'small letters' => strtolower(FakeToncenter::WALLET),
            'the raw form' => (string) TonAddress::raw(FakeToncenter::WALLET),
            'the test network' => '0QCZZcZoXzNTcvwf_iyrQkg5e1pegA5FYmruyC7NAkZ2bYQ6',
            'the test network, bounceable' => 'kQCZZcZoXzNTcvwf_iyrQkg5e1pegA5FYmruyC7NAkZ2bdn_',
            'the masterchain' => 'Uf-ZZcZoXzNTcvwf_iyrQkg5e1pegA5FYmruyC7NAkZ2bcD4',
            'USDT itself' => TonNetwork::USDT_FRIENDLY,
            'another network' => 'TNXoiAJ3dct8Fjg4M9fkLFh9S2v9TXc32G',
        ];
        foreach ($refused as $what => $typed) {
            try {
                $form->check(['address' => $typed, 'coin' => 'USDT'], $nothing);
                self::fail("{$what} is no wallet of TON");
            } catch (ValidationException $e) {
                self::assertSame(['address'], array_keys($e->errors()), $what);
            }
        }
    }

    /** USDT's master, in the four forms toncenter reads as one. */
    #[DataProvider('masters')]
    public function testAnAddressIsOneWhateverItsForm(string $address): void
    {
        self::assertSame(TonNetwork::USDT, TonAddress::raw($address));
    }

    /** @return iterable<string, array{string}> */
    public static function masters(): iterable
    {
        yield 'bounceable' => [TonNetwork::USDT_FRIENDLY];
        yield 'bounceable, plain base64' => ['EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id/sDs'];
        yield 'not bounceable' => ['UQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_p0p'];
        yield 'not bounceable, plain base64' => ['UQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id/p0p'];
        yield 'raw, in small letters' => ['0:b113a994b5024a16719f69139328eb759596c38a25f59028b146fecdc3621dfe'];
    }

    public function testWhatIsNoAddressIsNone(): void
    {
        foreach ([null, 7, '', '0:b113', '1:' . str_repeat('A', 64), 'UQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id/p0q', FakeToncenter::WALLET . "\n", str_repeat('A', 48)] as $nothing) {
            self::assertNull(TonAddress::raw($nothing));
        }
    }

    #[DataProvider('hashes')]
    public function testAPastedHashIsReadWhateverItsForm(string $pasted, ?string $hex): void
    {
        self::assertSame($hex, TonHash::pasted($pasted));
        self::assertSame($hex, $hex === null ? null : TonHash::pasted($hex), 'read twice');
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function hashes(): iterable
    {
        yield 'hex' => [self::HASH_HEX, self::HASH_HEX];
        yield 'hex in capitals, 0x before it' => [' 0x' . strtoupper(self::HASH_HEX) . "\n", self::HASH_HEX];
        yield 'base64' => [self::HASH, self::HASH_HEX];
        yield 'base64url' => [rtrim(strtr(self::HASH, '+/', '-_'), '='), self::HASH_HEX];
        yield 'Tonviewer' => ['https://tonviewer.com/transaction/' . self::HASH_HEX, self::HASH_HEX];
        yield 'Tonscan, base64 with its slash' => ['https://tonscan.org/tx/' . self::HASH . '?lang=fa#top', self::HASH_HEX];
        yield 'Tonscan, base64 encoded' => ['https://tonscan.org/tx/' . rawurlencode(self::HASH) . '/', self::HASH_HEX];
        yield 'ton.cx' => ['https://ton.cx/tx/126397901000007:' . self::HASH . ':' . FakeToncenter::WALLET, self::HASH_HEX];
        yield 'the old explorer' => ['https://explorer.toncoin.org/transaction?account=' . FakeToncenter::WALLET . '&lt=126397901000007&hash=' . self::HASH_HEX, self::HASH_HEX];
        yield 'shared with words' => ['انتقال من: https://tonviewer.com/transaction/' . self::HASH_HEX . ' انجام شد', self::HASH_HEX];
        yield 'the same twice, in two forms' => ['https://tonviewer.com/transaction/' . self::HASH_HEX . ' https://tonscan.org/tx/' . self::HASH, self::HASH_HEX];
        yield 'two links' => ['https://tonviewer.com/transaction/' . self::HASH_HEX . "\nhttps://tonviewer.com/transaction/" . str_repeat('a', 64), null];
        yield 'a link and another hash' => ['https://tonviewer.com/transaction/' . self::HASH_HEX . ' ' . str_repeat('a', 64), null];
        yield 'nothing' => ['', null];
        yield 'an address' => [FakeToncenter::WALLET, null];
        yield 'an address, raw' => [TonNetwork::USDT, null];
        yield 'an address\'s page' => ['https://tonviewer.com/' . FakeToncenter::WALLET, null];
        yield 'a digit short' => [substr(self::HASH_HEX, 1), null];
        yield 'words' => ['واریز کردم', null];
    }

    public function testACellOfAnAddressIsReadBackAndNothingElseIs(): void
    {
        $cell = TonCell::ofAddress(TonNetwork::USDT);
        self::assertSame('b5ee9c72010101010024000043801622753296a04942ce33ed227265', substr(bin2hex((string) base64_decode($cell, true)), 0, 56), 'the bytes toncenter took');
        self::assertSame(TonNetwork::USDT, TonCell::address($cell));

        $bytes = (string) base64_decode($cell, true);
        foreach ([null, '', 'te6cck', base64_encode(substr($bytes, 0, -1)), base64_encode(substr($bytes, 0, 12)), base64_encode("\0" . $bytes), base64_encode(substr_replace($bytes, "\x02", 7, 1)), base64_encode(substr_replace($bytes, "\xA0", 13, 1))] as $nothing) {
            self::assertNull(TonCell::address($nothing));
        }
    }
}
