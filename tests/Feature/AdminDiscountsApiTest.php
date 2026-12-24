<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Discounts\Exceptions\DiscountInUseException;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Models\Sale;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Discounts\Services\DiscountForm;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\Pricing;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * The discounts screens: codes (paged with their uses, saved whole with every refusal at once, switched, deleted while
 * unused), sales, a customer's own percent, the codes' hold setting, and an order's discount lines. Each shop its own.
 */
final class AdminDiscountsApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->loginAsAdmin();
    }

    public function testACodeIsMadeWithEveryFieldAndListedWithItsUses(): void
    {
        $server = $this->fakeServer('آلمان');
        $plan = $this->plan(['name' => 'یک‌ماهه'], $server);

        $made = $this->postJson('/api/admin/discount-codes', [
            'code' => ' nowruz۱۴۰۵ ',
            'type' => 'percent',
            'value' => '۲۰',
            'max_discount' => '50,000',
            'min_amount' => '100000',
            'order_types' => ['purchase', 'renewal'],
            'plan_ids' => [$plan->id],
            'server_ids' => [$server->id],
            'first_purchase_only' => true,
            'starts_at' => '2026-10-08T12:00',
            'ends_at' => '2026-10-10T18:00',
            'max_uses' => '100',
            'per_user' => 1,
            'note' => 'اینستاگرام',
            'enabled' => true,
        ]);

        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $code = $this->decode($made)['code'];
        self::assertSame([
            'code' => 'NOWRUZ1405',
            'note' => 'اینستاگرام',
            'type' => 'percent',
            'value' => '20.00',
            'max_discount' => '50000.00',
            'min_amount' => '100000.00',
            'order_types' => ['purchase', 'renewal'],
            'plans' => [['id' => $plan->id, 'name' => 'یک‌ماهه']],
            'categories' => null,
            'servers' => [['id' => $server->id, 'name' => 'آلمان']],
            'first_purchase_only' => true,
            'starts_at' => '2026-10-08T08:30:00+00:00',
            'ends_at' => '2026-10-10T14:30:00+00:00',
            'max_uses' => 100,
            'per_user' => 1,
            'enabled' => true,
            'uses' => 0,
            'deletable' => true,
            'state' => 'active',
            'gifted' => false,
            'user' => null,
            'giver' => null,
        ], array_diff_key($code, ['id' => 0, 'created_at' => 0, 'updated_at' => 0]), 'kept in upper case, the window read in the shop\'s zone');

        $order = $this->purchaseOrder($this->customer(), $plan, $server, ['discount_code_id' => $code['id']]);
        $this->purchaseOrder($this->customer(['telegram_id' => 7001]), $plan, $server, ['discount_code_id' => $code['id'], 'status' => OrderStatus::Cancelled]);
        $list = $this->decode($this->get('/api/admin/discount-codes'));
        self::assertSame([1, 1, false], [$list['meta']['total'], $list['codes'][0]['uses'], $list['codes'][0]['deletable']], 'an order cancelled is no use; the other keeps it, which the list says up front');

        self::assertSame(1, $this->decode($this->get('/api/admin/discount-codes?search=' . rawurlencode('اینستا')))['meta']['total'], 'searched by its note');
        self::assertSame(1, $this->decode($this->get('/api/admin/discount-codes?search=nowruz'))['meta']['total'], 'and its code, in any case');
        self::assertSame(0, $this->decode($this->get('/api/admin/discount-codes?search=yalda'))['meta']['total']);

        self::assertSame(409, $this->deleteJson("/api/admin/discount-codes/{$code['id']}")->getStatusCode(), 'a code with a use stays');
        $off = $this->decode($this->patchJson("/api/admin/discount-codes/{$code['id']}", ['enabled' => false]))['code'];
        self::assertSame([false, 'off', false], [$off['enabled'], $off['state'], $off['deletable']]);

        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
        self::assertTrue($this->decode($this->get('/api/admin/discount-codes'))['codes'][0]['deletable'], 'only cancelled orders name it');
        self::assertSame(204, $this->deleteJson("/api/admin/discount-codes/{$code['id']}")->getStatusCode(), 'nothing uses it now');
        self::assertNull($order->refresh()->discount_code_id);
    }

    public function testTheListLeavesTheCodesOrdersGaveOutUnlessAskedAndSaysWhoseEachIs(): void
    {
        $ali = $this->customer(['username' => 'ali', 'first_name' => 'Ali']);
        $this->discountCode('NOWRUZ', 10);
        $codes = $this->service(DiscountCodes::class);
        $own = $codes->gift($ali, 12, true, '20', '50000', 14, forFriend: false);
        $friends = $codes->gift($ali, 12, false, '15000', null, 7, forFriend: true);

        self::assertSame(['NOWRUZ'], array_column($this->decode($this->get('/api/admin/discount-codes'))['codes'], 'code'));

        $gifted = $this->decode($this->get('/api/admin/discount-codes?gifted=1'))['codes'];
        self::assertSame([$friends->code, $own->code], array_column($gifted, 'code'), 'newest first');
        self::assertSame([[null, $ali->id], [$ali->id, null]], array_map(static fn(array $row): array => [$row['user']['id'] ?? null, $row['giver']['id'] ?? null], $gifted));
        self::assertSame([true, 'هدیه سفارش #12', '20.00', '50000.00', false], [$gifted[1]['gifted'], $gifted[1]['note'], $gifted[1]['value'], $gifted[1]['max_discount'], $gifted[1]['first_purchase_only']]);
        self::assertSame([true, ['purchase'], 1], [$gifted[0]['first_purchase_only'], $gifted[0]['order_types'], $gifted[0]['max_uses']], 'a friend\'s first purchase');

        self::assertSame([$own->code], array_column($this->decode($this->get('/api/admin/discount-codes?search=' . rawurlencode("#{$own->id}")))['codes'], 'code'), 'named by its number');
        $found = $this->decode($this->get('/api/admin/discount-codes?search=' . mb_strtolower($own->code)))['codes'];
        self::assertSame([[$own->code, true]], array_map(static fn(array $row): array => [$row['code'], $row['gifted']], $found), 'and by its text, as a customer reads it out');
        self::assertSame([], $this->decode($this->get('/api/admin/discount-codes?gifted=1&search=nowruz'))['codes'], 'the gifts\' own list searches them alone');
    }

    public function testACodeOnlyRefundedOrdersNamedCountsNoUseButIsKeptAndTheListSaysSo(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        $refunded = $this->discountCode('REFUNDED', 10);
        $this->purchaseOrder($this->customer(), $plan, $server, ['discount_code_id' => $refunded->id, 'status' => OrderStatus::Refunded]);
        $unused = $this->discountCode('UNUSED', 10);

        $rows = array_column($this->decode($this->get('/api/admin/discount-codes'))['codes'], null, 'code');

        self::assertSame([0, false], [$rows['REFUNDED']['uses'], $rows['REFUNDED']['deletable']], 'no use, but its refunded order keeps it');
        self::assertSame([0, true], [$rows['UNUSED']['uses'], $rows['UNUSED']['deletable']]);
        $refused = $this->deleteJson("/api/admin/discount-codes/{$refunded->id}");
        self::assertSame([409, DiscountInUseException::REFUNDED], [$refused->getStatusCode(), $this->decode($refused)['message']], 'as the delete answers');
        self::assertSame(204, $this->deleteJson("/api/admin/discount-codes/{$unused->id}")->getStatusCode());
    }

    public function testEveryRefusalOfTheFormComesAtOnce(): void
    {
        $this->discountCode('TAKEN');

        $refused = $this->unchecked()->postJson('/api/admin/discount-codes', [
            'code' => 'taken',
            'type' => 'percent',
            'value' => 120,
            'min_amount' => '1.5',
            'order_types' => ['wallet_topup'],
            'plan_ids' => [999],
            'category_ids' => ['monthly'],
            'first_purchase_only' => 'maybe',
            'starts_at' => '2026-10-10T12:00',
            'ends_at' => '2026-10-09T12:00',
            'max_uses' => 0,
            'enabled' => true,
        ]);

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(['code', 'value', 'min_amount', 'order_types', 'plan_ids', 'category_ids', 'first_purchase_only', 'ends_at', 'max_uses'], array_keys($this->decode($refused)['errors']));
        self::assertSame(1, DiscountCode::query()->count());

        $fixed = $this->postJson('/api/admin/discount-codes', ['code' => 'FIX', 'type' => 'fixed', 'value' => null, 'first_purchase_only' => false, 'enabled' => true]);
        self::assertSame(['value'], array_keys($this->decode($fixed)['errors']), "a fixed code's Toman");
        $free = $this->decode($this->postJson('/api/admin/discount-codes', ['code' => 'FREE', 'type' => 'free', 'first_purchase_only' => false, 'enabled' => true, 'order_types' => ['purchase', 'renewal', 'extra_traffic', 'extra_time', 'extra_devices']]))['code'];
        self::assertSame([null, null], [$free['value'], $free['order_types']], 'every kind named is every kind');
    }

    public function testACodeNamesCategoriesOfItsShopBesidePlansAndListsThemByName(): void
    {
        $monthly = $this->category(['name' => 'ماهانه']);
        $weekly = $this->category(['name' => 'هفتگی']);
        $plan = $this->plan(['name' => 'ویژه']);
        $form = ['code' => 'CATS', 'type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'enabled' => true];

        $made = $this->decode($this->postJson('/api/admin/discount-codes', $form + ['category_ids' => [$weekly->id, $monthly->id, $weekly->id], 'plan_ids' => [$plan->id]]))['code'];

        self::assertSame([['id' => $monthly->id, 'name' => 'ماهانه'], ['id' => $weekly->id, 'name' => 'هفتگی']], $made['categories'], 'each once, in id order');
        self::assertSame([['id' => $plan->id, 'name' => 'ویژه']], $made['plans']);
        self::assertSame([$monthly->id, $weekly->id], DiscountCode::query()->findOrFail($made['id'])->category_ids);

        $alone = $this->decode($this->putJson("/api/admin/discount-codes/{$made['id']}", $form + ['category_ids' => [$monthly->id], 'plan_ids' => []]))['code'];
        self::assertSame([[['id' => $monthly->id, 'name' => 'ماهانه']], null], [$alone['categories'], $alone['plans']], 'a category alone: no plan named one by one');
        $every = $this->decode($this->putJson("/api/admin/discount-codes/{$made['id']}", $form + ['category_ids' => [], 'plan_ids' => null]))['code'];
        self::assertSame([null, null], [$every['categories'], $every['plans']], 'neither: every plan');
        $nothing = $this->putJson("/api/admin/discount-codes/{$made['id']}", $form + ['category_ids' => [], 'plan_ids' => []]);
        self::assertSame([422, [DiscountForm::NO_PLAN_CHOSEN]], [$nothing->getStatusCode(), $this->decode($nothing)['errors']['plan_ids'] ?? null], 'both lists sent empty: a choice of nothing, never every plan');
        self::assertSame(['plan_ids' => null, 'category_ids' => null], array_intersect_key(DiscountCode::query()->findOrFail($made['id'])->toArray(), ['plan_ids' => 0, 'category_ids' => 0]), 'nothing saved');
        $legacy = $this->decode($this->putJson("/api/admin/discount-codes/{$made['id']}", $form + ['plan_ids' => []]))['code'];
        self::assertSame([null, null], [$legacy['categories'], $legacy['plans']], 'an empty plan list alone, as before categories: every plan');

        $bot = $this->agentBot($this->agent(overrides: ['telegram_id' => 6001]));
        $theirs = CurrentBot::run($bot, fn() => $this->category(['name' => 'نماینده']));
        $refused = $this->postJson('/api/admin/discount-codes', $form + ['code' => 'OTHER', 'category_ids' => [$theirs->id]]);
        self::assertSame([422, ['یکی از دسته‌های انتخاب‌شده دیگر وجود ندارد.']], [$refused->getStatusCode(), $this->decode($refused)['errors']['category_ids'] ?? null], "another shop's category is none of this one's");
    }

    public function testACodesAndASalesStateFollowTheSwitchTheWindowAndTheUses(): void
    {
        $plan = $this->plan();
        $ali = $this->customer();
        $codes = [
            'active' => $this->discountCode('ACTIVE'),
            'off' => $this->discountCode('OFF', overrides: ['enabled' => false]),
            'scheduled' => $this->discountCode('SOON', overrides: ['starts_at' => '2026-10-09 00:00:00']),
            'ended' => $this->discountCode('PAST', overrides: ['ends_at' => '2026-10-08 11:00:00']),
            'used_up' => $this->discountCode('ONCE', overrides: ['max_uses' => 1]),
        ];
        $this->purchaseOrder($ali, $plan, $this->fakeServer(), ['discount_code_id' => $codes['used_up']->id]);
        $this->purchaseOrder($ali, $plan, $this->fakeServer('دوم'), ['discount_code_id' => $codes['active']->id, 'status' => OrderStatus::Cancelled]);

        $states = array_column($this->decode($this->get('/api/admin/discount-codes'))['codes'], 'state', 'code');
        self::assertSame(['ONCE' => 'used_up', 'PAST' => 'ended', 'SOON' => 'scheduled', 'OFF' => 'off', 'ACTIVE' => 'active'], $states, 'newest first; a cancelled order is no use');

        $this->sale('آینده', overrides: ['starts_at' => '2026-10-09 00:00:00']);
        $this->sale('گذشته', overrides: ['ends_at' => '2026-10-08 11:00:00']);
        $this->sale('خاموش', overrides: ['enabled' => false]);
        self::assertSame(['خاموش' => 'off', 'گذشته' => 'ended', 'آینده' => 'scheduled'], array_column($this->decode($this->get('/api/admin/sales'))['sales'], 'state', 'name'));
    }

    public function testACodeIsSavedWhole(): void
    {
        $code = $this->discountCode('OLD', 10, ['max_uses' => 5]);

        $saved = $this->decode($this->putJson("/api/admin/discount-codes/{$code->id}", ['code' => 'NEW', 'type' => 'fixed', 'value' => '۱۰٬۰۰۰', 'first_purchase_only' => false, 'enabled' => true]))['code'];

        self::assertSame(['NEW', 'fixed', '10000.00', null], [$saved['code'], $saved['type'], $saved['value'], $saved['max_uses']]);
    }

    /** An end already past would make a code, a sale or a gift that never works: refused, but for the one it has already. */
    public function testANewEndInThePastIsRefusedAndAnOldOneKept(): void
    {
        $form = ['type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'enabled' => true];
        $gift = ['name' => 'هدیه', 'mode' => 'all', 'on_purchase' => true, 'on_renewal' => false, 'first_purchase_only' => false, 'enabled' => true, 'items' => [['kind' => 'days', 'amount' => 5]]];
        // The shop's clock says 15:30.
        foreach (['2026-10-08T15:29', '2026-10-08T15:30', '2025-10-08T23:00'] as $past) {
            foreach ([['discount-codes', $form + ['code' => 'LATE']], ['sales', ['name' => 'حراج', 'percent' => 10, 'enabled' => true]], ['purchase-gifts', $gift]] as [$path, $body]) {
                $refused = $this->postJson("/api/admin/{$path}", ['ends_at' => $past] + $body);
                self::assertSame([422, ['ends_at' => [DiscountForm::PAST_END]]], [$refused->getStatusCode(), $this->decode($refused)['errors'] ?? null], "{$path}: {$past}");
            }
        }
        self::assertSame(201, $this->postJson('/api/admin/discount-codes', ['ends_at' => '2026-10-08T15:31'] + $form + ['code' => 'SOON'])->getStatusCode(), 'a minute from now is an end');

        // One ended yesterday, opened for its percent alone; the panel sends its end to the minute.
        $code = $this->discountCode('OLD', 10, ['ends_at' => '2026-10-07 11:00:30']);
        $sale = $this->sale('گذشته', overrides: ['ends_at' => '2026-10-07 11:00:00']);
        self::assertSame(200, $this->putJson("/api/admin/discount-codes/{$code->id}", ['code' => 'OLD', 'value' => 15, 'ends_at' => '2026-10-07T14:30'] + $form)->getStatusCode());
        self::assertSame(200, $this->putJson("/api/admin/sales/{$sale->id}", ['name' => 'گذشته', 'percent' => 15, 'ends_at' => '2026-10-07T14:30', 'enabled' => true])->getStatusCode());
        $moved = $this->putJson("/api/admin/sales/{$sale->id}", ['name' => 'گذشته', 'percent' => 15, 'ends_at' => '2026-10-07T18:00', 'enabled' => true]);
        self::assertSame(['ends_at' => [DiscountForm::PAST_END]], $this->decode($moved)['errors'] ?? null, 'moved to another moment past');
    }

    public function testSalesAreMadeSwitchedAndDeleted(): void
    {
        $plan = $this->plan(['name' => 'یک‌ماهه']);

        $made = $this->postJson('/api/admin/sales', ['name' => 'فروش ویژه نوروز', 'percent' => '۲۰', 'plan_ids' => [$plan->id], 'order_types' => null, 'starts_at' => '', 'ends_at' => '2026-10-20T00:00', 'enabled' => true]);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $sale = $this->decode($made)['sale'];
        self::assertSame(['فروش ویژه نوروز', 20, [['id' => $plan->id, 'name' => 'یک‌ماهه']], null, '2026-10-19T20:30:00+00:00', 'active'], [$sale['name'], $sale['percent'], $sale['plans'], $sale['order_types'], $sale['ends_at'], $sale['state']]);

        $refused = $this->postJson('/api/admin/sales', ['name' => '', 'percent' => 0, 'enabled' => true]);
        self::assertSame(['name', 'percent'], array_keys($this->decode($refused)['errors']));

        // Past the last day the database keeps (MySQL's TIMESTAMP ends in 2038): refused, never a 500.
        $tooLate = $this->postJson('/api/admin/sales', ['name' => 'حراج', 'percent' => 10, 'starts_at' => '2040-01-01T00:00', 'ends_at' => '2099-01-01T00:00', 'enabled' => true]);
        self::assertSame(422, $tooLate->getStatusCode());
        self::assertSame(
            ['starts_at' => [LocalTime::tooLateFor('زمان شروع') . '؛ برای بدون محدودیت، خالی بگذارید.'], 'ends_at' => [LocalTime::tooLateFor('زمان پایان') . '؛ برای بدون محدودیت، خالی بگذارید.']],
            $this->decode($tooLate)['errors'],
        );
        $code = $this->postJson('/api/admin/discount-codes', ['code' => 'LATE', 'type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'ends_at' => '2038-01-18T00:01', 'enabled' => true]);
        self::assertSame(['ends_at'], array_keys($this->decode($code)['errors']), 'a discount code\'s window too');
        self::assertSame(201, $this->postJson('/api/admin/discount-codes', ['code' => 'LAST', 'type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'ends_at' => LocalTime::LAST_DAY . 'T23:59', 'enabled' => true])->getStatusCode(), 'its last day is fine');

        self::assertSame('off', $this->decode($this->patchJson("/api/admin/sales/{$sale['id']}", ['enabled' => false]))['sale']['state']);
        self::assertSame(30, $this->decode($this->putJson("/api/admin/sales/{$sale['id']}", ['name' => 'حراج', 'percent' => 30, 'enabled' => true]))['sale']['percent']);
        self::assertSame([['name' => 'حراج']], array_map(static fn(array $row): array => ['name' => $row['name']], $this->decode($this->get('/api/admin/sales'))['sales']));
        self::assertSame(204, $this->deleteJson("/api/admin/sales/{$sale['id']}")->getStatusCode());
        self::assertSame(0, Sale::query()->count());
    }

    public function testASaleNamesCategoriesBesidePlansAndNothingChosenIsRefused(): void
    {
        $monthly = $this->category(['name' => 'ماهانه']);
        $plan = $this->plan(['name' => 'ویژه']);
        $form = ['name' => 'فروش ماهانه', 'percent' => 20, 'enabled' => true];

        $sale = $this->decode($this->postJson('/api/admin/sales', $form + ['category_ids' => [$monthly->id], 'plan_ids' => [$plan->id]]))['sale'];

        self::assertSame([[['id' => $monthly->id, 'name' => 'ماهانه']], [['id' => $plan->id, 'name' => 'ویژه']]], [$sale['categories'], $sale['plans']]);
        self::assertSame([$monthly->id], Sale::query()->findOrFail($sale['id'])->category_ids);
        $nothing = $this->putJson("/api/admin/sales/{$sale['id']}", $form + ['category_ids' => [], 'plan_ids' => []]);
        self::assertSame([422, [DiscountForm::NO_PLAN_CHOSEN]], [$nothing->getStatusCode(), $this->decode($nothing)['errors']['plan_ids'] ?? null], 'a choice of nothing, never every plan');
        $every = $this->decode($this->putJson("/api/admin/sales/{$sale['id']}", $form + ['category_ids' => null, 'plan_ids' => null]))['sale'];
        self::assertSame([null, null], [$every['categories'], $every['plans']], 'neither: every plan');
    }

    public function testASaleWithAnEmptyPlanListAloneIsOnEveryPlan(): void
    {
        $monthly = $this->category(['name' => 'ماهانه']);
        $plan = $this->plan(['name' => 'بی‌دسته', 'price' => '100000.00']);
        $form = ['name' => 'فروش همه', 'percent' => 20, 'enabled' => true];
        $stored = static fn(int $id): array => array_intersect_key(Sale::query()->findOrFail($id)->toArray(), ['plan_ids' => 0, 'category_ids' => 0]);

        $made = $this->postJson('/api/admin/sales', $form + ['plan_ids' => []]);

        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $sale = $this->decode($made)['sale'];
        self::assertSame([null, null], [$sale['categories'], $sale['plans']], 'an empty plan list alone, as before categories: every plan');
        self::assertSame(['plan_ids' => null, 'category_ids' => null], $stored($sale['id']));
        self::assertSame('80000.00', $this->service(Pricing::class)->purchase(null, $plan)->amount(), 'on a plan it never named, in no category');

        $narrow = $this->decode($this->postJson('/api/admin/sales', $form + ['category_ids' => [$monthly->id]]))['sale'];
        $widened = $this->decode($this->putJson("/api/admin/sales/{$narrow['id']}", $form + ['plan_ids' => []]))['sale'];
        self::assertSame([null, null], [$widened['categories'], $widened['plans']], 'saved again with an empty plan list alone: every plan, as a code is');
        self::assertSame(['plan_ids' => null, 'category_ids' => null], $stored($narrow['id']));
    }

    public function testACustomersOwnDiscountIsSetFromTheirPage(): void
    {
        $ali = $this->customer();

        $user = $this->decode($this->putJson("/api/admin/users/{$ali->id}/discount", ['percent' => '۱۵']))['user'];
        self::assertSame(15, $user['discount_percent']);
        self::assertSame(15, $this->decode($this->get("/api/admin/users/{$ali->id}"))['user']['discount_percent']);

        self::assertSame(['percent'], array_keys($this->decode($this->putJson("/api/admin/users/{$ali->id}/discount", ['percent' => 101]))['errors']));
        self::assertSame(0, $this->decode($this->putJson("/api/admin/users/{$ali->id}/discount", ['percent' => 0]))['user']['discount_percent'], '0 takes it away');
    }

    public function testTheHoldIsABotSetting(): void
    {
        $saved = $this->decode($this->putJson('/api/admin/bot/settings/discounts', ['hold_minutes' => '۳۰']))['settings'];
        self::assertSame(30, $saved['hold_minutes']);

        $refused = $this->putJson('/api/admin/bot/settings/discounts', ['hold_minutes' => 2000]);
        self::assertSame(['hold_minutes'], array_keys($this->decode($refused)['errors']));
    }

    public function testAnOrderSaysWhatWasTakenOffOnBothScreens(): void
    {
        $server = $this->fakeServer();
        $plan = $this->plan([], $server);
        $code = $this->discountCode('NOWRUZ');
        $order = $this->purchaseOrder($this->customer(), $plan, $server, [
            'amount' => '96000.00',
            'discount_amount' => '24000.00',
            'discounts' => [(new DiscountLine(DiscountSource::Code, 'کد NOWRUZ', '24000', 20, $code->id, code: 'NOWRUZ'))->toArray()],
            'discount_code_id' => $code->id,
        ]);
        $payment = $this->cardPayment($order, $this->cardMethod());

        $row = $this->decode($this->get("/api/admin/orders/{$order->id}"))['order'];
        self::assertSame(['24000.00', [['source' => 'code', 'label' => 'کد NOWRUZ', 'amount' => '24000.00', 'percent' => 20]], ['id' => $code->id, 'code' => 'NOWRUZ']], [$row['discount_amount'], $row['discounts'], $row['discount_code']]);

        $paid = $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment']['order'];
        self::assertSame(['24000.00', ['id' => $code->id, 'code' => 'NOWRUZ']], [$paid['discount_amount'], $paid['discount_code']]);
        self::assertSame(1, Order::query()->count());
    }

    public function testAnAgentsPanelKeepsItsBotsCodesAndSales(): void
    {
        $bot = $this->agentBot($this->agent());
        $this->discountCode('MAIN');
        $this->loginAsAgent($bot);

        self::assertSame(0, $this->decode($this->get('/api/agent/discount-codes'))['meta']['total']);
        $made = $this->decode($this->postJson('/api/agent/discount-codes', ['code' => 'MAIN', 'type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'enabled' => true]))['code'];
        self::assertSame('MAIN', $made['code'], "another shop's code of the same text is no matter");
        self::assertSame($bot->id, CurrentBot::run($bot, static fn() => DiscountCode::query()->whereKey($made['id'])->value('bot_id')));
        $main = DiscountCode::query()->where('code', 'MAIN')->value('id');
        self::assertSame(404, $this->patchJson("/api/agent/discount-codes/{$main}", ['enabled' => false])->getStatusCode());
        self::assertSame(201, $this->postJson('/api/agent/sales', ['name' => 'حراج', 'percent' => 10, 'enabled' => true])->getStatusCode());
    }
}
