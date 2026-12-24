<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Support\LocalTime;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * What the gifts that come with a purchase came to, counted by hand over orders of every end — kept, refunded, given
 * back in part —, gifts taken back, not given or still promised, offers renamed and deleted, codes used and refunded;
 * its days by the shop's clock; and the paged list of the gifts themselves with its filters. Each shop its own.
 */
final class AdminPurchaseGiftsReportTest extends HttpTestCase
{
    use GiftRows;

    private int $customers = 9000;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $this->loginAsAdmin();
    }

    public function testNothingGivenIsNothing(): void
    {
        self::assertSame(['range' => '30', 'from' => '2026-09-09', 'orders' => 0, 'sales' => '0.00', 'cost' => '0.00', 'wallet_cost' => '0.00', 'service_cost' => '0.00', 'code_cost' => '0.00', 'traffic_gb' => 0, 'days' => 0, 'devices' => 0, 'failed' => 0, 'offers' => []], $this->report('30'));
        self::assertSame([null, '7', '30'], [$this->report('all')['from'], $this->report('7')['range'], $this->decode($this->get('/api/admin/purchase-gifts/report'))['report']['range']], 'thirty days unless it is said');
    }

    public function testTheReportCountsWhatWasGivenAndWhatItCost(): void
    {
        $all = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000'], ['kind' => GiftKind::Devices, 'amount' => '1']]);
        [$days, $wallet, $devices] = $all->items->all();
        $choice = $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Traffic, 'amount' => '10'], ['kind' => GiftKind::Service], ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 30]], ['mode' => GiftMode::Choice]);
        [$traffic, $service, $code] = $choice->items->all();

        // Two orders kept, one of them with a part given back; a refunded one whose gifts stood (a used code's order).
        $first = $this->order(OrderStatus::Fulfilled, '100000');
        $this->orderGiftRow($first, $days);
        $this->orderGiftRow($first, $wallet);
        $this->orderGiftRow($first, $traffic, columns: ['bytes' => 10 * Traffic::GIGABYTE]);
        $second = $this->order(OrderStatus::Fulfilled, '80000', ['refunded_amount' => '30000']);
        $this->orderGiftRow($second, $days);
        $this->orderGiftRow($second, $wallet, columns: ['amount' => '7500', 'worth' => '7500']);
        $this->orderGiftRow($second, $service, columns: ['worth' => '45000']);
        $refunded = $this->order(OrderStatus::Refunded, '60000');
        $this->orderGiftRow($refunded, $wallet, OrderGiftStatus::TakenBack);
        $coded = $this->discountCode('GIFT-AAAAAA');
        $this->orderGiftRow($refunded, $code, columns: ['discount_code_id' => $coded->id, 'percent' => true]);
        // Not given: promised, judged and void, given up on.
        $this->orderGiftRow($this->order(OrderStatus::Pending, '999000'), $days, OrderGiftStatus::Promised);
        $this->orderGiftRow($this->order(OrderStatus::Fulfilled, '999000'), $days, OrderGiftStatus::Void, ['reason' => GiftVoid::NotFirst]);
        $this->orderGiftRow($this->order(OrderStatus::Fulfilled, '999000'), $service, OrderGiftStatus::Void, ['reason' => GiftVoid::Failed]);
        // The code used on a sale's order, under the sale's own line, and on one refunded since.
        $sale = ['source' => DiscountSource::Sale->value, 'label' => 'فروش ویژه', 'amount' => '9000.00', 'percent' => 10, 'id' => 1];
        $line = ['source' => DiscountSource::Code->value, 'label' => 'کد GIFT-AAAAAA', 'amount' => '16200.00', 'percent' => 20, 'id' => $coded->id, 'code' => 'GIFT-AAAAAA'];
        $this->order(OrderStatus::Fulfilled, '64800', ['discount_code_id' => $coded->id, 'discounts' => [$sale, $line]]);
        $this->order(OrderStatus::Failed, '1000', ['discount_code_id' => $coded->id, 'discounts' => [['amount' => '4000.50'] + $line]]);
        $this->order(OrderStatus::Refunded, '1000', ['discount_code_id' => $coded->id, 'discounts' => [$line]]);

        $report = $this->report('30');
        $offers = $report['offers'];
        unset($report['offers']);

        self::assertSame([
            'range' => '30',
            'from' => '2026-09-09',
            'orders' => 3,
            'sales' => '150000.00',
            'cost' => '92700.50',
            'wallet_cost' => '27500.00',
            'service_cost' => '45000.00',
            'code_cost' => '20200.50',
            'traffic_gb' => 10,
            'days' => 10,
            'devices' => 0,
            'failed' => 1,
        ], $report);
        self::assertSame([
            [
                'offer_id' => $choice->id, 'name' => 'انتخابی', 'mode' => 'choice', 'orders' => 3, 'sales' => '150000.00', 'cost' => '65200.50', 'given' => 3,
                'items' => [
                    ['item_id' => $traffic->id, 'kind' => 'traffic', 'words' => '۱۰ گیگابایت حجم اضافه', 'given' => 1, 'share' => 33.3],
                    ['item_id' => $service->id, 'kind' => 'service', 'words' => 'سرویس رایگان (پلن آن حذف شده)', 'given' => 1, 'share' => 33.3],
                    ['item_id' => $code->id, 'kind' => 'code', 'words' => 'کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی', 'given' => 1, 'share' => 33.3],
                ],
            ],
            [
                'offer_id' => $all->id, 'name' => 'نوروز', 'mode' => 'all', 'orders' => 2, 'sales' => '150000.00', 'cost' => '27500.00', 'given' => 4,
                'items' => [
                    ['item_id' => $days->id, 'kind' => 'days', 'words' => '۵ روز زمان اضافه', 'given' => 2, 'share' => 100],
                    ['item_id' => $wallet->id, 'kind' => 'wallet', 'words' => '۲۰٬۰۰۰ تومان شارژ کیف پول', 'given' => 2, 'share' => 100],
                    ['item_id' => $devices->id, 'kind' => 'devices', 'words' => '۱ کاربر اضافه', 'given' => 0, 'share' => 0],
                ],
            ],
        ], $offers);
    }

    public function testAnOfferRenamedIsOneAndOneDeletedStaysByItsName(): void
    {
        $offer = $this->giftOfferRow('قدیمی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '3'], ['kind' => GiftKind::Devices, 'amount' => '1']], ['mode' => GiftMode::Random]);
        [$five, $three, $device] = $offer->items->all();
        $this->orderGiftRow($this->order(), $five);
        $this->orderGiftRow($this->order(), $three);
        $offer->update(['name' => 'تازه']);
        $offer->refresh();
        $this->orderGiftRow($this->order(), $five);
        $this->orderGiftRow($this->order(), $device);
        // Three days left out of the offer, and the device made a gift of traffic.
        $three->delete();
        $device->update(['kind' => GiftKind::Traffic, 'amount' => '2']);

        $gone = $this->giftOfferRow('رفته', [['kind' => GiftKind::Wallet, 'amount' => '5000']]);
        $this->orderGiftRow($this->order(), $gone->items->first());
        $gone->delete();

        self::assertSame([
            [$offer->id, 'تازه', 'random', 4, [[$five->id, '۵ روز زمان اضافه', 2, 50], [$device->id, '۲ گیگابایت حجم اضافه', 0, 0], [null, 'زمان اضافه', 1, 25], [null, 'کاربر اضافه', 1, 25]]],
            [null, 'رفته', 'all', 1, [[null, 'شارژ کیف پول', 1, 100]]],
        ], array_map(static fn(array $row): array => [$row['offer_id'], $row['name'], $row['mode'], $row['orders'], array_map(static fn(array $item): array => [$item['item_id'], $item['words'], $item['given'], $item['share']], $row['items'])], $this->report('all')['offers']));
    }

    public function testAShareIsOfOrdersHoweverManyOfAKindEachGot(): void
    {
        $gone = $this->giftOfferRow('رفته', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '3'], ['kind' => GiftKind::Wallet, 'amount' => '5000']]);
        [$five, $three, $wallet] = $gone->items->all();
        $both = $this->order();
        $this->orderGiftRow($both, $five);
        $this->orderGiftRow($both, $three);
        $this->orderGiftRow($both, $wallet);
        $this->orderGiftRow($this->order(), $five);
        $gone->delete();
        // A gift of a live offer turned into another kind, beside one of that kind left out of it.
        $offer = $this->giftOfferRow('مانده', [['kind' => GiftKind::Devices, 'amount' => '1'], ['kind' => GiftKind::Devices, 'amount' => '2']]);
        [$changed, $left] = $offer->items->all();
        $order = $this->order();
        $this->orderGiftRow($order, $changed);
        $this->orderGiftRow($order, $left);
        $left->delete();
        $changed->update(['kind' => GiftKind::Days]);

        self::assertSame([
            ['رفته', 2, [['زمان اضافه', 3, 100], ['شارژ کیف پول', 1, 50]]],
            ['مانده', 1, [['۱ روز زمان اضافه', 0, 0], ['کاربر اضافه', 2, 100]]],
        ], array_map(static fn(array $row): array => [$row['name'], $row['orders'], array_map(static fn(array $item): array => [$item['words'], $item['given'], $item['share']], $row['items'])], $this->report('all')['offers']));
    }

    public function testOnlyWhatSupportCanStillGiveWaitsForIt(): void
    {
        $offer = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000'], ['kind' => GiftKind::Service], ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true]]);
        [$days, $wallet, $service, $code] = $offer->items->all();
        $failed = fn(GiftItem $item, Order $order): int => $this->orderGiftRow($order, $item, OrderGiftStatus::Void, ['reason' => GiftVoid::Failed])->id;
        $order = $this->order();
        $wait = [$failed($wallet, $order), $failed($service, $order), $failed($code, $order)];
        // Days are made with the service itself; an order refunded, or partly paid back, gets nothing more.
        $rest = [$failed($days, $order), $failed($wallet, $this->order(OrderStatus::Refunded)), $failed($code, $this->order(columns: ['refunded_amount' => '5000']))];

        $page = $this->given('status=failed');
        self::assertSame([array_reverse($wait), 3], [self::ids($page), $this->report('30')['failed']]);
        self::assertSame([true, true, true], array_map(static fn(array $row): bool => $row['gift']['retry'], $page['gifts']), 'each with its «دوباره بده»');
        $void = $this->given('status=void');
        self::assertSame([array_reverse([...$wait, ...$rest]), 3], [self::ids($void), count(array_filter($void['gifts'], static fn(array $row): bool => $row['gift']['retry']))], 'the rest is seen among those not given');
    }

    public function testTheSpanIsDaysOfTheShopsClock(): void
    {
        $item = $this->giftOfferRow()->items->first();
        // Seven days up to the 8th of October in Tehran begin at 20:30 UTC on the 1st.
        $this->orderGiftRow($this->order(), $item, columns: ['given_at' => '2026-10-01 20:29:59']);
        $this->orderGiftRow($this->order(), $item, columns: ['given_at' => '2026-10-01 20:30:00']);
        $this->orderGiftRow($this->order(), $item, columns: ['given_at' => '2026-07-10 20:29:59']);

        self::assertSame(['2026-10-02', 1, 5], [$this->report('7')['from'], $this->report('7')['orders'], $this->report('7')['days']]);
        self::assertSame([2, 2, 3], [$this->report('30')['orders'], $this->report('90')['orders'], $this->report('all')['orders']]);
    }

    /** Cairo's 24th of April 2026 begins at 01:00, its midnight skipped: the span's first day still begins at its own midnight. */
    public function testASpanReadOnADayWithoutAMidnightBeginsAtItsFirstDaysOwn(): void
    {
        LocalTime::use('Africa/Cairo');
        Carbon::setTestNow('2026-04-24 12:00:00');
        $item = $this->giftOfferRow()->items->first();
        $this->orderGiftRow($this->order(), $item, columns: ['given_at' => '2026-04-17 21:59:59']);
        $this->orderGiftRow($this->order(), $item, columns: ['given_at' => '2026-04-17 22:00:00']);

        self::assertSame(['2026-04-18', 1], [$this->report('7')['from'], $this->report('7')['orders']]);
    }

    public function testTheGiftsAreListedNewestFirstAndFiltered(): void
    {
        $ali = $this->customer(['username' => 'ali', 'first_name' => 'Ali']);
        $offer = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000']]);
        $other = $this->giftOfferRow('یلدا');
        [$days, $wallet] = $offer->items->all();
        $mine = $this->order(columns: ['user_id' => $ali->id]);
        $given = $this->orderGiftRow($mine, $days);
        $failed = $this->orderGiftRow($mine, $wallet, OrderGiftStatus::Void, ['reason' => GiftVoid::Failed]);
        $void = $this->orderGiftRow($this->order(), $wallet, OrderGiftStatus::Void, ['reason' => GiftVoid::Used]);
        $back = $this->orderGiftRow($this->order(OrderStatus::Refunded), $other->items->first(), OrderGiftStatus::TakenBack);
        $open = $this->orderGiftRow($this->order(OrderStatus::Pending), $days, OrderGiftStatus::Promised);
        $this->orderGiftRow($this->order(OrderStatus::Cancelled), $days, OrderGiftStatus::Promised);

        $page = $this->given();
        self::assertSame([$back->id, $void->id, $failed->id, $given->id], self::ids($page));
        self::assertSame(['page' => 1, 'per_page' => 25, 'total' => 4, 'last_page' => 1], $page['meta']);
        $row = $page['gifts'][3];
        self::assertSame([
            'order' => ['id' => $mine->id, 'type' => 'purchase', 'status' => 'fulfilled', 'amount' => '120000.00'],
            'customer' => ['id' => $ali->id, 'name' => 'Ali', 'username' => 'ali', 'telegram_id' => self::TELEGRAM_ID, 'email' => null],
            'created_at' => '2026-10-08T12:00:00+00:00',
        ], array_diff_key($row, ['gift' => 0]));
        self::assertSame(['۵ روز زمان اضافه', 'نوروز', 'given', '5', false], [$row['gift']['words'], $row['gift']['offer_name'], $row['gift']['status'], $row['gift']['amount'], $row['gift']['retry']]);
        self::assertTrue($page['gifts'][2]['gift']['retry']);

        self::assertSame([$void->id, $failed->id], self::ids($this->given('status=void')));
        self::assertSame([$failed->id], self::ids($this->given('status=failed')));
        self::assertSame([$open->id], self::ids($this->given('status=promised')), 'an order dropped unpaid waits for nothing');
        self::assertSame([$back->id], self::ids($this->given("offer={$other->id}")));
        self::assertSame([$void->id, $failed->id], self::ids($this->given('kind=wallet')));
        self::assertSame([$failed->id, $given->id], self::ids($this->given("user={$ali->id}")));
        self::assertSame([$failed->id, $given->id], self::ids($this->given('search=ali')));
        self::assertSame([$failed->id, $given->id], self::ids($this->given('search=' . rawurlencode("#{$mine->id}"))));
        self::assertSame([$given->id], self::ids($this->given("search={$mine->id}&kind=days")));

        foreach (range(1, 24) as $_) {
            $this->orderGiftRow($mine, $days);
        }
        $second = $this->given('page=2');
        self::assertSame([[$void->id, $failed->id, $given->id], 28, 2], [array_slice(self::ids($second), -3), $second['meta']['total'], $second['meta']['last_page']]);
    }

    public function testAnotherShopsGiftsAreNoneOfTheReports(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function (): void {
            $offer = $this->giftOfferRow('نماینده', [['kind' => GiftKind::Wallet, 'amount' => '20000']]);
            $this->orderGiftRow($this->order(), $offer->items->first());
            $this->orderGiftRow($this->order(), $offer->items->first(), OrderGiftStatus::Void, ['reason' => GiftVoid::Failed]);
        });

        self::assertSame([0, 0, []], [$this->report('all')['orders'], $this->report('all')['failed'], $this->given()['gifts']]);
        $_SESSION = [];
        $this->loginAsAgent($bot);
        $report = $this->decode($this->get('/api/agent/purchase-gifts/report?range=all'))['report'];
        self::assertSame([1, '120000.00', '20000.00', 1, ['نماینده']], [$report['orders'], $report['sales'], $report['cost'], $report['failed'], array_column($report['offers'], 'name')]);
        self::assertSame(2, $this->decode($this->get('/api/agent/purchase-gifts/given'))['meta']['total']);
        self::assertSame([1, 2], [GiftOffer::query()->withoutGlobalScope(CurrentBot::SCOPE)->count(), OrderGift::query()->withoutGlobalScope(CurrentBot::SCOPE)->count()]);
    }

    /** @return array<string, mixed> */
    private function report(string $range): array
    {
        return $this->decode($this->get("/api/admin/purchase-gifts/report?range={$range}"))['report'];
    }

    /** @return array<string, mixed> */
    private function given(string $query = ''): array
    {
        return $this->decode($this->get('/api/admin/purchase-gifts/given' . ($query === '' ? '' : "?{$query}")));
    }

    /**
     * @param array<string, mixed> $page
     * @return list<int>
     */
    private static function ids(array $page): array
    {
        return array_map(static fn(array $row): int => $row['gift']['id'], $page['gifts']);
    }

    /** @param array<string, mixed> $columns */
    private function order(OrderStatus $status = OrderStatus::Fulfilled, string $amount = '120000', array $columns = []): Order
    {
        return Order::query()->create($columns + ['user_id' => $columns['user_id'] ?? $this->customer(['telegram_id' => ++$this->customers, 'first_name' => 'Sara'])->id, 'type' => 'purchase', 'status' => $status, 'amount' => $amount]);
    }
}
