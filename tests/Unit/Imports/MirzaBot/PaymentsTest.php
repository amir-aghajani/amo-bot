<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\MirzaBot;

use App\Modules\Imports\Migrators\MirzaBot\Payments;
use App\Modules\Imports\Records\ImportedCashbackRule;
use App\Modules\Imports\Records\ImportedMethodRule;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Imports\Survey\LeftBehind;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ArrayStaged;

/**
 * The ways of paying of MirzaBot and Faoxima as the import reads them (Payments): the gateways that come with their
 * keys, those that stay behind and why, the card method's settings, who the cards were closed or open to, and the
 * cashback the shop's rules can hold.
 */
final class PaymentsTest extends TestCase
{
    private const ABAN_KEY = 'ag_live_a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2';

    public function testMirzaBotsGatewaysComeWithTheirKeysAndTheRestStayBehindNamed(): void
    {
        $payments = Payments::mirzaBot(self::mirzaBot([
            'Cartstatus' => 'oncard', 'minbalancecart' => '20000', 'maxbalancecart' => '1000000', 'helpcart' => '{"type":"text","text":"<b>بعد از واریز</b> رسید را بفرستید &amp; صبر کنید"}',
            'nowpaymentstatus' => 'onnowpayment', 'apinowpayment' => 'plisio-secret-key-0123456789',
            'statusnowpayment' => '1', 'marchent_tronseller' => 'NOWP-KEY-0123456789',
            'statustarnado' => 'onternado', 'apiternado' => 'cube_token_123456', 'feestatusternado' => 'onfeeternado', 'feeternado' => '3.5', 'minbalanceiranpay2' => '0', 'maxbalanceiranpay2' => '5000000',
            'statusiranpay4' => 'oniranpay4', 'apiiranpay4' => self::ABAN_KEY, 'endpointiranpay4' => 'https://api.abangateway.ir/v1/bot', 'dailylimitiranpay4' => '30000000',
            'statusaqayepardakht' => 'onaqayepardakht', 'merchant_id_aqayepardakht' => '0',
            'zarinpalstatus' => 'onzarinpal', 'merchant_zarinpal' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f', 'minbalancezarinpal' => '50000', 'maxbalancezarinpal' => '10000',
            'variza_status' => 'onvariza', 'variza_api_token' => 'vz_live_0123456789abcdef', 'variza_webhook_secret' => 'whsec_0123',
            'statusSwapWallet' => 'onSwapinoBot', 'marchent_floypay' => 'tetra-key',
            'statusiranpay3' => 'oniranpay3', 'apiiranpay' => '0',
            'statusstar' => '0',
        ]));

        self::assertEquals([
            1 => new ImportedPaymentMethod('card', 'manual', ['instructions' => 'بعد از واریز رسید را بفرستید & صبر کنید'], '20000', '1000000'),
            4 => new ImportedPaymentMethod('iranpay2', 'cubepay', ['fee_percent' => '3.5', 'token' => 'cube_token_123456'], null, '5000000'),
            5 => new ImportedPaymentMethod('iranpay4', 'abangateway', ['api_key' => self::ABAN_KEY], null, null),
            7 => new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f'], null, null),
            8 => new ImportedPaymentMethod('variza', 'variza', ['api_key' => 'vz_live_0123456789abcdef', 'webhook_secret' => 'whsec_0123'], null, null),
        ], iterator_to_array($payments->methods()), 'each under its place in the catalogue; the help in plain words; a minimum of 0 none, crossed bounds neither; AqayePardakht without its key never had');
        self::assertSame([7, 8], array_keys(iterator_to_array($payments->methods(5))), 'resumed after the place last written');
        self::assertSame([
            "درگاه \u{2068}Plisio\u{2069}؛ این فروشگاه چنین درگاهی ندارد",
            "درگاه \u{2068}NOWPayments\u{2069}؛ کلید \u{2068}IPN\u{2069} آن در ربات قبلی نبود، خودتان در «روش‌های پرداخت» بسازیدش",
            'سقف روزانه پرداخت‌های آبان گیت وی',
            'حد مبلغ پرداخت با زرین‌پال، که در ربات قبلی هیچ مبلغی را نمی‌پذیرفت',
            "درگاه \u{2068}Tetra98\u{2069}؛ این فروشگاه چنین درگاهی ندارد",
        ], self::what($payments->left()), 'a gateway switched on without its key (melorinabeauty\'s, on by default) was never the bot\'s; crossed bounds named, not dropped quietly');
        self::assertSame(['payment_methods' => 5, 'method_rules' => 0, 'cashback' => 0], $payments->counts());
    }

