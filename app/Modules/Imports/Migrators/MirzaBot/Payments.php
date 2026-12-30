<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Records\ImportedCashbackRule;
use App\Modules\Imports\Records\ImportedMethodRule;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Imports\Survey\LeftBehind;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Drivers\Aban\AbanGateway;
use App\Modules\Payments\Drivers\AqayePardakht\AqayePardakhtGateway;
use App\Modules\Payments\Drivers\AtlasPay\AtlasPayGateway;
use App\Modules\Payments\Drivers\CubePay\CubePayGateway;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\Drivers\NowPayments\NowPaymentsGateway;
use App\Modules\Payments\Drivers\Rialit\RialitGateway;
use App\Modules\Payments\Drivers\Variza\VarizaGateway;
use App\Modules\Payments\Drivers\Zarinpal\ZarinpalGateway;
use App\Support\BankCard;
use App\Support\Money;
use App\Support\Persian;

/**
 * The ways of paying of a bot of MirzaBot's line, from its pay settings (Config::PAY): each online gateway it had switched
 * on with its key, as the shop's method of the same gateway — or, when the shop has no such driver or its form needs a
 * value the bot never kept (a dollar rate), what stays behind —; its card-to-card method's bounds and help; the
 * customers it kept from the cards, or alone showed them (`user.cardpayment`, the `showcard` default, the first payment
 * it waited for, Faoxima's blocks on every card it could show them); and the cashback it paid on a way of paying, or on
 * renewals, where the shop's rules hold it alike.
 *
 * A record's key is its place in the bot's catalogue — the card method first, then each gateway in order, then the
 * renewal cashback —, the same every run; a rule's is its customer's row.
 */
final class Payments
{
    /** The card-to-card method's key, at the first place, and its name as the owner reads it. */
    public const CARD = ImportedPaymentMethod::CARDS;
    private const CARD_NAME = 'کارت به کارت';

    /** The renewal cashback's keys, after the catalogue: everyone's, then each agent level's. */
    private const RENEWAL = 'renewal';

    /** The kinds of order a cashback on a payment comes for: what the bot sold, every one paid directly. */
    private const PAID = [OrderType::Purchase, OrderType::Renewal, OrderType::ExtraTraffic, OrderType::ExtraTime];

    /** Faoxima's cashback scopes (`…_scope`), as kinds of order; `topup`, a wallet top-up, earns no cashback here. */
    private const SCOPES = ['purchase' => OrderType::Purchase, 'extend' => OrderType::Renewal, 'volume' => OrderType::ExtraTraffic, 'time' => OrderType::ExtraTime];
    private const TOP_UP = 'topup';

    /** Faoxima's cashback for everyone (`…_target`); a first purchase or a newcomer's first days the shop's rules cannot say. */
    private const EVERYONE = ['', 'all'];

    /** The card method's help as the shop's form holds it (ManualDriver's «توضیحات»), and the bot's «none». */
    private const HELP_MAX = 1000;
    private const NO_HELP = ['0', '2'];

    /** Where AbanGateway's API is, which the bots took from the owner and the shop knows. */
    private const ABAN_HOST = 'abangateway.ir';

    /** A driver's field the bot never kept, as the owner reads it. */
    private const FIELDS = [
        'api_key' => 'کلید API',
        'ipn_secret' => "کلید \u{2068}IPN\u{2069}",
        'webhook_secret' => 'کلید امضای وب‌هوک',
    ];

    // What stays behind.
    private const NO_DRIVER = 'درگاه %s؛ این فروشگاه چنین درگاهی ندارد';
    private const MISSING = 'درگاه %s؛ %s آن در ربات قبلی نبود، خودتان در «روش‌های پرداخت» بسازیدش';
    private const CANNOT = 'درگاه %s؛ %s';
    /** CANNOT's reason for a way of paying the shop has too, whose settings are not brought. */
    private const ANEW = 'این فروشگاه هم این روش را دارد، ولی تنظیمش از ربات قبلی نمی‌آید؛ خودتان در «روش‌های پرداخت» بسازیدش';
    private const AUTO_APPROVE = 'تایید خودکار رسیدهای کارت به کارت بعد از %s؛ اینجا خاموش می‌آید';
    private const HELP_MEDIA = 'راهنمای عکس یا ویدیوی کارت به کارت';
    private const HELP_LONG = 'راهنمای کارت به کارت بلندتر از ۱۰۰۰ کاراکتر';
    private const DAILY_LIMIT = 'سقف روزانه پرداخت‌های آبان گیت وی';
    private const TOP_UPS = 'کش‌بک شارژ کیف پول (کش‌بک اینجا فقط برای خرید، تمدید و حجم و زمان اضافه است)';
    private const TARGETED = 'کش‌بک‌هایی که فقط برای اولین پرداخت یا مشتری‌های تازه بود';
    private const RENEWAL_ALL = 'کش‌بک تمدید مشتری‌های عادی (اینجا به نماینده‌هایی که کش‌بک کمتری داشتند هم می‌رسید)';
    private const SOME_CARDS = 'منع مشتری‌ها از بعضی کارت‌ها (اینجا کارت را فقط به گروه‌های مشتری می‌شود محدود کرد)';
    private const NO_AMOUNT = 'حد مبلغ پرداخت با %s، که در ربات قبلی هیچ مبلغی را نمی‌پذیرفت';
    private const UNREADABLE = '%s %s، که عدد درستی در ربات قبلی نداشت؛ خودتان در «روش‌های پرداخت» بگذاریدش';
    private const UNREADABLE_CASHBACK = 'درصد کش‌بک %s، که عدد درستی در ربات قبلی نداشت؛ خودتان در «کش‌بک» برایش قانون بسازید';
    private const LEAST = 'حداقل مبلغ پرداخت با';
    private const MOST = 'حداکثر مبلغ پرداخت با';
    private const FEE = 'کارمزد';

