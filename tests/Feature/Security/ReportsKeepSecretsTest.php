<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Auth\Actor;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Enums\SellingSuspension;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Referrals\Models\ReferralAlert;
use App\Modules\Reviews\Models\Review;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Subscriptions\Enums\MigrationMode;
use App\Modules\Subscriptions\Models\ServerMigration;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServiceCredentials;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\DailyFigures;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransfer;
use App\Modules\Users\Services\WalletTransfers;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Support\GiftRows;

/**
 * What the report group is never shown, whoever is in it — it may hold people who manage nothing: a service's username,
 * password or configs, a panel's, a bot's or a gateway's secret, the owner's login; and in an agent's group no server's
 * address nor what a panel said to its owner. Every report there is (each public method of ShopReports) is made of rows
 * that hold them all, in the main shop and in an agent's; a new one is walked by itself, and fails until what it takes is
 * known here (argument()).
 */
final class ReportsKeepSecretsTest extends BotTestCase
{
    use GiftRows;

    /** Never in any group's report, however it is made: each a mark that is in no name, link or address the group may read. */
    private const SECRETS = [
        "the service's username" => 'svc-user-5ecret',
        "the service's password" => 'svc-pass-5ecret',
        "the service's configs" => 'config-5ecret',
        "the panel's token" => 'panel-token-5ecret',
        "the panel's password" => 'panel-pass-5ecret',
        "the panel's two-factor secret" => 'panel-totp-5ecret',
        "the proxy's password" => 'proxy-pass-5ecret',
        "the gateway's key" => '5ecretkey',
        "the owner's username" => 'owner-login-5ecret',
        "the bot's webhook secret" => 'hook-5ecret',
    ];

    /** Nor these in an agent's group: they are the owner's. */
    private const OWNERS = ['the server\'s address' => 'panel-address.example', "the panel's own words" => 'panel-said-this'];

    /** ShopReports' public methods that report nothing: its static ones only word a line. */
    private const NO_REPORT = ['__construct', 'takeQueued'];

    /** Reports of the installation's alone, the main shop's group reading them whichever shop they are of. */
    private const TO_MAIN = [
        'agencyRequested', 'agencyDecided', 'agencySuspended', 'agencyResumed', 'serverDown', 'serverUp', 'clientMaybeLeft', 'serviceLost', 'migrationStarted', 'migrationEnded',
        'rateStale', 'rateFresh', 'rateHeld', 'rateWaiting', 'rateSourceDown', 'rateSourceUp',
    ];

    /** @var array<string, mixed> What the reports are made of, by type: made once a test */
    private array $made = [];

