<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Handlers\AgencyHandler;
use App\Modules\Telegram\Handlers\CustomServiceHandler;
use App\Modules\Telegram\Handlers\DiscountCodeHandler;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\GiftChoiceHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Handlers\WalletTransferHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Reports\ReportSender;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TextCatalog;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletTransfers;
use App\Support\JalaliMonth;
use App\Support\Money;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Monolog\Level;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;
use Tests\Support\GiftRows;
use Tests\Support\PaysOnChain;

/**
 * The leak walk of «نمایش قیمت»: customers read the shop's styles, admins full Toman. A sentinel style — Rial, four zeros
 * dropped, «XQ», a unit no real text holds — on every customer surface, then the customer's paths walked: the bot, the
 * notices a task sends (with their feed and email copies), the Store API through both doors. No customer text may say
 * «تومان» or a full-Toman amount but at the sites listed here, each with its reason; what admins read (the panel, the
 * bot's «⚙️ مدیریت», the report group) says full Toman and never the sentinel.
 *
 * Every bot text with a money variable (TextCatalog::MONEY_VARIABLES) is worded as its default with a tag around each such
 * variable, so the walk knows each text it rendered and judges each amount by its variable: a sum to pay exactly in full
 * Toman, money about to move in the style with the full Toman beside it, any other in the style. A text with money that
 * no walk renders is excused here with its reason, or the catalog test fails — so a text added with money is walked or
 * said why not. A leak found and not yet fixed is pinned (file:line, the path that shows it): the walk is then incomplete
 * until it is fixed, and a pin that no longer reproduces fails.
 */
final class PriceLeakWalkTest extends HttpTestCase
{
    use GiftRows;
    use PaysOnChain;

    /** The sentinel's unit, and the sentinel itself on every customer surface; the main style stays full Toman. */
    private const UNIT = 'XQ';
    private const SENTINEL = [
        'price_custom_currency' => 'rial',
        'price_custom_zeros' => 4,
        'price_custom_unit' => self::UNIT,
        'price_bot_messages' => 'custom',
        'price_bot_buttons' => 'custom',
        'price_web' => 'custom',
    ];

    /** An agent's own shop's sentinel unit: the main shop's never shows there, nor the agent shop's in the main one. */
    private const AGENT_UNIT = 'YQ';

    /** The chats of the walk: the customer, a friend, an agent; and the report group and the owner, whose chats are admins'. */
    private const ALI = self::TELEGRAM_ID;
    private const SARA = 7070;
    private const AGENT = 5252;
    private const OWNER = 7001;

    /** A wheel slice as its admin labelled it — their own words, which say «تومان» — and the wheel's spin. */
    private const SLICE = 'جایزه ۱۲ هزار تومان';
    private const SPIN = 'wheel:spin';

    /** What the Store API says of an amount it reads that is no whole Toman (Validation::notWholeToman()): its unit by name. */
    private const NOT_WHOLE = 'را به تومان و بدون اعشار بنویسید';
    private const NOT_WHOLE_AMOUNT = 'مبلغ (amount) ' . self::NOT_WHOLE . '.';

    /** A tag around a money variable's value in a text's wording: ⟨text's case index.variable:value⟩. */
    private const TAG = '/⟨(\d+)\.([a-z_]+):([^⟨⟩]*)⟩/u';

    /** An amount as Money::format() writes it, alone. */
    private const FULL_TOMAN = '/^-?[۰-۹][۰-۹٬]* ' . Money::UNIT . '$/u';

    /**
     * Money about to move, as Messages::moved() confirms it in a style that is not full Toman: the sentinel,
     * the full Toman beside it.
     */
    private const MOVED_SHAPE = "/^\u{2068}[۰-۹٬٫]+ {unit}\u{2069} \\([۰-۹٬]+ " . Money::UNIT . '\)$/u';

    /**
     * A Persian number grouped by three that neither the sentinel nor a unit of something else (GB, days, devices)
     * follows: an amount in full Toman, its unit dropped.
     */
    private const GROUPED = '/(?<![۰-۹٬٫])[۰-۹]{1,3}(?:٬[۰-۹]{3})+(?![۰-۹٬٫])(?! (?:{unit}|گیگ|روز|کاربر|ساعت))/u';

    /** The money variables whose value is words around amounts (the amounts inside them tagged parts of their own). */
    private const SENTENCES = ['gateway_fee', 'history', 'terms', 'levels', 'tiers', 'typed', 'given', 'tier_climb', 'draw_prize', 'gifts', 'gift_words'];

    /**
     * The texts whose `%amount%` is a sum to pay exactly, each with why it stays full Toman — with EXACT_FEE's,
     * TextCatalog::EXACT_AMOUNTS, no more, no less. The digits to copy beside them (`%amount_rial%`, `%amount_digits%`, «کپی مبلغ») are
     * Latin digits, which no rule here reads: exact as they are.
     */
    private const EXACT = [
        'card_instructions' => 'the card transfer: the customer pays exactly this, its Rial digits to copy beside it',
        'card_to_support' => 'the card transfer taken in support\'s chat: the exact sum to pay',
        'card_to_support_auto' => 'the exact sum the bank SMS must show to approve it automatically',
        'pay_online' => 'the gateway\'s sum, its unique Toman included: the page asks exactly this',
        'pay_coin' => 'the order\'s Toman beside the exact amount of the coin to send',
        'payment_reminder' => 'a pending card payment\'s sum, as its invoice asked it',
        'payment_reminder_to_support' => 'a pending card payment\'s sum taken in support\'s chat',
        'payment_reminder_rejected' => 'a rejected payment\'s sum to pay again',
    ];

    /**
     * A sum to pay exactly that is not an `%amount%`: the gateway's fee inside the exact PayOnline line, full Toman like the
     * sum it belongs to — by text, its variable and why.
     */
    private const EXACT_FEE = [
        'pay_online_fee' => ['fee', 'the gateway\'s fee inside the exact PayOnline line: full Toman, like the sum it belongs to'],
    ];

    /** The texts whose `%amount%` is money a customer typed and is about to move — TextCatalog::MOVED_AMOUNTS. */
    private const MOVED = [
        'topup_checkout' => 'a top-up typed in the unit shown, confirmed in full Toman beside it',
        'wallet_send_confirm' => 'a transfer typed in the unit shown, confirmed in full Toman beside it',
    ];

    /** The bot texts with money each walk renders — each walk fails when it does not render one of its own. */
    private const WALKED = [
        'shop' => [
            'plan_button', 'plan_details', 'plan_sale', 'plan_first_purchase', 'checkout', 'checkout_discount',
            'checkout_before_discount', 'pay_insufficient', 'card_instructions', 'card_to_support', 'card_to_support_auto',
            'pay_online', 'pay_online_fee', 'pay_coin',
        ],
        'gifts' => [
            'plan_gifts', 'plan_gifts_some_servers', 'gift_offer', 'gift_choice', 'gift_box', 'checkout_gifts', 'checkout_gift_picked',
            'checkout_gift_button', 'checkout_gift_chosen', 'order_gifts', 'order_gift_due', 'order_gift_box',
            'order_gift_not_given', 'discount_code_own_button', 'renew_early_gifts',
        ],
        'wallet' => [
            'wallet_balance', 'wallet_history', 'wallet_history_credit', 'wallet_history_debit', 'loyalty_tier_line',
            'loyalty_tier_climb', 'loyalty_no_tier', 'plan_tier_discount', 'plan_personal_discount', 'topup_pick', 'topup_ask',
            'topup_invalid', 'topup_checkout', 'wallet_send_ask', 'wallet_send_amount', 'wallet_send_amount_invalid',
            'wallet_send_confirm', 'wallet_send_done', 'wallet_received',
        ],
        'rewards' => [
            'referral_screen', 'referral_terms_gift_both', 'referral_terms_gift_you', 'referral_terms_gift_friend',
            'wheel_cost', 'wheel_won', 'wheel_given_wallet', 'wheel_short', 'gift_code_wallet',
        ],
        'service' => [
            'extra_traffic_menu', 'extra_traffic_typed', 'extra_option', 'extra_traffic_checkout', 'extra_time_menu',
            'extra_time_typed', 'extra_time_checkout', 'extra_devices_menu', 'extra_devices_typed', 'extra_devices_checkout',
            'renew_checkout', 'plan_button', 'auto_renew_enabled', 'custom_traffic', 'custom_days', 'custom_tier', 'custom_checkout',
            'custom_renew_traffic', 'custom_renew_days', 'renew_current_plan',
        ],
        'agent' => [
            'agency_terms', 'agency_level_line', 'agency_panel', 'agency_month_line', 'agency_traffic',
            'agency_traffic_button', 'agency_traffic_checkout', 'wallet_credit', 'plan_agent_price',
        ],
        'notices' => [
            'wallet_charged', 'referral_commission', 'cashback_earned', 'payment_refunded', 'cashback_taken_back',
            'payment_refunded_gift_money', 'payment_refunded_gifts', 'purchase_gifts',
            'topup_refunded', 'referral_commission_back', 'topup_refunded_undelivered', 'payment_credited', 'payment_reminder',
            'payment_reminder_to_support', 'payment_reminder_rejected', 'service_deleted_refund', 'auto_renewed',
            'auto_renew_short', 'usage_low', 'usage_off', 'usage_on', 'service_enabled_still_off', 'referral_start_gift_referrer', 'referral_start_gift_invitee',
            'agency_approved', 'agency_changed', 'agency_minimum_line', 'agency_minimum_short', 'wallet_sent', 'wallet_received',
            'lottery_won',
        ],
        'api' => ['wallet_sent', 'wallet_received'],
        'admin' => ['payment_refunded'],
        'agent shop' => ['plan_button', 'plan_details', 'checkout', 'pay_insufficient', 'wallet_balance', 'topup_pick'],
        'metered' => [
            'plan_usage_button', 'plan_usage_details', 'checkout_usage', 'usage_started_off', 'service_usage_details',
            'service_usage_off_hint', 'service_delete_done', 'plan_usage_in_debt', 'plan_usage_service_off', 'service_frozen_unpaid_hint',
        ],
    ];

