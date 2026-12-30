<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\Sorting;
use App\Core\Security\Totp;
use App\Modules\Accounts\Enums\SignInMethod;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Accounts\Services\TwoFactor;
use App\Modules\Agency\DTO\SellingTerms;
use App\Modules\Agency\Enums\AgencyRequestKind;
use App\Modules\Agency\Models\AgencyLevel;
use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Agency\Services\AgencySettings;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Principal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Discounts\Enums\DiscountType;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Discounts\Models\Sale;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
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
use App\Modules\Payments\Drivers\NextPay\NextPayGateway;
use App\Modules\Payments\Drivers\NowPayments\NowPaymentsGateway;
use App\Modules\Payments\Drivers\OxaPay\OxaPayGateway;
use App\Modules\Payments\Drivers\PayPing\PayPingGateway;
use App\Modules\Payments\Drivers\PayStar\PayStarGateway;
use App\Modules\Payments\Drivers\Rialit\RialitGateway;
use App\Modules\Payments\Drivers\Rikhtam\RikhtamDriver;
use App\Modules\Payments\Drivers\Rikhtam\RikhtamGateway;
use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\Drivers\Vandar\VandarGateway;
use App\Modules\Payments\Drivers\Variza\VarizaGateway;
use App\Modules\Payments\Drivers\Zarinpal\ZarinpalGateway;
use App\Modules\Payments\Drivers\Zibal\ZibalGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Referrals\Enums\AlertReason;
use App\Modules\Referrals\Models\ReferralAlert;
use App\Modules\Reviews\Models\Review;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Store\Models\MiniApp;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Support\Enums\TicketAuthor;
use App\Modules\Support\Enums\TicketChannel;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\BotState;
use App\Modules\Telegram\Keyboard\KeyboardLayouts;
use App\Modules\Telegram\Models\BotChannel;
use App\Modules\Telegram\Models\ReportTopic;
use App\Modules\Telegram\Reports\ReportGroupState;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Fakes\FakeProvider;

/**
 * The rows a scenario is built from, each with the defaults a test rarely cares about and
 * `$overrides` for the ones it does (merged last, so they win). Names read like the shop: a
 * customer, a server on the fake panel, the one-month plan sold on it, a card to pay with.
 */
trait Fixtures
{
    /** The Telegram id of `customer()` and `admin()` — the chat the bot tests speak from. */
    public const TELEGRAM_ID = 5151;

    /** The Telegram id of the agent agentBot() makes, when it makes one. */
    public const AGENT_TELEGRAM_ID = 6262;

    /** The Telegram message id of the receipt `receipt()` records. */
    public const RECEIPT_MESSAGE = 777;

    /** The chat id of the admins' report group `reportGroup()` connects. */
    public const REPORT_GROUP = -1001234567890;

    /** The thread id of the first topic `reportGroup()` makes; the others follow in Topic order. */
    public const FIRST_THREAD = 11;

    /** The Client ID @BotFather shows for the site `website()` makes — what its Telegram sign-in is under. */
    public const WEBSITE_CLIENT_ID = '7354869120';

    /** A site's OAuth client id in Google Cloud — what a website's Google sign-in is under, once a test gives it one. */
    public const GOOGLE_CLIENT_ID = '481516234200-a1b2c3d4e5f6g7h8.apps.googleusercontent.com';

    /** The address and password `webCustomer()` signed up with. */
    public const WEB_EMAIL = 'sara@example.com';
    public const WEB_PASSWORD = 'sara-secret-1';

    /** The Telegram id of @boss, the report group's admin groupAdminActor() makes (BotTestCase's GROUP_ADMIN). */
    public const BOSS_TELEGRAM_ID = 6060;

    /** The browser a `customerSession()` signs in from. */
    public const CHROME_ON_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';

    /** @param array<string, mixed> $overrides */
    protected function customer(array $overrides = []): User
    {
        return User::query()->create($overrides + ['telegram_id' => self::TELEGRAM_ID, 'first_name' => 'Ali']);
    }

