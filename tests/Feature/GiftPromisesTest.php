<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\EarlyGifts;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Services\EarlyRenewals;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * What an order made now would be promised (GiftPromises): each kind of gift worked out for the plan, the server and what
 * is paid, one that cannot be given left out; which offers hold — running, naming the plan, for a first purchase, for an
 * early renewal, with a use left —; the pick of a choice; an agent's traffic; and a page of plans read once. And what an
 * early renewal is told to bring (EarlyRenewals).
 */
final class GiftPromisesTest extends DatabaseTestCase
{
    use GiftRows;

    private const DAYS = ['kind' => GiftKind::Days, 'amount' => '5'];
    private const TRAFFIC = ['kind' => GiftKind::Traffic, 'amount' => '10'];
    private const DEVICES = ['kind' => GiftKind::Devices, 'amount' => '1'];
    private const WALLET = ['kind' => GiftKind::Wallet, 'amount' => '20000'];
    private const CODE = ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'max_amount' => '50000', 'code_days' => 30];

    private Server $server;
    private User $ali;
    /** 120,000 Toman for 30 days, 30 GB and one device. */
    private Plan $month;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->ali = $this->customer();
        $this->month = $this->plan([], $this->server);
    }

    public function testEveryKindIsWorkedOutForThePlanAndAddedToThePackage(): void
    {
        $free = $this->plan(['name' => 'یک‌هفته‌ای', 'price' => '40000.00', 'duration_hours' => 168, 'traffic_gb' => 5, 'is_active' => false], $this->server);
        $this->giftOfferRow('همه با هم', [self::DAYS, self::TRAFFIC, self::DEVICES, self::WALLET, ['kind' => GiftKind::Service, 'plan_id' => $free->id], self::CODE]);

        $promise = $this->promised();

        self::assertSame(['۵ روز زمان اضافه', '۱۰ گیگابایت حجم اضافه', '۱ کاربر اضافه', '۲۰٬۰۰۰ تومان شارژ کیف پول', 'سرویس رایگان «یک‌هفته‌ای»', 'کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی'], self::words($promise));
        self::assertEquals(new Package(35 * 24, 40 * Traffic::GIGABYTE, 2), $promise->added($this->month->package()), 'the days, traffic and devices are the service\'s own');
        self::assertSame(['20000.00', '40000.00'], [$promise->certain()[3]->worth, $promise->certain()[4]->worth], 'what the wallet and the free service cost the shop');
        self::assertTrue($this->promised(user: null)->certain() == $promise->certain(), 'a visitor reads the same');
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string> $expected
     */
    #[DataProvider('percents')]
    public function testAPercentIsOfThePlansTrafficAndOfWhatIsPaid(array $item, string $amount, float $gb, array $expected): void
    {
        $this->giftOfferRow(items: [$item]);
        $this->month->forceFill(['traffic_gb' => $gb])->save();

        $promise = $this->promised(amount: $amount);

        self::assertSame($expected, array_map(static fn(GiftLine $line): string => $line->kind === GiftKind::Traffic ? (string) $line->bytes : (string) $line->amount, $promise->certain()));
    }

    /** @return iterable<string, array{array<string, mixed>, string, float, list<string>}> */
    public static function percents(): iterable
    {
        $traffic = static fn(int $percent): array => ['kind' => GiftKind::Traffic, 'amount' => (string) $percent, 'percent' => true];
        $wallet = static fn(int $percent, ?string $max = null): array => ['kind' => GiftKind::Wallet, 'amount' => (string) $percent, 'percent' => true, 'max_amount' => $max];
        yield 'a third of 10 GB, to a hundredth' => [$traffic(33), '120000', 10, [(string) Traffic::bytesOfGb(3.3)]];
        yield 'of half a GB' => [$traffic(15), '120000', 0.5, [(string) Traffic::bytesOfGb(0.08)]];
        yield 'nothing a hundredth of a GB can say' => [$traffic(1), '120000', 0.3, []];
        yield 'of what is paid, whole Toman rounded down' => [$wallet(7), '119999', 30, ['8399.00']];
        yield 'no more than its ceiling' => [$wallet(50, '15000'), '120000', 30, ['15000.00']];
        yield 'under its ceiling' => [$wallet(10, '15000'), '120000', 30, ['12000.00']];
        yield 'less than a Toman is nothing' => [$wallet(1), '99', 30, []];
        yield 'all of it' => [$wallet(100), '120000', 30, ['120000.00']];
    }

    public function testWalletCreditOfAllTheOffersTogetherIsNeverMoreThanWhatIsPaid(): void
    {
        $this->giftOfferRow('یک', [['amount' => '70000'] + self::WALLET]);
        $this->giftOfferRow('دو', [['amount' => '90000'] + self::WALLET, self::DAYS]);
        $this->giftOfferRow('سه', [self::WALLET]);

        self::assertSame(['۷۰٬۰۰۰ تومان شارژ کیف پول', '۵۰٬۰۰۰ تومان شارژ کیف پول', '۵ روز زمان اضافه'], self::words($this->promised()), 'the second cut to what is left, the third with nothing left out');
        self::assertSame(['۳۰٬۰۰۰ تومان شارژ کیف پول', '۵ روز زمان اضافه'], self::words($this->promised(amount: '30000')));
    }

    public function testAnOrderThatCostsNothingEarnsNoMoneyCodeOrFreeService(): void
    {
        $free = $this->plan(['name' => 'یک‌هفته‌ای'], $this->server);
        $this->giftOfferRow(items: [self::DAYS, self::WALLET, self::CODE, ['kind' => GiftKind::Service, 'plan_id' => $free->id]]);

        self::assertSame(['۵ روز زمان اضافه'], self::words($this->promised(amount: '0')));
    }

    public function testNothingIsAddedToWhatThePlanLeavesWithoutALimit(): void
    {
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC, self::DEVICES]);

        foreach ([
            'no end' => [['duration_hours' => 0], ['۱۰ گیگابایت حجم اضافه', '۱ کاربر اضافه']],
            'unlimited traffic' => [['traffic_gb' => 0], ['۵ روز زمان اضافه', '۱ کاربر اضافه']],
            'any number of devices' => [['ip_limit' => 0], ['۵ روز زمان اضافه', '۱۰ گیگابایت حجم اضافه']],
        ] as $what => [$plan, $expected]) {
            self::assertSame($expected, self::words($this->promised($this->plan($plan, $this->server))), $what);
        }
        FakeProvider::$capabilities = new Capabilities(inbounds: true);
        self::assertSame(['۵ روز زمان اضافه', '۱۰ گیگابایت حجم اضافه'], self::words($this->promised()), 'a panel that holds no service to its devices');
    }

    public function testAPlanPaidAsItIsUsedGetsNoGiftAndAPackagePanelsOnlyWhatIsNotOnTheService(): void
    {
        $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC, self::DEVICES, self::WALLET, self::CODE]);
        self::assertTrue($this->promised($this->plan(['billing' => PlanBilling::Usage, 'gb_price' => '1000.00', 'price' => '0.00'], $this->server))->isEmpty(), 'charged as it is used');

        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakePackageDriver());
        try {
            $packages = $this->fakeServer('فروشنده', ['driver' => FakePackageDriver::KEY]);
            self::assertSame(['۲۰٬۰۰۰ تومان شارژ کیف پول', 'کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی'], self::words($this->promised(server: $packages)), 'its package is what it is');
        } finally {
            $registry->unregister(FakePackageDriver::KEY);
        }
    }

    public function testDaysThatWouldEndTheServicePastTheLastDayTheShopKeepsAreLeftOut(): void
    {
        $this->giftOfferRow('هدیه', [['amount' => '20'] + self::DAYS, self::TRAFFIC]);
        $days = (int) floor((LocalTime::last()->getTimestamp() - now()->getTimestamp()) / 86400);
        self::assertSame(['۲۰ روز زمان اضافه', '۱۰ گیگابایت حجم اضافه'], self::words($this->promised($this->plan(['duration_hours' => ($days - 21) * 24], $this->server))));
        $long = $this->plan(['duration_hours' => ($days - 10) * 24], $this->server);
        self::assertSame(['۱۰ گیگابایت حجم اضافه'], self::words($this->promised($long)), 'the days alone: the plan is sold as it was');

        // Two offers' days together, and a renewal's added to what the service has left.
        $this->giftOfferRow('هدیه دو', [self::DAYS]);
        self::assertSame(['۱۰ گیگابایت حجم اضافه', '۵ روز زمان اضافه'], self::words($this->promised($long)), 'five more fit where twenty did not');
        GiftOffer::query()->update(['on_renewal' => true]);
        $service = $this->subscription($this->ali, $this->month, $this->server, 'ali_1', ['expires_at' => LocalTime::last()->subDays(42)]);
        self::assertSame(['۱۰ گیگابایت حجم اضافه', '۵ روز زمان اضافه'], self::words($this->promisedRenewal($service)));
    }

    public function testAFreeServiceIsOneThatCanBeDeliveredNow(): void
    {
        $given = $this->plan(['name' => 'هدیه', 'is_active' => false], $this->server);
        $offer = $this->giftOfferRow(items: [['kind' => GiftKind::Service, 'plan_id' => $given->id]]);
        self::assertSame(['سرویس رایگان «هدیه»'], self::words($this->promised()), 'off sale, still given');

        foreach (['kept from the shop' => ['hidden_by_owner' => true], 'paid as it is used' => ['billing' => PlanBilling::Usage], 'of no end the shop keeps' => ['duration_hours' => 24 * 40000]] as $why => $columns) {
            $given->forceFill($columns)->save();
            self::assertTrue($this->promised()->isEmpty(), $why);
            $given->forceFill(['hidden_by_owner' => false, 'billing' => PlanBilling::Term, 'duration_hours' => 720])->save();
        }
        $given->servers()->delete();
        self::assertTrue($this->promised()->isEmpty(), 'no server delivers it');
        $given->delete();
        self::assertNull($offer->items()->sole()->plan_id);
        self::assertTrue($this->promised()->isEmpty(), 'deleted');
    }

    public function testOnlyTheRunningOffersThatNameThePlanHold(): void
    {
        $category = $this->category();
        $other = $this->plan(['name' => 'دیگر', 'category_id' => $category->id], $this->server);
        $this->giftOfferRow('همه', [self::DAYS]);
        $this->giftOfferRow('یک‌ماهه', [self::DAYS], ['plan_ids' => [$this->month->id]]);
        $this->giftOfferRow('دسته', [self::DAYS], ['category_ids' => [$category->id]]);
        $this->giftOfferRow('خاموش', [self::DAYS], ['enabled' => false]);
        $this->giftOfferRow('تمام‌شده', [self::DAYS], ['ends_at' => '2026-12-10 12:00:00']);
        $this->giftOfferRow('شروع‌نشده', [self::DAYS], ['starts_at' => '2026-12-10 12:00:01']);
        $this->giftOfferRow('در جریان', [self::DAYS], ['starts_at' => '2026-12-10 12:00:00', 'ends_at' => '2026-12-10 12:00:01']);
        $this->giftOfferRow('تمدید', [self::DAYS], ['on_purchase' => false, 'on_renewal' => true]);

        self::assertSame(['همه', 'یک‌ماهه', 'در جریان'], self::names($this->promised()), 'every offer that holds, together');
        self::assertSame(['همه', 'دسته', 'در جریان'], self::names($this->promised($other)));
        self::assertSame(['تمدید'], self::names($this->promisedRenewal($this->subscription($this->ali, $this->month, $this->server, 'ali_1'))));
        self::assertSame((30 + 3 * 5) * 24, $this->promised()->added($this->month->package())->hours, 'their days added up');
    }

    public function testAnAgentWhoGoesWithoutTheShopsPerksGetsNone(): void
    {
        $this->giftOfferRow();
        $agent = $this->agent(overrides: ['telegram_id' => self::AGENT_TELEGRAM_ID]);
        self::assertFalse($this->promised(user: $agent)->isEmpty());
        $this->botSettings('agent_perks', ['agents_without_perks' => true]);
        self::assertTrue($this->promised(user: $agent)->isEmpty());
        self::assertFalse($this->promised()->isEmpty(), 'a customer has them as before');
    }

    public function testAnOfferForAFirstPurchaseIsANewcomersAlone(): void
    {
        $this->giftOfferRow('اولین خرید', [self::DAYS], ['first_purchase_only' => true]);
        $this->giftOfferRow('همیشه', [self::DAYS]);

        self::assertSame(['اولین خرید', 'همیشه'], self::names($this->promised(user: null)), 'a visitor');
        $pending = $this->purchaseOrder($this->ali, $this->month, $this->server);
        self::assertSame(['اولین خرید', 'همیشه'], self::names($this->promised()), 'nothing paid yet');
        $pending->forceFill(['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()])->save();
        self::assertSame(['همیشه'], self::names($this->promised()));
        $sara = $this->customer(['telegram_id' => 77]);
        $sara->forceFill(['bought_elsewhere_at' => now()])->save();
        self::assertSame(['همیشه'], self::names($this->promised(user: $sara)), 'one who bought in the shop moved from');
        GiftOffer::query()->update(['on_renewal' => true]);
        self::assertSame(['همیشه'], self::names($this->promisedRenewal($this->subscription($sara, $this->month, $this->server, 'sara_1'))), 'a renewal is no first purchase');
    }

    public function testAnOfferWithACapHoldsWhileItHasAUseLeft(): void
    {
        $offer = $this->giftOfferRow(items: [self::DAYS, self::WALLET], overrides: ['max_uses' => 2]);
        $sara = $this->customer(['telegram_id' => 77]);
        $reza = $this->customer(['telegram_id' => 78]);
        self::assertTrue($this->promised()->deals[0]->capped);

        // Sara's unpaid order holds a use — for others; both its gifts are one use.
        $first = $this->holding($sara, $offer, OrderStatus::Pending);
        $second = $this->holding($reza, $offer, OrderStatus::Processing);
        self::assertTrue($this->promised()->isEmpty(), 'both uses are held');
        self::assertTrue($this->promised(user: null)->isEmpty());
        self::assertFalse($this->promised(user: $sara)->isEmpty(), 'her own unpaid order never counts against her');
        self::assertTrue($this->promised(user: $reza)->isEmpty(), 'his is paid');

        foreach ([OrderStatus::Cancelled, OrderStatus::Refunded] as $status) {
            $first->forceFill(['status' => $status])->save();
            self::assertFalse($this->promised()->isEmpty(), "{$status->value}: its use is back");
        }
        $second->gifts()->update(['status' => OrderGiftStatus::Given->value]);
        $second->forceFill(['status' => OrderStatus::Refunded])->save();
        $first->gifts()->update(['status' => OrderGiftStatus::Given->value]);
        self::assertTrue($this->promised()->isEmpty(), 'given and kept, each is a use whatever its order came to');
        $second->gifts()->update(['status' => OrderGiftStatus::TakenBack->value]);
        self::assertFalse($this->promised()->isEmpty(), 'taken back, it is no use');
    }

    public function testACapForEachCustomerCountsTheirOwnOrders(): void
    {
        $offer = $this->giftOfferRow(overrides: ['per_user' => 1]);
        $this->holding($this->customer(['telegram_id' => 77]), $offer, OrderStatus::Fulfilled, OrderGiftStatus::Given);
        self::assertFalse($this->promised()->isEmpty());
        $own = $this->holding($this->ali, $offer, OrderStatus::Pending);
        self::assertFalse($this->promised()->isEmpty(), 'unpaid, it holds none against them');
        $own->forceFill(['status' => OrderStatus::Failed])->save();
        self::assertTrue($this->promised()->isEmpty(), 'paid, waiting for support: its use is held');
        self::assertFalse($this->promised(user: null)->isEmpty(), 'a visitor has used none');
    }

    public function testAChoiceGivesTheFirstUntilAnotherIsPickedWithTheSameKey(): void
    {
        $offer = $this->giftOfferRow(items: [self::DAYS, self::TRAFFIC, self::WALLET], overrides: ['mode' => GiftMode::Choice]);
        [$days, $traffic, $wallet] = $offer->items->modelKeys();

        $promise = $this->promised();
        self::assertSame([$days, ['۵ روز زمان اضافه']], [$promise->deals[0]->picked, self::words($promise)]);
        self::assertCount(3, $promise->deals[0]->lines, 'every one of them shown');
        $picked = $this->promised(ask: new GiftAsk([$traffic]));
        self::assertSame([$traffic, ['۱۰ گیگابایت حجم اضافه'], $promise->key()], [$picked->deals[0]->picked, self::words($picked), $picked->key()], 'what is shown does not change with the pick');
        self::assertSame($days, $this->promised(ask: new GiftAsk([999]))->deals[0]->picked, 'none of its own: the first');
        // The first cannot be given with this plan: the next is.
        self::assertSame($traffic, $this->promised($this->plan(['duration_hours' => 0], $this->server))->deals[0]->picked);
        $offer->items()->whereKey($wallet)->update(['amount' => '30000']);
        self::assertNotSame($promise->key(), $this->promised()->key(), 'a gift that changed is another promise');
    }

    public function testALuckyBoxPromisesNothingSurelyAndTakesTheRoomOfItsHeaviest(): void
    {
        $offer = $this->giftOfferRow('جعبه شانس', [['weight' => 9] + self::DAYS, ['amount' => '100000'] + self::WALLET], ['mode' => GiftMode::Random]);
        $this->giftOfferRow('اعتبار', [['amount' => '50000'] + self::WALLET]);

        $promise = $this->promised();

        self::assertSame(['۲۰٬۰۰۰ تومان شارژ کیف پول'], self::words($promise), 'the most the box may draw is out of what the others give');
        self::assertSame([[9, 1], null], [array_map(static fn(GiftLine $line): int => $line->weight, $promise->deals[0]->lines), $promise->deals[0]->picked]);
        self::assertEquals($this->month->package(), $promise->added($this->month->package()));
        $offer->items()->where('sort', 0)->update(['weight' => 5]);
        self::assertSame($promise->key(), $this->promised()->key(), 'its odds are the shop\'s own: no checkout shows them');
    }

    public function testTheKeyIsOfWhatACheckoutShowsAlone(): void
    {
        $free = $this->plan(['name' => 'هفتگی', 'price' => '40000.00', 'is_active' => false], $this->server);
        $offer = $this->giftOfferRow('یک', [['kind' => GiftKind::Service, 'plan_id' => $free->id], self::CODE], ['ends_at' => now()->addDays(3)]);
        $key = $this->promised()->key();

        $free->forceFill(['price' => '40100.00'])->save();
        self::assertSame($key, $this->promised()->key(), 'what a free service costs the shop is not shown');

        $keys = [$key];
        foreach ([
            static fn() => $free->forceFill(['name' => 'یک‌هفته‌ای'])->save(),
            static fn() => $offer->items()->where('kind', GiftKind::Code->value)->update(['code_days' => 10]),
            static fn() => $offer->forceFill(['first_purchase_only' => true])->save(),
            static fn() => $offer->forceFill(['ends_at' => now()->addDays(2)])->save(),
        ] as $change) {
            $change();
            $keys[] = $this->promised()->key();
        }
        self::assertCount(5, array_unique($keys), 'its plan by its name, a code\'s days, for a first purchase, until when');
    }

    public function testAnEarlyRenewalIsOneWithEnoughOfThePeriodInUseLeftAndNothingAhead(): void
    {
        $this->giftOfferRow('زودهنگام', [self::DAYS], ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 5]);
        $made = 100;
        $held = function (array $state) use (&$made): bool {
            return !$this->promisedRenewal($this->subscription($this->ali, $this->month, $this->server, 'ali_' . ++$made, $state))->isEmpty();
        };

        self::assertTrue($held(['expires_at' => now()->addDays(5)]), 'five whole days');
        self::assertFalse($held(['expires_at' => now()->addDays(5)->subSecond()]), 'a second short of them');
        self::assertFalse($held(['starts_at' => null, 'expires_at' => null]), 'its clock has not started');
        self::assertFalse($held(['expires_at' => now()->addDays(20), 'download_bytes' => 30 * Traffic::GIGABYTE]), 'its traffic ran out: it is over');
        self::assertFalse($held(['expires_at' => null, 'duration_hours' => 0]), 'it never ends');

        $service = $this->mirrored($this->subscription($this->ali, $this->month, $this->server, 'ali_1', ['expires_at' => now()->addDays(20)]));
        self::assertFalse($this->promisedRenewal($service)->isEmpty());
        $this->renew($service);
        self::assertTrue($this->promisedRenewal($service)->isEmpty(), 'with a renewal ahead the next one is no early one');
        // The period in use is what counts, not the one queued behind it: once that is over the renewal's own is in use.
        Carbon::setTestNow('2026-12-31 12:00:00');
        self::assertFalse($this->promisedRenewal($service->refresh())->isEmpty(), 'the renewal\'s period is in use, twenty-nine days of it left');
    }

    public function testWhatAnEarlyRenewalBringsIsToldUntilTheFirstOfItsOffersGoes(): void
    {
        $early = ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 4];
        $service = $this->subscription($this->ali, $this->month, $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]);
        $this->giftOfferRow('همیشه', [self::TRAFFIC], ['on_purchase' => false, 'on_renewal' => true]);
        self::assertNull($this->early($service), 'what a renewal brings at any time is no reason to hurry');

        $this->giftOfferRow('زودهنگام', [self::DAYS], $early);
        self::assertSame([['۵ روز زمان اضافه'], '2026-12-16 12:00:00'], $this->early($service), 'while four of its ten days are left');
        $this->giftOfferRow('زودتر', [self::WALLET], ['early_days' => 6] + $early);
        self::assertSame([['۵ روز زمان اضافه', '۲۰٬۰۰۰ تومان شارژ کیف پول'], '2026-12-14 12:00:00'], $this->early($service), 'both, by the sooner');
        $ends = $this->giftOfferRow('کوتاه', [self::DEVICES], ['ends_at' => now()->addDays(2)] + $early);
        self::assertSame('2026-12-12 12:00:00', $this->early($service)[1], 'an offer that ends before that day is told by its own end');
        Carbon::setTestNow('2026-12-12 12:00:01');
        self::assertSame('2026-12-14 12:00:00', $this->early($service)[1], "over: «{$ends->name}» is told no more");

        $this->cardPayment($this->purchaseOrder($this->ali, $this->month, $this->server, ['type' => OrderType::Renewal, 'subscription_id' => $service->id]), $this->cardMethod(), ['status' => PaymentStatus::AwaitingReview]);
        self::assertNull($this->early($service), 'a renewal waits for support');
    }

    public function testAServiceWithoutAPlanIsToldWhatEveryPlanItMayPickBrings(): void
    {
        $service = $this->subscription($this->ali, $this->month, $this->server, 'ali_1', ['plan_id' => null, 'expires_at' => now()->addDays(20)]);
        $half = $this->plan(['name' => 'نصف', 'price' => '60000.00', 'traffic_gb' => 15], $this->server);
        $early = ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 5];
        $percent = ['kind' => GiftKind::Traffic, 'amount' => '10', 'percent' => true];
        $this->giftOfferRow('همه', [self::DAYS, $percent], $early);
        $this->giftOfferRow('جعبه', [self::DAYS, $percent], ['mode' => GiftMode::Random] + $early);
        $this->giftOfferRow('یک پلن', [self::WALLET], ['plan_ids' => [$half->id], 'category_ids' => []] + $early);

        self::assertSame(['۵ روز زمان اضافه'], $this->early($service)[0] ?? null, 'not a share of a plan not picked yet, a box that differs, nor what one of them brings');
        $this->customServicesOn([$this->server]);
        self::assertNull($this->early($service), 'a package they build comes with none');
    }

    public function testAPageOfServicesIsToldItsEarlyGiftsInAsManyQueriesAsOne(): void
    {
        $services = array_map(fn(int $n): Subscription => $this->subscription($this->ali, $this->month, $this->server, "ali_{$n}", ['expires_at' => now()->addDays(3 + $n)] + ($n % 2 === 0 ? [] : ['plan_id' => null])), range(0, 5));
        $told = function (array $services): array {
            $gifts = [];
            $page = Subscription::query()->with(['plan', 'server', 'user'])->findMany(array_map(static fn(Subscription $service): int => $service->id, $services));
            $queries = $this->queriesOf(function () use ($page, &$gifts): void {
                $gifts = $this->service(EarlyRenewals::class)->among($page);
            });

            return [array_values(array_map(static fn(?EarlyGifts $early): bool => $early !== null, $gifts)), count($queries)];
        };
        self::assertSame([array_fill(0, 6, false), 1], $told($services), 'no offer: one query');

        $this->giftOfferRow(items: [self::DAYS, self::WALLET], overrides: ['on_renewal' => true, 'early_days' => 5]);
        // The shop's settings are read once for a request.
        $this->early($services[4]);
        self::assertSame([[true], 6], $told([$services[4]]), 'and little for the one a screen shows');
        [, $two] = $told([$services[4], $services[5]]);
        self::assertSame([[false, false, true, true, true, true], $two], $told($services), 'five whole days left or more, with a plan or without');
    }

    public function testInAnAgentsShopItsTrafficCoversThePlanAndEveryGiftTogether(): void
    {
        $bot = $this->agentBot(traffic: 45);
        CurrentBot::run($bot, function () use ($bot): void {
            $plan = $this->plan([], $this->server);
            $small = $this->plan(['name' => 'کوچک', 'traffic_gb' => 5], $this->server);
            $big = $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0], $this->server);
            $sara = $this->customer(['telegram_id' => 77]);
            $this->giftOfferRow('حجم', [self::TRAFFIC]);
            $this->giftOfferRow('سرویس', [['kind' => GiftKind::Service, 'plan_id' => $small->id]]);
            $this->giftOfferRow('بی‌حجم', [self::DAYS, ['kind' => GiftKind::Service, 'plan_id' => $big->id]]);

            self::assertSame(['۱۰ گیگابایت حجم اضافه', 'سرویس رایگان «کوچک»', '۵ روز زمان اضافه'], self::words($this->promised($plan, $sara)), 'thirty, ten and five: all it has — never unlimited traffic');
            $this->traffic($bot, 44);
            self::assertSame(['۱۰ گیگابایت حجم اضافه', '۵ روز زمان اضافه'], self::words($this->promised($plan, $sara)), 'a GB short for the free service');
            $this->traffic($bot, 35);
            self::assertSame(['سرویس رایگان «کوچک»', '۵ روز زمان اضافه'], self::words($this->promised($plan, $sara)), 'ten do not fit, five do');
            $this->traffic($bot, 20);
            self::assertSame(['۵ روز زمان اضافه'], self::words($this->promised($plan, $sara)));
        });
        self::assertTrue($this->promised()->isEmpty(), 'the main shop has offers of its own');
    }

    public function testARenewalInAnAgentsShopCountsTheTrafficOfTheRenewalItReplaces(): void
    {
        $bot = $this->agentBot(traffic: 60);
        CurrentBot::run($bot, function () use ($bot): void {
            $plan = $this->plan([], $this->server);
            $service = $this->mirrored($this->subscription($this->customer(['telegram_id' => 77]), $plan, $this->server, 'sara_1'));
            $this->renew($service);
            $this->giftOfferRow('حجم', [self::TRAFFIC], ['on_renewal' => true]);
            self::assertSame(30, (int) ($bot->trafficBalance() / Traffic::GIGABYTE));
            self::assertSame(['۱۰ گیگابایت حجم اضافه'], self::words($this->promisedRenewal($service, $plan)), 'thirty left and thirty of the renewal it replaces');
            $this->traffic($bot, 9);
            self::assertTrue($this->promisedRenewal($service, $plan)->isEmpty(), 'thirty-nine: the plan and nine');
        });
    }

    public function testAPageOfPlansReadsTheOffersTheReaderAndTheirUsesOnce(): void
    {
        $holland = $this->sellingServer('هلند');
        $plans = [$this->month, ...array_map(fn(int $n): Plan => $this->plan(['name' => "پلن {$n}"], [$this->server, $holland]), range(1, 6))];
        $browse = function (array $plans): array {
            $selector = $this->service(ServerSelector::class);
            $quotes = $choices = [];
            foreach ($plans as $plan) {
                $quotes[$plan->id] = $this->service(Pricing::class)->purchase($this->ali, $plan);
                $choices[$plan->id] = $selector->choices($plan);
            }
            $promises = [];
            $queries = $this->queriesOf(function () use ($plans, $quotes, $choices, &$promises): void {
                $promises = $this->service(GiftPromises::class)->browse($this->ali, $plans, $quotes, $choices);
            });

            return [$promises, count($queries)];
        };

        [$none, $cost] = $browse($plans);
        self::assertSame([7, 1], [count($none), $cost], 'no offer: one query, and a promise of nothing for each plan');
        self::assertTrue($none[$this->month->id][$this->server->id]->isEmpty());

        $this->giftOfferRow('یک', [self::DAYS, self::WALLET], ['per_user' => 1]);
        $this->giftOfferRow('دو', [self::TRAFFIC], ['first_purchase_only' => true]);
        [, $one] = $browse([$this->month]);
        [$promises, $seven] = $browse($plans);
        self::assertSame($one, $seven, 'as many for seven plans as for one');
        self::assertLessThanOrEqual(4, $one);
        foreach ($plans as $plan) {
            foreach ($promises[$plan->id] as $promise) {
                self::assertSame($this->promised($plan)->key(), $promise->key(), 'what its own checkout shows');
            }
        }
        self::assertSame([$this->server->id, $holland->id], array_keys($promises[$plans[1]->id]));
    }

    public function testThePlansAServiceIsRenewedOnReadOnceEachItsOwnPromise(): void
    {
        $half = $this->plan(['name' => 'نصف', 'price' => '60000.00'], $this->server);
        $this->giftOfferRow(items: [['kind' => GiftKind::Wallet, 'amount' => '10', 'percent' => true]], overrides: ['on_renewal' => true]);
        $service = $this->subscription($this->ali, $this->month, $this->server, 'ali_1');
        $quotes = [];
        foreach ([$this->month, $half] as $plan) {
            $quotes[$plan->id] = $this->service(Pricing::class)->renewal($this->ali, $service, $plan);
        }

        $promises = $this->service(GiftPromises::class)->renewals($this->ali, $service, [$this->month, $half], $quotes);

        self::assertSame([['۱۲٬۰۰۰ تومان شارژ کیف پول'], ['۶٬۰۰۰ تومان شارژ کیف پول']], [self::words($promises[$this->month->id]), self::words($promises[$half->id])]);
    }

    /**
     * @param \Closure(): mixed $work
     * @return list<string> The statements `$work` ran
     */
    private function queriesOf(\Closure $work): array
    {
        // The change feed counts what the setup wrote before the next statement: that one is not the work's.
        $this->db()->select('select 1');
        $queries = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        }, $work);

        return $queries;
    }

    /** What a purchase of the plan is promised, at 120,000 Toman unless another amount is paid. */
    private function promised(?Plan $plan = null, ?User $user = new User(), string $amount = '120000', ?GiftAsk $ask = null, ?Server $server = null): GiftPromise
    {
        $user = $user !== null && !$user->exists ? $this->ali : $user;
        $plan = ($plan ?? $this->month)->refresh();

        return $this->service(GiftPromises::class)->purchase($user, $plan, $server ?? $this->server, new Quote($amount, OrderPricing::Regular), $ask);
    }

    /**
     * What renewing the service early is told to bring, and until when; null for nothing.
     *
     * @return array{list<string>, string}|null
     */
    private function early(Subscription $service): ?array
    {
        $early = $this->service(EarlyRenewals::class)->of($service->refresh());

        return $early === null ? null : [self::words($early->promise), $early->until->toDateTimeString()];
    }

    private function promisedRenewal(Subscription $service, ?Plan $plan = null): GiftPromise
    {
        return $this->service(GiftPromises::class)->renewal($service->user, $service, $plan ?? $this->month, new Quote('120000', OrderPricing::Regular));
    }

    /** An order of the customer's that was promised the offer's gifts, each in `$gift`'s status. */
    private function holding(User $user, GiftOffer $offer, OrderStatus $status, OrderGiftStatus $gift = OrderGiftStatus::Promised): Order
    {
        $order = $this->purchaseOrder($user, $this->month, $this->server, ['status' => $status]);
        foreach ($offer->items as $item) {
            $this->orderGiftRow($order, $item, $gift, ['capped' => true], $offer);
        }

        return $order;
    }

    /** @return list<string> */
    private static function words(GiftPromise $promise): array
    {
        return array_map(static fn(GiftLine $line): string => $line->words(), $promise->certain());
    }

    /** @return list<string> */
    private static function names(GiftPromise $promise): array
    {
        return array_map(static fn(GiftDeal $deal): string => $deal->name, $promise->deals);
    }
}