    /** The bot texts with money no walk renders, each with why (the catalog test holds them to the catalog). */
    private const NOT_WALKED = [
        'lottery_unsure' => 'Its prize is traffic or days: the only ones a panel can be silent about.',
        'lottery_not_added' => 'As lottery_unsure: never Toman.',
    ];

    /** The sentinel unit of the shop the walk is in now. */
    private string $unit = self::UNIT;

    /** @var array<int, BotText> The texts tagged, by their case index */
    private array $tagged = [];

    /** @var array<string, true> The tagged texts the walk rendered */
    private array $rendered = [];

    /** @var array<string, true> The tagged texts the current step rendered */
    private array $stepRendered = [];

    /** @var list<string> What the current step showed the customer */
    private array $shown = [];

    /** @var list<string> What the current step showed admins */
    private array $shownToAdmins = [];

    /** @var list<string> What the buttons the current step showed send */
    private array $offered = [];

    /** @var list<string> Each problem found: where, what, the text */
    private array $findings = [];

    /** @var array<string, array{string, int}> The fragments this walk lets a customer read in full Toman: reason, hits */
    private array $allowed = [];

    /** How many texts the walk read, customers' and admins'. */
    private int $read = 0;

    private static int $updates = 900_000_000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->onChain();
        Carbon::setTestNow('2026-10-14 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->logs();
        // Every walk's admin cards are read: what the report group is sent while a customer is answered stays full Toman.
        $this->reportGroup();
        $this->botSettings('prices', self::SENTINEL);
        $this->tagMoneyTexts();
    }

    public function testEveryBotTextWithMoneyIsWalkedOrExcusedWithAReason(): void
    {
        self::assertEqualsCanonicalizing(array_map(static fn(BotText $text): string => $text->value, TextCatalog::EXACT_AMOUNTS), [...array_keys(self::EXACT), ...array_keys(self::EXACT_FEE)], 'every sum to pay exactly has its reason here');
        self::assertEqualsCanonicalizing(array_map(static fn(BotText $text): string => $text->value, TextCatalog::MOVED_AMOUNTS), array_keys(self::MOVED), 'every amount about to move has its reason here');

        $money = [];
        foreach (BotText::cases() as $text) {
            if (self::moneyOf($text) !== [] && TextCatalog::says($text)) {
                $money[] = $text->value;
            }
        }
        $walked = array_values(array_unique(array_merge(...array_values(self::WALKED))));
        self::assertSame([], array_values(array_intersect($walked, array_keys(self::NOT_WALKED))), 'a text walked is not excused');
        self::assertEqualsCanonicalizing($money, [...$walked, ...array_keys(self::NOT_WALKED)], 'every bot text with money is walked, or excused with its reason');
    }

