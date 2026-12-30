<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Drivers\Descriptor;
use App\Core\Drivers\Registry;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\Form;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Drivers\Aban\AbanGateway;
use App\Modules\Payments\Drivers\AqayePardakht\AqayePardakhtGateway;
use App\Modules\Payments\Drivers\AtlasPay\AtlasPayGateway;
use App\Modules\Payments\Drivers\BitPayIr\BitPayIrGateway;
use App\Modules\Payments\Drivers\Bluepal\BluepalGateway;
use App\Modules\Payments\Drivers\Chain\Bsc\BscChainDriver;
use App\Modules\Payments\Drivers\Chain\Ton\TonChainDriver;
use App\Modules\Payments\Drivers\Chain\Tron\TronChainDriver;
use App\Modules\Payments\Drivers\CoinPayments\CoinPaymentsGateway;
use App\Modules\Payments\Drivers\CryptoPay\CryptoPayGateway;
use App\Modules\Payments\Drivers\CubePay\CubePayGateway;
use App\Modules\Payments\Drivers\InToman;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\Drivers\NextPay\NextPayGateway;
use App\Modules\Payments\Drivers\NowPayments\NowPaymentsGateway;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Drivers\OxaPay\OxaPayGateway;
use App\Modules\Payments\Drivers\PayPing\PayPingGateway;
use App\Modules\Payments\Drivers\PayStar\PayStarGateway;
use App\Modules\Payments\Drivers\Rialit\RialitGateway;
use App\Modules\Payments\Drivers\Rikhtam\RikhtamGateway;
use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\Drivers\Vandar\VandarGateway;
use App\Modules\Payments\Drivers\Variza\VarizaGateway;
use App\Modules\Payments\Drivers\Wallet\WalletGateway;
use App\Modules\Payments\Drivers\Zarinpal\ZarinpalGateway;
use App\Modules\Payments\Drivers\Zibal\ZibalGateway;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\BuiltinMethodException;
use App\Modules\Payments\Exceptions\MethodInUseException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\MethodAccess;
use App\Modules\Payments\Services\PaymentCards;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Rates\Services\ExchangeRates;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeAban;
use Tests\Support\FakeAqayePardakht;
use Tests\Support\FakeAtlasPay;
use Tests\Support\FakeBitPayIr;
use Tests\Support\FakeBluepal;
use Tests\Support\FakeBscNodes;
use Tests\Support\FakeCoinPayments;
use Tests\Support\FakeCryptoPay;
use Tests\Support\FakeCubePay;
use Tests\Support\FakeNextPay;
use Tests\Support\FakeNowPayments;
use Tests\Support\FakeOxaPay;
use Tests\Support\FakePayPing;
use Tests\Support\FakePayStar;
use Tests\Support\FakeRialit;
use Tests\Support\FakeRikhtam;
use Tests\Support\FakeToncenter;
use Tests\Support\FakeTronGrid;
use Tests\Support\FakeVandar;
use Tests\Support\FakeVariza;
use Tests\Support\FakeZarinpal;
use Tests\Support\FakeZibal;

/**
 * The payment methods screen: the built-in wallet row, card methods added from the driver picker with their cards (each
 * number normalised and checked, a card paid to kept), a CubePay method's token kept encrypted, the amounts a method is
 * offered for, ordering, the strict switch, deletion only without payments, and what the checkout offers.
 */
final class AdminPaymentMethodsApiTest extends HttpTestCase
{
    private const CARD = '6037997700001119';
    private const CARD_2 = '5892101012345670';
    private const CARD_3 = '6104337812345674';

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testTheShopStartsWithTheWalletAndOffersTheDriversToAddFrom(): void
    {
        $response = $this->get('/api/admin/payment-methods');

        self::assertSame(200, $response->getStatusCode());
        $methods = $this->decode($response)['methods'];
        self::assertCount(1, $methods);
        self::assertSame([WalletGateway::key(), WalletGateway::label(), true, true, 'instant', null, null], [$methods[0]['driver'], $methods[0]['label'], $methods[0]['builtin'], $methods[0]['enabled'], $methods[0]['kind'], $methods[0]['min_amount'], $methods[0]['max_amount']]);

        $drivers = array_column($this->decode($this->get('/api/admin/payment-methods/drivers'))['drivers'], null, 'key');
        self::assertSame([WalletGateway::key(), ManualGateway::key(), CubePayGateway::key(), ZarinpalGateway::key(), AtlasPayGateway::key(), AbanGateway::key(), AqayePardakhtGateway::key(), VarizaGateway::key(), BluepalGateway::key(), RialitGateway::key(), RikhtamGateway::key(), NowPaymentsGateway::key(), NextPayGateway::key(), VandarGateway::key(), PayPingGateway::key(), BitPayIrGateway::key(), ZibalGateway::key(), CryptoPayGateway::key(), PayStarGateway::key(), OxaPayGateway::key(), CoinPaymentsGateway::key(), StarsGateway::key(), TronChainDriver::KEY, BscChainDriver::KEY, TonChainDriver::KEY], array_keys($drivers), 'in the order they are registered');
        self::assertSame([WalletGateway::label(), [], ['kind' => 'instant', 'builtin' => true]], [$drivers['wallet']['label'], $drivers['wallet']['fields'], $drivers['wallet']['traits']], 'the wallet: nothing to set');
        self::assertSame(['کارت به کارت', ['kind' => 'manual', 'builtin' => false]], [$drivers['manual']['label'], $drivers['manual']['traits']]);
        self::assertSame(['instructions', 'auto_approve_after'], array_column($drivers['manual']['fields'], 'name'), "a card method's settings are its driver's form; its cards a list of their own");
    }

    public function testAddingACardMethodChecksEveryCardAndNormalisesIt(): void
    {
        $response = $this->postJson('/api/admin/payment-methods', ['driver' => 'manual', 'label' => '', 'cards' => []]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['label' => ['نامی بنویسید که مشتری هنگام پرداخت می‌بیند؛ مثلا «کارت به کارت (ملت)».'], 'cards' => ['دست‌کم یک کارت وارد کنید.']], $this->decode($response)['errors'], 'the label and the cards at once');

        $response = $this->postJson('/api/admin/payment-methods', ['driver' => 'manual', 'label' => 'کارت', 'cards' => [
            ['number' => '6037-9977-0000-1111', 'holder' => ''],
            ['number' => '', 'holder' => str_repeat('ن', 101), 'bank' => str_repeat('ب', 61), 'daily_cap' => 'زیاد'],
            ['number' => self::CARD, 'holder' => 'AmoBot'],
            ['number' => '6037 9977 0000 1119', 'holder' => 'AmoBot'],
        ]]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'کارت ۱: شماره کارت باید 16 رقم و معتبر باشد.',
            'کارت ۱: نام صاحب کارت را بنویسید.',
            'کارت ۲: شماره کارت را وارد کنید.',
            'کارت ۲: ' . Validation::tooLong('نام صاحب کارت', 100),
            'کارت ۲: ' . Validation::tooLong('نام بانک', 60),
            'کارت ۲: سقف روزانه را به تومان و بدون اعشار بنویسید؛ خالی یعنی بدون سقف.',
            'کارت ۴: این شماره کارت دو بار آمده است.',
        ], $this->decode($response)['errors']['cards'], 'every card refused at once, each by its place — a number that fails its check digit, a number twice');

