<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * What the panels show of «پرداخت به ازای مصرف»: the plan form's servers say which switch a client off and on (where a
 * usage plan may be sold), a metered service's row carries its meter (none for any other), and its wallet charges are
 * listed newest first, a page at a time, in its own shop alone — the agent's panel too.
 */
final class PanelDoorsTest extends HttpTestCase
{
    use MeteredServices;

    private User $ali;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->loginAsAdmin();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->sellingServer();
    }

    public function testThePlanFormsServersSayWhichSwitchAClientOffAndOn(): void
    {
        $this->panelServer('Sanaei', ['serves_subscriptions' => true]);
        $this->panelServer('Retired', ['driver' => 'retired-connector']);

        $servers = array_column($this->decode($this->get('/api/admin/plans/options'))['servers'], null, 'name');

        self::assertTrue($servers['آلمان']['switches'], 'its panel switches a client off and on');
        self::assertTrue($servers['Sanaei']['switches'], "3X-UI's does too");
        self::assertFalse($servers['Retired']['switches'], 'a connector this install lacks says nothing');

        FakeProvider::$capabilities = new Capabilities(inbounds: true, configs: true);
        $servers = array_column($this->decode($this->get('/api/admin/plans/options'))['servers'], null, 'name');
        self::assertFalse($servers['آلمان']['switches'], 'one that cannot: what a usage plan\'s save refuses, the form is told');
    }

    public function testAMeteredServicesRowCarriesItsMeter(): void
    {
        $plan = $this->usagePlan($this->server);
        $metered = $this->meteredService($this->ali, $plan, $this->server, 'ali_m');
        $metered->forceFill([
            'meter_billed_bytes' => 3 * Traffic::GIGABYTE,
            'meter_unbilled_bytes' => 1024,
            'meter_spent' => '15000.00',
            'meter_charged_at' => now()->subMinutes(5),
            'meter_off_at' => now()->subMinute(),
            'meter_panel_off' => true,
        ])->save();
        $term = $this->subscription($this->ali, $this->plan(['name' => 'یک‌ماهه'], $this->server), $this->server, 'ali_t');

        $row = $this->decode($this->get("/api/admin/subscriptions/{$metered->id}"))['subscription'];

        self::assertSame([
            'state' => 'off_for_balance',
            'pool_out' => false,
            'used_bytes' => 3 * Traffic::GIGABYTE + 1024,
            'unbilled_bytes' => 1024,
            'spent' => '15000.00',
            'gb_price' => '5000.00',
            'off_at' => '2026-12-12T11:59:00+00:00',
            'panel_off' => true,
            'charged_at' => '2026-12-12T11:55:00+00:00',
        ], $row['meter'], 'an empty wallet: off for it');
        self::assertSame('active', $row['status'], 'off for the wallet, still active: the meter says it');
        self::assertFalse($row['actions']['extend']);
        self::assertFalse($row['actions']['transfer']);
        self::assertNull($this->decode($this->get("/api/admin/subscriptions/{$term->id}"))['subscription']['meter'], 'a service by the term has none');

        $state = fn(): string => $this->decode($this->get("/api/admin/subscriptions/{$metered->id}"))['subscription']['meter']['state'];
        $this->wallet($this->ali, '999');
        self::assertSame('off_for_balance', $state(), 'a top-up under the least charge above where it stops switches nothing on');
        $this->wallet($this->ali, '20000');
        self::assertSame('paused', $state(), 'topped up: off until the next run switches it on');
        self::assertFalse($this->decode($this->get("/api/admin/subscriptions/{$metered->id}"))['subscription']['meter']['pool_out'], 'the main shop has no agent\'s traffic');
        $metered->forceFill(['meter_off_at' => null])->save();
        self::assertSame('running', $state());
        $metered->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        self::assertSame('disabled', $state(), "support's switch, whatever the wallet");

        // Its plan gone, the price it was last charged at.
        $metered->forceFill(['plan_id' => null, 'meter_gb_price' => '4000.00'])->save();
        self::assertSame('4000.00', $this->decode($this->get("/api/admin/subscriptions/{$metered->id}"))['subscription']['meter']['gb_price']);
        $listed = array_column($this->decode($this->get("/api/admin/subscriptions?user={$this->ali->id}"))['subscriptions'], null, 'id');
        self::assertSame('4000.00', $listed[$metered->id]['meter']['gb_price'], 'the list carries it too');
    }

    public function testOffForTheWalletItsRowSaysWhenTheShopDeletesItNeverWhilePaused(): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m', ['meter_off_at' => now()->subDay(), 'meter_panel_off' => true]);
        $removes = fn(): ?string => $this->decode($this->get("/api/admin/subscriptions/{$metered->id}"))['subscription']['removes_at'];

        self::assertSame('2026-12-14T12:00:00+00:00', $removes(), 'an empty wallet: three days after it went off');
        $this->wallet($this->ali, '20000');
        self::assertNull($removes(), 'paused, the wallet paying: never');

        // Gone from its panel: by whichever rule's date comes first, and by neither while it would be taken back.
        $this->wallet($this->ali, '0');
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 240]);
        $metered->forceFill(['status' => SubscriptionStatus::Deleted, 'ended_at' => now(), 'last_synced_at' => now(), 'meter_off_at' => now()->subDays(5)])->save();
        self::assertSame('2026-12-15T12:00:00+00:00', $removes(), 'its days off are over: once it is gone for good');
        $this->botSettings('payg', ['payg_delete_after_days' => 0]);
        self::assertSame('2026-12-22T12:00:00+00:00', $removes(), 'the ended ones\' ten days');
    }

    public function testAServicesChargesAreListedNewestFirstAPageAtATime(): void
    {
        $plan = $this->usagePlan($this->server);
        $metered = $this->meteredService($this->ali, $plan, $this->server, 'ali_m');
        $other = $this->meteredService($this->ali, $plan, $this->server, 'ali_n');
        foreach (range(1, 26) as $minutes) {
            $this->charge($metered, (string) ($minutes * 1000), now()->subMinutes(60 - $minutes));
        }
        $theirs = $this->charge($other, '9000.00', now());

        $first = $this->decode($this->get("/api/admin/subscriptions/{$metered->id}/usage-charges"));
        self::assertSame(['page' => 1, 'per_page' => 25, 'total' => 26, 'last_page' => 2], $first['meta']);
        self::assertSame('26000.00', $first['charges'][0]['amount'], 'the newest first');
        self::assertNotContains($theirs->id, array_column($first['charges'], 'id'), "another service's charge is its own");
        self::assertSame(
            ['id', 'bytes', 'amount', 'gb_price', 'pool_bytes', 'order_id', 'created_at'],
            array_keys($first['charges'][0]),
        );
        self::assertSame([Traffic::GIGABYTE, '5000.00', 0, null], [$first['charges'][0]['bytes'], $first['charges'][0]['gb_price'], $first['charges'][0]['pool_bytes'], $first['charges'][0]['order_id']]);

        $second = $this->decode($this->get("/api/admin/subscriptions/{$metered->id}/usage-charges?page=2"));
        self::assertSame(['1000.00'], array_column($second['charges'], 'amount'), 'the oldest on the last page');

        $term = $this->subscription($this->ali, $this->plan(['name' => 'یک‌ماهه'], $this->server), $this->server, 'ali_t');
        self::assertSame([], $this->decode($this->get("/api/admin/subscriptions/{$term->id}/usage-charges"))['charges'], 'a service by the term has none');
    }

    public function testAnAgentReadsTheChargesOfTheirShopAlone(): void
    {
        $bot = $this->agentBot();
        $theirs = CurrentBot::run($bot, function (): Subscription {
            $reza = $this->customer(['telegram_id' => 2001, 'username' => 'reza']);
            $service = $this->meteredService($reza, $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']), $this->server, 'reza_m');
            $this->charge($service, '5000.00', now()->subHour(), Traffic::GIGABYTE);
            $this->charge($service, '0', now(), 2048, 0);

            return $service;
        });
        $mine = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        $this->charge($mine, '5000.00', now());

        $this->loginAsAgent($bot);
        $listed = $this->decode($this->get("/api/agent/subscriptions/{$theirs->id}/usage-charges"));
        self::assertSame([2048, Traffic::GIGABYTE], array_column($listed['charges'], 'pool_bytes'), "the agent's traffic it drew");
        self::assertSame([['0.00', 0], ['5000.00', Traffic::GIGABYTE]], array_map(static fn(array $charge): array => [$charge['amount'], $charge['bytes']], $listed['charges']), 'its traffic drawn alone among them: of no Toman, for no traffic charged');
        self::assertSame(2, $listed['meta']['total'], 'each counted');
        self::assertSame(404, $this->get("/api/agent/subscriptions/{$mine->id}/usage-charges")->getStatusCode(), "the main shop's service is none of theirs");
    }

    public function testAServicePausedForTheAgentsTrafficSaysSo(): void
    {
        $dry = $this->agentBot(traffic: 0);
        $paused = fn(Subscription $service): array => array_intersect_key($this->decode($this->get("/api/agent/subscriptions/{$service->id}"))['subscription']['meter'], ['state' => 0, 'pool_out' => 0]);
        $service = CurrentBot::run($dry, function (): Subscription {
            $reza = $this->wallet($this->customer(['telegram_id' => 2001, 'username' => 'reza']), '50000');

            return $this->meteredService($reza, $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']), $this->server, 'reza_m', ['meter_off_at' => now()]);
        });

        $this->loginAsAgent($dry);
        self::assertSame(['state' => 'paused', 'pool_out' => true], $paused($service), "the wallet would pay: the agent's traffic keeps it off");
    }

    public function testAPageReadsTheAgentsTrafficOnce(): void
    {
        $dry = $this->agentBot(traffic: 0);
        $agentPlan = CurrentBot::run($dry, fn() => $this->usagePlan($this->server, ['name' => 'مصرفی نماینده']));
        $paused = fn(int $from, int $to) => CurrentBot::run($dry, fn() => array_map(function (int $n) use ($agentPlan): Subscription {
            $customer = $this->wallet($this->customer(['telegram_id' => 3000 + $n, 'username' => "c{$n}"]), '50000');

            return $this->meteredService($customer, $agentPlan, $this->server, "c_m{$n}", ['meter_off_at' => now()]);
        }, range($from, $to)));
        $this->loginAsAgent($dry);
        $paused(1, 1);
        $one = $this->queriesOf('/api/agent/subscriptions');
        $paused(2, 20);
        self::assertSame($one, $this->queriesOf('/api/agent/subscriptions'), 'twenty services paused for it: as many queries as one');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> A metered service's columns, and the state they make. */
    public static function metersOfTheList(): iterable
    {
        yield 'off for the wallet' => [['meter_off_at' => '2026-12-11 12:00:00', 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true], MeterState::OffForBalance->value];
        yield 'paused' => [['meter_off_at' => '2026-12-11 12:00:00', 'meter_off_reason' => Meter::POOL, 'meter_panel_off' => true], MeterState::Paused->value];
        yield 'on' => [[], MeterState::Running->value];
    }

    /** @param array<string, mixed> $meter */
    #[DataProvider('metersOfTheList')]
    public function testTheListReadsAsManyQueriesForTwentyMeteredServicesAsForOne(array $meter, string $state): void
    {
        $this->botSettings('payg', ['payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_delete_after_days' => 3]);
        $plan = $this->usagePlan($this->server);
        // Each a customer's own, their wallet above the stop by less than the least charge.
        $add = function (int $n) use ($plan, $meter): void {
            $service = $this->meteredService($this->wallet($this->customer(['telegram_id' => 3000 + $n, 'username' => "c{$n}"]), '800'), $plan, $this->server, "c_m{$n}", $meter);
            $this->charge($service, '5000.00', now()->subDay());
        };
        $add(1);
        $one = $this->queriesOf('/api/admin/subscriptions');
        array_map($add, range(2, 20));

        self::assertSame($one, $this->queriesOf('/api/admin/subscriptions'), "twenty customers' services: as many queries as one's");
        $rows = $this->decode($this->get('/api/admin/subscriptions'))['subscriptions'];
        self::assertSame(array_fill(0, 20, $state), array_map(static fn(array $row): string => $row['meter']['state'], $rows));
    }

    public function testServicesAboutToComeOnAgainAfterATopUpCostTheListNoQueryEach(): void
    {
        $this->botSettings('payg', ['payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_delete_after_days' => 3]);
        $plan = $this->usagePlan($this->server);
        // Topped up since their wallets switched them off — but one whose services owe more than that.
        $add = function (int $n, int $owedGb = 1) use ($plan): void {
            $service = $this->meteredService($this->wallet($this->customer(['telegram_id' => 3000 + $n, 'username' => "c{$n}"]), '20000'), $plan, $this->server, "c_m{$n}", ['meter_off_at' => '2026-12-11 12:00:00', 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
            $service->forceFill(['meter_unbilled_bytes' => $owedGb * Traffic::GIGABYTE])->save();
            $this->charge($service, '5000.00', now()->subDay());
        };
        $add(1);
        $one = $this->queriesOf('/api/admin/subscriptions');
        array_map($add, range(2, 9));
        $add(10, owedGb: 4);

        self::assertSame($one, $this->queriesOf('/api/admin/subscriptions'), 'ten wallets: as many queries as one');
        $rows = array_column($this->decode($this->get('/api/admin/subscriptions'))['subscriptions'], null, 'name');
        self::assertSame([MeterState::Paused->value, null], [$rows['c_m1']['meter']['state'], $rows['c_m1']['removes_at']]);
        self::assertSame([MeterState::OffForBalance->value, '2026-12-14T12:00:00+00:00'], [$rows['c_m10']['meter']['state'], $rows['c_m10']['removes_at']], 'what their services owe is counted');
    }

    /** How many queries the list at `$path` asks, its rows all on one page — the shop's settings read already, as they stay. */
    private function queriesOf(string $path): int
    {
        $this->get($path);
        $queries = 0;
        $data = $this->whileListening(QueryExecuted::class, static function () use (&$queries): void {
            $queries++;
        }, fn(): array => $this->decode($this->get($path)));
        self::assertNotSame([], $data['subscriptions']);

        return $queries;
    }

    /** A charge of the service's, for `$bytes` at 5,000 Toman a GB, `$pool` bytes drawn from an agent's traffic. */
    private function charge(Subscription $service, string $amount, Carbon $at, int $pool = 0, int $bytes = Traffic::GIGABYTE): UsageCharge
    {
        $charge = (new UsageCharge())->forceFill([
            'bot_id' => $service->bot_id,
            'user_id' => $service->user_id,
            'subscription_id' => $service->id,
            'server_id' => $service->server_id,
            'bytes' => $bytes,
            'amount' => $amount,
            'gb_price' => '5000.00',
            'pool_bytes' => $pool,
            'created_at' => $at,
        ]);
        $charge->save();

        return $charge;
    }
}
