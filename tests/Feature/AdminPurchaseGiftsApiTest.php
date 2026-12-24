<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Discounts\Services\DiscountForm;
use App\Modules\Metering\MeteredGates;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Exceptions\GiftNotGivenException;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * «هدیه همراه خرید»'s page: an offer saved whole with its gifts — each matched by its id, every refusal at once under its
 * field, what does not belong dropped —, listed with its state, its uses and its warnings, switched and deleted, its
 * orders keeping their gifts; an order's gift on the orders screen, given again by support. Each shop its own.
 */
final class AdminPurchaseGiftsApiTest extends HttpTestCase
{
    use GiftRows;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $this->loginAsAdmin();
    }

    public function testAnOfferIsMadeWithEveryKindOfGiftAndListed(): void
    {
        $server = $this->sellingServer();
        $category = $this->category(['name' => 'ویژه']);
        $plan = $this->plan(['name' => 'یک‌ماهه'], $server);
        $gift = $this->plan(['name' => 'تست', 'price' => '5000.00', 'is_active' => false], $server);

        $made = $this->postJson('/api/admin/purchase-gifts', [
            'name' => ' هدیه نوروز ',
            'mode' => 'all',
            'on_purchase' => true,
            'on_renewal' => true,
            'early_days' => '۵',
            'plan_ids' => [$plan->id],
            'category_ids' => [$category->id],
            'first_purchase_only' => false,
            'starts_at' => '2026-10-01T00:00',
            'ends_at' => '2026-10-20T18:00',
            'max_uses' => '۱٬۰۰۰',
            'per_user' => 2,
            'enabled' => true,
            'items' => [
                ['kind' => 'days', 'amount' => '۵'],
                ['kind' => 'traffic', 'amount' => '2.5'],
                ['kind' => 'traffic', 'amount' => 20, 'percent' => true],
                ['kind' => 'devices', 'amount' => 1],
                ['kind' => 'wallet', 'amount' => '۲۰٬۰۰۰'],
                ['kind' => 'wallet', 'amount' => '10', 'percent' => true, 'max_amount' => '50,000'],
                ['kind' => 'service', 'plan_id' => $gift->id],
                ['kind' => 'code', 'amount' => '20', 'percent' => true, 'max_amount' => '30000', 'code_days' => '۳۰'],
                ['kind' => 'code', 'amount' => '15000', 'code_days' => 7, 'code_for_friend' => true],
            ],
        ]);

        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $offer = $this->decode($made)['offer'];
        $items = $offer['items'];
        unset($offer['items']);
        self::assertSame([
            'id' => $offer['id'],
            'name' => 'هدیه نوروز',
            'mode' => 'all',
            'on_purchase' => true,
            'on_renewal' => true,
            'early_days' => 5,
            'plans' => [['id' => $plan->id, 'name' => 'یک‌ماهه']],
            'categories' => [['id' => $category->id, 'name' => 'ویژه']],
            'first_purchase_only' => false,
            'starts_at' => '2026-09-30T20:30:00+00:00',
            'ends_at' => '2026-10-20T14:30:00+00:00',
            'max_uses' => 1000,
            'per_user' => 2,
            'enabled' => true,
            'state' => 'active',
            'uses' => 0,
            'warnings' => [],
            'created_at' => '2026-10-08T12:00:00+00:00',
            'updated_at' => '2026-10-08T12:00:00+00:00',
        ], $offer, 'the window on the shop\'s clock');
        $blank = ['percent' => false, 'max_amount' => null, 'plan' => null, 'code_days' => null, 'code_for_friend' => false, 'weight' => 1];
        self::assertEquals([
            ['kind' => 'days', 'amount' => '5', 'words' => '۵ روز زمان اضافه'] + $blank,
            ['kind' => 'traffic', 'amount' => '2.5', 'words' => '۲٫۵ گیگابایت حجم اضافه'] + $blank,
            ['kind' => 'traffic', 'amount' => '20', 'percent' => true, 'words' => '۲۰٪ حجم اضافه'] + $blank,
            ['kind' => 'devices', 'amount' => '1', 'words' => '۱ کاربر اضافه'] + $blank,
            ['kind' => 'wallet', 'amount' => '20000.00', 'words' => '۲۰٬۰۰۰ تومان شارژ کیف پول'] + $blank,
            ['kind' => 'wallet', 'amount' => '10', 'percent' => true, 'max_amount' => '50000.00', 'words' => 'شارژ کیف پول به اندازه ۱۰٪ مبلغ پرداختی، تا ۵۰٬۰۰۰ تومان'] + $blank,
            ['kind' => 'service', 'amount' => null, 'plan' => ['id' => $gift->id, 'name' => 'تست'], 'words' => 'سرویس رایگان «تست»'] + $blank,
            ['kind' => 'code', 'amount' => '20', 'percent' => true, 'max_amount' => '30000.00', 'code_days' => 30, 'words' => 'کد ۲۰٪ تخفیف تا سقف ۳۰٬۰۰۰ تومان برای خرید یا تمدید بعدی'] + $blank,
            ['kind' => 'code', 'amount' => '15000.00', 'code_days' => 7, 'code_for_friend' => true, 'words' => 'کد ۱۵٬۰۰۰ تومان تخفیف برای خرید اول یک دوست'] + $blank,
        ], array_map(static fn(array $item): array => array_diff_key($item, ['id' => 0]), $items));

        self::assertSame([['items' => $items] + $offer], array_map(static fn(array $row): array => ['items' => $row['items']] + array_replace($offer, array_diff_key($row, ['items' => 0])), $this->offers()));
    }

    public function testEveryRefusalOfTheFormComesAtOnceUnderItsField(): void
    {
        $metered = $this->plan(['name' => 'مصرفی', 'billing' => 'usage', 'gb_price' => '2000.00', 'duration_hours' => 0, 'traffic_gb' => 0]);
        $hidden = $this->plan(['name' => 'پنهان']);
        $hidden->forceFill(['hidden_by_owner' => true])->save();

        $this->assertRefusals([
            'name' => 'نام هدیه را بنویسید؛ مشتری همین نام را می‌بیند.',
            'on_purchase' => 'دست‌کم یکی از «خرید» و «تمدید» را انتخاب کنید.',
            'plan_ids' => 'یکی از پلن‌های انتخاب‌شده دیگر وجود ندارد.',
            'ends_at' => 'زمان پایان باید بعد از زمان شروع باشد.',
            'max_uses' => '«حداکثر چند سفارش» باید عددی از 1 به بالا باشد؛ خالی یعنی بدون سقف.',
            'per_user' => '«حداکثر چند بار برای هر مشتری» باید عددی از 1 به بالا باشد؛ خالی یعنی بدون سقف.',
            'items.0.amount' => 'تعداد روز باید عددی بین 1 تا 365 باشد.',
            'items.1.amount' => 'حجم باید عددی بین 0.01 تا 10000 گیگابایت باشد.',
            'items.1.weight' => 'وزن هدیه باید عددی بین 1 تا 1000 باشد.',
            'items.2.amount' => 'درصد حجم باید عددی بین 1 تا 500 باشد.',
            'items.3.amount' => 'تعداد کاربر باید عددی بین 1 تا 100 باشد.',
            'items.4.amount' => 'مبلغ شارژ باید بین ۱٬۰۰۰ تومان تا ۵۰۰٬۰۰۰٬۰۰۰ تومان باشد.',
            'items.5.amount' => 'درصد شارژ باید عددی بین 1 تا 100 باشد.',
            'items.5.max_amount' => 'سقف باید بین ۱٬۰۰۰ تومان تا ۵۰۰٬۰۰۰٬۰۰۰ تومان باشد؛ خالی یعنی بدون سقف.',
            'items.6.plan_id' => MeteredGates::PRIZE_PLAN,
            'items.7.amount' => 'مبلغ تخفیف باید بین ۱٬۰۰۰ تومان تا ۱٬۰۰۰٬۰۰۰٬۰۰۰ تومان باشد.',
            'items.7.code_days' => 'اعتبار کد باید عددی بین 1 تا 365 روز باشد.',
            'items.8.kind' => 'نوع هدیه را انتخاب کنید.',
        ], [
            'name' => '',
            'mode' => 'random',
            'on_purchase' => false,
            'plan_ids' => [999],
            'starts_at' => '2026-10-20T00:00',
            'ends_at' => '2026-10-10T00:00',
            'max_uses' => 0,
            'per_user' => 'x',
            'items' => [
                ['kind' => 'days', 'amount' => 366, 'weight' => 1],
                ['kind' => 'traffic', 'amount' => '0', 'weight' => 0],
                ['kind' => 'traffic', 'amount' => 501, 'percent' => true, 'weight' => 1],
                ['kind' => 'devices', 'amount' => '1.5', 'weight' => 1],
                ['kind' => 'wallet', 'amount' => 999, 'weight' => 1],
                ['kind' => 'wallet', 'amount' => 101, 'percent' => true, 'max_amount' => 10, 'weight' => 1],
                ['kind' => 'service', 'plan_id' => $metered->id, 'weight' => 1],
                ['kind' => 'code', 'amount' => 500, 'weight' => 1000],
                ['kind' => 'nothing'],
            ],
        ], described: false);
        $this->assertRefusals(['first_purchase_only' => 'تمدید خرید اول نیست؛ «فقط خرید اول» را با «تمدید» روشن نکنید.', 'early_days' => 'تعداد روز مانده را بین 1 تا 365 بنویسید؛ اگر هدیه برای همه تمدیدهاست، «فقط تمدید زودهنگام» را خاموش کنید.'], ['on_renewal' => true, 'early_days' => 0, 'first_purchase_only' => true]);
        $this->assertRefusals(['name' => 'نام حداکثر 64 کاراکتر است.', 'mode' => 'روش دادن هدیه‌ها را انتخاب کنید.', 'plan_ids' => 'دست‌کم یک دسته یا پلن انتخاب کنید؛ برای همه پلن‌ها، «همه پلن‌ها» را انتخاب کنید.', 'items' => 'دست‌کم یک هدیه اضافه کنید.'], ['name' => str_repeat('ا', 65), 'mode' => 'some', 'plan_ids' => [], 'category_ids' => [], 'items' => []], described: false);
        foreach ([['plan_ids' => [], 'category_ids' => null], ['plan_ids' => []], ['plan_ids' => null, 'category_ids' => []]] as $nothing) {
            $this->assertRefusals(['plan_ids' => DiscountForm::NO_PLAN_CHOSEN], $nothing);
        }
        $this->assertRefusals(['items' => 'برای «یکی به انتخاب مشتری» دست‌کم 2 هدیه لازم است.'], ['mode' => 'choice']);
        $this->assertRefusals(['items' => 'حداکثر 10 هدیه می‌شود اضافه کرد.'], ['items' => array_fill(0, 11, ['kind' => 'days', 'amount' => 1])]);
        $this->assertRefusals([
            'on_renewal' => 'مقدار این گزینه باید روشن یا خاموش باشد.',
            'items.0.plan_id' => 'پلنی را انتخاب کنید که سرویسش هدیه داده می‌شود.',
            'items.1.plan_id' => 'این پلن در فروشگاه نیست.',
            'items.2.plan_id' => 'این پلن از فروش پنهان شده است؛ پلن دیگری را انتخاب کنید.',
            'items.3.percent' => 'مقدار این گزینه باید روشن یا خاموش باشد.',
        ], ['on_renewal' => null, 'items' => [['kind' => 'service'], ['kind' => 'service', 'plan_id' => 999], ['kind' => 'service', 'plan_id' => $hidden->id], ['kind' => 'wallet', 'amount' => 1000, 'percent' => 'maybe']]], described: false);
        self::assertSame(0, GiftOffer::query()->count() + GiftItem::query()->count(), 'nothing half saved');
    }

    public function testWhatDoesNotBelongToAKindOrToWhenItHoldsIsDropped(): void
    {
        $plan = $this->plan();

        $offer = $this->saved(['early_days' => 'whatever', 'items' => [
            ['kind' => 'days', 'amount' => 3, 'percent' => true, 'max_amount' => '1', 'plan_id' => 999, 'code_days' => 'x', 'code_for_friend' => true, 'weight' => 'x'],
            ['kind' => 'wallet', 'amount' => 5000, 'max_amount' => 'x'],
            ['kind' => 'traffic', 'amount' => 10, 'percent' => true, 'max_amount' => 'x'],
            ['kind' => 'service', 'plan_id' => $plan->id, 'amount' => 'x'],
        ]]);

        self::assertNull($offer['early_days'], 'no renewal: no early one');
        self::assertSame([['3', false, null, null, null, false, 1], ['5000.00', false, null, null, null, false, 1], ['10', true, null, null, null, false, 1], [null, false, null, ['id' => $plan->id, 'name' => 'یک‌ماهه'], null, false, 1]], array_map(static fn(array $item): array => [$item['amount'], $item['percent'], $item['max_amount'], $item['plan'], $item['code_days'], $item['code_for_friend'], $item['weight']], $offer['items']));
    }

    public function testAnOffersGiftsAreMatchedByTheirIds(): void
    {
        $offer = $this->saved(['items' => [['kind' => 'days', 'amount' => 3], ['kind' => 'wallet', 'amount' => 5000], ['kind' => 'devices', 'amount' => 1]]]);
        [$days, $wallet, $devices] = array_column($offer['items'], 'id');
        $order = $this->order();
        $kept = $this->orderGiftRow($order, GiftItem::query()->findOrFail($devices));

        $changed = $this->decode($this->putJson("/api/admin/purchase-gifts/{$offer['id']}", $this->form(['mode' => 'random', 'items' => [
            ['id' => $wallet, 'kind' => 'wallet', 'amount' => 8000, 'weight' => 3],
            ['kind' => 'traffic', 'amount' => 1, 'weight' => 2],
            ['id' => $days, 'kind' => 'days', 'amount' => 3, 'weight' => 1],
        ]])))['offer'];

        self::assertSame(['random', [$wallet, $days]], [$changed['mode'], [$changed['items'][0]['id'], $changed['items'][2]['id']]]);
        self::assertGreaterThan($devices, $changed['items'][1]['id'], 'a new one');
        self::assertSame([['8000.00', 3], ['1', 2], ['3', 1]], array_map(static fn(array $item): array => [$item['amount'], $item['weight']], $changed['items']));
        self::assertNull(GiftItem::query()->find($devices), 'the one left out is gone');
        self::assertSame([null, $offer['id'], '1.00'], [$kept->refresh()->gift_item_id, $kept->gift_offer_id, $kept->amount], 'the order keeps what it was given');

        $other = $this->saved(['name' => 'دیگر']);
        $words = 'این مورد دیگر در این هدیه نیست؛ هدیه را ببندید و از نو باز کنید.';
        $refused = $this->putJson("/api/admin/purchase-gifts/{$offer['id']}", $this->form(['items' => [['id' => $wallet, 'kind' => 'wallet', 'amount' => 1000], ['id' => $wallet, 'kind' => 'days', 'amount' => 0], ['id' => $other['items'][0]['id'], 'kind' => 'days', 'amount' => 1]]]));
        self::assertSame(['items.1.amount' => ['تعداد روز باید عددی بین 1 تا 365 باشد.'], 'items.1.id' => [$words], 'items.2.id' => [$words]], self::sorted($this->decode($refused)['errors']), 'the same gift twice, and another offer\'s');
        self::assertSame('8000.00', GiftItem::query()->findOrFail($wallet)->amount);
    }

    /** A save on a form opened before someone else's is refused whole: theirs stands, its gifts too. */
    public function testASaveOverSomeoneElsesIsRefused(): void
    {
        $opened = $this->saved();
        $path = "/api/admin/purchase-gifts/{$opened['id']}";
        $items = [['id' => $opened['items'][0]['id'], 'kind' => 'days', 'amount' => 9]];
        $theirs = $this->decode($this->putJson($path, $this->form(['updated_at' => $opened['updated_at'], 'items' => $items])))['offer'];
        self::assertNotSame($opened['updated_at'], $theirs['updated_at'], 'its gifts alone changed, in the same second');

        $late = $this->putJson($path, $this->form(['name' => 'دیگر', 'updated_at' => $opened['updated_at']]));
        self::assertSame([422, ['updated_at']], [$late->getStatusCode(), array_keys($this->decode($late)['errors'])]);
        self::assertStringContainsString('کس دیگری همین مورد را تغییر داده است', $this->decode($late)['errors']['updated_at'][0]);
        self::assertSame(['هدیه', '9'], [$this->offers()[0]['name'], $this->offers()[0]['items'][0]['amount']], 'nothing of it was saved');

        $this->json('PATCH', $path, ['enabled' => false]);
        self::assertSame(422, $this->putJson($path, $this->form(['updated_at' => $theirs['updated_at']]))->getStatusCode(), 'the switch is a save too');
        self::assertSame(200, $this->putJson($path, $this->form(['updated_at' => $this->offers()[0]['updated_at']]))->getStatusCode());
        self::assertSame(200, $this->putJson($path, $this->form())->getStatusCode(), 'one that says nothing of it is saved');
    }

    /** What became of a gift or a plan by itself holds no other change of the offer back; made anew, or changed, it is refused. */
    public function testWhatStoodAlreadyIsNotRefusedForWhatBecameOfIt(): void
    {
        [$one, $two, $only] = [$this->plan(['name' => 'یک']), $this->plan(['name' => 'دو']), $this->plan(['name' => 'تنها'])];
        $offer = $this->saved(['plan_ids' => [$only->id], 'items' => [['kind' => 'service', 'plan_id' => $one->id], ['kind' => 'service', 'plan_id' => $two->id], ['kind' => 'days', 'amount' => 3]]]);
        [$first, $second, $days] = array_column($offer['items'], 'id');
        $one->delete();
        $two->delete();
        $only->delete();
        $path = "/api/admin/purchase-gifts/{$offer['id']}";
        $gone = ['id' => $second, 'kind' => 'service', 'plan_id' => null];

        $kept = $this->putJson($path, $this->form(['plan_ids' => [], 'category_ids' => [], 'items' => [$gone, ['id' => $days, 'kind' => 'days', 'amount' => 4]]]));
        self::assertSame(200, $kept->getStatusCode(), (string) $kept->getBody());
        self::assertSame([$second, $days], array_column($this->decode($kept)['offer']['items'], 'id'), 'one of the two taken out, the other as it was');
        self::assertNotSame([], $this->decode($kept)['offer']['warnings'], 'and said');
        self::assertNull(GiftItem::query()->find($first));

        $refused = $this->putJson($path, $this->form(['items' => [$gone, ['kind' => 'service', 'plan_id' => null]]]));
        self::assertSame(['items.1.plan_id'], array_keys($this->decode($refused)['errors']), 'a new one of no plan');
    }

    public function testTheListIsSearchedAndFilteredByState(): void
    {
        $active = $this->giftOfferRow('هدیه نوروز');
        $off = $this->giftOfferRow('یلدا', overrides: ['enabled' => false]);
        $scheduled = $this->giftOfferRow('هدیه تابستان', overrides: ['starts_at' => now()->addDay()]);
        $ended = $this->giftOfferRow('هدیه بهار', overrides: ['ends_at' => now()->subDay()]);
        $used = $this->giftOfferRow('هدیه محدود', overrides: ['max_uses' => 1]);
        $this->orderGiftRow($this->order(), $used->items->first(), OrderGiftStatus::Promised);

        self::assertSame([[$used->id, 'used_up'], [$ended->id, 'ended'], [$scheduled->id, 'scheduled'], [$off->id, 'off'], [$active->id, 'active']], array_map(static fn(array $row): array => [$row['id'], $row['state']], $this->offers()), 'the newest first');
        self::assertSame([$used->id], array_column($this->offers('state=used_up'), 'id'));
        self::assertSame([$ended->id, $scheduled->id], array_column(array_filter($this->offers('search=' . rawurlencode('هدیه')), static fn(array $row): bool => $row['state'] !== 'active' && $row['state'] !== 'used_up'), 'id'));
        self::assertSame([$active->id], array_column($this->offers('search=' . rawurlencode('هدیه') . '&state=active'), 'id'));
        self::assertSame([], $this->offers('search=' . rawurlencode('%')));
    }

    public function testAnOffersUsesAreTheOrdersThatTakeIt(): void
    {
        $offer = $this->giftOfferRow(items: [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Devices, 'amount' => '1']]);
        [$days, $devices] = $offer->items->all();
        $given = $this->order(OrderStatus::Fulfilled);
        $this->orderGiftRow($given, $days);
        $this->orderGiftRow($given, $devices);
        $this->orderGiftRow($this->order(OrderStatus::Fulfilled), $days, OrderGiftStatus::Due);
        $this->orderGiftRow($this->order(), $days, OrderGiftStatus::Promised);
        $this->orderGiftRow($this->order(OrderStatus::Cancelled), $days, OrderGiftStatus::Promised);
        $this->orderGiftRow($this->order(OrderStatus::Refunded), $days, OrderGiftStatus::TakenBack);
        $this->orderGiftRow($this->order(OrderStatus::Fulfilled), $days, OrderGiftStatus::Void, ['reason' => GiftVoid::NotFirst]);

        self::assertSame(3, $this->offers()[0]['uses'], 'each order once: given, being given, and an unpaid one still open');
        $deleted = $this->deleteJson("/api/admin/purchase-gifts/{$offer->id}");
        self::assertSame([200, ['orders' => 3]], [$deleted->getStatusCode(), $this->decode($deleted)]);
        self::assertSame([0, 7, 0], [GiftItem::query()->count(), OrderGift::query()->where('offer_name', 'هدیه نوروز')->count(), OrderGift::query()->whereNotNull('gift_offer_id')->count()], 'the orders keep theirs, by the name it had');
    }

    public function testAnOfferIsSwitchedOffAndOn(): void
    {
        $offer = $this->saved();

        $off = $this->decode($this->patchJson("/api/admin/purchase-gifts/{$offer['id']}", ['enabled' => false]))['offer'];
        self::assertSame([false, 'off'], [$off['enabled'], $off['state']]);
        self::assertSame(422, $this->unchecked()->json('PATCH', "/api/admin/purchase-gifts/{$offer['id']}", ['enabled' => 'x'])->getStatusCode());
        self::assertSame('active', $this->decode($this->patchJson("/api/admin/purchase-gifts/{$offer['id']}", ['enabled' => true]))['offer']['state']);
    }

    public function testAnOfferSaysWhatOfItReachesNobody(): void
    {
        $server = $this->sellingServer();
        $unlimited = $this->plan(['name' => 'نامحدود', 'duration_hours' => 0, 'traffic_gb' => 0, 'ip_limit' => 0], $server);
        $limited = $this->plan(['name' => 'محدود'], $server);
        $free = $this->plan(['name' => 'رایگان', 'price' => '0.00'], $server);
        $gone = $this->plan(['name' => 'رفته'], $server);
        $every = [['kind' => 'days', 'amount' => 5], ['kind' => 'traffic', 'amount' => 5], ['kind' => 'devices', 'amount' => 1]];

        self::assertSame([], $this->saved(['items' => $every])['warnings'], 'some plan takes each');
        self::assertSame([
            '«۵ روز زمان اضافه» به کسی داده نمی‌شود: هیچ‌کدام از پلن‌های این هدیه زمان محدودی ندارد که بیشتر شود، یا پنل سرورش بسته آماده می‌فروشد.',
            '«۵ گیگابایت حجم اضافه» به کسی داده نمی‌شود: هیچ‌کدام از پلن‌های این هدیه حجم محدودی ندارد که بیشتر شود، یا پنل سرورش بسته آماده می‌فروشد.',
            '«۱ کاربر اضافه» به کسی داده نمی‌شود: هیچ‌کدام از پلن‌های این هدیه محدودیت کاربر ندارد که بیشتر شود، یا پنل سرورش تعداد کاربر را محدود نمی‌کند.',
        ], $this->saved(['plan_ids' => [$unlimited->id], 'items' => $every])['warnings']);
        self::assertSame(['«سرویس رایگان محدود» به کسی داده نمی‌شود: هیچ‌کدام از پلن‌های این هدیه قیمتی ندارد، و سفارش رایگان این هدیه را نمی‌گیرد.'], $this->saved(['plan_ids' => [$free->id], 'items' => [['kind' => 'service', 'plan_id' => $limited->id]]])['warnings']);

        $named = $this->saved(['name' => 'رفته', 'plan_ids' => [$gone->id]]);
        $service = $this->saved(['name' => 'سرویس', 'plan_ids' => [$limited->id], 'items' => [['kind' => 'service', 'plan_id' => $gone->id]]]);
        self::assertSame([[], []], [$named['warnings'], $service['warnings']]);
        $gone->delete();
        $warnings = array_column($this->offers(), 'warnings', 'id');
        self::assertSame(['هیچ پلنی از پلن‌ها و دسته‌های این هدیه در فروشگاه نیست؛ تا پلن دیگری انتخاب نشود، به هیچ سفارشی نمی‌رسد.'], $warnings[$named['id']]);
        self::assertSame(['«سرویس رایگان (پلن آن حذف شده)» به کسی داده نمی‌شود: پلن آن حذف یا از فروش پنهان شده است.'], $warnings[$service['id']]);
        self::assertNull($this->offers()[0]['items'][0]['plan']);
    }

    public function testAnOfferWhosePlansNobodyBuysOrRenewsIsWarnedOf(): void
    {
        $server = $this->sellingServer();
        $off = $this->plan(['name' => 'خاموش', 'is_active' => false], $server);
        $renewed = $this->plan(['name' => 'فقط تمدید', 'for_purchase' => false], $server);
        $bought = $this->plan(['name' => 'فقط خرید', 'for_renewal' => false], $server);
        $usage = $this->plan(['name' => 'مصرفی', 'billing' => 'usage', 'gb_price' => '2000.00', 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false], $server);
        $warned = fn(array $plans, bool $purchase, bool $renewal): array => $this->saved(['plan_ids' => array_column($plans, 'id'), 'on_purchase' => $purchase, 'on_renewal' => $renewal])['warnings'];
        $purchases = 'هیچ‌کدام از پلن‌های این هدیه الان خریده نمی‌شود: پلن غیرفعال است یا «در خرید» آن خاموش است؛ این هدیه به هیچ خریدی نمی‌رسد.';
        $renewals = 'هیچ‌کدام از پلن‌های این هدیه تمدید نمی‌شود: «در تمدید» آن‌ها خاموش است؛ این هدیه به هیچ تمدیدی نمی‌رسد.';

        self::assertSame([$purchases], $warned([$off, $renewed], true, false));
        self::assertSame([], $warned([$off, $bought], true, false), 'one of them is sold');
        self::assertSame([$renewals], $warned([$bought], false, true));
        self::assertSame([], $warned([$off], false, true), 'a plan switched off still renews what was sold on it');
        self::assertSame([$purchases], $warned([$off], true, true), 'its renewals still get it');
        self::assertSame([$renewals], $warned([$bought], true, true));
        self::assertSame(['همه پلن‌های این هدیه «پرداخت به ازای مصرف» هستند و با این پلن‌ها هدیه‌ای نمی‌آید؛ تا پلن دیگری انتخاب نشود، به هیچ سفارشی نمی‌رسد.'], $warned([$usage], true, false));
        self::assertSame([], $warned([$usage, $bought], true, false));
    }

    public function testAFreeServiceNoServerDeliversIsWarnedOf(): void
    {
        $server = $this->sellingServer();
        $sold = $this->plan(['name' => 'یک‌ماهه'], $server);
        $off = $this->plan(['name' => 'تست', 'is_active' => false], $server);
        $nowhere = $this->plan(['name' => 'بی‌سرور']);
        $gives = fn(int $plan): array => $this->saved(['plan_ids' => [$sold->id], 'items' => [['kind' => 'service', 'plan_id' => $plan]]])['warnings'];

        self::assertSame(['«سرویس رایگان بی‌سرور» به کسی داده نمی‌شود: پلن آن الان روی هیچ سروری قابل فروش نیست؛ سرورهای آن پلن را ببینید.'], $gives($nowhere->id));
        self::assertSame([], $gives($off->id), 'a plan off sale is still given');
    }

    public function testAnOfferOffOrEndedIsWarnedOfNothing(): void
    {
        $gone = $this->plan([], $this->sellingServer());
        $states = ['active' => [], 'scheduled' => ['starts_at' => now()->addDay()], 'off' => ['enabled' => false], 'ended' => ['ends_at' => now()->subDay()]];
        foreach ($states as $name => $columns) {
            $this->giftOfferRow($name, overrides: $columns + ['plan_ids' => [$gone->id]]);
        }
        $gone->delete();

        self::assertSame(['ended' => 0, 'off' => 0, 'scheduled' => 1, 'active' => 1], array_map(count(...), array_column($this->offers(), 'warnings', 'name')));
    }

    public function testAGiftForServicesThatOnlyPackagePanelsSellIsWarnedOf(): void
    {
        // Marzban keeps no device limit; a connector this installation does not have gives nothing.
        $marzban = $this->plan(['name' => 'مرزبان'], $this->panelServer('MZ', ['driver' => 'marzban']));
        $absent = $this->plan(['name' => 'ناشناس'], $this->panelServer('XX', ['driver' => 'gone-panel']));

        self::assertCount(1, $this->saved(['plan_ids' => [$marzban->id], 'items' => [['kind' => 'days', 'amount' => 5], ['kind' => 'devices', 'amount' => 1]]])['warnings'], 'the devices alone');
        self::assertCount(2, $this->saved(['plan_ids' => [$absent->id], 'items' => [['kind' => 'days', 'amount' => 5], ['kind' => 'devices', 'amount' => 1]]])['warnings']);
        self::assertSame([], $this->saved(['plan_ids' => [$marzban->id, $this->plan([], $this->panelServer())->id], 'items' => [['kind' => 'devices', 'amount' => 1]]])['warnings'], '3x-ui keeps one');
    }

    public function testAPlanAnOfferGivesIsNotDeletedAndTheRefusalNamesTheOffer(): void
    {
        $server = $this->sellingServer();
        [$given, $sold] = [$this->plan(['name' => 'هدیه'], $server), $this->plan(['name' => 'فروخته'], $server)];
        $offer = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Service, 'plan_id' => $given->id]], ['enabled' => false]);
        $refused = function (string $place) use ($given): void {
            $response = $this->deleteJson("/api/admin/plans/{$given->id}");
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(sprintf(PlanService::DELETE_GIVEN, $place), $this->decode($response)['message']);
            self::assertTrue(Plan::query()->whereKey($given->id)->exists());
        };

        $refused('هدیه «نوروز» در «هدیه همراه خرید»');
        self::assertSame($given->id, $offer->items()->sole()->plan_id, 'the offer keeps its gift');

        // The offer gone, an order still waits for the service it was promised.
        $order = $this->purchaseOrder($this->customer(), $sold, $server);
        $promised = $this->orderGiftRow($order, $offer->items()->sole(), OrderGiftStatus::Promised);
        $offer->delete();
        $refused('۱ سفارش که سرویس رایگان این پلن را هدیه می‌گیرد');

        // Nobody waits for it any more; a prize alone holds no plan: it is given no more once its plan is gone.
        $promised->update(['status' => OrderGiftStatus::Void]);
        $slice = $this->wheelPrize('یک ماه رایگان', ['kind' => RewardKind::Plan, 'amount' => null, 'plan_id' => $given->id]);
        self::assertSame(204, $this->deleteJson("/api/admin/plans/{$given->id}")->getStatusCode());
        self::assertNull($slice->refresh()->plan_id);
    }

    public function testAnEarlyRenewalTheShopNeverOpensIsWarnedOf(): void
    {
        $this->plan([], $this->sellingServer());
        $this->botSettings('renewal', ['renew_window_days' => 3]);
        $early = fn(int $days): array => $this->saved(['on_renewal' => true, 'early_days' => $days])['warnings'];

        $words = static fn(string $days): array => ["تمدید فقط در ۳ روز پایانی سرویس باز می‌شود («آستانه مجاز تمدید» در تنظیمات)؛ تمدید با دست‌کم {$days} روز مانده ممکن نیست و این هدیه به هیچ تمدیدی نمی‌رسد."];

        self::assertSame($words('۵'), $early(5));
        self::assertSame($words('۳'), $early(3), 'with three days left it opens: nobody renews with more');
        self::assertSame([], $early(2));
        $this->botSettings('renewal', ['renew_window_days' => 3, 'renew_window_percent' => 20]);
        self::assertSame([], $early(5), 'little traffic left opens it earlier');
    }

    public function testWalletCreditThatGivesTheWholePriceBackIsWarnedOf(): void
    {
        $this->plan(['name' => 'ارزان', 'price' => '20000.00'], $this->sellingServer());
        $words = 'شارژ کیف پول این هدیه همه پول پلن «ارزان» را برمی‌گرداند و سقفی برای هر مشتری ندارد؛ مشتری می‌تواند با همان پول بارها بخرد. «حداکثر چند بار برای هر مشتری» یا «فقط خرید اول» جلوی آن را می‌گیرد.';
        $two = ['items' => [['kind' => 'wallet', 'amount' => 10000], ['kind' => 'wallet', 'amount' => 50, 'percent' => true]]];

        self::assertSame([$words], $this->saved($two)['warnings'], 'together');
        self::assertSame([], $this->saved(['mode' => 'choice'] + $two)['warnings'], 'one of them alone is half');
        self::assertSame([], $this->saved(['per_user' => 1] + $two)['warnings']);
        self::assertSame([], $this->saved(['first_purchase_only' => true] + $two)['warnings']);
        self::assertSame([$words], $this->saved(['items' => [['kind' => 'wallet', 'amount' => 100, 'percent' => true]]])['warnings']);
        self::assertSame([], $this->saved(['items' => [['kind' => 'wallet', 'amount' => 100, 'percent' => true, 'max_amount' => 5000]]])['warnings'], 'its ceiling is below the price');
    }

    public function testAnOrderShowsItsGiftsAndSupportGivesOneAgain(): void
    {
        $customer = $this->customer();
        $order = $this->order(OrderStatus::Fulfilled, ['user_id' => $customer->id]);
        $code = $this->discountCode('GIFT-7K3M9Q', 20, ['ends_at' => now()->addDays(30)]);
        $offer = $this->giftOfferRow(items: [['kind' => GiftKind::Wallet, 'amount' => '20000'], ['kind' => GiftKind::Traffic, 'amount' => '10'], ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'max_amount' => '30000', 'code_days' => 30]]);
        [$wallet, $traffic, $coded] = $offer->items->all();
        $failed = $this->orderGiftRow($order, $wallet, OrderGiftStatus::Void, ['reason' => GiftVoid::Failed]);
        $this->orderGiftRow($order, $traffic, columns: ['bytes' => 10 * Traffic::GIGABYTE]);
        $this->orderGiftRow($order, $coded, columns: ['percent' => true, 'max_amount' => '30000', 'code_days' => 30, 'discount_code_id' => $code->id]);
        $box = $this->giftOfferRow('جعبه', overrides: ['mode' => GiftMode::Random]);
        $this->orderGiftRow($order, null, OrderGiftStatus::Promised, ['options' => [['kind' => 'days', 'gift_item_id' => null, 'amount' => '5', 'weight' => 2], ['kind' => 'devices', 'gift_item_id' => null, 'amount' => '1', 'weight' => 1], ['kind' => 'wallet', 'gift_item_id' => null, 'amount' => '5000', 'weight' => 1]]], $box);

        $gifts = $this->decode($this->get("/api/admin/orders/{$order->id}"))['order']['gifts'];

        $blank = ['offer_id' => $offer->id, 'offer_name' => 'هدیه نوروز', 'mode' => 'all', 'amount' => null, 'traffic_gb' => null, 'percent' => false, 'max_amount' => null, 'plan_name' => null, 'code_days' => null, 'for_friend' => false, 'options' => [], 'worth' => null, 'status' => 'given', 'reason' => null, 'given_at' => '2026-10-08T12:00:00+00:00', 'code' => null, 'code_ends_at' => null, 'order_id' => null, 'retry' => false];
        self::assertEquals([
            ['kind' => 'wallet', 'words' => '۲۰٬۰۰۰ تومان شارژ کیف پول', 'amount' => '20000.00', 'worth' => '20000.00', 'status' => 'void', 'reason' => 'تلاش‌ها به جایی نرسید', 'given_at' => null, 'retry' => true] + $blank,
            ['kind' => 'traffic', 'words' => '۱۰ گیگابایت حجم اضافه', 'traffic_gb' => 10] + $blank,
            ['kind' => 'code', 'words' => 'کد ۲۰٪ تخفیف تا سقف ۳۰٬۰۰۰ تومان برای خرید یا تمدید بعدی', 'amount' => '20', 'percent' => true, 'max_amount' => '30000.00', 'code_days' => 30, 'code' => 'GIFT-7K3M9Q', 'code_ends_at' => '2026-11-07T12:00:00+00:00'] + $blank,
            ['offer_id' => $box->id, 'offer_name' => 'جعبه', 'mode' => 'random', 'kind' => null, 'words' => 'یکی از این‌ها: ۵ روز زمان اضافه، ۱ کاربر اضافه یا ۵٬۰۰۰ تومان شارژ کیف پول', 'options' => ['۵ روز زمان اضافه', '۱ کاربر اضافه', '۵٬۰۰۰ تومان شارژ کیف پول'], 'status' => 'promised', 'given_at' => null] + $blank,
        ], array_map(static fn(array $gift): array => array_diff_key($gift, ['id' => 0]), $gifts));
        self::assertSame($gifts, $this->decode($this->get('/api/admin/orders'))['orders'][0]['gifts'], 'the list as the opened order');

        $again = $this->postJson("/api/admin/orders/{$order->id}/gifts/{$failed->id}/give");
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame(['given', false], [$this->decode($again)['order']['gifts'][0]['status'], $this->decode($again)['order']['gifts'][0]['retry']]);
        self::assertSame('20000.00', $customer->balance());

        $twice = $this->postJson("/api/admin/orders/{$order->id}/gifts/{$failed->id}/give");
        self::assertSame([422, GiftNotGivenException::NOT_WAITING], [$twice->getStatusCode(), $this->decode($twice)['message']]);
        self::assertSame(404, $this->postJson("/api/admin/orders/{$this->order(OrderStatus::Fulfilled)->id}/gifts/{$failed->id}/give")->getStatusCode(), 'another order\'s gift');
    }

    public function testAGiftNotGivenIsExplainedToSupportAndToItsCustomerEachInTheirWords(): void
    {
        $gift = $this->giftOfferRow()->items->first();
        $order = $this->order(OrderStatus::Fulfilled);
        $this->orderGiftRow($order, $gift, OrderGiftStatus::Void, ['reason' => GiftVoid::Needless]);
        $dropped = $this->order(OrderStatus::Cancelled);
        $this->orderGiftRow($dropped, $gift, OrderGiftStatus::Promised);
        $read = static function (Order $order, ?PriceStyle $style = null): array {
            $rows = $order->load(OrderDirectory::GIFTS)->gifts->map(static fn(OrderGift $gift): array => OrderDirectory::gift($gift, $order, $style))->all();

            return array_map(static fn(array $row): array => [$row['status'], $row['reason']], $rows);
        };

        self::assertSame([['void', 'سرویس نامحدود بود و هدیه لازم نشد']], $read($order));
        self::assertSame([['void', GiftVoid::Needless->words()]], $read($order, CustomerPriceStyle::orCanonical()));
        self::assertSame([['void', 'سفارش قبل از دادن هدیه بسته شد']], $read($dropped), 'a cancelled order promises nothing');
        self::assertSame([['void', GiftVoid::Closed->words()]], $read($dropped, CustomerPriceStyle::orCanonical()));
        self::assertSame([['void', 'سفارش قبل از دادن هدیه بسته شد', false]], array_map(static fn(array $row): array => [$row['status'], $row['reason'], $row['retry']], $this->decode($this->get("/api/admin/orders/{$dropped->id}"))['order']['gifts']));
    }

    public function testAnAgentsPanelKeepsItsShopsOwn(): void
    {
        $this->giftOfferRow('اصلی');
        $mainPlan = $this->plan(['name' => 'پلن اصلی']);
        $bot = $this->agentBot();
        [$plan, $category] = CurrentBot::run($bot, fn(): array => [$this->plan(['name' => 'پلن نماینده']), $this->category()]);

        $_SESSION = [];
        $this->loginAsAgent($bot);
        self::assertSame([], $this->decode($this->get('/api/agent/purchase-gifts'))['offers']);
        $refused = $this->postJson('/api/agent/purchase-gifts', $this->form(['plan_ids' => [$mainPlan->id], 'items' => [['kind' => 'service', 'plan_id' => $mainPlan->id]]]));
        self::assertSame(['items.0.plan_id', 'plan_ids'], array_keys(self::sorted($this->decode($refused)['errors'])), 'the main shop\'s plan is none of theirs');
        $made = $this->postJson('/api/agent/purchase-gifts', $this->form(['name' => 'نماینده', 'plan_ids' => [$plan->id], 'category_ids' => [$category->id], 'items' => [['kind' => 'service', 'plan_id' => $plan->id]]]));
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        self::assertSame(['نماینده'], array_column($this->decode($this->get('/api/agent/purchase-gifts'))['offers'], 'name'));
        self::assertSame($bot->id, GiftOffer::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('name', 'نماینده')->value('bot_id'));
    }

    public function testTheWebsitesAdminApiHasNoneOfIt(): void
    {
        $offer = $this->giftOfferRow();
        $order = $this->order(OrderStatus::Fulfilled);
        $gift = $this->orderGiftRow($order, $offer->items->first(), OrderGiftStatus::Void, ['reason' => GiftVoid::Failed]);
        $website = $this->website();
        $website->forceFill(['staff_enabled' => true, 'staff_grants' => array_column(StaffGrant::cases(), 'value')])->save();
        $_SESSION = [];
        $this->loginAsStaff($website, $this->customer(['role' => 'admin']));
        self::assertSame(200, $this->get($this->storeApi($website, '/admin/dashboard'))->getStatusCode(), 'the shop\'s admin is in');

        foreach ([['GET', '/purchase-gifts'], ['POST', '/purchase-gifts'], ['GET', '/purchase-gifts/report'], ['GET', '/purchase-gifts/given'], ['PATCH', "/purchase-gifts/{$offer->id}"], ['DELETE', "/purchase-gifts/{$offer->id}"], ['POST', "/orders/{$order->id}/gifts/{$gift->id}/give"]] as [$method, $path]) {
            self::assertSame(404, $this->unchecked()->json($method, $this->storeApi($website, "/admin{$path}"), $method === 'GET' ? null : ['enabled' => false])->getStatusCode(), "{$method} {$path}");
        }
        self::assertSame([true, OrderGiftStatus::Void], [$offer->refresh()->enabled, $gift->refresh()->status]);
    }

    /**
     * A form that would be saved: every plan's purchase, five days more.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function form(array $changes = []): array
    {
        return $changes + ['name' => 'هدیه', 'mode' => 'all', 'on_purchase' => true, 'on_renewal' => false, 'first_purchase_only' => false, 'enabled' => true, 'items' => [['kind' => 'days', 'amount' => 5]]];
    }

    /**
     * @param array<string, mixed> $changes The form's (form())
     * @return array<string, mixed> The offer saved, as it is answered
     */
    private function saved(array $changes = []): array
    {
        $response = $this->postJson('/api/admin/purchase-gifts', $this->form($changes));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['offer'];
    }

    /** @return list<array<string, mixed>> */
    private function offers(string $query = ''): array
    {
        return $this->decode($this->get('/api/admin/purchase-gifts' . ($query === '' ? '' : "?{$query}")))['offers'];
    }

    /**
     * The form refused with exactly these messages, each under its field.
     *
     * @param array<string, string> $messages
     * @param array<string, mixed> $changes The form's (form())
     */
    private function assertRefusals(array $messages, array $changes, bool $described = true): void
    {
        // One the API description has no room for — a hand-written request's — is refused the same.
        $response = ($described ? $this : $this->unchecked())->json('POST', '/api/admin/purchase-gifts', $this->form($changes));

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(self::sorted(array_map(static fn(string $message): array => [$message], $messages)), self::sorted($this->decode($response)['errors']));
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function sorted(array $fields): array
    {
        ksort($fields);

        return $fields;
    }

    /** @param array<string, mixed> $columns */
    private function order(OrderStatus $status = OrderStatus::Pending, array $columns = []): Order
    {
        static $customers = 9000;

        return Order::query()->create($columns + ['user_id' => $columns['user_id'] ?? $this->customer(['telegram_id' => ++$customers])->id, 'type' => 'purchase', 'status' => $status, 'amount' => '120000.00', 'fulfilled_at' => $status === OrderStatus::Fulfilled ? now() : null]);
    }
}
