<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Subscriptions\DTO\RenewalPreview;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * A renewal with gifts: their days, traffic and devices go where the renewal's own go — by every method, queued behind the
 * period in use or not —, its preview says them, the next renewal that replaces it and its refund take back all it gave,
 * and a refund by what was used counts what was paid for alone.
 */
final class RenewalGiftsTest extends BotTestCase
{
    use GiftRows;

    private User $ali;
    private Server $server;
    /** 120,000 Toman for 30 days, 30 GB and one device. */
    private Plan $month;
    private GiftOffer $offer;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->month = $this->plan([], $this->server);
        $this->offer = $this->giftOfferRow('هدیه تمدید', [
            ['kind' => GiftKind::Days, 'amount' => '5'],
            ['kind' => GiftKind::Traffic, 'amount' => '10'],
            ['kind' => GiftKind::Devices, 'amount' => '1'],
        ], ['on_purchase' => false, 'on_renewal' => true]);
    }

    /** @param array{string, string|null, int, int|null, int, int|null, int} $expected */
    #[DataProvider('methods')]
    public function testEachMethodGivesTheGiftsWithTheRenewalAsItsPreviewSaid(RenewalMethod $method, array $expected): void
    {
        // Ten days left of thirty, and 12 GB of 30 used.
        $service = $this->newService('ali_1', ['expires_at' => '2026-10-20 12:00:00', 'download_bytes' => 12 * Traffic::GIGABYTE]);

        $preview = $this->preview($service, $method);
        self::assertSame(['۵ روز زمان اضافه', '۱۰ گیگابایت حجم اضافه', '۱ کاربر اضافه'], array_map(static fn(GiftLine $line): string => $line->words(), $preview->gifts->certain()));
        self::assertEquals($this->month->package(), $preview->package, 'what is paid for');
        self::assertSame($expected, self::terms($preview->after));

        $order = $this->renewOn($service, $method);

        self::assertSame($expected, self::terms($service));
        self::assertSame([720, 30 * Traffic::GIGABYTE], [$order->delivered_hours, $order->delivered_bytes], 'what was paid for');
        self::assertSame([OrderGiftStatus::Given], $order->gifts()->get()->pluck('status')->unique()->values()->all());
    }

    /** @return iterable<string, array{RenewalMethod, array{string, string|null, int, int|null, int, int|null, int}}> */
    public static function methods(): iterable
    {
        $gb = Traffic::GIGABYTE;
        // The deadline, the end of the period in use, the quota, the traffic queued, the devices now and then, and the days.
        yield 'queued behind the period in use' => [RenewalMethod::Extend, ['2026-11-24 12:00:00', '2026-10-20 12:00:00', 70 * $gb, 40 * $gb, 1, 2, 65 * 24]];
        yield 'its traffic counted afresh' => [RenewalMethod::ResetTraffic, ['2026-11-24 12:00:00', '2026-10-20 12:00:00', 40 * $gb, null, 1, 2, 65 * 24]];
        yield 'its term from now' => [RenewalMethod::ResetTime, ['2026-11-14 12:00:00', null, 70 * $gb, null, 2, null, 35 * 24]];
    }

    public function testTheQueuedPeriodBeginsWithItsGifts(): void
    {
        $service = $this->newService('ali_1', ['expires_at' => '2026-10-20 12:00:00', 'download_bytes' => 12 * Traffic::GIGABYTE]);
        $this->renewOn($service);

        Carbon::setTestNow('2026-10-20 12:05:00');
        $this->service(NextPeriodTask::class)->run();

        $service->refresh();
        self::assertSame([40 * Traffic::GIGABYTE, 0, 2, null], [$service->traffic_limit_bytes, $service->usedBytes(), $service->ip_limit, $service->period_ends_at], 'thirty and ten GB, two devices');
        self::assertSame('2026-11-24 12:00:00', $service->expires_at?->format('Y-m-d H:i:s'));
    }

    public function testTheNextRenewalReplacesItWithAllItGave(): void
    {
        $service = $this->newService('ali_1');
        $before = self::terms($service);
        $first = $this->renewOn($service);
        $replaces = RenewalReplaces::of(CustomerRenewal::ahead($service));
        self::assertSame([35 * 24, 40 * Traffic::GIGABYTE], [$replaces->hours, $first->given_bytes], 'what the customer is warned of: its gifts too');
        $after = self::terms($service);

        $preview = $this->preview($service);
        $second = $this->renewOn($service);

        self::assertSame($after, self::terms($service), 'the same once more, in place of the first');
        self::assertSame($after, self::terms($preview->after));
        self::assertSame([$second->id, [OrderGiftStatus::Given]], [$first->refresh()->replaced_by, $second->gifts()->get()->pluck('status')->unique()->values()->all()]);

        // Without the offer the next one replaces those days and that traffic by the plan's alone.
        $this->offer->forceFill(['enabled' => false])->save();
        $this->renewOn($service);
        self::assertSame([$before[2] + 30 * Traffic::GIGABYTE, 30 * Traffic::GIGABYTE, 60 * 24, 1], [$service->traffic_limit_bytes, $service->next_period_bytes, $service->duration_hours, $service->next_period_ip_limit]);
    }

    public function testItsRefundTakesBackAllItGaveAndARefundByUseCountsWhatWasPaidFor(): void
    {
        $service = $this->newService('ali_1', ['expires_at' => '2026-10-20 12:00:00']);
        $before = self::terms($service);
        $order = $this->renewOn($service);

        $counted = array_values(array_filter($this->service(RefundQuotes::class)->quote($service)->orders, static fn(array $row): bool => $row['order']->id === $order->id));
        self::assertCount(1, $counted);
        self::assertSame(['120000.00', $counted[0]['left'][1]], [$counted[0]['amount'], $counted[0]['left'][0]], 'nothing of what was paid for is used yet');
        self::assertSame([[30 * Traffic::GIGABYTE, 720], [40 * Traffic::GIGABYTE, 35 * 24]], [[$order->delivered_bytes, $order->delivered_hours], [$order->given_bytes, $order->given_hours]]);

        $this->service(PaymentActions::class)->refund($order->payments()->sole(), $this->panelActor(), null);

        self::assertSame($before, self::terms($service->refresh()));
        self::assertSame([OrderStatus::Refunded, [OrderGiftStatus::TakenBack]], [$order->refresh()->status, $order->gifts()->get()->pluck('status')->unique()->values()->all()]);
    }

    public function testDevicesGivenWithThePurchaseLastTheTermItWaitsWith(): void
    {
        $this->offer->forceFill(['on_purchase' => true, 'on_renewal' => false])->save();
        $order = $this->buy($this->ali, $this->month, $this->server);
        $service = $order->subscription()->sole();
        self::assertSame([null, 2], [$service->expires_at, $service->ip_limit], 'waiting for its first connection');

        self::assertSame(2, $this->preview($service)->after->ip_limit);
        $this->renewOn($service);
        self::assertSame([2, 65 * 24], [$service->ip_limit, $service->duration_hours], 'the plan\'s one and the one given, for its whole term');

        // A renewal that starts the term afresh drops them, as devices bought.
        $this->renewOn($service, RenewalMethod::ResetTime);
        self::assertSame([1, 720], [$service->ip_limit, $service->duration_hours]);
        // …and the devices it is given itself last as long.
        $this->offer->forceFill(['on_renewal' => true])->save();
        $this->renewOn($service, RenewalMethod::ResetTime);
        self::assertSame([2, 35 * 24], [$service->ip_limit, $service->duration_hours]);
        $this->offer->forceFill(['on_renewal' => false])->save();
        $this->renewOn($service);
        self::assertSame([2, 65 * 24], [$service->ip_limit, $service->duration_hours]);
    }

    #[DataProvider('devicesOnceAQueuedPeriodBegan')]
    public function testOnceAQueuedPeriodBeganTheDevicesGivenAreItsOwn(bool $withPurchase, int $limit): void
    {
        $this->offer->forceFill(['on_purchase' => $withPurchase, 'on_renewal' => !$withPurchase])->save();
        $service = $this->buy($this->ali, $this->month, $this->server)->subscription()->sole();
        $service->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours($service->duration_hours)])->save();
        $this->mirrored($service);
        $renewal = $this->renewOn($service);
        Carbon::setTestNow($service->period_ends_at?->addMinutes(5));
        $this->service(NextPeriodTask::class)->run();
        self::assertSame($limit, $service->refresh()->ip_limit);

        // Ended, then a new term bought as extra time: it waits for its first connection with the limit it has.
        Carbon::setTestNow($service->expires_at?->addDay());
        $this->paidExtra($service, ExtraKind::Time, 2, '2000');
        self::assertSame([true, $limit], [$service->awaitsFirstUse(), $service->ip_limit]);
        $this->offer->forceFill(['enabled' => false])->save();

        self::assertSame($limit, $this->preview($service)->after->ip_limit);
        $this->renewOn($service);
        self::assertSame($limit, $service->ip_limit);

        // The renewal that began that period refunded since, its devices are no longer the service's to keep.
        $this->service(PaymentActions::class)->refund($renewal->payments()->sole(), $this->panelActor(), null);
        self::assertSame(1, $this->preview($service->refresh())->after->ip_limit);
    }

    /** @return iterable<string, array{bool, int}> The limit with the devices of that period */
    public static function devicesOnceAQueuedPeriodBegan(): iterable
    {
        yield 'given with the purchase, gone with its period' => [true, 1];
        yield 'given with the renewal, there until the next' => [false, 2];
    }

    public function testARenewalOpenedFromItsPreviewKeepsThePickAndTheGiftsItShowed(): void
    {
        $this->offer->forceFill(['mode' => GiftMode::Choice])->save();
        [$days, $traffic] = $this->offer->items->modelKeys();
        $service = $this->newService('ali_1');
        $renewal = $this->service(CustomerRenewal::class);
        $preview = $renewal->preview($service, $this->month->id, ask: new GiftAsk([$traffic])) ?? self::fail('No preview.');
        self::assertSame(['۱۰ گیگابایت حجم اضافه'], array_map(static fn(GiftLine $line): string => $line->words(), $preview->gifts->certain()));
        self::assertSame(40 * Traffic::GIGABYTE, $preview->after->next_period_bytes);

        $orders = $this->service(OrderService::class);
        $order = $orders->openPreviewed($this->ali, $service, $preview, gifts: new GiftAsk([$traffic], $preview->gifts->key()));
        self::assertSame(['traffic', (string) $traffic], [$order->gifts()->sole()->kind?->value, $order->gift_picks]);
        self::assertSame([$order->id, 'days'], [$orders->openPreviewed($this->ali, $service, $preview, gifts: new GiftAsk([$days]))->id, $order->gifts()->sole()->kind?->value], 'the same open order, its latest pick');

        $this->offer->forceFill(['ends_at' => now()])->save();
        $this->expectException(GiftsChangedException::class);
        $orders->openPreviewed($this->ali, $service, $preview, gifts: new GiftAsk([$traffic], $preview->gifts->key()));
    }

    public function testInAnAgentsShopARenewalDrawsItsGiftsAndGivesThemBackWithIt(): void
    {
        $bot = $this->agentBot(traffic: 100);
        CurrentBot::run($bot, function () use ($bot): void {
            $plan = $this->plan([], $this->server);
            $this->giftOfferRow('حجم', [['kind' => GiftKind::Traffic, 'amount' => '10']], ['on_renewal' => true]);
            $sara = $this->customer(['telegram_id' => 77]);
            $service = $this->mirrored($this->subscription($sara, $plan, $this->server, 'sara_1'));
            $left = static fn(): int => intdiv($bot->trafficBalance(), Traffic::GIGABYTE);

            $this->renew($service);
            self::assertSame(60, $left(), 'thirty and ten');
            $this->renew($service, replacing: true);
            self::assertSame(60, $left(), 'all of the first is back as the second replaces it');
            $second = Order::query()->latest('id')->firstOrFail();
            $this->service(PaymentActions::class)->refund($second->payments()->sole(), $this->panelActor(), null);
            self::assertSame(100, $left());
        });
    }

    public function testInAnAgentsShopARetryJudgesItsGiftsAgainOnlyWhenItsPanelTookNothing(): void
    {
        $bot = $this->agentBot(traffic: 40);
        CurrentBot::run($bot, function () use ($bot): void {
            $plan = $this->plan([], $this->server);
            $this->giftOfferRow('حجم', [['kind' => GiftKind::Traffic, 'amount' => '10']], ['on_purchase' => false, 'on_renewal' => true]);
            $sara = $this->customer(['telegram_id' => 77]);
            $service = $this->mirrored($this->subscription($sara, $plan, $this->server, 'sara_1'));
            $this->service(WalletService::class)->credit($sara, $plan->price, 'test');
            $order = $this->service(OrderService::class)->openRenewal($sara, $service, $plan, RenewalMethod::Extend);
            $retry = function (int $pool) use ($bot, $order): array {
                $this->traffic($bot, $pool);
                $this->service(OrderService::class)->deliver(Order::query()->findOrFail($order->id));

                return [$order->refresh()->status, $order->gifts()->sole()->status, $order->gifts()->sole()->reason];
            };

            // No answer: the panel may take it yet, with its gift.
            FakeProvider::$failing[$this->server->id]['updateClient'] = ConnectionFailure::Timeout;
            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
            self::assertSame([OrderStatus::Failed, OrderGiftStatus::Due, null], $retry(30));
            // Refused: it took nothing, and what the pool no longer has is left out.
            FakeProvider::$failing[$this->server->id]['updateClient'] = ConnectionFailure::Refused;
            self::assertSame([OrderStatus::Failed, OrderGiftStatus::Due, null], $retry(40));
            FakeProvider::$failing = [];
            self::assertSame([OrderStatus::Fulfilled, OrderGiftStatus::Void, GiftVoid::Failed], $retry(30));
            self::assertSame([60 * Traffic::GIGABYTE, 0, null], [$service->refresh()->traffic_limit_bytes, $bot->trafficBalance(), $order->sending]);
        });
    }

    public function testARenewalOnAPackagePanelGetsOnlyWhatIsNotOnTheService(): void
    {
        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakePackageDriver());
        try {
            $packages = $this->fakeServer('فروشنده', ['driver' => FakePackageDriver::KEY]);
            $service = $this->subscription($this->ali, $this->month, $packages, 'ali_1', ['expires_at' => now()->addDays(10)]);
            $this->giftOfferRow('اعتبار', [['kind' => GiftKind::Wallet, 'amount' => '5000']], ['on_renewal' => true]);
            $order = $this->service(OrderService::class)->openRenewal($this->ali, $service, $this->month, RenewalMethod::Extend);

            self::assertSame(['wallet'], $order->gifts()->get()->map(static fn(OrderGift $gift): ?string => $gift->kind?->value)->all());
            self::assertEquals($this->month->package(), $order->givenPackage());
        } finally {
            $registry->unregister(FakePackageDriver::KEY);
        }
    }

    public function testARenewalThatEndsInTheWalletVoidsItsGifts(): void
    {
        $service = $this->newService('ali_1');
        $this->service(WalletService::class)->credit($this->ali, '240000', 'test');
        $orders = $this->service(OrderService::class);
        // Opened while nothing was ahead; another renewal is delivered before it is paid.
        $late = $orders->openRenewal($this->ali, $service, $this->plan(['name' => 'دیگر'], $this->server), RenewalMethod::Extend);
        $this->renewOn($service);
        $terms = self::terms($service);

        $this->service(PaymentService::class)->createForOrder($late, $this->walletMethod());

        self::assertSame([OrderStatus::Cancelled, $terms], [$late->refresh()->status, self::terms($service->refresh())]);
        self::assertSame([GiftVoid::Closed], $late->gifts()->get()->pluck('reason')->unique()->values()->all());
        self::assertSame([OrderGiftStatus::Void], $late->gifts()->get()->pluck('status')->unique()->values()->all());
    }

    private function renewOn(Subscription $service, RenewalMethod $method = RenewalMethod::Extend): Order
    {
        $this->service(WalletService::class)->credit($service->user, $this->month->price, 'test');
        $order = $this->service(OrderService::class)->openRenewal($service->user, $service, $this->month, $method, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    private function preview(Subscription $service, ?RenewalMethod $method = RenewalMethod::Extend): RenewalPreview
    {
        $this->botSettings('renewal', ['renew_extend' => true, 'renew_reset_traffic' => true, 'renew_reset_time' => true]);

        return $this->service(CustomerRenewal::class)->preview($service, $this->month->id, $method) ?? self::fail('No preview.');
    }

    /** @param array<string, mixed> $state */
    private function newService(string $name, array $state = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->month, $this->server, $name, $state));
    }

    /** @return array{string|null, string|null, int, int|null, int, int|null, int} The deadline, the end of the period in use, the quota, the traffic queued, the devices now and then, the hours */
    private static function terms(Subscription $service): array
    {
        return [
            $service->expires_at?->format('Y-m-d H:i:s'),
            $service->period_ends_at?->format('Y-m-d H:i:s'),
            $service->traffic_limit_bytes,
            $service->next_period_bytes,
            $service->ip_limit,
            $service->next_period_ip_limit,
            $service->duration_hours,
        ];
    }
}
