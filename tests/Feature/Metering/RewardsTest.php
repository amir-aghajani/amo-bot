<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Exceptions\DiscountCodeRefusedException;
use App\Modules\Discounts\Services\Loyalty;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\UsageRollup;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Rewards\Models\Cashback as CashbackRow;
use App\Modules\Rewards\Services\Cashback;
use App\Modules\Rewards\Services\Lottery;
use App\Modules\Rewards\Services\OrderRewards;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\JalaliMonth;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * A month of «پرداخت به ازای مصرف» earns what a purchase paid from the wallet earns (Order::SPENDING): cashback once per
 * usage order — a rule for purchases is one for it, one for renewals alone or another way to pay is not —, loyalty
 * spending and the tier it reaches, one entry in the nightly draw however many months were paid, a buyer's standing and
 * the referrer's start gift; never a referral commission; and discounts never see it. A usage service of a plan that asks
 * no fee is no first purchase; one whose fee was waived for a first purchase is.
 */
final class RewardsTest extends DatabaseTestCase
{
    use MeteredServices;

    private Server $server;
    private Plan $plan;
    private User $ali;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-12 12:00:00', 'Asia/Tehran')->utc());
        $this->telegram();
        $this->fakePanel();
        $this->server = $this->fakeServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->service = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
    }

    public function testAMonthOfUsageEarnsItsCashbackOnceAsAPurchasePaidFromTheWallet(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(10);
        $this->charge(4, '20000');

        $order = $this->monthOver();

        $cashback = CashbackRow::query()->sole();
        self::assertSame([$order->id, 10, '2000.00'], [$cashback->order_id, $cashback->percent, $cashback->amount], 'a rule for purchases and renewals is one for usage');
        self::assertSame('2000.00', $this->ali->balance());
        self::assertSame(1, Notification::query()->where('type', NoticeType::CashbackEarned->value)->count());

        $this->service(OrderRewards::class)->delivered($order);
        $this->service(UsageRollup::class)->due();

        self::assertSame(1, CashbackRow::query()->count(), 'once per order');
        self::assertSame('2000.00', $this->ali->balance());
    }

    public function testARuleForOtherKindsOrAnotherWayToPayIsNoneOfUsages(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(20, ['order_types' => [OrderType::Renewal->value, OrderType::ExtraTraffic->value]]);
        $this->cashbackRule(30, ['payment_method_id' => $this->cardMethod()->id]);
        $this->charge(2, '10000');
        $order = $this->monthOver();
        $cashback = $this->service(Cashback::class);

        self::assertSame(0, $cashback->percentFor($order), 'renewals and extras, or a card: not a purchase paid from the wallet');
        self::assertSame(0, CashbackRow::query()->count());

        $this->cashbackRule(15, ['order_types' => [OrderType::Purchase->value], 'payment_method_id' => $this->walletMethod()->id]);
        self::assertSame(15, $cashback->percentFor($order), 'purchases paid from the wallet');
        self::assertSame(OrderType::Purchase, Cashback::ruleKind(OrderType::Usage));
    }

    public function testUsageIsSpendingForLoyaltyItsTierAnnouncedAndADrawEntry(): void
    {
        $this->lotteryOn();
        $tier = $this->loyaltyTier('نقره‌ای', '15000', 5, 0);
        $before = now()->copy();
        $this->charge(4, '20000');

        $this->monthOver();

        self::assertSame('20000.00', $this->service(Loyalty::class)->spent($this->ali), 'what they spent');
        self::assertSame($tier->id, $this->service(Loyalty::class)->tierOf($this->ali)?->id);
        self::assertSame(1, Notification::query()->where('type', NoticeType::LoyaltyTierUp->value)->count(), 'the tier it reached, told');
        self::assertSame([$this->ali->id => 1], $this->service(Lottery::class)->entries($before->copy()->subMinute(), now()->addMinute()), 'its payment enters the draw');
    }

    public function testAReferralsUsageEarnsTheirReferrerNoCommission(): void
    {
        $this->referralProgram(rate: 10);
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $this->ali->forceFill(['referred_by' => $sara->id])->save();
        $this->charge(4, '20000');

        $this->monthOver();

        self::assertSame(0, ReferralCommission::query()->count(), 'a purchase paid from the wallet earns none');
        self::assertSame('0.00', $sara->balance());
    }

    public function testMonthsOfUsageAreOneDrawEntryAtMostHoweverManyWerePaid(): void
    {
        $this->lotteryOn();
        $window = now()->copy()->subMinute();
        // Mehr and Aban caught up in one run, and this month's closed at once by the delete of the last service.
        $this->charge(1, '5000', JalaliMonth::now()->previous()->previous()->start->copy()->addDays(2));
        $this->charge(2, '10000');
        $this->charge(1, '5000', now()->subHour());
        $rollup = $this->service(UsageRollup::class);
        $rollup->due();
        Subscription::query()->whereKey($this->service->id)->delete();
        $rollup->closeFor($this->ali);
        $lottery = $this->service(Lottery::class);

        self::assertSame(3, Order::query()->where('type', OrderType::Usage->value)->count());
        self::assertSame([$this->ali->id => 1], $lottery->entries($window, now()->addMinute()), 'three months of usage paid in the window: one entry');

        $purchase = $this->purchaseOrder($this->ali, $this->plan(['name' => 'یک‌ماهه'], $this->server), $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '120000.00']);
        (new Payment())->forceFill(['order_id' => $purchase->id, 'payment_method_id' => $this->walletMethod()->id, 'status' => PaymentStatus::Paid, 'amount' => '120000.00', 'paid_at' => now()])->save();

        self::assertSame([$this->ali->id => 2], $lottery->entries($window, now()->addMinute()), 'a purchase is an entry of its own, as ever');
    }

    public function testAMonthOfUsageMakesABuyerAndBringsTheReferrersStartGift(): void
    {
        $this->referralProgram(overrides: ['referral_start_referrer' => 20000, 'referral_start_when' => 'purchase']);
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $this->ali->forceFill(['referred_by' => $sara->id])->save();
        self::assertFalse(Order::keptPurchases()->where('user_id', $this->ali->id)->exists());
        $this->charge(4, '20000');

        $this->monthOver();

        self::assertTrue(Order::keptPurchases()->where('user_id', $this->ali->id)->exists(), 'a buyer: the wheel\'s buyers-only rule, the referral alerts and gifts count them');
        self::assertSame('20000.00', $sara->balance(), 'their first purchase with a price: the referrer\'s start gift');
        self::assertSame(0, ReferralCommission::query()->count(), 'never a commission');
    }

    public function testAMonthOfUsageGatheredBeforeAPurchaseIsPaidInTheSameSecondComesBeforeIt(): void
    {
        $purchase = $this->purchaseOrder($this->ali, $this->plan(['name' => 'یک‌ماهه'], $this->server), $this->server);
        $this->charge(4, '20000');

        $month = $this->monthOver();
        $this->paidByCard($purchase);

        self::assertSame([false, true], [OrderService::boughtBefore($month, withPrice: true), OrderService::boughtBefore($purchase, withPrice: true)]);
        self::assertFalse(OrderService::boughtBefore($purchase), 'usage is no purchase for the first-purchase price');
    }

    public function testAMonthUnderAGbOfUsageMakesNoBuyerNorADrawEntryAndTheFirstOverItDoes(): void
    {
        $this->referralProgram(overrides: ['referral_start_referrer' => 20000, 'referral_start_when' => 'purchase']);
        $this->lotteryOn();
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $this->ali->forceFill(['referred_by' => $sara->id])->save();
        $window = now()->copy()->subMinute();
        $lottery = $this->service(Lottery::class);

        // A few MB, the service deleted at once: the month closes with a bill of 100 Toman.
        $this->charge(0, '100', now()->subHour(), bytes: 20 * 1024 ** 2);
        $rollup = $this->service(UsageRollup::class);
        $service = $this->service->getAttributes();
        Subscription::query()->whereKey($this->service->id)->delete();
        self::assertCount(1, $rollup->closeFor($this->ali));

        self::assertFalse(Order::keptPurchases()->where('user_id', $this->ali->id)->exists());
        self::assertSame('0.00', $sara->balance(), 'no start gift for a bill of 100 Toman');
        self::assertSame([], $lottery->entries($window, now()->addMinute()), 'nor a draw entry');

        Subscription::query()->insert($service);
        $this->charge(1, '5000');
        $this->monthOver();

        self::assertTrue(Order::keptPurchases()->where('user_id', $this->ali->id)->exists());
        self::assertSame('20000.00', $sara->balance(), 'the first month of a GB is their first purchase, whatever came before');
        self::assertSame([$this->ali->id => 1], $lottery->entries($window, now()->addMinute()));
    }

    public function testAUsageServiceMadeAtNoFeeIsNoFirstPurchase(): void
    {
        $free = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '0.00']);

        self::assertFalse(Order::boughtBy($this->ali->id)->exists(), 'it bought nothing yet: first-purchase prices and codes stay theirs');
        self::assertFalse(Order::keptPurchases()->whereKey($free->id)->exists());

        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $this->purchaseOrder($sara, $this->usagePlan($this->server, ['name' => 'مصرفی با هزینه ساخت', 'price' => '5000.00']), $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '5000.00']);
        $reza = $this->customer(['telegram_id' => 9292, 'first_name' => 'Reza']);
        $this->purchaseOrder($reza, $this->plan(['name' => 'رایگان', 'price' => '0.00'], $this->server), $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '0.00']);

        self::assertTrue(Order::boughtBy($sara->id)->exists(), 'a creation fee paid: a purchase');
        self::assertTrue(Order::boughtBy($reza->id)->exists(), 'a free plan by the term: a purchase, as ever');
    }

    public function testACreationFeeWaivedForAFirstPurchaseIsWaivedOnce(): void
    {
        $plan = $this->usagePlan($this->server, ['name' => 'مصرفی با هزینه ساخت', 'price' => '5000.00', 'first_purchase_price' => '0.00']);
        $pricing = $this->service(Pricing::class);
        $code = $this->discountCode('FIRST', 100, ['first_purchase_only' => true]);

        $offer = $pricing->purchase($this->ali, $plan, $this->server);
        self::assertSame(['0.00', OrderPricing::FirstPurchase], [$offer->amount(), $offer->pricing]);
        $this->purchaseOrder($this->ali, $plan, $this->server, ['status' => OrderStatus::Fulfilled] + $offer->attributes());

        $again = $pricing->purchase($this->ali, $plan, $this->server);
        self::assertSame(['5000.00', OrderPricing::Regular], [$again->amount(), $again->pricing], 'the first one had it: the fee is asked');

        // The same by a code that takes the whole fee of a plan with no first-purchase price.
        $sara = $this->customer(['telegram_id' => 9191, 'first_name' => 'Sara']);
        $priced = $this->usagePlan($this->server, ['name' => 'مصرفی با کد', 'price' => '5000.00']);
        $coded = $pricing->purchase($sara, $priced, $this->server, $code->code);
        self::assertSame('0.00', $coded->amount());
        $this->purchaseOrder($sara, $priced, $this->server, ['status' => OrderStatus::Fulfilled] + $coded->attributes());
        self::assertTrue(Order::boughtBy($sara->id)->exists());
        $this->expectException(DiscountCodeRefusedException::class);
        $pricing->purchase($sara, $priced, $this->server, $code->code);
    }

    /** The month over: Aban's charges gathered (UsageRollup::due()) into the one order made. */
    private function monthOver(): Order
    {
        $made = $this->service(UsageRollup::class)->due();
        self::assertCount(1, $made);

        return $made[0]->refresh();
    }

    /** A charge of the service at `$at` — in Aban, the month before, by default. */
    private function charge(int $gb, string $amount, ?Carbon $at = null, int $bytes = 0): void
    {
        $charge = new UsageCharge();
        $charge->forceFill([
            'bot_id' => CurrentBot::id(),
            'user_id' => $this->ali->id,
            'subscription_id' => $this->service->id,
            'server_id' => $this->server->id,
            'bytes' => $gb * Traffic::GIGABYTE + $bytes,
            'amount' => $amount,
            'gb_price' => '5000.00',
            'created_at' => $at ?? JalaliMonth::now()->previous()->start->copy()->addDays(3),
        ])->save();
    }
}