    // Warnings.
    private const BLOCKS = '%s مشتری در ربات قبلی کارت به کارت را نمی‌دیدند؛ با «روش‌های پرداخت» و «کارت‌های بانکی» در «لیست سیاه» روش کارت به کارت می‌آیند، وگرنه هر کارت روشن به آن‌ها هم نشان داده می‌شود.';
    private const ALLOWS = 'در ربات قبلی کارت به کارت فقط به %s مشتری نشان داده می‌شد؛ با «روش‌های پرداخت» و «کارت‌های بانکی» در «لیست سفید» روش کارت به کارت می‌آیند و روش خاموش می‌ماند تا هر کارتی که روشن کنید فقط به آن‌ها نشان داده شود؛ خود روش را که روشن کنید به همه نشان داده می‌شود. روش کارت به کارتی که فروشگاه از قبل دارد لیست سفیدش عوض نمی‌شود.';
    private const FIRST_PAYMENT = 'در ربات قبلی کارت به کارت تا اولین پرداخت موفق هر مشتری پنهان بود؛ اینجا چنین شرطی نیست، و اگر لازم است برای روش کارت به کارت «حداقل عمر حساب» بگذارید.';
    private const FIRST_PAYMENT_ALLOWS = 'در ربات قبلی کارت به کارت تا اولین پرداخت موفق هر مشتری پنهان بود؛ برای همین فقط مشتری‌هایی که پرداخت موفقی داشتند به «لیست سفید» روش کارت به کارت می‌آیند، و مشتری‌ای که اینجا اولین پرداختش را بکند خودبه‌خود به آن لیست اضافه نمی‌شود.';
    private const CARD_CHECK = 'در ربات قبلی مشتری‌ها پیش از کارت به کارت باید کارت بانکی خودشان را تایید می‌کردند؛ اینجا چنین مرحله‌ای نیست و هر مشتری‌ای که روش کارت به کارت را ببیند با آن پرداخت می‌کند.';
    private const TO_SUPPORT = 'در ربات قبلی کارت به کارت مشتری را به پیوی پشتیبانی می‌برد و شماره کارتی نشان نمی‌داد؛ اینجا شماره کارت‌ها نشان داده می‌شود، مگر «هدایت پرداخت کارت به کارت به پیوی پشتیبانی» را در «تنظیمات ربات › پرداخت کارت به کارت» روشن کنید.';
    private const CASHBACK_DIRECT = 'ربات قبلی کش‌بک هر روش پرداخت را روی هر پرداخت با آن می‌داد؛ اینجا فقط خرید، تمدید یا حجم و زمان اضافه‌ای که مستقیم با همان روش پرداخت شود کش‌بک می‌گیرد، نه شارژ کیف پول و نه خرید از کیف پول. کش‌بک‌ها خاموش می‌آیند.';
    private const RIALIT = 'حساب ریالیت اعلان پرداخت‌ها را به آدرس ربات قبلی می‌فرستد؛ پیش از روشن کردن روش ریالیت، در پنجره‌اش در «روش‌های پرداخت» «جایگزین کردن با آدرس فروشگاه» را بزنید.';

    /** @var array{methods: array<int, ImportedPaymentMethod>, cashback: array<int, ImportedCashbackRule>, left: list<LeftBehind>}|null */
    private ?array $read = null;

    /** @var array<string, array<string, true>>|null Faoxima's blocks, by customer, each with the cards they were kept from */
    private ?array $blocks = null;

    /** @var array{rules: int, blocks: int, allows: int}|null */
    private ?array $tally = null;

    /** Whether a card comes (Line::cards(), as the cards stage reads them), which the card method and its rules follow. */
    private ?bool $hasCards = null;

    /** @var array<string, true>|null The customers who paid, by Telegram id (paid()) */
    private ?array $paid = null;

    /** @var array<string, array{active: bool, listed: array<string, true>|null}>|null The bot's cards by id, as shown() reads them */
    private ?array $cards = null;

    /**
     * @param list<Gateway> $gateways The bot's online gateways, in their catalogue's order
     */
    private function __construct(
        private readonly Staged $staged,
        private readonly Config $config,
        private readonly array $gateways,
        /** Whether each cashback says whom (`…_target`) and what (`…_scope`) it is for, as Faoxima's do. */
        private readonly bool $scoped,
        /** Its payments' table, as it names it: which customers paid (`id_user`, `payment_Status` «paid»). */
        private readonly string $payments,
    ) {}

