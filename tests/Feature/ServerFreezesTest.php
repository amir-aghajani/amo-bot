<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Core\Scheduling\Budget;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Rewards\Services\Lottery;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Subscriptions\Services\ServiceReminders;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Subscriptions\Tasks\ServerFreezesTask;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Handlers\CustomerServices;
use App\Modules\Telegram\Reports\DailyReport;
use App\Modules\Telegram\Reports\UserManagement;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\LocalTime;
use App\Support\Traffic;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;
use Tests\HttpTestCase;

/**
 * «توقف سرویس‌ها» on a server's page: every running service there stands still — its time and its traffic — from that
 * moment until the owner lets them run again, whatever its panel does meanwhile. Each is switched off, and on again, by
 * the page's turns or the scheduler's; a panel that is down, refuses or loses its answer costs no customer a minute; what
 * was paid for before is delivered with the client left off; and each customer is told once, where the owner says so.
 */
final class ServerFreezesTest extends HttpTestCase
{
    use MeteredServices;

    private const USED = 20 * Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        // One request works it through, however slow the machine.
        Budget::setTestNow(microtime(true));
        $this->fakePanel();
        $this->telegram();
        $this->loginAsAdmin();

        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
    }

    public function testAServiceKeepsItsTimeAndTrafficUntilItsServerRunsAgain(): void
    {
        $service = $this->service10();

        $answer = $this->decode($this->freeze(['reason' => 'قطعی دیتاسنتر']));
        self::assertSame('2026-12-01T12:00:00+00:00', $answer['server']['frozen_at']);
        self::assertSame(
            ['frozen_at' => '2026-12-01T12:00:00+00:00', 'reason' => 'قطعی دیتاسنتر', 'notify' => true, 'refusal' => null, 'services' => 1, 'off' => 0, 'working' => true, 'waiting_reason' => null, 'last_failure' => null],
            $answer['freeze'],
        );
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status, 'at once, whatever its panel is doing');
        self::assertSame([], FakeProvider::$enabled, 'its panel is asked by the turns to come');

        $freeze = $this->work();
        self::assertSame([1, 1, false], [$freeze['services'], $freeze['off'], $freeze['working']]);
        self::assertFalse($this->client($service)->enabled, 'off on its panel');
        self::assertSame([self::text(BotText::ServiceFrozen, ['client' => 'ali_1', 'note' => self::text(BotText::AdminNote, ['comment' => 'قطعی دیتاسنتر'])])], $this->said(), 'told why');

        $this->later(5);
        $this->service(SyncSubscriptionsTask::class)->run();
        $this->service(ServerFreezesTask::class)->run();
        $service->refresh();
        self::assertSame([SubscriptionStatus::Frozen, self::USED, '2026-12-16 12:00:00'], [$service->status, $service->usedBytes(), $service->expires_at?->toDateTimeString()], 'five days on, ten are left of it still');
        self::assertCount(1, FakeProvider::$enabled, 'and its panel is not asked again');

        $answer = $this->decode($this->postJson($this->url('unfreeze')));
        self::assertSame([null, null, 1, true], [$answer['server']['frozen_at'], $answer['freeze']['frozen_at'], $answer['freeze']['services'], $answer['freeze']['working']]);
        self::assertSame([0, false], [($freeze = $this->work())['services'], $freeze['working']]);

        $this->assertRuns($service, '2026-12-16 12:00:00');
        self::assertSame(self::USED, $service->usedBytes());
        self::assertCount(2, $this->said(), 'told that it runs again, once');
        $this->service(ServerFreezesTask::class)->run();
        self::assertCount(2, $this->said());
    }

    public function testAPanelThatIsDownFreezesAndRunsAgainOnceItAnswers(): void
    {
        $service = $this->service10();
        FakeProvider::$down = [$this->server->id];

        $this->freeze();
        $freeze = $this->work();
        self::assertSame([1, 0, false], [$freeze['services'], $freeze['off'], $freeze['working']], 'the page need not ask again');
        self::assertNotNull($freeze['waiting_reason'], 'but says what it waits for');
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status, 'its time stands still all the same');

        $this->later(2);
        FakeProvider::$down = [];
        $this->service(ServerFreezesTask::class)->run();
        self::assertTrue($service->refresh()->frozen_off);
        self::assertFalse($this->client($service)->enabled);

        // Down again as the owner lets it run: nothing is lost waiting for it.
        FakeProvider::$down = [$this->server->id];
        $this->postJson($this->url('unfreeze'));
        $this->service(ServerFreezesTask::class)->run();
        $this->later(3);
        self::assertSame([SubscriptionStatus::Frozen, '2026-12-16 12:00:00'], [$service->refresh()->status, $service->expires_at?->toDateTimeString()]);

        FakeProvider::$down = [];
        $this->service(ServerFreezesTask::class)->run();
        $this->assertRuns($service, '2026-12-16 12:00:00');
    }

    /** @param 'setClientEnabled'|'updateClient' $call */
    #[DataProvider('lostAnswers')]
    public function testASwitchWhoseAnswerIsLostIsMadeOnceAndCountsRight(string $call): void
    {
        $service = $this->service10();
        FakeProvider::$unanswered = [$this->server->id => [$call]];
        $this->freeze();
        $this->work();

        $this->later(1);
        $this->service(ServerFreezesTask::class)->run();
        self::assertTrue($service->refresh()->frozen_off);
        self::assertCount(1, FakeProvider::$enabled, 'found off, and not switched again');

        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, '2026-12-12 12:00:00');
        $this->service(ServerFreezesTask::class)->run();
        self::assertSame(['ali_1'], FakeProvider::updatedNames(), 'its end is sent once: what was lost is read back');
    }

    /** @return iterable<string, array{string}> */
    public static function lostAnswers(): iterable
    {
        yield 'switching it off' => ['setClientEnabled'];
        yield 'switching it on, with its end' => ['updateClient'];
    }

    public function testAServiceItsPanelRefusesWaitsAndKeepsNoOtherOnesWaiting(): void
    {
        $first = $this->service10();
        $second = $this->service10('ali_2');
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null): void {
            FakeProvider::$refusing = [$server => $call === 'findClient' && $client === 'ali_1' ? ['findClient'] : []];
        };

        $this->freeze();
        $freeze = $this->work();
        self::assertSame([2, 1, false], [$freeze['services'], $freeze['off'], $freeze['working']]);
        self::assertStringContainsString('ali_1', (string) $freeze['last_failure']);
        self::assertSame([false, true], [$first->refresh()->frozen_off, $second->refresh()->frozen_off]);

        FakeProvider::$onCall = null;
        FakeProvider::$refusing = [];
        $this->service(ServerFreezesTask::class)->run();
        self::assertFalse($first->refresh()->frozen_off, 'not asked again every minute');

        Carbon::setTestNow(now()->addMinutes(10));
        $freeze = $this->work();
        self::assertSame([2, null], [$freeze['off'], $freeze['last_failure']], 'put right');
    }

    public function testAClientItsPanelNeverAnswersAboutKeepsNoOtherWaiting(): void
    {
        $services = array_map(fn(string $name): Subscription => $this->service10($name), ['ali_1', 'ali_2', 'ali_3']);
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null): void {
            FakeProvider::$failing = $call === 'findClient' && $client === 'ali_1' ? [$server => ['findClient' => ConnectionFailure::Timeout]] : [];
        };
        $this->freeze(['notify' => false]);
        $freeze = $this->work();
        self::assertSame([3, 2, false], [$freeze['services'], $freeze['off'], $freeze['working']]);
        self::assertStringContainsString('ali_1', (string) $freeze['last_failure'], 'the owner is told which');

        $this->later(1);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame(['frozen', 'active', 'active'], array_map(static fn(Subscription $service): string => $service->refresh()->status->value, $services));

        FakeProvider::$onCall = null;
        FakeProvider::$failing = [];
        Carbon::setTestNow(now()->addMinutes(10));
        $this->service(ServerFreezesTask::class)->run();
        self::assertSame(SubscriptionStatus::Active, $services[0]->refresh()->status);
        self::assertNull($this->server->refresh()->freeze_failure);
    }

    public function testAPanelThatAnswersAboutNoneIsAskedForTwoATurn(): void
    {
        $services = array_map(fn(string $name): Subscription => $this->service10($name), ['ali_1', 'ali_2', 'ali_3']);
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout]];
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null) use (&$asked): void {
            if ($call === 'findClient') {
                $asked[] = $client;
            }
        };
        $this->freeze(['notify' => false]);
        $freeze = $this->work();
        self::assertSame(['ali_1', 'ali_2'], $asked);
        self::assertSame([0, null, false], [$freeze['off'], $freeze['last_failure'], $freeze['working']], 'the panel is out, no service of it');

        FakeProvider::$failing = [];
        Carbon::setTestNow(now()->addMinutes(10));
        $this->service(ServerFreezesTask::class)->run();
        self::assertSame([true, true, true], array_map(static fn(Subscription $service): bool => $service->refresh()->frozen_off, $services));
    }

    public function testOnlyWhatRunsIsFrozen(): void
    {
        $ended = $this->service10('ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay()]);
        $off = $this->service10('ali_2', ['status' => SubscriptionStatus::Disabled]);
        $over = $this->service10('ali_3', ['expires_at' => now()->subMinute()]);
        $waiting = $this->service10('ali_4', ['starts_at' => null, 'expires_at' => null]);

        $this->freeze(['notify' => false]);
        self::assertSame([1, 1], [($freeze = $this->work())['services'], $freeze['off']]);
        self::assertSame([SubscriptionStatus::Expired, SubscriptionStatus::Disabled, SubscriptionStatus::Active, SubscriptionStatus::Frozen], array_map(static fn(Subscription $s): SubscriptionStatus => $s->refresh()->status, [$ended, $off, $over, $waiting]));

        $this->later(40);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $waiting->refresh();
        self::assertSame([SubscriptionStatus::Active, null, 30 * 24], [$waiting->status, $waiting->expires_at, $waiting->duration_hours], 'its term starts with its first connection still');
        self::assertSame(30 * 86400, $this->client($waiting)->expiry->pendingSeconds());
        self::assertTrue($this->client($waiting)->enabled);
        self::assertSame([], $this->said(), 'nobody is told');
    }

    public function testAServiceAnotherChangeHoldsOrThatIsSoldAfterIsFrozenByTheNextTurn(): void
    {
        $held = $this->service10();
        $lease = Lease::take($held, 60);
        self::assertNotNull($lease);
        $this->freeze();
        $sold = $this->service10('ali_2');
        self::assertSame(SubscriptionStatus::Active, $held->refresh()->status);

        Carbon::setTestNow(now()->addMinutes(2));
        $this->service(ServerFreezesTask::class)->run();
        self::assertSame([SubscriptionStatus::Frozen, SubscriptionStatus::Frozen], [$held->refresh()->status, $sold->refresh()->status]);
        self::assertSame([true, true], [$held->frozen_off, $sold->frozen_off]);
    }

    public function testWhatRunsOutOfTrafficBeforeItsPanelHasItOffIsEndedAsItRunsAgain(): void
    {
        $service = $this->service10();
        $this->freeze();
        $this->clientUsed($service, (int) $service->traffic_limit_bytes);
        $this->work();
        self::assertSame([SubscriptionStatus::Frozen, (int) $service->traffic_limit_bytes], [$service->refresh()->status, $service->usedBytes()], 'what it used until then counts');

        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame(SubscriptionStatus::Expired, $service->refresh()->status);
    }

    public function testFrozenAgainBeforeItRanKeepsWhatWasLeft(): void
    {
        $service = $this->service10();
        $this->freeze();
        $this->work();
        $this->later(1);
        FakeProvider::$down = [$this->server->id];
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->later(1);
        $this->freeze(['reason' => 'دوباره']);
        FakeProvider::$down = [];
        $this->later(1);
        self::assertSame([1, 1], [($freeze = $this->work())['services'], $freeze['off']]);
        self::assertSame('2026-12-14 12:00:00', $service->refresh()->expires_at?->toDateTimeString());

        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, '2026-12-14 12:00:00');
    }

    public function testFrozenAgainAfterItsPanelSwitchedItOnUnseenIsSwitchedOffAgain(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();

        // Its panel takes the switch on, and is gone before it says so.
        FakeProvider::$unanswered = [$this->server->id => ['updateClient', 'setClientEnabled']];
        FakeProvider::$onCall = function (int $server, string $call): void {
            if (in_array($call, ['updateClient', 'setClientEnabled'], true)) {
                FakeProvider::$onCall = function (): void {
                    FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout]];
                };
            }
        };
        $this->later(1);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame([SubscriptionStatus::Frozen, true], [$service->refresh()->status, $this->client($service)->enabled]);

        [FakeProvider::$unanswered, FakeProvider::$failing, FakeProvider::$onCall] = [[], [], null];
        Carbon::setTestNow(now()->addMinutes(10));
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame([true, false], [$service->refresh()->frozen_off, $this->client($service)->enabled]);
    }

    public function testWhatTheCustomersAreToldIsChangedWhileItIsFrozen(): void
    {
        $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame([], $this->said());

        $freeze = $this->decode($this->patchJson($this->url('freeze'), ['reason' => 'تا فردا درست می‌شود', 'notify' => true]))['freeze'];
        self::assertSame(['تا فردا درست می‌شود', true], [$freeze['reason'], $freeze['notify']]);
        $this->work();
        self::assertSame([self::text(BotText::ServiceFrozen, ['client' => 'ali_1', 'note' => self::text(BotText::AdminNote, ['comment' => 'تا فردا درست می‌شود'])])], $this->said());

        // Again on a frozen server: what they are told, not another freeze.
        $this->later(1);
        $this->freeze(['reason' => 'هفته بعد']);
        self::assertSame(['2026-12-01T12:00:00+00:00', 'هفته بعد'], [($freeze = $this->work())['frozen_at'], $freeze['reason']]);
        self::assertCount(1, $this->said(), 'nobody is told twice');

        $this->postJson($this->url('unfreeze'));
        $this->assertRefusedUnder('status', 'سرویس‌های این سرور دیگر متوقف نیستند.', $this->patchJson($this->url('freeze'), ['notify' => false]));
        self::assertSame(422, $this->freeze(['reason' => str_repeat('ا', Input::NOTE_MAX + 1)])->getStatusCode());
    }

    public function testAPanelThatCannotKeepThemIsNotFrozenThoughItsSalesMayClose(): void
    {
        $service = $this->service10();
        FakeProvider::$capabilities = new Capabilities(inbounds: true, switches: false);
        self::assertSame(ServerFreezes::NO_SWITCH, $this->decode($this->get($this->url('freeze')))['freeze']['refusal']);
        $this->assertRefusedUnder('status', ServerFreezes::NO_SWITCH, $this->freeze());
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);

        FakeProvider::$capabilities = new Capabilities(packages: true, switches: true);
        $this->assertRefusedUnder('status', ServerFreezes::PACKAGES, $this->freeze());

        $closed = $this->decode($this->patchJson($this->url('closed'), ['sales_closed' => true, 'renewals_closed' => true]))['server'];
        self::assertNotNull($closed['sales_closed_at']);
        self::assertNotNull($closed['renewals_closed_at']);
    }

    public function testASwitchThatIsNoBooleanChangesNothing(): void
    {
        $this->server->forceFill(['sales_closed_at' => now(), 'renewals_closed_at' => now()])->save();
        foreach ([['sales_closed', 'maybe'], ['renewals_closed', null]] as [$field, $value]) {
            self::assertSame([$field], array_keys($this->decode($this->unchecked()->patchJson($this->url('closed'), [$field => $value]))['errors'] ?? []));
        }
        self::assertSame([true, true], [$this->server->refresh()->sales_closed_at !== null, $this->server->renewals_closed_at !== null], 'nothing opened by it');

        self::assertSame(['notify'], array_keys($this->decode($this->unchecked()->postJson($this->url('freeze'), ['notify' => 'maybe']))['errors'] ?? []));
        self::assertFalse($this->server->refresh()->isFrozen());
    }

    public function testAFrozenServiceIsStillCountedAsItsCustomers(): void
    {
        $this->service10();
        $counted = fn(): array => [
            $this->decode($this->get("/api/admin/users/{$this->ali->id}"))['user']['counts']['active_subscriptions'],
            $this->decode($this->get('/api/admin/plans'))['plans'][0]['counts']['active_subscriptions'],
            $this->decode($this->get('/api/admin/dashboard'))['kpis']['active_subscriptions'],
            $this->server->refresh()->activeServices(),
        ];
        $before = $counted();
        self::assertSame([1, 1, 1, 1], $before);

        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame($before, $counted());
    }

    public function testARenewalPaidBeforeIsGivenAndRunsWithTheRest(): void
    {
        $service = $this->service10();
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->plan);
        $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));
        $this->freeze(['notify' => false]);
        $this->work();

        $this->later(4);
        $this->service(PaymentService::class)->approve($payment, 'admin');
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status, 'what was paid for is given, and waits with the service');
        self::assertFalse($this->client($service)->enabled);
        $left = now()->diffInDays($service->expires_at);

        $this->later(6);
        self::assertSame($left, now()->diffInDays($service->refresh()->expires_at), 'none of it goes by meanwhile');
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, now()->addDays((int) $left)->toDateTimeString());
        self::assertGreaterThanOrEqual(30, $left);
    }

    public function testAnExtraPaidBeforeAndSupportsDaysAreGivenWithTheClientLeftOff(): void
    {
        $this->extrasOnSale();
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(3);

        $this->paidExtra($service, ExtraKind::Traffic, 10, '18000');
        self::assertSame([SubscriptionStatus::Frozen, 40 * Traffic::GIGABYTE, '2026-12-14 12:00:00'], [$service->status, $service->traffic_limit_bytes, $service->expires_at?->toDateTimeString()]);
        self::assertSame(200, $this->postJson("/api/admin/subscriptions/{$service->id}/extend", ['days' => 5])->getStatusCode());
        self::assertFalse($this->client($service)->enabled);

        $this->later(2);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, now()->addDays(15)->toDateTimeString());
    }

    public function testAServiceMovedAwayRunsThereAtOnce(): void
    {
        $service = $this->service10();
        $other = $this->sellingServer('فنلاند');
        $this->freeze(['notify' => true]);
        $this->work();
        $this->later(3);

        $this->service(ProvisioningService::class)->move($service, $other, leavePrevious: false);
        $service->refresh();
        self::assertSame([$other->id, SubscriptionStatus::Active, null, '2026-12-14 12:00:00'], [$service->server_id, $service->status, $service->frozen_at, $service->expires_at?->toDateTimeString()]);
        self::assertTrue(FakeProvider::$clients[$other->id][$service->remote_name]->enabled);
        self::assertSame(10 * Traffic::GIGABYTE, $service->remainingBytes());
    }

    public function testSupportSwitchesNoFrozenServiceOffOrOn(): void
    {
        $service = $this->service10();
        $off = $this->service10('ali_2', ['status' => SubscriptionStatus::Disabled]);
        $this->freeze(['notify' => false]);
        $this->work();

        $row = $this->decode($this->get("/api/admin/subscriptions/{$service->id}"))['subscription'];
        self::assertSame(['frozen', ['at' => '2026-12-01T12:00:00+00:00', 'off' => true]], [$row['status'], $row['frozen']]);
        self::assertSame([false, true, true], [$row['actions']['disable'], $row['actions']['move'], $row['actions']['extend']]);
        self::assertSame(422, $this->postJson("/api/admin/subscriptions/{$service->id}/disable", ['note' => ''])->getStatusCode());
        self::assertSame(422, $this->postJson("/api/admin/subscriptions/{$off->id}/enable")->getStatusCode());
        self::assertSame(SubscriptionStatus::Disabled, $off->refresh()->status);
    }

    public function testAMeteredServiceIsChargedUntilItIsOffAndNotAfter(): void
    {
        $this->wallet($this->ali, '50000');
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        $this->clientUsed($metered, Traffic::GIGABYTE);
        $this->freeze(['notify' => false]);
        $this->work();
        $this->service(MeterUsageTask::class)->run();
        self::assertSame([SubscriptionStatus::Frozen, true, '45000.00'], [$metered->refresh()->status, $metered->frozen_off, $this->ali->refresh()->balance()]);
        self::assertFalse($this->client($metered)->enabled, 'though its wallet pays for it');

        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame([SubscriptionStatus::Active, true], [$metered->refresh()->status, $this->client($metered)->enabled]);
        self::assertSame('45000.00', $this->ali->refresh()->balance());
    }

    public function testAMeteredServiceItsBalanceKeepsOffStaysOff(): void
    {
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m', ['meter_off_at' => now()->subDays(2)]);
        FakeProvider::mirror($metered, false);
        $this->freeze();
        $this->work();
        $this->later(20);
        $this->postJson($this->url('unfreeze'));
        $this->work();

        self::assertSame([SubscriptionStatus::Active, false], [$metered->refresh()->status, $this->client($metered)->enabled]);
        self::assertSame(now()->toDateTimeString(), $metered->meter_off_at?->toDateTimeString(), 'its days off count from now');
        self::assertSame([], $this->said(), 'its customer knows it is off');
    }

    /** @param list<string> $told What its customer is told of the freeze */
    #[DataProvider('toldOrNot')]
    public function testAMeteredServiceWhoseBalanceRanOutMeanwhileSaysSoAsItRunsAgain(bool $notify, array $told): void
    {
        $this->wallet($this->ali, '50000');
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        $this->freeze(['notify' => $notify]);
        $this->work();
        $this->wallet($this->ali->refresh(), '0');
        $this->service(MeterUsageTask::class)->run();
        self::assertNotNull($metered->refresh()->meter_off_at);
        self::assertCount(count($told), $this->said());

        $this->later(1);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->service(MeterUsageTask::class)->run();
        self::assertSame([SubscriptionStatus::Active, false, now()->toDateTimeString()], [$metered->refresh()->status, $this->client($metered)->enabled, $metered->meter_off_at?->toDateTimeString()]);
        self::assertCount(count($told) + 1, $this->said());
        self::assertStringContainsString('موجودی کیف پول', $this->said()[count($told)]);
    }

    /** @return iterable<string, array{bool, list<string>}> */
    public static function toldOrNot(): iterable
    {
        yield 'told of the freeze' => [true, ['frozen']];
        yield 'not told of it' => [false, []];
    }

    public function testAMeteredServiceMovedAwayHasItsDaysOffCountedFromThen(): void
    {
        $other = $this->sellingServer('فنلاند');
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m', ['meter_off_at' => now()->subDays(2)]);
        FakeProvider::mirror($metered, false);
        $this->freeze();
        $this->work();
        $this->later(20);

        $this->service(ProvisioningService::class)->move($metered->refresh(), $other, leavePrevious: false);
        self::assertSame([SubscriptionStatus::Active, $other->id, now()->toDateTimeString()], [$metered->refresh()->status, $metered->server_id, $metered->meter_off_at?->toDateTimeString()]);
    }

    public function testAPeriodQueuedWaitsWhileItsServiceIsFrozen(): void
    {
        $queued = ['starts_at' => now()->subDays(31), 'expires_at' => now()->addDays(29), 'period_ends_at' => now()->subMinutes(5), 'next_period_bytes' => 30 * Traffic::GIGABYTE, 'traffic_limit_bytes' => 130 * Traffic::GIGABYTE, 'download_bytes' => 10 * Traffic::GIGABYTE];
        $this->service10('ali_1', $queued);
        $second = $this->service10('ali_2', $queued);
        // Its server is frozen as the run is at the one before it.
        FakeProvider::$onCall = function (int $server, string $call, ?string $client = null): void {
            if ($call === 'findClient' && $client === 'ali_1') {
                FakeProvider::$onCall = null;
                $this->freeze(['notify' => false]);
            }
        };
        $this->service(NextPeriodTask::class)->run();
        self::assertSame([SubscriptionStatus::Frozen, 130 * Traffic::GIGABYTE, 30 * Traffic::GIGABYTE], [$second->refresh()->status, $second->traffic_limit_bytes, $second->next_period_bytes]);

        $this->work();
        $this->later(3);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->service(NextPeriodTask::class)->run();
        self::assertSame([null, 30 * Traffic::GIGABYTE], [$second->refresh()->next_period_bytes, $second->remainingBytes()], 'and begins once it runs again');
    }

    public function testACustomerRemindedBeforeIsNotRemindedAgain(): void
    {
        $this->botSettings('reminders', ['traffic_reminder' => true]);
        $this->service10('ali_1', ['expires_at' => now()->addDays(25), 'download_bytes' => 29 * Traffic::GIGABYTE]);
        $reminders = $this->service(ServiceReminders::class);
        $reminders->send();
        self::assertCount(1, $this->said());

        $this->freeze(['notify' => false]);
        $this->work();
        $reminders->send();
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $reminders->send();
        self::assertCount(1, $this->said());
    }

    public function testAFreeTestNobodyConnectedToKeepsItsDays(): void
    {
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false, 'test_cleanup' => true, 'test_cleanup_hours' => 1, 'test_unused_days' => 6]);
        $test = $this->service10('test_ali_1', ['plan_id' => null, 'is_test' => true, 'starts_at' => null, 'expires_at' => null, 'duration_hours' => 24, 'download_bytes' => 0]);
        $cleanup = $this->service(ServiceCleanup::class);
        Carbon::setTestNow(now()->addDays(3));
        $this->freeze(['notify' => false]);
        $this->work();

        $this->later(10);
        $this->service(CleanupServicesTask::class)->run();
        self::assertNull($cleanup->removesAt($test->refresh()), 'it waits with its server');
        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame(now()->addDays(3)->toDateTimeString(), $cleanup->removesAt($test->refresh())?->toDateTimeString(), 'three of its six days are left');

        $this->later(2);
        $this->service(CleanupServicesTask::class)->run();
        self::assertSame(SubscriptionStatus::Active, $test->refresh()->status);
        $this->later(2);
        $this->service(CleanupServicesTask::class)->run();
        self::assertNull(Subscription::query()->find($test->id), 'and it goes once they are over');
    }

    public function testADeletedServiceOfAFrozenServerIsGone(): void
    {
        $service = $this->service10();
        $this->freeze();
        $this->work();
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['note' => ''])->getStatusCode());
        self::assertNull(Subscription::query()->find($service->id));
        self::assertSame(0, $this->work()['services']);
    }

    public function testAClientGoneFromItsPanelIsFoundGone(): void
    {
        $service = $this->service10();
        $this->freeze();
        $this->later(4);
        FakeProvider::$clients = [];
        $this->work();
        self::assertSame([SubscriptionStatus::Deleted, null, false, '2026-12-15 12:00:00'], [$service->refresh()->status, $service->frozen_at, $service->frozen_off, $service->expires_at?->toDateTimeString()], 'with what was left of it');
        $this->later(1);
        self::assertSame('2026-12-15 12:00:00', $service->refresh()->expires_at?->toDateTimeString());
    }

    public function testATurnCutShortIsGoneOnWith(): void
    {
        foreach (['ali_1', 'ali_2', 'ali_3'] as $name) {
            $this->service10($name);
        }
        $this->freeze(['notify' => false]);
        // Each switch takes the request's whole time.
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                Budget::setTestNow(Budget::now() + Budget::SCREEN_SECONDS);
            }
        };
        self::assertSame([1, true], [($freeze = $this->work())['off'], $freeze['working']]);
        self::assertSame(2, $this->work()['off']);
        self::assertSame([3, false], [($freeze = $this->work())['off'], $freeze['working']]);
    }

    public function testFreezingAsksTheDatabaseNoMoreForManyServices(): void
    {
        $queries = function (): int {
            $db = $this->service(Connection::class);
            $db->flushQueryLog();
            $db->enableQueryLog();
            $this->freeze();
            $db->disableQueryLog();

            return count($db->getQueryLog());
        };
        $this->service10('ali_1');
        $this->get($this->url('freeze'));
        $few = $queries();
        Server::query()->update(['frozen_at' => null]);
        Subscription::query()->update(['status' => SubscriptionStatus::Active->value, 'frozen_at' => null]);
        foreach (range(2, 30) as $i) {
            $this->service10("ali_{$i}");
        }
        self::assertLessThanOrEqual($few, $queries());
    }

    public function testACustomerIsToldOnceThoughTwoTurnsTellTogether(): void
    {
        $service = $this->service10();
        $this->freeze();
        // Another turn takes the telling between this one's read of the service and its claim of it.
        $this->asWritten('freeze_told_at', static fn(): int => Subscription::query()->toBase()->update(['freeze_told_at' => now()]));
        $this->work();
        self::assertSame([], $this->said(), 'the other turn tells them that it stopped');

        $this->postJson($this->url('unfreeze'));
        $this->asWritten('freeze_told_at', static fn(): int => Subscription::query()->toBase()->update(['freeze_told_at' => null]));
        $this->work();
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertSame([], $this->said(), 'and that it runs again');
    }

    public function testAServiceAnotherTurnIsAskingForIsLeftToIt(): void
    {
        $this->service10();
        $this->freeze(['notify' => false]);
        $this->asWritten('freeze_tried_at', static fn(): int => Subscription::query()->toBase()->update(['freeze_tried_at' => now()]));
        $this->work();
        self::assertSame([], FakeProvider::$enabled, 'its panel is asked once, by the turn that took it');
    }

    public function testAServiceAnotherChangeHoldsIsAskedForAgainInAMinute(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $lease = Lease::take($service, 600);
        self::assertSame([0, false], [($freeze = $this->work())['off'], $freeze['working']]);
        $lease?->release();
        self::assertSame(0, $this->work()['off'], 'not at once');
        Carbon::setTestNow(now()->addMinute());
        self::assertSame(1, $this->work()['off']);
    }

    public function testTheOwnerLettingThemRunMidTurnEndsTheTurn(): void
    {
        [$first, $second] = [$this->service10(), $this->service10('ali_2')];
        $this->freeze(['notify' => false]);
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                FakeProvider::$onCall = null;
                $this->postJson($this->url('unfreeze'));
            }
        };
        $this->work();

        // The one not asked for yet was left alone: both run again with the next turn.
        $this->work();
        self::assertSame([SubscriptionStatus::Active, SubscriptionStatus::Active], [$first->refresh()->status, $second->refresh()->status]);
        self::assertSame([true, true], [$this->client($first)->enabled, $this->client($second)->enabled]);
    }

    public function testAServiceTheShopsOwnCodeBreaksAtKeepsNoOtherWaiting(): void
    {
        $this->service10();
        $second = $this->service10('ali_2');
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null): void {
            if ($client === 'ali_1') {
                throw new \LogicException('a bug, with the address of a file in it');
            }
        };
        $this->freeze(['notify' => false]);
        $freeze = $this->work();
        self::assertSame([2, 1, 'سرویس ali_1: خطای داخلی؛ جزئیات در لاگ برنامه است.'], [$freeze['services'], $freeze['off'], $freeze['last_failure']], 'named, and nothing of the code said');
        self::assertTrue($second->refresh()->frozen_off);
    }

    public function testASlowPanelKeepsNoOtherServersServicesWaiting(): void
    {
        $other = $this->sellingServer('فنلاند');
        foreach (['ali_1', 'ali_2', 'ali_3'] as $name) {
            $this->service10($name);
        }
        $there = $this->mirrored($this->subscription($this->ali, $this->plan, $other, 'ali_4', ['expires_at' => now()->addDays(10)]));
        $this->freeze(['notify' => false]);
        $this->postJson("/api/admin/servers/{$other->id}/freeze", ['notify' => false]);

        // Ten seconds, seven of them for the panels: each switch takes three.
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                Budget::setTestNow(Budget::now() + 3);
            }
        };
        $this->service(ServerFreezes::class)->run(Budget::now() + 10);
        self::assertTrue($there->refresh()->frozen_off, 'the first server has its share of the time, and no more');
    }

    public function testTheServicesOfEveryShopAreFrozenAndNoOtherServers(): void
    {
        $reza = CurrentBot::run($this->agentBot(), fn(): Subscription => $this->mirrored($this->subscription($this->customer(['telegram_id' => 2001, 'username' => 'reza']), $this->plan(['name' => 'پلن نماینده']), $this->server, 'reza_1', ['expires_at' => now()->addDays(10)])));
        $other = $this->sellingServer('فنلاند');
        $there = $this->mirrored($this->subscription($this->ali, $this->plan, $other, 'ali_4', ['expires_at' => now()->addDays(10)]));
        $this->postJson("/api/admin/servers/{$other->id}/freeze", ['notify' => false]);

        // As the owner does it in their bot, in the shop that is open there.
        $freezes = $this->service(ServerFreezes::class);
        CurrentBot::run(Bot::MAIN, function () use ($freezes): void {
            $freezes->freeze($this->server, ['notify' => false], $this->panelActor());
            $freezes->run(Budget::screen(), $this->server);
        });
        self::assertSame([SubscriptionStatus::Frozen, true], [$reza->refresh()->status, $reza->frozen_off], 'an agent\'s shop sells on it too');
        self::assertFalse($there->refresh()->frozen_off, 'the page works its own server\'s alone');
    }

    public function testTheEndOfThePeriodInUseStandsStillToo(): void
    {
        $service = $this->service10('ali_1', ['expires_at' => now()->addDays(40), 'period_ends_at' => now()->addDays(10), 'next_period_bytes' => 30 * Traffic::GIGABYTE]);
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(12);
        $stands = static fn(): array => [$service->refresh()->starts_at?->toDateTimeString(), $service->period_ends_at?->toDateTimeString(), $service->next_period_bytes];
        $left = [now()->subDays(20)->toDateTimeString(), now()->addDays(10)->toDateTimeString(), 30 * Traffic::GIGABYTE];
        self::assertSame($left, $stands());
        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame([$left, SubscriptionStatus::Active], [$stands(), $service->status], 'and is still queued once it runs again');
    }

    public function testARenewalPaidBeforeReplacesTheOneAheadWhileItIsFrozen(): void
    {
        $service = $this->service10();
        $orders = $this->service(OrderService::class);
        $open = fn() => $orders->openRenewal($this->ali, $service->refresh(), $this->plan, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->approve($this->receipt($this->cardPayment($open(), $this->cardMethod())), 'admin');
        $payment = $this->receipt($this->cardPayment($open(), $this->cardMethod()));
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(4);
        $this->service(PaymentService::class)->approve($payment, 'admin');
        self::assertSame(40.0, now()->diffInDays($service->refresh()->expires_at), 'the ten days left, and thirty');
        self::assertSame(10.0, now()->diffInDays($service->period_ends_at));
    }

    public function testADeletedFrozenServicesCustomerIsToldAsOfARunningOne(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['note' => ''])->getStatusCode());
        self::assertCount(1, $this->said());
    }

    public function testATrafficPrizeIsDrawnAmongCustomersWhoseServiceIsFrozenToo(): void
    {
        $service = $this->service10();
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()->subHours(2)]);
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()->subHours(2)]);
        $this->lotteryOn(['lottery_prize' => 'traffic', 'lottery_traffic_gb' => '5']);
        $this->freeze(['notify' => false]);
        $this->work();
        Carbon::setTestNow('2026-12-01 18:40:00'); // 22:10 in Tehran
        self::assertNotNull($this->service(Lottery::class)->drawIfDue());
        self::assertSame([$this->ali->id], LotteryWinner::query()->pluck('user_id')->all());
        self::assertSame(35 * Traffic::GIGABYTE, $service->refresh()->traffic_limit_bytes);
    }

    public function testAMeteredServiceSaysItIsFrozenAndWhatTopUpItWaitsForBesides(): void
    {
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m', ['meter_off_at' => now()->subDays(2)]);
        FakeProvider::mirror($metered, false);
        $meter = $this->service(Meter::class);
        $need = $meter->resumeNeed($metered);
        $this->freeze(['notify' => false]);
        self::assertSame(['1000', '1000', MeterState::Frozen], [$need, $meter->resumeNeed($metered->refresh()), Meter::stateOf($metered, '0', '0', '0')], 'off for the wallet before the freeze, and after it');
        $this->wallet($this->ali, '50000');
        self::assertSame('0', $meter->resumeNeed($metered->refresh()));
    }

    public function testClosingWhatIsClosedKeepsSinceWhenAndOpeningWhatIsOpenIsNoOpening(): void
    {
        $closed = fn(array $body): array => array_intersect_key($this->decode($this->patchJson($this->url('closed'), $body))['server'], ['sales_closed_at' => 1, 'renewals_closed_at' => 1]);
        $closed(['renewals_closed' => false]);
        self::assertNull($this->server->refresh()->renewals_opened_at, 'nobody waited for it');
        $since = $closed(['sales_closed' => true, 'renewals_closed' => true]);
        Carbon::setTestNow(now()->addMinutes(5));
        self::assertSame($since, $closed(['sales_closed' => true, 'renewals_closed' => true]));
    }

    public function testAPlanSaysItsClosedServerSellsNoneOfItAndTakesMoves(): void
    {
        $this->patchJson($this->url('closed'), ['sales_closed' => true]);
        $plans = $this->decode($this->get('/api/admin/plans'))['plans'];
        self::assertSame([ServerReadiness::SALES_CLOSED], array_column($plans[0]['servers'], 'unsellable_reason'));
        $server = array_column($this->decode($this->get('/api/admin/plans/options'))['servers'], null, 'id')[$this->server->id];
        self::assertSame([ServerReadiness::SALES_CLOSED, null], [$server['unsellable_reason'], $server['move_refusal']]);
    }

    public function testAPanelThatIsNeverReachedIsAskedForOneATurn(): void
    {
        $this->service10();
        $this->service10('ali_2');
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Refused]];
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null) use (&$asked): void {
            $asked[] = $client;
        };
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame(['ali_1'], $asked);
    }

    public function testWhatItsPanelSaidOfTheFreezeBeforeIsNotSaidOfThisOne(): void
    {
        $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        $this->postJson($this->url('unfreeze'));
        // As much as a panel may answer: the column holds 500 characters.
        FakeProvider::$onCall = static fn() => throw new PanelApiException(str_repeat('x', 900), 200, str_repeat('y', 900));
        $failure = (string) $this->work()['last_failure'];
        self::assertStringStartsWith('سرویس ali_1: ', $failure);
        self::assertLessThanOrEqual(500, mb_strlen($failure));

        self::assertNull($this->decode($this->freeze(['notify' => false]))['freeze']['last_failure']);
    }

    public function testWhatIsNotSentOfWhatCustomersAreToldStays(): void
    {
        $this->freeze(['reason' => 'قطعی دیتاسنتر', 'notify' => false]);
        $retold = fn(array $body): array => array_intersect_key($this->decode($this->patchJson($this->url('freeze'), $body))['freeze'], ['reason' => 1, 'notify' => 1]);
        self::assertSame(['reason' => 'هفته بعد', 'notify' => false], $retold(['reason' => 'هفته بعد']));
        self::assertSame(['reason' => 'هفته بعد', 'notify' => true], $retold(['notify' => true]));
        self::assertSame(['reason' => null, 'notify' => true], $retold(['reason' => '']), 'an empty one is none');
    }

    public function testARenewalWhoseAnswerWasLostWhileItIsFrozenIsGivenOnce(): void
    {
        $service = $this->service10();
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->plan);
        $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));
        $this->freeze(['notify' => false]);
        $this->work();

        // Its panel takes the renewal, and is gone before it says so.
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'updateClient') {
                FakeProvider::$onCall = function (): void {
                    FakeProvider::$down = [$this->server->id];
                };
            }
        };
        $this->service(PaymentService::class)->approve($payment, 'admin');
        self::assertNotSame(OrderStatus::Fulfilled, $order->refresh()->status);

        [FakeProvider::$unanswered, FakeProvider::$down, FakeProvider::$onCall] = [[], [], null];
        $this->later(1);
        self::assertSame(200, $this->postJson("/api/admin/orders/{$order->id}/retry")->getStatusCode());
        self::assertSame([OrderStatus::Fulfilled, SubscriptionStatus::Frozen, ['ali_1']], [$order->refresh()->status, $service->refresh()->status, FakeProvider::updatedNames()], 'found on the panel, not sent again');
        self::assertSame([40.0, false], [now()->diffInDays($service->expires_at), $this->client($service)->enabled]);
    }

    public function testARenewalFoundMadeAfterItsServerIsFrozenLeavesItFrozen(): void
    {
        $service = $this->service10();
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->plan);
        $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'updateClient') {
                FakeProvider::$onCall = function (): void {
                    FakeProvider::$down = [$this->server->id];
                };
            }
        };
        $this->service(PaymentService::class)->approve($payment, 'admin');
        self::assertNotSame(OrderStatus::Fulfilled, $order->refresh()->status);

        [FakeProvider::$unanswered, FakeProvider::$down, FakeProvider::$onCall] = [[], [], null];
        $this->server->refresh()->forceFill(['last_error' => null, 'last_checked_at' => null])->save();
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame([SubscriptionStatus::Frozen, true, false], [$service->refresh()->status, $service->frozen_off, $this->client($service)->enabled]);
        $this->later(3);
        self::assertSame(40.0, now()->diffInDays($service->refresh()->expires_at), 'with what it was renewed for');
    }

    public function testATimeExtraPaidBeforeIsGivenOnceAndLeavesTheClientOff(): void
    {
        $this->extrasOnSale();
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(3);

        $this->paidExtra($service, ExtraKind::Time, 7, '5000');
        self::assertSame([17.0, false], [now()->diffInDays($service->expires_at), $this->client($service)->enabled]);
        $this->later(2);
        self::assertSame(17.0, now()->diffInDays($service->refresh()->expires_at));
    }

    public function testAClientThatStaysOnThoughItsPanelTookTheSwitchIsToldToTheOwner(): void
    {
        $service = $this->service10();
        FakeProvider::$onCall = static function (int $server, string $call) use ($service): void {
            if ($call === 'setClientEnabled') {
                FakeProvider::$onCall = static fn() => FakeProvider::mirror($service);
            }
        };
        $this->freeze(['notify' => false]);
        $freeze = $this->work();
        self::assertSame([1, 0], [$freeze['services'], $freeze['off']]);
        self::assertStringContainsString('ali_1', (string) $freeze['last_failure']);
    }

    public function testAClientThatGoesAsItIsSwitchedOffIsFoundGone(): void
    {
        $service = $this->service10();
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'setClientEnabled') {
                FakeProvider::$clients = [];
            }
        };
        $this->freeze(['notify' => false]);
        self::assertSame([0, null], [($freeze = $this->work())['services'], $freeze['last_failure']]);
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status);
    }

    public function testASwitchItsServerNoLongerAsksForIsNotMade(): void
    {
        $service = $this->service10();
        $provisioning = $this->service(ProvisioningService::class);
        $this->freeze(['notify' => false]);
        $provisioning->thaw($service->refresh());
        self::assertSame([SubscriptionStatus::Frozen, []], [$service->refresh()->status, FakeProvider::updatedNames()], 'frozen still');

        $this->postJson($this->url('unfreeze'));
        $provisioning->freeze($service->refresh());
        self::assertSame([], FakeProvider::$enabled, 'let run meanwhile');
    }

    public function testACustomerWhoseFrozenServiceWasMovedIsNotToldThatItRunsAgain(): void
    {
        $service = $this->service10();
        $this->freeze();
        $this->work();
        self::assertCount(1, $this->said());
        $this->service(ProvisioningService::class)->move($service->refresh(), $this->sellingServer('فنلاند'), leavePrevious: false);
        $this->service(ServerFreezesTask::class)->run();
        self::assertSame([null, 1], [$service->refresh()->freeze_told_at, count($this->said())]);
    }

    public function testAMeteredServiceMovedAwayIsMeteredOnThere(): void
    {
        $this->wallet($this->ali, '50000');
        $other = $this->sellingServer('فنلاند');
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        $this->freeze(['notify' => false]);
        $this->work();
        $this->service(ProvisioningService::class)->move($metered->refresh(), $other, leavePrevious: false);
        self::assertSame([SubscriptionStatus::Active, false, true], [$metered->refresh()->status, $metered->meter_panel_off, FakeProvider::$clients[$other->id][$metered->remote_name]->enabled]);
    }

    public function testAServiceMovedOntoAServerDeliveringConfigsTakesItsConfigs(): void
    {
        $service = $this->service10();
        $other = $this->sellingServer('فنلاند');
        $other->forceFill(['meta' => ['delivery' => 'configs'], 'serves_subscriptions' => false])->save();
        FakeProvider::$mintsSubId = false;
        FakeProvider::$configs[$other->id] = ['ali_1' => ['vless://b1c0e3f4-1234-4abc-8def-0123456789ab@fi.example.com:443#FI']];
        $this->freeze(['notify' => false]);
        $this->work();
        $this->service(ProvisioningService::class)->move($service->refresh(), $other, leavePrevious: false);
        self::assertSame([$other->id, FakeProvider::$configs[$other->id]['ali_1']], [$service->refresh()->server_id, $service->configs]);
    }

    public function testAnEndChangedOnItsPanelByHandWhileItIsFrozenIsNotTaken(): void
    {
        $service = $this->service10();
        $waiting = $this->service10('ali_2', ['starts_at' => null, 'expires_at' => null, 'duration_hours' => 30 * 24, 'download_bytes' => 0]);
        $this->freeze(['notify' => false]);
        $this->work();
        // The panel has the end it was last sent, and whatever is made of it there.
        FakeProvider::mirror((clone $service)->forceFill(['expires_at' => now()->addDay()]), false);
        FakeProvider::mirror((clone $waiting)->forceFill(['duration_hours' => 24]), false);
        $this->later(3);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, now()->addDays(10)->toDateTimeString());
        self::assertSame([SubscriptionStatus::Active, 30 * 24, 30 * 86400], [$waiting->refresh()->status, $waiting->duration_hours, $this->client($waiting)->expiry->pendingSeconds()]);
    }

    public function testAMeteredClientThatStaysOffOrIsGoneDoesNotRunAgain(): void
    {
        $this->wallet($this->ali, '50000');
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        $this->freeze(['notify' => false]);
        $this->work();
        $this->postJson($this->url('unfreeze'));
        // Its panel takes the switch, and has it off all the same.
        FakeProvider::$onCall = static function (int $server, string $call) use ($metered): void {
            if (in_array($call, ['setClientEnabled', 'updateClient'], true)) {
                FakeProvider::$onCall = static fn() => FakeProvider::mirror($metered, false);
            }
        };
        self::assertStringContainsString('ali_m', (string) $this->work()['last_failure']);
        self::assertSame(SubscriptionStatus::Frozen, $metered->refresh()->status);

        // And the next time it is gone.
        Carbon::setTestNow(now()->addMinutes(10));
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if (in_array($call, ['setClientEnabled', 'updateClient'], true)) {
                FakeProvider::$onCall = static function (): void {
                    FakeProvider::$clients = [];
                };
            }
        };
        $this->work();
        self::assertSame(SubscriptionStatus::Deleted, $metered->refresh()->status);
    }

    public function testAServiceOnItsWayToAnotherServerIsNotFrozen(): void
    {
        $service = $this->service10();
        $moving = static fn(?string $moving): int => Subscription::query()->whereKey($service->id)->toBase()->update(['moving' => $moving]);
        $moving('under way');
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame([SubscriptionStatus::Active->value, null], array_values((array) Subscription::query()->toBase()->first(['status', 'frozen_at'])));

        $moving(null);
        $this->work();
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status, 'the move given up, it is frozen with the rest');
    }

    public function testNothingIsFrozenOnceItsServerWasLetRunMeanwhile(): void
    {
        $service = $this->service10();
        // The owner lets the server run again between a turn's read of its services and its mark on them.
        $this->asWritten('status', fn(): int => Server::query()->toBase()->update(['frozen_at' => null]));
        $this->freeze(['notify' => false]);
        self::assertSame([SubscriptionStatus::Active, null], [$service->refresh()->status, $service->frozen_at]);
    }

    public function testEveryServiceStandsStillAtOnceHoweverMany(): void
    {
        $row = $this->service10()->getAttributes();
        unset($row['id']);
        foreach (array_chunk(range(2, 501), 20) as $names) {
            Subscription::query()->toBase()->insert(array_map(static fn(int $i): array => ['remote_name' => "ali_{$i}", 'subscription_url' => null] + $row, $names));
        }

        $this->freeze(['notify' => false]);
        self::assertSame([501, 0], [Subscription::query()->where('status', SubscriptionStatus::Frozen->value)->count(), Subscription::active()->count()]);
    }

    public function testACustomerWhoseServiceEndedMeanwhileIsNotToldThatItRuns(): void
    {
        $service = $this->service10();
        $this->freeze();
        $this->clientUsed($service, (int) $service->traffic_limit_bytes);
        $this->work();
        $this->postJson($this->url('unfreeze'));
        $this->work();
        self::assertSame([SubscriptionStatus::Expired, null], [$service->refresh()->status, $service->freeze_told_at]);
        self::assertCount(1, $this->said(), 'told that it stopped, and no more');
    }

    public function testAClockThatStartedBeforeItsPanelHadItOffLosesNothingElse(): void
    {
        $service = $this->service10('ali_1', ['starts_at' => null, 'expires_at' => null, 'duration_hours' => 30 * 24, 'download_bytes' => 0]);
        FakeProvider::$down = [$this->server->id];
        $this->freeze(['notify' => false]);
        $this->work();

        // Its customer first connected an hour after the freeze, while its panel was still out of reach.
        $started = now()->addHour();
        Carbon::setTestNow(now()->addHours(2));
        $this->get($this->url('freeze'));
        $this->loginAsAdmin();
        FakeProvider::$down = [];
        FakeProvider::mirror((clone $service)->forceFill(['starts_at' => $started, 'expires_at' => $started->copy()->addDays(30)]));
        Carbon::setTestNow(now()->addMinutes(10));
        $this->work();
        self::assertSame([SubscriptionStatus::Frozen, true], [$service->refresh()->status, $service->frozen_off]);

        $this->later(5);
        self::assertSame(now()->addDays(30)->toDateTimeString(), $service->refresh()->expires_at?->toDateTimeString(), 'its clock has stood still since it started');
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, now()->addDays(30)->toDateTimeString());
    }

    public function testSinceWhenItIsFrozenIsItsServersWhateverIsChangedOfItMeanwhile(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(3);
        self::assertSame(200, $this->postJson("/api/admin/subscriptions/{$service->id}/extend", ['days' => 5])->getStatusCode());

        self::assertSame('2026-12-01T12:00:00+00:00', $this->decode($this->get("/api/admin/subscriptions/{$service->id}"))['subscription']['frozen']['at']);
    }

    public function testAnEndedServiceOfAFrozenServerWaitsToBeRenewedBeforeItIsRemoved(): void
    {
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 24]);
        $ended = $this->service10('ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subHours(20)]);
        $this->freeze(['notify' => false]);

        $this->later(3);
        $this->service(CleanupServicesTask::class)->run();
        self::assertNull($this->service(ServiceCleanup::class)->removesAt($ended->refresh()), 'nobody loses what they could not renew');

        // Let run again: a day from then.
        $this->postJson($this->url('unfreeze'));
        self::assertSame('2026-12-05 12:00:00', $this->service(ServiceCleanup::class)->removesAt($ended->refresh())?->toDateTimeString());
        Carbon::setTestNow(now()->addHours(23));
        $this->service(CleanupServicesTask::class)->run();
        self::assertTrue(Subscription::query()->whereKey($ended->id)->exists());
        Carbon::setTestNow(now()->addHours(2));
        $this->service(CleanupServicesTask::class)->run();
        self::assertFalse(Subscription::query()->whereKey($ended->id)->exists());
    }

    public function testWhoeverCountsACustomersServicesCountsTheFrozenOnesToo(): void
    {
        $service = $this->service10();
        $other = $this->sellingServer('فنلاند');
        $counted = fn(): array => [
            array_map(static fn(array $server): array => [$server['counts']['active_subscriptions'], $server['counts']['shop_active_subscriptions']], $this->decode($this->get('/api/admin/servers'))['servers']),
            $this->ali->shop()->refresh()->stats()['active'],
            $this->service(DailyReport::class)->figures(now())->activeServices,
            $this->service(UserManagement::class)->card($this->ali, $this->ali),
            CustomerServices::running($this->ali->id)->pluck('id')->all(),
            [Audience::of(Audience::INACTIVE)?->size()['total'], Audience::of(Audience::SERVER, $this->server->id)?->size()['total'], Audience::sizes(Audience::SERVER, [$this->server->id]), Audience::servers()->modelKeys()],
            $this->decode($this->get('/api/admin/mass-grants'))['audience']['all'],
            $this->decode($this->postJson($this->url('migrations/preview'), ['target_server_id' => $other->id]))['services'],
        ];
        $before = $counted();
        self::assertSame([1, 1, [$service->id], [0, 1, [$this->server->id => 1], [$this->server->id]], ['running' => 1, 'unstarted' => 0], 1], [$before[1], $before[2], $before[4], $before[5], $before[6], $before[7]]);

        $this->freeze(['notify' => false]);
        $this->work();
        self::assertSame($before, $counted());
    }

    public function testAGiftForEveryoneReachesAFrozenServiceAndLeavesItOff(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(2);

        $gift = $this->decode($this->postJson('/api/admin/mass-grants', ['days' => 3, 'traffic_gb' => 5, 'audience' => 'all']))['grant'];
        $gift = $this->decode($this->postJson("/api/admin/mass-grants/{$gift['id']}/run"))['grant'];
        self::assertSame([1, 0, 0], [$gift['granted'], $gift['skipped'], $gift['failed']]);
        self::assertSame([SubscriptionStatus::Frozen, now()->addDays(13)->toDateTimeString(), 35 * Traffic::GIGABYTE], [$service->refresh()->status, $service->expires_at?->toDateTimeString(), $service->traffic_limit_bytes]);
        self::assertFalse($this->client($service)->enabled);
    }

    public function testAPrizeGoesOnARunningServiceBeforeAFrozenOne(): void
    {
        $running = $this->subscription($this->ali, $this->plan, $this->sellingServer('فنلاند'), 'ali_1', ['expires_at' => now()->addDays(10)]);
        $frozen = $this->service10('ali_2');
        $this->freeze(['notify' => false]);
        $this->work();

        $rewards = $this->service(Rewards::class);
        self::assertSame($running->id, $rewards->serviceFor($this->ali, Reward::days(3))?->id, 'the newer one is frozen');
        $running->delete();
        self::assertSame($frozen->id, $rewards->serviceFor($this->ali, Reward::days(3))?->id, 'none other: it gets it while it waits');
        self::assertSame(10, GiftPromises::daysLeft($frozen->refresh()), 'and what is left of it counts');
    }

    public function testAServerWhoseConnectorIsGoneIsNotFrozenAndSaysWhatAFrozenOneWaitsFor(): void
    {
        $this->service10();
        $this->freeze(['notify' => false]);
        $this->server->forceFill(['driver' => 'gone'])->save();
        $freeze = $this->work();
        self::assertSame([ServerReadiness::NO_CONNECTOR, ServerReadiness::NO_CONNECTOR, false], [$freeze['refusal'], $freeze['waiting_reason'], $freeze['working']]);

        $this->postJson($this->url('unfreeze'));
        $this->assertRefusedUnder('status', ServerReadiness::NO_CONNECTOR, $this->freeze());
    }

    public function testAFormOfTheServerLeftOpenMayStillBeSaved(): void
    {
        $opened = fn(): string => $this->decode($this->get("/api/admin/servers/{$this->server->id}"))['server']['updated_at'];
        $before = $opened();
        Carbon::setTestNow(now()->addMinute());
        $this->freeze(['notify' => false]);
        $this->postJson($this->url('unfreeze'));
        $this->patchJson($this->url('closed'), ['sales_closed' => true]);
        self::assertSame($before, $opened(), 'none of it is the form\'s (OpenedRow)');
    }

    public function testAFreeTestStoppedWithItsServerIsListedSo(): void
    {
        $test = $this->service10('test_ali_1', ['plan_id' => null, 'is_test' => true]);
        TestAccount::query()->create(['user_id' => $this->ali->id, 'server_id' => $this->server->id, 'subscription_id' => $test->id, 'traffic_bytes' => 1, 'duration_hours' => 24, 'on_hold' => false, 'issued_at' => now()]);
        $this->freeze(['notify' => false]);

        $listed = fn(string $state): array => array_column($this->decode($this->get("/api/admin/tests?status={$state}"))['tests'], 'state');
        self::assertSame([['frozen'], []], [$listed('frozen'), $listed('running')]);
    }

    public function testAFrozenFreeTestIsNotSaidToBeRenewedLater(): void
    {
        $test = $this->service10('ali_t', ['is_test' => true, 'plan_id' => null]);
        $this->freeze(['notify' => false]);
        self::assertSame(RenewalRefusal::NotRenewable, $this->service(CustomerRenewal::class)->refusal($test->refresh()));
    }

    public function testARefundedAutomaticRenewalIsNotMadeAgainForTheFreeze(): void
    {
        $service = $this->service10('ali_1', ['auto_renew' => true, 'starts_at' => now()->subDays(28), 'expires_at' => now()->addDays(2)]);
        $this->wallet($this->ali, '1000000');
        $this->service(AutoRenewTask::class)->run();
        $order = Order::query()->sole();
        Carbon::setTestNow(now()->addHours(2));
        $this->service(PaymentActions::class)->refund(Payment::query()->where('order_id', $order->id)->firstOrFail(), $this->panelActor(), null);
        $balance = $this->ali->balance();

        $this->standStill(5);
        self::assertSame('2026-12-08 12:00:00', $service->refresh()->expires_at?->toDateTimeString());
        $this->service(AutoRenewTask::class)->run();
        self::assertSame([1, $balance], [Order::query()->count(), $this->ali->balance()], 'the same deadline still, five days later: renewed once');
    }

    public function testAWalletThatIsShortIsToldOfOnceHoweverLongTheServiceStood(): void
    {
        $service = $this->service10('ali_1', ['auto_renew' => true, 'starts_at' => now()->subDays(28), 'expires_at' => now()->addDays(2)]);
        $this->service(AutoRenewTask::class)->run();
        $told = $service->refresh()->renewal_notified_at;
        self::assertNotNull($told);

        Carbon::setTestNow(now()->addHours(2));
        $this->standStill(5);
        $this->service(AutoRenewTask::class)->run();
        self::assertEquals($told, $service->refresh()->renewal_notified_at);
    }

    public function testAPeriodBegunInTwoTriesAroundAFreezeStartsItsTrafficOnce(): void
    {
        $gigabyte = Traffic::GIGABYTE;
        $service = $this->service10('ali_1', ['traffic_limit_bytes' => 60 * $gigabyte, 'expires_at' => now()->addDays(30), 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 30 * $gigabyte]);
        // The panel empties its counters, and refuses the rest.
        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        $this->service(NextPeriodTask::class)->run();
        FakeProvider::$refusing = [];
        $this->clientUsed($service, 12 * $gigabyte);

        $this->standStill(5);
        Carbon::setTestNow(now()->addMinutes(10));
        $this->service(NextPeriodTask::class)->run();
        self::assertSame([['ali_1'], 18 * $gigabyte, null], [FakeProvider::$trafficReset, $service->refresh()->remainingBytes(), $service->period_ends_at], 'what it used since counts');
    }

    public function testAClientOnAgainOnItsPanelMeanwhileIsSwitchedOffAnew(): void
    {
        [$on, $off, $gone] = [$this->service10(), $this->service10('ali_2'), $this->service10('ali_3')];
        $this->freeze(['notify' => false]);
        $this->work();
        self::assertCount(3, FakeProvider::$enabled);

        // Its panel is put back from a backup of its own.
        Carbon::setTestNow(now()->addHour());
        FakeProvider::$enabled = [];
        FakeProvider::mirror($on);
        $this->clientUsed($on, 25 * Traffic::GIGABYTE);
        unset(FakeProvider::$clients[$this->server->id]['ali_3']);
        $this->service(SyncSubscriptionsTask::class)->run();
        self::assertSame([false, true, true], [$on->refresh()->frozen_off, $off->refresh()->frozen_off, $gone->refresh()->frozen_off]);
        self::assertSame(SubscriptionStatus::Frozen, $gone->status, 'a list says nothing of a client it does not show');

        $this->service(ServerFreezesTask::class)->run();
        self::assertSame([[['name' => 'ali_1', 'enabled' => false]], false, true], [FakeProvider::$enabled, $this->client($on)->enabled, $on->refresh()->frozen_off]);
        self::assertSame(25 * Traffic::GIGABYTE, $on->usedBytes(), 'what it used meanwhile counts');
    }

    public function testAPanelThatListsNoClientsIsNotAskedAboutEachOfThoseStopped(): void
    {
        $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        FakeProvider::$lists = false;
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$asked): void {
            $asked[] = $call;
        };
        $this->service(SyncSubscriptionsTask::class)->run();
        self::assertNotContains('findClient', $asked);
        self::assertNull($this->server->refresh()->last_error);
    }

    public function testAClientThatStaysOffThoughItsPanelTookItsEndDoesNotRunAgain(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(2);
        $this->postJson($this->url('unfreeze'));
        FakeProvider::$staysOff = true;
        self::assertStringContainsString('ali_1', (string) $this->work()['last_failure']);
        self::assertSame([SubscriptionStatus::Frozen, 10.0], [$service->refresh()->status, now()->diffInDays($service->expires_at)], 'and loses nothing meanwhile');

        FakeProvider::$staysOff = false;
        Carbon::setTestNow(now()->addMinutes(10));
        $end = now()->addDays(10)->toDateTimeString();
        $this->work();
        $this->assertRuns($service, $end);
    }

    /** What the panel says off of may be no switch: a quota used, or a word of its own for one that waits. */
    public function testOneUsedUpOrWaitingForItsFirstConnectionRunsAgainThoughItsPanelSaysOff(): void
    {
        $used = $this->service10('ali_1');
        $waiting = $this->service10('ali_2', ['starts_at' => null, 'expires_at' => null, 'download_bytes' => 0]);
        $this->clientUsed($used, $used->traffic_limit_bytes);
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(2);
        $this->postJson($this->url('unfreeze'));
        FakeProvider::$staysOff = true;
        self::assertNull($this->work()['last_failure']);
        self::assertSame([false, SubscriptionStatus::Active], [$used->refresh()->isFrozen(), $waiting->refresh()->status]);
    }

    /** Called on by its panel still: its quota or its end is what keeps it off, and switching changes nothing. */
    public function testAClientUsedUpOrEndedIsNotSwitchedOffAtEverySync(): void
    {
        [$used, $ended] = [$this->service10('ali_1'), $this->service10('ali_2')];
        $this->freeze(['notify' => false]);
        $this->work();
        $this->clientUsed($used, $used->traffic_limit_bytes);
        $this->later(11);
        foreach ([$used, $ended] as $service) {
            $client = $this->client($service);
            FakeProvider::put($this->server, new ClientInfo(name: $client->name, enabled: true, downloadBytes: $client->downloadBytes, totalBytes: $client->totalBytes, expiry: $client->expiry, subscriptionUrl: $client->subscriptionUrl, ipLimit: $client->ipLimit));
        }
        FakeProvider::$enabled = [];
        for ($i = 0; $i < 3; $i++) {
            $this->service(SyncSubscriptionsTask::class)->run();
            $this->service(ServerFreezesTask::class)->run();
            Carbon::setTestNow(now()->addMinutes(15));
        }
        self::assertSame([], FakeProvider::$enabled);
        self::assertSame([true, true], [$used->refresh()->frozen_off, $ended->refresh()->frozen_off]);
    }

    public function testAServiceAskedForByAClockThatWasSetBackSinceIsAskedForAgain(): void
    {
        $service = $this->service10();
        $this->freeze(['notify' => false]);
        Subscription::query()->toBase()->update(['freeze_tried_at' => now()->addYear()]);
        $this->work();
        self::assertTrue($service->refresh()->frozen_off);
    }

    public function testAnEndPastTheLastDayTheShopKeepsIsThatDay(): void
    {
        $service = $this->service10('ali_1', ['expires_at' => LocalTime::last()->subDay()]);
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later(3);
        $this->postJson($this->url('unfreeze'));
        $this->work();
        $this->assertRuns($service, LocalTime::last()->toDateTimeString());
    }

    /**
     * A running service with ten days and 10 of its 30 GB left, its client on the panel.
     *
     * @param array<string, mixed> $overrides
     */
    private function service10(string $name = 'ali_1', array $overrides = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name, $overrides + ['starts_at' => now()->subDays(20), 'expires_at' => now()->addDays(10), 'download_bytes' => self::USED]));
    }

    private function url(string $action): string
    {
        return "/api/admin/servers/{$this->server->id}/{$action}";
    }

    /** @param array<string, mixed> $body */
    private function freeze(array $body = []): ResponseInterface
    {
        return $this->postJson($this->url('freeze'), $body);
    }

    /** @return array<string, mixed> The freeze after one turn of an open page. */
    private function work(): array
    {
        return $this->decode($this->postJson($this->url('freeze/run')))['freeze'];
    }

    /** `$days` go by, past the admin's session. */
    private function later(int $days): void
    {
        Carbon::setTestNow(now()->addDays($days));
        self::assertSame(401, $this->get($this->url('freeze'))->getStatusCode());
        $this->loginAsAdmin();
    }

    /** The server's services stopped for `$days`, and let run again. */
    private function standStill(int $days): void
    {
        $this->freeze(['notify' => false]);
        $this->work();
        $this->later($days);
        $this->postJson($this->url('unfreeze'));
        $this->work();
    }

    private function client(Subscription $service): ClientInfo
    {
        return FakeProvider::$clients[$service->server_id][$service->remote_name] ?? self::fail("No client {$service->remote_name} on the panel.");
    }

    /** The service runs, on its panel too, until `$end` there and here. */
    private function assertRuns(Subscription $service, string $end): void
    {
        $service->refresh();
        self::assertSame([SubscriptionStatus::Active, null, $end], [$service->status, $service->frozen_at, $service->expires_at?->toDateTimeString()]);
        $client = $this->client($service);
        self::assertTrue($client->enabled);
        self::assertSame($end, $client->expiry->deadline()?->format('Y-m-d H:i:s'));
    }

    /** @return list<string> What the bot wrote to the customer, in order. */
    private function said(): array
    {
        return $this->telegram()->sentTo(1001);
    }

    /** `$meanwhile` runs once, as the next write of a service that sets `$column` first is about to: another request at that moment. */
    private function asWritten(string $column, \Closure $meanwhile): void
    {
        $grammar = $this->db()->getQueryGrammar();
        $sql = 'update ' . $grammar->wrapTable('subscriptions') . ' set ' . $grammar->wrap($column) . ' = ';
        $done = false;
        $this->db()->beforeExecuting(static function (string $query) use ($sql, $meanwhile, &$done): void {
            if (!$done && str_starts_with($query, $sql)) {
                $done = true;
                $meanwhile();
            }
        });
    }
}