    public function testCubePaysSlotBeforeTheConfigLayoutMayHoldATronadoKey(): void
    {
        $staged = new ArrayStaged([
            'card_number' => [],
            'paysetting' => [['NamePay' => 'statustarnado', 'ValuePay' => 'onternado'], ['NamePay' => 'apiternado', 'ValuePay' => 'old_tronado_or_cube_key']],
        ]);

        $payments = Payments::mirzaBot($staged);

        self::assertSame([], iterator_to_array($payments->methods()));
        self::assertStringContainsString("\u{2068}Tronado\u{2069}", self::what($payments->left())[0]);
    }

    public function testAnAbanGatewayElsewhereAndAVarizaWithoutItsSecretStayBehind(): void
    {
        $payments = Payments::mirzaBot(self::mirzaBot([
            'statusiranpay4' => 'oniranpay4', 'apiiranpay4' => self::ABAN_KEY, 'endpointiranpay4' => 'https://pay.example.com/aban',
            'variza_status' => 'onvariza', 'variza_api_token' => 'vz_live_0123456789abcdef', 'variza_webhook_secret' => '0',
        ], cards: false));

        self::assertSame([], iterator_to_array($payments->methods()));
        self::assertSame([
            "درگاه آبان گیت وی؛ آدرس درگاهش (\u{2068}pay.example.com\u{2069}) مال آبان گیت وی نیست",
            'درگاه واریزا؛ کلید امضای وب‌هوک آن در ربات قبلی نبود، خودتان در «روش‌های پرداخت» بسازیدش',
        ], self::what($payments->left()));
    }

    public function testFaoximasGateways(): void
    {
        $payments = Payments::faoxima(new ArrayStaged([
            'card_number' => [],
            'paysetting' => self::pay([
                'nowpaymentstatus' => 'onnowpayment', 'api_plisio' => '0', 'apinowpayment' => 'plisio-legacy-key-0123456789',
                'statusnowpayment' => '1', 'api_nowpayment' => 'NOWP-KEY-0123456789', 'nowpayment_ipn_secret' => 'ipn-secret-123',
                'statuscubepay' => 'oncubepay', 'apicubepay' => 'cube_token_123456', 'feecubepay' => '5,000',
                'statusatlaspay' => 'onatlaspay', 'apiatlaspay' => 'atlas_key_123456', 'minbalanceatlaspay' => '50000', 'maxbalanceatlaspay' => '2000000',
                'statusrialit' => 'onrialit', 'apirialit' => 'rialit_key_123456',
                'statustarnado' => 'onternado', 'apiternado' => 'tronado-key',
                'statusblupal' => 'onblupal', 'apiblupal' => 'blupal-key',
                'statusabangateway' => 'onabangateway', 'urlabangateway' => 'https://abangateway.ir/api', 'apiabangateway' => self::ABAN_KEY,
            ]),
        ]));

        self::assertEquals([
            3 => new ImportedPaymentMethod('nowpayment', 'nowpayments', ['api_key' => 'NOWP-KEY-0123456789', 'ipn_secret' => 'ipn-secret-123'], null, null),
            4 => new ImportedPaymentMethod('cubepay', 'cubepay', ['fee_fixed' => '5000', 'token' => 'cube_token_123456'], null, null),
            5 => new ImportedPaymentMethod('abangateway', 'abangateway', ['api_key' => self::ABAN_KEY], null, null),
            6 => new ImportedPaymentMethod('atlaspay', 'atlaspay', ['api_key' => 'atlas_key_123456'], '50000', '2000000'),
            7 => new ImportedPaymentMethod('rialit', 'rialit', ['api_key' => 'rialit_key_123456'], null, null),
        ], iterator_to_array($payments->methods()), 'a fee above 100 Toman added');
        self::assertSame([
            "درگاه \u{2068}Plisio\u{2069}؛ این فروشگاه چنین درگاهی ندارد",
            "درگاه \u{2068}Tronado\u{2069}؛ این فروشگاه چنین درگاهی ندارد",
            "درگاه بلوپال (\u{2068}blupal.net\u{2069})؛ «بلو پال» این فروشگاه (\u{2068}bluepal.ir\u{2069}) سرویس دیگری است",
        ], self::what($payments->left()), 'Plisio\'s old key read in place of its own, named as a gateway the shop has none of; its IPN secret kept, NOWPayments comes without a rate of its own (the shop\'s dollar rate)');
        self::assertContains('حساب ریالیت اعلان پرداخت‌ها را به آدرس ربات قبلی می‌فرستد؛ پیش از روشن کردن روش ریالیت، در پنجره‌اش در «روش‌های پرداخت» «جایگزین کردن با آدرس فروشگاه» را بزنید.', $payments->warnings());
    }

