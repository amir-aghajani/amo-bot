<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Database\Lease;
use App\Modules\Accounts\Http\RecentSignInMiddleware;
use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * «🗑 حذف سرویس»: a customer deletes a service the wallet pays as it is used themselves — the website and the mini app
 * through the Store API's `POST /subscriptions/{id}/delete`, the bot through the same rule (SubscriptionActions::
 * deleteOwn()): what it used since its last reading is read from its panel and charged first, then its client goes off
 * the panel and the service off the shop; the report group hears it as the customer's own; nothing is sent to them. Any
 * other service is support's to delete; one with an order not finished with stays, as does one whose panel does not
 * answer (metered still). A recent sign-in is asked, and deletes are counted per customer.
 */
final class CustomerDeleteTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->reportGroup();
        $this->website = $this->website();
        $this->ali = $this->wallet($this->customer(['telegram_id' => 1001, 'username' => 'ali']), '50000');
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testWhatItUsedLastIsChargedThenItIsGone(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        // Two GB used on its panel since its last reading.
        FakeProvider::put($this->server, new ClientInfo('ali_m', true, downloadBytes: 2 * Traffic::GIGABYTE, subscriptionUrl: 'https://fake.test/sub/ali_m'));
        // A charge this month of a metered service of theirs deleted before: not gathered yet.
        $earlier = (new UsageCharge())->forceFill(['bot_id' => 1, 'user_id' => $this->ali->id, 'bytes' => Traffic::GIGABYTE, 'amount' => '5000.00', 'gb_price' => '5000.00', 'created_at' => now()->subHour()]);
        $earlier->save();

        $deleted = $this->postJson($this->deletePath($metered));

        self::assertSame(204, $deleted->getStatusCode(), (string) $deleted->getBody());
        self::assertNull(Subscription::query()->find($metered->id), 'off the shop');
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_m']], FakeProvider::$deleted, 'and off its panel');
        $charge = UsageCharge::query()->whereKeyNot($earlier->id)->sole();
        self::assertSame([2 * Traffic::GIGABYTE, '10000.00', null], [$charge->bytes, Money::normalize($charge->amount), $charge->subscription_id], 'charged before it went: 2 GB at 5,000 Toman');
        self::assertSame('40000.00', Money::normalize($this->ali->refresh()->balance()));
        self::assertSame([], $this->telegram()->sentTo(1001), 'the customer is answered where they did it');

        $report = ReportMessage::query()->where('topic', Topic::Deletions->value)->sole()->text;
        self::assertStringStartsWith("🗑 <b>مشتری سرویسش را حذف کرد</b> · اشتراک \u{200E}#{$metered->id}", $report);
        self::assertStringContainsString('📊 مصرف: ' . Messages::bytes(2 * Traffic::GIGABYTE) . ' · 💳 هزینه: ' . Money::format('10000'), $report, 'what it used and cost in all');
        self::assertStringNotContainsString('🎧', $report, 'no support named');

        // Their last: their charges not gathered yet — the delete's own among them — go into their usage order at once.
        $usage = Order::query()->where('user_id', $this->ali->id)->where('type', OrderType::Usage->value)->sole();
        self::assertSame([OrderStatus::Fulfilled, '15000.00'], [$usage->status, Money::normalize($usage->amount)]);
        self::assertSame([$usage->id, $usage->id], [$earlier->refresh()->order_id, $charge->refresh()->order_id]);
        $theirs = $this->decode($this->get($this->storeApi($this->website, '/orders')))['orders'];
        self::assertSame([[$usage->id, 'usage', '15000.00', 3 * Traffic::GIGABYTE, null]], array_map(static fn(array $row): array => [$row['id'], $row['type'], $row['amount'], $row['traffic_bytes'], $row['subscription']], $theirs), 'among their orders, on no service');

        self::assertSame(404, $this->postJson($this->deletePath($metered))->getStatusCode(), 'nothing left to delete');
    }

    public function testOnlyTheirOwnMeteredServiceIsDeletedByThem(): void
    {
        $term = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_t'));
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $hers = $this->meteredService($sara, $this->usage, $this->server, 'sara_m');

        $this->assertRefusedUnder('status', MeteredGates::NOT_DELETABLE, $this->postJson($this->deletePath($term)));
        self::assertSame(404, $this->postJson($this->deletePath($hers))->getStatusCode());
        self::assertSame(2, Subscription::query()->count(), 'both stay');
        self::assertSame([], FakeProvider::$deleted);

        // Someone else's since it was read: as gone, its panel not asked.
        $read = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        Subscription::query()->whereKey($read->id)->update(['user_id' => $sara->id]);
        try {
            $this->service(SubscriptionActions::class)->deleteOwn($read, $this->ali);
            self::fail('deleted');
        } catch (ModelNotFoundException) {
        }
        self::assertSame([], FakeProvider::$deleted, 'no panel asked');
        self::assertSame(3, Subscription::query()->count());
    }

    public function testAnOrderNotFinishedWithHoldsIt(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Failed, 'plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'subscription_id' => $metered->id, 'amount' => '0.00']);

        $this->assertRefusedUnder('status', MeteredGates::DELETE_OPEN_ORDER, $this->postJson($this->deletePath($metered)));
        self::assertNotNull(Subscription::query()->find($metered->id));
        self::assertSame([], FakeProvider::$deleted, 'its panel not asked');
    }

    public function testAPanelThatDoesNotAnswerKeepsItMeteredStillInTheirWords(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        FakeProvider::$down = [$this->server->id];

        // Its panel asked and silent; then left alone after that failure (its backoff), not asked at all.
        $this->assertRefusedUnder('status', MeteredGates::PANEL_DOWN_CUSTOMER, $this->postJson($this->deletePath($metered)));
        self::assertTrue($this->server->refresh()->isBackingOff());
        $this->assertRefusedUnder('status', MeteredGates::PANEL_DOWN_CUSTOMER, $this->postJson($this->deletePath($metered)));

        self::assertTrue(Subscription::query()->findOrFail($metered->id)->isMetered(), 'it stays, metered still');
        self::assertSame([[], 0], [FakeProvider::$deleted, UsageCharge::query()->count()]);
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Deletions->value)->count());
    }

    public function testRefusedDeletesUseNoneOfTheAllowance(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        // Refused at its panel (the read of its last usage: asked, silent), then held by an order, each as many times as
        // the allowance.
        FakeProvider::$down = [$this->server->id];
        for ($i = 0; $i < SubscriptionActions::CUSTOMER_DELETES; $i++) {
            Server::query()->whereKey($this->server->id)->update(['last_error' => null]);
            $this->assertRefusedUnder('status', MeteredGates::PANEL_DOWN_CUSTOMER, $this->postJson($this->deletePath($metered)));
        }
        FakeProvider::$down = [];
        Server::query()->whereKey($this->server->id)->update(['last_error' => null]);
        $open = Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Failed, 'plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'subscription_id' => $metered->id, 'amount' => '0.00']);
        for ($i = 0; $i < SubscriptionActions::CUSTOMER_DELETES; $i++) {
            $this->assertRefusedUnder('status', MeteredGates::DELETE_OPEN_ORDER, $this->postJson($this->deletePath($metered)));
        }

        $open->forceFill(['status' => OrderStatus::Cancelled])->save();

        self::assertSame(204, $this->postJson($this->deletePath($metered))->getStatusCode(), 'the allowance whole');
    }

    public function testABusyServiceUsesNoneOfTheAllowance(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        // Another change of it holds it all along.
        $other = Lease::take($metered, 600);
        self::assertNotNull($other);
        for ($i = 0; $i < SubscriptionActions::CUSTOMER_DELETES; $i++) {
            self::assertSame(409, $this->postJson($this->deletePath($metered))->getStatusCode());
        }
        $other->release();

        self::assertSame(204, $this->postJson($this->deletePath($metered))->getStatusCode(), 'the allowance whole');
    }

    public function testAnOrderThatHeldItAsItsRowWentIsSaidThoughItClosedSince(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        // An order of it opened while its panel deletes the client, over by the time the kept row is marked.
        $order = null;
        FakeProvider::$onCall = function (int $server, string $call) use ($metered, &$order): void {
            if ($call === 'deleteClient') {
                FakeProvider::$onCall = null;
                $order = Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Failed, 'plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'subscription_id' => $metered->id, 'amount' => '0.00']);
            }
        };
        $over = static function (QueryExecuted $query) use (&$order): void {
            if ($order instanceof Order && str_starts_with($query->sql, 'update ') && str_contains($query->sql, self::TABLE_PREFIX . 'subscriptions') && in_array(SubscriptionStatus::Deleted->value, $query->bindings, true)) {
                [$closing, $order] = [$order, null];
                $closing->forceFill(['status' => OrderStatus::Cancelled])->save();
            }
        };

        $refused = $this->whileListening(QueryExecuted::class, $over, fn() => $this->postJson($this->deletePath($metered)));

        $this->assertRefusedUnder('status', MeteredGates::DELETE_OPEN_ORDER, $refused);
        self::assertNull($order, 'the order closed on the way');
        self::assertNotNull(Subscription::query()->find($metered->id), 'kept: never answered as deleted');
    }

    public function testItGoesAsAskedThoughTheirAccountIsMergedIntoAnotherOfTheirsMeanwhile(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $this->clientUsed($metered, 2 * Traffic::GIGABYTE);
        $stays = $this->webCustomer();
        $stays->forceFill(['created_at' => now()->subYear()])->save();
        $merged = false;
        FakeProvider::$onCall = function (int $server, string $call) use ($stays, &$merged): void {
            if ($call === 'deleteClient' && !$merged) {
                $merged = true;
                $this->service(AccountMerger::class)->merge($stays, $this->ali, 'customer');
            }
        };

        $deleted = $this->postJson($this->deletePath($metered));

        self::assertTrue($merged);
        self::assertSame(204, $deleted->getStatusCode(), (string) $deleted->getBody());
        self::assertNull(Subscription::query()->find($metered->id), 'off the shop as off its panel');
        $charge = UsageCharge::query()->sole();
        self::assertSame([$stays->id, '10000.00', '40000.00'], [$charge->user_id, Money::normalize($charge->amount), $stays->refresh()->balance()], 'charged once, in the wallet that is theirs now');
        $this->assertGathered($stays, $charge);
        self::assertSame(1, ReportMessage::query()->where('topic', Topic::Deletions->value)->count());
    }

    public function testATokenAloneDeletesNothing(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        Carbon::setTestNow(now()->addSeconds(CustomerSessions::RECENT_SECONDS + 1));

        $refused = $this->postJson($this->deletePath($metered));

        self::assertSame([403, RecentSignInMiddleware::SIGN_IN_AGAIN], [$refused->getStatusCode(), $this->decode($refused)['message']]);
        self::assertNotNull(Subscription::query()->find($metered->id));
    }

    public function testDeletesAreCountedPerCustomer(): void
    {
        $services = [];
        for ($i = 1; $i <= SubscriptionActions::CUSTOMER_DELETES + 1; $i++) {
            $services[] = $this->meteredService($this->ali, $this->usage, $this->server, "ali_{$i}");
        }
        foreach (array_slice($services, 0, SubscriptionActions::CUSTOMER_DELETES) as $service) {
            self::assertSame(204, $this->postJson($this->deletePath($service))->getStatusCode());
        }

        $refused = $this->postJson($this->deletePath($services[SubscriptionActions::CUSTOMER_DELETES]));

        self::assertSame(429, $refused->getStatusCode());
        self::assertNotNull(Subscription::query()->find($services[SubscriptionActions::CUSTOMER_DELETES]->id));
    }

    private function deletePath(Subscription $service): string
    {
        return $this->storeApi($this->website, "/subscriptions/{$service->id}/delete");
    }
}
