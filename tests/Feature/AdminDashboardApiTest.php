<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Application;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Subscriptions\Services\SubscriptionDirectory;
use App\Modules\Telegram\BotState;
use App\Support\LocalTime;
use App\Support\PhpVersion;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * The dashboard (both panels): figures against the period before, the chart's days in the shop's zone, the queues, the
 * latest arrivals; and the owner's system status — versions and how the open shop's and the main bot get updates.
 */
final class AdminDashboardApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testEmptyShopStillProducesAFullPayload(): void
    {
        $response = $this->get('/api/admin/dashboard?range=7');
        $data = $this->decode($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(7, $data['range']['days']);
        self::assertCount(7, $data['series']);
        self::assertSame(['value' => '0.00', 'previous' => '0.00', 'average' => '0.00'], $data['kpis']['revenue']);
        self::assertSame([0, 0], [$data['kpis']['users_total'], $data['kpis']['active_subscriptions']]);
        self::assertSame([], $data['recent_orders']);
        self::assertSame(SubscriptionDirectory::EXPIRING_DAYS, $data['expiring_days']);
    }

    public function testARangeIsSevenThirtyOrNinetyDaysElseThirty(): void
    {
        foreach ([7 => 7, 30 => 30, 90 => 90, 12 => 30] as $asked => $days) {
            if ($asked !== $days) {
                $this->unchecked(); // no range the panel offers
            }
            $data = $this->decode($this->get("/api/admin/dashboard?range={$asked}"));

            self::assertSame([$days, $days], [$data['range']['days'], count($data['series'])], "range={$asked}");
        }
    }

    public function testTheDaysAreTheShopsOwn(): void
    {
        // 22:00 UTC on the 5th is 01:30 on the 6th in Tehran: today's order there, yesterday's in UTC.
        Carbon::setTestNow(Carbon::parse('2026-10-05 22:00:00', 'UTC'));
        $this->purchaseOrder($this->customer(), $this->plan(), $this->fakeServer());
        Carbon::setTestNow(Carbon::parse('2026-10-06 08:00:00', 'UTC'));

        $series = array_column($this->decode($this->get('/api/admin/dashboard?range=7'))['series'], 'orders', 'date');

        self::assertSame(1, $series['2026-10-06']);
        self::assertSame(0, $series['2026-10-05']);
    }

    /**
     * A row counts on the day the shop's clock showed when it came, whatever the clock shows now.
     *
     * @param array<string, string> $orders The day each is to count on, and when it came (UTC)
     */
    #[DataProvider('clockChanges')]
    public function testARowCountsOnItsOwnDayAcrossAClockChange(string $zone, int $range, string $now, array $orders): void
    {
        LocalTime::use($zone);
        [$customer, $plan, $server] = [$this->customer(), $this->plan(), $this->fakeServer()];
        foreach ($orders as $at) {
            Carbon::setTestNow(Carbon::parse($at, 'UTC'));
            $this->purchaseOrder($customer, $plan, $server);
        }
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));

        $series = array_column($this->decode($this->get("/api/admin/dashboard?range={$range}"))['series'], 'orders', 'date');

        self::assertCount($range, $series, 'every day once');
        self::assertSame(array_fill_keys(array_keys($orders), 1), array_filter($series));
    }

    /** @return iterable<string, array{string, int, string, array<string, string>}> */
    public static function clockChanges(): iterable
    {
        yield 'Berlin, an hour back on 25 October' => ['Europe/Berlin', 7, '2026-10-26 12:00:00', [
            '2026-10-24' => '2026-10-23 22:30:00',
            '2026-10-25' => '2026-10-25 22:30:00',
            '2026-10-26' => '2026-10-25 23:30:00',
        ]];
        yield 'Casablanca, two changes in one range' => ['Africa/Casablanca', 90, '2026-04-05 12:00:00', [
            '2026-02-01' => '2026-01-31 23:30:00',
            '2026-03-01' => '2026-03-01 23:30:00',
            '2026-04-01' => '2026-03-31 23:30:00',
        ]];
        yield 'Cairo, the first midnight skipped, and today half an hour old' => ['Africa/Cairo', 7, '2026-04-29 21:30:00', [
            '2026-04-24' => '2026-04-23 22:10:00',
            '2026-04-30' => '2026-04-29 21:10:00',
        ]];
        yield 'Havana, the first midnight twice, a row between the two' => ['America/Havana', 7, '2024-11-09 17:00:00', [
            '2024-11-03' => '2024-11-03 04:30:00',
        ]];
    }

    public function testTheKpisCountTheDaysTheChartDrawsWhereMidnightComesTwice(): void
    {
        LocalTime::use('America/Havana');
        // 00:30 on 3 November, the first time the clock said so: the range's first day.
        Carbon::setTestNow(Carbon::parse('2024-11-03 04:30:00', 'UTC'));
        $this->purchaseOrder($this->customer(), $this->plan(), $this->fakeServer());
        Carbon::setTestNow(Carbon::parse('2024-11-09 17:00:00', 'UTC'));

        $data = $this->decode($this->get('/api/admin/dashboard?range=7'));

        self::assertSame(['days' => 7, 'from' => '2024-11-03', 'to' => '2024-11-09'], $data['range']);
        self::assertSame([1, 0], [$data['kpis']['orders']['value'], $data['kpis']['orders']['previous']]);
        self::assertSame(1, array_sum(array_column($data['series'], 'orders')));
    }

    public function testActivityShowsUpInKpisSeriesAndLists(): void
    {
        $plan = $this->plan(['name' => 'Pro', 'price' => '7.00']);
        $server = $this->panelServer(overrides: ['api_token' => null, 'username' => 'a', 'password' => 'b', 'last_error' => 'login failed']);
        // Last period's customer and order.
        $today = now();
        Carbon::setTestNow($today->copy()->subDays(10));
        $this->purchaseOrder($this->customer(['telegram_id' => 5000]), $plan, $server, ['status' => OrderStatus::Cancelled]);
        Carbon::setTestNow($today);

        $customer = $this->customer(['telegram_id' => 5001, 'first_name' => 'Sara']);
        $paidOrder = $this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled]);
        $this->cardPayment($paidOrder, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $reviewOrder = $this->purchaseOrder($customer, $plan, $server);
        $this->cardPayment($reviewOrder, $this->cardMethod('کارت دوم'), ['status' => PaymentStatus::AwaitingReview]);
        // Paid from the wallet — spending, no revenue —, its delivery failed: stuck.
        $this->cardPayment($this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Failed]), $this->walletMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        $data = $this->decode($this->get('/api/admin/dashboard?range=7'));

        self::assertSame(2, $data['kpis']['users_total']);
        self::assertSame('7.00', $data['kpis']['revenue']['value']);
        self::assertSame([['value' => 3, 'previous' => 1, 'average' => 0.4], ['value' => 1, 'previous' => 1, 'average' => 0.1]], [$data['kpis']['orders'], $data['kpis']['new_users']], 'each figure against the period before');
        self::assertSame(3, array_sum(array_column($data['series'], 'orders')), 'series and KPI must count the same orders');
        self::assertEqualsWithDelta(7.0, array_sum(array_map(static fn(array $p): float => (float) $p['revenue'], $data['series'])), 0.001);
        self::assertCount(4, $data['recent_orders']);
        self::assertSame(['id' => $customer->id, 'name' => 'Sara', 'username' => null, 'telegram_id' => 5001, 'email' => null], $data['recent_orders'][0]['user'], 'the customer as every screen points at them');
        self::assertSame('purchase', $data['recent_orders'][0]['type'], 'the panel words the type itself');
        self::assertSame(['id', 'name', 'username', 'telegram_id', 'email', 'balance', 'created_at'], array_keys($data['recent_users'][0]));
        self::assertSame(['payments_to_review' => 1, 'stuck_orders' => 1, 'open_tickets' => 0, 'pending_reviews' => 0, 'held_payments' => 0, 'servers_with_errors' => 1, 'pending_orders' => 1, 'expiring_soon' => 0], $data['attention'], 'what waits on support, then what waits on customers');
    }

    public function testOnlyServersInUseAreCountedAsFailing(): void
    {
        $this->fakeServer('آلمان', ['last_error' => 'پنل جواب نداد.']);
        // Switched off since its last check failed: the servers list calls it «غیرفعال», no one's to see to.
        $this->fakeServer('هلند', ['is_active' => false, 'last_error' => 'پنل جواب نداد.']);
        $this->fakeServer('فرانسه');

        self::assertSame(1, $this->decode($this->get('/api/admin/dashboard'))['attention']['servers_with_errors']);
    }

    public function testOnlinePaymentsHeldForSupportAreCountedWhileTheyStillWait(): void
    {
        $customer = $this->customer();
        $online = $this->cubePayMethod();
        foreach ([PaymentStatus::Pending, PaymentStatus::Failed] as $status) {
            $this->cardPayment($this->topUpOrder($customer, '50000.00'), $online, ['status' => $status, 'invoice' => ['held' => 'paid short']]);
        }
        $this->cardPayment($this->topUpOrder($customer, '50000.00'), $online, ['status' => PaymentStatus::Cancelled, 'reviewer' => 'root', 'invoice' => ['held' => 'paid short']]);
        // Held after its order was dropped unpaid: nobody's word on it yet.
        $this->cardPayment($this->topUpOrder($customer, '50000.00', ['status' => OrderStatus::Cancelled]), $online, ['status' => PaymentStatus::Cancelled, 'link' => 'https://pay.example/x', 'invoice' => ['held' => 'paid short']]);
        $this->cardPayment($this->topUpOrder($customer, '50000.00'), $online);

        $attention = $this->decode($this->get('/api/admin/dashboard'))['attention'];

        self::assertSame(3, $attention['held_payments'], "pending, failed with its page, or held once its order closed with nobody's word on it; one support cancelled holds nothing, one not held is the customer's to pay");
    }

    public function testRevenueIsMoneyThatCameInNeverWalletSpending(): void
    {
        $customer = $this->customer();
        $plan = $this->plan(['price' => '100.00']);
        $server = $this->fakeServer();

        // A card top-up that stays in the wallet, then a purchase from the wallet: 100 came in, not 200.
        $this->cardPayment($this->topUpOrder($customer, '100.00', ['status' => OrderStatus::Fulfilled]), $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $this->cardPayment($this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled]), $this->walletMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        // A refunded purchase paid by card: its money went to the customer's wallet and stays in the shop…
        $this->cardPayment($this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Refunded]), $this->cardMethod('کارت دوم'), ['status' => PaymentStatus::Refunded, 'paid_at' => now()]);
        // …a refunded top-up went back to the customer.
        $this->cardPayment($this->topUpOrder($customer, '50.00', ['status' => OrderStatus::Refunded]), $this->cardMethod('کارت سوم'), ['status' => PaymentStatus::Refunded, 'paid_at' => now()]);
        // Last period's card payment is last period's.
        $this->cardPayment($this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled]), $this->cardMethod('کارت چهارم'), ['status' => PaymentStatus::Paid, 'paid_at' => now()->subDays(10)]);

        $data = $this->decode($this->get('/api/admin/dashboard?range=7'));

        self::assertSame(['value' => '200.00', 'previous' => '100.00', 'average' => '29.00'], $data['kpis']['revenue'], 'a day on average: 28.57 Toman, whole');
        self::assertSame('200.00', number_format(array_sum(array_map(floatval(...), array_column($data['series'], 'revenue'))), 2, '.', ''), 'the chart counts the same money');
    }

    public function testServicesEndingSoonAreCountedInTheOneWindowTheSubscriptionsScreenUses(): void
    {
        $customer = $this->customer();
        $plan = $this->plan();
        $server = $this->fakeServer();
        $this->subscription($customer, $plan, $server, 'soon', ['expires_at' => now()->addDays(SubscriptionDirectory::EXPIRING_DAYS)->subHour()]);
        $this->subscription($customer, $plan, $server, 'later', ['expires_at' => now()->addDays(SubscriptionDirectory::EXPIRING_DAYS + 2)]);

        $data = $this->decode($this->get('/api/admin/dashboard'));

        self::assertSame(2, $data['kpis']['active_subscriptions']);
        self::assertSame(1, $data['attention']['expiring_soon']);
        self::assertSame(SubscriptionDirectory::EXPIRING_DAYS, $data['expiring_days']);
    }

    public function testTheSystemSaysWhenTheHostsPhpHasItsBranchsKnownSecurityHolesOpen(): void
    {
        PhpVersion::setTestHost('8.3.10');

        $system = $this->decode($this->get('/api/admin/system'))['system'];

        self::assertSame(['8.3.10', false, '8.3.36'], [$system['php'], $system['php_safe'], $system['php_required']], 'the panel says so over every page, naming the release to move to');
    }

    public function testTheSystemSaysWhenTheSchedulerStopped(): void
    {
        $cron = fn(): array => $this->decode($this->get('/api/admin/system'))['system']['cron'];
        $tasks = count($this->service(Scheduler::class)->tasks());
        self::assertSame(['last_run_at' => null, 'running' => false, 'tasks' => $tasks], $cron(), 'never set up');

        Carbon::setTestNow('2026-10-06 08:00:00');
        $this->service(Scheduler::class)->run();
        self::assertSame(['last_run_at' => '2026-10-06T08:00:00+00:00', 'running' => true, 'tasks' => $tasks], $cron());
        Carbon::setTestNow('2026-10-06 09:20:00');
        self::assertTrue($cron()['running'], 'a host that runs its cron once an hour, twenty minutes late');
        Carbon::setTestNow('2026-10-06 09:30:00');
        self::assertSame(['last_run_at' => '2026-10-06T08:00:00+00:00', 'running' => false, 'tasks' => $tasks], $cron(), 'stopped, and since when');

        $this->service(Scheduler::class)->run();
        self::assertTrue($cron()['running'], 'back');
    }

    public function testTheSystemSaysHowTheOpenShopsBotAndTheMainBotGetTheirUpdates(): void
    {
        $system = fn(): array => $this->decode($this->get('/api/admin/system'))['system'];
        self::assertSame([Application::VERSION, self::HOST_PHP, true, '8.4.27'], [$system()['version'], $system()['php'], $system()['php_safe'], $system()['php_required']]);
        $quiet = ['configured' => false, 'enabled' => true, 'username' => null, 'mode' => 'offline', 'last_update_at' => null];
        self::assertSame(['id' => Bot::MAIN] + $quiet, $system()['bot']);
        self::assertSame($quiet, $system()['main_bot'], 'the main shop open: its bot twice');

        $state = $this->service(BotState::class);
        $state->heartbeat();
        self::assertSame('polling', $system()['bot']['mode'], 'a poller that wrote its heartbeat lately');
        Carbon::setTestNow(now()->addMinutes(3));
        self::assertSame('offline', $system()['bot']['mode'], 'one gone quiet');
        $state->webhookSet('https://shop.example.com/webhooks/telegram/secret', ['message']);
        self::assertSame('webhook', $system()['bot']['mode']);

        $bot = $this->agentBot();
        $this->openShop($bot);
        $open = $system();
        self::assertSame([$bot->id, true, 'agent_shop_bot', 'offline'], [$open['bot']['id'], $open['bot']['configured'], $open['bot']['username'], $open['bot']['mode']], "the open shop's bot, by its id");
        self::assertSame([false, 'webhook'], [$open['main_bot']['configured'], $open['main_bot']['mode']], "how every bot gets its updates is the main bot's way, whichever shop is open");
    }

    public function testAnAgentsDashboardIsTheirShopsAloneAndTellsNothingOfTheInstallation(): void
    {
        $server = $this->fakeServer('آلمان', ['last_error' => 'login failed']);
        $this->purchaseOrder($this->customer(), $this->plan(), $server);
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($server): void {
            $failed = $this->purchaseOrder($this->customer(['telegram_id' => 31]), $this->plan(['traffic_gb' => 30]), $server, ['status' => OrderStatus::Failed]);
            $this->cardPayment($failed, $this->walletMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        });
        $this->loginAsAgent($bot);

        $dashboard = $this->decode($this->get('/api/agent/dashboard'));

        self::assertSame([1, 1], [$dashboard['kpis']['users_total'], $dashboard['kpis']['orders']['value']], "their bot's customers and orders");
        self::assertSame([1, 0, 0], [$dashboard['attention']['stuck_orders'], $dashboard['attention']['pending_orders'], $dashboard['attention']['servers_with_errors']], "the servers are the shop's own");
        self::assertArrayNotHasKey('system', $dashboard);
        self::assertSame(404, $this->get('/api/agent/system')->getStatusCode());
    }

    public function testAnAgentsDashboardSaysWhenTheirTrafficSellsNothing(): void
    {
        $bot = $this->agentBot(traffic: 20);
        CurrentBot::run($bot, function (): void {
            $this->plan(['traffic_gb' => 50]);
            $this->plan(['traffic_gb' => 30]);
            $this->plan(['traffic_gb' => 10, 'is_active' => false]);
        });
        $this->loginAsAgent($bot);
        $shortage = fn(): ?array => $this->decode($this->get('/api/agent/dashboard'))['traffic_shortage'];

        self::assertSame(['balance' => Traffic::bytesOfGb(20), 'smallest_plan' => Traffic::bytesOfGb(30)], $shortage(), 'not even the smallest plan on sale is offered');

        $this->traffic($bot, 30);
        self::assertNull($shortage(), 'the smallest plan sells, the bigger one waits for more');

        $this->traffic($bot, 0);
        CurrentBot::run($bot, static fn() => Plan::query()->update(['is_active' => false]));
        self::assertSame(['balance' => 0, 'smallest_plan' => null], $shortage(), 'used up: nothing will sell once a plan is put on sale');

        self::assertNull($this->decode($this->get('/api/admin/dashboard'))['traffic_shortage'], 'the main bot sells without traffic of its own');
    }
}