    /**
     * A customer who signed up on the shop's website with their email (WEB_EMAIL) and a password (WEB_PASSWORD) — no
     * Telegram account: the bot knows nothing of them. Their password's hash is a cheap one, as a PHP of old made it.
     *
     * @param array<string, mixed> $overrides
     */
    protected function webCustomer(array $overrides = []): User
    {
        return User::query()->create($overrides + [
            'email' => self::WEB_EMAIL,
            'password_hash' => password_hash(self::WEB_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'first_name' => 'Sara',
            'last_name' => 'Ahmadi',
        ]);
    }

    /**
     * The customer's wallet brought to `$balance` with one ledger line — a credit, or a debit (below zero as far as it
     * says) — as support would by hand.
     */
    protected function wallet(User $user, string $balance): User
    {
        $wallet = $this->service(WalletService::class);
        $difference = Money::subtract($balance, $user->balance());
        if (Money::isPositive($difference)) {
            $wallet->credit($user, $difference, 'test');
        } elseif (Money::compare($difference, 0) < 0) {
            $wallet->debit($user, Money::subtract(0, $difference), 'test', Money::compare($balance, 0) < 0 ? Money::subtract(0, $balance) : 0);
        }

        return $user;
    }

    /** @param array<string, mixed> $overrides */
    protected function admin(array $overrides = []): User
    {
        return User::query()->create($overrides + ['telegram_id' => self::TELEGRAM_ID, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
    }

    /** `$telegramId` becomes the owner in the main bot, as opening the panel's one-time link (OwnerLinks) makes it. */
    protected function linkOwner(int $telegramId): void
    {
        self::assertTrue($this->service(OwnerLinks::class)->redeem($this->ownerLink(), $telegramId));
    }

    /** A new one-time link to the shop's management, ending any open one: what opening it sends the bot (startOf()). */
    protected function ownerLink(): string
    {
        $link = $this->service(OwnerLinks::class)->link() ?? self::fail('No owner\'s link: the main bot has no @username (telegram.username).');

        return self::startOf($link['url']);
    }

    /** What opening a link of the bot's (`https://t.me/…?start=…`) sends it with /start. */
    protected static function startOf(string $url): string
    {
        return substr($url, (int) strpos($url, '=') + 1);
    }

    /**
     * Who decides an operation a test calls straight on its service, as a panel's principal — the owner under their login
     * (`root`, HttpTestCase::ADMIN_USERNAME), unless another is named (an agent by their bot: `@agent_shop_bot`) —, in the
     * current shop.
     */
    protected function panelActor(string $name = 'root', PrincipalKind $kind = PrincipalKind::Owner): Actor
    {
        return (new Principal($kind, $name, CurrentBot::get()))->actor();
    }

    /**
     * One of the shop's admins deciding in its report group, as an operation a test calls straight on its service takes
     * them: @boss — the shop's admin of that handle, made the first time a test asks for them.
     */
    protected function groupAdminActor(): Actor
    {
        return Actor::groupAdmin(User::query()->where('username', 'boss')->first() ?? $this->admin(['telegram_id' => self::BOSS_TELEGRAM_ID, 'username' => 'boss']));
    }

    /**
     * A server on the fake panel (see `fakePanel()`): active and serving subscription links, so it can be sold.
     *
     * @param array<string, mixed> $overrides
     */
    protected function fakeServer(string $name = 'آلمان', array $overrides = []): Server
    {
        return Server::query()->create($overrides + [
            'name' => $name,
            'driver' => FakeProvider::driver(),
            'base_url' => 'https://' . self::slug($name) . '.test',
            'api_token' => 't',
            'is_active' => true,
            'serves_subscriptions' => true,
        ]);
    }

    /**
     * A server the shop sells on today: on the fake panel (made this test's driver — `fakePanel()`), active, serving
     * links, with one selectable inbound (key "1") for a plan sold on the whole server to deliver to.
     *
     * @param array<string, mixed> $overrides
     */
    protected function sellingServer(string $name = 'آلمان', array $overrides = []): Server
    {
        $this->fakePanel();
        $server = $this->fakeServer($name, $overrides);
        $this->inbound($server, '1');

        return $server;
    }

    /**
     * A 3x-ui server with a token, as the admin just added it: nothing checked yet.
     *
     * @param array<string, mixed> $overrides
     */
    protected function panelServer(string $name = 'DE-1', array $overrides = []): Server
    {
        return Server::query()->create($overrides + [
            'name' => $name,
            'driver' => '3x-ui',
            'base_url' => 'https://' . self::slug($name) . '.example:2053/base',
            'api_token' => 'tok-1',
        ]);
    }

    /**
     * An inbound the server has synced: enabled and selectable, tagged after its key, on a port from it when numeric.
     *
     * @param array<string, mixed> $overrides
     */
    protected function inbound(Server $server, string $remoteKey, array $overrides = []): ServerInbound
    {
        return ServerInbound::query()->create($overrides + [
            'server_id' => $server->id,
            'remote_key' => $remoteKey,
            'tag' => "in-{$remoteKey}",
            'protocol' => 'vless',
            'port' => ctype_digit($remoteKey) ? 400 + (int) $remoteKey : 443,
            'remark' => "Inbound {$remoteKey}",
            'enabled' => true,
            'is_selectable' => true,
        ]);
    }

    /**
     * The one-month plan (120,000 Toman, 30 days, 30 GB, one device), active, sold on `$on` — whole
     * server entries in the order given.
     *
     * @param array<string, mixed> $overrides
     * @param Server|list<Server>|null $on
     */
    protected function plan(array $overrides = [], Server|array|null $on = null): Plan
    {
        $plan = Plan::query()->create($overrides + [
            'name' => 'یک‌ماهه',
            'price' => '120000.00',
            'duration_hours' => 720,
            'traffic_gb' => 30,
            'ip_limit' => 1,
            'is_active' => true,
            'sort' => Sorting::next(Plan::class),
        ]);

        foreach (is_array($on) ? $on : array_filter([$on]) as $server) {
            $this->planEntry($plan, $server);
        }

        return $plan;
    }

    /**
     * One server the plan is sold on: the whole server, or exactly the given inbounds.
     *
     * @param list<int> $inboundIds
     */
    protected function planEntry(Plan $plan, Server $server, array $inboundIds = []): PlanServer
    {
        $entry = $plan->servers()->create([
            'server_id' => $server->id,
            'all_inbounds' => $inboundIds === [],
            'sort' => $plan->servers()->count() + 1,
        ]);
        if ($inboundIds !== []) {
            $entry->inbounds()->attach($inboundIds);
        }

        return $entry;
    }

    /** @param array<string, mixed> $overrides */
    protected function category(array $overrides = []): PlanCategory
    {
        return PlanCategory::query()->create($overrides + ['name' => 'اقتصادی', 'sort' => Sorting::next(PlanCategory::class)]);
    }

    /**
     * A card-to-card method, enabled, after the wallet in checkout order, with one card. `$overrides['config']` is merged
     * into its settings (instructions, window), not swapped for them; a `card_number` and `card_holder` there are its
     * card's (a row of its own, as the method's form keeps it).
     *
     * @param int $autoApproveAfter Minutes before an unreviewed receipt is accepted; 0 = only by hand
     * @param array<string, mixed> $overrides
     */
    protected function cardMethod(string $label = 'کارت به کارت (ملت)', int $autoApproveAfter = 0, array $overrides = []): PaymentMethod
    {
        $config = (array) ($overrides['config'] ?? []) + [
            'card_number' => '6037997700001119',
            'card_holder' => 'AmoBot',
            'instructions' => '',
            'auto_approve_after' => $autoApproveAfter,
        ];
        $card = ['number' => (string) $config['card_number'], 'holder' => (string) $config['card_holder']];
        unset($config['card_number'], $config['card_holder']);

        $method = PaymentMethod::query()->create(['config' => $config] + $overrides + [
            'driver' => 'manual',
            'label' => $label,
            'enabled' => true,
            'sort' => Sorting::next(PaymentMethod::class),
        ]);
        $this->paymentCard($method, $card);

        return $method;
    }

    /**
     * Another card of a card method, enabled, after its others.
     *
     * @param array<string, mixed> $overrides
     */
    protected function paymentCard(PaymentMethod $method, array $overrides = []): PaymentCard
    {
        return $method->cards()->create($overrides + [
            'number' => '5892101012345670',
            'holder' => 'AmoBot',
            'enabled' => true,
            'sort' => $method->cards()->count() + 1,
        ]);
    }

    /**
     * A CubePay method (an online gateway), switched on, with the token FakeCubePay knows kept as its form keeps it —
     * encrypted (MethodSettings) — unless told another.
     *
     * @param array<string, mixed> $overrides
     */
    protected function cubePayMethod(string $label = 'پرداخت آنلاین', string $token = FakeCubePay::TOKEN, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(CubePayGateway::key(), $label, ['token' => $token], $overrides);
    }

    /**
     * A Zarinpal method (an online gateway), switched on, live unless `$sandbox`, with the code FakeZarinpal knows kept
     * as its form keeps it — encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function zarinpalMethod(string $label = 'زرین‌پال', bool $sandbox = false, string $merchant = FakeZarinpal::MERCHANT, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(ZarinpalGateway::key(), $label, ['merchant_id' => $merchant, 'sandbox' => $sandbox], $overrides);
    }

    /**
     * A Zibal method (an online gateway), switched on, live unless `$testMode`, with the merchant code FakeZibal knows —
     * `zibal` for its test account — kept as its form keeps it: encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function zibalMethod(string $label = 'زیبال', bool $testMode = false, string $merchant = FakeZibal::MERCHANT, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(ZibalGateway::key(), $label, ['test_mode' => $testMode, 'merchant' => $merchant], $overrides);
    }

    /**
     * An AtlasPay method (an online gateway), switched on, with the key FakeAtlasPay knows kept as its form keeps it —
     * encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function atlasPayMethod(string $label = 'اطلس‌پی', string $key = FakeAtlasPay::KEY, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(AtlasPayGateway::key(), $label, ['api_key' => $key], $overrides);
    }

    /**
     * An AbanGateway method (an online gateway), switched on, with the live key FakeAban knows kept as its form keeps it —
     * encrypted (MethodSettings) —, showing the card unless told not to.
     *
     * @param array<string, mixed> $overrides
     */
    protected function abanMethod(string $label = 'آبان گیت وی', string $key = FakeAban::KEY, bool $showCard = true, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(AbanGateway::key(), $label, ['api_key' => $key, 'show_card' => $showCard], $overrides);
    }

    /**
     * An AqayePardakht method (an online gateway), switched on, with the pin FakeAqayePardakht knows — `sandbox` for its
     * test service — kept as its form keeps it: encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function aqayePardakhtMethod(string $label = 'آقای پرداخت', string $pin = FakeAqayePardakht::PIN, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(AqayePardakhtGateway::key(), $label, ['pin' => $pin], $overrides);
    }

    /**
     * A BitPay.ir method (an online gateway), switched on, with the key FakeBitPayIr knows — BitPayIrGateway::TEST_API
     * for its test service — kept as its form keeps it: encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function bitPayIrMethod(string $label = 'بیت‌پی', string $api = FakeBitPayIr::API, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(BitPayIrGateway::key(), $label, ['api' => $api], $overrides);
    }

    /**
     * A NextPay method (an online gateway), switched on, with the key FakeNextPay knows kept as its form keeps it —
     * encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function nextPayMethod(string $label = 'نکست‌پی', string $key = FakeNextPay::KEY, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(NextPayGateway::key(), $label, ['api_key' => $key], $overrides);
    }

    /**
     * A Variza method (an online gateway), switched on, with the API key and webhook secret FakeVariza knows and the card
     * its payments go to, kept as its form keeps them: encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function varizaMethod(string $label = 'واریزا', string $key = FakeVariza::KEY, string $secret = FakeVariza::SECRET, string $card = VarizaGateway::RANDOM, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(VarizaGateway::key(), $label, ['api_key' => $key, 'webhook_secret' => $secret, 'card' => $card], $overrides);
    }

    /**
     * A Bluepal method (an online gateway), switched on, with the merchant id and API key FakeBluepal knows, kept as its
     * form keeps them — the key encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function bluepalMethod(string $label = 'بلو پال', string $merchant = FakeBluepal::MERCHANT, string $key = FakeBluepal::KEY, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(BluepalGateway::key(), $label, ['merchant_id' => $merchant, 'api_key' => $key], $overrides);
    }

    /**
     * A Rialit method (an online gateway), switched on, with the API key FakeRialit knows kept as its form keeps it —
     * encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function rialitMethod(string $label = 'ریالیت', string $key = FakeRialit::KEY, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(RialitGateway::key(), $label, ['api_key' => $key], $overrides);
    }

    /**
     * A Rikhtam crypto method (an online gateway), switched on, with the gateway key FakeRikhtam knows kept as its form
     * keeps it — encrypted (MethodSettings) —, the coin the customer's to pick unless `$coin`.
     *
     * @param array<string, mixed> $overrides
     */
    protected function rikhtamMethod(string $label = 'ریختم (ارز دیجیتال)', string $key = FakeRikhtam::KEY, string $coin = RikhtamDriver::ANY_COIN, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(RikhtamGateway::key(), $label, ['secret' => $key, 'coin' => $coin], $overrides);
    }

    /**
     * A NOWPayments method (an online gateway for crypto), switched on, with the API key and IPN secret FakeNowPayments
     * knows kept as its form keeps them — encrypted (MethodSettings) —, a dollar at `$rate` Toman, the coin the customer's
     * to pick unless `$coin`.
     *
     * @param array<string, mixed> $overrides
     */
    protected function nowPaymentsMethod(string $label = 'NOWPayments', string $key = FakeNowPayments::KEY, string $secret = FakeNowPayments::IPN_SECRET, int $rate = 100_000, string $coin = '', array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(NowPaymentsGateway::key(), $label, ['api_key' => $key, 'ipn_secret' => $secret, 'usd_rate' => $rate, 'coin' => $coin], $overrides);
    }

    /**
     * A Crypto Pay method (an online gateway for crypto, asked in dollars at the shop's rate), switched on, with the token
     * FakeCryptoPay knows kept as its form keeps it — encrypted (MethodSettings) —, on the test network when `$testnet`,
     * its invoices taking every coin unless `$assets`.
     *
     * @param array<string, mixed> $overrides
     */
    protected function cryptoPayMethod(string $label = 'کریپتوبات', string $token = FakeCryptoPay::TOKEN, bool $testnet = false, string $assets = '', array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(CryptoPayGateway::key(), $label, ['testnet' => $testnet, 'token' => $token, 'assets' => $assets], $overrides);
    }

    /**
     * An OxaPay method (an online gateway for crypto), switched on, with the merchant's key FakeOxaPay knows kept as its
     * form keeps it — encrypted (MethodSettings) —, opening test invoices when `$sandbox`. It has no rate of its own: the
     * shop's dollar is switched on in «نرخ ارز» at `$dollar` Toman (null leaves the rates as they are).
     *
     * @param array<string, mixed> $overrides
     */
    protected function oxaPayMethod(string $label = 'OxaPay', string $key = FakeOxaPay::KEY, bool $sandbox = false, ?string $dollar = '100000', array $overrides = []): PaymentMethod
    {
        if ($dollar !== null) {
            $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $dollar]]]);
        }

