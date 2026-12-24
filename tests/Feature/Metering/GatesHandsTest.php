<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Auth\Actor;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Rewards\Services\Eligibility;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\ClaimRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\Grants;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Subscriptions\Services\ServiceReminders;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * What a service the wallet pays as it is used is no part of: it is handed to no other customer (on the website and on
 * the panels alike), a mass gift or a server's grant passes it by and counts it nowhere, a plan the wallet pays as used is
 * no gift code's, wheel slice's, draw's or referral reward's plan (and none is given should one be), and a client
 * claimed by its link never comes back on such a plan.
 */
final class GatesHandsTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private User $sara;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
    }

    public function testItIsHandedToNoOtherCustomer(): void
    {
        $this->transfersOn();
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $transfers = $this->service(ServiceTransfers::class);

        self::assertFalse(ServiceTransfers::transferable($metered));
        self::assertFalse($transfers->offeredFor($metered), 'no button for its customer');
        self::assertFalse($this->service(SubscriptionActions::class)->allowed($metered)['transfer'], 'nor for support');
        self::assertSame(['status' => [MeteredGates::TRANSFER]], $this->refusedWith(fn() => $transfers->transfer($metered, $this->sara, Actor::customer($this->ali))));
        self::assertSame(['status' => [MeteredGates::TRANSFER]], $this->refusedWith(fn() => $transfers->transfer($metered, $this->sara, $this->panelActor())));

        $this->bearer($this->customerSession($this->ali));
        $path = $this->storeApi($this->website, "/subscriptions/{$metered->id}/transfer");
        $this->assertRefusedUnder('status', MeteredGates::TRANSFER, $this->get("{$path}?telegram_id=1002"));
        $this->assertRefusedUnder('status', MeteredGates::TRANSFER, $this->postJson($path, ['telegram_id' => 1002]));
        $this->loginAsAdmin();
        $this->assertRefusedUnder('status', MeteredGates::TRANSFER, $this->postJson("/api/admin/subscriptions/{$metered->id}/transfer", ['telegram_id' => 1002]));
        self::assertSame($this->ali->id, $metered->refresh()->user_id, 'still theirs');
    }

    public function testAGrantPassesItByAndCountsItNowhere(): void
    {
        $this->loginAsAdmin();
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $term = $this->mirrored($this->subscription($this->sara, $this->plan([], $this->server), $this->server, 'sara_t'));
        $grants = $this->service(Grants::class);

        self::assertSame(['running' => 1, 'unstarted' => 0], $grants->reach($this->server));
        self::assertSame(['running' => 1, 'unstarted' => 0], $grants->audience()['all'], 'the mass gift counts the one by the term alone');

        $started = $this->postJson("/api/admin/servers/{$this->server->id}/grants", ['days' => 3, 'traffic_gb' => 10, 'reason' => 'جبران قطعی']);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $grant = $this->decode($this->postJson("/api/admin/servers/{$this->server->id}/grants/{$this->decode($started)['grant']['id']}/run"))['grant'];

        self::assertSame(['done', 1, 1], [$grant['status'], $grant['total'], $grant['granted']]);
        self::assertSame(['sara_t'], FakeProvider::updatedNames(), 'the metered one untouched');
        self::assertSame([0, 0, null], [$metered->refresh()->traffic_limit_bytes, $metered->duration_hours, $metered->expires_at]);
        self::assertSame(40 * 1024 ** 3, $term->refresh()->traffic_limit_bytes);
    }

    public function testAPlanTheWalletPaysAsUsedIsNoGiftNorPrize(): void
    {
        $this->loginAsAdmin();
        $this->assertRefusedUnder('plan_id', MeteredGates::PRIZE_PLAN, $this->postJson('/api/admin/gift-codes', ['count' => 1, 'kind' => 'plan', 'plan_id' => $this->usage->id, 'batch' => 'نوروز']));
        $this->assertRefusedUnder('plan_id', MeteredGates::PRIZE_PLAN, $this->postJson('/api/admin/wheel/prizes', ['label' => 'سرویس مصرفی', 'kind' => 'plan', 'plan_id' => $this->usage->id, 'weight' => 1]));
        $this->assertRefusedUnder('lottery_plan_id', MeteredGates::PRIZE_PLAN, $this->putJson('/api/admin/bot/settings/lottery', [
            'lottery_enabled' => true,
            'lottery_time' => '21:30',
            'lottery_winners' => 1,
            'lottery_prize' => 'plan',
            'lottery_plan_id' => $this->usage->id,
            'lottery_entries' => 'buyer',
            'lottery_exclude_agents' => false,
        ]));
        self::assertSame(0, WheelPrize::query()->count());

        // One chosen before its plan was one (none is now: a plan's kind is set as it is made): given never.
        $reward = Reward::plan($this->usage);
        self::assertSame([], $this->service(Eligibility::class)->givable($this->ali, [$reward]));
        try {
            $this->service(Rewards::class)->give($this->ali, $reward, 'جایزه');
            self::fail('given');
        } catch (RewardUnavailableException $e) {
            self::assertSame(RewardUnavailableException::NO_SERVER, $e->getMessage());
        }
        self::assertSame(0, Subscription::query()->count(), 'no service made');
    }

    public function testACapOrAnEndSetOnItsPanelByHandOpensNoTermDoor(): void
    {
        // Copied from its panel as any client's numbers are: 10 GB, 9 used, ending tomorrow — no term of its own.
        $capped = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m', [
            'traffic_limit_bytes' => 10 * 1024 ** 3,
            'download_bytes' => 9 * 1024 ** 3,
            'duration_hours' => 720,
            'expires_at' => now()->addDay(),
        ]);

        // No traffic nor days prize lands on it.
        foreach ([Reward::traffic(5), Reward::days(3)] as $reward) {
            self::assertNull($this->service(Rewards::class)->serviceFor($this->ali, $reward), $reward->kind->value);
            self::assertSame([], $this->service(Eligibility::class)->givable($this->ali, [$reward]), $reward->kind->value);
        }
        // No reminder of its end nor of its traffic.
        $this->botSettings('reminders', ['expiry_reminder' => true, 'expiry_reminder_days' => 3, 'traffic_reminder' => true, 'traffic_reminder_percent' => 80]);
        self::assertSame(0, $this->service(ServiceReminders::class)->send());
        self::assertSame([null, null], [$capped->refresh()->expiry_reminded_at, $capped->traffic_reminded_at]);
        self::assertSame([], $this->telegram()->sentTo(1001));
    }

    public function testTheirMeteredServiceGoneFromItsPanelIsNotClaimedBackByItsLink(): void
    {
        $this->claimsOn();
        // Their own metered service the panel had lost, its client there again (made by hand).
        $gone = $this->meteredService($this->ali, $this->usage, $this->server, 'manual_1', ['status' => SubscriptionStatus::Deleted, 'ended_at' => now()->subDay()]);
        FakeProvider::put($this->server, new ClientInfo('manual_1', true, subscriptionUrl: 'https://fake.test/sub/AbCdEf123456'));

        try {
            $this->service(ServiceClaims::class)->claim($this->ali, 'https://fake.test/sub/AbCdEf123456');
            self::fail('claimed');
        } catch (ServiceClaimRefusedException $e) {
            self::assertSame([ClaimRefusal::Metered, MeteredGates::CLAIM_METERED, 422], [$e->reason, $e->getMessage(), $e->status()]);
        }
        self::assertSame([$gone->id], Subscription::query()->pluck('id')->all(), 'its record as it was, nothing made in its place: support decides');
        self::assertSame([], FakeProvider::$deleted);
    }
}