    /**
     * MirzaBot's (keyboard.php's payment keyboard, function.php's gateways): CubePay's slot held a Tronado key until
     * 2026-07-31, so only a bot keeping its settings in `config` (0.9.3, after 2026-11-12) surely has CubePay's.
     */
    public static function mirzaBot(Staged $staged): self
    {
        $config = Config::of($staged);

        return new self($staged, $config, [
            new Gateway('plisio', "\u{2068}Plisio\u{2069}", 'nowpaymentstatus', 'onnowpayment', null, ['key' => ['apinowpayment']]),
            new Gateway('nowpayment', "\u{2068}NOWPayments\u{2069}", 'statusnowpayment', '1', NowPaymentsGateway::key(), ['api_key' => ['marchent_tronseller']], ['ipn_secret'], 'nowpayment', 'cashbacknowpayment'),
            new Gateway('iranpay2', "\u{2068}CubePay\u{2069}", 'statustarnado', 'onternado', CubePayGateway::key(), ['token' => ['apiternado']], [], 'iranpay2', 'chashbackiranpay2', static fn(): array|string => $staged->count('config') === 0
                ? "تا نسخه \u{2068}0.9.3\u{2069} جای این درگاه مال \u{2068}Tronado\u{2069} هم بود و از این داده‌ها معلوم نیست کلیدش مال \u{2068}CubePay\u{2069} باشد؛ اگر هست، خودتان در «روش‌های پرداخت» بسازیدش"
                : [], fee: $config->is(Config::PAY, 'feestatusternado', 'onfeeternado') ? 'feeternado' : null),
            new Gateway('iranpay4', 'آبان گیت وی', 'statusiranpay4', 'oniranpay4', AbanGateway::key(), ['api_key' => ['apiiranpay4']], [], 'iranpay4', 'chashbackiranpay4', static fn(): array|string => self::aban($config->get(Config::PAY, 'endpointiranpay4')) ?? [], ['dailylimitiranpay4' => self::DAILY_LIMIT]),
            new Gateway('aqayepardakht', 'آقای پرداخت', 'statusaqayepardakht', 'onaqayepardakht', AqayePardakhtGateway::key(), ['pin' => ['merchant_id_aqayepardakht']], [], 'aqayepardakht', 'chashbackaqaypardokht'),
            new Gateway('zarinpal', 'زرین‌پال', 'zarinpalstatus', 'onzarinpal', ZarinpalGateway::key(), ['merchant_id' => ['merchant_zarinpal']], [], 'zarinpal', 'chashbackzarinpal'),
            new Gateway('variza', 'واریزا', 'variza_status', 'onvariza', VarizaGateway::key(), ['api_key' => ['variza_api_token'], 'webhook_secret' => ['variza_webhook_secret']], ['webhook_secret'], 'variza', 'chashbackvariza'),
            new Gateway('digitaltron', "پرداخت مستقیم ترون (\u{2068}TRX\u{2069})", 'digistatus', 'ondigi', null, ['address' => ['walletaddress']], more: static fn(): string => self::ANEW),
            new Gateway('iranpay1', "\u{2068}Tetra98\u{2069}", 'statusSwapWallet', 'onSwapinoBot', null, ['key' => ['marchent_floypay']]),
            new Gateway('iranpay3', "درگاه پرداخت ریالی (\u{2068}melorinabeauty\u{2069})", 'statusiranpay3', 'oniranpay3', null, ['key' => ['apiiranpay']]),
            new Gateway('star', "\u{2068}Telegram Stars\u{2069}", 'statusstar', '1', null, more: static fn(): string => self::ANEW),
            self::unverified(),
        ], false, 'payment_report');
    }

    /**
     * Faoxima's (src/Telegram/Keyboard/PaymentMethods.php, src/Payments/Gateways): its `statustarnado` is still Tronado's,
     * its CubePay its own; its BluPal (blupal.net) is not the shop's Bluepal (bluepal.ir).
     */
    public static function faoxima(Staged $staged): self
    {
        $config = Config::of($staged);

        return new self($staged, $config, [
            new Gateway('plisio', "\u{2068}Plisio\u{2069}", 'nowpaymentstatus', 'onnowpayment', null, ['key' => ['api_plisio', 'apinowpayment']]),
            new Gateway('nowpayment', "\u{2068}NOWPayments\u{2069}", 'statusnowpayment', '1', NowPaymentsGateway::key(), ['api_key' => ['api_nowpayment', 'marchent_tronseller'], 'ipn_secret' => ['nowpayment_ipn_secret']], ['ipn_secret'], 'nowpayment', 'cashbacknowpayment'),
            new Gateway('cubepay', "\u{2068}CubePay\u{2069}", 'statuscubepay', 'oncubepay', CubePayGateway::key(), ['token' => ['apicubepay']], [], 'cubepay', 'chashbackcubepay', fee: 'feecubepay'),
            new Gateway('abangateway', 'آبان گیت وی', 'statusabangateway', 'onabangateway', AbanGateway::key(), ['api_key' => ['apiabangateway']], [], 'abangateway', 'chashbackabangateway', static fn(): array|string => self::aban($config->get(Config::PAY, 'urlabangateway')) ?? []),
            new Gateway('atlaspay', 'اطلس‌پی', 'statusatlaspay', 'onatlaspay', AtlasPayGateway::key(), ['api_key' => ['apiatlaspay']], [], 'atlaspay', 'chashbackatlaspay'),
            new Gateway('rialit', 'ریالیت', 'statusrialit', 'onrialit', RialitGateway::key(), ['api_key' => ['apirialit']], [], 'rialit', 'chashbackrialit'),
            new Gateway('variza', 'واریزا', 'statusvariza', 'onvariza', VarizaGateway::key(), ['api_key' => ['apivariza'], 'webhook_secret' => ['variza_webhook_secret']], ['webhook_secret'], 'variza', 'chashbackvariza'),
            new Gateway('zarinpal', 'زرین‌پال', 'zarinpalstatus', 'onzarinpal', ZarinpalGateway::key(), ['merchant_id' => ['merchant_zarinpal']], [], 'zarinpal', 'chashbackzarinpal'),
            new Gateway('iranpay2', "\u{2068}Tronado\u{2069}", 'statustarnado', 'onternado', null, ['key' => ['apiternado']]),
            new Gateway('tonpay', 'تون‌پی', 'statustonpay', 'ontonpay', null, ['key' => ['apitonpay']]),
            new Gateway('tetraminator', 'تترامیناتور', 'statustetraminator', 'ontetraminator', null, ['key' => ['apitetraminator']]),
            new Gateway('blupal', "بلوپال (\u{2068}blupal.net\u{2069})", 'statusblupal', 'onblupal', null, ['key' => ['apiblupal']], more: static fn(): string => "«بلو پال» این فروشگاه (\u{2068}bluepal.ir\u{2069}) سرویس دیگری است"),
            new Gateway('digitaltron', 'واریز رمزارز ترون', 'digistatus', 'ondigi', null, ['address' => ['walletaddress']], more: static fn(): string => self::ANEW),
            new Gateway('star', "\u{2068}Telegram Stars\u{2069}", 'statusstar', '1', null, more: static fn(): string => self::ANEW),
            self::unverified(),
        ], true, 'Payment_report');
    }

