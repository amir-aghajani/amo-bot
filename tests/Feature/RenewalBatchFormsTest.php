<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\TakeBacks;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;

/**
 * The page forms of the renewal's questions (CustomerRenewal::aheadFor(), replacesFor(), planChanges(), plansFor() with
 * what each replaces, window() with it) answer for each service exactly what the single forms answer for it alone —
 * waiting for its first connection, renewed ahead, after a reset of its time, ended, a free test, without a plan, on a
 * panel that sells packages, in an agent's shop whose traffic only the renewals ahead cover — in a few queries for the
 * whole page.
 */
final class RenewalBatchFormsTest extends BotTestCase
{
    private User $ali;
    private Server $server;
    /** 120,000 Toman for 30 days and 30 GB, on the first inbound. */
    private Plan $month;
    /** 60,000 Toman for 15 days and 15 GB, on the first inbound too. */
    private Plan $half;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $first = $this->server->inbounds()->sole()->id;
        $this->month = $this->plan(['name' => 'یک‌ماهه']);
        $this->planEntry($this->month, $this->server, [$first]);
        $this->half = $this->plan(['name' => 'پانزده‌روزه', 'price' => '60000.00', 'duration_hours' => 360, 'traffic_gb' => 15]);
        $this->planEntry($this->half, $this->server, [$first]);
        // On another inbound: no plan to switch onto for the others.
        $other = $this->plan(['name' => 'دیگر']);
        $this->planEntry($other, $this->server, [$this->inbound($this->server, '2')->id]);
        // Read by the window's traffic share, which leaves the traffic ahead out.
        $this->botSettings('renewal', ['renew_window_percent' => 20]);
    }

    public function testThePageFormsAnswerAsTheSingleFormsForEveryService(): void
    {
        $renewed = $this->newService('ali_1', $this->month);
        $ahead = $this->renewOn($renewed, $this->month);
        $waiting = $this->newService('ali_2', $this->month, ['starts_at' => null, 'expires_at' => null]);
        $waitingAhead = $this->renewOn($waiting, $this->half);
        $reset = $this->newService('ali_3', $this->half, ['starts_at' => null, 'expires_at' => null]);
        $this->renewOn($reset, $this->month, RenewalMethod::ResetTime);
        $afterReset = $this->renewOn($reset, $this->half);
        $plain = $this->newService('ali_4', $this->month, ['download_bytes' => 27 * 1024 ** 3]);
        $ended = $this->newService('ali_5', $this->month, ['expires_at' => now()->subDay(), 'status' => SubscriptionStatus::Expired]);
        $test = $this->newService('ali_6', $this->month, ['is_test' => true]);
        $claimed = $this->claimedSubscription($this->ali, $this->server, 'ali_link');
        // Its own plan taken out of renewals: another to pick.
        $offRenewal = $this->plan(['name' => 'فقط خرید', 'for_renewal' => false]);
        $this->planEntry($offRenewal, $this->server, [$this->server->inbounds()->oldest('id')->firstOrFail()->id]);
        $picks = $this->newService('ali_7', $offRenewal);
        // Alone on its inbound: its own plan is all there is.
        $alone = $this->newService('ali_8', Plan::query()->where('name', 'دیگر')->sole());

        $page = $this->page();
        $renewals = $this->service(CustomerRenewal::class);
        $aheadFor = CustomerRenewal::aheadFor($page);
        $replaces = $renewals->replacesFor($page);
        $changes = $renewals->planChanges($page, $replaces);
        $plans = $renewals->plansFor($page, $replaces);

        self::assertSame($page->modelKeys(), array_keys($replaces), 'every service, in the page\'s order');
        foreach ($page as $service) {
            $single = Subscription::query()->with(['plan', 'server', 'user'])->findOrFail($service->id);
            $this->assertSameAnswers($renewals, $single, $aheadFor[$service->id], $replaces[$service->id], $changes[$service->id], $plans[$service->id]);
            self::assertSame($renewals->planChange($single), $renewals->planChanges([$single])[$single->id], "{$single->remote_name}: a page of one");
        }
        self::assertSame([
            $renewed->id => [$ahead->id],
            $waiting->id => [$waitingAhead->id],
            $reset->id => [$afterReset->id],
            $plain->id => [],
            $ended->id => [],
            $test->id => [],
            $claimed->id => [],
            $picks->id => [],
            $alone->id => [],
        ], array_map(static fn(RenewalReplaces $replaced): array => $replaced->ids(), $replaces), 'ahead of each: a renewal queued, bought while waiting, after the reset of its time — none for the others');
        self::assertSame([
            $renewed->id => true,
            $waiting->id => true,
            $reset->id => true,
            $plain->id => true,
            $ended->id => true,
            $test->id => false,
            $claimed->id => false,
            $picks->id => true,
            $alone->id => false,
        ], $changes, 'onto the other plan of its inbound — none alone on its own, never a test, nor a service without a plan');
        self::assertNull($plans[$picks->id]);

        $this->botSettings('renewal', ['renewal_plan_change' => false]);
        self::assertSame([], array_filter($renewals->planChanges($this->page())), 'plans may not change: none');
    }

    public function testAPageOfManyServicesTakesNoMoreQueriesThanAPageOfTwo(): void
    {
        $queries = function (): int {
            $page = $this->page();
            $renewals = $this->service(CustomerRenewal::class);
            $this->db()->flushQueryLog();
            $this->db()->enableQueryLog();
            CustomerRenewal::aheadFor($page);
            $replaces = $renewals->replacesFor($page);
            $renewals->planChanges($page, $replaces);
            $renewals->plansFor($page, $replaces);
            foreach ($page as $service) {
                $renewals->window($service, $replaces[$service->id]);
            }
            $this->db()->disableQueryLog();

            return count($this->db()->getQueryLog());
        };
        foreach ([1, 2] as $n) {
            $this->renewOn($this->newService("ali_{$n}", $this->month), $this->half);
        }
        $ofTwo = $queries();
        foreach ([3, 4, 5, 6] as $n) {
            $this->renewOn($this->newService("ali_{$n}", $this->month), $this->half);
        }

        self::assertGreaterThan(0, $ofTwo);
        self::assertLessThanOrEqual($ofTwo, $queries());
    }

    public function testEachServiceIsJudgedByItsOwnPlansEntryOnItsOwnServer(): void
    {
        $paris = $this->sellingServer('Paris');
        $pinned = $this->inbound($paris, '2');
        // Sold on Berlin's first inbound and on Paris's first; on Paris's first a plan of the same inbound is sold too.
        $wide = $this->plan(['name' => 'دو سرور']);
        $this->planEntry($wide, $this->server, [$this->server->inbounds()->oldest('id')->firstOrFail()->id]);
        $this->planEntry($wide, $paris, [$paris->inbounds()->oldest('id')->firstOrFail()->id]);
        $sameInParis = $this->plan(['name' => 'پاریس']);
        $this->planEntry($sameInParis, $paris, [$paris->inbounds()->oldest('id')->firstOrFail()->id]);
        $otherInParis = $this->plan(['name' => 'پاریس دیگر']);
        $this->planEntry($otherInParis, $paris, [$pinned->id]);
        // The same plan on both servers in one page: each service by the entry on its own.
        $inBerlin = $this->newService('ali_berlin', $wide);
        $inParis = $this->mirrored($this->subscription($this->ali, $wide, $paris, 'ali_paris'));

        $renewals = $this->service(CustomerRenewal::class);
        $page = $this->page();

        self::assertSame([$inBerlin->id => true, $inParis->id => true], $renewals->planChanges($page), "each by its plan's entry on its own server");
        self::assertSame([$wide->id, $sameInParis->id], $renewals->choices($page->firstWhere('id', $inParis->id) ?? self::fail('No service.'))->modelKeys());
    }

    public function testAPackageServersServicesReplaceNothingInAPageEither(): void
    {
        $service = $this->newService('ali_1', $this->month, ['starts_at' => null, 'expires_at' => null]);
        $first = $this->renewOn($service, $this->month);
        $renewals = $this->service(CustomerRenewal::class);
        self::assertSame([$service->id => [$first->id]], array_map(static fn(RenewalReplaces $replaced): array => $replaced->ids(), $renewals->replacesFor($this->page())));

        $this->service(ProviderRegistry::class)->register(new FakePackageDriver());
        $this->server->forceFill(['driver' => FakePackageDriver::KEY])->save();

        try {
            $page = $this->page();
            self::assertSame([$service->id => []], array_map(static fn(RenewalReplaces $replaced): array => $replaced->ids(), $renewals->replacesFor($page)), 'the panel queues a package itself');
            self::assertSame([$first->id], CustomerRenewal::aheadFor($page)[$service->id]->modelKeys(), 'the row still says what the shop delivered');
            self::assertSame($renewals->planChange($page->firstOrFail()), $renewals->planChanges($page)[$service->id]);
        } finally {
            $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);
        }
    }

    public function testInAnAgentsShopOnlyTheRenewalsAheadOfAServiceCoverAnotherPlanForIt(): void
    {
        $bot = $this->agentBot(traffic: 60);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $plan = $this->plan(['traffic_gb' => 30], $this->server);
            $this->plan(['name' => 'کوتاه', 'duration_hours' => 360, 'traffic_gb' => 15, 'price' => '60000.00'], $this->server);
            $renewed = $this->buy($reza, $plan, $this->server)->subscription ?? self::fail('No service delivered.');
            $renewed->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours(720)])->save();
            $this->mirrored($renewed);
            $this->renewOn($renewed, $plan);
            self::assertSame(0, $bot->trafficBalance(), 'nothing left in the pool');
            $bare = $this->mirrored($this->subscription($reza, $plan, $this->server, 'reza_2'));

            $page = $this->page();
            $renewals = $this->service(CustomerRenewal::class);
            $replaces = $renewals->replacesFor($page);
            // As the website's page asks: what each renewal gives back worked out once, for both.
            $freed = [];
            $plans = $renewals->plansFor($page, $replaces, $freed);
            self::assertSame([$renewed->id => Traffic::bytesOfGb(30), $bare->id => 0], $freed, 'what the renewal ahead gives back, kept for the second ask');
            $changes = $renewals->planChanges($page, $replaces, $freed);
            $nothing = [$renewed->id => 0];
            self::assertSame([$renewed->id => false, $bare->id => false], $renewals->planChanges($page, $replaces, $nothing), 'what the first ask kept is what the second counts');
            self::assertSame([$renewed->id => true, $bare->id => false], $changes, 'the 30 GB the renewal ahead gives back cover the short plan; nothing covers it for the other');
            self::assertSame([$renewed->id => $plan->id, $bare->id => null], array_map(static fn(?Plan $own): ?int => $own?->id, $plans), 'its own plan too, by the same 30 GB');
            foreach ($page as $service) {
                self::assertSame($renewals->planChange($service), $changes[$service->id]);
                self::assertSame($renewals->planFor($service)?->id, $plans[$service->id]?->id);
            }
        });
    }

    /**
     * Taking the renewals ahead off a service works out the same from the orders its page read (RenewalReplaces::
     * standing()) as reading the orders after each: the row it leaves, what it hands on — to a renewal after it from
     * before renewals were queued, still standing —, what each gives back; and what is handed on is a copy's, the orders
     * read left as they were, so asking again answers the same.
     */
    public function testTakingTheRenewalsAheadOffFromThePagesReadIsAsReadingThem(): void
    {
        $service = $this->newService('ali_1', $this->month);
        $first = $this->renewOn($service, $this->month);
        $first->forceFill(['gave_plan' => true])->save();
        $after = Order::query()->create([
            'user_id' => $this->ali->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Fulfilled, 'plan_id' => $this->half->id, 'subscription_id' => $service->id,
            'amount' => '60000.00', 'renewal_method' => RenewalMethod::Extend, 'given_hours' => 360, 'given_bytes' => 15 * 1024 ** 3, 'fulfilled_at' => now()->addMinute(),
        ]);
        $page = $this->page();
        $replaces = $this->service(CustomerRenewal::class)->replacesFor($page)[$service->id];
        self::assertSame([[$first->id], [$first->id, $after->id]], [$replaces->ids(), $replaces->standing()?->modelKeys()], 'the first ahead; the one after it standing, not queued');
        $row = $page->firstOrFail();

        $read = TakeBacks::dropped($row, new Collection($replaces->orders));
        $found = TakeBacks::dropped($row, new Collection($replaces->orders), $replaces->standing());

        $shape = static fn(array $dropped): array => [$dropped[0]->getAttributes(), $dropped[1], array_map(static fn(Order $handed): array => [$handed->id, $handed->getDirty()], $dropped[2]), $dropped[3]];
        self::assertSame($shape($read), $shape($found));
        self::assertSame([[$after->id, ['gave_plan' => true]]], $shape($found)[2], 'the plan it gave handed on to the renewal after it');
        self::assertFalse(($replaces->standing()?->firstWhere('id', $after->id) ?? self::fail('Not read.'))->isDirty(), 'the order read untouched');
        self::assertSame($shape($found), $shape(TakeBacks::dropped($row, new Collection($replaces->orders), $replaces->standing())), 'asked again, the same');
        $takeBacks = $this->service(TakeBacks::class);
        self::assertSame($takeBacks->freed($row), $takeBacks->freed($row, new Collection($replaces->orders), $replaces->standing()));
    }

    /**
     * What the single forms answer for `$service` alone is what its page answered.
     *
     * @param Collection<int, Order> $ahead
     */
    private function assertSameAnswers(CustomerRenewal $renewals, Subscription $service, Collection $ahead, RenewalReplaces $replaces, bool $change, ?Plan $plan): void
    {
        $name = $service->remote_name;
        self::assertSame(CustomerRenewal::ahead($service)->modelKeys(), $ahead->modelKeys(), "{$name}: ahead");
        $single = $renewals->replaces($service);
        self::assertSame([$single->ids(), $single->hours, $single->takenBytes(), $single->fingerprint], [$replaces->ids(), $replaces->hours, $replaces->takenBytes(), $replaces->fingerprint], "{$name}: replaces");
        $takeBacks = $this->service(TakeBacks::class);
        self::assertSame($takeBacks->freed($service), $takeBacks->freed($service, new Collection($replaces->orders), $replaces->standing()), "{$name}: what its renewals ahead give back, from the page's read");
        self::assertSame($renewals->planChange($service), $change, "{$name}: plan change");
        self::assertSame($renewals->planFor($service)?->id, $plan?->id, "{$name}: its own plan");
        self::assertEquals($renewals->window($service), $renewals->window($service, $replaces), "{$name}: window");
    }

    /** @return Collection<int, Subscription> The shop's services as a page reads them. */
    private function page(): Collection
    {
        return Subscription::query()->with(['plan', 'server', 'user'])->oldest('id')->get();
    }

    private function renewOn(Subscription $service, Plan $plan, RenewalMethod $method = RenewalMethod::Extend): Order
    {
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openRenewal($service->user, $service, $plan, $method, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    /** @param array<string, mixed> $state */
    private function newService(string $name, Plan $plan, array $state = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $plan, $this->server, $name, $state));
    }
}
