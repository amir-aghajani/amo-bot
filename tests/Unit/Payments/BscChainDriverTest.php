<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\Form;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Drivers\Chain\Bsc\BscAddress;
use App\Modules\Payments\Drivers\Chain\Bsc\BscChainDriver;
use App\Modules\Payments\Drivers\Chain\Bsc\BscNetwork;
use App\Modules\Payments\Drivers\Chain\Bsc\Keccak;
use App\Modules\Payments\Drivers\Chain\Bsc\WithoutNode;
use App\Modules\Payments\Drivers\Chain\Units;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\FakeBscNodes;
use Tests\TestCase;

/**
 * The BNB Smart Chain driver: an online gateway of a wallet's address and, optionally, a node of the owner's own, its
 * form's refusals and its line; and the readers of an address, of a transaction's hash and of amounts of 18 decimals.
 */
final class BscChainDriverTest extends TestCase
{
    public function testItIsAnOnlineGatewayInTetherAlone(): void
    {
        $driver = $this->service(BscChainDriver::class);
        $described = $driver->describe()->toArray();

        self::assertSame('bscchain', $described['key']);
        self::assertEquals((object) ['kind' => 'online', 'builtin' => false], $described['traits']);
        self::assertSame(['address' => 'text', 'node_url' => 'secret'], array_column($described['fields'], 'type', 'name'));
        self::assertSame([Currency::USDT, Currency::USDT], [$driver->currency([]), $driver->currency(['coin' => 'TRX'])]);
        self::assertSame([null, "\u{2068}USDT · 0x5aae…1beaed\u{2069}"], [$driver->summary([]), $driver->summary(['address' => FakeBscNodes::WALLET, 'node_url' => FakeBscNodes::NODE])]);
    }

    public function testTheNotesSayWhatAnOwnerMustKnow(): void
    {
        $notes = implode("\n", $this->service(BscChainDriver::class)->describe()->toArray()['notes']);

        foreach (['خودتان یک پرداخت کوچک', 'نه آدرس واریز یک صرافی', "کمی \u{2068}BNB\u{2069}", 'هر دقیقه', 'بیش از یک ساعت', 'دقیقا همان مبلغی', 'نه اینکه چه کسی', 'معمولا ۵ تتر', 'شبکه دیگری', '«نرخ ارز»', '۶۰ دقیقه', 'جدا نصب شده', 'تا پایان همین دو روز خودش دنبال واریز می‌گردد', 'هش تراکنش را روی همین پرداخت ثبت می‌کنید', 'تا ۳ درصد کمتر', 'نرخ پایین‌تری برای آن در «نرخ ارز» نگه داشته شده باشد'] as $said) {
            self::assertStringContainsString($said, $notes);
        }
    }

    /** An agent's form refuses a node as a field does: beside whatever else is refused, each under its field. */
    public function testANodeSentToAnAgentsFormIsRefusedBesideTheOtherFields(): void
    {
        $form = new Form('test', [new WithoutNode(new Text('address', 'address', '', label: 'آدرس', max: 128), 'node_url'), new Text('other', 'other', '', label: 'دیگر', max: 5, required: true)]);
        try {
            $form->check(['address' => FakeBscNodes::WALLET, 'node_url' => FakeBscNodes::NODE, 'other' => ''], static fn(Field $field): mixed => null);
            self::fail('kept');
        } catch (ValidationException $e) {
            self::assertSame(['address', 'other'], array_keys($e->errors()));
            self::assertSame([WithoutNode::REFUSED], $e->errors()['address']);
        }
    }

    public function testTheNodesHintSaysWhatItIsTrustedWithAndThatItIsNotTried(): void
    {
        $hint = array_column($this->service(BscChainDriver::class)->describe()->toArray()['fields'], 'hint', 'name')['node_url'] ?? '';

        foreach (['به آن اعتماد دارید', "هر وقت نودهای خود \u{2068}BNB Chain\u{2069} جواب ندهند، فروشگاه فقط با حرف همین نود پرداخت را تایید می‌کند", 'هنگام ذخیره امتحان نمی‌شود', 'هیچ مشتری‌ای نمی‌تواند', 'یک واریز کوچک'] as $said) {
            self::assertStringContainsString($said, $hint);
        }
    }