    /** @return iterable<string, array{string, bool}> */
    public static function reports(): iterable
    {
        foreach ((new \ReflectionClass(ShopReports::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (!$method->isStatic() && !in_array($method->name, self::NO_REPORT, true)) {
                yield "{$method->name}, the main shop's" => [$method->name, false];
                if (!in_array($method->name, self::TO_MAIN, true)) {
                    yield "{$method->name}, an agent's" => [$method->name, true];
                }
            }
        }
    }

    #[DataProvider('reports')]
    public function testNoReportShowsTheGroupASecret(string $name, bool $agents): void
    {
        Carbon::setTestNow('2026-11-27 12:00:00');
        $this->config(['admin.username' => 'owner-login-5ecret', 'telegram.webhook_secret' => 'hook-5ecret']);
        $this->reportGroup();
        $bot = CurrentBot::main();
        if ($agents) {
            $bot = $this->agentBot();
            $bot->forceFill(['webhook_secret' => 'hook-5ecret'])->save();
            CurrentBot::run($bot, fn() => $this->reportGroup(self::REPORT_GROUP - 1));
        }

        CurrentBot::run($bot, function () use ($name, $bot): void {
            $this->rows($name);
            $method = new \ReflectionMethod(ShopReports::class, $name);
            $arguments = array_map(fn(\ReflectionParameter $parameter): mixed => $this->argument($parameter, $bot), $method->getParameters());
            ReportMessage::query()->withoutGlobalScope(CurrentBot::SCOPE)->delete();

            $method->invokeArgs($this->service(ShopReports::class), $arguments);
        });

        $reports = ReportMessage::query()->withoutGlobalScope(CurrentBot::SCOPE)->get();
        self::assertNotEmpty($reports, 'nothing was reported: what is asked of it below would prove nothing');
        foreach ($reports as $report) {
            $said = (string) json_encode($report->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            foreach (self::SECRETS + ($agents && $report->bot_id === $bot->id ? self::OWNERS : []) as $what => $secret) {
                self::assertStringNotContainsStringIgnoringCase($secret, $said, $what);
            }
        }
    }

    /** The shop as the reports find it, each secret where the shop keeps it. */
    private function rows(string $report): void
    {
        $server = $this->sellingServer('آلمان', [
            'base_url' => 'https://panel-address.example/hidden', 'api_token' => 'panel-token-5ecret', 'username' => 'root', 'password' => 'panel-pass-5ecret',
            'totp_secret' => 'panel-totp-5ecret', 'proxy_host' => 'proxy.example', 'proxy_port' => 1080, 'proxy_username' => 'px', 'proxy_password' => 'proxy-pass-5ecret',
        ]);
        $customer = $this->customer(['telegram_id' => 6001, 'username' => 'reza', 'first_name' => 'Reza']);
        $plan = $this->plan([], $server);
        $service = $this->subscription($customer, $plan, $server, 'reza_1', ['configs' => ['vless://config-5ecret@de.example:443#DE']]);
        ServiceCredentials::keep($service, new Credentials('svc-user-5ecret', 'svc-pass-5ecret'));
        $order = $this->purchaseOrder($customer, $plan, $server, [
            'status' => $report === 'orderFailed' ? OrderStatus::Failed : OrderStatus::Fulfilled,
            'subscription_id' => $service->id, 'fulfilled_at' => now(), 'notes' => 'پنل جواب نداد', 'diagnosis' => 'panel-said-this',
        ]);
        $payment = $this->cardPayment($order, $this->zarinpalMethod(merchant: '5ecretkey-0000-0000-0000-000000000000'), ['status' => PaymentStatus::Paid, 'paid_at' => now(), 'receipt_at' => now(), 'receipt_file_id' => 'photo-1']);
        $ticket = $this->ticket($customer);

        $this->made = [
            User::class => $customer,
            Server::class => $server,
            Subscription::class => $service->refresh(),
            Order::class => $order->refresh(),
            Payment::class => $payment->refresh(),
            Ticket::class => $ticket,
            TicketMessage::class => $ticket->messages()->firstOrFail(),
        ];
    }

    /** What a report is given for a parameter, by its type — a list by its name. */
    private function argument(\ReflectionParameter $parameter, Bot $bot): mixed
    {
        $type = $parameter->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        $name = $type->getName();

        return $this->made[$name] ?? match ($name) {
            'string' => in_array($parameter->name, ['accepted', 'held', 'rate', 'apart', 'givenBack'], true) ? '99500' : 'سخن کوتاه',
            'int' => 3,
            'bool' => true,
            'array' => match ($parameter->name) {
                'services' => [$this->made[Subscription::class]],
                'paymentIds' => [$this->made[Payment::class]->id],
                'winners' => [$this->winner()],
                default => self::fail("What list is \${$parameter->name}? Name it here."),
            },
            // The bot a report is about is an agent's.
            Bot::class => $bot->isMain() ? $this->agentBot() : $bot,
            // A transfer on a public chain: no secret in it.
            SeenTransfer::class => new SeenTransfer(Currency::USDT, '9.25', now()->toDateTimeImmutable(), str_repeat('a', 64), 41),
            Topic::class => Topic::Errors,
            Currency::class => Currency::USD,
            Carbon::class, \DateTimeInterface::class => now(),
            Actor::class => $this->panelActor('owner-login-5ecret'),
            SellingSuspension::class => SellingSuspension::Minimum,
            AgencyRequest::class => $this->agencyRequest($this->made[User::class]),
            ReferralAlert::class => $this->referralAlert($this->made[User::class]),
            Deposit::class => Deposit::query()->create(['source' => 'forapp', 'external_id' => 'sms-1', 'status' => DepositStatus::Unmatched, 'amount_rial' => 500000, 'bank' => 'ملت', 'sender' => '+98700', 'body' => 'واریز ۵۰۰٬۰۰۰ ریال', 'received_at' => now()]),
            WalletTransfer::class => $this->transfer(),
            OrderGift::class => $this->orderGiftRow($this->made[Order::class], $this->giftOfferRow(items: [['kind' => GiftKind::Wallet, 'amount' => '20000']])->items->firstOrFail()),
            Review::class => $this->review($this->made[User::class]),
            LotteryDraw::class => $this->winner()->draw,
            ServerMigration::class => ServerMigration::query()->create(['source_server_id' => $this->made[Server::class]->id, 'target_server_id' => $this->fakeServer('هلند')->id, 'mode' => MigrationMode::Migrate, 'include_disabled' => false, 'notify' => false, 'status' => 'done', 'upto_subscription_id' => 1, 'total' => 1, 'reviewer' => 'owner-login-5ecret'])->refresh(),
            DailyFigures::class => new DailyFigures(now(), '30000.00', '0.00', [['name' => 'زرین‌پال', 'total' => '30000.00']], ['purchase' => ['count' => 1, 'amount' => '30000.00', 'bytes' => 0]], [['name' => 'یک‌ماهه', 'count' => 1, 'amount' => '30000.00']], [['name' => 'آلمان', 'count' => 1]], 1, 0, 0, 1, [], null, null),
            default => self::fail("ShopReports takes a {$name} (\${$parameter->name}) no case here makes: add one that holds every secret such a row may."),
        };
    }

    private function winner(): LotteryWinner
    {
        $draw = LotteryDraw::query()->firstOrCreate(['day' => '2026-11-26'], ['entries' => 4, 'prize_kind' => RewardKind::Wallet, 'prize_amount' => '50000']);

        return LotteryWinner::query()->firstOrCreate(['lottery_draw_id' => $draw->id, 'user_id' => $this->made[User::class]->id], ['outcome' => '۵۰٬۰۰۰ تومان به کیف پول'])->load(['user', 'draw']);
    }

    private function transfer(): WalletTransfer
    {
        $this->walletTransfersOn();

        return $this->service(WalletTransfers::class)->transfer($this->wallet($this->made[User::class], '50000'), $this->customer(['telegram_id' => 6002]), '20000', 'send-1');
    }
}
