<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\WheelPrize;
use App\Support\Traffic;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * «پرداخت به ازای مصرف» in the catalogue: a usage plan made by the plans' form — its price per GB, no term, traffic,
 * renewals nor extras of its own, only on servers that switch a client off and on —, its kind fixed once it is used and
 * by the term while a prize or a gift gives it, an agent's shop selling one without traffic of its own, and the plan offered only while the shop sells them (the
 * `payg` settings), told why otherwise, at its price per GB to the website.
 */
final class PlansTest extends HttpTestCase
{
    use GiftRows;

    private Server $berlin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->berlin = $this->sellingServer('Berlin');
    }

    /**
     * A usage plan's form, as the panel sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'مصرفی', 'billing' => 'usage', 'price' => '0', 'gb_price' => '۲٬۵۰۰', 'traffic_gb' => '0', 'ip_limit' => '2', 'is_active' => true,
            'servers' => [['server_id' => $this->berlin->id, 'all_inbounds' => true]],
        ];
    }

    public function testAUsagePlanIsMadeWithItsPricePerGbAndNothingOfATerm(): void
    {
        $response = $this->postJson('/api/admin/plans', $this->input());
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $plan = $this->decode($response)['plan'];

        self::assertSame(['usage', '2500.00', '0.00', 0, 0, 0, false, true, null], [$plan['billing'], $plan['gb_price'], $plan['price'], $plan['duration_hours'], $plan['duration_days'], $plan['traffic_gb'], $plan['for_renewal'], $plan['for_purchase'], $plan['extras']], 'no term, never renewed: left out, none');
        $kept = Plan::query()->findOrFail($plan['id']);
        self::assertTrue($kept->isUsage());
        self::assertSame('2500.00', $kept->gbPrice());

        $term = $this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'ماهانه', 'billing' => null, 'gb_price' => '2500', 'duration_hours' => '720', 'traffic_gb' => '30'])))['plan'];
        self::assertSame(['term', null, true], [$term['billing'], $term['gb_price'], $term['for_renewal']], 'a plan by the term, whatever price per GB was sent');
    }

    public function testWhatAUsagePlanHasNoneOfIsRefusedUnderItsField(): void
    {
        // Extras the API takes whole: a part of a list is enough to be refused.
        $response = $this->unchecked()->postJson('/api/admin/plans', $this->input([
            'duration_days' => '30',
            'traffic_gb' => '10',
            'for_renewal' => true,
            'extras' => ['traffic_price' => '1000'],
            'gb_price' => '0',
        ]));

        self::assertSame(422, $response->getStatusCode());
        $errors = $this->decode($response)['errors'];
        self::assertSame([PlanService::USAGE_NO_TERM], $errors['duration_days']);
        self::assertSame([PlanService::USAGE_NO_TRAFFIC], $errors['traffic_gb']);
        self::assertSame([PlanService::USAGE_NO_RENEWAL], $errors['for_renewal']);
        self::assertSame([PlanService::USAGE_NO_EXTRAS], $errors['extras']);
        self::assertStringContainsString('بیشتر از 0', $errors['gb_price'][0] ?? '');

        $missing = $this->decode($this->postJson('/api/admin/plans', $this->input(['gb_price' => null])))['errors'] ?? [];
        self::assertSame(['gb_price'], array_keys($missing), 'a new usage plan needs its price per GB');
        $unknown = $this->decode($this->unchecked()->postJson('/api/admin/plans', $this->input(['billing' => 'monthly'])))['errors'] ?? [];
        self::assertSame(['نوع پلن را از میان «زمانی» و «پرداخت به ازای مصرف» انتخاب کنید.'], $unknown['billing'] ?? null, 'a kind of none of the two (the rest read as a plan by the term)');
        self::assertSame(0, Plan::query()->count());

        self::assertSame(201, $this->postJson('/api/admin/plans', $this->input(['duration_hours' => '0', 'traffic_gb' => '', 'for_renewal' => false, 'extras' => null]))->getStatusCode(), 'zero, blank, off and none are what it has');
        $leftOut = $this->input();
        unset($leftOut['traffic_gb']);
        self::assertSame(201, $this->unchecked()->postJson('/api/admin/plans', ['name' => 'بی‌حجم'] + $leftOut)->getStatusCode(), 'its traffic left out too: it has none');
    }

    public function testAUsagePlanIsSoldOnlyOnAPanelThatSwitchesAClientOffAndOn(): void
    {
        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input()))['plan'];
        FakeProvider::$capabilities = new Capabilities(inbounds: true, configs: true);

        $refused = $this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'دومی'])))['errors'] ?? [];
        self::assertSame(['«Berlin»: ' . ServerSelector::USAGE_NO_SWITCH], $refused['servers'] ?? null);
        self::assertSame(201, $this->postJson('/api/admin/plans', $this->input(['name' => 'ماهانه', 'billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '30']))->getStatusCode(), 'a plan by the term is sold there as before');

        $this->botSettings('payg', ['payg_enabled' => true]);
        $listed = $this->decode($this->get('/api/admin/plans'))['plans'];
        $usage = $listed[array_search($plan['id'], array_column($listed, 'id'), true)];
        self::assertSame(ServerSelector::USAGE_NO_SWITCH, $usage['servers'][0]['unsellable_reason'], 'one made before its panel stopped switching: kept, and flagged');
        self::assertNotNull($usage['unsellable_reason'], 'and not offered');
    }

    public function testTheKindIsFixedOnceAnOrderPointsAtThePlan(): void
    {
        $term = $this->decode($this->postJson('/api/admin/plans', $this->input(['billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '30', 'gb_price' => null])))['plan'];
        $id = $term['id'];

        $switched = $this->decode($this->putJson("/api/admin/plans/{$id}", $this->input()))['plan'];
        self::assertSame(['usage', '2500.00', 0, false], [$switched['billing'], $switched['gb_price'], $switched['duration_hours'], $switched['for_renewal']], 'nothing points at it yet: its kind may change');

        $this->purchaseOrder($this->customer(), Plan::query()->findOrFail($id), $this->berlin);
        $kept = $this->decode($this->putJson("/api/admin/plans/{$id}", $this->input(['billing' => null, 'gb_price' => null, 'name' => 'مصرفی تازه'])))['plan'];
        self::assertSame(['usage', '2500.00', 'مصرفی تازه'], [$kept['billing'], $kept['gb_price'], $kept['name']], 'left out, the kind and the price per GB stay (the bot\'s editor sends neither)');

        $refused = $this->putJson("/api/admin/plans/{$id}", $this->input(['billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '30']));
        $this->assertRefusedUnder('billing', PlanService::BILLING_FIXED, $refused);
        self::assertTrue(Plan::query()->findOrFail($id)->isUsage());

        $copy = $this->service(PlanService::class)->duplicate(Plan::query()->findOrFail($id));
        self::assertSame([PlanBilling::Usage, '2500.00'], [$copy->billing, $copy->gbPrice()], 'a copy is of the same kind');
    }

    /** A service on the plan fixes its kind too, with no order beside it (an import's, a gift's) — in either direction. */
    public function testTheKindIsFixedOnceAServiceIsOnThePlan(): void
    {
        $customer = $this->customer();
        $term = $this->plan(['name' => 'ماهانه'], $this->berlin);
        $usage = $this->usagePlan();
        $this->subscription($customer, $term, $this->berlin, 'ali_1');
        $this->subscription($customer, $usage, $this->berlin, 'ali_2');

        $this->assertRefusedUnder('billing', PlanService::BILLING_FIXED, $this->putJson("/api/admin/plans/{$term->id}", $this->input()));
        $this->assertRefusedUnder('billing', PlanService::BILLING_FIXED, $this->putJson("/api/admin/plans/{$usage->id}", $this->input(['name' => 'دیگر', 'billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '30'])));
        self::assertSame([false, true], [$term->refresh()->isUsage(), $usage->refresh()->isUsage()]);
        self::assertSame(['120000.00', '2500.00'], [$term->price, $usage->gbPrice()], 'nothing of a refused form kept');
    }

    /** A price per GB no wallet could be charged by — none of it read as another number, ten or a thousand times what was meant. */
    public function testAPricePerGbThatIsNoWholeTomanIsRefusedNeverReadAsAnother(): void
    {
        $plan = $this->usagePlan();
        foreach (['۱٬۵', '2,50', '۲۵۰۰،۵', '2500.5', '-2500', '۲٪۵', '2e3', 'رایگان', '2500 ریال', '0x10', '۰'] as $typed) {
            foreach (['POST' => '/api/admin/plans', 'PUT' => "/api/admin/plans/{$plan->id}"] as $method => $path) {
                $response = $this->json($method, $path, $this->input(['gb_price' => $typed]));

                self::assertSame([422, ['gb_price']], [$response->getStatusCode(), array_keys($this->decode($response)['errors'] ?? [])], "{$method} «{$typed}»: " . $response->getBody());
            }
        }

        self::assertSame(['2500.00'], Plan::query()->pluck('gb_price')->all(), 'no plan made, none changed');
    }

    public function testAPlanGivenAsAPrizeOrAGiftStaysByTheTermAndTheRefusalSaysWhereItIsGiven(): void
    {
        $term = ['billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '30', 'gb_price' => null];
        $plan = Plan::query()->findOrFail($this->decode($this->postJson('/api/admin/plans', $this->input($term)))['plan']['id']);
        $other = $this->plan(['name' => 'دیگر'], [$this->berlin]);
        $refused = function (string ...$places) use ($plan): void {
            $this->assertRefusedUnder('billing', sprintf(PlanService::BILLING_GIVEN, implode('، ', $places)), $this->putJson("/api/admin/plans/{$plan->id}", $this->input()));
            self::assertFalse($plan->refresh()->isUsage());
        };

        // The programs off as they are in a new shop, the reward's count 0: switched on, each would give it.
        $this->botSettings('referral', ['referral_reward_every' => 0, 'referral_reward_plan_id' => $plan->id]);
        $refused('«جایزه دعوت» در «زیرمجموعه‌گیری»');
        $this->botSettings('lottery', ['lottery_prize' => 'plan', 'lottery_plan_id' => $plan->id]);
        $this->wheelPrize('یک ماه رایگان', ['kind' => RewardKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);
        $this->wheelPrize('ماهانه', ['kind' => RewardKind::Plan, 'amount' => null, 'plan_id' => $plan->id, 'enabled' => false]);
        $code = $this->giftCode(overrides: ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);
        $refused('«جایزه دعوت» در «زیرمجموعه‌گیری»', 'جایزه «قرعه‌کشی شبانه»', 'جایزه «یک ماه رایگان»، «ماهانه» در «گردونه شانس»', '۱ کد استفاده‌نشده در «کدهای هدیه»');
        self::assertSame(200, $this->putJson("/api/admin/plans/{$plan->id}", $this->input(['name' => 'ماهانه تازه'] + $term))->getStatusCode(), 'its kind left as it is, it is edited as ever');

        // Given no more: another plan's, no prize of this kind, a code that ran out.
        $this->botSettings('referral', ['referral_reward_plan_id' => $other->id]);
        $this->botSettings('lottery', ['lottery_prize' => 'wallet']);
        WheelPrize::query()->delete();
        $refused('۱ کد استفاده‌نشده در «کدهای هدیه»');
        $code->forceFill(['expires_at' => now()->subMinute()])->save();
        self::assertSame(200, $this->putJson("/api/admin/plans/{$plan->id}", $this->input())->getStatusCode());
        self::assertTrue($plan->refresh()->isUsage());
    }

    public function testAPlanGiftOffersGiveOrOrdersArePromisedStaysByTheTerm(): void
    {
        $term = ['billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '30', 'gb_price' => null];
        $plan = Plan::query()->findOrFail($this->decode($this->postJson('/api/admin/plans', $this->input($term)))['plan']['id']);
        $sold = $this->plan(['name' => 'فروخته'], [$this->berlin]);
        $refused = function (string ...$places) use ($plan): void {
            $this->assertRefusedUnder('billing', sprintf(PlanService::BILLING_GIVEN, implode('، ', $places)), $this->putJson("/api/admin/plans/{$plan->id}", $this->input()));
        };
        $service = ['kind' => GiftKind::Service, 'plan_id' => $plan->id];
        $offers = [$this->giftOfferRow('نوروز', [$service]), $this->giftOfferRow('یلدا', [$service], ['enabled' => false]), $this->giftOfferRow('دیگر', [['kind' => GiftKind::Service, 'plan_id' => $sold->id]])];

        $refused('هدیه «نوروز»، «یلدا» در «هدیه همراه خرید»');

        // The offers gone: an order promised one still, a box that may give one, a dropped order's, one given already.
        $promised = $this->purchaseOrder($this->customer(), $sold, $this->berlin);
        $item = $offers[0]->items->first();
        $this->orderGiftRow($promised, $item, OrderGiftStatus::Promised);
        $boxed = $this->purchaseOrder($this->customer(['telegram_id' => 7001]), $sold, $this->berlin);
        $this->orderGiftRow($boxed, null, OrderGiftStatus::Promised, ['options' => [['kind' => 'days', 'amount' => '5'], ['kind' => 'service', 'plan_id' => $plan->id, 'plan_name' => 'ماهانه']]]);
        $this->orderGiftRow($this->purchaseOrder($this->customer(['telegram_id' => 7002]), $sold, $this->berlin, ['status' => OrderStatus::Cancelled]), $item, OrderGiftStatus::Promised);
        $this->orderGiftRow($this->purchaseOrder($this->customer(['telegram_id' => 7003]), $sold, $this->berlin, ['status' => OrderStatus::Fulfilled]), $item);
        array_map(static fn(GiftOffer $offer): ?bool => $offer->delete(), $offers);
        $refused('۲ سفارش که سرویس رایگان این پلن را هدیه می‌گیرد');

        $promised->update(['status' => OrderStatus::Cancelled]);
        $boxed->update(['status' => OrderStatus::Cancelled]);
        self::assertSame(200, $this->putJson("/api/admin/plans/{$plan->id}", $this->input())->getStatusCode());
    }

    public function testAnAgentsShopSellsAUsagePlanWithoutTrafficOfItsOwnWhileItHasAny(): void
    {
        $bot = $this->agentBot(traffic: 20);
        $this->loginAsAgent($bot);

        $made = $this->postJson('/api/agent/plans', $this->input());
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $refused = $this->decode($this->postJson('/api/agent/plans', $this->input(['name' => 'ماهانه', 'billing' => 'term', 'duration_hours' => '720', 'traffic_gb' => '0'])))['errors'] ?? [];
        self::assertArrayHasKey('traffic_gb', $refused, 'a plan by the term still needs its traffic there');

        CurrentBot::run($bot, fn() => $this->botSettings('payg', ['payg_enabled' => true]));
        $reason = fn(): ?string => $this->decode($this->get('/api/agent/plans'))['plans'][0]['unsellable_reason'];
        self::assertNull($reason(), 'any traffic left covers it: its service draws what it uses');

        $this->traffic($bot, 0);
        self::assertStringContainsString('حجم نمایندگی تمام شده است', (string) $reason());
    }

    public function testAUsagePlanIsOfferedOnlyWhileTheShopSellsThem(): void
    {
        $website = $this->website();
        $plan = $this->usagePlan();
        $settings = $this->service(MeteringSettings::class);
        self::assertFalse($settings->enabled(), 'off by default');

        $row = $this->decode($this->get('/api/admin/plans'))['plans'][0];
        self::assertStringContainsString('«پرداخت به ازای مصرف» در تنظیمات ربات خاموش است', (string) $row['unsellable_reason']);
        self::assertSame([], $this->decode($this->get($this->storeApi($website, '/plans')))['groups'], 'the website lists none');
        $refused = null;
        try {
            $this->service(ServerSelector::class)->resolve($plan, $this->berlin->id);
        } catch (NoServerAvailableException $e) {
            $refused = $e->getMessage();
        }
        self::assertSame('پلن «مصرفی» الان فروخته نمی‌شود.', $refused, 'a sale at its price is refused');
        self::assertSame($this->berlin->id, $this->service(ServerSelector::class)->resolve($plan, $this->berlin->id, paid: true)['server']->id, 'what was paid is delivered');

        $this->botSettings('payg', ['payg_enabled' => true]);
        self::assertNull($this->decode($this->get('/api/admin/plans'))['plans'][0]['unsellable_reason']);
        $offered = $this->decode($this->get($this->storeApi($website, '/plans')))['groups'][0]['plans'][0];
        self::assertSame(['usage', '2500.00', '15000.00', 0, 0], [$offered['billing'], $offered['gb_price'], $offered['price'], $offered['duration_hours'], $offered['traffic_gb']], 'its price per GB beside its creation fee');
    }

    public function testThePaygSettingsAreAGroupOfTheBotSettings(): void
    {
        $settings = $this->decode($this->get('/api/admin/bot/settings'))['settings'];
        self::assertSame([false, '0.00', '1000.00', 1, 0], [$settings['payg_enabled'], $settings['payg_stop_balance'], $settings['payg_least_charge'], $settings['payg_warn_gb'], $settings['payg_delete_after_days']], 'off; stop at nothing; at least 1,000 a line; a reminder below a GB; never deleted');

        $saved = $this->putJson('/api/admin/bot/settings/payg', ['payg_enabled' => true, 'payg_stop_balance' => '۵٬۰۰۰', 'payg_least_charge' => '2000', 'payg_warn_gb' => '3', 'payg_delete_after_days' => '30']);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        $read = $this->service(MeteringSettings::class);
        self::assertSame([true, '5000.00', '2000.00', 3, 30], [$read->enabled(), $read->stopBalance(), $read->leastCharge(), $read->warnGb(), $read->deleteAfterDays()]);

        $refused = $this->decode($this->putJson('/api/admin/bot/settings/payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '0', 'payg_warn_gb' => '1', 'payg_delete_after_days' => '0']))['errors'] ?? [];
        self::assertSame(['payg_least_charge'], array_keys($refused), 'a wallet line of nothing is no line');
    }

    public function testAPricePerGbIsAtMostAHundredMillionToman(): void
    {
        $refused = $this->postJson('/api/admin/plans', $this->input(['gb_price' => '100000001']));
        $this->assertRefusedUnder('gb_price', 'قیمت هر گیگابایت به تومان حداکثر ۱۰۰٬۰۰۰٬۰۰۰ تومان است؛ آن را کمتر کنید.', $refused);

        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['gb_price' => '100000000'])))['plan'];
        self::assertSame('100000000.00', $plan['gb_price'], 'the most');
    }

    public function testAnAgentsShopIsNotWarnedOfNothingSellingWhileAUsagePlanSells(): void
    {
        $bot = $this->agentBot(traffic: 20);
        $shortage = fn(): ?array => CurrentBot::run($bot, fn(): ?array => $this->service(ServerSelector::class)->shortage());
        CurrentBot::run($bot, function (): void {
            $this->plan(['name' => 'بزرگ', 'traffic_gb' => 50], $this->berlin);
            $this->usagePlan();
        });

        self::assertNotNull($shortage(), 'its usage plans not sold (the shop\'s switch off): the 50 GB plan is all it has');
        CurrentBot::run($bot, fn() => $this->botSettings('payg', ['payg_enabled' => true]));
        self::assertNull($shortage(), 'any traffic left sells its usage plan');

        $this->traffic($bot, 0);
        self::assertSame(['balance' => 0, 'smallest_plan' => Traffic::bytesOfGb(50)], $shortage(), 'none left: nothing sells');
    }

    public function testAChangeOfSeveralPlansPricesMovesAPricePerGbToo(): void
    {
        $usage = $this->usagePlan();
        $term = $this->plan(['name' => 'ماهانه'], $this->berlin);
        $change = ['plan_ids' => [$usage->id, $term->id], 'direction' => 'increase', 'mode' => 'amount', 'value' => '500', 'round_to' => 1, 'prices' => ['gb_price']];

        $preview = $this->decode($this->postJson('/api/admin/plans/prices/preview', $change))['changes'];
        self::assertSame([['2500.00', '3000.00'], [null, null]], [[$preview[0]['before']['gb_price'], $preview[0]['after']['gb_price']], [$preview[1]['before']['gb_price'], $preview[1]['after']['gb_price']]], 'a plan by the term has none to move');
        self::assertSame('15000.00', $preview[0]['after']['price'], 'nor does its creation fee move');

        $this->postJson('/api/admin/plans/prices', $change + ['previewed' => array_map(static fn(array $row): array => ['id' => $row['id'], 'before' => $row['before']], $preview)]);
        self::assertSame('3000.00', Plan::query()->findOrFail($usage->id)->gbPrice());

        $nothing = $this->decode($this->postJson('/api/admin/plans/prices/preview', ['direction' => 'decrease', 'mode' => 'percent', 'value' => '100'] + $change))['changes'][0];
        self::assertSame('قیمت هر گیگابایت باید بیشتر از صفر بماند.', $nothing['problem'], 'a price per GB brought to nothing');
        $past = $this->decode($this->postJson('/api/admin/plans/prices/preview', ['value' => '100000000'] + $change))['changes'][0];
        self::assertSame('قیمت هر گیگابایت بیشتر از حد مجاز می‌شود.', $past['problem']);
    }

    /** A usage plan of the current shop on Berlin: 15,000 Toman to make, 2,500 a GB. */
    private function usagePlan(): Plan
    {
        return $this->plan(['name' => 'مصرفی', 'billing' => PlanBilling::Usage, 'gb_price' => '2500', 'price' => '15000', 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false], $this->berlin);
    }
}