    public function testTheFormTakesAWalletAndANodeOverHttps(): void
    {
        $form = $this->service(BscChainDriver::class)->describe()->form;
        $nothing = static fn(Field $field): mixed => null;
        self::assertSame(['address' => FakeBscNodes::WALLET, 'node_url' => ''], $form->check(['address' => ' ' . FakeBscNodes::TYPED . ' '], $nothing), 'kept in one spelling');
        foreach ([FakeBscNodes::NODE, 'https://node.example', 'https://node.example:8545/', 'https://node.example:1', 'https://node.example:65535/key','https://lb.node.example/ogrpc?network=bsc&dkey=Ab_c-1', 'https://node.example?key=1'] as $node) {
            self::assertSame($node, $form->check(['address' => FakeBscNodes::WALLET, 'node_url' => $node], $nothing)['node_url']);
        }

        $refused = static function (array $typed) use ($form, $nothing): array {
            try {
                $form->check($typed, $nothing);
            } catch (ValidationException $e) {
                return array_keys($e->errors());
            }

            return [];
        };
        foreach (['', 'سلام', 'TNXoiAJ3dct8Fjg4M9fkLFh9S2v9TXc32G', substr(FakeBscNodes::WALLET, 2), BscNetwork::USDT, '0x55d398326f99059fF775485246999027B3197955', '0x' . str_repeat('0', 40)] as $address) {
            self::assertSame(['address'], $refused(['address' => $address]), $address);
        }
        foreach (['http://node.example/v1/key', 'node.example', 'https://', 'https://user:pass@node.example/', 'https://node.example/#key', 'https://node.example/a b', 'https://node.example/کلید', 'https://node.example:0/', 'https://node.example:65536/key', 'https://node.example:99999/key', 'https://node.example:123456'] as $node) {
            self::assertSame(['node_url'], $refused(['address' => FakeBscNodes::WALLET, 'node_url' => $node]), $node);
        }
    }