        return $this->gatewayMethod(OxaPayGateway::key(), $label, ['api_key' => $key, 'sandbox' => $sandbox], $overrides);
    }

    /**
     * A CoinPayments method (an online gateway for crypto, asked in dollars at the shop's rate), switched on, with the
     * account FakeCoinPayments knows, its secret kept as its form keeps it — encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function coinPaymentsMethod(string $label = 'CoinPayments', string $clientId = FakeCoinPayments::CLIENT, string $secret = FakeCoinPayments::SECRET, string $instance = 'a', array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(CoinPaymentsGateway::key(), $label, ['instance' => $instance, 'client_id' => $clientId, 'client_secret' => $secret], $overrides);
    }

    /**
     * A PayPing method (an online gateway), switched on, with the token FakePayPing knows kept as its form keeps it —
     * encrypted (MethodSettings) —, calling PayPing's server abroad when `$abroad`.
     *
     * @param array<string, mixed> $overrides
     */
    protected function payPingMethod(string $label = 'پی‌پینگ', string $token = FakePayPing::TOKEN, bool $abroad = false, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(PayPingGateway::key(), $label, ['token' => $token, 'foreign_server' => $abroad], $overrides);
    }

    /**
     * A PayStar method (an online gateway), switched on, with the gateway id and the sign key FakePayStar knows kept as its
     * form keeps them — encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function payStarMethod(string $label = 'پی‌استار', string $gatewayId = FakePayStar::GATEWAY, string $signKey = FakePayStar::SIGN_KEY, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(PayStarGateway::key(), $label, ['gateway_id' => $gatewayId, 'sign_key' => $signKey], $overrides);
    }

    /**
     * A method paid straight on TRON, switched on: `$coin` sent to the wallet FakeTronGrid knows, read with its key kept as
     * its form keeps it — encrypted (MethodSettings); '' for none. It has no rate of its own: the coin is switched on in
     * «نرخ ارز» at `$rate` Toman (null leaves the rates as they are).
     *
     * @param array<string, mixed> $overrides
     */
    protected function tronChainMethod(string $label = 'تتر روی ترون', string $address = FakeTronGrid::WALLET, string $coin = 'USDT', string $key = FakeTronGrid::KEY, ?string $rate = '100000', array $overrides = []): PaymentMethod
    {
        if ($rate !== null) {
            $this->service(RateUpdater::class)->configure(['currencies' => [$coin => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]]]);
        }

        return $this->gatewayMethod(TronChainDriver::KEY, $label, ['address' => $address, 'coin' => $coin, 'api_key' => $key], $overrides);
    }

    /**
     * A method paid straight on TON, switched on, as tronChainMethod() makes one: `$coin` (USDT, or TON: GRAM) sent to the
     * wallet FakeToncenter knows.
     *
     * @param array<string, mixed> $overrides
     */
    protected function tonChainMethod(string $label = 'تتر روی TON', string $address = FakeToncenter::WALLET, string $coin = 'USDT', string $key = FakeToncenter::KEY, ?string $rate = '100000', array $overrides = []): PaymentMethod
    {
        if ($rate !== null) {
            $this->service(RateUpdater::class)->configure(['currencies' => [$coin => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]]]);
        }

        return $this->gatewayMethod(TonChainDriver::KEY, $label, ['address' => $address, 'coin' => $coin, 'api_key' => $key], $overrides);
    }

    /**
     * A method paid straight on BNB Smart Chain, switched on: USDT sent to the wallet FakeBscNodes knows, read from the
     * owner's own node, its address kept as its form keeps it — encrypted (MethodSettings) —, or from the public ones with
     * '' for it. It has no rate of its own: USDT is switched on in «نرخ ارز» at 100,000 Toman.
     *
     * @param array<string, mixed> $overrides
     */
    protected function bscChainMethod(string $label = 'تتر روی BSC', string $address = FakeBscNodes::WALLET, string $node = FakeBscNodes::NODE, array $overrides = []): PaymentMethod
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);

        return $this->gatewayMethod(BscChainDriver::KEY, $label, ['address' => $address, 'node_url' => $node], $overrides);
    }

    /**
     * A Telegram Stars method (an online gateway, the shop's own bot), switched on, a Star counted as `$starUsd` dollars —
     * at the shop's dollar rate, which the test sets —, the bot being polled: no Stars are asked by one nobody hears.
     *
     * @param array<string, mixed> $overrides
     */
    protected function starsMethod(string $label = 'ستاره تلگرام', string $starUsd = '0.013', array $overrides = []): PaymentMethod
    {
        $this->service(BotState::class)->heartbeat();

        return $this->gatewayMethod(StarsGateway::key(), $label, ['star_usd' => $starUsd], $overrides);
    }

    /**
     * A Vandar method (an online gateway), switched on, with the API key FakeVandar knows kept as its form keeps it —
     * encrypted (MethodSettings).
     *
     * @param array<string, mixed> $overrides
     */
    protected function vandarMethod(string $label = 'وندار', string $key = FakeVandar::KEY, array $overrides = []): PaymentMethod
    {
        return $this->gatewayMethod(VandarGateway::key(), $label, ['api_key' => $key], $overrides);
    }

    /**
     * A method of the online gateway `$driver`, switched on, after the methods there are, its form's `$settings` kept as
     * the form keeps them — its secrets encrypted (MethodSettings).
     *
     * @param array<string, mixed> $settings By field name
     * @param array<string, mixed> $overrides
     */
    private function gatewayMethod(string $driver, string $label, array $settings, array $overrides): PaymentMethod
    {
        $gateway = $this->service(GatewayRegistry::class)->find($driver) ?? throw new \LogicException("No gateway is registered as {$driver}.");

        return PaymentMethod::query()->create($overrides + [
            'driver' => $driver,
            'label' => $label,
            'config' => $this->service(MethodSettings::class)->write($gateway, $settings),
            'enabled' => true,
            'sort' => Sorting::next(PaymentMethod::class),
        ]);
    }

    /** The wallet: the built-in method every shop has. */
    protected function walletMethod(): PaymentMethod
    {
        return PaymentMethod::query()->where('driver', 'wallet')->firstOrFail();
    }

    /**
     * A purchase of the plan on that server, still to be paid.
     *
     * @param array<string, mixed> $overrides
     */
    protected function purchaseOrder(User $user, Plan $plan, Server $server, array $overrides = []): Order
    {
        return Order::query()->create($overrides + [
            'user_id' => $user->id,
            'type' => OrderType::Purchase,
            'status' => OrderStatus::Pending,
            'plan_id' => $plan->id,
            'server_id' => $server->id,
            'amount' => $plan->price,
        ]);
    }

    /**
     * A wallet top-up of `$amount`, still to be paid.
     *
     * @param array<string, mixed> $overrides
     */
    protected function topUpOrder(User $user, string $amount, array $overrides = []): Order
    {
        return Order::query()->create($overrides + [
            'user_id' => $user->id,
            'type' => OrderType::WalletTopUp,
            'status' => OrderStatus::Pending,
            'amount' => $amount,
        ]);
    }

    /**
     * A payment of the order started on that method (a card, unless told otherwise) and not finished.
     *
     * @param array<string, mixed> $overrides
     */
    protected function cardPayment(Order $order, PaymentMethod $method, array $overrides = []): Payment
    {
        return Payment::query()->create($overrides + [
            'order_id' => $order->id,
            'payment_method_id' => $method->id,
            // A card method's payment is shown its first card.
            'card_id' => $method->cards()->value('id'),
            'status' => PaymentStatus::Pending,
            'amount' => $order->amount,
        ]);
    }

    /** The order paid by card the way the payments screen settles one: a receipt sent, then approved by the admin. */
    protected function paidByCard(Order $order, ?PaymentMethod $method = null): Payment
    {
        $payment = $this->receipt($this->cardPayment($order, $method ?? $this->cardMethod()));
        $this->service(PaymentService::class)->approve($payment, 'admin');

        return $payment->refresh();
    }

    /** The customer sent a photo of the receipt (Telegram message `$messageId`): the payment now waits for review. */
    protected function receipt(Payment $payment, ?string $note = null, int $messageId = self::RECEIPT_MESSAGE): Payment
    {
        self::assertTrue($this->service(PaymentService::class)->submitReceipt($payment, 'receipt-1', $note, null, $messageId), 'The payment did not take the receipt.');

        return $payment;
    }

    /**
     * An active service on that server, named `$name` on the panel, with the plan's quota and term
     * running from now.
     *
     * @param array<string, mixed> $overrides
     */
    protected function subscription(User $user, Plan $plan, Server $server, string $name, array $overrides = []): Subscription
    {
        return Subscription::query()->create($overrides + [
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'server_id' => $server->id,
            'remote_name' => $name,
            'subscription_url' => 'https://fake.test/sub/' . $name,
            'status' => SubscriptionStatus::Active,
            'traffic_limit_bytes' => $plan->trafficBytes(),
            'ip_limit' => $plan->ip_limit,
            'duration_hours' => $plan->duration_hours,
            'starts_at' => now(),
            'expires_at' => $plan->duration_hours > 0 ? now()->addHours($plan->duration_hours) : null,
        ]);
    }

    /**
     * The service, its client on the fake panel as the row has it (switched off there when `$enabled` is false) — for a
     * test whose panel is asked about it: `$this->mirrored($this->subscription(…))`.
     */
    protected function mirrored(Subscription $subscription, bool $enabled = true): Subscription
    {
        FakeProvider::mirror($subscription, $enabled);

        return $subscription;
    }

    /**
     * A service support made on the server's panel by hand that the customer added by its link (ServiceClaims), claimed
     * now: no plan — its next renewal picks one —, 30 GB and one device for 30 days from now — `$overrides` its columns.
     * Its client is not on the fake panel until a test puts it there (`mirrored()`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function claimedSubscription(User $user, Server $server, string $name, array $overrides = []): Subscription
    {
        return Subscription::query()->create($overrides + [
            'user_id' => $user->id,
            'server_id' => $server->id,
            'remote_name' => $name,
            'subscription_url' => 'https://fake.test/sub/' . $name,
            'status' => SubscriptionStatus::Active,
            'claimed_at' => now(),
            'traffic_limit_bytes' => Traffic::bytesOfGb(30),
            'ip_limit' => 1,
            'duration_hours' => 720,
            'starts_at' => now(),
            'expires_at' => now()->addHours(720),
        ]);
    }

    /**
     * A channel the customer must join, public under `@channel<n>` unless told otherwise.
     *
     * @param array<string, mixed> $overrides
     */
    protected function channel(int $chatId, string $title, array $overrides = []): BotChannel
    {
        return BotChannel::query()->create($overrides + [
            'chat_id' => $chatId,
            'type' => 'channel',
            'title' => $title,
            'username' => 'channel' . abs($chatId),
            'sort' => Sorting::next(BotChannel::class),
        ]);
    }

    /**
     * The start menu as inline buttons under the greeting (a reply menu is the default), so first-level
     * screens carry the inline "back".
     *
     * @param list<list<array{action: string, label: string, style?: string|null, icon?: string|null}>> $rows
     */
    protected function inlineStartMenu(array $rows = [[['action' => 'services', 'label' => 'سرویس‌های من']]]): void
    {
        $this->service(KeyboardLayouts::class)->save('start', ['type' => 'inline', 'rows' => $rows]);
    }

    /**
     * The admins' report group, connected with every topic made — threads FIRST_THREAD, FIRST_THREAD + 1, … in Topic
     * order — as the bot leaves it once the admin used the panel's link.
     *
     * @return array<string, int> Thread id by topic
     */
    protected function reportGroup(int $chatId = self::REPORT_GROUP): array
    {
        $this->service(ReportGroupState::class)->connected($chatId, 'گزارش‌های فروشگاه');

        $threads = [];
        foreach (Topic::cases() as $i => $topic) {
            $threads[$topic->value] = self::FIRST_THREAD + $i;
            ReportTopic::query()->create(['topic' => $topic, 'thread_id' => self::FIRST_THREAD + $i]);
        }

        return $threads;
    }

    /**
     * A level of the agents: «طلایی», its traffic at 3,000 Toman a GB, after the levels there are.
     *
     * @param array<string, mixed> $overrides
     */
    protected function agencyLevel(array $overrides = []): AgencyLevel
    {
        return AgencyLevel::query()->create($overrides + ['name' => 'طلایی', 'price_per_gb' => '3000', 'sort' => Sorting::next(AgencyLevel::class)]);
    }

    /**
     * The fixtures' customer of the main bot as an agent on the level (the first there is, or a fresh «طلایی»), with
     * `$credit` Toman their wallet may go below zero by, and their shop open as an approval opens it (their bot's row, no
     * token yet, with its wallet) — the agency program switched on when it is off.
     *
     * @param array<string, mixed> $overrides
     */
    protected function agent(?AgencyLevel $level = null, string $credit = '0', array $overrides = []): User
    {
        if (!$this->service(AgencySettings::class)->enabled()) {
            $this->agencyProgram();
        }

        $level ??= AgencyLevel::query()->oldest('id')->first() ?? $this->agencyLevel();
        $agent = CurrentBot::run(Bot::MAIN, fn(): User => $this->customer($overrides + ['agency_level_id' => $level->id, 'credit_limit' => $credit]));
        $bot = $agent->ownBot()->create();
        CurrentBot::run($bot, fn() => $this->service(PaymentMethods::class)->createBuiltins());

        return $agent->refresh();
    }

    /**
     * An agent's bot, its token handed over (FakeTelegram::AGENT_TOKEN, @agent_shop_bot) — an agent made for it when
     * none is given — with `$traffic` GB the bot may sell (bought: one line of its ledger).
     *
     * @param array<string, mixed> $overrides
     */
    protected function agentBot(?User $agent = null, int $traffic = 100, array $overrides = []): Bot
    {
        $agent ??= $this->agent(overrides: ['telegram_id' => self::AGENT_TELEGRAM_ID, 'username' => 'agent']);
        $bot = $agent->ownBot ?? self::fail('The agent has no shop.');
        $bot->forceFill($overrides + [
            'token' => FakeTelegram::AGENT_TOKEN,
            'telegram_id' => (int) strstr(FakeTelegram::AGENT_TOKEN, ':', true),
            'username' => 'agent_shop_bot',
            'title' => 'فروشگاه نماینده',
            'connected_at' => now(),
        ])->save();
        if ($traffic > 0) {
            $this->service(TrafficPool::class)->add($bot, Traffic::bytesOfGb($traffic));
        }

        return $bot;
    }

    /** The agent's bot brought to `$gb` GB it may sell, with one line of its ledger — the shop setting it right. */
    protected function traffic(Bot $bot, int $gb): Bot
    {
        $difference = Traffic::bytesOfGb($gb) - $bot->trafficBalance();
        if ($difference !== 0) {
            $this->service(TrafficPool::class)->adjust($bot, $this->panelActor(), $difference, 'test');
        }

        return $bot;
    }

    /**
     * One group of the current bot's settings saved as the bot settings screen saves it («general», «wallet», «reminders»…),
     * `$values` over what the screen shows now — so a group that gains a field leaves the tests that set others as they are.
     *
     * @param array<string, mixed> $values The group's fields to change
     */
    protected function botSettings(string $group, array $values): void
    {
        $screen = $this->service(BotSettingsScreen::class);
        $screen->save($group, $values + $screen->present());
    }

    /** The agency program, switched on (or off) — agents start without credit; traffic offered as 50/100 GB, 10 GB at least. */
    protected function agencyProgram(bool $enabled = true, string $credit = '0'): void
    {
        $settings = $this->service(AgencySettings::class);
        $settings->save(['enabled' => $enabled, 'default_credit' => $credit, 'traffic_presets' => [50, 100], 'traffic_min' => 10] + $settings->present());
    }

    /**
     * An agent's terms of selling, as the owner's agents page gives them (AgencyStanding::change()): `$expiresAt` (null:
     * never) and `$minimum` Toman of traffic a Jalali month (null: none).
     */
    protected function sellingTerms(Bot $bot, ?Carbon $expiresAt, ?string $minimum = null): Bot
    {
        $standing = $this->service(AgencyStanding::class);
        if ($standing->change($bot, new SellingTerms($expiresAt, $minimum))) {
            $standing->settle($bot);
        }

        return $bot->refresh();
    }

    /**
     * The referral program, switched on (or off): `$rate` percent of the money a referral pays — a renewal's too — or of
     * their first only; no start gift, no plan reward, the alerts at their defaults — unless `$overrides` (the group's
     * fields by name) says otherwise.
     *
     * @param array<string, mixed> $overrides
     */
    protected function referralProgram(bool $enabled = true, bool $firstOnly = false, int $rate = 10, array $overrides = []): void
    {
        $this->botSettings('referral', $overrides + [
            'referral_enabled' => $enabled,
            'referral_rate' => $rate,
            'referral_renewal_rate' => $rate,
            'referral_first_only' => $firstOnly,
            'referral_start_referrer' => 0,
            'referral_start_invitee' => 0,
            'referral_start_when' => 'purchase',
            'referral_reward_every' => 0,
            'referral_reward_plan_id' => null,
            'referral_alert_burst' => 10,
            'referral_alert_minutes' => 60,
            'referral_alert_idle' => 20,
        ]);
    }

    /**
     * An alert on a referrer whose referrals look made up — ten joined through their link in the window — standing
     * until support clears it.
     *
     * @param array<string, mixed> $overrides
     */
    protected function referralAlert(User $referrer, array $overrides = []): ReferralAlert
    {
        return ReferralAlert::query()->create($overrides + ['referrer_id' => $referrer->id, 'reason' => AlertReason::Burst, 'count' => 10]);
    }

    /** A customer's request to become an agent, waiting for support. */
    protected function agencyRequest(User $user): AgencyRequest
    {
        return AgencyRequest::query()->create(['user_id' => $user->id, 'note' => 'کانال فروش دارم']);
    }

    /** An agent's request for their agency's end to be moved on («درخواست تمدید نمایندگی»), waiting for support. */
    protected function renewalRequest(User $agent): AgencyRequest
    {
        return AgencyRequest::query()->create(['user_id' => $agent->id, 'kind' => AgencyRequestKind::Renewal->value]);
    }

    /**
     * One of the admin's customer groups, last in their order, with these customers in it.
     *
     * @param list<User> $members
     * @param array<string, mixed> $overrides
     */
    protected function customerGroup(string $name = 'VIP', array $members = [], array $overrides = []): CustomerGroup
    {
        $group = CustomerGroup::query()->create($overrides + ['name' => $name, 'sort' => Sorting::next(CustomerGroup::class)]);
        $group->users()->attach(array_map(static fn(User $user): int => $user->id, $members));

        return $group;
    }

    /**
     * The current shop's website, switched on: at https://shop.example, called from http://localhost:3000 too while its
     * site is being built, its customers signing in with Telegram under WEBSITE_CLIENT_ID (the popup; no client secret
     * for the redirect) — with a key of its own.
     *
     * @param array<string, mixed> $overrides
     */
    protected function website(array $overrides = []): Website
    {
        return Website::query()->create($overrides + [
            'key' => bin2hex(random_bytes(12)),
            'enabled' => true,
            'url' => 'https://shop.example',
            'origins' => ['http://localhost:3000'],
            'telegram_login' => true,
            'telegram_client_id' => self::WEBSITE_CLIENT_ID,
        ]);
    }

    /**
     * The current shop's Telegram mini app, switched on — with a key of its own.
     *
     * @param array<string, mixed> $overrides
     */
    protected function miniApp(array $overrides = []): MiniApp
    {
        return MiniApp::query()->create($overrides + ['key' => bin2hex(random_bytes(12)), 'enabled' => true]);
    }

    /**
     * The launch data Telegram hands the shop's mini app it opens for `$telegramId` (`Telegram.WebApp.initData`), made
     * now unless `$madeAt` says when, from a link that carried `$startParam` when one is given — signed with the main
     * bot's token (FakeTelegram::TOKEN, which telegram() configures), or an agent's bot's (`$token`:
     * FakeTelegram::AGENT_TOKEN, agentBot()'s).
     */
    protected function launchData(int $telegramId = self::TELEGRAM_ID, ?Carbon $madeAt = null, ?string $startParam = null, string $token = FakeTelegram::TOKEN): string
    {
        return TelegramLaunch::initData($telegramId, $madeAt ?? now(), $token, $startParam);
    }

    /**
     * The customer signed in on the shop's website as a sign-in signs them in — a session opened from Chrome on Windows,
     * at 203.0.113.7, with a password —, `$overrides` written on its row afterwards (its use, its end, how it signed in):
     * the bearer token it opens.
     *
     * @param array<string, mixed> $overrides
     */
    protected function customerSession(User $user, array $overrides = []): string
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://shop.example/', ['REMOTE_ADDR' => '203.0.113.7'])
            ->withHeader('User-Agent', self::CHROME_ON_WINDOWS);
        // In the customer's own shop, as their website's sign-in opens it.
        $signedIn = CurrentBot::run($user->shop(), fn() => $this->service(CustomerSessions::class)->open($user, $request, SignInMethod::Password));
        if ($overrides !== []) {
            $signedIn->session->forceFill($overrides)->save();
        }

        return $signedIn->token;
    }

    /**
     * The customer's two-factor sign-in turned on as their website turns it on — a new secret for their authenticator
     * app (TwoFactor::setup()), and its first code at the shop's clock now (enable()): the secret, to make the app's
     * codes with (Core\Security\Totp::code()), and their recovery codes. The code of this step is taken: the next sign-in
     * asks one of a later step (move the clock 30 seconds).
     *
     * @return array{secret: string, recovery_codes: list<string>}
     */
    protected function twoFactorOn(Website $website, User $user): array
    {
        $twoFactor = $this->service(TwoFactor::class);
        $secret = $twoFactor->setup($website, $user)['secret'];
        $codes = $twoFactor->enable($user, ['code' => Totp::code($secret)]);

        return ['secret' => $secret, 'recovery_codes' => $codes];
    }

    /**
     * A support ticket of the customer's, opened from the website with its first message (`$body`) — waiting on support
     * unless `$overrides` (written on its row) say otherwise: its status, the service it is about, a rating.
     *
     * @param array<string, mixed> $overrides
     */
    protected function ticket(User $user, string $subject = 'قطعی اتصال', string $body = 'سرویس من وصل نمی‌شود.', array $overrides = []): Ticket
    {
        $ticket = Ticket::query()->create(['user_id' => $user->id, 'subject' => $subject, 'last_message_at' => now()]);
        TicketMessage::query()->create(['ticket_id' => $ticket->id, 'author' => TicketAuthor::Customer, 'body' => $body, 'channel' => TicketChannel::Web]);
        if ($overrides !== []) {
            $ticket->forceFill($overrides)->save();
        }

        return $ticket->refresh();
    }

    /** `$count` more messages in the ticket — support's and the customer's in turn, as rows: a long conversation. */
    protected function ticketMessages(Ticket $ticket, int $count): void
    {
        foreach (range(1, $count) as $n) {
            $support = $n % 2 === 1;
            TicketMessage::query()->create([
                'ticket_id' => $ticket->id,
                'author' => $support ? TicketAuthor::Support : TicketAuthor::Customer,
                'reviewer' => $support ? 'root' : null,
                'body' => "پیام {$n}",
                'channel' => $support ? TicketChannel::Panel : TicketChannel::Web,
            ]);
        }
    }

    /**
     * A review of the shop written on its website — by `$writer`, the customer signed in there (null: a guest) —, waiting
     * on support unless `$overrides` (written on its row) say otherwise: its status, who decided it and when, its context.
     *
     * @param array<string, mixed> $overrides
     */
    protected function review(?User $writer = null, string $name = 'Ali R.', int $rating = 5, string $body = 'سرعت عالی و پشتیبانی خوب.', array $overrides = []): Review
    {
        $review = Review::query()->create(['user_id' => $writer?->id, 'name' => $name, 'rating' => $rating, 'body' => $body]);
        if ($overrides !== []) {
            $review->forceFill($overrides)->save();
        }

        return $review->refresh();
    }

    /**
     * A wallet-paid purchase of the plan on that server (its price credited first; a free plan takes nothing): ordered,
     * paid — and delivered, or the test stops here.
     */
    protected function buy(User $user, Plan $plan, Server $server): Order
    {
        if (Money::isPositive($plan->price)) {
            $this->service(WalletService::class)->credit($user, $plan->price, 'test');
        }
        $order = $this->service(OrderService::class)->openPurchase($user, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);

        return $order;
    }

    /**
     * A wallet-paid renewal of the service on the plan (its own unless another is given): credited, ordered, paid — and
     * delivered by its panel, or the test stops here. The service is read again afterwards. `$replacing`: its customer
     * was shown the renewals ahead it replaces (CustomerRenewal::ahead()), as a door that warned passes them on — without
     * it, one with a renewal ahead lands in the wallet.
     */
    protected function renew(Subscription $subscription, ?Plan $plan = null, bool $replacing = false): Order
    {
        $plan ??= $subscription->plan ?? self::fail('The service has no plan to renew on.');
        $this->service(WalletService::class)->credit($subscription->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($subscription->user, $subscription, $plan);
        if ($replacing) {
            $order->forceFill(['replaces_seen' => CustomerRenewal::ahead($subscription)->modelKeys()])->save();
        }
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $subscription->refresh();

        return $order;
    }

    /**
     * Extra traffic, time or devices for the service at `$price`, paid from the wallet: credited, ordered, paid — and
     * delivered by its panel, or the test stops here. The service is read again afterwards.
     */
    protected function paidExtra(Subscription $subscription, ExtraKind $kind, int $quantity, string $price): Order
    {
        $this->service(WalletService::class)->credit($subscription->user, $price, 'test');
        $order = $this->service(OrderService::class)->openExtra($subscription->user, $subscription, $kind, $quantity, $price);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $subscription->refresh();

        return $order;
    }

    /**
     * `$quantity` of `$kind` for the service bought through the shop's one checkout, at what it costs now — from the
     * wallet unless another way to pay is given.
     */
    protected function buyExtra(Subscription $subscription, ExtraKind $kind, int $quantity, ?PaymentMethod $method = null): CheckoutResult
    {
        $price = $this->service(CustomerExtras::class)->quote($subscription, $kind, $quantity);
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($subscription->user, $method ?? $this->walletMethod(), $kind->orderType(), $price, static fn(?OrderKey $key): Order => $orders->openExtra($subscription->user, $subscription, $kind, $quantity, $price, $key));
    }

    /**
     * The current shop selling «حجم و زمان اضافه» as its bot settings save it: 2,000 Toman a GB — 10 GB offered at
     * 18,000, 50 GB at the price of a GB —, any 1 to 100 GB typed; 1,000 Toman a day — 7 days at the price of a day, 30
     * at 25,000 —, any 1 to 60 days typed; `$overrides` the group's fields.
     *
     * @param array<string, mixed> $overrides
     */
    protected function extrasOnSale(array $overrides = []): void
    {
        $this->botSettings('extras', $overrides + [
            'extras_enabled' => true,
            'extra_traffic_price' => '2000',
            'extra_traffic_options' => [['quantity' => 10, 'price' => '18000'], ['quantity' => 50, 'price' => null]],
            'extra_traffic_min' => 1,
            'extra_traffic_max' => 100,
            'extra_time_price' => '1000',
            'extra_time_options' => [['quantity' => 7, 'price' => null], ['quantity' => 30, 'price' => '25000']],
            'extra_time_min' => 1,
            'extra_time_max' => 60,
        ]);
    }

    /**
     * «سرویس دلخواه» switched on in the main shop as its bot settings save it, on `$servers`: a GB at 3,000 Toman, from 50
     * GB at 2,500; a day at 2,000, from 30 days at 1,500; 1 to 500 GB (10, 50 and 100 offered), 1 to 90 days (30 and 60
     * offered); two devices — `$overrides` the group's fields.
     *
     * @param list<Server> $servers
     * @param array<string, mixed> $overrides
     */
    protected function customServicesOn(array $servers, array $overrides = []): void
    {
        $this->botSettings('custom_services', $overrides + [
            'custom_enabled' => true,
            'custom_traffic_tiers' => [['from' => 1, 'price' => '3000'], ['from' => 50, 'price' => '2500']],
            'custom_traffic_min' => 1,
            'custom_traffic_max' => 500,
            'custom_traffic_options' => [10, 50, 100],
            'custom_days_tiers' => [['from' => 1, 'price' => '2000'], ['from' => 30, 'price' => '1500']],
            'custom_days_min' => 1,
            'custom_days_max' => 90,
            'custom_days_options' => [30, 60],
            'custom_devices' => 2,
            'custom_servers' => array_map(static fn(Server $server): int => $server->id, $servers),
        ]);
    }

    /**
     * The current shop selling «کاربر اضافه» beside extrasOnSale()'s traffic and time: 30,000 Toman a device for 30
     * days — one device offered at that price, two at 50,000 —, any 1 to 5 typed; `$overrides` the group's fields.
     *
     * @param array<string, mixed> $overrides
     */
    protected function extraDevicesOnSale(array $overrides = []): void
    {
        $this->extrasOnSale($overrides + [
            'extra_devices_price' => '30000',
            'extra_devices_options' => [['quantity' => 1, 'price' => null], ['quantity' => 2, 'price' => '50000']],
            'extra_devices_min' => 1,
            'extra_devices_max' => 5,
        ]);
    }

    /** «افزودن سرویس با لینک» switched on (or off) in the main shop, as the bot settings save the switch. */
    protected function claimsOn(bool $enabled = true): void
    {
        $this->botSettings('service_claims', ['claim_enabled' => $enabled]);
    }

    /** «انتقال سرویس» offered to the current shop's customers (or not), as the bot settings save the switch. */
    protected function transfersOn(bool $enabled = true): void
    {
        $this->botSettings('service_transfers', ['transfer_enabled' => $enabled]);
    }

    /**
     * «انتقال موجودی» offered to the current shop's customers, as the bot settings save it: 10,000 to 5,000,000 Toman a
     * transfer and 10,000,000 a day unless `$values` (the group's fields) say otherwise.
     *
     * @param array<string, mixed> $values
     */
    protected function walletTransfersOn(array $values = []): void
    {
        $this->botSettings('wallet_transfers', $values + ['wallet_transfer_enabled' => true]);
    }

    /** Gift codes switched on (or off) in the current shop, as the bot settings save the switch. */
    protected function giftCodesOn(bool $enabled = true): void
    {
        $this->botSettings('gift_codes', ['gift_codes_enabled' => $enabled]);
    }

    /**
     * A gift code of the current shop, as a batch makes it: 50,000 Toman for the wallet, in the batch «نوروز», for ever —
     * `$overrides` its columns (a plan's: `kind` plan, `amount` null, `plan_id`; taken: `redeemed_by`, `redeemed_at`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function giftCode(string $code = 'NOWRUZ7K3M9QXAPT', array $overrides = []): GiftCode
    {
        $gift = new GiftCode();
        $gift->forceFill($overrides + ['code' => $code, 'batch' => 'نوروز', 'kind' => GiftCodeKind::Wallet, 'amount' => '50000'])->save();

        return $gift->refresh();
    }

    /**
     * The current shop's lucky wheel switched on as its bot settings save it: free, a spin every 24 hours, for everyone —
     * `$overrides` the group's fields.
     *
     * @param array<string, mixed> $overrides
     */
    protected function wheelOn(array $overrides = []): void
    {
        $this->botSettings('wheel', $overrides + ['wheel_enabled' => true, 'wheel_cooldown_hours' => 24, 'wheel_buyers_only' => false, 'wheel_cost' => 0]);
    }

    /**
     * A slice of the current shop's lucky wheel, after the ones it has: 10,000 Toman for the wallet, weight 1, on —
     * `$overrides` its columns (`kind`, `amount`, `plan_id`, `weight`, `enabled`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function wheelPrize(string $label = '۱۰ هزار تومان', array $overrides = []): WheelPrize
    {
        $prize = new WheelPrize();
        $prize->forceFill($overrides + ['label' => $label, 'kind' => RewardKind::Wallet, 'amount' => '10000', 'weight' => 1, 'enabled' => true, 'sort' => Sorting::next(WheelPrize::class)])->save();

        return $prize->refresh();
    }

    /**
     * A spin of the current shop's lucky wheel the customer made, as it is kept once given: 10,000 Toman for the wallet —
     * `$overrides` its columns (`kind`, `label`, `amount`, `outcome`, `order_id`, `subscription_id`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function wheelSpin(User $user, array $overrides = []): WheelSpin
    {
        $spin = new WheelSpin();
        $spin->forceFill($overrides + ['user_id' => $user->id, 'kind' => RewardKind::Wallet, 'label' => '۱۰ هزار تومان', 'amount' => '10000'])->save();

        return $spin->refresh();
    }

    /**
     * A loyalty tier of the current shop: a customer who spent `$minSpent` Toman is on it, it takes `$discount` percent off
     * and adds `$cashback` percent of cashback — `$overrides` its columns.
     *
     * @param array<string, mixed> $overrides
     */
    protected function loyaltyTier(string $name = 'طلایی', string $minSpent = '500000', int $discount = 5, int $cashback = 2, array $overrides = []): LoyaltyTier
    {
        $tier = new LoyaltyTier();
        $tier->forceFill($overrides + ['name' => $name, 'min_spent' => $minSpent, 'discount_percent' => $discount, 'cashback_percent' => $cashback])->save();

        return $tier->refresh();
    }

    /**
     * A cashback rule of the current shop, on: `$percent` of what a delivered purchase or renewal paid, for anyone, any way
     * paid — `$overrides` its columns (`order_types`, `customer_group_id`, `payment_method_id`, `enabled`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function cashbackRule(int $percent = 10, array $overrides = []): CashbackRule
    {
        $rule = new CashbackRule();
        $rule->forceFill($overrides + ['percent' => $percent, 'order_types' => null, 'enabled' => true, 'sort' => Sorting::next(CashbackRule::class)])->save();

        return $rule->refresh();
    }

    /** The current shop's cashback switched on (the bot settings' `cashback` group), or off. */
    protected function cashbackOn(bool $enabled = true): void
    {
        $this->botSettings('cashback', ['cashback_enabled' => $enabled]);
    }

    /**
     * The current shop's nightly draw switched on as its bot settings save it: at 22:00, one winner, 50,000 Toman for the
     * wallet, every paid order an entry, agents left out — `$overrides` the group's fields.
     *
     * @param array<string, mixed> $overrides
     */
    protected function lotteryOn(array $overrides = []): void
    {
        $this->botSettings('lottery', $overrides + [
            'lottery_enabled' => true,
            'lottery_time' => '22:00',
            'lottery_winners' => 1,
            'lottery_prize' => 'wallet',
            'lottery_wallet' => '50000',
            'lottery_entries' => 'order',
            'lottery_exclude_agents' => true,
        ]);
    }

    /**
     * A discount code of the current shop, switched on: `$value` percent off anything a code takes, for anyone, no window,
     * no limit — `$overrides` its columns (`type`, `max_discount`, `min_amount`, `order_types`, `plan_ids`, `server_ids`,
     * `first_purchase_only`, `starts_at`, `ends_at`, `max_uses`, `per_user`, `enabled`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function discountCode(string $code = 'NOWRUZ', int $value = 20, array $overrides = []): DiscountCode
    {
        $row = new DiscountCode();
        $row->forceFill($overrides + ['code' => $code, 'type' => DiscountType::Percent, 'value' => (string) $value, 'enabled' => true])->save();

        return $row->refresh();
    }

    /**
     * A timed sale of the current shop, running: `$percent` off every plan for every kind a discount takes, no window —
     * `$overrides` its columns (`order_types`, `plan_ids`, `starts_at`, `ends_at`, `enabled`).
     *
     * @param array<string, mixed> $overrides
     */
    protected function sale(string $name = 'فروش ویژه نوروز', int $percent = 20, array $overrides = []): Sale
    {
        $sale = new Sale();
        $sale->forceFill($overrides + ['name' => $name, 'percent' => $percent, 'enabled' => true])->save();

        return $sale->refresh();
    }

    /**
     * The name as a host label: its Latin letters and digits, with a mark of its own for a name that has others — two
     * servers at one address are one panel (Server::ofItsPanel()).
     */
    private static function slug(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

        return preg_match('/[^\x20-\x7e]/', $name) === 1 ? ltrim($slug . '-', '-') . 'n' . hash('crc32b', $name) : $slug;
    }
}