    /**
     * The shop in the bot: the plans' buttons, a plan's details (a sale's crossed-out price), the checkout — a discount
     * code taken off, one refused for its least order —, and every way to pay: the wallet short, a card (its sum exact),
     * a card taken in support's chat, an online gateway (its sum and its fee exact), a way whose bounds leave
     * the price out. The receipt's copy in the report group is an admin's: full Toman.
     */
    public function testTheShopInTheBot(): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '123450.00'], $server);
        $dear = $this->plan(['name' => 'سه‌ماهه', 'price' => '345670.00'], $server);
        $this->sale(percent: 10, overrides: ['plan_ids' => [$dear->id]]);
        $ali = $this->wallet($this->customer(['username' => 'ali']), '98760');
        $card = $this->cardMethod();
        $online = $this->cubePayMethod();
        $online->forceFill(['config' => ['fee_percent' => '3', 'fee_fixed' => 500] + $online->config])->save();

        $this->tapBot(MainMenu::PLANS, expects: [BotText::PlanButton]);
        $this->assertShown(self::xq('123450'));
        $this->tapBot(PurchaseHandler::planCallback($dear->id), expects: [BotText::PlanDetails, BotText::PlanSale]);
        $this->assertShown(self::xq('311103'));

        $checkout = PurchaseHandler::serverCallback($plan->id, $server->id);
        $this->tapBot($checkout, expects: [BotText::Checkout]);
        $this->assertShown(self::xq('123450'));

        $this->discountCode('BIG', 20, ['min_amount' => '200000']);
        $this->discountCode('TEN', 10);
        $this->tapBot(DiscountCodeHandler::askCallback($checkout));
        $this->sayBot('big', expects: []);
        $this->assertShown(self::xq('200000'));
        $this->sayBot('ten', expects: [BotText::Checkout, BotText::CheckoutDiscount, BotText::CheckoutBeforeDiscount]);

        $this->tapBot(CallbackData::build($checkout, $this->walletMethod()->id), expects: [BotText::PayInsufficient]);
        $this->assertShown(self::xq('98760'));

        $this->tapBot(CallbackData::build($checkout, $card->id), expects: [BotText::CardInstructions]);
        $this->sayBot(null, extra: ['photo' => [['file_id' => 'receipt-1']]]);
        $this->assertAdminsRead($this->flushReports(), Money::format('111105'));

        $this->botSettings('general', ['support_contact' => '@amo_support']);
        $this->botSettings('payments', ['card_to_support' => true]);
        $second = PurchaseHandler::serverCallback($dear->id, $server->id);
        $this->tapBot($second, expects: [BotText::Checkout, BotText::CheckoutDiscount]);
        $this->tapBot(CallbackData::build($second, $card->id), expects: [BotText::CardToSupport]);
        $this->service(DepositSettings::class)->enable(true);
        $this->tapBot(CallbackData::build($checkout, $card->id), expects: [BotText::CardToSupportAuto]);

        $third = PurchaseHandler::serverCallback($this->plan(['name' => 'شش‌ماهه', 'price' => '456780.00'], $server)->id, $server->id);
        $this->tapBot(CallbackData::build($third, $online->id), expects: [BotText::PayOnline, BotText::PayOnlineFee]);
        $this->tapBot(CallbackData::build($third, $this->chainMethod()->id), expects: [BotText::PayCoin]);

        $bounded = $this->cardMethod('کارت به کارت (ملی)', overrides: ['min_amount' => '900000']);
        $this->tapBot(CallbackData::build($checkout, $bounded->id), expects: [BotText::Checkout]);

        $first = $this->plan(['name' => 'دوماهه', 'price' => '234560.00', 'first_purchase_price' => '199990.00'], $server);
        $this->tapBot(PurchaseHandler::planCallback($first->id), chat: self::SARA, expects: [BotText::PlanDetails, BotText::PlanFirstPurchase]);
        $this->assertShown(self::xq('199990'));

        $this->finish('shop');
        self::assertSame('98760.00', $ali->balance(), 'nothing paid from the wallet');
    }

    /**
     * «هدیه همراه خرید» in the bot: a plan's details (what every server brings, what some do), the checkout — a gift of a
     * choice picked by its button —, the code screen's own codes, the delivery's message (credit, a box's, one on its way, one
     * not given) and an early renewal's on the service's screen. The receipt's copy in the report group is full Toman.
     */
    public function testTheGiftsOfAPurchaseInTheBot(): void
    {
        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakePackageDriver());
        try {
            $server = $this->sellingServer();
            $packages = $this->fakeServer('هلند', ['driver' => FakePackageDriver::KEY]);
            $plan = $this->plan(['price' => '123450.00'], $server);
            $this->planEntry($plan, $packages, [$this->inbound($packages, 'gold', ['package_bytes' => 30 * Traffic::GIGABYTE, 'package_days' => 30, 'package_ip_limit' => 1])->id]);
            $week = $this->plan(['name' => 'یک‌هفته‌ای', 'price' => '43210.00'], $server);
            $ali = $this->wallet($this->customer(['username' => 'ali']), '987650');
            $wallet = static fn(string $toman): array => ['kind' => GiftKind::Wallet, 'amount' => $toman];
            $this->giftOfferRow('اعتبار', [$wallet('12340')], ['plan_ids' => [$plan->id]]);
            $this->giftOfferRow('روز', [['kind' => GiftKind::Days, 'amount' => '5']], ['plan_ids' => [$plan->id]]);
            $choice = $this->giftOfferRow('انتخابی', [$wallet('13570'), $wallet('24680'), ['kind' => GiftKind::Service, 'plan_id' => $week->id]], ['plan_ids' => [$plan->id], 'mode' => GiftMode::Choice]);
            $this->giftOfferRow('جعبه', [$wallet('11110'), $wallet('22220')], ['plan_ids' => [$plan->id], 'mode' => GiftMode::Random]);
            $this->giftOfferRow('کد', [['kind' => GiftKind::Code, 'amount' => '33330', 'code_days' => 30]], ['plan_ids' => [$plan->id]]);

            $this->tapBot(PurchaseHandler::planCallback($plan->id), expects: [BotText::PlanGifts, BotText::PlanGiftsSomeServers, BotText::GiftOffer, BotText::GiftChoice, BotText::GiftBox]);
            $this->assertShown(self::xq('12340'));
            $checkout = PurchaseHandler::serverCallback($plan->id, $server->id);
            $this->tapBot($checkout, expects: [BotText::CheckoutGifts, BotText::CheckoutGiftPicked, BotText::CheckoutGiftButton, BotText::CheckoutGiftChosen]);
            $this->assertShown(self::xq('24680'));
            $this->tapBot(GiftChoiceHandler::pickCallback($choice->items[2]->id, $checkout), expects: [BotText::CheckoutGiftPicked]);

            // One support closed while the receipt waited: not given, with why.
            $order = $this->service(OrderService::class)->openPurchase($ali, $plan, $server);
            $this->orderGiftRow($order, $choice->items[1], OrderGiftStatus::Void, ['reason' => GiftVoid::Used]);
            $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));
            $this->assertAdminsRead($this->flushReports(), Money::format('12340'));
            $this->notice('gifts given', fn() => $this->service(PaymentActions::class)->approve($payment, $this->panelActor()), [BotText::OrderGifts, BotText::OrderGiftBox, BotText::OrderGiftNotGiven]);
            $this->assertShown(self::xq('33330'));
            $this->notice('one still due', fn() => $this->service(CustomerNotifier::class)->paymentSettled($this->withDue($ali, $plan, $server, $choice->items[0])), [BotText::OrderGiftDue]);
            $this->assertShown(self::xq('13570'));

            $this->tapBot(DiscountCodeHandler::askCallback(PurchaseHandler::serverCallback($week->id, $server->id)), expects: [BotText::DiscountCodeOwnButton]);
            $this->assertShown(self::xq('33330'));

            $this->giftOfferRow('زودهنگام', [$wallet('14440')], ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 3]);
            $service = $this->subscription($ali, $plan, $server, 'ali_early', ['expires_at' => now()->addDays(10)]);
            FakeProvider::mirror($service);
            $this->tapBot(SubscriptionHandler::serviceCallback($service->id), expects: [BotText::RenewEarlyGifts]);
            $this->assertShown(self::xq('14440'));
        } finally {
            $registry->unregister(FakePackageDriver::KEY);
        }

        $this->finish('gifts');
    }

    /** The payment of an order delivered with the gift `$item` still to give. */
    private function withDue(User $user, Plan $plan, Server $server, GiftItem $item): Payment
    {
        $payment = $this->paidByCard($this->purchaseOrder($user, $plan, $server));
        $this->orderGiftRow($payment->order, $item, OrderGiftStatus::Due);

        return $payment;
    }

    /**
     * The wallet in the bot: the balance, the loyalty tier and the way to the next, the ledger; a tier's and a customer's
     * own discount on a plan; the top-up — its presets, an amount typed in the unit shown (refused below the least,
     * confirmed in full Toman beside it), its card sum exact —; money sent — asked, refused out of range, confirmed,
     * sent, the friend told —, and refused for a wallet below the least.
     */
    public function testTheWalletInTheBot(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '123450.00'], $server);
        $ali = $this->customer(['username' => 'ali']);
        $this->loyaltyTier('برنزی', '100000', 5, 0);
        $this->loyaltyTier('طلایی', '900000', 10, 0);
        $this->buy($ali, $plan, $server);
        $this->wallet($ali, '98760');
        $sara = $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara', 'username' => 'sara', 'discount_percent' => 7]);
        $card = $this->cardMethod();
        $this->walletTransfersOn();

        $this->tapBot(MainMenu::WALLET, expects: [BotText::WalletBalance, BotText::WalletHistory, BotText::WalletHistoryCredit, BotText::WalletHistoryDebit, BotText::LoyaltyTierLine, BotText::LoyaltyTierClimb]);
        $this->assertShown(self::xq('98760'));
        $this->assertShown(self::xq('776550'));
        $this->tapBot(PurchaseHandler::planCallback($plan->id), expects: [BotText::PlanDetails, BotText::PlanTierDiscount]);
        $this->tapBot(MainMenu::WALLET, chat: self::SARA, expects: [BotText::WalletBalance, BotText::LoyaltyNoTier]);
        $this->assertShown(self::xq('100000'));
        $this->tapBot(PurchaseHandler::planCallback($plan->id), chat: self::SARA, expects: [BotText::PlanDetails, BotText::PlanPersonalDiscount]);

        $this->tapBot(TopUpHandler::START, expects: [BotText::TopupPick]);
        $this->assertShown(self::xq('100000'));
        $this->tapBot(CallbackData::build(TopUpHandler::CALLBACK, 'custom'), expects: [BotText::TopupAsk]);
        $this->sayBot('۵', expects: [BotText::TopupInvalid]);
        $this->sayBot('۸۹', expects: [BotText::TopupCheckout]);
        $this->assertShown(self::xq('89000') . ' (' . Money::format('89000') . ')');
        $this->tapBot(CallbackData::build(TopUpHandler::checkoutCallback(89000), $card->id), expects: [BotText::CardInstructions]);
        $this->assertShown(Money::format('89000'));

        $this->tapBot(WalletTransferHandler::PREFIX, expects: [BotText::WalletSendAsk]);
        $this->sayBot((string) self::SARA, expects: [BotText::WalletSendAmount]);
        $this->sayBot('۹۹۹', expects: [BotText::WalletSendAmountInvalid]);
        $this->sayBot('۳۲', expects: [BotText::WalletSendConfirm]);
        $this->assertShown(self::xq('32000') . ' (' . Money::format('32000') . ')');
        $this->tapBot(WalletTransferHandler::PREFIX . "{$sara->id}:32000", expects: [BotText::WalletSendDone, BotText::WalletReceived]);
        self::assertSame('32000.00', $sara->balance());

        $this->walletTransfersOn(['wallet_transfer_min' => 70000]);
        $this->tapBot(WalletTransferHandler::PREFIX);
        $this->assertShown(sprintf(WalletTransfers::TOO_LITTLE, self::xq('70000')));

        $this->finish('wallet');
    }

    /**
     * The rewards in the bot: the referral program's terms (both gifts, the referrer's, the friend's) and earnings, the
     * lucky wheel — its cost, a spin won to the wallet, a wallet too short to spin —, a gift code redeemed. A slice's label
     * is the admin's own words.
     */
    public function testTheRewardsInTheBot(): void
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->wallet($this->customer(['username' => 'ali']), '98760');
        $sara = $this->wallet($this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara']), '2000');

        foreach ([[20_000, 10_000, BotText::ReferralTermsGiftBoth], [20_000, 0, BotText::ReferralTermsGiftYou], [0, 10_000, BotText::ReferralTermsGiftFriend]] as [$you, $friend, $terms]) {
            $this->referralProgram(overrides: ['referral_start_referrer' => $you, 'referral_start_invitee' => $friend]);
            $this->tapBot(MainMenu::AFFILIATES, expects: [BotText::ReferralScreen, $terms]);
        }

        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize(self::SLICE, ['amount' => '12340']);
        $this->allow(self::SLICE, 'a wheel slice\'s label is the admin\'s own words (TextCatalog::MONEY_VARIABLES: never an amount)');
        $this->tapBot(MainMenu::WHEEL, expects: [BotText::WheelCost]);
        $this->assertShown(self::xq('5000'));
        $this->tapBot(self::SPIN . ':5000', expects: [BotText::WheelWon, BotText::WheelGivenWallet]);
        $this->assertShown(self::xq('12340'));
        $this->tapBot(MainMenu::WHEEL, chat: self::SARA, expects: [BotText::WheelCost]);
        $this->tapBot(self::SPIN . ':5000', chat: self::SARA, expects: [BotText::WheelShort]);
        $this->assertShown(self::xq('3000'));

        $this->giftCodesOn();
        $this->giftCode(overrides: ['amount' => '54320']);
        $this->tapBot(MainMenu::GIFT);
        $this->sayBot('NOWRUZ7K3M9QXAPT', expects: [BotText::GiftCodeWallet]);
        $this->assertShown(self::xq('54320'));

        $this->finish('rewards');
        self::assertSame('2000.00', $sara->balance(), 'a spin too dear takes nothing');
    }

    /**
     * A service in the bot: its extras — traffic, time and devices, each screen's amounts and the price of one typed, a
     * checkout, an amount no longer sold —, its renewal's checkout and the auto-renewal's popup, and «سرویس دلخواه»: its
     * steps' price tiers, its checkout, a built service's renewal steps.
     */
    public function testAServiceInTheBot(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '123450.00'], $server);
        $ali = $this->wallet($this->customer(['username' => 'ali']), '987650');
        $service = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_1', ['download_bytes' => Traffic::bytesOfGb(18)]));
        $this->extraDevicesOnSale([
            'extra_traffic_price' => '2345',
            'extra_traffic_options' => [['quantity' => 10, 'price' => '21230'], ['quantity' => 50, 'price' => null]],
            'extra_time_price' => '1234',
            'extra_time_options' => [['quantity' => 7, 'price' => null], ['quantity' => 30, 'price' => '25670']],
            'extra_devices_price' => '31230',
        ]);

        $this->tapBot(SubscriptionHandler::serviceCallback($service->id));
        $this->tapBot(ExtrasHandler::screenCallback($service->id, ExtraKind::Traffic), expects: [BotText::ExtraTrafficMenu, BotText::ExtraTrafficTyped, BotText::ExtraOption]);
        $this->assertShown(self::xq('2345'));
        $this->sayBot('۱۵ گیگ', expects: [BotText::ExtraTrafficCheckout]);
        $this->assertShown(self::xq('35175'));
        $this->tapBot(CallbackData::build(ExtrasHandler::checkoutCallback($service->id, ExtraKind::Traffic, 777), $this->walletMethod()->id), expects: [BotText::ExtraTrafficMenu]);
        $this->tapBot(ExtrasHandler::screenCallback($service->id, ExtraKind::Time), expects: [BotText::ExtraTimeMenu, BotText::ExtraTimeTyped, BotText::ExtraOption]);
        $this->tapBot(ExtrasHandler::checkoutCallback($service->id, ExtraKind::Time, 30), expects: [BotText::ExtraTimeCheckout]);
        $this->assertShown(self::xq('25670'));
        $this->tapBot(ExtrasHandler::screenCallback($service->id, ExtraKind::Devices), expects: [BotText::ExtraDevicesMenu, BotText::ExtraDevicesTyped, BotText::ExtraOption]);
        $this->tapBot(ExtrasHandler::checkoutCallback($service->id, ExtraKind::Devices, 2), expects: [BotText::ExtraDevicesCheckout]);

        $this->tapBot(SubscriptionHandler::serviceCallback($service->id, 'renew'), expects: [BotText::RenewCheckout]);
        // Another plan sold on its inbounds: «🔁 تمدید با پلن دیگر», its own plan marked among them.
        $this->plan(['name' => 'سه‌ماهه', 'price' => '345670.00'], $server);
        $this->tapBot(RenewalHandler::pickerCallback($service, 0), expects: [BotText::RenewCurrentPlan, BotText::PlanButton]);
        $this->assertShown(self::xq('345670'));
        $claimed = $this->mirrored($this->claimedSubscription($ali, $server, 'ali_9'));
        $this->tapBot(SubscriptionHandler::serviceCallback($claimed->id, 'renew'), expects: [BotText::PlanButton]);
        $this->assertShown(self::xq('123450'));
        $this->tapBot(SubscriptionHandler::autoRenewCallback($service->id, true), expects: [BotText::AutoRenewEnabled]);

        $this->customServicesOn([$server], [
            'custom_traffic_tiers' => [['from' => 1, 'price' => '3210'], ['from' => 50, 'price' => '2560']],
            'custom_days_tiers' => [['from' => 1, 'price' => '2130'], ['from' => 30, 'price' => '1570']],
        ]);
        $this->tapBot(CustomServiceHandler::PREFIX, expects: [BotText::CustomTraffic, BotText::CustomTier]);
        $this->assertShown(self::xq('3210'));
        $this->tapBot(CustomServiceHandler::daysCallback(50), expects: [BotText::CustomDays, BotText::CustomTier]);
        $this->tapBot(CustomServiceHandler::serverCallback(50, 30), expects: [BotText::CustomCheckout]);
        $this->assertShown(self::xq('175100'));

        $built = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_2', ['plan_id' => null, 'traffic_limit_bytes' => Traffic::bytesOfGb(50), 'ip_limit' => 2]));
        $this->tapBot(CustomServiceHandler::renewalCallback($built->id, 0), expects: [BotText::CustomRenewTraffic, BotText::CustomTier]);
        $this->tapBot(CustomServiceHandler::renewalDaysCallback($built->id, 0, 50), expects: [BotText::CustomRenewDays, BotText::CustomTier]);
        $this->tapBot(CustomServiceHandler::renewalCheckoutCallback($built->id, 0, 50, 30), expects: [BotText::RenewCheckout]);

        $this->finish('service');
    }

    /**
     * A «پرداخت به ازای مصرف» plan and its service in the bot: the plan's button and details (its price per GB and its
     * creation fee), its checkout, the word after a delivery made switched off for an empty wallet, the service's screen
     * (its price, what it cost so far, the balance) and its own delete (the balance its last charge left).
     */
    public function testAMeteredServiceInTheBot(): void
    {
        $server = $this->sellingServer();
        $this->botSettings('payg', ['payg_enabled' => true]);
        $usage = ['billing' => PlanBilling::Usage, 'gb_price' => '2345.00', 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false];
        $plan = $this->plan(['name' => 'مصرفی', 'price' => '12340.00'] + $usage, $server);
        $free = $this->plan(['name' => 'مصرفی رایگان', 'price' => '0.00'] + $usage, $server);
        $ali = $this->wallet($this->customer(['username' => 'ali']), '98760');
        $sara = $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara', 'username' => 'sara']);

        $this->tapBot(MainMenu::PLANS, expects: [BotText::PlanUsageButton]);
        $this->assertShown(self::xq('2345'));
        $this->tapBot(PurchaseHandler::planCallback($plan->id), expects: [BotText::PlanUsageDetails]);
        $this->assertShown(self::xq('12340'));
        $this->tapBot(PurchaseHandler::serverCallback($plan->id, $server->id), expects: [BotText::CheckoutUsage]);

        // Nothing in Sara's wallet: her service is made switched off, and she is told so with her balance.
        $checkout = PurchaseHandler::serverCallback($free->id, $server->id);
        $this->tapBot($checkout, chat: self::SARA, expects: [BotText::CheckoutUsage]);
        $this->tapBot(CallbackData::build($checkout, $this->walletMethod()->id), chat: self::SARA, expects: [BotText::UsageStartedOff]);
        $off = Subscription::query()->where('user_id', $sara->id)->sole();
        $this->tapBot(SubscriptionHandler::serviceCallback($off->id), chat: self::SARA, expects: [BotText::ServiceUsageDetails, BotText::ServiceUsageOffHint]);

        // Another is not bought meanwhile — which one is off, and the top-up it needs —, nor by a wallet in debt.
        $this->tapBot($checkout, chat: self::SARA, expects: [BotText::CheckoutUsage]);
        $this->tapBot(CallbackData::build($checkout, $this->walletMethod()->id), chat: self::SARA, expects: [BotText::PlanUsageServiceOff]);
        $this->wallet($this->customer(['telegram_id' => self::AGENT, 'first_name' => 'Reza', 'username' => 'reza']), '-43210');
        $this->tapBot($checkout, chat: self::AGENT, expects: [BotText::CheckoutUsage]);
        $this->tapBot(CallbackData::build($checkout, $this->walletMethod()->id), chat: self::AGENT, expects: [BotText::PlanUsageInDebt]);
        $this->assertShown(self::xq('43210') . ' بدهی');

        $service = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_m', ['metered' => true, 'meter_gb_price' => '2345.00']));
        $service->forceFill(['meter_billed_bytes' => 3 * Traffic::GIGABYTE, 'meter_spent' => '7035.00'])->save();
        $this->tapBot(SubscriptionHandler::serviceCallback($service->id), expects: [BotText::ServiceUsageDetails]);
        $this->assertShown(self::xq('7035'));
        $this->tapBot(SubscriptionHandler::serviceCallback($service->id, 'delete'));
        $this->tapBot(SubscriptionHandler::serviceCallback($service->id, 'delete', 'yes'), expects: [BotText::ServiceDeleteDone]);
        $this->assertShown(self::xq('98760'));

        // Sara's server is stopped: her service, off for her wallet too, says what top-up it still needs afterwards.
        $this->service(ServerFreezes::class)->freeze($server->refresh(), ['notify' => false], $this->panelActor());
        $this->tapBot(SubscriptionHandler::serviceCallback($off->id), chat: self::SARA, expects: [BotText::ServiceUsageDetails, BotText::ServiceFrozenUnpaidHint]);

        $this->finish('metered');
    }

    /**
     * An agent as the main shop's customer: the agency's terms and levels before they are one, then their account — the
     * balance, the credit, the price of a GB, the month's purchases against the minimum —, buying traffic (its buttons,
     * an amount refused, the checkout), their wallet's credit line and an agent's price on a plan.
     */
    public function testAnAgentInTheBot(): void
    {
        $this->agencyProgram();
        $level = $this->agencyLevel(['price_per_gb' => '3210']);
        $this->agencyLevel(['name' => 'نقره‌ای', 'price_per_gb' => '2780']);
        $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara']);
        $this->tapBot(MainMenu::AGENCY, chat: self::SARA, expects: [BotText::AgencyTerms, BotText::AgencyLevelLine]);
        $this->assertShown(self::xq('2780'));

        $agent = $this->agent($level, '543210', ['telegram_id' => self::AGENT, 'username' => 'agent']);
        $this->wallet($agent, '87650');
        $this->sellingTerms($this->agentBot($agent, traffic: 10), null, '2345670');
        $this->tapBot(MainMenu::AGENCY, chat: self::AGENT, expects: [BotText::AgencyPanel, BotText::AgencyMonthLine]);
        $this->assertShown(self::xq('543210'));
        $this->assertShown(self::xq('2345670'));
        $this->tapBot(AgencyHandler::TRAFFIC, chat: self::AGENT, expects: [BotText::AgencyTraffic, BotText::AgencyTrafficButton]);
        $this->sayBot('۲ گیگ', chat: self::AGENT);
        $this->assertShown('تعداد گیگابایت را به عدد بفرستید');
        $this->tapBot(AgencyHandler::checkoutCallback(50), chat: self::AGENT, expects: [BotText::AgencyTrafficCheckout]);
        $this->assertShown(self::xq('160500'));

        $this->tapBot(MainMenu::WALLET, chat: self::AGENT, expects: [BotText::WalletBalance, BotText::WalletCredit]);
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '123450.00', 'agent_price' => '98760.00'], $server);
        $this->tapBot(PurchaseHandler::planCallback($plan->id), chat: self::AGENT, expects: [BotText::PlanDetails, BotText::PlanAgentPrice]);
        $this->assertShown(self::xq('98760'));

        $this->finish('agent');
    }

    /**
     * An agent's own shop, its customer in its own bot: the plans, a plan's details, the checkout and the wallet short, the
     * wallet and the top-up — in the agent shop's own style (its sentinel «YQ»), never the main shop's.
     */
    public function testAnAgentsShopInItsOwnBot(): void
    {
        $server = $this->sellingServer();
        $bot = $this->agentBot(traffic: 100);
        $plan = CurrentBot::run($bot, function () use ($server): Plan {
            $this->botSettings('prices', ['price_custom_unit' => self::AGENT_UNIT] + self::SENTINEL);
            $this->tagMoneyTexts();
            $this->wallet($this->customer(), '43210');

            return $this->plan(['name' => 'پلن نماینده', 'traffic_gb' => 10, 'price' => '56780'], $server);
        });
        $this->unit = self::AGENT_UNIT;
        $wallet = CurrentBot::run($bot, fn(): PaymentMethod => $this->walletMethod());

        $this->inShop($bot, fn() => $this->tapBot(MainMenu::PLANS, expects: [BotText::PlanButton]));
        $this->assertShown(self::xq('56780', self::AGENT_UNIT));
        $this->inShop($bot, fn() => $this->tapBot(PurchaseHandler::planCallback($plan->id), expects: [BotText::PlanDetails]));
        $checkout = PurchaseHandler::serverCallback($plan->id, $server->id);
        $this->inShop($bot, fn() => $this->tapBot($checkout, expects: [BotText::Checkout]));
        $this->inShop($bot, fn() => $this->tapBot(CallbackData::build($checkout, $wallet->id), expects: [BotText::PayInsufficient]));
        $this->assertShown(self::xq('13570', self::AGENT_UNIT));
        $this->inShop($bot, fn() => $this->tapBot(MainMenu::WALLET, expects: [BotText::WalletBalance]));
        $this->inShop($bot, fn() => $this->tapBot(TopUpHandler::START, expects: [BotText::TopupPick]));

        $this->finish('agent shop');
    }

    /**
     * The notices sent outside any customer's update — support's approvals and refunds, a task's reminders and renewals,
     * money sent from the website, a draw —, each in the bot's message style as it is sent, in all three copies: the bot's
     * chat, the website's feed (`notifications.text`) and, for a customer without Telegram, the email. A pending payment's
     * sum to pay stays exact.
     */
    public function testTheNoticesSentOutsideTheCustomersUpdate(): void
    {
        $mail = $this->mail();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '123450.00'], $server);
        $ali = $this->customer(['username' => 'ali']);
        $sara = $this->webCustomer(['referred_by' => $ali->id]);
        $card = $this->cardMethod();
        $this->referralProgram();
        $this->cashbackOn();
        $this->cashbackRule(5);
        $notifier = $this->service(CustomerNotifier::class);
        $actions = $this->service(PaymentActions::class);

        $topUp = null;
        $this->notice('a top-up approved', function () use (&$topUp, $actions, $ali, $card): void {
            $topUp = $actions->approve($this->receipt($this->cardPayment($this->topUpOrder($ali, '76540'), $card)), $this->panelActor());
        }, [BotText::WalletCharged]);
        $saraTopUp = null;
        $this->notice('a referral\'s top-up approved, by email', function () use (&$saraTopUp, $actions, $sara, $card): void {
            $saraTopUp = $actions->approve($this->receipt($this->cardPayment($this->topUpOrder($sara, '65430'), $card)), $this->panelActor());
        }, [BotText::WalletCharged, BotText::ReferralCommission]);
        $purchase = null;
        $this->notice('a purchase approved', function () use (&$purchase, $actions, $ali, $plan, $server, $card): void {
            $purchase = $actions->approve($this->receipt($this->cardPayment($this->purchaseOrder($ali, $plan, $server), $card)), $this->panelActor());
        }, [BotText::CashbackEarned]);
        self::assertNotNull($topUp);
        self::assertNotNull($saraTopUp);
        self::assertNotNull($purchase);

        $this->notice('a purchase refunded', fn() => $actions->refund($purchase, $this->panelActor(), null), [BotText::PaymentRefunded, BotText::CashbackTakenBack]);
        $given = $actions->approve($this->receipt($this->cardPayment($this->purchaseOrder($ali, $plan, $server), $card)), $this->panelActor());
        $gifted = Order::query()->findOrFail($given->order_id);
        $this->harvest('a purchase approved', null);
        foreach ([[GiftKind::Wallet, '12345', []], [GiftKind::Code, '23456', ['percent' => false, 'code_days' => 7]]] as [$kind, $amount, $columns]) {
            $this->orderGiftRow($gifted, null, OrderGiftStatus::Due, ['kind' => $kind, 'amount' => $amount, ...$columns]);
        }
        $this->notice('gifts given after their order\'s own message', fn() => $this->service(GiftGiving::class)->give($gifted), []);
        $gifts = array_values(OrderGift::query()->where('order_id', $gifted->id)->orderBy('id')->get()->all());
        $this->notice('late gifts told', fn() => $notifier->purchaseGifts($gifted, $gifts), [BotText::PurchaseGifts]);
        $this->notice('a purchase refunded with its gifts', fn() => $actions->refund($given, $this->panelActor(), null), [BotText::PaymentRefunded, BotText::PaymentRefundedGiftMoney, BotText::PaymentRefundedGifts]);
        $this->notice('a referral\'s top-up refunded', fn() => $actions->refund($saraTopUp, $this->panelActor(), null), [BotText::TopupRefunded, BotText::ReferralCommissionTakenBack]);
        $undelivered = $this->cardPayment($this->topUpOrder($ali, '43210'), $card);
        $this->notice('an undelivered top-up refunded', fn() => $notifier->paymentRefunded($undelivered), [BotText::TopupRefundedUndelivered]);
        $this->notice('a late payment credited', fn() => $notifier->paymentCredited($undelivered), [BotText::PaymentCredited]);

        $this->notice('a reminder', fn() => $notifier->paymentReminder($this->cardPayment($this->purchaseOrder($ali, $plan, $server), $card)), [BotText::PaymentReminder]);
        $toSupport = $this->cardPayment($this->purchaseOrder($ali, $plan, $server), $card, ['card_id' => null]);
        $this->notice('a reminder to pay in support\'s chat', fn() => $notifier->paymentReminder($toSupport), [BotText::PaymentReminderToSupport]);
        $rejected = $this->cardPayment($this->purchaseOrder($ali, $plan, $server), $card, ['status' => PaymentStatus::Failed]);
        $this->notice('a reminder of a rejected payment', fn() => $notifier->paymentReminder($rejected), [BotText::PaymentReminderRejected]);

        $service = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_1'));
        $this->notice('a service deleted with its refund', fn() => $notifier->serviceDeleted($service, null, '43210'), [BotText::ServiceDeletedRefund]);
        $renewal = $this->renew($service);
        $this->notice('a service renewed automatically', fn() => $notifier->autoRenewed($renewal), [BotText::AutoRenewed]);
        $this->notice('an automatic renewal short', fn() => $notifier->autoRenewShort($service, '123450'), [BotText::AutoRenewShort]);
        $this->notice('a metered service low on the wallet', fn() => $notifier->usageLow($service, '12345', 5 * 1024 ** 3), [BotText::UsageLow]);
        $this->notice('a metered service switched off for the wallet', fn() => $notifier->usageOff($service), [BotText::UsageOff]);
        $this->notice('a metered service on again', fn() => $notifier->usageOn($service), [BotText::UsageOn]);
        // Switched off for the wallet with a debt to pay: what a top-up must come to, and support's switch on that leaves it off.
        $off = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_off', ['metered' => true, 'meter_gb_price' => '2345.00', 'meter_off_at' => now()]));
        $debt = $this->customer(['telegram_id' => 7071, 'username' => 'debt']);
        $this->wallet($debt, '-12345');
        $off->forceFill(['user_id' => $debt->id])->save();
        $this->notice('a metered service off for a wallet in debt', fn() => $notifier->usageOff($off->refresh()), [BotText::UsageOff]);
        $this->notice('a metered service switched on by support, off for its wallet still', fn() => $notifier->serviceEnabled($off), [BotText::ServiceEnabledStillOff]);

        $this->notice('the referrer\'s start gift', fn() => $notifier->referralStartGift($ali, '20000', $sara), [BotText::ReferralStartGiftReferrer]);
        $this->notice('the newcomer\'s start gift, by email', fn() => $notifier->referralStartGift($sara, '10000', null), [BotText::ReferralStartGiftInvitee]);

        $agent = $this->agent($this->agencyLevel(['price_per_gb' => '3210']), '543210', ['telegram_id' => self::AGENT]);
        $this->sellingTerms($this->agentBot($agent), null, '2345670');
        $agent->refresh();
        $this->notice('an agency approved', fn() => $notifier->agencyApproved($agent), [BotText::AgencyApproved, BotText::AgencyMinimumLine]);
        $this->notice('an agency changed', fn() => $notifier->agencyChanged($agent), [BotText::AgencyChanged, BotText::AgencyMinimumLine]);
        $this->notice('an agent below their minimum', fn() => $notifier->agencyMinimumShort($agent, JalaliMonth::now(), '123450', '2345670', 5), [BotText::AgencyMinimumShort]);

        $this->walletTransfersOn();
        $this->wallet($ali, '98760');
        $this->notice('money sent from the website', fn() => $this->service(WalletTransfers::class)->transfer($ali, $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara']), '21000', 'send-1'), [BotText::WalletSent, BotText::WalletReceived]);
        $this->notice('a draw won', fn() => $notifier->lotteryWon($ali, Reward::wallet(30_000)), [BotText::LotteryWon]);

        self::assertNotSame([], $mail->sent(), 'the customer without Telegram got their notices by email');
        $this->finish('notices');
    }

    /**
     * The Store API through both doors — a website's key and the mini app's —, one walk replayed through each: `GET /`'s
     * `price_display` is the sentinel; the catalogue, a checkout, the wallet, the wheel, a gift, the draw, the referral
     * program, a service's extras and renewal, the builder's quote, the notices; and every refusal with an amount — a
     * checkout short or repriced, a way to pay's bounds, a code's least order, the top-up's bounds, money sent below the
     * least, above the most or past the day's cap, an extra not sold, a spin too dear. Every string of every answer is
     * read; the API's numbers stay raw Toman, and an amount it reads asks for whole Toman by name.
     */
    public function testTheStoreApiThroughEitherDoor(): void
    {
        $this->allow(self::NOT_WHOLE, 'Validation::notWholeToman on an amount the API reads: the API\'s unit is whole Toman, said by name');
        $this->allow(self::SLICE, 'a wheel slice\'s label is the admin\'s own words');
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['price' => '123450.00'], $server);
        $ali = $this->customer(['username' => 'ali']);
        $sara = $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara']);
        $service = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_1'));
        $card = $this->cardMethod();
        $bounded = $this->cardMethod('کارت به کارت (ملی)', overrides: ['min_amount' => '900000']);
        $wallet = $this->walletMethod();
        $this->discountCode('BIG', 20, ['min_amount' => '200000']);
        $this->extrasOnSale(['extra_traffic_options' => [['quantity' => 10, 'price' => '21230']]]);
        $this->customServicesOn([$server]);
        $this->walletTransfersOn(['wallet_transfer_max' => 54320, 'wallet_transfer_daily' => 40000]);
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize(self::SLICE, ['amount' => '12340']);
        $this->giftCodesOn();
        $this->lotteryOn();
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->referralProgram(overrides: ['referral_start_referrer' => 20_000, 'referral_start_invitee' => 10_000]);
        $sentinel = ['currency' => 'rial', 'zeros' => 4, 'unit' => self::UNIT];

        foreach (['website' => $this->website(), 'mini-app' => $this->miniApp()] as $name => $door) {
            $this->bearer($this->customerSession($this->wallet($ali, '98760')));
            $at = fn(string $path): string => $this->storeApi($door, $path);
            $post = fn(string $path, array $body, string $key): ResponseInterface => $this->send('POST', $at($path), $body, ['Idempotency-Key' => "{$name}-{$key}"]);

            self::assertSame($sentinel, $this->api($name, 'GET /', $this->get($at('')))['shop']['price_display']);
            $this->api($name, 'GET /plans', $this->get($at('/plans')));
            $this->api($name, 'GET /plans/{id}', $this->get($at("/plans/{$plan->id}")));
            $this->api($name, 'GET /custom-services', $this->get($at('/custom-services')));
            $this->api($name, 'POST /custom-services/quote', $this->postJson($at('/custom-services/quote'), ['gb' => 50, 'days' => 30, 'server_id' => $server->id]));

            $this->refusal($name, 'method_id', sprintf(CheckoutRefusedException::SHORT, self::xq('24690')), $post('/orders', ['plan_id' => $plan->id, 'server_id' => $server->id, 'method_id' => $wallet->id], 'short'));
            $this->refusal($name, 'expected_amount', sprintf(CheckoutRefusedException::REPRICED, self::xq('123450')), $post('/orders', ['plan_id' => $plan->id, 'server_id' => $server->id, 'method_id' => $wallet->id, 'expected_amount' => '100000'], 'repriced'), 409);
            $this->refusal($name, 'method_id', sprintf('«%s» برای مبلغ‌های از %s به بالا است؛ روش دیگری انتخاب کنید.', $bounded->label, self::xq('900000')), $post('/orders', ['plan_id' => $plan->id, 'server_id' => $server->id, 'method_id' => $bounded->id], 'bounded'));
            $this->refusal($name, 'code', sprintf(DiscountCodes::TOO_LITTLE, self::xq('200000')), $this->postJson($at('/discount-codes/check'), ['code' => 'BIG', 'for' => 'purchase', 'plan_id' => $plan->id]));
            $checkout = $this->api($name, 'POST /orders', $post('/orders', ['plan_id' => $plan->id, 'server_id' => $server->id, 'method_id' => $card->id, 'expected_amount' => '123450'], 'card'))['checkout'];
            self::assertSame(['123450.00', '1234500'], [$checkout['transfer']['amount'], $checkout['transfer']['amount_rial']], 'the sum to transfer: raw Toman, its Rial to copy');

            $this->refusal($name, 'amount', sprintf('مبلغ شارژ باید بین %s و %s باشد.', self::xq('10000'), self::xq('500000000')), $post('/wallet/top-up', ['amount' => 5000, 'method_id' => $card->id], 'top-up-low'));
            $this->api($name, 'POST /wallet/top-up', $post('/wallet/top-up', ['amount' => 88800, 'method_id' => $card->id], 'top-up'));
            $this->refusal($name, 'amount', self::NOT_WHOLE_AMOUNT, $this->get($at('/payment-methods?for=wallet_topup&amount=12.5')));
            $this->api($name, 'GET /payment-methods', $this->get($at('/payment-methods?for=wallet_topup&amount=88800')));

            $this->refusal($name, 'amount', sprintf(WalletTransfers::BELOW, self::xq('10000')), $post('/wallet/transfer', ['telegram_id' => self::SARA, 'amount' => 5000], 'send-low'));
            $this->refusal($name, 'amount', sprintf(WalletTransfers::ABOVE, self::xq('54320')), $post('/wallet/transfer', ['telegram_id' => self::SARA, 'amount' => 54330], 'send-high'));
            $this->api($name, 'POST /wallet/transfer', $post('/wallet/transfer', ['telegram_id' => self::SARA, 'amount' => 21000], 'send'));
            $this->refusal($name, 'amount', sprintf(WalletTransfers::DAILY, self::xq('40000'), self::xq('19000')), $post('/wallet/transfer', ['telegram_id' => self::SARA, 'amount' => 20000], 'send-daily'));
            $this->api($name, 'GET /wallet', $this->get($at('/wallet')));
            $this->api($name, 'GET /wallet/transactions', $this->get($at('/wallet/transactions')));

            $this->api($name, 'GET /wheel', $this->get($at('/wheel')));
            self::assertStringContainsString(self::xq('12340'), $this->api($name, 'POST /wheel/spin', $this->postJson($at('/wheel/spin')))['words']);
            $code = strtoupper(str_replace('-', '', $name)) . '7K3M9QXAPT';
            $this->giftCode($code, ['amount' => '54320']);
            self::assertSame(self::xq('54320') . ' شارژ کیف پول', $this->api($name, 'POST /gift-codes/redeem', $this->postJson($at('/gift-codes/redeem'), ['code' => $code]))['gift']['words']);
            self::assertSame(self::xq('50000') . ' شارژ کیف پول', $this->api($name, 'GET /lottery', $this->get($at('/lottery')))['prize']);
            $this->api($name, 'GET /referral', $this->get($at('/referral')));

            $this->api($name, 'GET /subscriptions/{id}/extras', $this->get($at("/subscriptions/{$service->id}/extras")));
            $this->refusal($name, 'gb', sprintf('این مقدار فروخته نمی‌شود؛ حجم اضافه بین ۱ تا ۱۰۰ گیگابایت بنویسید، یا یکی از این‌ها را بخرید: ۱۰ گیگابایت (%s).', self::xq('21230')), $post("/subscriptions/{$service->id}/extra-traffic", ['gb' => 777, 'method_id' => $wallet->id], 'extra'));
            $this->api($name, 'GET /subscriptions/{id}/renewal', $this->get($at("/subscriptions/{$service->id}/renewal")));
            $this->api($name, 'GET /orders', $this->get($at('/orders')));
            $this->api($name, 'GET /notifications', $this->get($at('/notifications')));

            $this->bearer($this->customerSession($this->wallet($sara, '2000')));
            $this->refusal($name, 'status', sprintf('موجودی کیف پول برای چرخش کافی نیست: هزینه هر چرخش %s است و %s کم دارید.', self::xq('5000'), self::xq('3000')), $this->postJson($at('/wheel/spin')));

            // The next door a day later: a new day's cap and spin.
            Carbon::setTestNow(now()->addHours(25));
        }

        $this->finish('api');
    }

    /**
     * What admins read stays full Toman under the same sentinel: the report group's card of a customer's purchase, a
     * customer's page and money added by hand in the bot's «⚙️ مدیریت», the panel's API refusing to refund a top-up spent
     * — never «XQ» —, while the customer told of the money and the refund reads their style.
     */
    public function testWhatAdminsReadStaysFullToman(): void
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->loginAsAdmin();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '123450.00'], $server);
        $ali = $this->wallet($this->customer(['username' => 'ali']), '987650');
        $this->customer(['telegram_id' => self::OWNER, 'first_name' => 'Amir', 'role' => UserRole::Admin]);
        $this->linkOwner(self::OWNER);

        $checkout = PurchaseHandler::serverCallback($plan->id, $server->id);
        $this->tapBot($checkout, expects: [BotText::Checkout]);
        $this->tapBot(CallbackData::build($checkout, $this->walletMethod()->id));
        $this->assertAdminsRead($this->flushReports(), Money::format('123450'));

        $this->tapBot(Nav::to('usv', 'show', $ali->id), chat: self::OWNER);
        $this->assertAdminsRead(implode("\n", $this->shownToAdmins), Money::format('864200'));
        $this->tapBot(Nav::to('usw', 'add', $ali->id), chat: self::OWNER);
        $this->sayBot('۵۴٬۳۲۰', chat: self::OWNER);
        $this->sayBot('هدیه تولد', chat: self::OWNER);
        $this->assertAdminsRead(implode("\n", $this->shownToAdmins), 'موجودی بعد از آن: <b>' . Money::format('918520') . '</b>');
        $do = array_values(array_filter($this->offered, static fn(string $data): bool => str_starts_with($data, Nav::to('usw', 'do', $ali->id))))[0] ?? self::fail('no «✔️»');
        $this->tapBot($do, chat: self::OWNER);
        self::assertSame('918520.00', $ali->balance());

        $topUp = $this->paidByCard($this->topUpOrder($ali, '76540'));
        $this->wallet($ali, '1000');
        $refused = $this->postJson("/api/admin/payments/{$topUp->id}/refund", []);
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getBody());
        $this->readAsAdmin('panel: a top-up spent', $this->decode($refused));
        $this->assertAdminsRead((string) $refused->getBody(), Messages::balance('1000'));

        $purchase = $this->paidByCard($this->purchaseOrder($ali, $plan, $server));
        $refunded = $this->postJson("/api/admin/payments/{$purchase->id}/refund", ['note' => 'اشتباه']);
        self::assertSame(200, $refunded->getStatusCode(), (string) $refunded->getBody());
        $this->readAsAdmin('panel: a purchase refunded', $this->decode($refunded));
        $this->harvest('panel: a purchase refunded', null);
        $this->assertShown(self::xq('123450'));
        self::assertArrayHasKey('payment_refunded', $this->stepRendered, 'the customer told in their style');
        $this->assertAdminsRead($this->flushReports(), Money::format('123450'));

        $this->finish('admin');
    }

    // The bot, driven as Telegram would.

    /**
     * The customer (or `$chat`) taps an inline button; the step must render each of `$expects`.
     *
     * @param list<BotText> $expects
     */
    private function tapBot(string $data, int $chat = self::ALI, array $expects = []): void
    {
        $this->dispatchBot("tap {$data}", $chat, ['callback_query' => [
            'id' => 'cb-' . self::$updates,
            'data' => $data,
            'from' => ['id' => $chat, 'first_name' => 'Ali'],
            'message' => ['message_id' => $this->window($chat), 'chat' => ['id' => $chat, 'type' => 'private']],
        ]], $expects);
    }

    /** The message a tap in `$chat` is on: the management's live window, for one who has it open. */
    private function window(int $chat): int
    {
        $fact = TelegramSession::of($chat)?->data[Admin::FACT] ?? null;

        return is_array($fact) && is_int($fact['msg'] ?? null) ? $fact['msg'] : 77;
    }

    /**
     * The customer (or `$chat`) writes to the bot — text, or a photo (`$extra`); the step must render each of `$expects`.
     *
     * @param array<string, mixed> $extra
     * @param list<BotText> $expects
     */
    private function sayBot(?string $text, int $chat = self::ALI, array $extra = [], array $expects = []): void
    {
        $this->dispatchBot('say ' . ($text ?? json_encode($extra)), $chat, ['message' => ($text !== null ? ['text' => $text] : []) + $extra + [
            // Each message its own number, as the update that brings it (dispatchBot()).
            'message_id' => self::$updates + 1,
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'first_name' => 'Ali'],
        ]], $expects);
    }

    /**
     * A step of the walk in another shop: an agent's, its bot speaking.
     *
     * @param \Closure(): void $step
     */
    private function inShop(Bot $bot, \Closure $step): void
    {
        CurrentBot::run($bot, $step);
    }

    /**
     * One update served — a second later than the last, as a person goes, so the walk never meets the bot's flood guard
     * (ReceivedUpdates) — and all it made Telegram show read.
     *
     * @param array<string, mixed> $update
     * @param list<BotText> $expects
     */
    private function dispatchBot(string $where, int $chat, array $update, array $expects): void
    {
        $this->harvest("before {$where}", null);
        Carbon::setTestNow(now()->addSecond());
        $this->service(Dispatcher::class)->dispatch(new Update(['update_id' => ++self::$updates] + $update));
        $this->harvest($where, $chat);
        self::assertNull(CustomerPriceStyle::current(), 'nothing of the customer\'s style left behind');
        self::assertNotSame([], [...$this->shown, ...$this->shownToAdmins], "{$where}: something was shown");
        foreach ($expects as $text) {
            self::assertArrayHasKey($text->value, $this->stepRendered, "{$where}: {$text->value} shown, not only:\n" . implode("\n---\n", $this->shown) . "\nLogged: " . implode("\n", $this->errorsLogged()));
        }
    }

    /** The report group's queue sent; what it posted read (an admin's) and returned. */
    private function flushReports(): string
    {
        $this->harvest('before the report group', null);
        $this->service(ReportSender::class)->flush();
        $this->harvest('report group', null);

        return implode("\n", $this->shownToAdmins);
    }

    /**
     * A Store API answer through the door `$door`: every string in it read as the customer's, and what it made Telegram show
     * read too; decoded.
     *
     * @return array<string, mixed>
     */
    private function api(string $door, string $call, ResponseInterface $response): array
    {
        $where = "{$door}: {$call}";
        self::assertSame(200, $response->getStatusCode(), "{$where}: " . $response->getBody());
        $answer = $this->decode($response);
        $this->readAnswer($where, $answer);
        $this->harvest($where, null);

        return $answer;
    }

    /** A Store API refusal under `$field` saying `$words` alone; every string of the answer read as the customer's. */
    private function refusal(string $door, string $field, string $words, ResponseInterface $response, int $status = 422): void
    {
        $where = "{$door}: refused under {$field}";
        $this->assertRefusedUnder($field, $words, $response, $status, $where);
        $this->readAnswer($where, $this->decode($response));
        $this->harvest($where, null);
    }

    /** @param array<mixed> $answer Each string leaf of the panel's answer read as an admin's, under its path */
    private function readAsAdmin(string $where, array $answer, string $path = ''): void
    {
        foreach ($answer as $key => $value) {
            if (is_array($value)) {
                $this->readAsAdmin($where, $value, "{$path}.{$key}");
            } elseif (is_string($value)) {
                $this->read++;
                $this->lookAsAdmin("{$where} → {$path}.{$key}", $value);
            }
        }
    }

    /** @param array<mixed> $answer Each string leaf read as the customer's, under its path */
    private function readAnswer(string $where, array $answer, string $path = ''): void
    {
        foreach ($answer as $key => $value) {
            if (is_array($value)) {
                $this->readAnswer($where, $value, "{$path}.{$key}");
            } elseif (is_string($value)) {
                $this->read++;
                $this->lookAsCustomer("{$where} → {$path}.{$key}", $value);
            }
        }
    }

    /**
     * A notice sent outside any customer's update (`$send`), read in all its copies — the chat, the website's feed, the
     * email —; together they must render each of `$expects`.
     *
     * @param \Closure(): mixed $send
     * @param list<BotText> $expects
     */
    private function notice(string $where, \Closure $send, array $expects): void
    {
        $this->harvest("before {$where}", null);
        $kept = (int) Notification::query()->max('id');
        $mailed = count($this->mail()->sent());
        self::assertNull(CustomerPriceStyle::current(), 'no customer\'s update is being answered');
        $send();
        $this->harvest($where, null);
        foreach (Notification::query()->where('id', '>', $kept)->orderBy('id')->pluck('text') as $text) {
            $this->read++;
            $this->lookAsCustomer("{$where} → the website's feed", (string) $text);
        }
        foreach (array_slice($this->mail()->sent(), $mailed) as $email) {
            foreach ([$email->getTextBody(), $email->getHtmlBody()] as $body) {
                $this->read++;
                $this->lookAsCustomer("{$where} → email", is_string($body) ? $body : '');
            }
        }
        foreach ($expects as $text) {
            self::assertArrayHasKey($text->value, $this->stepRendered, "{$where}: {$text->value} told, not only:\n" . implode("\n---\n", [...$this->shown, ...$this->shownToAdmins]));
        }
    }

    /**
     * Every text the calls to Telegram made since the last harvest showed, read by whose chat it went to — a popup's, which
     * names none, `$sender`'s —, then forgotten.
     */
    private function harvest(string $where, ?int $sender): void
    {
        $this->stepRendered = [];
        $this->shown = [];
        $this->shownToAdmins = [];
        $this->offered = [];
        foreach ($this->telegram()->history as $call) {
            $params = $call['params'];
            array_push($this->offered, ...array_column(array_merge(...(FakeTelegram::markupOf($params)['inline_keyboard'] ?? [])), 'callback_data'));
            $chat = isset($params['chat_id']) ? (int) $params['chat_id'] : $sender;
            foreach (self::visible($call['method'], $params) as $text) {
                $this->read++;
                if ($chat === null || in_array($chat, [self::REPORT_GROUP, self::OWNER, self::BOSS_TELEGRAM_ID], true)) {
                    $this->shownToAdmins[] = $text;
                    $this->lookAsAdmin("{$where} → {$call['method']}", $text);
                } else {
                    $this->shown[] = $text;
                    $this->lookAsCustomer("{$where} → {$call['method']}", $text);
                }
            }
        }
        $this->telegram()->reset();
    }

    /**
     * What a call shows: its text or caption, its buttons' labels, a popup's words.
     *
     * @param array<string, string> $params
     * @return list<string>
     */
    private static function visible(string $method, array $params): array
    {
        $texts = [$params['text'] ?? null, $params['caption'] ?? null];
        if (isset($params['media'])) {
            $media = json_decode($params['media'], true);
            $texts[] = is_array($media) && is_string($media['caption'] ?? null) ? $media['caption'] : null;
        }
        $markup = json_decode($params['reply_markup'] ?? '{}', true);
        foreach (is_array($markup) ? [...($markup['inline_keyboard'] ?? []), ...($markup['keyboard'] ?? [])] : [] as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                $texts[] = is_array($button) ? ($button['text'] ?? null) : $button;
            }
        }

        return array_values(array_filter($texts, static fn(mixed $text): bool => is_string($text) && $text !== '' && $method !== 'setMyCommands'));
    }

    // Judging what was shown.

    /**
     * A customer's text: each tagged amount judged by its variable, then the rest — nothing in full Toman but a fragment
     * the walk allowed with its reason.
     */
    private function lookAsCustomer(string $where, string $text): void
    {
        $rest = $text;
        do {
            $rest = (string) preg_replace_callback(self::TAG, function (array $tag) use ($where, $text): string {
                $this->judge($where, $this->tagged[(int) $tag[1]] ?? self::fail("No text has case index {$tag[1]}."), $tag[2], $tag[3], $text);

                return '▫';
            }, $rest, -1, $count);
        } while ($count > 0);

        $rest = $this->allowedOut($rest);
        if (preg_match('/' . Money::UNIT . '|تومن/u', $rest) === 1) {
            $this->found($where, 'says Toman', $text);
        }
        $other = $this->unit === self::UNIT ? self::AGENT_UNIT : self::UNIT;
        if (self::says($text, $other)) {
            $this->found($where, "says another shop's unit ({$other})", $text);
        }
        if (preg_match(str_replace('{unit}', $this->unit, self::GROUPED), $rest, $amount) === 1) {
            $this->found($where, "an amount in full Toman ({$amount[0]})", $text);
        }
    }

    /** One tagged amount: a sum to pay exactly in full Toman, money about to move confirmed so, any other in the sentinel. */
    private function judge(string $where, BotText $text, string $name, string $value, string $whole): void
    {
        $this->rendered[$text->value] = true;
        $this->stepRendered[$text->value] = true;
        $site = "{$text->value} %{$name}%";
        if (($name === 'amount' && isset(self::EXACT[$text->value])) || (self::EXACT_FEE[$text->value][0] ?? null) === $name) {
            if (preg_match(self::FULL_TOMAN, $value) !== 1) {
                $this->found($where, "{$site} is a sum to pay exactly, not in full Toman ({$value})", $whole);
            }

            return;
        }
        if ($name === 'amount' && isset(self::MOVED[$text->value])) {
            if (preg_match(str_replace('{unit}', $this->unit, self::MOVED_SHAPE), $value) !== 1) {
                $this->found($where, "{$site} is money about to move, not confirmed in the style and full Toman ({$value})", $whole);
            }

            return;
        }
        $plain = $this->allowedOut($value);
        if (preg_match('/' . Money::UNIT . '|تومن/u', $plain) === 1) {
            $this->found($where, "{$site} says Toman ({$value})", $whole);
        } elseif (!in_array($name, self::SENTENCES, true) && preg_match('/[۰-۹]/u', $value) === 1 && !str_contains($value, ' ' . $this->unit)) {
            $this->found($where, "{$site} is not in the shop's style ({$value})", $whole);
        }
    }

    /** An admin's text: full Toman, never the sentinel. */
    private function lookAsAdmin(string $where, string $text): void
    {
        if (self::says($text, self::UNIT) || self::says($text, self::AGENT_UNIT)) {
            $this->found($where, 'an admin reads the customers\' style', $text);
        }
    }

    /** `$text` with each fragment the walk allowed in full Toman taken out, each counted. */
    private function allowedOut(string $text): string
    {
        foreach ($this->allowed as $fragment => [$reason, $hits]) {
            if (str_contains($text, $fragment)) {
                $this->allowed[$fragment] = [$reason, $hits + 1];
                $text = str_replace($fragment, '▫', $text);
            }
        }

        return $text;
    }

    /** A fragment a customer may read as it is, in full Toman, for `$reason` — shown at least once in the walk, or it fails. */
    private function allow(string $fragment, string $reason): void
    {
        $this->allowed[$fragment] = [$reason, 0];
    }

    private function found(string $where, string $problem, string $text): void
    {
        $this->findings[] = "[{$where}] {$problem}: " . str_replace("\n", ' ⏎ ', $text);
    }

    /** The last step showed the customer `$fragment`. */
    private function assertShown(string $fragment): void
    {
        self::assertStringContainsString($fragment, implode("\n", $this->shown));
    }

    /** What admins read says `$amount` in full Toman, and nothing in the sentinel. */
    private function assertAdminsRead(string $read, string $amount): void
    {
        self::assertStringContainsString($amount, $read, 'an admin reads full Toman');
        self::assertFalse(self::says($read, self::UNIT) || self::says($read, self::AGENT_UNIT), $read);
    }

    /** Whether the text says the unit as a word of its own: the letters of a random code («GIFT-YQAVRU») may hold it. */
    private static function says(string $text, string $unit): bool
    {
        return preg_match("/(?<![\\w-]){$unit}(?![\\w-])/", $text) === 1;
    }

    /**
     * The walk's end: each of its texts rendered, every fragment it allowed read at least once, nothing logged as an error,
     * and no finding but a pinned leak — a pinned one makes the walk incomplete, one no longer found fails.
     *
     * @param array<string, string> $pinned A fragment of a finding => the leak it is (file:line, the path that shows it)
     */
    private function finish(string $walk, array $pinned = []): void
    {
        $this->flushReports();
        foreach (self::WALKED[$walk] as $text) {
            self::assertArrayHasKey($text, $this->rendered, "the {$walk} walk renders {$text}");
        }
        foreach ($this->allowed as $fragment => [$reason, $hits]) {
            self::assertGreaterThan(0, $hits, "«{$fragment}» ({$reason}) is allowed but never shown: take it off the list");
        }
        self::assertSame([], $this->errorsLogged(), 'nothing failed on the way');

        $open = [];
        $seen = array_fill_keys(array_keys($pinned), false);
        foreach ($this->findings as $finding) {
            $match = null;
            foreach (array_keys($pinned) as $fragment) {
                if (str_contains($finding, $fragment)) {
                    $match = $fragment;
                }
            }
            $match === null ? $open[] = $finding : $seen[$match] = true;
        }
        self::assertSame([], $open, "customers read full Toman, or admins the style ({$this->read} texts read)");
        self::assertSame([], array_keys(array_filter($seen, static fn(bool $hit): bool => !$hit)), 'a pinned leak no longer found: unpin it');
        if ($pinned !== []) {
            self::markTestIncomplete("Leaks to fix:\n- " . implode("\n- ", $pinned));
        }
    }

    /** @return list<string> What the walk logged as an error, each with its exception's message */
    private function errorsLogged(): array
    {
        $errors = [];
        foreach ($this->logs()->getRecords() as $record) {
            if ($record->level->isHigherThan(Level::Warning)) {
                $exception = $record->context['exception'] ?? null;
                $errors[] = $record->message . ($exception instanceof \Throwable ? ' — ' . $exception->getMessage() . ' @ ' . $exception->getFile() . ':' . $exception->getLine() : '');
            }
        }

        return $errors;
    }

    // The setting up.

    /**
     * Every bot text with money worded as its default with each money variable tagged — ⟨index.name:%name%⟩ —, saved as
     * the admin saves a wording (BotTexts::save(), its checks and all).
     */
    private function tagMoneyTexts(): void
    {
        $texts = $this->service(BotTexts::class);
        foreach (BotText::cases() as $index => $text) {
            $money = self::moneyOf($text);
            if ($money === [] || !TextCatalog::says($text)) {
                continue;
            }
            $wording = $text->spec()->default;
            foreach ($money as $name) {
                $wording = str_replace("%{$name}%", "⟨{$index}.{$name}:%{$name}%⟩", $wording);
            }
            $texts->save($text, $wording);
            $this->tagged[$index] = $text;
        }
    }

    /** @return list<string> The text's money variables, as the catalog tells them (TextCatalog::isMoney()) */
    private static function moneyOf(BotText $text): array
    {
        return array_values(array_filter(array_keys($text->spec()->variables), static fn(string $name): bool => TextCatalog::isMoney($text, $name)));
    }

    /** An amount of Toman as the sentinel shows it: «۱۲۳٫۴۵ XQ», set apart as a Latin unit is — or with an agent shop's unit. */
    private static function xq(string|int $toman, string $unit = self::UNIT): string
    {
        return (new PriceStyle(PriceCurrency::Rial, 4, $unit))->format($toman);
    }
}