    /** Both bots' «درگاه ریالی» without a verification (`paymentstatussnotverify`): a button the shop has nothing like. */
    private static function unverified(): Gateway
    {
        return new Gateway('paymentnotverify', 'ریالی بدون تایید', 'paymentstatussnotverify', 'onverifypay', null);
    }

    /**
     * The ways of paying that come: the card method's settings (while the bot had cards, which the cards stage brings),
     * then each gateway it had switched on with its key and whose driver's form has all it needs.
     *
     * @return iterable<int, ImportedPaymentMethod>
     */
    public function methods(int $after = 0): iterable
    {
        foreach ($this->read()['methods'] as $place => $method) {
            if ($place > $after) {
                yield $place => $method;
            }
        }
    }

    /**
     * Who the card method is closed to, or open to alone, by their row: a customer the bot showed no card (`cardpayment`
     * not 1) blocked, while it showed them to newcomers (`showcard`); while it did not, a customer it showed them to
     * allowed — when its card method was on at all, and, while it hid them until a first payment (`checkpaycartfirst`),
     * only one who had paid —; and a customer Faoxima kept from every card they could see blocked either way.
     *
     * @return iterable<int, ImportedMethodRule>
     */
    public function rules(int $after = 0): iterable
    {
        if (!$this->hasCards()) {
            return;
        }
        $people = People::of($this->staged);
        foreach ($this->staged->rows('user', $after) as $seq => $row) {
            $allow = $this->cardRule($row);
            if ($allow === null) {
                continue;
            }
            $customer = $people->customer($row);
            if ($customer->key !== '') {
                yield $seq => new ImportedMethodRule(self::CARD . ':' . $customer->key, $customer->key, self::CARD, $allow, $customer->reseller);
            }
        }
    }

    /**
     * The cashback that comes: each way of paying's that came (the card method's while it was on), for what the bot paid
     * it on — a top-up aside —, and the renewals' for everyone or an agent level.
     *
     * @return iterable<int, ImportedCashbackRule>
     */
    public function cashback(int $after = 0): iterable
    {
        foreach ($this->read()['cashback'] as $place => $rule) {
            if ($place > $after) {
                yield $place => $rule;
            }
        }
    }

    /**
     * The survey's counts, as the generators yield them.
     *
     * @return array{payment_methods: int, method_rules: int, cashback: int}
     */
    public function counts(): array
    {
        return ['payment_methods' => count($this->read()['methods']), 'method_rules' => $this->tally()['rules'], 'cashback' => count($this->read()['cashback'])];
    }

    /** @return list<LeftBehind> What of the bot's ways of paying, their rules and its cashback never comes. */
    public function left(): array
    {
        $left = $this->read()['left'];
        $partial = 0;
        foreach (!$this->hasCards() ? [] : $this->blocks() as $user => $cards) {
            $partial += !$this->everywhere((string) $user, $cards) ? 1 : 0;
        }
        if ($partial > 0) {
            $left[] = new LeftBehind(self::SOME_CARDS, $partial);
        }

        return $left;
    }