    #[DataProvider('addresses')]
    public function testAnAddressIsReadInOneSpelling(string $typed, ?string $kept): void
    {
        self::assertSame($kept, BscAddress::read($typed));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function addresses(): iterable
    {
        yield 'with its checksum' => [FakeBscNodes::TYPED, FakeBscNodes::WALLET];
        yield 'USDT, with its' => ['0x55d398326f99059fF775485246999027B3197955', BscNetwork::USDT];
        // The examples of EIP-55 itself.
        foreach (['0xfB6916095ca1df60bB79Ce92cE3Ea74c37c5d359', '0xdbF03B407c01E7cD3CBea99509d93f8DDDC8C6FB', '0xD1220A0cf47c7B9Be7A2E6BA89F429762e7b9aDb'] as $address) {
            yield $address => [$address, strtolower($address)];
        }
        yield 'in small letters' => [FakeBscNodes::WALLET, FakeBscNodes::WALLET];
        yield 'in capitals' => ['0x' . strtoupper(substr(FakeBscNodes::WALLET, 2)), FakeBscNodes::WALLET];
        yield 'a digit short' => [substr(FakeBscNodes::WALLET, 0, -1), null];
        yield 'a digit more' => [FakeBscNodes::WALLET . 'a', null];
        yield 'no hex digit' => ['0x5aaeb6053f3e94c9b9a09f33669435e7ef1beaeg', null];
        yield 'a line break after it' => [FakeBscNodes::WALLET . "\n", null];
        yield 'nothing' => ['', null];
    }

    /** A mistyped digit changes the case of others; the owner sees an address of the right shape, and is told what is wrong. */
    public function testAMistypedAddressIsToldByItsCase(): void
    {
        $mistyped = '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAee';
        self::assertNull(BscAddress::read($mistyped));

        try {
            $this->service(BscChainDriver::class)->describe()->form->check(['address' => $mistyped], static fn(Field $field): mixed => null);
            self::fail('taken');
        } catch (ValidationException $e) {
            self::assertStringContainsString('احتمالا یکی از حرف‌ها یا رقم‌هایش اشتباه است', $e->errors()['address'][0] ?? '');
        }
    }

    /** The function Ethereum uses, not SHA3-256: by known hashes, and by OpenSSL's wherever it has one. */
    public function testKeccakIsTheChainsOwn(): void
    {
        self::assertSame('c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470', Keccak::hash(''));
        self::assertSame('ddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', Keccak::hash('Transfer(address,address,uint256)'));

        // Silenced: an algorithm OpenSSL does not have is a warning beside the false.
        if (@openssl_digest('', 'KECCAK-256') !== false) {
            // Around each edge of the 136 bytes taken in at a time.
            foreach ([1, 7, 8, 40, 134, 135, 136, 137, 271, 272, 273, 1000] as $length) {
                $text = substr(str_repeat(hash('sha512', (string) $length, true), 16), 0, $length);
                self::assertSame(openssl_digest($text, 'KECCAK-256'), Keccak::hash($text), "{$length} bytes");
            }
        }
    }

    public function testAHashIsReadOutOfWhatWasPasted(): void
    {
        $network = self::network();
        $digits = str_repeat('0123456789abcdef', 4);
        foreach ([$digits, "0x{$digits}", '0x' . strtoupper($digits), " 0x{$digits}\n", "https://bscscan.com/tx/0x{$digits}#eventlog", "0x{$digits} https://bscscan.com/tx/0x{$digits}"] as $pasted) {
            self::assertSame("0x{$digits}", $network->transaction($pasted), $pasted);
        }
        foreach (['', 'سلام', FakeBscNodes::WALLET, substr($digits, 1), "{$digits}a", "{$digits} " . strrev($digits)] as $pasted) {
            self::assertNull($network->transaction($pasted), $pasted);
        }
    }

    public function testAnAmountPastPhpsIntegersKeepsEveryUnit(): void
    {
        self::assertSame(['10002300000000000000', '1000000000000000000000000'], [Units::of('10.0023', 18), Units::of('1000000.00', 18)]);
        self::assertSame(['10.0023', '2.665154039503270726'], [Units::written('10002300000000000000', 18), Units::written('2665154039503270726', 18)]);
        // 10 USDT is past PHP's integers, where hexdec() gives a float.
        self::assertSame(['10000000000000000000', '10000000000000000001'], [Units::ofHex(str_pad('8ac7230489e80000', 64, '0', STR_PAD_LEFT)), Units::ofHex(str_pad('8ac7230489e80001', 64, '0', STR_PAD_LEFT))]);
        self::assertSame([18, null, null], [self::network()->decimals(Currency::USDT), self::network()->decimals(Currency::TRX), self::network()->decimals(Currency::USD)]);
    }

    private static function network(): BscNetwork
    {
        return new BscNetwork('', new Client(), new NullLogger());
    }

    public function testNothingIsOpenedWithoutAnAddressOrAnAmountInTether(): void
    {
        $nodes = $this->outgoingFake(FakeBscNodes::class);
        $driver = $this->service(BscChainDriver::class);
        $request = static fn(Currency $currency): OnlineRequest => new OnlineRequest('amo-1-abc', 1_000_000, 'https://shop.example/cb', 'سفارش', currency: $currency, currencyAmount: '10.00', currencyRate: '100000');
        foreach ([[[], Currency::USDT, 'has no wallet address'], [['address' => FakeBscNodes::WALLET], Currency::USD, 'has no USDT amount to ask']] as [$settings, $currency, $said]) {
            $gateway = $driver->gateway($settings);
            self::assertInstanceOf(OnlineGateway::class, $gateway);
            try {
                $gateway->open(new Payment(), $request($currency));
                self::fail($said);
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString($said, $e->detail);
            }
        }
        self::assertSame([], $nodes->calls);
    }
}