    /** The shop has a method of the kind, whose settings the bot's are not: neither brought, nor said to be missing here. */
    public function testStarsAndADirectTronPaymentAreTheOwnersToMakeAnew(): void
    {
        $on = ['digistatus' => 'ondigi', 'walletaddress' => 'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8', 'statusstar' => '1'];
        $anew = '؛ این فروشگاه هم این روش را دارد، ولی تنظیمش از ربات قبلی نمی‌آید؛ خودتان در «روش‌های پرداخت» بسازیدش';

        $mirza = Payments::mirzaBot(self::mirzaBot($on, cards: false));
        self::assertSame([], iterator_to_array($mirza->methods()));
        self::assertSame(["درگاه پرداخت مستقیم ترون (\u{2068}TRX\u{2069}){$anew}", "درگاه \u{2068}Telegram Stars\u{2069}{$anew}"], self::what($mirza->left()));

        $faoxima = Payments::faoxima(new ArrayStaged(['card_number' => [], 'paysetting' => self::pay($on)]));
        self::assertSame([], iterator_to_array($faoxima->methods()));
        self::assertSame(["درگاه واریز رمزارز ترون{$anew}", "درگاه \u{2068}Telegram Stars\u{2069}{$anew}"], self::what($faoxima->left()));
    }

    public function testTheCardMethodsApprovalAndPictureHelpStayBehindAndAFirstPaymentRuleIsAWarning(): void
    {
        $payments = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'oncard', 'autoconfirmcart' => 'onauto', 'helpcart' => '{"type":"photo","photoid":"AgAD","text":"راهنما"}', 'checkpaycartfirst' => 'onpayverify'], settings: ['timeauto_not_verify' => '90']));

        self::assertEquals([1 => new ImportedPaymentMethod('card', 'manual')], iterator_to_array($payments->methods()));
        self::assertSame(['تایید خودکار رسیدهای کارت به کارت بعد از ۱ ساعت و ۳۰ دقیقه؛ اینجا خاموش می‌آید', 'راهنمای عکس یا ویدیوی کارت به کارت'], self::what($payments->left()));
        self::assertSame(['در ربات قبلی کارت به کارت تا اولین پرداخت موفق هر مشتری پنهان بود؛ اینجا چنین شرطی نیست، و اگر لازم است برای روش کارت به کارت «حداقل عمر حساب» بگذارید.'], $payments->warnings(), 'no allow comes while newcomers saw the cards: the account age reaches everyone');
        self::assertSame([], Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'offcard', 'checkpaycartfirst' => 'onpayverify']))->warnings(), 'nothing hidden while the bot showed no card');
    }

    public function testWhileTheCardsWaitedForAFirstPaymentOnlyCustomersWhoPaidAreAllowed(): void
    {
        $users = [['id' => '1001', 'cardpayment' => '1'], ['id' => '1002', 'cardpayment' => '1'], ['id' => '1003', 'cardpayment' => '1'], ['id' => '1004', 'cardpayment' => '0']];
        $payments = [['id_user' => '1001', 'payment_Status' => 'paid'], ['id_user' => '1002', 'payment_Status' => 'reject'], ['id_user' => '1004', 'payment_Status' => 'Paid']];

        $mirza = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'oncard', 'checkpaycartfirst' => 'onpayverify'], users: $users, settings: ['showcard' => '0'], payments: $payments));

        self::assertEquals([new ImportedMethodRule('card:1001', '1001', 'card', true)], array_values(iterator_to_array($mirza->rules())), 'one who never paid never saw a card (keyboard.php); one the bot showed none to stays off the list though they paid');
        self::assertSame([
            'در ربات قبلی کارت به کارت فقط به ۱ مشتری نشان داده می‌شد؛ با «روش‌های پرداخت» و «کارت‌های بانکی» در «لیست سفید» روش کارت به کارت می‌آیند و روش خاموش می‌ماند تا هر کارتی که روشن کنید فقط به آن‌ها نشان داده شود؛ خود روش را که روشن کنید به همه نشان داده می‌شود. روش کارت به کارتی که فروشگاه از قبل دارد لیست سفیدش عوض نمی‌شود.',
            'در ربات قبلی کارت به کارت تا اولین پرداخت موفق هر مشتری پنهان بود؛ برای همین فقط مشتری‌هایی که پرداخت موفقی داشتند به «لیست سفید» روش کارت به کارت می‌آیند، و مشتری‌ای که اینجا اولین پرداختش را بکند خودبه‌خود به آن لیست اضافه نمی‌شود.',
        ], $mirza->warnings(), 'not the account age, which an allow passes');

        $faoxima = Payments::faoxima(new ArrayStaged([
            'card_number' => [['id' => '1', 'cardnumber' => '6037997700000004']],
            'paysetting' => self::pay(['Cartstatus' => 'oncard', 'checkpaycartfirst' => 'onpayverify']),
            'setting' => [['showcard' => '0']],
            'user' => $users,
            'Payment_report' => $payments,
        ]));
        self::assertSame(['1001'], array_map(static fn(ImportedMethodRule $rule): string => $rule->customerKey, array_values(iterator_to_array($faoxima->rules()))), 'Faoxima\'s under its own name for the table');

        $unstaged = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'oncard', 'checkpaycartfirst' => 'onpayverify'], users: $users, settings: ['showcard' => '0'], payments: [['payment_Status' => 'paid']]));
        self::assertSame([], iterator_to_array($unstaged->rules()), 'without whose payment it was, no allow the bot never gave');
    }

    public function testCustomersShownNoCardAreBlockedWhileNewcomersSawThem(): void
    {
        $staged = self::mirzaBot(['Cartstatus' => 'oncard'], users: [
            ['id' => '1001', 'cardpayment' => '1'],
            ['id' => '1002', 'cardpayment' => '0'],
            ['id' => '1003', 'cardpayment' => '', 'bottype' => 'T1'],
            ['id' => '1004'],
        ], settings: ['showcard' => '1']);

        $rules = iterator_to_array(Payments::mirzaBot($staged)->rules());

        self::assertEquals(
            [new ImportedMethodRule('card:1002', '1002', 'card', false), new ImportedMethodRule('card:1003', '1003', 'card', false, '@reseller_bot')],
            array_values($rules),
            'a bot without the column showed the cards; a reseller bot\'s customer said so',
        );
        self::assertSame(['1003'], array_map(static fn(ImportedMethodRule $rule): string => $rule->customerKey, array_values(iterator_to_array(Payments::mirzaBot($staged)->rules((int) array_key_first($rules))))), 'resumed after its row');
        self::assertSame(['۱ مشتری در ربات قبلی کارت به کارت را نمی‌دیدند؛ با «روش‌های پرداخت» و «کارت‌های بانکی» در «لیست سیاه» روش کارت به کارت می‌آیند، وگرنه هر کارت روشن به آن‌ها هم نشان داده می‌شود.'], Payments::mirzaBot($staged)->warnings(), 'the reseller bot\'s customer not counted');
    }

    public function testWhileNewcomersSawNoCardThoseShownThemAreAllowedWhenTheCardMethodWasOn(): void
    {
        $users = [['id' => '1001', 'cardpayment' => '1'], ['id' => '1002', 'cardpayment' => '0']];

        $on = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'oncard'], users: $users, settings: ['showcard' => '0']));
        $off = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'offcard'], users: $users, settings: ['showcard' => '0']));
        $noCards = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'oncard'], users: $users, settings: ['showcard' => '1'], cards: false));

        self::assertEquals([new ImportedMethodRule('card:1001', '1001', 'card', true)], array_values(iterator_to_array($on->rules())));
        self::assertStringStartsWith('در ربات قبلی کارت به کارت فقط به ۱ مشتری نشان داده می‌شد؛', $on->warnings()[0]);
        self::assertSame([], iterator_to_array($off->rules()), 'nobody saw a card');
        self::assertSame([], iterator_to_array($noCards->rules()), 'no card, no card method');

        $invalid = Payments::mirzaBot(new ArrayStaged([
            'card_number' => [['cardnumber' => '6219861012345675', 'namecard' => 'علی']],
            'config' => [['scope' => 'pay', 'name' => 'Cartstatus', 'value' => 'oncard'], ['scope' => 'setting', 'name' => 'showcard', 'value' => '1']],
            'user' => $users,
        ]));
        self::assertSame([[], []], [iterator_to_array($invalid->methods()), iterator_to_array($invalid->rules())], 'a card the cards stage refuses for its number makes no card method: no rule left without one');
    }

    public function testFaoximasBlocksOnEveryCardAreTheMethodsAndOnSomeStayBehind(): void
    {
        $payments = Payments::faoxima(new ArrayStaged([
            'card_number' => [['id' => '1', 'cardnumber' => '6037997700000004'], ['id' => '2', 'cardnumber' => '6104337812340006']],
            'paysetting' => self::pay(['Cartstatus' => 'oncard']),
            'setting' => [['showcard' => '0']],
            'user' => [['id' => '1001', 'cardpayment' => '1'], ['id' => '1002', 'cardpayment' => '1'], ['id' => '1003', 'cardpayment' => '0']],
            'user_card_block' => [['user_id' => '1001', 'card_id' => '1'], ['user_id' => '1001', 'card_id' => '2'], ['user_id' => '1003', 'card_id' => '2']],
        ]));

        self::assertEquals([new ImportedMethodRule('card:1001', '1001', 'card', false), new ImportedMethodRule('card:1002', '1002', 'card', true)], array_values(iterator_to_array($payments->rules())), 'kept from every card, whatever it showed newcomers');
        self::assertEquals([new LeftBehind('منع مشتری‌ها از بعضی کارت‌ها (اینجا کارت را فقط به گروه‌های مشتری می‌شود محدود کرد)', 1)], $payments->left());
    }

    public function testFaoximasEveryCardIsEveryCardTheCustomerCouldSee(): void
    {
        $payments = Payments::faoxima(new ArrayStaged([
            'card_number' => [
                ['id' => '1', 'cardnumber' => '6037997700000004', 'is_active' => '1'],
                ['id' => '2', 'cardnumber' => '6104337812340006', 'is_active' => '0'],
                ['id' => '3', 'cardnumber' => '6219861012345673', 'is_active' => '1'],
                ['id' => '4', 'cardnumber' => '5022291012345672', 'is_active' => '0'],
                ['id' => '5', 'cardnumber' => '1234', 'is_active' => '1'],
            ],
            'card_whitelist' => [['card_id' => '3', 'user_id' => '1002'], ['card_id' => '4', 'user_id' => '1003']],
            'paysetting' => self::pay(['Cartstatus' => 'oncard']),
            'setting' => [['showcard' => '1']],
            'user' => [['id' => '1001', 'cardpayment' => '1'], ['id' => '1002', 'cardpayment' => '1'], ['id' => '1003', 'cardpayment' => '1'], ['id' => '1004', 'cardpayment' => '1']],
            'user_card_block' => [
                ['user_id' => '1001', 'card_id' => '1'],
                ['user_id' => '1002', 'card_id' => '1'],
                ['user_id' => '1003', 'card_id' => '1'],
                ['user_id' => '1004', 'card_id' => '1'], ['user_id' => '1004', 'card_id' => '4'],
            ],
        ]));

        self::assertSame(['1001', '1004'], array_map(static fn(ImportedMethodRule $rule): string => $rule->customerKey, array_values(iterator_to_array($payments->rules()))), 'an inactive card, or one listed for others, they never saw (Card.php); one whose number never comes is none');
        self::assertEquals([new LeftBehind('منع مشتری‌ها از بعضی کارت‌ها (اینجا کارت را فقط به گروه‌های مشتری می‌شود محدود کرد)', 2)], $payments->left(), 'still shown the card listed for them, an active one or not');
    }

    public function testCardChecksASupportChatAndAnUnverifiedGatewayAreNamed(): void
    {
        $faoxima = Payments::faoxima(new ArrayStaged([
            'card_number' => [['id' => '1', 'cardnumber' => '6037997700000004']],
            'paysetting' => self::pay(['Cartstatus' => 'oncard', 'Cartstatuspv' => 'oncardpv', 'paymentstatussnotverify' => 'onverifypay']),
            'setting' => [['showcard' => '1', 'card_verify_status' => 'oncardverify']],
        ]));

        self::assertSame([
            'در ربات قبلی مشتری‌ها پیش از کارت به کارت باید کارت بانکی خودشان را تایید می‌کردند؛ اینجا چنین مرحله‌ای نیست و هر مشتری‌ای که روش کارت به کارت را ببیند با آن پرداخت می‌کند.',
            'در ربات قبلی کارت به کارت مشتری را به پیوی پشتیبانی می‌برد و شماره کارتی نشان نمی‌داد؛ اینجا شماره کارت‌ها نشان داده می‌شود، مگر «هدایت پرداخت کارت به کارت به پیوی پشتیبانی» را در «تنظیمات ربات › پرداخت کارت به کارت» روشن کنید.',
        ], $faoxima->warnings(), 'the support chat named, never switched on');
        self::assertSame(['درگاه ریالی بدون تایید؛ این فروشگاه چنین درگاهی ندارد'], self::what($faoxima->left()));

        $mirza = Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'oncard', 'Cartstatuspv' => 'oncardpv', 'CartDirect' => '@shop_support', 'paymentstatussnotverify' => 'onverifypay'], cards: false));
        self::assertSame([], iterator_to_array($mirza->methods()), 'no card, no card method');
        self::assertStringContainsString('پیوی پشتیبانی', $mirza->warnings()[0], 'a support chat needs no card');
        self::assertSame(['درگاه ریالی بدون تایید؛ این فروشگاه چنین درگاهی ندارد'], self::what($mirza->left()));
        self::assertSame([], Payments::mirzaBot(self::mirzaBot(['Cartstatus' => 'offcard', 'Cartstatuspv' => 'oncardpv']))->warnings(), 'nothing to say of a card-to-card it did not offer');
    }

    public function testBoundsTheBotTookNoAmountWithinStayBehindAndFractionsRoundInward(): void
    {
        $payments = Payments::mirzaBot(self::mirzaBot([
            'Cartstatus' => 'oncard', 'minbalancecart' => '1000.4', 'maxbalancecart' => '2000000000',
            'zarinpalstatus' => 'onzarinpal', 'merchant_zarinpal' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f', 'minbalancezarinpal' => '5000', 'maxbalancezarinpal' => '0',
            'statustarnado' => 'onternado', 'apiternado' => 'cube_token_123456', 'minbalanceiranpay2' => '2000000000', 'maxbalanceiranpay2' => '3000000000',
            'variza_status' => 'onvariza', 'variza_api_token' => 'vz_live_0123456789abcdef', 'variza_webhook_secret' => 'whsec_0123', 'minbalancevariza' => '-5', 'maxbalancevariza' => '70000.9',
        ]));

        self::assertEquals([
            1 => new ImportedPaymentMethod('card', 'manual', [], '1001', null),
            4 => new ImportedPaymentMethod('iranpay2', 'cubepay', ['token' => 'cube_token_123456'], null, null),
            7 => new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f'], null, null),
            8 => new ImportedPaymentMethod('variza', 'variza', ['api_key' => 'vz_live_0123456789abcdef', 'webhook_secret' => 'whsec_0123'], null, '70000'),
        ], iterator_to_array($payments->methods()), 'a fraction rounded inward keeps every whole amount it took; a maximum past the shop\'s is none; a minimum below 1 none');
        self::assertSame([
            "حد مبلغ پرداخت با \u{2068}CubePay\u{2069}، که در ربات قبلی هیچ مبلغی را نمی‌پذیرفت",
            'حد مبلغ پرداخت با زرین‌پال، که در ربات قبلی هیچ مبلغی را نمی‌پذیرفت',
        ], self::what($payments->left()), 'a minimum past the most the shop takes, a maximum of 0: never widened quietly');
    }

    /** The methods come switched off all the same; the owner is told why a limit or a fee is missing. */
    public function testABoundOrAFeeThatIsNoNumberIsNamed(): void
    {
        $unread = static fn(string $what): string => "{$what}، که عدد درستی در ربات قبلی نداشت؛ خودتان در «روش‌های پرداخت» بگذاریدش";
        $mirzaBot = static fn(string $feeOn): Payments => Payments::mirzaBot(self::mirzaBot([
            'Cartstatus' => 'oncard', 'minbalancecart' => '10x', 'maxbalancecart' => '70000',
            'zarinpalstatus' => 'onzarinpal', 'merchant_zarinpal' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f', 'minbalancezarinpal' => '', 'maxbalancezarinpal' => '1,5',
            'statustarnado' => 'onternado', 'apiternado' => 'cube_token_123456', 'feestatusternado' => $feeOn, 'feeternado' => '1,5',
        ]));

        self::assertEquals([
            1 => new ImportedPaymentMethod('card', 'manual', [], null, '70000'),
            4 => new ImportedPaymentMethod('iranpay2', 'cubepay', ['token' => 'cube_token_123456'], null, null),
            7 => new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f'], null, null),
        ], iterator_to_array($mirzaBot('onfeeternado')->methods()));
        self::assertSame([
            $unread('حداقل مبلغ پرداخت با کارت به کارت'),
            $unread("کارمزد \u{2068}CubePay\u{2069}"),
            $unread('حداکثر مبلغ پرداخت با زرین‌پال'),
        ], self::what($mirzaBot('onfeeternado')->left()));
        self::assertNotContains($unread("کارمزد \u{2068}CubePay\u{2069}"), self::what($mirzaBot('offfeeternado')->left()), 'a fee it did not take');

        $faoxima = Payments::faoxima(new ArrayStaged(['paysetting' => self::pay(['statuscubepay' => 'oncubepay', 'apicubepay' => 'cube_token_123456', 'feecubepay' => 'abc', 'minbalancecubepay' => 'none'])]));
        self::assertSame([$unread("کارمزد \u{2068}CubePay\u{2069}")], self::what($faoxima->left()));
    }

    /** A cashback pays money: what is no percent above zero gives none, and one past a hundred comes as it was for the rules' form to refuse. */
    public function testACashbackThatIsNoPercentGivesNone(): void
    {
        $cashback = static fn(string $kept): array => array_map(static fn(ImportedCashbackRule $rule): string => $rule->percent, array_values(iterator_to_array(Payments::mirzaBot(self::mirzaBot(
            ['Cartstatus' => 'oncard', 'chashbackcart' => $kept],
            users: [['id' => '1001', 'agent' => 'n']],
            shop: ['chashbackextend' => $kept, 'chashbackextend_agent' => (string) json_encode(['n' => $kept])],
        ))->cashback())));

        foreach (['1,5', '-5', '0', '5%', 'abc', '1e1', ''] as $kept) {
            self::assertSame([], $cashback($kept), "«{$kept}»");
        }
        self::assertSame(['2.5', '2.5'], $cashback('2.5'), 'on the way of paying and on everyone\'s renewals, which reach the agents');
        self::assertSame(['150', '150'], $cashback('150'), 'never cut to a hundred');
    }

    /** A percent that is no number is named, for the owner to make the rule; none, 0 or a negative one paid nothing there. */
    public function testACashbackThatIsNoNumberIsNamed(): void
    {
        $left = static fn(string $kept, array $agents): array => self::what(Payments::mirzaBot(self::mirzaBot(
            ['Cartstatus' => 'oncard', 'chashbackcart' => $kept, 'zarinpalstatus' => 'onzarinpal', 'merchant_zarinpal' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f', 'chashbackzarinpal' => $kept],
            users: [['id' => '1001', 'agent' => 'n']],
            shop: ['chashbackextend' => $kept, 'chashbackextend_agent' => (string) json_encode($agents)],
        ))->left());
        $unread = static fn(string $of): string => "درصد کش‌بک {$of}، که عدد درستی در ربات قبلی نداشت؛ خودتان در «کش‌بک» برایش قانون بسازید";

        self::assertSame([$unread('کارت به کارت'), $unread('زرین‌پال'), $unread('تمدید مشتری‌ها'), $unread('تمدید نماینده‌ها')], $left('5%', ['n' => 'abc', 'n2' => '1,5']));
        foreach (['', '0', '-5'] as $none) {
            self::assertSame([], $left($none, ['n' => $none]), "«{$none}»");
        }
    }

    public function testAFeeThatIsNoNumberAboveZeroAddsNone(): void
    {
        $fee = static fn(string $kept): array => array_diff_key(iterator_to_array(Payments::faoxima(new ArrayStaged([
            'paysetting' => self::pay(['statuscubepay' => 'oncubepay', 'apicubepay' => 'cube_token_123456', 'feecubepay' => $kept]),
        ]))->methods())[4]->config, ['token' => true]);

        foreach (['1,5', '-5', '0', 'abc'] as $kept) {
            self::assertSame([], $fee($kept), "«{$kept}»");
        }
        self::assertSame([['fee_percent' => '100'], ['fee_fixed' => '101']], [$fee('100'), $fee('101')], 'up to a hundred a percent, above it Toman');
    }

    public function testMirzaBotsCashbackOnAWayOfPayingAndOnRenewals(): void
    {
        $paid = ['purchase', 'renewal', 'extra_traffic', 'extra_time'];
        $staged = self::mirzaBot([
            'Cartstatus' => 'oncard', 'chashbackcart' => '5',
            'zarinpalstatus' => 'onzarinpal', 'merchant_zarinpal' => '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f', 'chashbackzarinpal' => '2',
            'statusnowpayment' => '1', 'marchent_tronseller' => 'NOWP-KEY-0123456789', 'cashbacknowpayment' => '10',
        ], users: [['id' => '1001', 'agent' => 'n'], ['id' => '1002', 'agent' => 'n2']], shop: ['chashbackextend' => '5', 'chashbackextend_agent' => '{"n":"10","n2":"0"}']);

        $payments = Payments::mirzaBot($staged);

        self::assertEquals([
            1 => new ImportedCashbackRule('cashback:card', '5', 'card', $paid),
            7 => new ImportedCashbackRule('cashback:zarinpal', '2', 'zarinpal', $paid),
            15 => new ImportedCashbackRule('renewal:n', '10', null, ['renewal'], 'نماینده عادی'),
        ], iterator_to_array($payments->cashback()), 'NOWPayments\' stays with it; the customers\' renewal one would reach the advanced agents, who had none');
        self::assertEquals([new LeftBehind('کش‌بک تمدید مشتری‌های عادی (اینجا به نماینده‌هایی که کش‌بک کمتری داشتند هم می‌رسید)', 1), new LeftBehind('کش‌بک شارژ کیف پول (کش‌بک اینجا فقط برای خرید، تمدید و حجم و زمان اضافه است)', 2)], array_slice($payments->left(), 1), 'after NOWPayments itself; the top-ups of the two that came');
        self::assertContains('ربات قبلی کش‌بک هر روش پرداخت را روی هر پرداخت با آن می‌داد؛ اینجا فقط خرید، تمدید یا حجم و زمان اضافه‌ای که مستقیم با همان روش پرداخت شود کش‌بک می‌گیرد، نه شارژ کیف پول و نه خرید از کیف پول. کش‌بک‌ها خاموش می‌آیند.', $payments->warnings());

        $noSeniors = Payments::mirzaBot(self::mirzaBot([], users: [['id' => '1001', 'agent' => 'n']], shop: ['chashbackextend' => '5', 'chashbackextend_agent' => '{"n":"10","n2":"0"}']));
        self::assertEquals([
            14 => new ImportedCashbackRule('renewal', '5', null, ['renewal']),
            15 => new ImportedCashbackRule('renewal:n', '10', null, ['renewal'], 'نماینده عادی'),
        ], iterator_to_array($noSeniors->cashback()), 'everyone\'s, while every agent level the bot has took at least as much');
    }

    public function testFaoximasCashbackForWhomAndWhatItSays(): void
    {
        $payments = Payments::faoxima(new ArrayStaged([
            'card_number' => [['id' => '1', 'cardnumber' => '6037997700000004']],
            'paysetting' => self::pay([
                'Cartstatus' => 'oncard', 'chashbackcart' => '5', 'chashbackcart_target' => 'firstpurchase',
                'statusatlaspay' => 'onatlaspay', 'apiatlaspay' => 'atlas_key_123456', 'chashbackatlaspay' => '3', 'chashbackatlaspay_scope' => 'purchase,topup',
                'statusrialit' => 'onrialit', 'apirialit' => 'rialit_key_123456', 'chashbackrialit' => '4', 'chashbackrialit_target' => 'all', 'chashbackrialit_scope' => 'topup',
            ]),
            'shopsetting' => [['Namevalue' => 'chashbackextend', 'value' => '7'], ['Namevalue' => 'chashbackextend_target', 'value' => '30']],
        ]));

        self::assertEquals([6 => new ImportedCashbackRule('cashback:atlaspay', '3', 'atlaspay', ['purchase'])], iterator_to_array($payments->cashback()));
        self::assertEquals([new LeftBehind('کش‌بک شارژ کیف پول (کش‌بک اینجا فقط برای خرید، تمدید و حجم و زمان اضافه است)', 2), new LeftBehind('کش‌بک‌هایی که فقط برای اولین پرداخت یا مشتری‌های تازه بود', 2)], $payments->left());
    }

    /**
     * A MirzaBot of 0.9.3 or later — its settings in `config` —, with cards (or none) and customers.
     *
     * @param array<string, string> $pay
     * @param list<array<string, string>> $users
     * @param array<string, string> $settings
     * @param array<string, string> $shop
     * @param list<array<string, string>> $payments Its `payment_report` rows
     */
    private static function mirzaBot(array $pay, array $users = [], array $settings = [], array $shop = [], bool $cards = true, array $payments = []): ArrayStaged
    {
        $config = [];
        foreach (['pay' => $pay, 'setting' => $settings + ['showcard' => '1'], 'shop' => $shop] as $scope => $values) {
            foreach ($values as $name => $value) {
                $config[] = ['scope' => $scope, 'name' => $name, 'value' => $value];
            }
        }

        return new ArrayStaged([
            'card_number' => $cards ? [['cardnumber' => '6037997700000004', 'namecard' => 'علی']] : [],
            'config' => $config,
            'botsaz' => [['id' => '1', 'id_user' => '9', 'username' => 'reseller_bot', 'bot_token' => 'T1']],
            'user' => $users,
            'payment_report' => $payments,
        ]);
    }

    /**
     * Pay settings as Faoxima's `PaySetting` rows.
     *
     * @param array<string, string> $values
     * @return list<array<string, string>>
     */
    private static function pay(array $values): array
    {
        return array_map(static fn(string $name, string $value): array => ['NamePay' => $name, 'ValuePay' => $value], array_keys($values), array_values($values));
    }

    /**
     * @param list<LeftBehind> $left
     * @return list<string>
     */
    private static function what(array $left): array
    {
        return array_map(static fn(LeftBehind $item): string => $item->what, $left);
    }
}