    /** @return list<string> What the owner should know first, in their words. */
    public function warnings(): array
    {
        ['blocks' => $blocks, 'allows' => $allows] = $this->tally();
        $read = $this->read();
        $direct = array_filter($read['cashback'], static fn(ImportedCashbackRule $rule): bool => $rule->methodKey !== null);
        $rialit = array_filter($read['methods'], static fn(ImportedPaymentMethod $method): bool => $method->driver === RialitGateway::key());
        // What the bot's card-to-card asked or did that the shop's does not, while it showed it at all.
        $cards = $this->cardsOn();
        $firstPayment = $cards && isset($read['methods'][1]) && $this->firstPayment();

        return array_values(array_filter([
            $blocks > 0 ? sprintf(self::BLOCKS, Persian::number($blocks)) : null,
            $allows > 0 ? sprintf(self::ALLOWS, Persian::number($allows)) : null,
            // An allow lets a customer past «حداقل عمر حساب», so while allows come they come only for those who paid.
            $firstPayment ? ($this->allowing() ? self::FIRST_PAYMENT_ALLOWS : self::FIRST_PAYMENT) : null,
            $cards && $this->config->is(Config::SETTING, 'card_verify_status', 'oncardverify') ? self::CARD_CHECK : null,
            $cards && $this->config->is(Config::PAY, 'Cartstatuspv', 'oncardpv') ? self::TO_SUPPORT : null,
            $direct !== [] ? self::CASHBACK_DIRECT : null,
            $rialit !== [] ? self::RIALIT : null,
        ]));
    }

    /**
     * The rules counted once: all of them, and the blocks and allows of the bot's own customers (a reseller bot's come
     * only with its switch).
     *
     * @return array{rules: int, blocks: int, allows: int}
     */
    private function tally(): array
    {
        if ($this->tally === null) {
            $this->tally = ['rules' => 0, 'blocks' => 0, 'allows' => 0];
            foreach ($this->rules() as $rule) {
                $this->tally['rules']++;
                if ($rule->reseller === null) {
                    $this->tally[$rule->allow ? 'allows' : 'blocks']++;
                }
            }
        }

        return $this->tally;
    }

    /**
     * Every record and what stays behind, read once.
     *
     * @return array{methods: array<int, ImportedPaymentMethod>, cashback: array<int, ImportedCashbackRule>, left: list<LeftBehind>}
     */
    private function read(): array
    {
        if ($this->read !== null) {
            return $this->read;
        }
        $methods = [];
        $cashback = [];
        $left = [];
        $topUps = 0;
        $targeted = 0;

        $card = $this->card($left);
        if ($card !== null) {
            $methods[1] = $card;
            if ($this->cardsOn()) {
                $cashback[1] = $this->paidBack(self::CARD, self::CARD_NAME, 'chashbackcart', $topUps, $targeted, $left);
            }
        }
        foreach ($this->gateways as $index => $gateway) {
            $place = $index + 2;
            $judged = $this->judge($gateway, $left);
            if (is_string($judged)) {
                $left[] = new LeftBehind($judged, 1);
            } elseif ($judged !== null) {
                $methods[$place] = $judged;
                $cashback[$place] = $gateway->cashback === null ? null : $this->paidBack($gateway->slot, $gateway->name, $gateway->cashback, $topUps, $targeted, $left);
                foreach ($gateway->unkept as $setting => $what) {
                    if (self::positive($this->config->get(Config::PAY, $setting)) !== null) {
                        $left[] = new LeftBehind($what, 1);
                    }
                }
            }
        }
        foreach ($this->renewals(count($this->gateways) + 2, $left, $targeted) as $place => $rule) {
            $cashback[$place] = $rule;
        }
        if ($topUps > 0) {
            $left[] = new LeftBehind(self::TOP_UPS, $topUps);
        }
        if ($targeted > 0) {
            $left[] = new LeftBehind(self::TARGETED, $targeted);
        }

        return $this->read = ['methods' => $methods, 'cashback' => array_filter($cashback), 'left' => $left];
    }

