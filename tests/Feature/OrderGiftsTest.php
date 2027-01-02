<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\ManualOrder;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Rewards\Support\GiftUses;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\LocalTime;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * What an order does with the gifts it was promised (OrderGifts): kept as its checkout showed them — an open order found
 * takes what its latest one did —, judged once as its delivery begins, a lucky box drawn then, and the days, traffic and
 * devices put on the service in the one panel call that makes it. What the order keeps as delivered is what was paid for.
 */
final class OrderGiftsTest extends BotTestCase
{
    use GiftRows;

    private const DAYS = ['kind' => GiftKind::Days, 'amount' => '5'];
    private const TRAFFIC = ['kind' => GiftKind::Traffic, 'amount' => '10'];
    private const DEVICES = ['kind' => GiftKind::Devices, 'amount' => '1'];
    private const WALLET = ['kind' => GiftKind::Wallet, 'amount' => '20000'];

    private User $ali;
    private Server $server;
    /** 120,000 Toman for 30 days, 30 GB and one device. */
    private Plan $month;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->month = $this->plan([], $this->server);
    }

    public function testAPurchaseIsMadeWithItsGiftsInOnePanelCallAndKeepsWhatWasPaidForApart(): void
    {
        $offer = $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC, self::DEVICES]);
        $order = $this->open(new GiftAsk(seen: $this->shown()->key()));

        self::assertSame([['days', '5.00', null, 'promised'], ['traffic', null, 10 * Traffic::GIGABYTE, 'promised'], ['devices', '1.00', null, 'promised']], $order->gifts->map(static fn(OrderGift $gift): array => [$gift->kind?->value, $gift->amount, $gift->bytes, $gift->status->value])->all());
        $gift = $order->gifts[0];
        self::assertSame([$offer->id, $offer->items[0]->id, 'هدیه نوروز', GiftMode::All, false, false, $order->bot_id], [$gift->gift_offer_id, $gift->gift_item_id, $gift->offer_name, $gift->mode, $gift->capped, $gift->first_only, $gift->bot_id]);

        $this->pay($order);

        self::assertCount(1, FakeProvider::$created);
        self::assertSame([], FakeProvider::$updated, 'the one call that makes it');
        $spec = FakeProvider::$created[0]['spec'];
        self::assertSame([40 * Traffic::GIGABYTE, 35 * 86400, 2], [$spec->totalBytes, $spec->expiry->pendingSeconds(), $spec->ipLimit]);
        $service = $order->subscription()->sole();
        self::assertSame([40 * Traffic::GIGABYTE, 35 * 24, 2], [$service->traffic_limit_bytes, $service->duration_hours, $service->ip_limit]);
        self::assertSame([30 * Traffic::GIGABYTE, 720], [$order->delivered_bytes, $order->delivered_hours], 'what was paid for');
        foreach ($order->gifts()->get() as $given) {
            self::assertSame([OrderGiftStatus::Given, '2026-12-10 12:00:00'], [$given->status, $given->given_at?->format('Y-m-d H:i:s')]);
        }
    }

    public function testWhatIsNotOnTheServiceIsGivenOnceItIsDelivered(): void
    {
        $this->giftOfferRow(items: [self::WALLET]);

        $order = $this->paid();

        self::assertSame([OrderGiftStatus::Given, '20000.00'], [$order->gifts()->sole()->status, $this->ali->balance()]);
        self::assertSame(30 * Traffic::GIGABYTE, $order->subscription()->sole()->traffic_limit_bytes);
    }

    public function testAnOpenOrderFoundTakesTheGiftsOfItsLatestCheckout(): void
    {
        $offer = $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC], overrides: ['mode' => GiftMode::Choice]);
        [$days, $traffic] = $offer->items->modelKeys();
        $order = $this->open(new GiftAsk([$days]));
        self::assertSame([(string) $days, 'days'], [$order->gift_picks, $order->gifts()->sole()->kind?->value]);
        $kept = $order->gifts()->sole()->id;

        self::assertSame([$order->id, $kept], [$this->open(new GiftAsk([$days]))->id, $order->gifts()->sole()->id], 'the same again: nothing is written anew');

        $again = $this->open(new GiftAsk([$traffic]));
        self::assertSame([$order->id, (string) $traffic, 'traffic'], [$again->id, $again->refresh()->gift_picks, $order->gifts()->sole()->kind?->value], 'another gift picked is the same order');

        $this->giftOfferRow('تازه', [self::WALLET]);
        self::assertSame($order->id, $this->open()->id);
        self::assertSame(['هدیه نوروز' => 'days', 'تازه' => 'wallet'], $order->gifts()->get()->mapWithKeys(static fn(OrderGift $gift): array => [$gift->offer_name => $gift->kind?->value])->all(), 'an offer that began since is with it, the first of the choice when none is picked');
        self::assertNull($order->refresh()->gift_picks);

        GiftOffer::query()->update(['ends_at' => now()]);
        self::assertSame($order->id, $this->open()->id);
        self::assertSame(0, $order->gifts()->count(), 'nor is one that ended');
        $this->pay($order);
        self::assertSame(720, $order->subscription()->sole()->duration_hours);
    }

    public function testAFoundOrderKeepsItsOwnUseOfAnOfferWithACap(): void
    {
        $this->giftOfferRow(overrides: ['max_uses' => 1]);
        $order = $this->open();
        self::assertTrue($order->gifts()->sole()->capped);

        self::assertSame([$order->id, 1], [$this->open(new GiftAsk(seen: $this->shown()->key()))->id, $order->gifts()->count()]);
        $sara = $this->customer(['telegram_id' => 77]);
        self::assertSame(0, $this->open(user: $sara)->gifts()->count(), 'its one use is held');
        $this->service(OrderService::class)->cancel($order, 'test');
        self::assertSame(1, $this->open(user: $sara)->gifts()->count(), 'cancelled, it is back — for her open order too');
    }

    public function testACheckoutThatShowedOtherGiftsIsToldBeforeAnythingIsMade(): void
    {
        $offer = $this->giftOfferRow();
        $seen = $this->shown()->key();
        $offer->items()->update(['amount' => '3']);

        foreach ([$seen, 'anything'] as $stale) {
            try {
                $this->open(new GiftAsk(seen: $stale));
                self::fail('It showed other gifts.');
            } catch (GiftsChangedException) {
                self::assertSame(0, Order::query()->count());
            }
        }
        self::assertSame('3.00', $this->open(new GiftAsk(seen: $this->shown()->key()))->gifts()->sole()->amount);
        $offer->forceFill(['enabled' => false])->save();
        self::assertSame(0, $this->open(new GiftAsk(seen: GiftPromise::none()->key()))->gifts()->count(), 'a checkout that showed none');
        $offer->forceFill(['enabled' => true])->save();
        $this->expectException(GiftsChangedException::class);
        $this->open(new GiftAsk(seen: GiftPromise::none()->key()));
    }

    public function testTheLastUseTakenAsTheOrderIsMadeIsToldToACheckoutThatShowedItAndLeftOutOfOneThatShowedNone(): void
    {
        $offer = $this->giftOfferRow(overrides: ['max_uses' => 1]);
        $this->giftOfferRow('دیگر', [self::TRAFFIC]);
        $sara = $this->customer(['telegram_id' => 77]);
        $lost = function (?string $seen) use ($offer, $sara): Order {
            $taken = false;

            // Sara's order takes the use between this checkout's promise and its order.
            return $this->whileListening('eloquent.creating: ' . Order::class, function (Order $order) use (&$taken, $offer, $sara): void {
                if (!$taken) {
                    $taken = true;
                    $this->orderGiftRow($this->purchaseOrder($sara, $this->month, $this->server), $offer->items[0], OrderGiftStatus::Promised, ['capped' => true]);
                }
            }, fn(): Order => $this->open(new GiftAsk(seen: $seen)));
        };

        try {
            $lost($this->shown()->key());
            self::fail('Its checkout showed it.');
        } catch (GiftsChangedException) {
            self::assertSame(0, Order::query()->where('user_id', $this->ali->id)->count(), 'nothing was made');
        }
        self::assertSame(['دیگر'], $lost(null)->gifts()->pluck('offer_name')->all(), 'the others stand');
    }

    public function testAPickNoOfferLetsTheCustomerMakeIsRefusedUnlessItMerelyLeft(): void
    {
        $choice = $this->giftOfferRow('انتخابی', [self::DAYS, self::TRAFFIC, self::DEVICES], ['mode' => GiftMode::Choice]);
        $all = $this->giftOfferRow('همه', [self::WALLET]);
        [$days, $traffic, $devices] = $choice->items->modelKeys();

        foreach (['no gift at all' => [[99999], null], 'two of one offer' => [[$days, $traffic], null], 'one of an offer that gives them all, by a page that showed so' => [[$all->items[0]->id], $this->shown()->key()]] as $why => [$picks, $seen]) {
            try {
                $this->open(new GiftAsk($picks, $seen));
                self::fail($why);
            } catch (ValidationException $e) {
                self::assertSame(['gift_picks'], array_keys($e->errors()), $why);
            }
            self::assertSame([0, 0], [Order::query()->count(), OrderGift::query()->count()], $why);
        }

        // Devices are no gift of a plan without a limit on them, and an offer ended: still gifts of the shop.
        $this->month->forceFill(['ip_limit' => 0])->save();
        self::assertSame(['days', 'wallet'], $this->open(new GiftAsk([$devices]))->gifts()->get()->map(static fn(OrderGift $gift): ?string => $gift->kind?->value)->all(), 'the first of what it gives now');
        $choice->forceFill(['ends_at' => now()])->save();
        self::assertSame(['wallet'], $this->open(new GiftAsk([$days]))->gifts()->get()->map(static fn(OrderGift $gift): ?string => $gift->kind?->value)->all());
    }

    public function testAKeySentAgainIsAnsweredByItsOrderWithTheGiftsItHadThen(): void
    {
        $offer = $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC], overrides: ['mode' => GiftMode::Choice]);
        [$days, $traffic] = $offer->items->modelKeys();
        $key = new OrderKey('key-1', $this->walletMethod()->id);
        $seen = $this->shown()->key();
        $order = $this->open(new GiftAsk([$traffic], $seen), key: $key);

        $offer->forceFill(['ends_at' => now()])->save();
        self::assertSame($order->id, $this->open(new GiftAsk([$traffic], $seen), key: $key)->id, 'whatever the shop gives now');
        self::assertSame('traffic', $order->gifts()->sole()->kind?->value);

        $this->expectException(RequestKeyReusedException::class);
        $this->open(new GiftAsk([$days], $seen), key: $key);
    }

    public function testAFirstPurchaseIsJudgedAgainAsItIsDelivered(): void
    {
        $this->giftOfferRow('اولین خرید', [self::DAYS], ['first_purchase_only' => true]);
        $this->giftOfferRow('همیشه', [self::TRAFFIC]);
        $other = $this->plan(['name' => 'دیگر'], $this->server);
        $first = $this->open();
        $second = $this->open(plan: $other);
        self::assertSame([2, 2], [$first->gifts()->count(), $second->gifts()->count()], 'nothing paid yet: each may be the first');

        $this->pay($second);
        Carbon::setTestNow(now()->addMinute());
        $this->pay($first);

        self::assertSame([[OrderGiftStatus::Given, null], [OrderGiftStatus::Given, null]], self::states($second));
        self::assertSame([[OrderGiftStatus::Void, GiftVoid::NotFirst], [OrderGiftStatus::Given, null]], self::states($first), 'the other was paid before it');
        self::assertSame([720, 40 * Traffic::GIGABYTE], [$first->subscription()->sole()->duration_hours, $first->subscription()->sole()->traffic_limit_bytes]);
    }

    public function testOfTwoFirstPurchasesPaidAtOnceTheOneJudgedFirstHasTheGifts(): void
    {
        $this->giftOfferRow('اولین خرید', [self::DAYS], ['first_purchase_only' => true]);
        $first = $this->open();
        $second = $this->open(plan: $this->plan(['name' => 'دیگر'], $this->server));

        // Paid a second before it, the first was not seen paid yet as the second's delivery began.
        $this->pay($second);
        Carbon::setTestNow(now()->subSecond());
        $this->pay($first);
        self::assertSame([[[OrderGiftStatus::Void, GiftVoid::NotFirst]], [[OrderGiftStatus::Given, null]]], [self::states($first), self::states($second)]);

        // One given back is no purchase: a newcomer's next is a first one again.
        Order::query()->whereKey([$first->id, $second->id])->update(['status' => OrderStatus::Refunded->value]);
        self::assertSame([[OrderGiftStatus::Given, null]], self::states($this->paid()));
    }

    /**
     * Under MySQL's repeatable read whatever is read before the lock stays as it was then: a count after it would miss the
     * use an order made meanwhile took.
     */
    public function testTheOffersWithACapAreLockedBeforeAnythingIsReadWhereverTheirUsesAreTaken(): void
    {
        $begun = [];
        $began = static function () use (&$begun): void {
            $begun[] = [];
        };
        // The test itself runs in a transaction.
        $outside = Order::query()->getConnection()->transactionLevel();
        $asked = static function (QueryExecuted $query) use (&$begun, $outside): void {
            if ($query->connection->transactionLevel() > $outside) {
                $begun[array_key_last($begun)][] = $query->sql;
            }
        };
        // An order opened and paid, one of support's, and a renewal the wallet pays by itself.
        $sell = function () use (&$begun, $began, $asked): array {
            $this->service(WalletService::class)->credit($this->ali, '500000', 'test');
            $service = $this->subscription($this->ali, $this->month, $this->server, 'ali_' . Order::query()->count(), ['auto_renew' => true, 'expires_at' => now()->addDay()]);
            FakeProvider::mirror($service);
            $begun = [];
            $this->whileListening(TransactionBeginning::class, $began, fn() => $this->whileListening(QueryExecuted::class, $asked, function () use ($service): void {
                $this->pay($this->open());
                $this->service(OrderService::class)->openManual($this->ali, new ManualOrder($this->month, null, $this->server, null, ManualPayment::Outside, 120_000, null, 'admin'), new OrderKey('k' . $service->id, $this->walletMethod()->id));
                $this->service(AutoRenewTask::class)->run();
            }));
            self::assertSame(OrderStatus::Fulfilled, Order::query()->where('subscription_id', $service->id)->sole()->status);

            return $begun;
        };
        $with = static fn(array $transactions, string $of): array => array_values(array_filter($transactions, static fn(array $sql): bool => preg_match($of, implode($sql)) === 1));

        $locked = '/from "\w*gift_offers" where "\w*gift_offers"\."id" in/';

        self::assertSame([], $with($sell(), $locked), 'no offer: none is locked');

        $this->giftOfferRow(overrides: ['on_renewal' => true, 'max_uses' => 50]);
        $counting = $with($sell(), '/AS (in_all|turn)/');
        self::assertCount(5, $counting, 'three made, two judged');
        foreach ($counting as $sql) {
            self::assertMatchesRegularExpression($locked, $sql[0]);
        }
    }

    public function testTwoUnpaidOrdersOfOneCustomerTakeALastUseOnce(): void
    {
        $offer = $this->giftOfferRow(overrides: ['per_user' => 1]);
        $first = $this->open();
        $second = $this->open(plan: $this->plan(['name' => 'دیگر'], $this->server));

        $this->pay($first);
        $this->pay($second);

        self::assertSame([[[OrderGiftStatus::Given, null]], [[OrderGiftStatus::Void, GiftVoid::Used]]], [self::states($first), self::states($second)]);
        self::assertSame([OrderStatus::Fulfilled, 720], [$second->status, $second->subscription()->sole()->duration_hours], 'delivered as it was bought');

        // A cap lowered under what was promised takes nothing back.
        $offer->forceFill(['per_user' => null, 'max_uses' => 5])->save();
        $sara = $this->customer(['telegram_id' => 77]);
        $third = $this->open(user: $sara);
        $offer->forceFill(['max_uses' => 1])->save();
        $this->pay($third);
        self::assertSame([[OrderGiftStatus::Given, null]], self::states($third));
    }

    public function testACapHoldsWhileACustomersSecondOrderIsPaidBeforeAnothersFirst(): void
    {
        $this->giftOfferRow(overrides: ['max_uses' => 2]);
        $hers = $this->open(user: $this->customer(['telegram_id' => 77]));
        $one = $this->open();
        $two = $this->open(plan: $this->plan(['name' => 'دیگر'], $this->server));
        self::assertSame([1, 1, 1], [$hers->gifts->count(), $one->gifts->count(), $two->gifts->count()], 'his own unpaid order holds nothing from him');

        $this->pay($one);
        $this->pay($two);
        $this->pay($hers);

        self::assertSame([[[OrderGiftStatus::Given, null]], [[OrderGiftStatus::Void, GiftVoid::Used]], [[OrderGiftStatus::Given, null]]], [self::states($one), self::states($two), self::states($hers)], 'the use she was promised is hers');
    }

    /**
     * Every way three customers may make up to five orders, pay them, cancel them and have them refunded, told on the rows
     * they leave: what a cap gives is never more than it, and an order loses its gift only to its customer's own — who has
     * by then had as many as were promised them while there was room for all.
     */
    #[DataProvider('caps')]
    public function testACapHoldsHoweverItsOrdersComeAndGo(int $max, ?int $each): void
    {
        $offer = $this->giftOfferRow(overrides: ['max_uses' => $max, 'per_user' => $each]);
        $customers = [$this->ali->id, $this->customer(['telegram_id' => 77])->id, $this->customer(['telegram_id' => 78])->id];
        // No use of it: an order cancelled as it was promised one, and one whose gift was taken back.
        foreach ([OrderStatus::Cancelled->value => OrderGiftStatus::Promised, OrderStatus::Refunded->value => OrderGiftStatus::TakenBack] as $status => $gift) {
            $this->orderGiftRow($this->purchaseOrder($this->ali, $this->month, $this->server, ['status' => $status]), $offer->items[0], $gift);
        }
        $orders = $gifts = [];
        for ($i = 0; $i < 5; $i++) {
            $orders[] = $this->purchaseOrder($this->ali, $this->month, $this->server);
            $gifts[] = $this->orderGiftRow($orders[$i], $offer->items[0], OrderGiftStatus::Void)->id;
        }

        // The live orders by turn, each its customer (numbered as they come) and whether it was given: who may be promised
        // a use now, and whose use is taken.
        $read = function (array $live) use ($offer, $orders, $gifts, $customers): array {
            foreach ($orders as $i => $order) {
                [$customer, $given] = $live[$i] ?? [0, null];
                $order->forceFill(['user_id' => $customers[$customer], 'status' => $given === true ? OrderStatus::Fulfilled : OrderStatus::Pending])->saveQuietly();
                OrderGift::query()->toBase()->where('id', $gifts[$i])->update(['status' => match (true) {
                    $given === null => OrderGiftStatus::Void->value,
                    $given === true => OrderGiftStatus::Given->value,
                    default => OrderGiftStatus::Promised->value,
                }]);
            }

            return [
                array_map(static fn(int $customer): bool => GiftUses::left([$offer], $customer)[$offer->id], $customers),
                array_map(static fn(int $i): bool => $live[$i][1] === false && GiftUses::taken($offer, $orders[$i]), array_keys($live)),
            ];
        };

        $answers = $seen = $broken = [];
        $next = [[[], 0]];
        while ($next !== []) {
            [$live, $made] = array_pop($next);
            // Customers are told apart by nothing but their orders.
            $numbers = array_flip(array_values(array_unique(array_column($live, 0))));
            $live = array_map(static fn(array $order): array => [$numbers[$order[0]], $order[1], $order[2]], $live);
            $state = json_encode([$live, $made], JSON_THROW_ON_ERROR);
            if (isset($seen[$state])) {
                continue;
            }
            $seen[$state] = true;
            $rows = array_map(static fn(array $order): array => [$order[0], $order[1]], $live);
            [$left, $taken] = $answers[json_encode($rows, JSON_THROW_ON_ERROR)] ??= $read($rows);
            if (count(array_filter(array_column($live, 1))) > $max) {
                $broken[] = 'more than the cap: ' . $state;
                continue;
            }
            for ($customer = 0; $made < 5 && $customer < min(3, count($numbers) + 1); $customer++) {
                $own = count(array_filter($live, static fn(array $order): bool => $order[0] === $customer));
                $room = count($live) < $max && ($each === null || $own < $each);
                $next[] = [$left[$customer] ? [...$live, [$customer, false, $room]] : $live, $made + 1];
            }
            foreach ($live as $i => [$customer, $given]) {
                $gone = $live;
                array_splice($gone, $i, 1);
                $next[] = [$gone, $made]; // cancelled, or refunded
                if ($given) {
                    continue;
                }
                if (!$taken[$i]) {
                    $paid = $live;
                    $paid[$i][1] = true;
                    $next[] = [$paid, $made];
                    continue;
                }
                $theirs = array_filter($live, static fn(array $order): bool => $order[0] === $customer);
                if (count(array_filter(array_column($theirs, 1))) < max(1, count(array_filter(array_column($theirs, 2))))) {
                    $broken[] = "lost to another customer, order {$i}: {$state}";
                }
            }
        }

        self::assertSame([], $broken);
        self::assertGreaterThan(50, count($seen));
    }

    /** @return iterable<string, array{int, int|null}> The cap in all, and for each customer */
    public static function caps(): iterable
    {
        yield 'one in all' => [1, null];
        yield 'two in all' => [2, null];
        yield 'three in all' => [3, null];
        yield 'three in all, two for each' => [3, 2];
    }

    public function testALuckyBoxIsDrawnOnceAndKeptOverARetry(): void
    {
        $this->giftOfferRow('جعبه شانس', [['weight' => 3] + self::DAYS, self::TRAFFIC], ['mode' => GiftMode::Random]);
        $order = $this->open();
        $box = $order->gifts()->sole();
        self::assertSame([null, [3, 1]], [$box->kind, array_column($box->options ?? [], 'weight')], 'what it may give, none known yet');
        self::assertEquals($order->package(), $order->givenPackage());

        FakeProvider::$failing[$this->server->id]['createClient'] = ConnectionFailure::Refused;
        $this->pay($order, OrderStatus::Failed);
        $drawn = $box->refresh();
        self::assertSame(OrderGiftStatus::Due, $drawn->status);
        self::assertContains($drawn->kind, [GiftKind::Days, GiftKind::Traffic]);

        GiftOffer::query()->sole()->delete();
        FakeProvider::$failing = [];
        $this->service(OrderService::class)->deliver(Order::query()->findOrFail($order->id));

        self::assertSame([$drawn->kind, OrderGiftStatus::Given, null], [$box->refresh()->kind, $box->status, $box->gift_offer_id], 'the same gift, its offer gone since');
        $service = $order->refresh()->subscription()->sole();
        self::assertSame($drawn->kind === GiftKind::Days ? [35 * 24, 30 * Traffic::GIGABYTE] : [720, 40 * Traffic::GIGABYTE], [$service->duration_hours, $service->traffic_limit_bytes]);
    }

    public function testALuckyBoxDrawsOnlyWhatCanBeGivenNow(): void
    {
        $free = $this->plan(['name' => 'هفتگی'], $this->server);
        $offer = $this->giftOfferRow('جعبه شانس', [['weight' => 1000, 'kind' => GiftKind::Service, 'plan_id' => $free->id], self::TRAFFIC], ['mode' => GiftMode::Random]);
        $order = $this->open();
        $free->delete();
        $this->pay($order);
        self::assertSame(['traffic', OrderGiftStatus::Given, $offer->items[1]->id], [$order->gifts()->sole()->kind?->value, $order->gifts()->sole()->status, $order->gifts()->sole()->gift_item_id]);

        $gone = $this->plan(['name' => 'روزانه'], $this->server);
        $offer->items()->delete();
        $this->giftOfferRow('جعبه دیگر', [['kind' => GiftKind::Service, 'plan_id' => $gone->id]], ['mode' => GiftMode::Random]);
        $empty = $this->open();
        $gone->delete();
        $this->pay($empty);
        self::assertSame([[OrderGiftStatus::Void, GiftVoid::Gone]], self::states($empty), 'nothing of it left');
    }

    #[TestWith([GiftMode::All])]
    #[TestWith([GiftMode::Random])]
    public function testAFreeServiceWhoseServerClosedItsPurchasesSinceIsGivenAllTheSame(GiftMode $mode): void
    {
        $berlin = $this->sellingServer('Berlin', ['base_url' => 'https://de.test']);
        $order = $this->openWithFree($mode, $berlin);
        $berlin->forceFill(['sales_closed_at' => now()])->save();

        $this->pay($order);

        self::assertSame([[OrderGiftStatus::Given, null]], self::states($order), 'promised before, with an order that is paid');
        self::assertSame($berlin->id, Order::query()->findOrFail($order->gifts()->sole()->gift_order_id)->subscription?->server_id);
    }

    #[TestWith([GiftMode::All])]
    #[TestWith([GiftMode::Random])]
    public function testAFreeServiceWhoseServerIsFrozenIsKeptAndGivenOnceItRuns(GiftMode $mode): void
    {
        $berlin = $this->sellingServer('Berlin', ['base_url' => 'https://de.test']);
        $order = $this->openWithFree($mode, $berlin);
        $berlin->forceFill(['frozen_at' => now()])->save();

        $this->pay($order);
        self::assertSame([[OrderGiftStatus::Due, null]], self::states($order), 'it waits; a box is drawn with it');
        self::assertSame([GiftKind::Service, null], [$order->gifts()->sole()->kind, $order->gifts()->sole()->gift_order_id], 'and nothing is made there meanwhile');

        $berlin->forceFill(['frozen_at' => null])->save();
        $this->service(GiftGiving::class)->give($order);
        self::assertSame([[OrderGiftStatus::Given, null]], self::states($order));
    }

    public function testALuckyBoxLeavesOutAFreeServiceItsServerWouldNotGiveOnceItRuns(): void
    {
        $berlin = $this->sellingServer('Berlin', ['base_url' => 'https://de.test']);
        $order = $this->openWithFree(GiftMode::Random, $berlin);
        $berlin->forceFill(['frozen_at' => now(), 'is_active' => false])->save();

        $this->pay($order);

        self::assertSame([[OrderGiftStatus::Void, GiftVoid::Gone]], self::states($order));
    }

    public function testDaysThatNoLongerFitAreLeftOutAndTheOrderDelivered(): void
    {
        $days = (int) floor((LocalTime::last()->getTimestamp() - now()->getTimestamp()) / 86400);
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC]);
        $order = $this->open(plan: $this->plan(['duration_hours' => ($days - 5) * 24], $this->server));
        self::assertCount(2, $order->gifts);

        Carbon::setTestNow(now()->addDays(2));
        $this->pay($order);

        self::assertSame([[OrderGiftStatus::Void, GiftVoid::Failed], [OrderGiftStatus::Given, null]], self::states($order));
        self::assertSame(($days - 5) * 24, $order->subscription()->sole()->duration_hours);
    }

    public function testARetryGoesWithoutTheDaysThatNoLongerFit(): void
    {
        $days = (int) floor((LocalTime::last()->getTimestamp() - now()->getTimestamp()) / 86400);
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC]);
        $order = $this->open(plan: $this->plan(['duration_hours' => ($days - 6) * 24], $this->server));
        FakeProvider::$failing[$this->server->id]['createClient'] = ConnectionFailure::Refused;
        $this->pay($order, OrderStatus::Failed);
        self::assertSame([[OrderGiftStatus::Due, null], [OrderGiftStatus::Due, null]], self::states($order));

        FakeProvider::$failing = [];
        Carbon::setTestNow(now()->addDays(4));
        $this->service(OrderService::class)->deliver(Order::query()->findOrFail($order->id));

        self::assertSame([OrderStatus::Fulfilled, [[OrderGiftStatus::Void, GiftVoid::Failed], [OrderGiftStatus::Given, null]]], [$order->refresh()->status, self::states($order)]);
        self::assertSame([($days - 6) * 24, 40 * Traffic::GIGABYTE], [$order->subscription()->sole()->duration_hours, $order->subscription()->sole()->traffic_limit_bytes]);
    }

    public function testAGiftOfWhatThePlanCameToHaveWithoutALimitIsNeedless(): void
    {
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC, self::DEVICES, self::WALLET]);
        $order = $this->open();
        $this->month->forceFill(['duration_hours' => 0, 'traffic_gb' => 0, 'ip_limit' => 0])->save();

        $this->pay($order);

        self::assertSame([[OrderGiftStatus::Void, GiftVoid::Needless], [OrderGiftStatus::Void, GiftVoid::Needless], [OrderGiftStatus::Void, GiftVoid::Needless], [OrderGiftStatus::Given, null]], self::states($order));
        $service = $order->subscription()->sole();
        self::assertSame([0, 0, 0], [$service->duration_hours, $service->traffic_limit_bytes, $service->ip_limit]);
    }

    public function testAnErrorJudgingTheGiftsVoidsThemAndNeverStopsTheDelivery(): void
    {
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC]);
        $order = $this->open();

        $this->whileListening('eloquent.saving: ' . OrderGift::class, static fn() => throw new \RuntimeException('the gifts broke'), fn() => $this->pay($order));

        self::assertSame([[OrderGiftStatus::Void, GiftVoid::Failed], [OrderGiftStatus::Void, GiftVoid::Failed]], self::states($order));
        self::assertSame(720, $order->subscription()->sole()->duration_hours);
    }

    public function testAClientThePanelMadeWithItsGiftsThoughNoAnswerCameIsTheOneKept(): void
    {
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC, self::DEVICES]);
        FakeProvider::$unread[$this->server->id] = ['createClient'];

        $order = $this->paid();

        self::assertCount(1, FakeProvider::$created);
        self::assertSame([40 * Traffic::GIGABYTE, 'ali_1'], [$order->subscription()->sole()->traffic_limit_bytes, $order->subscription()->sole()->remote_name]);
    }

    public function testADeliveryWhoseProcessDiedOnceItsGiftsWereJudgedIsFinishedWithThem(): void
    {
        $this->giftOfferRow('جعبه شانس', [self::DAYS, self::TRAFFIC], ['mode' => GiftMode::Random]);
        $this->giftOfferRow('دستگاه', [self::DEVICES]);
        $order = $this->open();
        // Judged and drawn, then the process died before the panel was asked.
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'createClient') {
                throw new \Error('the process died');
            }
        };
        try {
            $this->pay($order, null);
        } catch (\Error) {
        }
        FakeProvider::$onCall = null;
        self::assertSame([[OrderGiftStatus::Due, null], [OrderGiftStatus::Due, null]], self::states($order));
        $drawn = $order->gifts()->firstOrFail()->kind;
        $order->forceFill(['status' => OrderStatus::Processing, 'notes' => null])->save();
        // The offers are others since; what the order was promised stands.
        GiftOffer::query()->update(['enabled' => false]);
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES));

        self::assertTrue($this->service(OrderService::class)->resume(Order::query()->findOrFail($order->id)));

        $service = $order->refresh()->subscription()->sole();
        self::assertSame($drawn === GiftKind::Days ? [35 * 24, 30, 2] : [720, 40, 2], [$service->duration_hours, intdiv($service->traffic_limit_bytes, Traffic::GIGABYTE), $service->ip_limit]);
        self::assertSame([[OrderGiftStatus::Given, null], [OrderGiftStatus::Given, null]], self::states($order));
    }

    public function testInAnAgentsShopTheSaleDrawsWhatIsGivenAndAFailedDeliveryGivesItBack(): void
    {
        $bot = $this->agentBot(traffic: 100);
        CurrentBot::run($bot, function () use ($bot): void {
            $plan = $this->plan([], $this->server);
            $sara = $this->customer(['telegram_id' => 77]);
            $this->giftOfferRow(items: [self::TRAFFIC]);
            $order = $this->open(user: $sara, plan: $plan);
            FakeProvider::$failing[$this->server->id]['createClient'] = ConnectionFailure::Refused;
            $this->pay($order, OrderStatus::Failed);
            self::assertSame(100, self::gb($bot), 'all of it back');

            FakeProvider::$failing = [];
            $this->service(OrderService::class)->deliver(Order::query()->findOrFail($order->id));
            self::assertSame([OrderStatus::Fulfilled, 60], [$order->refresh()->status, self::gb($bot)], 'thirty and ten');

            // Promised with traffic it no longer has: the gift is left out, never the order.
            $short = $this->open(user: $sara, plan: $plan);
            self::assertSame(1, $short->gifts()->count());
            $this->traffic($bot, 35);
            $this->pay($short);
            self::assertSame([[[OrderGiftStatus::Void, GiftVoid::Failed]], 5], [self::states($short), self::gb($bot)]);

            // Too little for the order itself: it waits for traffic with its gifts not judged.
            $this->traffic($bot, 50);
            $waits = $this->open(user: $sara, plan: $plan);
            $this->traffic($bot, 20);
            $this->pay($waits, OrderStatus::Failed);
            self::assertSame([[OrderGiftStatus::Promised, null]], self::states($waits));
            $this->traffic($bot, 40);
            $this->service(OrderService::class)->deliver(Order::query()->findOrFail($waits->id));
            self::assertSame([OrderStatus::Fulfilled, 0, [[OrderGiftStatus::Given, null]]], [$waits->refresh()->status, self::gb($bot), self::states($waits)]);
        });
    }

    /**
     * A client its panel may have made has the gift's traffic in it, so the gift stands with it, as a renewal's does: the
     * retry finds that client there and hands it over whatever the pool has, both drawn from it. One surely not made is
     * judged again.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testInAnAgentsShopARetryGoesWithoutTheTrafficThePoolNoLongerHasUnlessTheClientMayBeThere(bool $maybe): void
    {
        $bot = $this->agentBot(traffic: 40);
        CurrentBot::run($bot, function () use ($bot, $maybe): void {
            $plan = $this->plan([], $this->server);
            $sara = $this->customer(['telegram_id' => 77, 'username' => 'sara']);
            $this->giftOfferRow(items: [self::TRAFFIC]);
            $order = $this->open(user: $sara, plan: $plan);
            $retry = function () use ($order): array {
                $this->service(OrderService::class)->deliver(Order::query()->findOrFail($order->id));

                return [$order->refresh()->status, self::states($order)];
            };
            // Whether it made the client its panel did not say — or it was never asked.
            if ($maybe) {
                FakeProvider::$unread[$this->server->id] = ['createClient'];
                FakeProvider::$failing[$this->server->id]['findClient'] = ConnectionFailure::Timeout;
            } else {
                FakeProvider::$failing[$this->server->id]['createClient'] = ConnectionFailure::Refused;
            }
            $this->pay($order, OrderStatus::Failed);
            self::assertSame([[[OrderGiftStatus::Due, null]], 40], [self::states($order), self::gb($bot)]);
            FakeProvider::$unread = FakeProvider::$failing = [];

            // 20: not even what was paid for is covered. 30: that alone is.
            $this->traffic($bot, 20);
            if (!$maybe) {
                self::assertSame([OrderStatus::Failed, [[OrderGiftStatus::Due, null]]], $retry());
                $this->traffic($bot, 30);
            }
            self::assertSame([OrderStatus::Fulfilled, [$maybe ? [OrderGiftStatus::Given, null] : [OrderGiftStatus::Void, GiftVoid::Failed]]], $retry());
            self::assertSame([($maybe ? 40 : 30) * Traffic::GIGABYTE, $maybe ? 'sara_1' : 'sara_2', $maybe ? -20 : 0], [$order->subscription()->sole()->traffic_limit_bytes, $order->subscription()->sole()->remote_name, self::gb($bot)]);
        });
    }

    public function testInAnAgentsShopASaleJustBeforeItsDrawTakesTheGiftNotTheOrder(): void
    {
        $bot = $this->agentBot(traffic: 40);
        CurrentBot::run($bot, function () use ($bot): void {
            $this->giftOfferRow(items: [self::TRAFFIC]);
            $order = $this->open(user: $this->customer(['telegram_id' => 77]), plan: $this->plan([], $this->server));

            $this->whileListening('eloquent.saved: ' . OrderGift::class, fn(OrderGift $gift) => $gift->status === OrderGiftStatus::Due ? $this->traffic($bot, 30) : null, fn() => $this->pay($order));

            self::assertSame([[[OrderGiftStatus::Void, GiftVoid::Failed]], 0], [self::states($order), self::gb($bot)]);
        });
    }

    public function testInAnAgentsShopAFreeServiceSurelyTheOrdersIsServedBeforeALuckyBox(): void
    {
        $bot = $this->agentBot(traffic: 60);
        CurrentBot::run($bot, function () use ($bot): void {
            $small = $this->plan(['name' => 'کوچک', 'traffic_gb' => 10], $this->server);
            $this->giftOfferRow('سرویس', [['kind' => GiftKind::Service, 'plan_id' => $small->id]]);
            $this->giftOfferRow('جعبه', [self::TRAFFIC], ['mode' => GiftMode::Random]);
            $order = $this->open(user: $this->customer(['telegram_id' => 77]), plan: $this->plan([], $this->server));
            self::assertCount(2, $order->gifts);

            $this->traffic($bot, 45);
            $this->pay($order);

            self::assertSame([[[OrderGiftStatus::Given, null], [OrderGiftStatus::Void, GiftVoid::Gone]], 5], [self::states($order), self::gb($bot)], 'thirty and ten of 45');
        });
    }

    public function testAnItemOrAPlanDeletedAsTheOrderIsMadeBreaksNothing(): void
    {
        $free = $this->plan(['name' => 'هفتگی'], $this->server);
        $offer = $this->giftOfferRow('یک', [self::DAYS, self::TRAFFIC]);
        $service = $this->giftOfferRow('دو', [['kind' => GiftKind::Service, 'plan_id' => $free->id]]);
        $order = $this->whileListening('eloquent.creating: ' . Order::class, static function () use ($offer, $free): void {
            $offer->items[0]->delete();
            $free->delete();
        }, fn(): Order => $this->open());

        self::assertSame([[$offer->id, null, 'days'], [$offer->id, $offer->items[1]->id, 'traffic']], $order->gifts()->get()->map(static fn(OrderGift $gift): array => [$gift->gift_offer_id, $gift->gift_item_id, $gift->kind?->value])->all(), 'what it showed is kept; the free service of a plan that is gone is not');
        self::assertSame(1, $service->items()->count());
    }

    public function testATopUpABuiltServiceAndAGiftedOneArePromisedNothing(): void
    {
        $this->giftOfferRow();
        $this->customServicesOn([$this->server]);
        $orders = $this->service(OrderService::class);
        foreach ([$orders->openTopUp($this->ali, 50000), $orders->openCustomPurchase($this->ali, 10, 30, $this->server), $orders->openGift($this->ali, $this->month, $this->server)] as $order) {
            self::assertSame([0, null], [$order->gifts()->count(), $order->gift_picks]);
        }
    }

    private function shown(?Plan $plan = null): GiftPromise
    {
        return $this->service(GiftPromises::class)->purchase($this->ali, ($plan ?? $this->month)->refresh(), $this->server, new Quote('120000', OrderPricing::Regular));
    }

    private function open(?GiftAsk $gifts = null, ?User $user = null, ?Plan $plan = null, ?OrderKey $key = null): Order
    {
        return $this->service(OrderService::class)->openPurchase($user ?? $this->ali, ($plan ?? $this->month)->refresh(), $this->server, $key, gifts: $gifts)->load('gifts');
    }

    /** An open order promised a free service of a plan on `$server` alone, surely or by a lucky box of nothing else. */
    private function openWithFree(GiftMode $mode, Server $server): Order
    {
        $this->giftOfferRow('هدیه نوروز', [['kind' => GiftKind::Service, 'plan_id' => $this->plan(['name' => 'هفتگی'], $server)->id]], ['mode' => $mode]);

        return $this->open();
    }

    /** Paid from the wallet, its amount put there first: it is `$status` then (null: whatever it came to). */
    private function pay(Order $order, ?OrderStatus $status = OrderStatus::Fulfilled): Order
    {
        $this->service(WalletService::class)->credit($order->user, $order->amount, 'test');
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        $order->refresh();
        if ($status !== null) {
            self::assertSame($status, $order->status, (string) $order->notes);
        }

        return $order;
    }

    private function paid(): Order
    {
        return $this->pay($this->open());
    }

    /** @return list<array{OrderGiftStatus, GiftVoid|null}> */
    private static function states(Order $order): array
    {
        return array_values($order->gifts()->get()->map(static fn(OrderGift $gift): array => [$gift->status, $gift->reason])->all());
    }

    private static function gb(Bot $bot): int
    {
        return intdiv($bot->trafficBalance(), Traffic::GIGABYTE);
    }
}
