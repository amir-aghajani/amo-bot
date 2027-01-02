<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Database\Lease;
use App\Core\Http\ErrorHandler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerSubscriptions;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use App\Support\Validation;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * A customer's own services as last synced, with what they may do: refresh from the panel (502 while it cannot be read),
 * «تمدید خودکار» while offered, a new link (refusals, panel failures summarised, busy services), with the bot silent; a
 * free test told apart; and when an ended one — or a test never connected — goes, while the shop removes them.
 */
final class StoreSubscriptionsTest extends HttpTestCase
{
    private Website $website;

    private User $customer;

    private Server $server;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->customer = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->bearer($this->customerSession($this->customer));
    }

    public function testTheyReadTheirOwnServicesNewestFirstAndNoOneElses(): void
    {
        $first = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        $second = $this->subscription($this->customer, $this->plan, $this->server, 'ali_2', ['status' => SubscriptionStatus::Expired]);
        $reza = $this->subscription($this->customer(['telegram_id' => 7272]), $this->plan, $this->server, 'reza_1');
        FakeProvider::mirror($reza);

        $answer = $this->decode($this->get($this->storeApi($this->website, '/subscriptions')));

        self::assertSame([$second->id, $first->id], array_column($answer['subscriptions'], 'id'));
        self::assertSame(['page' => 1, 'per_page' => 25, 'total' => 2, 'last_page' => 1], $answer['meta']);

        $theirs = $this->storeApi($this->website, "/subscriptions/{$reza->id}");
        foreach ([$this->get($theirs), $this->postJson("{$theirs}/refresh"), $this->patchJson($theirs, ['auto_renew' => true]), $this->postJson("{$theirs}/rotate-link")] as $i => $response) {
            self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']], "request {$i}");
        }
        self::assertSame([], FakeProvider::$rotated, 'nothing was done to it');
        self::assertFalse($reza->refresh()->auto_renew);
    }

    public function testAServiceIsWhatTheShopLastSawOfIt(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', [
            'upload_bytes' => Traffic::GIGABYTE,
            'download_bytes' => 2 * Traffic::GIGABYTE,
            'last_synced_at' => now()->subMinutes(3),
            'auto_renew' => true,
            'label' => 'گوشی من',
        ]);

        self::assertSame(['subscription' => [
            'id' => $subscription->id,
            'name' => 'ali_1',
            'label' => 'گوشی من',
            'status' => 'active',
            'frozen' => null,
            'is_test' => false,
            'claimed_at' => null,
            'plan' => ['id' => $this->plan->id, 'name' => 'یک‌ماهه'],
            'server' => ['id' => $this->server->id, 'name' => 'Berlin'],
            'link' => 'https://fake.test/sub/ali_1',
            'configs' => null,
            'configs_offered' => true,
            'configs_inside_link' => true,
            'credentials' => null,
            'delivery' => 'subscription',
            'traffic' => ['limit_bytes' => 30 * Traffic::GIGABYTE, 'used_bytes' => 3 * Traffic::GIGABYTE, 'remaining_bytes' => 27 * Traffic::GIGABYTE],
            'term' => ['duration_days' => 30, 'duration_hours' => 720, 'starts_at' => '2026-10-07T12:00:00+00:00', 'expires_at' => '2026-11-06T12:00:00+00:00', 'awaits_first_use' => false],
            'ended_at' => null,
            'removes_at' => null,
            'auto_renew' => ['on' => true, 'offered' => true, 'days_before' => 2],
            'renewable' => true,
            'renewals_closed' => false,
            'picks_plan' => false,
            'plan_change' => false,
            'renewal_ahead' => null,
            'renewal_window' => ['open' => true, 'opens_at' => null, 'days_before' => null, 'traffic_percent' => null],
            'early_renewal' => null,
            'devices' => 1,
            'extras' => ['traffic' => false, 'time' => false, 'devices' => false],
            'link_rotation' => true,
            'next_period' => null,
            'next_devices' => null,
            'metered' => false,
            'meter' => null,
            'deletable' => false,
            'presence' => null,
            'synced_at' => '2026-10-07T11:57:00+00:00',
            'created_at' => '2026-10-07T12:00:00+00:00',
        ]], $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}"))));
    }

    public function testWhatTheCustomerIsHandedFollowsTheServersDelivery(): void
    {
        $configs = ['vless://0d1f-uuid@de.example.com:443?security=reality#Berlin%20VLESS', 'trojan://secret@de.example.com:8443#Berlin%20Trojan'];
        $configsServer = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $bothServer = $this->sellingServer('Rome', ['meta' => ['delivery' => 'both']]);
        $this->subscription($this->customer, $this->plan, $this->server, 'link_only', ['configs' => $configs]);
        $this->subscription($this->customer, $this->plan, $configsServer, 'configs_only', ['subscription_url' => null, 'configs' => $configs]);
        $this->subscription($this->customer, $this->plan, $configsServer, 'configs_kept_link', ['configs' => $configs]);
        $this->subscription($this->customer, $this->plan, $configsServer, 'configs_none', ['subscription_url' => null, 'configs' => []]);
        $this->subscription($this->customer, $this->plan, $bothServer, 'both', ['configs' => $configs]);
        $this->subscription($this->customer, $this->plan, $bothServer, 'both_unread');
        $this->subscription($this->customer, $this->plan, $bothServer, 'both_deleted', ['status' => SubscriptionStatus::Deleted, 'configs' => $configs]);

        $rows = array_column($this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'], null, 'name');
        $handed = static fn(array $row): array => [$row['delivery'], $row['link'], $row['configs']];

        self::assertSame(['subscription', 'https://fake.test/sub/link_only', null], $handed($rows['link_only']), 'the link alone, as before: configs kept from another delivery are not handed over');
        self::assertSame(['configs', null, $configs], $handed($rows['configs_only']), 'its configs, a panel serving no link');
        self::assertSame(['configs', null, $configs], $handed($rows['configs_kept_link']), 'a link the panel also gave is not handed over');
        self::assertSame(['configs', null, []], $handed($rows['configs_none']), 'read, and none: an empty list');
        self::assertSame(['both', 'https://fake.test/sub/both', $configs], $handed($rows['both']));
        self::assertSame(['both', 'https://fake.test/sub/both_unread', null], $handed($rows['both_unread']), 'configs never read: none to show yet');
        self::assertSame(['both', null, null], $handed($rows['both_deleted']), 'gone from its panel: nothing it handed out works');
    }

    public function testATermWaitingForTheFirstConnectionAnUnlimitedOneAndAQueuedPeriod(): void
    {
        $waiting = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['starts_at' => null, 'expires_at' => null]);
        $forever = $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0, 'duration_hours' => 0], $this->server);
        $unlimited = $this->subscription($this->customer, $forever, $this->server, 'ali_2');
        $renewed = $this->subscription($this->customer, $this->plan, $this->server, 'ali_3', [
            'period_ends_at' => now()->addDays(5),
            'next_period_bytes' => 30 * Traffic::GIGABYTE,
        ]);

        $one = fn(Subscription $subscription): array => $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}")))['subscription'];

        self::assertSame(['duration_days' => 30, 'duration_hours' => 720, 'starts_at' => null, 'expires_at' => null, 'awaits_first_use' => true], $one($waiting)['term'], 'its clock starts at the first connection');

        $row = $one($unlimited);
        self::assertSame(['limit_bytes' => 0, 'used_bytes' => 0, 'remaining_bytes' => null], $row['traffic']);
        self::assertSame(['duration_days' => 0, 'duration_hours' => 0, 'starts_at' => '2026-10-07T12:00:00+00:00', 'expires_at' => null, 'awaits_first_use' => false], $row['term']);
        self::assertSame([['on' => false, 'offered' => false, 'days_before' => 2], false], [$row['auto_renew'], $row['renewable']], 'it never ends, and its plan renews nothing');

        self::assertSame(['ends_at' => '2026-10-12T12:00:00+00:00', 'bytes' => 30 * Traffic::GIGABYTE], $one($renewed)['next_period']);
        self::assertNull($one($renewed)['next_devices'], 'its device limit stays as it is');
    }

    public function testADeviceLimitQueuedAloneSaysFromWhenItChanges(): void
    {
        // Renewed while three devices (two bought) last: the plan's one waits for the period in use; its traffic did not.
        $renewed = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['ip_limit' => 3, 'period_ends_at' => now()->addDays(5), 'next_period_ip_limit' => 1]);
        $unchanged = $this->subscription($this->customer, $this->plan, $this->server, 'ali_2', ['period_ends_at' => now()->addDays(5), 'next_period_ip_limit' => 1]);

        $one = fn(Subscription $subscription): array => $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}")))['subscription'];

        $row = $one($renewed);
        self::assertSame([3, null, ['from' => '2026-10-12T12:00:00+00:00', 'devices' => 1]], [$row['devices'], $row['next_period'], $row['next_devices']]);
        self::assertNull($one($unchanged)['next_devices'], 'the same limit queued: nothing changes');
    }

    public function testAnEndedServiceSaysWhenTheShopRemovesItWhileTheShopDoes(): void
    {
        $ended = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subHours(2), 'ended_at' => now()->subHours(2)]);
        $running = $this->subscription($this->customer, $this->plan, $this->server, 'ali_2');
        $times = fn(): array => array_map(
            static fn(array $row): array => [$row['ended_at'], $row['removes_at']],
            array_column($this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'], null, 'name'),
        );

        self::assertSame(['ali_2' => [null, null], 'ali_1' => ['2026-10-07T10:00:00+00:00', null]], $times(), 'the shop keeps its ended services until it says otherwise');

        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 12]);
        self::assertSame(['ali_2' => [null, null], 'ali_1' => ['2026-10-07T10:00:00+00:00', '2026-10-07T22:00:00+00:00']], $times(), 'its end and twelve hours; a running one has neither');
        self::assertSame('2026-10-07T22:00:00+00:00', $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$ended->id}")))['subscription']['removes_at']);
        self::assertNull($this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$running->id}")))['subscription']['removes_at']);
    }

    public function testAFreeTestSaysSoTakesNothingAndGoesByTheTestsRule(): void
    {
        $this->extrasOnSale();
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false, 'test_cleanup' => true, 'test_cleanup_hours' => 24, 'test_unused_days' => 7]);
        $this->server->forceFill(['test_enabled' => true])->save();
        $test = $this->service(TestAccounts::class)->issue($this->customer, $this->server->id);
        $one = fn(): array => $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$test->id}")))['subscription'];

        $row = $one();
        self::assertSame(
            [true, null, false, false, false, ['traffic' => false, 'time' => false, 'devices' => false]],
            [$row['is_test'], $row['plan'], $row['renewable'], $row['picks_plan'], $row['auto_renew']['offered'], $row['extras']],
            'no plan to renew it on — nor one to pick, though plans are sold on its server — and no extras though the shop sells them',
        );
        self::assertSame([true, null, '2026-10-14T12:00:00+00:00'], [$row['term']['awaits_first_use'], $row['ended_at'], $row['removes_at']], 'never connected: removed a week after it was made');

        $test->forceFill(['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDay(), 'expires_at' => now()->subHours(2), 'ended_at' => now()->subHours(2)])->save();
        $row = $one();
        self::assertSame(['2026-10-07T10:00:00+00:00', '2026-10-08T10:00:00+00:00'], [$row['ended_at'], $row['removes_at']], "ended: a day after its end, by the tests' own rule while the shop keeps its other ended services");
    }

    public function testWhatTheyMayDoIsTheBotsRules(): void
    {
        $expired = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['status' => SubscriptionStatus::Expired]);
        $disabled = $this->subscription($this->customer, $this->plan, $this->server, 'ali_2', ['status' => SubscriptionStatus::Disabled]);
        $deleted = $this->subscription($this->customer, $this->plan, $this->server, 'ali_3', ['status' => SubscriptionStatus::Deleted]);
        $planless = $this->subscription($this->customer, $this->plan, $this->server, 'ali_4', ['plan_id' => null]);

        $rows = array_column($this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'], null, 'name');
        $judged = static fn(array $row): array => [$row['auto_renew']['offered'], $row['renewable'], $row['picks_plan'], $row['link_rotation']];

        self::assertSame([false, true, false, false], $judged($rows['ali_1']), 'an ended service is renewed by hand, on its own plan; its link stays as it is');
        self::assertSame([false, false, false, false], $judged($rows['ali_2']), "support's switch: a renewal would turn it back on");
        self::assertSame([false, false, false, false], $judged($rows['ali_3']), 'gone from its panel');
        self::assertNull($rows['ali_3']['link'], 'the link of a client the panel no longer has works no more');
        self::assertSame('https://fake.test/sub/ali_1', $rows['ali_1']['link']);
        self::assertNull($rows['ali_4']['plan']);
        self::assertSame([false, false, true, true], $judged($rows['ali_4']), 'its plan deleted: not renewable on a plan of its own — a website that knows `picks_plan` renews it on one picked among those sold on its server, as one added by its link; its link still its own');
        self::assertSame([$planless->id, $deleted->id, $disabled->id, $expired->id], array_column($rows, 'id'));
    }

    public function testTheListIsNarrowedToAStateAndPaged(): void
    {
        foreach (range(1, 26) as $n) {
            $this->subscription($this->customer, $this->plan, $this->server, "ali_{$n}");
        }
        $ended = $this->subscription($this->customer, $this->plan, $this->server, 'ali_ended', ['status' => SubscriptionStatus::Expired]);

        $expired = $this->decode($this->get($this->storeApi($this->website, '/subscriptions?status=expired')));
        self::assertSame([[$ended->id], 1], [array_column($expired['subscriptions'], 'id'), $expired['meta']['total']]);

        $anything = $this->decode($this->unchecked()->get($this->storeApi($this->website, '/subscriptions?status=lost')));
        self::assertSame(27, $anything['meta']['total'], 'no such state: no filter');

        $second = $this->decode($this->get($this->storeApi($this->website, '/subscriptions?page=2')));
        self::assertSame(['page' => 2, 'per_page' => 25, 'total' => 27, 'last_page' => 2], $second['meta']);
        self::assertSame(['ali_2', 'ali_1'], array_column($second['subscriptions'], 'name'), 'the oldest last');
    }

    public function testRefreshReadsThePanelNowWithWhetherItIsConnected(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['last_synced_at' => now()->subHour()]);
        FakeProvider::put($this->server, new ClientInfo(
            name: 'ali_1',
            enabled: true,
            uploadBytes: Traffic::GIGABYTE,
            downloadBytes: 4 * Traffic::GIGABYTE,
            totalBytes: 30 * Traffic::GIGABYTE,
            expiry: Expiry::at(new \DateTimeImmutable('2026-11-06 12:00:00', new \DateTimeZone('UTC'))),
            subscriptionUrl: 'https://fake.test/sub/moved',
            lastOnlineAt: new \DateTimeImmutable('2026-10-07 11:50:00', new \DateTimeZone('UTC')),
        ));
        FakeProvider::$online = ['ali_1'];

        $row = $this->decode($this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/refresh")))['subscription'];

        self::assertSame(['limit_bytes' => 30 * Traffic::GIGABYTE, 'used_bytes' => 5 * Traffic::GIGABYTE, 'remaining_bytes' => 25 * Traffic::GIGABYTE], $row['traffic']);
        self::assertSame(['online' => true, 'last_online_at' => '2026-10-07T11:50:00+00:00'], $row['presence']);
        self::assertSame(['https://fake.test/sub/moved', '2026-10-07T12:00:00+00:00'], [$row['link'], $row['synced_at']]);
        self::assertSame(5 * Traffic::GIGABYTE, $subscription->refresh()->usedBytes(), 'the shop\'s copy brought up to date');

        $again = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}")))['subscription'];
        self::assertSame([null, 5 * Traffic::GIGABYTE], [$again['presence'], $again['traffic']['used_bytes']], 'read later: the copy, and nothing said of a connection');
        self::assertSame([], $this->telegram()->calls());
    }

    public function testRefreshWithoutThePanelIsA502AndTheShopsCopyStays(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['download_bytes' => 2 * Traffic::GIGABYTE, 'last_synced_at' => now()->subHour()]);
        FakeProvider::mirror($subscription);
        $refresh = fn() => $this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/refresh"));
        FakeProvider::$unreachable = true;

        $response = $refresh();

        self::assertSame([502, (new ServiceNotReadException())->getMessage()], [$response->getStatusCode(), $this->decode($response)['message']]);
        $subscription->refresh();
        self::assertSame([2 * Traffic::GIGABYTE, '2026-10-07T11:00:00+00:00'], [$subscription->usedBytes(), $subscription->last_synced_at?->toIso8601String()], 'the row as it was: never passed off as fresh');

        // The panel failed: the shop leaves it alone a while — a customer does not wait out its timeout for every refresh.
        FakeProvider::$unreachable = false;
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$asked): void {
            $asked[] = $call;
        };
        self::assertSame(502, $refresh()->getStatusCode());
        self::assertSame([], $asked, 'the panel was not asked');

        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES));
        self::assertSame(200, $refresh()->getStatusCode(), 'asked again once the while is up');
        self::assertSame(['findClient'], $asked);
    }

    public function testRefreshReadsTheConfigsOfAServerDeliveringThem(): void
    {
        $server = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $subscription = $this->subscription($this->customer, $this->plan, $server, 'ali_1', ['subscription_url' => null, 'configs' => ['trojan://old@de.example.com:8443#old']]);
        FakeProvider::mirror($subscription);
        FakeProvider::$configs[$server->id]['ali_1'] = ['vless://0d1f-uuid@de.example.com:443#new'];
        // A while after the row was written: the refresh's read of the client stamps it anew before the configs.
        Carbon::setTestNow(now()->addMinute());

        $row = $this->decode($this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/refresh")))['subscription'];

        self::assertSame(['configs', null, ['vless://0d1f-uuid@de.example.com:443#new']], [$row['delivery'], $row['link'], $row['configs']], 'as its panel gives them now');
        self::assertSame(['vless://0d1f-uuid@de.example.com:443#new'], $subscription->refresh()->configs);
    }

    public function testRefreshFindsAClientThePanelNoLongerHasDeleted(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');

        $row = $this->decode($this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/refresh")))['subscription'];

        self::assertSame(['deleted', null, null], [$row['status'], $row['link'], $row['presence']]);
        self::assertSame(SubscriptionStatus::Deleted, $subscription->refresh()->status);
    }

    public function testAutoRenewIsSwitchedWhileItIsOffered(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        $path = $this->storeApi($this->website, "/subscriptions/{$subscription->id}");

        self::assertSame(['on' => true, 'offered' => true, 'days_before' => 2], $this->decode($this->patchJson($path, ['auto_renew' => true]))['subscription']['auto_renew']);
        self::assertTrue($subscription->refresh()->auto_renew);
        self::assertSame(['on' => false, 'offered' => true, 'days_before' => 2], $this->decode($this->patchJson($path, ['auto_renew' => false]))['subscription']['auto_renew']);
        self::assertFalse($subscription->refresh()->auto_renew);
        self::assertSame([], $this->telegram()->calls(), 'the bot says nothing of it');
    }

    public function testAutoRenewSaysHowManyDaysBeforeItsEndItRenews(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        $this->botSettings('auto_renew', ['auto_renew_days' => 5, 'auto_renew_default' => false]);

        $row = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}")))['subscription'];

        self::assertSame(['on' => false, 'offered' => true, 'days_before' => 5], $row['auto_renew'], "the shop's rule, as AutoRenewal renews by it");
    }

    public function testACustomerReadsTenServicesAMinuteFromTheirPanelsAtMost(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        FakeProvider::mirror($subscription);
        $refresh = fn(): ResponseInterface => $this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/refresh"));
        foreach (range(1, CustomerSubscriptions::REFRESHES) as $n) {
            self::assertSame(200, $refresh()->getStatusCode(), "read {$n}");
        }
        $asked = 0;
        FakeProvider::$onCall = static function () use (&$asked): void {
            $asked++;
        };

        $response = $refresh();

        self::assertSame([429, '60'], [$response->getStatusCode(), $response->getHeaderLine('Retry-After')]);
        self::assertSame('اطلاعات سرویس را زیاد به‌روز کرده‌اید؛ ۱ دقیقه دیگر دوباره امتحان کنید.', $this->decode($response)['message']);
        self::assertSame(0, $asked, 'its panel not asked');

        Carbon::setTestNow(now()->addMinute());
        self::assertSame(200, $refresh()->getStatusCode(), 'the minute over');
    }

    public function testACustomerAsksForFiveNewLinksAnHourAtMost(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        FakeProvider::mirror($subscription);
        $rotate = fn(): ResponseInterface => $this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/rotate-link"));
        foreach (range(1, CustomerSubscriptions::ROTATIONS) as $n) {
            self::assertSame(200, $rotate()->getStatusCode(), "link {$n}");
        }

        $response = $rotate();

        self::assertSame([429, '3600'], [$response->getStatusCode(), $response->getHeaderLine('Retry-After')]);
        self::assertSame('لینک سرویس را زیاد عوض کرده‌اید؛ ۶۰ دقیقه دیگر دوباره امتحان کنید.', $this->decode($response)['message']);
        self::assertCount(CustomerSubscriptions::ROTATIONS, FakeProvider::$rotated, 'no sixth one');
    }

    public function testAutoRenewIsRefusedWhileItIsNotOffered(): void
    {
        $forever = $this->subscription($this->customer, $this->plan(['duration_hours' => 0], $this->server), $this->server, 'ali_1');
        $refused = new AutoRenewUnavailableException();

        $response = $this->patchJson($this->storeApi($this->website, "/subscriptions/{$forever->id}"), ['auto_renew' => true]);
        self::assertSame([422, ['auto_renew' => [$refused->getMessage()]]], [$response->getStatusCode(), $this->decode($response)['errors']], 'it never ends: nothing to renew before');
        self::assertFalse($forever->refresh()->auto_renew);

        // The wallet pays every automatic renewal: switched off, no service is offered the switch.
        $this->walletMethod()->forceFill(['enabled' => false])->save();
        $running = $this->subscription($this->customer, $this->plan, $this->server, 'ali_2', ['auto_renew' => true]);
        $path = $this->storeApi($this->website, "/subscriptions/{$running->id}");
        self::assertSame(['on' => true, 'offered' => false, 'days_before' => 2], $this->decode($this->get($path))['subscription']['auto_renew']);
        foreach ([['auto_renew' => 'yes'], ['auto_renew' => null]] as $body) {
            $response = $this->unchecked()->patchJson($path, $body);
            self::assertSame([422, ['auto_renew' => [Validation::NOT_A_SWITCH]]], [$response->getStatusCode(), $this->decode($response)['errors']], json_encode($body) ?: '');
        }
        $nothing = $this->unchecked()->patchJson($path, []);
        self::assertSame([422, CustomerSubscriptions::NOTHING_TO_CHANGE], [$nothing->getStatusCode(), $this->decode($nothing)['message']], 'nothing to change: neither the switch nor a name sent');
        self::assertTrue($running->refresh()->auto_renew);

        self::assertSame(['on' => false, 'offered' => false, 'days_before' => 2], $this->decode($this->patchJson($path, ['auto_renew' => false]))['subscription']['auto_renew'], 'left on, it is switched off whatever stopped offering it');
        self::assertFalse($running->refresh()->auto_renew);
        self::assertSame(422, $this->patchJson($path, ['auto_renew' => true])->getStatusCode(), 'but not on again');
        self::assertFalse($running->refresh()->auto_renew);
    }

    public function testAutoRenewIsNotOfferedAtAPriceTheWalletDoesNotTake(): void
    {
        $switched = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['auto_renew' => true]);
        $this->subscription($this->customer, $this->plan, $this->server, 'ali_2');
        $offered = fn(): array => array_column(array_column($this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'], 'auto_renew'), 'offered');
        $wallet = $this->walletMethod();
        $wallet->forceFill(['min_amount' => '150000'])->save();

        self::assertSame([false, false], $offered(), 'the wallet takes 150,000 Toman at least: a renewal of 120,000 is made by hand');
        $this->assertRefusedUnder('auto_renew', (new AutoRenewUnavailableException())->getMessage(), $this->patchJson($this->storeApi($this->website, "/subscriptions/{$switched->id}"), ['auto_renew' => true]));
        self::assertTrue($switched->refresh()->auto_renew, 'nothing changed');

        $wallet->forceFill(['min_amount' => '120000'])->save();
        self::assertSame([true, true], $offered(), 'its least the price itself, both ends included');
    }

    public function testANewLinkReplacesTheOldAndTheBotSaysNothing(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        FakeProvider::mirror($subscription);

        $row = $this->decode($this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/rotate-link")))['subscription'];

        self::assertSame(['ali_1'], FakeProvider::$rotated);
        self::assertSame('https://fake.test/sub/sub-rotated-1', $row['link']);
        self::assertSame($row['link'], $subscription->refresh()->subscription_url);
        self::assertSame([], $this->telegram()->calls(), 'the customer did it on the site');
    }

    public function testANewLinkIsRefusedToAServiceThatDoesNotRunOrAPanelThatCannot(): void
    {
        $disabled = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['status' => SubscriptionStatus::Disabled]);
        $running = $this->subscription($this->customer, $this->plan, $this->server, 'ali_2');
        FakeProvider::mirror($disabled);
        FakeProvider::mirror($running);

        $response = $this->postJson($this->storeApi($this->website, "/subscriptions/{$disabled->id}/rotate-link"));
        self::assertSame([422, ['status' => [ProvisioningService::ROTATE_INACTIVE]]], [$response->getStatusCode(), $this->decode($response)['errors']]);

        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: false);
        $path = $this->storeApi($this->website, "/subscriptions/{$running->id}");
        self::assertFalse($this->decode($this->get($path))['subscription']['link_rotation']);
        $response = $this->postJson("{$path}/rotate-link");
        self::assertSame([422, ['status' => [ProvisioningService::ROTATE_UNSUPPORTED]]], [$response->getStatusCode(), $this->decode($response)['errors']]);

        self::assertSame([], FakeProvider::$rotated);
    }

    public function testAPanelThatFailsTheNewLinkIsA502InTheCustomersWords(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        FakeProvider::mirror($subscription);
        FakeProvider::$failing = [$this->server->id => ['rotateClientCredentials' => ConnectionFailure::Refused]];

        $response = $this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/rotate-link"));

        $refusal = CustomerSubscriptions::NOT_ROTATED . 'سرور در دسترس نبود.';
        self::assertSame([502, $refusal, ['panel' => [$refusal]]], [$response->getStatusCode(), $this->decode($response)['message'], $this->decode($response)['errors']], 'what happened in a word: never the owner\'s diagnosis of the panel');
        self::assertSame('https://fake.test/sub/ali_1', $subscription->refresh()->subscription_url);
    }

    public function testAServiceAnotherChangeHoldsIsBusy(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        FakeProvider::mirror($subscription);
        self::assertNotNull(Lease::take($subscription, 60), 'a renewal, a grant or a move is working on it');

        $response = $this->postJson($this->storeApi($this->website, "/subscriptions/{$subscription->id}/rotate-link"));

        self::assertSame([409, (new ServiceBusyException())->getMessage()], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame([], FakeProvider::$rotated);
    }

    public function testInAnAgentsShopWhatTheirTrafficCoversIsRenewable(): void
    {
        $bot = $this->agentBot(traffic: 20);
        [$website, $token, $small, $big] = CurrentBot::run($bot, function (): array {
            $customer = $this->customer(['telegram_id' => 8181]);
            $small = $this->plan(['name' => 'small', 'traffic_gb' => 10], $this->server);
            $big = $this->plan(['name' => 'big', 'traffic_gb' => 50], $this->server);

            return [$this->website(), $this->customerSession($customer), $this->subscription($customer, $small, $this->server, 'sara_1'), $this->subscription($customer, $big, $this->server, 'sara_2')];
        });
        $this->bearer($token);

        $rows = array_column($this->decode($this->get($this->storeApi($website, '/subscriptions')))['subscriptions'], 'renewable', 'id');

        self::assertSame([$big->id => false, $small->id => true], $rows, 'the 50 GB plan is more than their 20 GB covers');
    }
}