    /**
     * The card method's settings, while the bot had cards: its bounds and its help in words; an automatic approval, or a
     * help in pictures, stays behind (`$left`).
     *
     * @param list<LeftBehind> $left
     */
    private function card(array &$left): ?ImportedPaymentMethod
    {
        if (!$this->hasCards()) {
            return null;
        }
        if ($this->config->is(Config::PAY, 'autoconfirmcart', 'onauto')) {
            $left[] = new LeftBehind(sprintf(self::AUTO_APPROVE, Persian::minutes(max(0, (int) $this->config->int(Config::SETTING, 'timeauto_not_verify')))), 1);
        }
        $help = $this->config->get(Config::PAY, 'helpcart');
        $config = [];
        if ($help !== null && !in_array($help, self::NO_HELP, true)) {
            $data = Cell::json($help);
            $text = is_string($data['text'] ?? null) ? trim(html_entity_decode(strip_tags($data['text']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
            if (($data['type'] ?? null) !== 'text') {
                $left[] = new LeftBehind(self::HELP_MEDIA, 1);
            } elseif (mb_strlen($text) > self::HELP_MAX) {
                $left[] = new LeftBehind(self::HELP_LONG, 1);
            } elseif ($text !== '') {
                $config['instructions'] = $text;
            }
        }
        [$min, $max] = $this->bounds('cart', self::CARD_NAME, $left);

        return new ImportedPaymentMethod(self::CARD, ManualGateway::key(), $config, $min, $max);
    }

    /**
     * A gateway as it comes (its record), why it does not (in the owner's words), or null when the bot never had it:
     * switched off, or without its key. Bounds it took no amount within, and a bound or a fee that is no number, stay
     * behind (`$left`).
     *
     * @param list<LeftBehind> $left
     */
    private function judge(Gateway $gateway, array &$left): ImportedPaymentMethod|string|null
    {
        if (!$this->config->is(Config::PAY, $gateway->switch, $gateway->on)) {
            return null;
        }
        $values = [];
        foreach ($gateway->fields as $field => $settings) {
            $value = $this->setting($settings);
            if ($value !== null) {
                $values[$field] = $value;
            }
        }
        $key = array_key_first($gateway->fields);
        if ($key !== null && !isset($values[$key])) {
            return null;
        }
        $more = $gateway->more === null ? [] : ($gateway->more)();
        if ($gateway->driver === null) {
            return is_string($more) ? sprintf(self::CANNOT, $gateway->name, $more) : sprintf(self::NO_DRIVER, $gateway->name);
        }
        $missing = array_values(array_diff($gateway->required, array_keys($values)));
        if ($missing !== []) {
            return sprintf(self::MISSING, $gateway->name, self::both(array_map(static fn(string $field): string => self::FIELDS[$field] ?? $field, $missing)));
        }
        if (is_string($more)) {
            return sprintf(self::CANNOT, $gateway->name, $more);
        }
        if ($gateway->fee !== null) {
            $more += self::fee($this->figure($gateway->fee, self::FEE, $gateway->name, $left));
        }
        [$min, $max] = $gateway->bounds === null ? [null, null] : $this->bounds($gateway->bounds, $gateway->name, $left);

        return new ImportedPaymentMethod($gateway->slot, $gateway->driver, $more + $values, $min, $max);
    }

    /**
     * A way of paying's cashback (`$setting`, a percent): for what the bot paid it on — every payment by it; for Faoxima,
     * the kinds its scope names, and only one for everyone —, a top-up aside (`$topUps` counts those it took in); null
     * when there is none, or nothing of it the shop's rules can hold (`$targeted` counts one for a first purchase or for
     * newcomers alone). A percent that is no number is named under the method's `$name` (`$left`).
     *
     * @param list<LeftBehind> $left
     */
    private function paidBack(string $methodKey, string $name, string $setting, int &$topUps, int &$targeted, array &$left): ?ImportedCashbackRule
    {
        $value = $this->config->get(Config::PAY, $setting);
        if (!Cell::readable($value)) {
            $left[] = new LeftBehind(sprintf(self::UNREADABLE_CASHBACK, $name), 1);
        }
        $percent = self::positive($value);
        if ($percent === null) {
            return null;
        }
        $types = self::PAID;
        $topUp = true;
        if ($this->scoped) {
            if (!in_array(strtolower((string) $this->config->get(Config::PAY, $setting . '_target')), self::EVERYONE, true)) {
                $targeted++;

                return null;
            }
            [$types, $topUp] = self::scope($this->config->get(Config::PAY, $setting . '_scope'));
        }
        $topUps += $topUp ? 1 : 0;

        return $types === [] ? null : new ImportedCashbackRule('cashback:' . $methodKey, $percent, $methodKey, array_map(static fn(OrderType $type): string => $type->value, $types));
    }

    /**
     * The renewals' cashback (`chashbackextend` for customers, `chashbackextend_agent` for each agent level), from place
     * `$place` on: the customers' as everyone's — only while no agent level the bot has took less, as everyone's here
     * reaches agents too (else it stays behind, `$left`) —, and an agent level's above it as its group's. Faoxima's for
     * everyone (`chashbackextend_target`) and on renewals (`chashbackextend_scope`) only.
     *
     * @param list<LeftBehind> $left
     * @return array<int, ImportedCashbackRule>
     */
    private function renewals(int $place, array &$left, int &$targeted): array
    {
        $everyones = $this->config->get(Config::SHOP, 'chashbackextend');
        $customers = self::positive($everyones);
        $agents = $this->config->json(Config::SHOP, 'chashbackextend_agent');
        $kept = array_map(static fn(string $level): ?string => is_scalar($agents[$level] ?? null) ? (string) $agents[$level] : null, array_combine(Twins::TIERS, Twins::TIERS));
        $levels = array_map(self::positive(...), $kept);
        foreach (['تمدید مشتری‌ها' => [$everyones], 'تمدید نماینده‌ها' => array_values($kept)] as $whose => $values) {
            if (!Cell::readable(...$values)) {
                $left[] = new LeftBehind(sprintf(self::UNREADABLE_CASHBACK, $whose), 1);
            }
        }
        if ($customers === null && array_filter($levels) === []) {
            return [];
        }
        if ($this->scoped) {
            if (!in_array(strtolower((string) $this->config->get(Config::SHOP, 'chashbackextend_target')), self::EVERYONE, true)) {
                $targeted++;

                return [];
            }
            $scope = $this->config->get(Config::SHOP, 'chashbackextend_scope');
            if (!in_array(OrderType::Renewal, self::scope($scope)[0], true)) {
                return [];
            }
        }
        $present = People::of($this->staged)->census()->groups;
        $renewal = [OrderType::Renewal->value];
        $rules = [];
        $forAll = $customers !== null;
        foreach (Twins::TIERS as $level) {
            if ($customers !== null && isset($present[People::GROUPS[$level]]) && bccomp($levels[$level] ?? '0', $customers, 6) < 0) {
                $forAll = false;
            }
        }
        if ($customers !== null && $forAll) {
            $rules[$place] = new ImportedCashbackRule(self::RENEWAL, $customers, null, $renewal);
        } elseif ($customers !== null) {
            $left[] = new LeftBehind(self::RENEWAL_ALL, 1);
        }
        foreach (Twins::TIERS as $index => $level) {
            $percent = $levels[$level];
            $group = People::GROUPS[$level];
            if ($percent !== null && isset($present[$group]) && !($forAll && bccomp($percent, (string) $customers, 6) <= 0)) {
                $rules[$place + 1 + $index] = new ImportedCashbackRule(self::RENEWAL . ':' . $level, $percent, null, $renewal, $group);
            }
        }

        return $rules;
    }

    /**
     * Whether a card comes: the card method and its rules come with the one the cards stage makes, never without — a
     * card it refuses for its number (CardWriter) makes none, and leaves no rule a row of its own for its method.
     */
    private function hasCards(): bool
    {
        if ($this->hasCards === null) {
            $this->hasCards = false;
            foreach (Line::cards($this->staged, 0) as $card) {
                if (BankCard::isValid(BankCard::normalize($card->number))) {
                    return $this->hasCards = true;
                }
            }
        }

        return $this->hasCards;
    }

    /**
     * The card rule of a customer's row, as rules() says: false a block, true an allow, null none.
     *
     * @param array<string, ?string> $row
     */
    private function cardRule(array $row): ?bool
    {
        $key = trim((string) ($row['id'] ?? ''));
        if ($key !== '' && isset($this->blocks()[$key]) && $this->everywhere($key, $this->blocks()[$key])) {
            return false;
        }
        // A bot without the column (an old one) showed the cards to everyone it showed them to.
        $sees = ($row['cardpayment'] ?? null) === null || trim((string) $row['cardpayment']) === '1';
        if ($this->config->get(Config::SETTING, 'showcard') === '0') {
            // Hidden until a first payment, a customer who never paid never saw them (keyboard.php, PaymentMethods.php).
            return $sees && $this->allowing() && (!$this->firstPayment() || isset($this->paid()[$key])) ? true : null;
        }

        return $sees ? null : false;
    }

    /** Whether the cards were shown only to whom the bot let see them (`showcard` 0), its card method on: allows come. */
    private function allowing(): bool
    {
        return $this->config->get(Config::SETTING, 'showcard') === '0' && $this->cardsOn();
    }

    /** Whether the bot's card-to-card was switched on at all. */
    private function cardsOn(): bool
    {
        return $this->config->is(Config::PAY, 'Cartstatus', 'oncard');
    }

    /** Whether the bot hid its card-to-card from a customer until their first paid payment (`checkpaycartfirst`). */
    private function firstPayment(): bool
    {
        return $this->config->is(Config::PAY, 'checkpaycartfirst', 'onpayverify');
    }

    /**
     * The customers with a paid payment, as the bots counted them (`id_user`, `payment_Status` «paid», whichever bot it
     * was paid in) — none while the column is not staged: no allow then rather than one the bot never gave.
     *
     * @return array<string, true>
     */
    private function paid(): array
    {
        if ($this->paid === null) {
            $this->paid = [];
            foreach ($this->staged->rows($this->payments) as $row) {
                $user = Cell::text($row['id_user'] ?? null);
                if ($user !== null && strtolower(trim((string) ($row['payment_Status'] ?? ''))) === 'paid') {
                    $this->paid[$user] = true;
                }
            }
        }

        return $this->paid;
    }

    /**
     * Faoxima's blocks (`user_card_block`), by customer, each with the cards they were kept from.
     *
     * @return array<string, array<string, true>>
     */
    private function blocks(): array
    {
        if ($this->blocks === null) {
            $this->blocks = [];
            foreach ($this->staged->rows('user_card_block') as $row) {
                $user = Cell::text($row['user_id'] ?? null);
                $card = Cell::text($row['card_id'] ?? null);
                if ($user !== null && $card !== null) {
                    $this->blocks[$user][$card] = true;
                }
            }
        }

        return $this->blocks;
    }

    /**
     * Whether a customer was kept from every card the bot could show them (`$cards`, those they were kept from).
     *
     * @param array<string, true> $cards
     */
    private function everywhere(string $user, array $cards): bool
    {
        $seen = $this->shown($user);

        return $seen !== [] && array_diff($seen, array_keys($cards)) === [];
    }

    /**
     * The cards Faoxima could show a customer, their blocks aside (Card.php): an active one listed for nobody or for them
     * among others (`card_whitelist`), an inactive one only listed for them. A card without `is_active` is active; one
     * whose number would not come is left out.
     *
     * @return list<string>
     */
    private function shown(string $user): array
    {
        if ($this->cards === null) {
            $listed = [];
            foreach ($this->staged->rows('card_whitelist') as $row) {
                $card = Cell::text($row['card_id'] ?? null);
                $listedFor = Cell::text($row['user_id'] ?? null);
                if ($card !== null && $listedFor !== null) {
                    $listed[$card][$listedFor] = true;
                }
            }
            $this->cards = [];
            foreach ($this->staged->all('card_number') as $row) {
                $card = Cell::text($row['id'] ?? null);
                // A number the cards stage refuses never comes, so the shop's cards are only the valid ones.
                if ($card !== null && BankCard::isValid(BankCard::normalize((string) ($row['cardnumber'] ?? '')))) {
                    $this->cards[$card] = ['active' => Cell::text($row['is_active'] ?? null) !== '0', 'listed' => $listed[$card] ?? null];
                }
            }
        }
        $seen = [];
        foreach ($this->cards as $card => ['active' => $active, 'listed' => $listed]) {
            if ($active ? $listed === null || isset($listed[$user]) : isset($listed[$user])) {
                $seen[] = (string) $card;
            }
        }

        return $seen;
    }

    /**
     * A way of paying's bounds (`minbalance…`, `maxbalance…`), as bound() takes each. Bounds the bot took no amount
     * within — crossed, or one taking none — come as neither and stay behind (`$left`, under the method's `$name`), as one
     * that is no number does (figure()): the method comes switched off all the same, for the owner to set them.
     *
     * @param list<LeftBehind> $left
     * @return array{0: ?string, 1: ?string}
     */
    private function bounds(string $suffix, string $name, array &$left): array
    {
        $min = self::bound($this->figure('minbalance' . $suffix, self::LEAST, $name, $left), false);
        $max = self::bound($this->figure('maxbalance' . $suffix, self::MOST, $name, $left), true);
        if ($min === false || $max === false || ($min !== null && $max !== null && Money::compare($min, $max) > 0)) {
            $left[] = new LeftBehind(sprintf(self::NO_AMOUNT, $name), 1);

            return [null, null];
        }

        return [$min, $max];
    }

    /**
     * A figure of a way of paying (`$setting`); null for none, or for what is no number, which stays behind (`$left`)
     * under what it is (`$what`) and the method's name.
     *
     * @param list<LeftBehind> $left
     */
    private function figure(string $setting, string $what, string $name, array &$left): ?string
    {
        $value = $this->config->get(Config::PAY, $setting);
        if (Cell::readable($value)) {
            return $value;
        }
        $left[] = new LeftBehind(sprintf(self::UNREADABLE, $what, $name), 1);

        return null;
    }

    /**
     * A bound in whole Toman, as the shop's form takes it — a fraction rounded inward (a minimum up, a maximum down),
     * which keeps every whole amount the bot took —; null for none (blank or no number, a minimum of 0 or below, a
     * maximum above Money::AMOUNT_MAX); false for one that took no amount at all (a maximum below 1, a minimum above
     * Money::AMOUNT_MAX), as the bots compared an amount with it.
     */
    private static function bound(?string $value, bool $upper): string|false|null
    {
        $number = Cell::number($value);
        if ($number === null) {
            return null;
        }
        $whole = bcadd($number, '0', 0);
        if ($upper) {
            return bccomp($number, '1', 6) < 0 ? false : (Money::compare($whole, (string) Money::AMOUNT_MAX) > 0 ? null : $whole);
        }
        if (bccomp($number, '0', 6) <= 0) {
            return null;
        }
        $whole = bccomp($number, $whole, 6) > 0 ? bcadd($whole, '1', 0) : $whole;

        return Money::compare($whole, (string) Money::AMOUNT_MAX) > 0 ? false : $whole;
    }

    /**
     * A number above 0 in its plainest digits; null for none, 0 or anything that is no number.
     *
     * @return numeric-string|null
     */
    private static function positive(?string $value): ?string
    {
        $number = Cell::number($value);

        return $number !== null && bccomp($number, '0', 6) > 0 ? $number : null;
    }

    /**
     * The first of `$settings` set to something but the bot's «0» for none.
     *
     * @param list<string> $settings
     */
    private function setting(array $settings): ?string
    {
        foreach ($settings as $setting) {
            $value = $this->config->get(Config::PAY, $setting);
            if ($value !== null && $value !== '0') {
                return $value;
            }
        }

        return null;
    }

    /**
     * CubePay's fee as the bots took it (`feeternado`, `feecubepay`): up to 100 a percent added to the sum, above it Toman
     * added; as its form takes it.
     *
     * @return array<string, string>
     */
    private static function fee(?string $value): array
    {
        $fee = self::positive($value);
        if ($fee === null) {
            return [];
        }

        return bccomp($fee, '100', 6) <= 0 ? ['fee_percent' => $fee] : ['fee_fixed' => Money::digits($fee)];
    }

    /** Why an AbanGateway the bot reached at `$endpoint` is not the one the shop knows; null when it is. */
    private static function aban(?string $endpoint): ?string
    {
        $host = $endpoint === null ? null : parse_url($endpoint, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return 'آدرس درگاهش در ربات قبلی نبود';
        }
        $host = strtolower($host);

        return $host === self::ABAN_HOST || str_ends_with($host, '.' . self::ABAN_HOST) ? null : "آدرس درگاهش (\u{2068}{$host}\u{2069}) مال آبان گیت وی نیست";
    }

    /**
     * Faoxima's cashback scope as kinds of order, and whether it took in top-ups: blank or `all` every one.
     *
     * @return array{0: list<OrderType>, 1: bool}
     */
    private static function scope(?string $value): array
    {
        $scopes = array_map(strtolower(...), Cell::list($value));
        if ($scopes === [] || in_array('all', $scopes, true)) {
            return [self::PAID, true];
        }

        return [array_values(array_filter(array_map(static fn(string $scope): ?OrderType => self::SCOPES[$scope] ?? null, $scopes))), in_array(self::TOP_UP, $scopes, true)];
    }

    /**
     * Words joined as the owner reads them: «a، b و c».
     *
     * @param list<string> $words
     */
    private static function both(array $words): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode('، ', $words) . ' و ' . $last;
    }
}
