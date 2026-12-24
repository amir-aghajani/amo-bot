<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Services\OrderGifts;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakePackageDriver;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * «هدیه همراه خرید» through the Store API, a website's and the mini app's: the catalogue, a code's quote and a renewal's
 * preview say the gifts an order made now would get; the order takes those picked, is refused when they are no longer
 * those shown (`expected_gifts`) and says what became of each, its free service an order of its own; and the customer
 * reads the codes they were given — nobody else's.
 */
final class StorePurchaseGiftsTest extends HttpTestCase
{
    use GiftRows;

    private Website $website;

    private User $ali;

    private Server $berlin;

    private Server $paris;

    /** 120,000 Toman for 30 days and 30 GB, on both servers. */
    private Plan $month;

    private PaymentMethod $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->berlin = $this->sellingServer('Berlin');
        $this->paris = $this->sellingServer('Paris');
        $this->month = $this->plan([], [$this->berlin, $this->paris]);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '1000000');
        $this->wallet = $this->walletMethod();
        $this->bearer($this->customerSession($this->ali));
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);

        parent::tearDown();
    }

    public function testTheCatalogueSaysWhatComesWithAPlanAndWhichLocationsGiveIt(): void
    {
        $offer = $this->giftOfferRow('هدیه نوروز', [
            ['kind' => GiftKind::Days, 'amount' => '5'],
            ['kind' => GiftKind::Wallet, 'amount' => '10', 'percent' => true],
        ], ['ends_at' => '2026-11-10 12:00:00']);
        $more = $this->giftOfferRow('حجم هدیه', [['kind' => GiftKind::Traffic, 'amount' => '10']]);
        $this->packages();

        $plan = $this->shown();

        self::assertSame([
            [
                'offer_id' => $offer->id,
                'name' => 'هدیه نوروز',
                'mode' => 'all',
                'first_purchase' => false,
                'ends_at' => '2026-11-10T12:00:00+00:00',
                'renew_by' => null,
                'gifts' => [
                    ['id' => $offer->items[0]?->id, 'kind' => 'days', 'amount' => '5', 'traffic_gb' => null, 'percent' => false, 'max_amount' => null, 'plan_name' => null, 'code_days' => null, 'for_friend' => false, 'words' => '۵ روز زمان اضافه', 'picked' => false, 'location_ids' => [$this->berlin->id, $this->paris->id]],
                    ['id' => $offer->items[1]?->id, 'kind' => 'wallet', 'amount' => '12000.00', 'traffic_gb' => null, 'percent' => false, 'max_amount' => null, 'plan_name' => null, 'code_days' => null, 'for_friend' => false, 'words' => '۱۲٬۰۰۰ تومان شارژ کیف پول', 'picked' => false, 'location_ids' => null],
                ],
            ],
            [
                'offer_id' => $more->id,
                'name' => 'حجم هدیه',
                'mode' => 'all',
                'first_purchase' => false,
                'ends_at' => null,
                'renew_by' => null,
                'gifts' => [
                    ['id' => $more->items[0]?->id, 'kind' => 'traffic', 'amount' => null, 'traffic_gb' => 10, 'percent' => false, 'max_amount' => null, 'plan_name' => null, 'code_days' => null, 'for_friend' => false, 'words' => '۱۰ گیگابایت حجم اضافه', 'picked' => false, 'location_ids' => [$this->berlin->id, $this->paris->id]],
                ],
            ],
        ], $plan['gifts'], 'a percent is the Toman it comes to');
        self::assertCount(2, array_unique(array_column($plan['locations'], 'gifts_key')), 'each location by the gifts it gives');

        $list = $this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'][0]['plans'][0];
        self::assertSame([$plan['gifts'], $plan['locations']], [$list['gifts'], $list['locations']]);
    }

    public function testAGuestIsReadAsANewcomerAndABuyerIsNot(): void
    {
        $this->giftOfferRow('خوش آمدید', [], ['first_purchase_only' => true]);

        $this->bearer(null);
        self::assertSame([['خوش آمدید', true]], array_map(static fn(array $offer): array => [$offer['name'], $offer['first_purchase']], $this->shown()['gifts']));

        $this->bearer($this->customerSession($this->ali));
        $this->place(['server_id' => $this->berlin->id], 'first');
        self::assertSame([], $this->shown()['gifts'], 'bought once: no longer theirs');
    }

    public function testAnOrderTakesTheGiftPickedAndSaysWhatBecameOfEach(): void
    {
        $week = $this->plan(['name' => 'یک‌هفته‌ای', 'duration_hours' => 168, 'traffic_gb' => 5, 'price' => '40000.00'], $this->berlin);
        $choice = $this->giftOfferRow('یکی به انتخاب شما', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Traffic, 'amount' => '10']], ['mode' => GiftMode::Choice, 'plan_ids' => [$this->month->id]]);
        $this->giftOfferRow('همراه خرید', [
            ['kind' => GiftKind::Service, 'plan_id' => $week->id],
            ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'max_amount' => '50000', 'code_days' => 14],
        ], ['plan_ids' => [$this->month->id]]);
        $shown = $this->shown();
        self::assertSame([true, false], array_column($shown['gifts'][0]['gifts'], 'picked'), 'the first, while nobody picked');

        $order = $this->order(['server_id' => $this->berlin->id, 'gift_picks' => [$choice->items[1]?->id], 'expected_gifts' => $this->keyOf($shown, $this->berlin)]);

        self::assertSame(['fulfilled', null], [$order['status'], $order['gift_of']]);
        self::assertSame([['traffic', 'given'], ['service', 'given'], ['code', 'given']], array_map(static fn(array $gift): array => [$gift['kind'], $gift['status']], $order['gifts']));
        self::assertSame([['offer_id' => $choice->id, 'gift_id' => $choice->items[1]?->id], null, null], array_column($order['gifts'], 'pick'), 'what a choice was, to be picked again');
        self::assertSame(40 * Traffic::GIGABYTE, Subscription::query()->findOrFail($order['subscription']['id'])->traffic_limit_bytes);
        [, $service, $code] = $order['gifts'];
        self::assertSame([DiscountCode::query()->sole()->code, '2026-11-15T12:00:00+00:00'], [$code['code'], $code['code_ends_at']]);

        // Its free service is an order of its own, which says whose gift it is — alone and in the list.
        $free = $this->decode($this->get($this->storeApi($this->website, "/orders/{$service['order_id']}")))['order'];
        self::assertSame(['gift', '0.00', 'یک‌هفته‌ای', $order['id'], []], [$free['pricing'], $free['amount'], $free['package_name'], $free['gift_of'], $free['gifts']]);
        self::assertNotNull($free['subscription']);
        self::assertSame([null, $free['subscription'], null], array_column($order['gifts'], 'subscription'), 'and names its service');
        $list = $this->decode($this->get($this->storeApi($this->website, '/orders')))['orders'];
        self::assertSame([$free['id'] => $order['id'], $order['id'] => null], array_column($list, 'gift_of', 'id'));
        self::assertSame($order['gifts'], array_column($list, 'gifts', 'id')[$order['id']]);

        // Its code taken by an order still unpaid is not used yet; paid, it is.
        $used = fn(): bool => $this->decode($this->get($this->storeApi($this->website, "/orders/{$order['id']}")))['order']['gifts'][2]['code_used'];
        $this->order(['server_id' => $this->paris->id, 'discount_code' => $code['code'], 'method_id' => $this->cardMethod()->id], 'key-2');
        self::assertFalse($used());
        Order::query()->where('discount_code_id', DiscountCode::query()->sole()->id)->sole()->forceFill(['status' => OrderStatus::Fulfilled])->save();
        self::assertTrue($used());
    }

    public function testAFreeServicesCardIsSentOnceAfterAPurchaseAndARenewal(): void
    {
        $week = $this->plan(['name' => 'یک‌هفته‌ای', 'duration_hours' => 168, 'traffic_gb' => 5, 'price' => '40000.00'], $this->berlin);
        $this->giftOfferRow('همراه خرید', [['kind' => GiftKind::Service, 'plan_id' => $week->id]], ['plan_ids' => [$this->month->id], 'on_renewal' => true]);
        $cards = fn(): int => count(array_filter($this->telegram()->sentTo((int) $this->ali->telegram_id), static fn(string $text): bool => str_contains($text, 'یک‌هفته‌ای') && str_contains($text, 'این سرویس هدیه سفارش')));

        $bought = $this->order(['server_id' => $this->berlin->id]);
        self::assertSame(1, $cards(), 'the page shows the order\'s own service; the free one comes by its card');
        $this->order(['server_id' => $this->berlin->id]);
        self::assertSame(1, $cards(), 'made again with its key: no second one');

        $renewed = $this->placeRenewal(Subscription::query()->findOrFail($bought['subscription']['id']), ['method_id' => $this->wallet->id]);
        self::assertSame(200, $renewed->getStatusCode(), (string) $renewed->getBody());
        self::assertSame(2, $cards());
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame(2, $cards(), 'nothing left for the task');
    }

    public function testAnOrderThatSaysNothingOfGiftsGetsWhatHoldsNow(): void
    {
        $this->giftOfferRow('یکی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '9']], ['mode' => GiftMode::Choice]);

        $order = $this->order(['server_id' => $this->berlin->id]);

        self::assertSame(['5'], array_column($order['gifts'], 'amount'), 'of a choice, its first');
        foreach (['blank' => '', 'null' => null] as $why => $seen) {
            self::assertSame(['5'], array_column($this->order(['server_id' => $this->berlin->id, 'expected_gifts' => $seen, 'gift_picks' => []], "key-{$why}")['gifts'], 'amount'), $why);
        }
    }

    public function testGiftsOtherThanThoseShownAreRefusedWithNothingOrdered(): void
    {
        $offer = $this->giftOfferRow();
        $shown = $this->keyOf($this->shown(), $this->berlin);
        $offer->forceFill(['enabled' => false])->save();

        $refused = $this->place(['server_id' => $this->berlin->id, 'expected_gifts' => $shown]);

        $this->assertRefusedUnder('expected_gifts', GiftsChangedException::CHANGED, $refused, 409);
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing charged');

        // Shown again, it is made under the same key.
        $order = $this->order(['server_id' => $this->berlin->id, 'expected_gifts' => $this->keyOf($this->shown(), $this->berlin)]);
        self::assertSame([], $order['gifts']);
    }

    public function testAPickThatIsNoGiftOfTheOrdersIsRefused(): void
    {
        $offer = $this->giftOfferRow('یکی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '9']], ['mode' => GiftMode::Choice]);
        $elsewhere = CurrentBot::run($this->agentBot(), fn(): GiftOffer => $this->giftOfferRow('نماینده', [['kind' => GiftKind::Wallet, 'amount' => '500000']], ['mode' => GiftMode::Choice]));

        foreach (['none' => [[99999], OrderGifts::NOT_OFFERED], 'another-shops' => [$elsewhere->items->modelKeys(), OrderGifts::NOT_OFFERED], 'two' => [$offer->items->modelKeys(), OrderGifts::ONE_OF_EACH]] as $why => [$picks, $words]) {
            $this->assertRefusedUnder('gift_picks', $words, $this->place(['server_id' => $this->berlin->id, 'gift_picks' => $picks], "key-{$why}"));
        }
        $this->assertRefusedUnder('gift_picks', GiftAsk::NOT_PICKS, $this->unchecked()->place(['server_id' => $this->berlin->id, 'gift_picks' => 'x'], 'key-x'));
        self::assertSame(0, Order::query()->count());
    }

    public function testAPaidOrderAnswersItsKeyWhateverGiftsAreAskedNow(): void
    {
        [$offer, [$five, $nine]] = $this->pickedOffer();
        $service = $this->mirrored($this->subscription($this->ali, $this->month, $this->berlin, 'ali_1', ['expires_at' => '2026-11-03 12:00:00']));
        $places = [
            'purchase' => fn(array $fields): ResponseInterface => $this->place($fields + ['server_id' => $this->berlin->id]),
            'renewal' => fn(array $fields): ResponseInterface => $this->placeRenewal($service, $fields + ['method_id' => $this->wallet->id]),
        ];
        $seen = ['purchase' => $this->keyOf($this->shown(), $this->berlin), 'renewal' => $this->preview($service)['gifts_key']];
        $first = [];
        foreach ($places as $why => $place) {
            $first[$why] = $this->ordered($place(['gift_picks' => [$nine], 'expected_gifts' => $seen[$why]]));
        }
        $balance = $this->ali->balance();
        $offer->forceFill(['enabled' => false])->save();

        foreach ($places as $why => $place) {
            // The answer was lost: sent again as it was, or as a page read again since shows it.
            foreach ([['gift_picks' => [$nine], 'expected_gifts' => $seen[$why]], ['gift_picks' => [$five]], ['expected_gifts' => GiftPromise::none()->key()]] as $fields) {
                $again = $this->ordered($place($fields));
                self::assertSame([$first[$why]['id'], 'fulfilled', ['9']], [$again['id'], $again['status'], array_column($again['gifts'], 'amount')], $why);
            }
        }
        self::assertSame($first['renewal']['id'], $this->ordered($places['renewal'](['expected_replaces' => 'another']))['id'], 'nor held to the renewals ahead it was shown');
        self::assertSame([2, $balance], [Order::query()->count(), $this->ali->balance()], 'never paid twice');
    }

    public function testAnUnpaidOrdersKeyAsksItsOwnGifts(): void
    {
        [$offer, [$five, $nine]] = $this->pickedOffer();
        $service = $this->mirrored($this->subscription($this->ali, $this->month, $this->berlin, 'ali_1', ['expires_at' => '2026-11-03 12:00:00']));
        $card = ['method_id' => $this->cardMethod()->id];
        foreach ([
            'purchase' => [fn(): string => $this->keyOf($this->shown(), $this->berlin), fn(array $fields, string $key): ResponseInterface => $this->place($fields + $card + ['server_id' => $this->berlin->id], $key)],
            'renewal' => [fn(): string => $this->preview($service)['gifts_key'], fn(array $fields, string $key): ResponseInterface => $this->placeRenewal($service, $fields + $card, $key)],
        ] as $why => [$shown, $place]) {
            $seen = $shown();
            $id = $this->ordered($place(['gift_picks' => [$nine], 'expected_gifts' => $seen], "{$why}-1"))['id'];

            $this->assertRefusedUnder('idempotency_key', RequestKeyReusedException::MESSAGE, $place(['gift_picks' => [$five], 'expected_gifts' => $seen], "{$why}-1"));
            $other = $this->ordered($place(['gift_picks' => [$five], 'expected_gifts' => $seen], "{$why}-2"));
            self::assertSame([$id, [$five]], [$other['id'], array_column(array_column($other['gifts'], 'pick'), 'gift_id')], "{$why}: a new key finds the unpaid order and gives it the new pick");

            // Another checkout gives it other gifts: the first two keys no longer pay it as they showed it.
            $offer->items[0]?->forceFill(['amount' => (string) (Order::query()->count() + 5)])->save();
            $this->ordered($place(['gift_picks' => [$five], 'expected_gifts' => $shown()], "{$why}-3"));
            $this->assertRefusedUnder('expected_gifts', GiftsChangedException::CHANGED, $place(['gift_picks' => [$five], 'expected_gifts' => $seen], "{$why}-2"), 409);
            self::assertSame($id, $this->ordered($place(['gift_picks' => [$five], 'expected_gifts' => $shown()], "{$why}-2"))['id']);
            self::assertSame($id, $this->ordered($place(['gift_picks' => [$five]], "{$why}-2"))['id'], 'one that says nothing of what it showed takes what it keeps');
        }
        self::assertSame(2, Order::query()->count());
    }

    public function testACodesQuoteSaysTheGiftsAtItsPrice(): void
    {
        $this->giftOfferRow('هدیه', [['kind' => GiftKind::Wallet, 'amount' => '10', 'percent' => true]]);
        $this->giftOfferRow();
        $vienna = $this->packages();
        $this->discountCode('HALF', 50);

        $here = $this->quote(['for' => 'purchase', 'plan_id' => $this->month->id, 'server_id' => $this->paris->id]);
        self::assertSame(['60000.00', ['6000.00']], [$here['amount'], array_column($here['gifts'][0]['gifts'], 'amount')]);
        self::assertNotSame($this->keyOf($this->shown(), $this->paris), $here['gifts_key'], 'other gifts than at the full price');
        self::assertSame([['هدیه', null]], array_map(static fn(array $offer): array => [$offer['name'], $offer['gifts'][0]['location_ids']], $this->quote(['for' => 'purchase', 'plan_id' => $this->month->id, 'server_id' => $vienna->id])['gifts']));

        $anywhere = $this->quote(['for' => 'purchase', 'plan_id' => $this->month->id]);
        self::assertSame([null, [null, [$this->berlin->id, $this->paris->id]]], [$anywhere['gifts_key'], array_map(static fn(array $offer): ?array => $offer['gifts'][0]['location_ids'], $anywhere['gifts'])]);

        $order = $this->order(['server_id' => $this->paris->id, 'discount_code' => 'HALF', 'expected_gifts' => $here['gifts_key']]);
        self::assertSame(['6000.00', '5'], array_column($order['gifts'], 'amount'));

        $this->extrasOnSale();
        $extra = $this->quote(['for' => 'extra_traffic', 'subscription_id' => $order['subscription']['id'], 'gb' => 10]);
        self::assertSame([[], null], [$extra['gifts'], $extra['gifts_key']], 'none come with an extra');
    }

    public function testARenewalSaysItsGiftsAndTakesThosePicked(): void
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->month, $this->berlin, 'ali_1', ['expires_at' => '2026-11-03 12:00:00']));
        $offer = $this->renewalOffer();
        [, $traffic] = $offer->items->modelKeys();

        $plain = $this->preview($service);
        self::assertSame([[true, false], '2026-12-08T12:00:00+00:00'], [array_column($plain['gifts'][0]['gifts'], 'picked'), $plain['after']['term']['expires_at']], 'the two days left, the thirty paid for and the five of the first gift');
        $picked = $this->preview($service, "?gift_picks={$traffic}");
        self::assertSame([[false, true], 70 * Traffic::GIGABYTE, $plain['gifts_key']], [array_column($picked['gifts'][0]['gifts'], 'picked'), $picked['after']['traffic']['limit_bytes'], $picked['gifts_key']], 'the key is of what is offered, not of the pick');
        self::assertSame([true, false], array_column($this->preview($service, '?gift_picks=99999')['gifts'][0]['gifts'], 'picked'), 'one gone: the first again');
        $this->assertRefusedUnder('gift_picks', GiftAsk::NOT_PICKS, $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal?gift_picks=x")));

        $this->botSettings('renewal', ['renewal_plan_change' => true]);
        $plans = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal-plans")))['plans'];
        self::assertSame([$plain['gifts'], $plain['gifts_key']], [$plans[0]['gifts'], $plans[0]['gifts_key']]);

        $fields = ['method_id' => $this->wallet->id, 'gift_picks' => [$traffic], 'expected_gifts' => $picked['gifts_key']];
        $offer->items[0]?->forceFill(['amount' => '7'])->save();
        $this->assertRefusedUnder('expected_gifts', GiftsChangedException::CHANGED, $this->placeRenewal($service, $fields), 409);
        self::assertSame(0, Order::query()->count());

        $renewed = $this->placeRenewal($service, ['expected_gifts' => $this->preview($service)['gifts_key']] + $fields);
        self::assertSame(200, $renewed->getStatusCode(), (string) $renewed->getBody());
        self::assertSame([['traffic', 'given']], array_map(static fn(array $gift): array => [$gift['kind'], $gift['status']], $this->decode($renewed)['checkout']['order']['gifts']));
        self::assertSame(70 * Traffic::GIGABYTE, $service->refresh()->traffic_limit_bytes);
    }

    public function testAnEarlyRenewalsGiftSaysUntilWhen(): void
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->month, $this->berlin, 'ali_1', ['expires_at' => '2026-11-11 12:00:00']));
        $this->giftOfferRow('تمدید زودهنگام', [], ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 5]);
        $this->renewalOffer();

        $renewBy = static fn(array $gifts): array => array_column($gifts, 'renew_by', 'name');
        self::assertSame(['تمدید زودهنگام' => '2026-11-06T12:00:00+00:00', 'هدیه تمدید' => null], $renewBy($this->preview($service)['gifts']), 'while ten days are left');
        $plans = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal-plans")))['plans'];
        self::assertSame(['تمدید زودهنگام' => '2026-11-06T12:00:00+00:00', 'هدیه تمدید' => null], $renewBy($plans[0]['gifts']));

        Carbon::setTestNow('2026-11-06 12:00:01');
        self::assertSame(['هدیه تمدید' => null], $renewBy($this->preview($service)['gifts']), 'fewer than five whole days');
    }

    public function testAServiceSaysWhatRenewingItEarlyBrings(): void
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->month, $this->berlin, 'ali_1', ['expires_at' => '2026-11-11 12:00:00']));
        $this->renewalOffer();
        $one = fn(): ?array => $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}")))['subscription']['early_renewal'];
        $list = function (): array {
            $this->db()->flushQueryLog();
            $services = $this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'];

            return [array_column($services, 'early_renewal', 'name'), count($this->db()->getQueryLog())];
        };
        self::assertSame([null], [$one()], 'an offer for every renewal is no reason to hurry');

        $this->giftOfferRow('تمدید زودهنگام', [], ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 5]);
        $early = $one();
        self::assertSame(['2026-11-06T12:00:00+00:00', [['تمدید زودهنگام', '2026-11-06T12:00:00+00:00', ['۵ روز زمان اضافه']]]], [$early['until'] ?? null, array_map(static fn(array $offer): array => [$offer['name'], $offer['renew_by'], array_column($offer['gifts'], 'words')], $early['gifts'] ?? [])]);

        $this->db()->enableQueryLog();
        [$told, $cost] = $list();
        self::assertSame(['ali_1' => $early], $told);
        foreach (['ali_2', 'ali_3', 'ali_4'] as $name) {
            $this->mirrored($this->subscription($this->ali, $this->month, $this->berlin, $name, ['expires_at' => '2026-11-11 12:00:00']));
        }
        self::assertSame([array_fill_keys(['ali_4', 'ali_3', 'ali_2', 'ali_1'], $early), $cost], $list(), 'a page of them costs no more');
        $this->db()->disableQueryLog();

        Carbon::setTestNow('2026-11-06 12:00:01');
        self::assertNull($one());
    }

    public function testAnAgentsShopGivesWhatItsTrafficCoversAndNothingToWhoGoesWithoutThePerks(): void
    {
        $bot = $this->agentBot(traffic: 45);
        [$website, $plan, $reza, $colleague, $wallet] = CurrentBot::run($bot, function (): array {
            $this->giftOfferRow('حجم', [['kind' => GiftKind::Traffic, 'amount' => '10'], ['kind' => GiftKind::Traffic, 'amount' => '20'], ['kind' => GiftKind::Days, 'amount' => '5']], ['mode' => GiftMode::Choice]);
            $reza = $this->wallet($this->customer(['telegram_id' => 8383, 'username' => 'reza']), '1000000');
            $colleague = $this->customer(['telegram_id' => 8384, 'username' => 'colleague']);
            $this->customerGroup('همکاران', [$colleague], ['agent_pricing' => true]);
            $this->botSettings('agent_perks', ['agents_without_perks' => true]);
            foreach ([$reza, $colleague] as $i => $user) {
                $this->discountCode("GIFT-MINE-{$i}", 20, ['user_id' => $user->id, 'gifted' => true]);
                $this->discountCode("GIFT-FRIEND-{$i}", 20, ['not_user_id' => $user->id, 'gifted' => true]);
            }

            return [$this->website(), $this->plan([], $this->berlin), $reza, $colleague, $this->walletMethod()];
        });
        $this->website = $website;
        $this->month = $plan;
        $codes = fn(): array => array_column($this->decode($this->get($this->storeApi($website, '/discount-codes')))['codes'], 'code');

        $this->bearer($this->customerSession($colleague));
        self::assertSame([[], GiftPromise::none()->key(), ['GIFT-FRIEND-1']], [$this->shown()['gifts'], $this->keyOf($this->shown(), $this->berlin), $codes()], 'withheld: no gifts, and only the code a friend may use');

        $this->bearer($this->customerSession($reza));
        $shown = $this->shown();
        self::assertSame([['traffic', 10], ['days', null]], array_map(static fn(array $gift): array => [$gift['kind'], $gift['traffic_gb']], $shown['gifts'][0]['gifts']), '15 GB are left beside the plan\'s own 30');
        self::assertSame(['GIFT-MINE-0', 'GIFT-FRIEND-0'], $codes());
        $order = $this->order(['server_id' => $this->berlin->id, 'method_id' => $wallet->id, 'gift_picks' => [$shown['gifts'][0]['gifts'][0]['id']], 'expected_gifts' => $this->keyOf($shown, $this->berlin)]);
        self::assertSame(['fulfilled', ['given'], 5 * Traffic::GIGABYTE], [$order['status'], array_column($order['gifts'], 'status'), $bot->refresh()->trafficBalance()], 'drawn from its traffic, the gift with it');
        self::assertSame(404, $this->get($this->storeApi($website, "/plans/{$plan->id}"))->getStatusCode(), 'five are left: the plan is sold no more');
    }

    public function testTheirOwnGiftCodesAreTheirsAlone(): void
    {
        $sara = $this->customer(['username' => 'sara', 'telegram_id' => 777]);
        $gifted = ['gifted' => true, 'max_uses' => 1];
        $this->discountCode('GIFT-FRIEND', 10, ['not_user_id' => $this->ali->id, 'ends_at' => '2026-11-05 12:00:00'] + $gifted);
        $this->discountCode('GIFT-MINE', 20, ['user_id' => $this->ali->id, 'max_discount' => '50000', 'ends_at' => '2026-11-15 12:00:00'] + $gifted);
        $this->discountCode('GIFT-ENDED', 20, ['user_id' => $this->ali->id, 'ends_at' => '2026-10-15 12:00:00'] + $gifted);
        $this->discountCode('GIFT-SARA', 20, ['user_id' => $sara->id] + $gifted);
        $this->discountCode('NOWRUZ', 20);

        $codes = $this->decode($this->get($this->storeApi($this->website, '/discount-codes')))['codes'];

        self::assertSame([
            ['code' => 'GIFT-MINE', 'words' => '۲۰٪ تا سقف ۵۰٬۰۰۰ تومان', 'type' => 'percent', 'value' => '20.00', 'max_discount' => '50000.00', 'for_friend' => false, 'ends_at' => '2026-11-15T12:00:00+00:00'],
            ['code' => 'GIFT-FRIEND', 'words' => '۱۰٪', 'type' => 'percent', 'value' => '10.00', 'max_discount' => null, 'for_friend' => true, 'ends_at' => '2026-11-05T12:00:00+00:00'],
        ], $codes);
        $this->bearer(null);
        self::assertSame(401, $this->unchecked()->get($this->storeApi($this->website, '/discount-codes'))->getStatusCode());
    }

    public function testNoGiftsIsAKeyToo(): void
    {
        $plan = $this->shown();

        self::assertSame([[], GiftPromise::none()->key()], [$plan['gifts'], $this->keyOf($plan, $this->berlin)]);
        $this->giftOfferRow();
        $this->assertRefusedUnder('expected_gifts', GiftsChangedException::CHANGED, $this->place(['server_id' => $this->berlin->id, 'expected_gifts' => $this->keyOf($plan, $this->berlin)]), 409);
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing charged');
    }

    /** @return array{GiftOffer, list<int>} A choice of five days or nine, with a purchase or a renewal, and its gifts' ids. */
    private function pickedOffer(): array
    {
        $offer = $this->giftOfferRow('یکی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '9']], ['mode' => GiftMode::Choice, 'on_renewal' => true]);

        return [$offer, $offer->items->modelKeys()];
    }

    /** Its server Vienna sells fixed packages, the month's among them: nothing is added to a service there. */
    private function packages(): Server
    {
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver());
        $vienna = $this->fakeServer('Vienna', ['driver' => FakePackageDriver::KEY]);
        $package = $this->inbound($vienna, 'gold', ['package_bytes' => 30 * Traffic::GIGABYTE, 'package_days' => 30, 'package_ip_limit' => 1]);
        $this->planEntry($this->month, $vienna, [$package->id]);

        return $vienna;
    }

    /** A choice of five days or 10 GB with a renewal. */
    private function renewalOffer(): GiftOffer
    {
        return $this->giftOfferRow('هدیه تمدید', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Traffic, 'amount' => '10']], ['mode' => GiftMode::Choice, 'on_purchase' => false, 'on_renewal' => true]);
    }

    /** @return array<string, mixed> The month's plan as the catalogue shows it now. */
    private function shown(): array
    {
        return $this->decode($this->get($this->storeApi($this->website, "/plans/{$this->month->id}")))['plan'];
    }

    /** @param array<string, mixed> $plan */
    private function keyOf(array $plan, Server $server): string
    {
        return array_column($plan['locations'], 'gifts_key', 'id')[$server->id];
    }

    /** @param array<string, mixed> $fields */
    private function place(array $fields, string $key = 'key-1'): ResponseInterface
    {
        return $this->send('POST', $this->storeApi($this->website, '/orders'), $fields + ['plan_id' => $this->month->id, 'method_id' => $this->wallet->id], ['Idempotency-Key' => $key]);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed> The order bought.
     */
    private function order(array $fields, string $key = 'key-1'): array
    {
        return $this->ordered($this->place($fields, $key));
    }

    /** @return array<string, mixed> The order of a checkout answered. */
    private function ordered(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['checkout']['order'];
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function quote(array $fields): array
    {
        $response = $this->send('POST', $this->storeApi($this->website, '/discount-codes/check'), ['code' => 'HALF'] + $fields);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['quote'];
    }

    /** @return array<string, mixed> */
    private function preview(Subscription $service, string $query = ''): array
    {
        return $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal{$query}")))['renewal'];
    }

    /** @param array<string, mixed> $fields */
    private function placeRenewal(Subscription $service, array $fields, string $key = 'renew-1'): ResponseInterface
    {
        return $this->send('POST', $this->storeApi($this->website, "/subscriptions/{$service->id}/renewal"), $fields, ['Idempotency-Key' => $key]);
    }
}
