<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftNotGivenException;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\Cashback as CashbackService;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * «هدیه همراه خرید» given after its order's delivery: wallet credit, a discount code and a free service, each once — asked
 * again, by two processes at once, or taken up by the task wherever the first stopped —, what cannot be given now later
 * and given up on after some days, support's «دوباره بده», and who hears of it.
 */
final class GiftGivingTest extends DatabaseTestCase
{
    use GiftRows;

    private Server $server;
    private Plan $plan;
    /** The free service's: a week, 5 GB. */
    private Plan $week;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->withoutQr();
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->week = $this->plan(['name' => 'یک‌هفته‌ای', 'price' => '40000.00', 'duration_hours' => 168, 'traffic_gb' => 5], $this->server);
        $this->ali = $this->customer(['username' => 'ali']);
    }

    public function testEachKindIsGivenOnceRightAfterTheDelivery(): void
    {
        $this->offer();

        $order = $this->buy($this->ali, $this->plan, $this->server);

        self::assertSame(['given', 'given', 'given'], $this->statuses($order));
        self::assertSame('20000.00', $this->ali->balance());
        self::assertSame(sprintf('هدیه سفارش #%d', $order->id), WalletTransaction::query()->latest('id')->value('description'));

        $code = DiscountCode::query()->sole();
        self::assertMatchesRegularExpression('/^GIFT-[A-Z0-9]{6}\z/', $code->code);
        self::assertSame([$this->ali->id, null, true, 1, 20, true], [$code->user_id, $code->not_user_id, $code->gifted, $code->max_uses, (int) $code->value, $code->enabled]);
        self::assertSame('2026-11-15 12:00:00', $code->ends_at?->toDateTimeString(), 'good for its days from now');
        self::assertSame($code->id, $this->gift($order, GiftKind::Code)->discount_code_id);

        $free = $this->freeOrder($order);
        self::assertSame([OrderStatus::Fulfilled, OrderPricing::Gift, '0.00', $this->week->id], [$free->status, $free->pricing, $free->amount, $free->plan_id]);
        self::assertSame(2, Subscription::query()->where('user_id', $this->ali->id)->count(), 'the service bought, and the free one');

        // Asked again — a delivery told twice, the task —, nothing more is given.
        $this->giving()->give($order->refresh());
        $this->later(5);
        self::assertSame([1, 1, 2], [DiscountCode::query()->count(), WalletTransaction::query()->where('description', 'like', 'هدیه%')->count(), Subscription::query()->count()]);
    }

    public function testTheFreeServicesCardIsSentOnceAfterTheOrdersOwn(): void
    {
        $this->offer([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $free = $this->freeOrder($order);
        self::assertSame(0, $this->cards($free), 'given quietly: the order\'s own message comes first');

        $this->giving()->sendServices($order);
        self::assertSame(1, $this->cards($free));
        $this->giving()->sendServices($order->refresh());
        self::assertSame(1, $this->cards($free), 'once, whoever asks');
    }

    /** A panel may take its time over the free service: support deletes the bought one meanwhile. */
    public function testAServiceDeletedAsItsFreeOneIsMadeStopsNeitherTheOrderNorTheFreeServicesCard(): void
    {
        $this->offer([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $made = 0;
        FakeProvider::$onCall = function (int $server, string $call) use (&$made): void {
            if ($call === 'createClient' && ++$made === 2) {
                FakeProvider::$onCall = null;
                $this->service(SubscriptionActions::class)->delete(Subscription::query()->oldest('id')->firstOrFail(), $this->panelActor(), null, leavePanel: false);
            }
        };

        $order = $this->service(ManualOrders::class)->make($this->ali, $this->panelActor(), ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'outside', 'amount' => '100000', 'with_gifts' => true], 'key-1');

        self::assertSame([OrderStatus::Fulfilled, null], [$order->status, $order->subscription_id]);
        self::assertSame(['given'], $this->statuses($order));
        self::assertSame(1, $this->cards($this->freeOrder($order)));
        self::assertSame(0, $this->cards($order), 'there is no service to show: its delete said so');
        self::assertSame(1, Notification::query()->where('type', NoticeType::ServiceDeleted)->count());

        // Renewed by itself, then deleted: the same.
        $this->service(CustomerNotifier::class)->autoRenewed($order);
        self::assertSame(0, Notification::query()->where('type', NoticeType::AutoRenewed)->count());
    }

    public function testAnOrderWithNoGiftsAsksOneQueryAtMost(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $fresh = Order::query()->findOrFail($order->id);

        self::assertSame(1, $this->giftQueries(fn() => $this->giving()->give($fresh)));
        $fresh->load('gifts');
        self::assertSame(0, $this->giftQueries(function () use ($fresh): void {
            $this->giving()->give($fresh);
            $this->giving()->sendServices($fresh);
        }), 'its gifts read already: none');
    }

    public function testWalletGiftsAndCashbackNeverPassWhatWasPaid(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(50);
        $this->offer([['kind' => GiftKind::Wallet, 'amount' => '25000']]);
        $cheap = $this->plan(['name' => 'ارزان', 'price' => '30000.00'], $this->server);

        $order = $this->buy($this->ali, $cheap, $this->server);

        self::assertSame(['5000.00', '30000.00'], [Cashback::query()->sole()->amount, $this->ali->balance()], 'half of 30,000 is 15,000, but 25,000 of it came as a gift');
        self::assertSame('25000.00', $this->gift($order, GiftKind::Wallet)->amount);
    }

    public function testTheTwoNeverPassWhatWasPaidWhicheverComesFirst(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(50);
        $cheap = $this->plan(['name' => 'ارزان', 'price' => '30000.00'], $this->server);

        // The cashback first, as a delivery does, though the gift waits; then a gift due the cashback knew nothing of.
        $order = $this->buy($this->ali, $cheap, $this->server);
        self::assertSame('15000.00', $this->ali->balance());
        $gift = $this->due($order, GiftKind::Wallet, ['amount' => '25000']);
        $this->giving()->give($order);
        self::assertSame(['30000.00', '15000.00'], [$this->ali->balance(), $gift->refresh()->amount], 'cut to what the cashback left');

        // The gift first, its cashback after.
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $other = $this->purchaseOrder($sara, $cheap, $this->server, ['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()]);
        $this->due($other, GiftKind::Wallet, ['amount' => '25000']);
        $this->giving()->give($other);
        self::assertSame('5000.00', $this->service(CashbackService::class)->earn($other)?->amount);
        self::assertSame('30000.00', $sara->balance());
    }

    public function testAFreeServicesPanelKeepsNoCashbackWaiting(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(10);
        $this->offer();
        $earned = [];
        FakeProvider::$onCall = function (int $server, string $call) use (&$earned): void {
            if ($call === 'createClient') {
                $earned[] = [Cashback::query()->count(), $this->ali->balance(), DiscountCode::query()->count()];
            }
        };

        $this->buy($this->ali, $this->plan, $this->server);

        self::assertSame([[0, '0.00', 0], [1, '32000.00', 1]], $earned, 'earned, and the quick gifts given, before the free service asks its panel');
    }

    public function testManyGiftsWaitingCostTheTaskOneQueryUntilTheirTurn(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $order = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()->subMinutes($i)]);
            $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id, 'tried_at' => now()]);
        }
        $asked = 0;
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$asked): void {
            $asked += str_starts_with($query->sql, 'select') ? 1 : 0;
        }, fn() => $this->giving()->resume(microtime(true) + 60));
        self::assertSame(1, $asked);

        // The two tried a minute after their delivery, or at once: their turn; each other waits as long again.
        $this->later(1);
        self::assertSame(2, OrderGift::query()->where('status', OrderGiftStatus::Given->value)->count());
    }

    public function testSupportMayGiveAgainOnlyWhatIsGivenOnItsOwn(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $failed = fn(?GiftKind $kind): OrderGift => $this->orderGiftRow($order, null, OrderGiftStatus::Void, ['kind' => $kind, 'reason' => GiftVoid::Failed]);

        foreach ([GiftKind::Days, GiftKind::Traffic, GiftKind::Devices, null] as $kind) {
            $gift = $failed($kind);
            self::assertFalse(GiftGiving::mayGive($gift, $order), 'part of the delivery itself');
            self::assertSame(GiftNotGivenException::NOT_WAITING, $this->notGiven($gift));
        }
        foreach ([GiftKind::Wallet, GiftKind::Code, GiftKind::Service] as $kind) {
            self::assertTrue(GiftGiving::mayGive($failed($kind), $order));
        }
        self::assertFalse(GiftGiving::mayGive($failed(GiftKind::Wallet), $this->purchaseOrder($this->ali, $this->plan, $this->server)), 'not delivered');
    }

    public function testAWalletGiftIsCutToWhatIsLeftOfThePaidAmountAndSaysSo(): void
    {
        $cheap = $this->plan(['name' => 'ارزان', 'price' => '30000.00'], $this->server);
        $order = $this->buy($this->ali, $cheap, $this->server);
        [$first, $second, $third] = [$this->due($order, GiftKind::Wallet, ['amount' => '20000']), $this->due($order, GiftKind::Wallet, ['amount' => '20000']), $this->due($order, GiftKind::Wallet, ['amount' => '1000'])];

        $this->giving()->give($order);

        self::assertSame('30000.00', $this->ali->balance());
        self::assertSame(['20000.00', '10000.00', '10000.00'], [$first->refresh()->amount, $second->refresh()->amount, $second->worth]);
        self::assertSame([OrderGiftStatus::Void, GiftVoid::Gone], [$third->refresh()->status, $third->reason]);
    }

    public function testTwoProcessesAtOnceGiveEachGiftOnce(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $this->dueOfEach($order);
        $raced = false;

        // The other process gives them all the moment this one has read what is due.
        $this->whileListening('eloquent.retrieved: ' . OrderGift::class, function () use (&$raced, $order): void {
            if (!$raced) {
                $raced = true;
                $this->giving()->give(Order::query()->findOrFail($order->id));
            }
        }, fn() => $this->giving()->give($order));

        self::assertTrue($raced);
        self::assertSame(['given', 'given', 'given'], $this->statuses($order));
        self::assertSame(['20000.00', 1, 2], [$this->ali->balance(), DiscountCode::query()->count(), Subscription::query()->count()]);
        self::assertSame(1, Order::query()->where('pricing', OrderPricing::Gift->value)->count());
    }

    public function testTheTaskGivesWhatAProcessThatDiedLeftAndTellsTheCustomer(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $this->dueOfEach($order);

        $this->task();
        self::assertSame(['due', 'due', 'due'], $this->statuses($order), 'the process that delivered it may be at it still');

        $this->later(2);
        self::assertSame(['given', 'given', 'given'], $this->statuses($order));
        $notice = Notification::query()->where('type', NoticeType::PurchaseGifts->value)->sole();
        self::assertSame(['order', $order->id], [$notice->subject_type?->value, $notice->subject_id]);
        self::assertStringContainsString('۲۰٬۰۰۰ تومان شارژ کیف پول', $notice->text);
        self::assertStringContainsString('<code>' . DiscountCode::query()->sole()->code . '</code>', $notice->text);
        self::assertStringNotContainsString('سرویس رایگان', $notice->text, 'its own card says it');
        self::assertSame(1, $this->cards($this->freeOrder($order)));

        $this->later(60);
        self::assertSame([1, 1], [Notification::query()->where('type', NoticeType::PurchaseGifts->value)->count(), $this->cards($this->freeOrder($order))]);
    }

    public function testAFreeServicesOrderMadeAndNotPaidIsPaidByTheTask(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]);
        $free = $this->service(OrderService::class)->openGift($this->ali, $this->week, $this->server);
        $gift->update(['gift_order_id' => $free->id]);

        $this->later(2);

        self::assertSame([OrderStatus::Fulfilled, OrderGiftStatus::Given, $free->id], [$free->refresh()->status, $gift->refresh()->status, $gift->gift_order_id]);
        self::assertSame(1, Order::query()->where('pricing', OrderPricing::Gift->value)->count(), 'the one begun, never another');
    }

    public function testAFreeServicePaidAsTheProcessDiedIsSeenAsGiven(): void
    {
        $this->offer([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->gift($order, GiftKind::Service);
        $gift->forceFill(['status' => OrderGiftStatus::Due, 'given_at' => null])->save();

        $this->later(2);

        self::assertSame(OrderGiftStatus::Given, $gift->refresh()->status);
        self::assertSame(2, Subscription::query()->count());
    }

    public function testAFreeServiceWhoseDeliveryFailedIsGivenAndWaitsForSupportsRetry(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]);
        FakeProvider::$refusing[$this->server->id] = ['createClient'];

        $this->giving()->give($order);
        $this->later(5);
        $this->later(600);

        self::assertSame([OrderGiftStatus::Given, OrderStatus::Failed], [$gift->refresh()->status, $this->freeOrder($order)->status]);
        self::assertSame([1, 0], [Order::query()->where('pricing', OrderPricing::Gift->value)->count(), $this->cards($this->freeOrder($order))], 'never a second one, and nothing said of it yet');
    }

    public function testAFreeServicesOrderCancelledUnpaidIsMadeAnew(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]);
        $first = $this->service(OrderService::class)->openGift($this->ali, $this->week, $this->server);
        $first->update(['status' => OrderStatus::Cancelled]);
        $gift->update(['gift_order_id' => $first->id]);

        $this->giving()->give($order);

        self::assertNotSame($first->id, $gift->refresh()->gift_order_id);
        self::assertSame([OrderGiftStatus::Given, OrderStatus::Fulfilled], [$gift->status, $this->freeOrder($order)->status]);
    }

    public function testAServiceNoServerDeliversWaitsLongerEachTimeThenIsGivenUpOnAndSupportMayGiveIt(): void
    {
        $this->reportGroup();
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]);
        $this->server->update(['is_active' => false]);

        $this->giving()->give($order);
        self::assertSame([OrderGiftStatus::Due, '2026-11-01 12:00:00'], [$gift->refresh()->status, $gift->tried_at?->toDateTimeString()]);

        $tries = [];
        for ($minute = 1; $minute <= 60; $minute++) {
            $this->later(1);
            $tries[$gift->refresh()->tried_at?->format('H:i') ?? ''] = true;
        }
        self::assertSame(['12:01', '12:02', '12:04', '12:08', '12:16', '12:32'], array_keys($tries), 'each wait twice the last');

        $this->later(GiftGiving::GIVE_UP_DAYS * 24 * 60);
        self::assertSame([OrderGiftStatus::Void, GiftVoid::Failed], [$gift->refresh()->status, $gift->reason]);
        $said = ReportMessage::query()->where('topic', Topic::Errors->value)->sole()->text;
        self::assertStringContainsString("هدیه سفارش \u{200E}#{$order->id} داده نشد", $said);
        self::assertStringContainsString('سرویس رایگان «یک‌هفته‌ای»', $said);
        self::assertSame(0, Order::query()->where('pricing', OrderPricing::Gift->value)->count());

        // Support tries with the server still away: nothing changes; then with it back.
        self::assertSame(GiftNotGivenException::NO_SERVER, $this->notGiven($gift));
        self::assertSame([OrderGiftStatus::Void, GiftVoid::Failed], [$gift->refresh()->status, $gift->reason]);
        $this->server->update(['is_active' => true]);
        self::assertTrue(GiftGiving::mayGive($gift, $order->refresh()));
        self::assertSame(OrderGiftStatus::Given, $this->giving()->again($gift)->status);
        self::assertSame([null, 1], [$gift->refresh()->reason, $this->cards($this->freeOrder($order))]);
        self::assertSame(GiftNotGivenException::NOT_WAITING, $this->notGiven($gift), 'once');
    }

    public function testAFreeServiceWaitsForItsFrozenServerPastTheDaysOfTryingAndIsGivenOnceItRuns(): void
    {
        $this->reportGroup();
        $gift = $this->due($this->buy($this->ali, $this->plan, $this->server), GiftKind::Service, ['plan_id' => $this->week->id]);
        $this->server->forceFill(['frozen_at' => now()])->save();

        $this->later((GiftGiving::GIVE_UP_DAYS + 1) * 24 * 60);
        $this->later(24 * 60);
        self::assertSame([OrderGiftStatus::Due, 0], [$gift->refresh()->status, ReportMessage::query()->where('topic', Topic::Errors->value)->count()], 'not given up on, and nobody told so');

        $this->server->forceFill(['frozen_at' => null])->save();
        $this->later(3 * 60);
        self::assertSame(OrderGiftStatus::Given, $gift->refresh()->status);
    }

    public function testAFreeServiceAFrozenServerWouldNotGiveAnywayIsGivenUpOn(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $service = $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]);
        $this->server->forceFill(['frozen_at' => now(), 'is_active' => false])->save();

        $this->later(GiftGiving::GIVE_UP_DAYS * 24 * 60);

        self::assertSame([OrderGiftStatus::Void, GiftVoid::Failed], [$service->refresh()->status, $service->reason]);
    }

    public function testAFreeServiceSupportCouldNotPayLeavesNoOpenOrder(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]);
        $gift->update(['status' => OrderGiftStatus::Void, 'reason' => GiftVoid::Failed]);

        $said = $this->whileListening('eloquent.creating: ' . Payment::class, static function (): void {
            throw new \RuntimeException('The payment broke.');
        }, fn(): string => $this->notGiven($gift));

        self::assertSame(GiftNotGivenException::BROKE, $said);
        self::assertSame([OrderGiftStatus::Void, GiftVoid::Failed], [$gift->refresh()->status, $gift->reason]);
        self::assertSame(OrderStatus::Cancelled, $this->freeOrder($order)->status);

        self::assertSame(OrderGiftStatus::Given, $this->giving()->again($gift)->status, 'made anew');
        self::assertSame(OrderStatus::Fulfilled, $this->freeOrder($order)->status);
    }

    public function testAGiftWhosePlanIsGoneIsVoid(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gift = $this->due($order, GiftKind::Service, ['plan_id' => null, 'plan_name' => 'یک‌هفته‌ای']);

        $this->giving()->give($order);

        self::assertSame([OrderGiftStatus::Void, GiftVoid::Gone], [$gift->refresh()->status, $gift->reason]);
    }

    public function testNothingIsGivenForAnOrderClosedOrNotDelivered(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $gifts = $this->dueOfEach($order);
        $order->update(['status' => OrderStatus::Failed]);
        $this->later(10);
        self::assertSame(['due', 'due', 'due'], $this->statuses($order), 'not delivered yet: they wait for it');
        self::assertSame(GiftNotGivenException::ORDER_CLOSED, $this->notGiven($gifts[0]));

        $order->update(['status' => OrderStatus::Cancelled]);
        $this->later(1);
        self::assertSame(['void', 'void', 'void'], $this->statuses($order));
        self::assertSame(GiftVoid::Closed, $gifts[0]->refresh()->reason);
        self::assertSame(['0.00', 0], [$this->ali->balance(), DiscountCode::query()->count()]);
    }

    public function testAnAgentsSuspendedShopGivesOnlyWalletCreditUntilItSellsAgain(): void
    {
        $bot = $this->agentBot();
        [$order, $buyer] = $this->agentsSale($bot);
        $this->sellingTerms($bot, now()->subDay());

        CurrentBot::run($bot->refresh(), fn() => $this->giving()->give($order->refresh()));
        self::assertSame(['given', 'due', 'due'], CurrentBot::run($bot, fn(): array => $this->statuses($order)));
        self::assertSame('20000.00', CurrentBot::run($bot, static fn(): string => $buyer->balance()));

        $this->sellingTerms($bot->refresh(), now()->addMonth());
        $before = $bot->refresh()->trafficBalance();
        CurrentBot::run($bot, fn() => $this->later(5));
        self::assertSame(['given', 'given', 'given'], CurrentBot::run($bot, fn(): array => $this->statuses($order)));
        self::assertSame(Traffic::bytesOfGb(5), $before - $bot->refresh()->trafficBalance(), 'the free service draws its own traffic');
    }

    public function testTheGroupHearsOfAFreeServiceAsAGiftNotASale(): void
    {
        $this->reportGroup();
        $this->offer([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);

        $order = $this->buy($this->ali, $this->plan, $this->server);

        $said = ReportMessage::query()->where('topic', Topic::Purchases->value)->oldest('id')->pluck('text')->all();
        self::assertCount(2, $said);
        self::assertStringContainsString("خرید جدید</b> · سفارش \u{200E}#{$order->id}", $said[0]);
        self::assertStringContainsString("سرویس هدیه سفارش \u{200E}#{$order->id}", $said[1]);
        self::assertStringNotContainsString('خرید جدید', $said[1]);
    }

    /**
     * An offer of every plan's purchase with these gifts: wallet credit, a code and a free service unless told otherwise.
     *
     * @param list<array<string, mixed>>|null $items
     */
    private function offer(?array $items = null): void
    {
        $this->giftOfferRow('هدیه نوروز', $items ?? [
            ['kind' => GiftKind::Wallet, 'amount' => '20000'],
            ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 14],
            ['kind' => GiftKind::Service, 'plan_id' => $this->week->id],
        ]);
    }

    /** @param array<string, mixed> $columns */
    private function due(Order $order, GiftKind $kind, array $columns = []): OrderGift
    {
        return $this->orderGiftRow($order, null, OrderGiftStatus::Due, $columns + ['kind' => $kind, 'plan_name' => $kind === GiftKind::Service ? 'یک‌هفته‌ای' : null]);
    }

    /** @return list<OrderGift> Wallet credit, a code and a free service the order is still to be given */
    private function dueOfEach(Order $order): array
    {
        return [
            $this->due($order, GiftKind::Wallet, ['amount' => '20000']),
            $this->due($order, GiftKind::Code, ['amount' => '20', 'percent' => true, 'code_days' => 14]),
            $this->due($order, GiftKind::Service, ['plan_id' => $this->week->id]),
        ];
    }

    /** @return array{Order, User} A sale in the agent's shop, delivered and each kind of gift due, and its buyer */
    private function agentsSale(Bot $bot): array
    {
        return CurrentBot::run($bot, function (): array {
            $this->week = $this->plan(['name' => 'یک‌هفته‌ای', 'price' => '40000.00', 'duration_hours' => 168, 'traffic_gb' => 5], $this->server);
            $buyer = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
            $order = $this->buy($buyer, $this->plan([], $this->server), $this->server);
            $this->dueOfEach($order);

            return [$order, $buyer];
        });
    }

    /** @return list<string> Its gifts' statuses, in order */
    private function statuses(Order $order): array
    {
        return array_values(OrderGift::query()->where('order_id', $order->id)->orderBy('id')->get()->map(static fn(OrderGift $gift): string => $gift->status->value)->all());
    }

    private function gift(Order $order, GiftKind $kind): OrderGift
    {
        return OrderGift::query()->where('order_id', $order->id)->where('kind', $kind->value)->sole();
    }

    private function freeOrder(Order $order): Order
    {
        return Order::query()->findOrFail($this->gift($order, GiftKind::Service)->gift_order_id);
    }

    /** How many times the customer was told of the order's delivery. */
    private function cards(Order $order): int
    {
        return Notification::query()->where('type', NoticeType::PaymentSettled->value)->where('subject_id', $order->id)->count();
    }

    private function notGiven(OrderGift $gift): string
    {
        try {
            $this->giving()->again($gift->refresh());
        } catch (GiftNotGivenException $e) {
            return $e->getMessage();
        }

        self::fail('It was given.');
    }

    /** The task's run, `$minutes` later. */
    private function later(int $minutes): void
    {
        Carbon::setTestNow(now()->addMinutes($minutes));
        $this->task();
    }

    private function task(): void
    {
        $this->service(GiveGiftsTask::class)->run();
    }

    private function giving(): GiftGiving
    {
        return $this->service(GiftGiving::class);
    }

    /** @param \Closure(): mixed $work */
    private function giftQueries(\Closure $work): int
    {
        $asked = 0;
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$asked): void {
            $asked += str_contains($query->sql, 'order_gifts') ? 1 : 0;
        }, $work);

        return $asked;
    }
}