        $response = $this->unchecked()->postJson('/api/admin/payment-methods', ['driver' => 'manual', 'label' => str_repeat('ک', 61), 'instructions' => str_repeat('ت', 1001), 'enabled' => 'maybe', 'cards' => 'none']);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'label' => [Validation::tooLong('نام', 60)],
            'enabled' => [Validation::NOT_A_SWITCH],
            'instructions' => [Validation::tooLong('توضیحات', 1000)],
            'cards' => ['کارت‌های این روش را به صورت فهرست بفرستید.'],
        ], $this->decode($response)['errors'], 'words past their length, a switch that is no switch, cards that are no list');

        $response = $this->postJson('/api/admin/payment-methods', [
            'driver' => 'manual',
            'label' => ' کارت به کارت (ملت) ',
            'instructions' => 'بعد از واریز، عکس رسید را بفرستید.',
            'cards' => [
                ['number' => '۶۰۳۷-۹۹۷۷-۰۰۰۰-۱۱۱۹', 'holder' => ' سارا احمدی ', 'bank' => 'ملت', 'daily_cap' => '۵۰٬۰۰۰٬۰۰۰'],
                ['number' => self::CARD_2, 'holder' => 'AmoBot', 'enabled' => false, 'daily_cap' => ''],
            ],
        ]);

        self::assertSame(201, $response->getStatusCode());
        $method = $this->decode($response)['method'];
        self::assertSame(['کارت به کارت (ملت)', 'manual', 'کارت به کارت', true, 0], [$method['label'], $method['driver'], $method['driver_label'], $method['enabled'], $method['config']['auto_approve_after']], 'enabled, reviewed by hand unless a window is set');
        self::assertSame((int) PaymentMethod::query()->max('sort'), $method['sort'], 'last in checkout order');
        self::assertSame(
            [[self::CARD, 'سارا احمدی', 'ملت', true, '50000000.00', '0.00', 0], [self::CARD_2, 'AmoBot', null, false, null, '0.00', 0]],
            array_map(static fn(array $card): array => [$card['number'], $card['holder'], $card['bank'], $card['enabled'], $card['daily_cap'], $card['today'], $card['payments']], $method['cards']),
            'Persian digits and dashes normalised away, in the order sent; a card left without a switch is on, a blank cap none',
        );
        self::assertSame(['instructions' => 'بعد از واریز، عکس رسید را بفرستید.', 'auto_approve_after' => 0], $method['config'], 'the cards are no setting of the method');
        self::assertNull($method['summary'], 'its cards are listed instead');
    }

    public function testTheReviewWindowIsMinutesWithinAWeek(): void
    {
        $card = ['driver' => 'manual', 'label' => 'کارت', 'cards' => [['number' => self::CARD, 'holder' => 'AmoBot']]];

        $response = $this->postJson('/api/admin/payment-methods', $card + ['auto_approve_after' => '۳۰']);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame(30, $this->decode($response)['method']['config']['auto_approve_after']);

        $response = $this->postJson('/api/admin/payment-methods', $card + ['auto_approve_after' => '']);
        self::assertSame(0, $this->decode($response)['method']['config']['auto_approve_after'], 'blank: by hand');

        foreach (['-5', 'abc', '20000'] as $bad) {
            $response = $this->postJson('/api/admin/payment-methods', $card + ['auto_approve_after' => $bad]);
            self::assertSame(422, $response->getStatusCode(), $bad);
            self::assertSame(['auto_approve_after'], array_keys($this->decode($response)['errors']), $bad);
        }
    }

    public function testACardMethodKeptBeforeTheReviewWindowExistedReadsAsReviewedByHand(): void
    {
        $method = $this->cardMethod();
        // Its config as an earlier release stored it: the note — no review window yet.
        $method->forceFill(['config' => ['instructions' => '']])->save();

        // Every answer is held to the description, whose card settings are closed and complete: the window is there.
        $listed = array_column($this->decode($this->get('/api/admin/payment-methods'))['methods'], 'config', 'id');
        self::assertSame(['instructions' => '', 'auto_approve_after' => 0], $listed[$method->id]);
        self::assertSame(0, ManualGateway::reviewWindow($method->refresh()), 'what the review task reads: by hand');
    }

    public function testSeveralMethodsAreInCheckoutOrder(): void
    {
        $mellat = $this->addMethod('کارت به کارت (ملت)', self::CARD);
        $melli = $this->addMethod('کارت به کارت (ملی)', self::CARD_2);

        $labels = static fn(array $methods): array => array_column($methods, 'label');
        self::assertSame([WalletGateway::label(), 'کارت به کارت (ملت)', 'کارت به کارت (ملی)'], $labels($this->decode($this->get('/api/admin/payment-methods'))['methods']));

        $response = $this->postJson('/api/admin/payment-methods/reorder', ['ids' => [$melli, $mellat]]);
        self::assertSame(['کارت به کارت (ملی)', 'کارت به کارت (ملت)', WalletGateway::label()], $labels($this->decode($response)['methods']), 'rows left out follow the listed ones');

        $offered = fn(OrderType $type): array => array_map(static fn(PaymentMethod $m): string => $m->label, $this->service(PaymentMethods::class)->forOrder($type, null));
        self::assertSame(['کارت به کارت (ملی)', 'کارت به کارت (ملت)', WalletGateway::label()], $offered(OrderType::Purchase), 'what the bot offers, in that order');
        self::assertSame(['کارت به کارت (ملی)', 'کارت به کارت (ملت)'], $offered(OrderType::WalletTopUp), 'the wallet does not charge itself');
    }

    public function testEditingReplacesTheFormItsCardsInTheirOrderAndTheSwitchIsSeparate(): void
    {
        $id = $this->addMethod('کارت به کارت (ملت)', self::CARD);
        $first = PaymentCard::query()->where('payment_method_id', $id)->value('id');

        $response = $this->putJson("/api/admin/payment-methods/{$id}", ['label' => 'کارت ملت', 'instructions' => '', 'cards' => [
            ['number' => self::CARD_2, 'holder' => 'Reza', 'bank' => 'ملی'],
            ['id' => $first, 'number' => self::CARD, 'holder' => 'Sara', 'daily_cap' => 1_000_000, 'enabled' => false],
        ]]);
        self::assertSame(200, $response->getStatusCode());
        $method = $this->decode($response)['method'];
        self::assertSame('کارت ملت', $method['label']);
        self::assertSame([[self::CARD_2, 'Reza', true], [self::CARD, 'Sara', false]], array_map(static fn(array $card): array => [$card['number'], $card['holder'], $card['enabled']], $method['cards']), 'a new card first, the kept one after it, renamed and switched off');
        self::assertSame($first, $method['cards'][1]['id'], 'the kept card is the same row');
        self::assertSame('1000000.00', $method['cards'][1]['daily_cap']);

        foreach ([[], ['enabled' => 'maybe'], ['enabled' => null]] as $body) {
            $refused = $this->unchecked()->patchJson("/api/admin/payment-methods/{$id}", $body);
            self::assertSame(422, $refused->getStatusCode(), 'a switch is on or off — nothing else, and never read as off');
            self::assertSame(['enabled'], array_keys($this->decode($refused)['errors']));
        }
        self::assertTrue(PaymentMethod::query()->findOrFail($id)->enabled);

        $response = $this->patchJson("/api/admin/payment-methods/{$id}", ['enabled' => false]);
        $method = $this->decode($response)['method'];
        self::assertFalse($method['enabled']);
        self::assertCount(2, $method['cards'], 'the switch leaves the cards alone');
        self::assertSame([WalletGateway::label()], array_map(static fn(PaymentMethod $m): string => $m->label, $this->service(PaymentMethods::class)->forOrder(OrderType::Purchase, null)));

        $response = $this->putJson("/api/admin/payment-methods/{$id}", ['label' => 'کارت ملت', 'cards' => [['number' => '1234', 'holder' => 'AmoBot']]]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['cards'], array_keys($this->decode($response)['errors']));

        $other = $this->cardMethod('کارت دیگر', overrides: ['config' => ['card_number' => self::CARD_3]]);
        $response = $this->putJson("/api/admin/payment-methods/{$id}", ['cards' => [['id' => $other->cards()->value('id'), 'number' => self::CARD_3, 'holder' => 'AmoBot']]]);
        self::assertSame(['کارت ۱: این کارت در این روش نیست؛ صفحه را دوباره باز کنید.'], $this->decode($response)['errors']['cards'] ?? null, "another method's card is never taken over");
    }

    public function testACardIsKeptForCustomerGroupsAndEachRowNamesThem(): void
    {
        $method = $this->cardMethod();
        $card = $method->cards()->firstOrFail();
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('طلایی');
        $row = static fn(array $changes = []): array => $changes + ['id' => $card->id, 'number' => $card->number, 'holder' => $card->holder];
        $groups = fn($response): array => $this->decode($response)['method']['cards'][0]['groups'];

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row(['group_ids' => [$gold->id, $vip->id, $gold->id]])]]);
        self::assertSame([['id' => $vip->id, 'name' => 'VIP'], ['id' => $gold->id, 'name' => 'طلایی']], $groups($response), 'each once, in the groups\' order');
        self::assertSame($groups($response), $this->decode($this->get('/api/admin/payment-methods'))['methods'][1]['cards'][0]['groups']);

        self::assertCount(2, $groups($this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row(['holder' => 'Sara'])]])), 'left out: kept');
        self::assertSame([], $groups($this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row(['group_ids' => []])]])), 'empty: everyone');

        $response = $this->unchecked()->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row(['group_ids' => 'VIP']), ['number' => self::CARD_2, 'holder' => 'Reza', 'group_ids' => [$vip->id, 999]]]]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['کارت ۱: گروه‌های این کارت را به صورت فهرست بفرستید.', 'کارت ۲: یکی از گروه‌های این کارت پیدا نشد؛ صفحه را دوباره باز کنید.'], $this->decode($response)['errors']['cards']);
    }

    public function testACardPaidToKeepsItsNumberAndIsSwitchedOffNotDeleted(): void
    {
        $method = $this->cardMethod();
        $paid = $method->cards()->firstOrFail();
        $spare = $this->paymentCard($method, ['number' => self::CARD_2]);
        $this->cardPayment($this->topUpOrder($this->customer(), '120000.00'), $method, ['card_id' => $paid->id]);
        $row = static fn(PaymentCard $card, array $changes = []): array => $changes + ['id' => $card->id, 'number' => $card->number, 'holder' => $card->holder];

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row($paid, ['number' => self::CARD_3])]]);
        self::assertSame([
            'کارت ۱: با این کارت پرداخت شده و شماره‌اش عوض نمی‌شود؛ کارت تازه‌ای اضافه و این یکی را خاموش کنید.',
        ], $this->decode($response)['errors']['cards'], 'the record of where its payment went stands — and the spare, left out, simply goes');

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row($spare)]]);
        self::assertSame(["با کارت \u{200E}6037 •••• •••• 1119 · AmoBot پرداخت شده و حذف نمی‌شود؛ به جای حذف، خاموشش کنید."], $this->decode($response)['errors']['cards'], 'a card paid to is never left out — after a left-to-right mark, or its number would read backwards');

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [$row($paid, ['enabled' => false, 'holder' => 'Sara'])]]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([[$paid->id, false, 'Sara', 1]], array_map(static fn(array $card): array => [$card['id'], $card['enabled'], $card['holder'], $card['payments']], $this->decode($response)['method']['cards']), 'switched off and renamed; the spare nobody paid to is gone');
        self::assertNull(PaymentCard::query()->find($spare->id));
    }

    public function testTheBoundsAreWholeTomanTheMostNotBelowTheLeastAndTheWalletHasThemToo(): void
    {
        $card = ['driver' => 'manual', 'label' => 'کارت', 'cards' => [['number' => self::CARD, 'holder' => 'AmoBot']]];

        $response = $this->postJson('/api/admin/payment-methods', $card + ['min_amount' => '۵۰۰٬۰۰۰', 'max_amount' => 100_000]);
        self::assertSame(['max_amount' => ['بیشترین مبلغ نباید از کمترین مبلغ کمتر باشد.']], $this->decode($response)['errors']);
        $response = $this->postJson('/api/admin/payment-methods', $card + ['min_amount' => '0', 'max_amount' => '12.5']);
        self::assertSame([
            'min_amount' => ['کمترین مبلغ را به تومان و بدون اعشار بنویسید؛ خالی یعنی بدون محدودیت.'],
            'max_amount' => ['بیشترین مبلغ را به تومان و بدون اعشار بنویسید؛ خالی یعنی بدون محدودیت.'],
        ], $this->decode($response)['errors']);

        $response = $this->postJson('/api/admin/payment-methods', $card + ['min_amount' => '۱۰٬۰۰۰', 'max_amount' => 500_000]);
        self::assertSame(201, $response->getStatusCode());
        $id = $this->decode($response)['method']['id'];
        self::assertSame(['10000.00', '500000.00'], [$this->decode($response)['method']['min_amount'], $this->decode($response)['method']['max_amount']]);

        $response = $this->putJson("/api/admin/payment-methods/{$id}", ['label' => 'کارت ملت', 'cards' => [['number' => self::CARD, 'holder' => 'AmoBot', 'id' => PaymentCard::query()->value('id')]]]);
        self::assertSame(['10000.00', '500000.00'], [$this->decode($response)['method']['min_amount'], $this->decode($response)['method']['max_amount']], 'left out: kept');
        $response = $this->putJson("/api/admin/payment-methods/{$id}", ['min_amount' => '', 'max_amount' => null, 'cards' => [['number' => self::CARD, 'holder' => 'AmoBot', 'id' => PaymentCard::query()->value('id')]]]);
        self::assertSame([null, null], [$this->decode($response)['method']['min_amount'], $this->decode($response)['method']['max_amount']], 'blank or null: none');

        $wallet = $this->walletMethod();
        $response = $this->putJson("/api/admin/payment-methods/{$wallet->id}", ['max_amount' => '2000000']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([WalletGateway::label(), null, '2000000.00'], [$this->decode($response)['method']['label'], $this->decode($response)['method']['min_amount'], $this->decode($response)['method']['max_amount']], 'the wallet keeps its label');
    }

    public function testTheWalletCanBeSwitchedOffButNeitherDeletedNorAddedAgain(): void
    {
        $wallet = $this->walletMethod();

        $response = $this->patchJson("/api/admin/payment-methods/{$wallet->id}", ['enabled' => false]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->service(PaymentMethods::class)->forOrder(OrderType::Purchase, null));

        $response = $this->deleteJson("/api/admin/payment-methods/{$wallet->id}");
        self::assertSame(409, $response->getStatusCode());
        self::assertSame((new BuiltinMethodException($wallet))->getMessage(), $this->decode($response)['message']);

        $response = $this->unchecked()->postJson('/api/admin/payment-methods', ['driver' => 'wallet', 'label' => 'کیف پول دوم']);
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('driver', $this->decode($response)['errors']);
    }

    public function testAMethodPaymentsWereMadeWithIsSwitchedOffNotDeleted(): void
    {
        $id = $this->addMethod('کارت به کارت (ملت)', self::CARD);
        $unused = $this->addMethod('کارت به کارت (ملی)', self::CARD_2);
        $method = PaymentMethod::query()->findOrFail($id);
        $this->cardPayment($this->topUpOrder($this->customer(), '120000.00'), $method);

        $response = $this->deleteJson("/api/admin/payment-methods/{$id}");

        self::assertSame(409, $response->getStatusCode());
        self::assertSame((new MethodInUseException($method, 1))->getMessage(), $this->decode($response)['message']);
        self::assertNotNull(PaymentMethod::query()->find($id), 'its payments are read through it');
        self::assertSame(204, $this->deleteJson("/api/admin/payment-methods/{$unused}")->getStatusCode(), 'one nobody paid with goes');
        self::assertSame(0, PaymentCard::query()->where('payment_method_id', $unused)->count(), 'with its cards');
    }

    public function testUnknownDriverAndMethodAreRefused(): void
    {
        self::assertSame(422, $this->unchecked()->postJson('/api/admin/payment-methods', ['driver' => 'paypal', 'label' => 'x'])->getStatusCode());
        self::assertSame(404, $this->patchJson('/api/admin/payment-methods/999', ['enabled' => true])->getStatusCode());
    }

    public function testTheOutsideRowIsNeitherListedNorOfferedNorFoundHere(): void
    {
        $outside = PaymentMethod::query()->where('driver', OutsideGateway::key())->firstOrFail();

        self::assertNotContains($outside->id, array_column($this->decode($this->get('/api/admin/payment-methods'))['methods'], 'id'));
        self::assertNotContains(OutsideGateway::key(), array_column($this->decode($this->get('/api/admin/payment-methods/drivers'))['drivers'], 'key'), 'nor among the drivers to add a method of');
        foreach (OrderType::cases() as $type) {
            self::assertNotContains($outside->id, array_map(static fn(PaymentMethod $method): int => $method->id, $this->service(PaymentMethods::class)->forOrder($type, '100000.00')), "nor offered for {$type->value}");
        }

        self::assertSame(404, $this->putJson("/api/admin/payment-methods/{$outside->id}", ['label' => 'نقدی'])->getStatusCode(), 'never renamed');
        self::assertSame(404, $this->patchJson("/api/admin/payment-methods/{$outside->id}", ['enabled' => false])->getStatusCode(), 'never switched');
        self::assertSame(404, $this->deleteJson("/api/admin/payment-methods/{$outside->id}")->getStatusCode());
        self::assertSame([OutsideGateway::label(), true], [$outside->refresh()->label, $outside->enabled]);
    }

    public function testACardIsListedOnceInItsMethodsForm(): void
    {
        $method = $this->cardMethod();
        $card = $method->cards()->firstOrFail();

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['cards' => [
            ['id' => $card->id, 'number' => $card->number, 'holder' => 'AmoBot'],
            ['id' => $card->id, 'number' => self::CARD_2, 'holder' => 'Sara'],
        ]]);

        self::assertSame(['کارت ۲: این کارت دو بار در فهرست آمده است؛ صفحه را دوباره باز کنید.'], $this->decode($response)['errors']['cards'] ?? null);
        self::assertSame([self::CARD, 'AmoBot'], [$card->refresh()->number, $card->holder]);
    }

    public function testARowOfADriverNoLongerInstalledStillListsWithoutAKindAndIsOnlySwitchedOrDeleted(): void
    {
        $paypal = PaymentMethod::query()->create(['driver' => 'paypal', 'label' => 'PayPal', 'config' => ['merchant' => 'm-1'], 'enabled' => false, 'sort' => 9]);

        $row = end($this->decode($this->get('/api/admin/payment-methods'))['methods']);
        self::assertSame(['paypal', 'paypal', null, false], [$row['driver'], $row['driver_label'], $row['kind'], $row['builtin']], 'no descriptor to name it');
        self::assertSame([null, []], [$row['summary'], $row['config']], 'its settings not shown: no driver says which of them are secrets');

        $edited = $this->putJson("/api/admin/payment-methods/{$paypal->id}", ['label' => 'PayPal 2']);
        self::assertSame(422, $edited->getStatusCode());
        self::assertSame(['driver'], array_keys($this->decode($edited)['errors']), 'its form has no driver to check it');
        self::assertSame(204, $this->deleteJson("/api/admin/payment-methods/{$paypal->id}")->getStatusCode());
    }

    public function testEachCardSaysWhatItTookTodayAndEachPaymentTheCardItWasShown(): void
    {
        $method = $this->cardMethod();
        $first = $method->cards()->firstOrFail();
        $second = $this->paymentCard($method, ['bank' => 'ملی', 'daily_cap' => '1000000']);
        $customer = $this->customer();
        $this->cardPayment($this->topUpOrder($customer, '200000.00'), $method, ['card_id' => $second->id]);
        $this->cardPayment($this->topUpOrder($customer, '300000.00'), $method, ['card_id' => $second->id, 'status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $this->cardPayment($this->topUpOrder($customer, '400000.00'), $method, ['card_id' => $second->id, 'status' => PaymentStatus::Failed]);
        $this->cardPayment($this->topUpOrder($customer, '500000.00'), $method, ['card_id' => $second->id])->forceFill(['created_at' => now()->subDay()])->save();

        $row = array_column($this->decode($this->get('/api/admin/payment-methods'))['methods'], null, 'id')[$method->id];
        self::assertSame(
            [[$first->id, '0.00', null, 0], [$second->id, '500000.00', '1000000.00', 4]],
            array_map(static fn(array $card): array => [$card['id'], $card['today'], $card['daily_cap'], $card['payments']], $row['cards']),
            "today: the open and paid payments made today — not a rejected one, nor yesterday's",
        );

        $payments = array_column($this->decode($this->get('/api/admin/payments'))['payments'], 'summary');
        self::assertSame(array_fill(0, 4, '5892 •••• •••• 5670 · AmoBot · ملی'), $payments, 'the card each payment was shown, with its bank');
        self::assertNull($this->service(GatewayRegistry::class)->summary($method), "the driver's line of a card method: none, its cards are listed");
    }

    public function testAMethodsFormKeepsWhatItsRowKeepsAndNeverShowsASecret(): void
    {
        // A driver of tomorrow, as PaymentMethods meets any: a merchant and its key, and a test key shown in test mode alone.
        $driver = new class implements GatewayDriver {
            use InToman;

            public function key(): string
            {
                return 'gateway';
            }

            public function describe(): Descriptor
            {
                return new Descriptor('gateway', 'درگاه', 'درگاه آنلاین', new Form('gateway', [
                    new Text('merchant', 'merchant', '', label: 'کد پذیرنده', max: 36, required: true, spec: new FieldSpec('کد پذیرنده')),
                    new Secret('api_key', 'api_key', '', pattern: '/^\w+\z/', mismatch: 'کلید درست نیست.', boundTo: ['merchant' => null], moved: 'با کد پذیرنده تازه، کلید را هم وارد کنید.', spec: new FieldSpec('کلید API')),
                    new Toggle('test_mode', 'test_mode', false, spec: new FieldSpec('حالت تست')),
                    new Text('test_key', 'test_key', '', label: 'کلید تست', max: 36, spec: new FieldSpec('کلید تست', when: ['test_mode' => ['true']])),
                ]), traits: [GatewayDriver::KIND => 'instant', GatewayDriver::BUILTIN => false]);
            }

            public function summary(array $settings): ?string
            {
                return null;
            }

            public function gateway(array $settings): GatewayInterface
            {
                throw new \LogicException('Nothing is paid with it here.');
            }
        };
        $settings = $this->service(MethodSettings::class);
        $methods = new PaymentMethods(new GatewayRegistry(new Registry([$driver]), $settings), $this->service(PaymentCards::class), $settings, new MethodAccess(), $this->service(ConnectionInterface::class), $this->service(ExchangeRates::class));
        $form = ['label' => 'درگاه', 'merchant' => 'm-1', 'test_mode' => false];

        $method = $methods->create(['driver' => 'gateway', 'api_key' => 'secret1', 'test_mode' => true, 'test_key' => 'tk-1'] + $form);
        $methods->update($method, $form + ['api_key' => '']);
        $kept = $method->refresh()->config;
        self::assertStringStartsWith('encrypted:', $kept['api_key'], 'a secret is kept encrypted');
        self::assertStringNotContainsString('secret1', json_encode($kept, JSON_THROW_ON_ERROR));
        self::assertSame(['merchant' => 'm-1', 'api_key' => 'secret1', 'test_mode' => false, 'test_key' => 'tk-1'], $settings->read($driver, $kept), 'a secret left blank keeps the one kept, a field not shown what it holds');
        self::assertEquals(
            (object) ['merchant' => 'm-1', 'api_key' => ['set' => true, 'hint' => '••••••••'], 'test_mode' => false, 'test_key' => 'tk-1'],
            $methods->presentOne($method)['config'],
            'the secret shown as kept, never itself',
        );
        self::assertArrayNotHasKey('cards', $methods->presentOne($method), 'cards are a card method\'s alone');

        try {
            $methods->update($method, ['merchant' => 'm-2'] + $form);
            self::fail('a key kept for one merchant never goes with another');
        } catch (ValidationException $e) {
            self::assertSame(['api_key'], array_keys($e->errors()));
        }

        $methods->update($method, $form + ['clear_api_key' => true]);
        self::assertSame('', $method->refresh()->config['api_key']);
    }

    /**
     * CubePay through the panels' API: a new method cannot go without its token, which is kept encrypted, never shown
     * back, kept while the form leaves it blank and never emptied; an agent's shop adds its own as the owner does.
     */
    public function testACubePayMethodKeepsItsTokenEncryptedAndNeverShowsIt(): void
    {
        $add = fn(array $form, string $panel = 'admin') => $this->postJson("/api/{$panel}/payment-methods", $form + ['driver' => 'cubepay', 'label' => 'پرداخت آنلاین', 'clear_token' => false, 'fee_percent' => '', 'fee_fixed' => 0]);

        $response = $add([]);
        self::assertSame([422, ['token' => ['توکن API را از ربات CubePay وارد کنید.']]], [$response->getStatusCode(), $this->decode($response)['errors']], 'no method without its token');
        self::assertSame(['token' => ['توکن API را همان‌طور که ربات CubePay نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.']], $this->decode($add(['token' => 'توکن من']))['errors']);

        $response = $add(['token' => FakeCubePay::TOKEN, 'min_amount' => '10000']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['cubepay', 'CubePay', 'online', false, null, '10000.00', true], [$row['driver'], $row['driver_label'], $row['kind'], $row['builtin'], $row['summary'], $row['min_amount'], $row['enabled']]);
        self::assertSame(['token' => ['set' => true, 'hint' => '••••••1234'], 'fee_percent' => '', 'fee_fixed' => 0], $row['config'], 'whether one is kept, never the token');
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringStartsWith('encrypted:', $method->config['token']);
        self::assertStringNotContainsString(FakeCubePay::TOKEN, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');
        self::assertStringNotContainsString(FakeCubePay::TOKEN, (string) $this->get('/api/admin/payment-methods')->getBody(), 'nor listed');

        // The form saved again with the token left blank, as the panels send it: the kept one stays.
        $edit = fn(array $form) => $this->putJson("/api/admin/payment-methods/{$method->id}", $form + ['label' => 'درگاه CubePay', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'clear_token' => false, 'fee_percent' => '', 'fee_fixed' => 0]);
        $response = $edit([]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['درگاه CubePay', null, ['token' => ['set' => true, 'hint' => '••••••1234'], 'fee_percent' => '', 'fee_fixed' => 0]], [$this->decode($response)['method']['label'], $this->decode($response)['method']['min_amount'], $this->decode($response)['method']['config']]);
        $settings = $this->service(MethodSettings::class);
        $driver = $this->service(GatewayRegistry::class)->find('cubepay') ?? self::fail('CubePay is registered');
        self::assertSame(FakeCubePay::TOKEN, $settings->read($driver, $method->refresh()->config)['token']);

        $response = $edit(['clear_token' => true]);
        self::assertSame([422, ['token' => ['توکن API را از ربات CubePay وارد کنید.']]], [$response->getStatusCode(), $this->decode($response)['errors']], 'never emptied: another is typed instead');
        self::assertSame(200, $edit(['token' => 'cp-another-token-5678'])->getStatusCode());
        self::assertSame('cp-another-token-5678', $settings->read($driver, $method->refresh()->config)['token']);

        // The fee passed on to customers: a percent (Persian digits taken) and a fixed sum, said on the method's row.
        $response = $edit(['fee_percent' => '۹٫۹', 'fee_fixed' => 500]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['9.9', 500, 'کارمزد مشتری: ۹٫۹٪ + ۵۰۰ تومان'], [$row['config']['fee_percent'], $row['config']['fee_fixed'], $row['summary']]);
        $refused = $edit(['fee_percent' => '120', 'fee_fixed' => -1]);
        self::assertSame(['fee_percent', 'fee_fixed'], array_keys($this->decode($refused)['errors']));

        $agentShop = $this->agentBot();
        $this->loginAsAgent($agentShop);
        $response = $add(['token' => 'cp-agent-token-0001'], 'agent');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($agentShop->id, PaymentMethod::query()->withoutGlobalScopes()->findOrFail($this->decode($response)['method']['id'])->bot_id, "the agent's shop's own");
        self::assertSame(['wallet', 'cubepay'], array_column($this->decode($this->get('/api/agent/payment-methods'))['methods'], 'driver'));
    }

    /** Zarinpal through the panels' API: its code required, kept encrypted and never shown; the sandbox said on its row. */
    public function testAZarinpalMethodKeepsItsCodeEncryptedAndSaysWhenItIsTheSandbox(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'zarinpal', 'label' => 'زرین‌پال', 'clear_merchant_id' => false, 'sandbox' => false]);

        self::assertSame(['merchant_id' => ['مرچنت کد زرین‌پال را وارد کنید.']], $this->decode($add([]))['errors']);
        self::assertSame(['merchant_id'], array_keys($this->decode($add(['merchant_id' => 'not-a-code']))['errors']));

        $response = $add(['merchant_id' => FakeZarinpal::MERCHANT]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['zarinpal', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['merchant_id' => ['set' => true, 'hint' => '••••••05be'], 'sandbox' => false], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeZarinpal::MERCHANT, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $aboutCards = [];
        $response = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$aboutCards): void {
            if (str_contains($query->sql, 'payment_cards"')) {
                $aboutCards[] = $query->sql;
            }
        }, fn(): ResponseInterface => $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'زرین‌پال', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'clear_merchant_id' => false, 'sandbox' => true]));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([], $aboutCards, 'a gateway has no cards to lock');
        self::assertSame(['حالت آزمایشی: پولی جابه‌جا نمی‌شود', true], [$this->decode($response)['method']['summary'], $this->decode($response)['method']['config']['sandbox']]);
    }

    /** AtlasPay through the panels' API: its key required, kept encrypted and never shown; its form told from the wallet's by the key. */
    public function testAnAtlasPayMethodKeepsItsKeyEncrypted(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'atlaspay', 'label' => 'اطلس‌پی', 'clear_api_key' => false]);

        self::assertSame(['api_key' => ['کلید API اطلس‌پی را وارد کنید.']], $this->decode($add([]))['errors']);
        self::assertSame(['api_key'], array_keys($this->decode($add(['api_key' => 'has space']))['errors']));

        $response = $add(['api_key' => FakeAtlasPay::KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['atlaspay', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••4a6c']], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeAtlasPay::KEY, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // A save with the key left blank keeps it.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'اطلس‌پی (تلگرام)', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api_key' => '', 'clear_api_key' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['اطلس‌پی (تلگرام)', ['set' => true, 'hint' => '••••••4a6c']], [$this->decode($response)['method']['label'], $this->decode($response)['method']['config']['api_key']]);
    }

    /** AbanGateway through the panels' API: its key required in its shape, kept encrypted and never shown; a test key said on its row. */
    public function testAnAbanMethodKeepsItsKeyEncryptedAndSaysWhenItIsATestKey(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'abangateway', 'label' => 'آبان گیت وی', 'clear_api_key' => false, 'show_card' => true]);

        self::assertSame(['api_key' => ['کلید API آبان گیت وی را وارد کنید.']], $this->decode($add([]))['errors']);
        self::assertSame(['api_key'], array_keys($this->decode($add(['api_key' => 'ag_live_short']))['errors']), 'cut short: 48 characters after the prefix');

        $response = $add(['api_key' => FakeAban::KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['abangateway', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••7r4s'], 'show_card' => true], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeAban::KEY, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'آبان گیت وی', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api_key' => FakeAban::TEST_KEY, 'clear_api_key' => false, 'show_card' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['حالت آزمایشی: پولی جابه‌جا نمی‌شود', false], [$row['summary'], $row['config']['show_card']]);
    }

    /** NOWPayments through the panels' API: its key and IPN secret kept encrypted and never shown, its rate in bounds, its coin tidied. */
    public function testANowPaymentsMethodKeepsBothSecretsEncryptedAndItsRateAndCoin(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'nowpayments', 'label' => 'NOWPayments', 'clear_api_key' => false, 'clear_ipn_secret' => false, 'usd_rate' => '100000', 'coin' => '']);

        self::assertSame([
            'api_key' => ["کلید \u{2068}API\u{2069} درگاه \u{2068}NOWPayments\u{2069} را وارد کنید."],
            'ipn_secret' => ["کلید \u{2068}IPN\u{2069} درگاه \u{2068}NOWPayments\u{2069} را وارد کنید."],
        ], $this->decode($add([]))['errors']);
        self::assertSame(['usd_rate' => ['نرخ هر دلار یا ۰ است (نرخ «دلار آمریکا» در «نرخ ارز») یا دست‌کم ۱٬۰۰۰ تومان.']], $this->decode($add(['api_key' => FakeNowPayments::KEY, 'ipn_secret' => FakeNowPayments::IPN_SECRET, 'usd_rate' => '500']))['errors'], 'a rate below 1,000 Toman is a mistyped one');
        // 0: the shop's dollar rate («نرخ ارز»), the method none of its own.
        $shops = $add(['label' => 'NOWPayments (نرخ ارز)', 'api_key' => FakeNowPayments::KEY, 'ipn_secret' => FakeNowPayments::IPN_SECRET, 'usd_rate' => '۰']);
        self::assertSame(201, $shops->getStatusCode(), (string) $shops->getBody());
        self::assertSame(['هر دلار به نرخ «نرخ ارز»', 0], [$this->decode($shops)['method']['summary'], $this->decode($shops)['method']['config']['usd_rate']]);
        self::assertSame(['coin'], array_keys($this->decode($add(['api_key' => FakeNowPayments::KEY, 'ipn_secret' => FakeNowPayments::IPN_SECRET, 'coin' => 'تتر']))['errors']));

        $response = $add(['api_key' => FakeNowPayments::KEY, 'ipn_secret' => FakeNowPayments::IPN_SECRET, 'coin' => ' USDTTRC20 ']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['nowpayments', 'online', "هر دلار ۱۰۰٬۰۰۰ تومان · \u{2068}usdttrc20\u{2069}"], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••G5JK'], 'ipn_secret' => ['set' => true, 'hint' => '••••••8Vb3'], 'usd_rate' => 100000, 'coin' => 'usdttrc20'], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        $kept = json_encode($method->config, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(FakeNowPayments::KEY, $kept, 'kept encrypted');
        self::assertStringNotContainsString(FakeNowPayments::IPN_SECRET, $kept, 'kept encrypted');
        self::assertSame(NowPaymentsGateway::key(), $method->driver);
    }

    /** OxaPay through the panels' API: its key kept encrypted and never shown; the test mode said on its row. */
    public function testAnOxaPayMethodKeepsItsKeyEncryptedAndSaysWhenItIsInTestMode(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'oxapay', 'label' => 'OxaPay', 'clear_api_key' => false, 'sandbox' => false]);

        self::assertSame(['api_key' => ["کلید \u{2068}Merchant API\u{2069} درگاه \u{2068}OxaPay\u{2069} را وارد کنید."]], $this->decode($add([]))['errors']);
        self::assertSame(['api_key'], array_keys($this->decode($add(['api_key' => 'کلید من']))['errors']));

        $response = $add(['api_key' => FakeOxaPay::KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['oxapay', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••FG5J'], 'sandbox' => false], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeOxaPay::KEY, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // Saved again with its key left blank: the kept one stays.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'OxaPay', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api_key' => '', 'clear_api_key' => false, 'sandbox' => true]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['حالت آزمایشی: پولی جابه‌جا نمی‌شود', ['api_key' => ['set' => true, 'hint' => '••••••FG5J'], 'sandbox' => true]], [$row['summary'], $row['config']]);
    }

    /** TRON through the panels' API: a mistyped address is refused; the key is optional, kept encrypted and may be cleared. */
    public function testATronMethodTakesOnlyAnAddressOfTheNetwork(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'tronchain', 'label' => 'تتر', 'coin' => 'USDT', 'clear_api_key' => false]);
        $mistyped = substr(FakeTronGrid::WALLET, 0, -1) . 'H';

        self::assertSame(['address' => ['آدرس کیف پول را وارد کنید.']], $this->decode($add(['address' => '']))['errors']);
        self::assertSame(['address'], array_keys($this->decode($add(['address' => $mistyped]))['errors']));

        $response = $add(['address' => ' ' . FakeTronGrid::WALLET . ' ', 'api_key' => FakeTronGrid::KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['tronchain', 'online', "\u{2068}USDT · TNXoiA…TXc32G\u{2069}"], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['address' => FakeTronGrid::WALLET, 'coin' => 'USDT', 'api_key' => ['set' => true, 'hint' => '••••••7a10']], $row['config']);
        self::assertStringNotContainsString(FakeTronGrid::KEY, json_encode(PaymentMethod::query()->findOrFail($row['id'])->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $response = $this->putJson("/api/admin/payment-methods/{$row['id']}", ['label' => 'ترون', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'address' => FakeTronGrid::WALLET, 'coin' => 'TRX', 'api_key' => '', 'clear_api_key' => true]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['address' => FakeTronGrid::WALLET, 'coin' => 'TRX', 'api_key' => ['set' => false, 'hint' => '']], $this->decode($response)['method']['config']);
    }

    /** BNB Smart Chain through the panels' API: the wallet kept in one spelling, the node's address kept encrypted whole, for its key is in it. */
    public function testABscMethodKeepsItsNodesAddressEncrypted(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'bscchain', 'label' => 'تتر', 'clear_node_url' => false]);
        self::assertSame(['address' => ['آدرس کیف پول را وارد کنید.']], $this->decode($add(['address' => '']))['errors']);
        self::assertSame(['address'], array_keys($this->decode($add(['address' => FakeTronGrid::WALLET]))['errors']));
        self::assertSame(['node_url'], array_keys($this->decode($add(['address' => FakeBscNodes::TYPED, 'node_url' => 'http://node.example/key']))['errors']));

        $response = $add(['address' => FakeBscNodes::TYPED, 'node_url' => FakeBscNodes::NODE]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['bscchain', 'online', "\u{2068}USDT · 0x5aae…1beaed\u{2069}"], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['address' => FakeBscNodes::WALLET, 'node_url' => ['set' => true, 'hint' => '••••••2846']], $row['config']);
        self::assertStringNotContainsString(FakeBscNodes::KEY, json_encode(PaymentMethod::query()->findOrFail($row['id'])->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $response = $this->putJson("/api/admin/payment-methods/{$row['id']}", ['label' => 'تتر', 'enabled' => true, 'min_amount' => '500000', 'max_amount' => '', 'address' => FakeBscNodes::OTHER_WALLET, 'node_url' => '', 'clear_node_url' => true]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['address' => FakeBscNodes::OTHER_WALLET, 'node_url' => ['set' => false, 'hint' => '']], $this->decode($response)['method']['config']);
    }

    /** TON through the panels' API: a wallet's address is kept in the form customers are shown; a test network's is refused. */
    public function testATonMethodKeepsItsAddressInTheFormCustomersAreShown(): void
    {
        $add = fn(string $address) => $this->postJson('/api/admin/payment-methods', ['driver' => 'tonchain', 'label' => 'گرام', 'coin' => 'TON', 'address' => $address, 'api_key' => FakeToncenter::KEY, 'clear_api_key' => false]);

        self::assertSame(['address'], array_keys($this->decode($add('0QCZZcZoXzNTcvwf_iyrQkg5e1pegA5FYmruyC7NAkZ2bYQ6'))['errors']));
        $response = $add(FakeToncenter::WALLET_BOUNCEABLE);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['tonchain', ['address' => FakeToncenter::WALLET, 'coin' => 'TON', 'api_key' => ['set' => true, 'hint' => '••••••0a99']]], [$row['driver'], $row['config']]);
        self::assertStringNotContainsString(FakeToncenter::KEY, json_encode(PaymentMethod::query()->findOrFail($row['id'])->config, JSON_THROW_ON_ERROR), 'kept encrypted');
    }

    /** Crypto Pay through the panels' API: its token kept encrypted, never shown and asked for again on the other network; its coins tidied. */
    public function testACryptoPayMethodKeepsItsTokenEncryptedAndAsksForTheOtherNetworks(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'cryptopay', 'label' => 'کریپتوبات', 'testnet' => false, 'clear_token' => false, 'assets' => '']);

        self::assertSame(['token' => ['توکن کریپتوبات را وارد کنید.']], $this->decode($add([]))['errors']);
        self::assertSame(['token', 'assets'], array_keys($this->decode($add(['token' => 'not-a-token', 'assets' => 'DOGE']))['errors']));

        $response = $add(['token' => FakeCryptoPay::TOKEN, 'assets' => 'usdt ton']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['cryptopay', 'online', "\u{2068}USDT, TON\u{2069}"], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['testnet' => false, 'token' => ['set' => true, 'hint' => '••••••KryC'], 'assets' => 'USDT,TON'], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeCryptoPay::TOKEN, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $save = fn(array $form) => $this->putJson("/api/admin/payment-methods/{$method->id}", $form + ['label' => 'کریپتوبات', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'testnet' => false, 'token' => '', 'clear_token' => false, 'assets' => '']);
        self::assertSame(200, $save([])->getStatusCode(), 'the kept token stays');
        self::assertSame(['token' => ['توکن شبکه اصلی و شبکه آزمایشی جداست؛ با عوض کردن حالت آزمایشی، توکن همان شبکه را وارد کنید.']], $this->decode($save(['testnet' => true]))['errors']);
        $response = $save(['testnet' => true, 'token' => FakeCryptoPay::TEST_TOKEN]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $this->decode($response)['method']['summary']);
    }

    /** Telegram Stars through the panels' API: no key to keep; what a Star is counted as, tidied and held to its bounds. */
    public function testAStarsMethodIsAddedAndEditedByWhatAStarIsCountedAs(): void
    {
        $add = fn(string $usd) => $this->postJson('/api/admin/payment-methods', ['driver' => 'stars', 'label' => 'ستاره تلگرام', 'star_usd' => $usd]);

        self::assertSame(['star_usd' => ['ارزش هر ستاره باید بین 0.001 و 0.1 دلار باشد.']], $this->decode($add('13'))['errors']);
        self::assertSame(['star_usd' => ['ارزش هر ستاره را به دلار و با عدد بنویسید، مثل 0.013.']], $this->decode($add('سیزده'))['errors']);

        $response = $add('۰٫۰۱۳');
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['stars', 'online', 'هر ستاره ۰٫۰۱۳ دلار به نرخ «نرخ ارز»', ['star_usd' => '0.013'], false], [$row['driver'], $row['kind'], $row['summary'], $row['config'], $row['registers_webhook']]);

        $response = $this->putJson("/api/admin/payment-methods/{$row['id']}", ['label' => 'ستاره', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'star_usd' => '0.0125']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['star_usd' => '0.0125'], $this->decode($response)['method']['config']);
    }

    /** CoinPayments through the panels' API: its instance and client id shown, its secret kept encrypted and never shown. */
    public function testACoinPaymentsMethodKeepsItsSecretEncryptedAndShowsItsAccount(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'coinpayments', 'label' => 'CoinPayments', 'instance' => 'a', 'client_id' => FakeCoinPayments::CLIENT, 'clear_client_secret' => false]);

        self::assertSame(['client_secret'], array_keys($this->decode($add([]))['errors']));
        self::assertSame(['client_id', 'client_secret'], array_keys($this->decode($add(['client_id' => '', 'client_secret' => 'کلید من']))['errors']));

        $response = $add(['client_secret' => FakeCoinPayments::SECRET]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['coinpayments', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        $secret = ['set' => true, 'hint' => '••••••' . substr(FakeCoinPayments::SECRET, -4)];
        self::assertSame(['instance' => 'a', 'client_id' => FakeCoinPayments::CLIENT, 'client_secret' => $secret], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeCoinPayments::SECRET, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // The instance put right with the secret left blank: the kept one stays, which CoinPayments shows only once.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'CoinPayments', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'instance' => 'b', 'client_id' => FakeCoinPayments::CLIENT, 'client_secret' => '', 'clear_client_secret' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['instance' => 'b', 'client_id' => FakeCoinPayments::CLIENT, 'client_secret' => $secret], $this->decode($response)['method']['config']);
    }

    /** AqayePardakht through the panels' API: its pin kept encrypted and never shown; the sandbox's said on its row. */
    public function testAnAqayePardakhtMethodKeepsItsPinEncryptedAndSaysWhenItIsTheSandbox(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'aqayepardakht', 'label' => 'آقای پرداخت', 'clear_pin' => false]);

        self::assertSame(['pin' => ['کد پین درگاه آقای پرداخت را وارد کنید.']], $this->decode($add([]))['errors']);
        self::assertSame(['pin'], array_keys($this->decode($add(['pin' => 'پین من']))['errors']));

        $response = $add(['pin' => FakeAqayePardakht::PIN]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['aqayepardakht', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['pin' => ['set' => true, 'hint' => '••••••c9d0']], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeAqayePardakht::PIN, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'آقای پرداخت', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'pin' => 'sandbox', 'clear_pin' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $this->decode($response)['method']['summary']);
    }

    /**
     * Zibal through the panels' API: its test switch on needs no merchant code; off, one is required, kept encrypted and
     * never shown — and kept while the switch is on again (the field then neither sent nor read); the test account's code
     * is the test mode too.
     */
    public function testAZibalMethodAsksItsMerchantCodeOnlyWhileLiveAndKeepsItEncrypted(): void
    {
        $missing = 'کد مرچنت درگاه زیبال را وارد کنید، یا برای آزمودن حالت آزمایشی را روشن کنید.';
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'zibal', 'label' => 'زیبال']);
        self::assertSame(['merchant' => [$missing]], $this->decode($add(['test_mode' => false, 'clear_merchant' => false]))['errors']);
        self::assertSame(['merchant'], array_keys($this->decode($add(['test_mode' => false, 'merchant' => 'مرچنت من', 'clear_merchant' => false]))['errors']));

        // The test account: nothing to type.
        $response = $add(['test_mode' => true]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['zibal', 'online', 'حالت آزمایشی: پولی جابه‌جا نمی‌شود'], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['test_mode' => true, 'merchant' => ['set' => false, 'hint' => '']], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        $save = fn(array $form) => $this->putJson("/api/admin/payment-methods/{$method->id}", $form + ['label' => 'زیبال', 'enabled' => true, 'min_amount' => '', 'max_amount' => '']);

        // Live: a code is required now.
        self::assertSame(['merchant' => [$missing]], $this->decode($save(['test_mode' => false, 'clear_merchant' => false]))['errors']);
        $response = $save(['test_mode' => false, 'merchant' => FakeZibal::MERCHANT, 'clear_merchant' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame([null, ['test_mode' => false, 'merchant' => ['set' => true, 'hint' => '••••••93a4']]], [$row['summary'], $row['config']]);
        self::assertStringNotContainsString(FakeZibal::MERCHANT, json_encode($method->refresh()->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // The switch on again, as the panel sends it (the code's field hidden): the live code stays kept.
        $response = $save(['test_mode' => true]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['حالت آزمایشی: پولی جابه‌جا نمی‌شود', ['test_mode' => true, 'merchant' => ['set' => true, 'hint' => '••••••93a4']]], [$row['summary'], $row['config']]);

        // The test account's code typed in, the switch off: the test mode all the same.
        $response = $save(['test_mode' => false, 'merchant' => ZibalGateway::TEST_MERCHANT, 'clear_merchant' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $this->decode($response)['method']['summary']);
    }

    /** BitPay.ir through the panels' API: its 52-character key kept encrypted and never shown; its test key said on its row. */
    public function testABitPayIrMethodKeepsItsKeyEncryptedAndSaysWhenItIsTheTestKey(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'bitpayir', 'label' => 'بیت‌پی', 'clear_api' => false]);

        self::assertSame(['api' => ["کلید \u{2068}API\u{2069} درگاه بیت‌پی را وارد کنید."]], $this->decode($add([]))['errors']);
        self::assertSame(['api' => ["کلید \u{2068}API\u{2069} بیت‌پی ۵۲ کاراکتر است؛ آن را همان‌طور که پنل بیت‌پی نشان می‌دهد کپی کنید."]], $this->decode($add(['api' => substr(FakeBitPayIr::API, 0, 51)]))['errors'], 'one short');
        self::assertSame(['api'], array_keys($this->decode($add(['api' => str_repeat('ک', 52)]))['errors']));

        $response = $add(['api' => ' ' . FakeBitPayIr::API . ' ']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['bitpayir', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api' => ['set' => true, 'hint' => '••••••' . substr(FakeBitPayIr::API, -4)]], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeBitPayIr::API, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'بیت‌پی', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api' => BitPayIrGateway::TEST_API, 'clear_api' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('حالت آزمایشی: پولی جابه‌جا نمی‌شود', $this->decode($response)['method']['summary']);
    }

    /** Vandar through the panels' API: its API key required, kept encrypted and never shown; no summary — a test key is like any other. */
    public function testAVandarMethodKeepsItsKeyEncrypted(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'vandar', 'label' => 'وندار', 'clear_api_key' => false]);

        self::assertSame(['api_key' => ["کلید \u{2068}API\u{2069} درگاه وندار را وارد کنید."]], $this->decode($add([]))['errors']);
        self::assertSame(['api_key'], array_keys($this->decode($add(['api_key' => 'کلید من']))['errors']));
        self::assertSame(['api_key'], array_keys($this->decode($add(['api_key' => 'short']))['errors']));

        $response = $add(['api_key' => FakeVandar::KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['vandar', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••d0e1']], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeVandar::KEY, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // Saved again with the key left blank: the kept one stays.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'وندار', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api_key' => '', 'clear_api_key' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['set' => true, 'hint' => '••••••d0e1'], $this->decode($response)['method']['config']['api_key']);
    }

    /** NextPay through the panels' API: its key required in its 36-character shape, kept encrypted and never shown. */
    public function testANextPayMethodKeepsItsKeyEncrypted(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'nextpay', 'label' => 'نکست‌پی', 'clear_api_key' => false]);

        self::assertSame(['api_key' => ['کلید مجوزدهی درگاه نکست‌پی را وارد کنید.']], $this->decode($add([]))['errors']);
        self::assertSame(['api_key'], array_keys($this->decode($add(['api_key' => 'b11ee9c3d23d414e8b6ef2370baac97b']))['errors']), 'its dashes are part of it');

        $response = $add(['api_key' => FakeNextPay::KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['nextpay', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••9b0c']], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeNextPay::KEY, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // Saved again with the key blank: the kept one stays.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'نکست‌پی', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api_key' => '', 'clear_api_key' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['set' => true, 'hint' => '••••••9b0c'], $this->decode($response)['method']['config']['api_key']);
    }

    /** PayPing through the panels' API: its token required, kept encrypted and never shown; its server abroad a switch of its own. */
    public function testAPayPingMethodKeepsItsTokenEncryptedAndItsServerSwitch(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'payping', 'label' => 'پی‌پینگ', 'clear_token' => false]);

        self::assertSame(['token' => ['توکن پی‌پینگ را وارد کنید.']], $this->decode($add(['foreign_server' => false]))['errors']);
        self::assertSame(['token'], array_keys($this->decode($add(['token' => 'Bearer ' . FakePayPing::TOKEN, 'foreign_server' => false]))['errors']), 'the token alone, no «Bearer» before it');

        $response = $add(['token' => FakePayPing::TOKEN, 'foreign_server' => false]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['payping', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['token' => ['set' => true, 'hint' => '••••••e1f0'], 'foreign_server' => false], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakePayPing::TOKEN, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // Switched to PayPing's server abroad, the token left blank: the kept one stays.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'پی‌پینگ', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'token' => '', 'clear_token' => false, 'foreign_server' => true]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['token' => ['set' => true, 'hint' => '••••••e1f0'], 'foreign_server' => true], $this->decode($response)['method']['config']);
    }

    /** PayStar through the panels' API: its gateway id and sign key both required, kept encrypted and never shown. */
    public function testAPayStarMethodKeepsBothSecretsEncrypted(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'paystar', 'label' => 'پی‌استار', 'clear_gateway_id' => false, 'clear_sign_key' => false]);

        self::assertSame([
            'gateway_id' => ['شناسه درگاه پی‌استار را وارد کنید.'],
            'sign_key' => ['کلید امضای درگاه پی‌استار را وارد کنید.'],
        ], $this->decode($add([]))['errors']);

        $response = $add(['gateway_id' => FakePayStar::GATEWAY, 'sign_key' => FakePayStar::SIGN_KEY]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['paystar', 'online', null], [$row['driver'], $row['kind'], $row['summary']]);
        $config = ['gateway_id' => ['set' => true, 'hint' => '••••••' . substr(FakePayStar::GATEWAY, -4)], 'sign_key' => ['set' => true, 'hint' => '••••••' . substr(FakePayStar::SIGN_KEY, -4)]];
        self::assertSame($config, $row['config']);
        $kept = json_encode(PaymentMethod::query()->findOrFail($row['id'])->config, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(FakePayStar::GATEWAY, $kept, 'kept encrypted');
        self::assertStringNotContainsString(FakePayStar::SIGN_KEY, $kept, 'kept encrypted');

        // Saved again with both left blank: the kept ones stay.
        $response = $this->putJson("/api/admin/payment-methods/{$row['id']}", ['label' => 'پی‌استار', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'gateway_id' => '', 'clear_gateway_id' => false, 'sign_key' => '', 'clear_sign_key' => false]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($config, $this->decode($response)['method']['config']);
    }

    /** Variza through the panels' API: its key and webhook secret kept encrypted and never shown; its card said on its row. */
    public function testAVarizaMethodKeepsBothSecretsEncryptedAndSaysItsCard(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'variza', 'label' => 'واریزا', 'clear_api_key' => false, 'clear_webhook_secret' => false]);

        self::assertSame([
            'api_key' => ['کلید API واریزا را وارد کنید.'],
            'webhook_secret' => ['کلید امضای وب‌هوک واریزا را وارد کنید.'],
        ], $this->decode($add(['card' => 'random']))['errors']);
        self::assertSame(['card'], array_keys($this->decode($add(['api_key' => FakeVariza::KEY, 'webhook_secret' => FakeVariza::SECRET, 'card' => '12345']))['errors']));

        $response = $add(['api_key' => FakeVariza::KEY, 'webhook_secret' => FakeVariza::SECRET, 'card' => '۶۰۳۷']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['variza', 'online', 'کارت مقصد: •••• 6037'], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['api_key' => ['set' => true, 'hint' => '••••••1d0c'], 'webhook_secret' => ['set' => true, 'hint' => '••••••5e6f'], 'card' => '6037'], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        $kept = json_encode($method->config, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(FakeVariza::KEY, $kept, 'kept encrypted');
        self::assertStringNotContainsString(FakeVariza::SECRET, $kept, 'kept encrypted');

        // Saved again with both secrets blank: kept; the card another.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'واریزا', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'api_key' => '', 'clear_api_key' => false, 'webhook_secret' => '', 'clear_webhook_secret' => false, 'card' => 'Variza']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['کارت مقصد: کارت‌های واریزا (تسویه تتر)', true, true], [$row['summary'], $row['config']['api_key']['set'], $row['config']['webhook_secret']['set']]);
    }

    /** Rikhtam's crypto payments through the panels' API: its key kept encrypted and never shown; its coin one of its list, said on its row. */
    public function testARikhtamMethodKeepsItsKeyEncryptedAndSaysItsCoin(): void
    {
        $add = fn(array $form) => $this->postJson('/api/admin/payment-methods', $form + ['driver' => 'rikhtam', 'label' => 'ریختم (ارز دیجیتال)', 'clear_secret' => false]);

        self::assertSame(['secret' => ['کلید امنیتی درگاه ریختم را وارد کنید.']], $this->decode($add(['coin' => 'any']))['errors']);
        $this->unchecked();
        self::assertSame(['secret' => ['کلید امنیتی را همان‌طور که پنل ریختم نشان می‌دهد کپی کنید؛ فاصله و حروف فارسی ندارد.'], 'coin' => ['ارز پرداخت را از فهرست انتخاب کنید.']], $this->decode($add(['secret' => 'rk 5e1f 0c9a', 'coin' => 'btc']))['errors'], 'a key with spaces, a coin not in the list');

        $response = $add(['secret' => FakeRikhtam::KEY, 'coin' => 'usdt_ton']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['rikhtam', 'online', 'ارز: تتر روی شبکه TON'], [$row['driver'], $row['kind'], $row['summary']]);
        self::assertSame(['secret' => ['set' => true, 'hint' => '••••••8a6c'], 'coin' => 'usdt_ton'], $row['config']);
        $method = PaymentMethod::query()->findOrFail($row['id']);
        self::assertStringNotContainsString(FakeRikhtam::KEY, json_encode($method->config, JSON_THROW_ON_ERROR), 'kept encrypted');

        // Saved again with the key blank: kept; the customer's pick again.
        $response = $this->putJson("/api/admin/payment-methods/{$method->id}", ['label' => 'ریختم', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'secret' => '', 'clear_secret' => false, 'coin' => 'any']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['method'];
        self::assertSame(['ارز: انتخاب مشتری در صفحه ریختم', true], [$row['summary'], $row['config']['secret']['set']]);
    }

    /** @return iterable<string, array{string, class-string, string, string, array<string, string>}> The driver, its gateway's stand-in, its key, how the screen shows it, and the form's other fields */
    public static function methodsOfAKey(): iterable
    {
        yield 'Bluepal' => ['bluepal', FakeBluepal::class, FakeBluepal::KEY, '••••••f605', ['merchant_id' => FakeBluepal::MERCHANT]];
        yield 'Rialit' => ['rialit', FakeRialit::class, FakeRialit::KEY, '••••••6e3a', []];
    }

    /**
     * Bluepal and Rialit through the panels' API: the key kept encrypted, shown by its last characters alone in every
     * answer, kept when left blank, and in no refusal nor log line.
     *
     * @param class-string $gateway
     * @param array<string, string> $more
     */
    #[DataProvider('methodsOfAKey')]
    public function testABluepalOrRialitMethodKeepsItsKeyEncryptedAndSaysItNowhere(string $driver, string $gateway, string $key, string $hint, array $more): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $this->outgoingFake($gateway);
        $logs = $this->logs();
        $form = $more + ['driver' => $driver, 'label' => 'درگاه', 'enabled' => true, 'min_amount' => '', 'max_amount' => '', 'clear_api_key' => false];
        $save = fn(int $id, array $fields): ResponseInterface => $this->putJson("/api/admin/payment-methods/{$id}", $fields + array_diff_key($form, ['driver' => 0]));

        $refused = $this->postJson('/api/admin/payment-methods', ['api_key' => "{$key} \u{200C}ی"] + $form);
        self::assertSame([422, ['api_key']], [$refused->getStatusCode(), array_keys($this->decode($refused)['errors'])]);

        $added = $this->postJson('/api/admin/payment-methods', ['api_key' => $key] + $form);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $id = $this->decode($added)['method']['id'];
        $row = static fn(): array => PaymentMethod::query()->findOrFail($id)->config ?? [];
        self::assertStringStartsWith('encrypted:', (string) $row()['api_key']);
        self::assertStringNotContainsString($key, json_encode($row(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $of = $this->service(GatewayRegistry::class)->find($driver) ?? self::fail('no such driver');
        $read = fn(): mixed => $this->service(MethodSettings::class)->read($of, $row())['api_key'];
        self::assertSame($key, $read());

        // Saved again with the key blank: the kept one stays.
        $kept = $save($id, ['api_key' => '']);
        self::assertSame($key, $read());
        // Another key the form will not take, then none at all: the kept one stays too.
        $other = $save($id, ['api_key' => 'کلید تازه']);
        $none = $save($id, ['api_key' => '', 'clear_api_key' => true]);
        self::assertSame([422, 422], [$other->getStatusCode(), $none->getStatusCode()]);
        self::assertSame($key, $read());

        $list = $this->get('/api/admin/payment-methods');
        foreach ([$added, $kept] as $answer) {
            self::assertSame(['set' => true, 'hint' => $hint], $this->decode($answer)['method']['config']['api_key']);
        }
        foreach ([$refused, $added, $kept, $other, $none, $list] as $answer) {
            self::assertStringNotContainsString($key, (string) $answer->getBody());
        }
        foreach ($logs->getRecords() as $record) {
            self::assertStringNotContainsString($key, $record->message . json_encode($record->context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * A row says the account age it asks and counts its allow and block lists beside its payments — what its card shows
     * («فقط برای حساب‌های بالای ۳۰ روز · ۲ در لیست سفید · ۱ در لیست سیاه»), and its switch off but allowed («خاموش · برای
     * ۲ مشتری لیست سفید روشن»).
     */
    public function testARowSaysItsAccountAgeAndCountsItsLists(): void
    {
        $method = $this->cardMethod();
        $method->forceFill(['min_account_days' => 30, 'enabled' => false])->save();
        $customers = [];
        foreach ([MethodRule::Allow, MethodRule::Allow, MethodRule::Block] as $place => $rule) {
            $customers[] = $customer = $this->customer(['telegram_id' => 7000 + $place]);
            PaymentMethodUser::query()->create(['payment_method_id' => $method->id, 'user_id' => $customer->id, 'rule' => $rule, 'note' => null, 'created_by' => 'admin']);
        }
        PaymentMethodUser::query()->create(['payment_method_id' => $this->cardMethod('کارت دیگر')->id, 'user_id' => $customers[0]->id, 'rule' => MethodRule::Block]);

        $row = array_column($this->decode($this->get('/api/admin/payment-methods'))['methods'], null, 'id')[$method->id];
        self::assertSame([30, false, ['payments' => 0, 'allowed' => 2, 'blocked' => 1]], [$row['min_account_days'], $row['enabled'], $row['counts']]);
        $wallet = array_column($this->decode($this->get('/api/admin/payment-methods'))['methods'], null, 'driver')['wallet'];
        self::assertSame([null, ['payments' => 0, 'allowed' => 0, 'blocked' => 0]], [$wallet['min_account_days'], $wallet['counts']], 'the wallet takes no rules');

        $switched = $this->decode($this->patchJson("/api/admin/payment-methods/{$method->id}", ['enabled' => true]))['method'];
        self::assertSame([2, 1], [$switched['counts']['allowed'], $switched['counts']['blocked']], 'one row, counted the same');
    }

    private function addMethod(string $label, string $card): int
    {
        $response = $this->postJson('/api/admin/payment-methods', ['driver' => 'manual', 'label' => $label, 'cards' => [['number' => $card, 'holder' => 'AmoBot']]]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return (int) $this->decode($response)['method']['id'];
    }
}
