<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Admin\Sections\Catalog\PlanDraft;
use App\Modules\Telegram\Admin\Sections\Sales\ServiceMeter;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;

/**
 * «پرداخت به ازای مصرف» in the bot's management: a usage plan made in the plan form — its kind asked after its name while
 * the shop sells them, its creation fee and price per GB, no term, traffic, renewals nor extras —, its kind fixed once an
 * order points at it, its servers only those that sell no packages (and a panel that does not switch refused at the
 * save); a metered service's screen with its meter in place of its traffic and time, never extended nor handed over, its
 * delete giving nothing back nor leaving its client; a month's usage order among the customer's orders, never refunded;
 * the `payg` settings card; the schedule's two tasks; the gift and prize pickers without usage plans; the report group's
 * card of a metered service.
 */
final class PaygBotAdminTest extends BotTestCase
{
    use MeteredServices;

    private User $ali;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->withoutQr();
        $this->ali = $this->customer(['telegram_id' => 1001, 'first_name' => 'Ali', 'username' => 'ali_p']);
        $this->server = $this->sellingServer('هلند');
    }

    protected function tearDown(): void
    {
        $registry = $this->service(ProviderRegistry::class);
        if ($registry->has(FakePackageDriver::KEY)) {
            $registry->unregister(FakePackageDriver::KEY);
        }

        parent::tearDown();
    }

    public function testANewUsagePlanIsAskedItsKindItsFeeAndItsPricePerGbAndMadeInOneSave(): void
    {
        $this->owner();
        $this->botSettings('payg', ['payg_enabled' => true]);

        $this->tapAs(Nav::to('ple', 'new'));
        self::assertStringContainsString('نام پلن', $this->said()[0]);
        $this->sayAs('مصرفی هلند');
        self::assertStringContainsString('نوع پلن', $this->said()[0], 'the kind next, while the shop sells usage plans');
        self::assertContains(Nav::to('ple', 'v', 'billing', 'usage'), $this->callbacks(0));
        self::assertContains(Nav::to('ple', 'v', 'billing', 'term'), $this->callbacks(0));
        $this->tapAs(Nav::to('ple', 'v', 'billing', 'usage'));

        self::assertStringContainsString('هزینه ساخت (تومان)', $this->said()[0], 'its price is its creation fee');
        $this->tapAs(Nav::to('ple', 'v', 'price', '0'));
        self::assertStringContainsString('قیمت هر گیگابایت (تومان)', $this->said()[0]);
        $this->sayAs('۰');
        self::assertStringContainsString('بیشتر از ۰', implode("\n", $this->said()), 'never free');
        $this->sayAs('۲٬۵۰۰');
        self::assertStringContainsString('تعداد کاربر', $this->said()[0], 'no traffic nor term asked');
        $this->tapAs(Nav::to('ple', 'v', 'ip_limit', '2'));

        self::assertStringContainsString('سرورهای پلن', $this->said()[0]);
        $this->tapAs(Nav::to('pls', 'add'));
        $this->tapAs(Nav::to('pls', 'pick', $this->server->id));
        $this->tapAs(Nav::to('pls', 'all', $this->server->id));
        $this->tapAs(Nav::to('ple', 'next', 'servers'));
        $this->tapAs(Nav::to('ple', 'skip', 'description'));
        self::assertStringContainsString('هزینه ساخت خرید اول', $this->said()[0]);
        $this->tapAs(Nav::to('ple', 'skip', 'first_purchase_price'));
        self::assertStringContainsString('هزینه ساخت نماینده', $this->said()[0]);
        $this->tapAs(Nav::to('ple', 'skip', 'agent_price'));

        $summary = $this->said()[0];
        self::assertStringContainsString('پلن تازه', $summary);
        foreach (['نوع پلن: <b>📊 پرداخت به ازای مصرف</b>', 'هزینه ساخت: <b>رایگان</b>', 'قیمت هر گیگابایت: <b>۲٬۵۰۰ تومان</b>', 'هزینه ساخت خرید اول: <b>ندارد</b>', 'هزینه ساخت نماینده: <b>ندارد</b>'] as $fact) {
            self::assertStringContainsString($fact, $summary, $fact);
        }
        foreach (['مدت اعتبار', 'حجم:', 'در تمدید', 'خرید اضافه'] as $none) {
            self::assertStringNotContainsString($none, $summary, "a usage plan has no {$none}");
        }
        self::assertNotContains(Nav::to('ple', 'sum', 'extras'), $this->callbacks(0), 'no extras tab');
        self::assertSame(0, Plan::query()->count(), 'nothing saved before the save');

        $this->tapAs(Nav::to('ple', 'save'));
        $plan = Plan::query()->sole();
        self::assertTrue($plan->isUsage());
        self::assertSame(['مصرفی هلند', '2500.00', '0.00', 0, 2, false, true, null], [$plan->name, $plan->gbPrice(), $plan->price, $plan->duration_hours, $plan->ip_limit, $plan->for_renewal, $plan->for_purchase, $plan->extras]);
        self::assertSame(0.0, (float) $plan->traffic_gb);
        self::assertStringContainsString('پلن اضافه شد', (string) $this->popup());

        // Its page and the list say its kind, its fee and its price per GB — no quota, term nor renewals.
        $page = $this->said()[0];
        foreach (['نوع: <b>پرداخت به ازای مصرف</b>', 'هزینه ساخت: <b>رایگان</b>', 'قیمت هر گیگابایت: <b>۲٬۵۰۰ تومان</b>'] as $fact) {
            self::assertStringContainsString($fact, $page, $fact);
        }
        foreach (['حجم:', 'مدت اعتبار', 'فروش در', 'خرید اضافه'] as $none) {
            self::assertStringNotContainsString($none, $page, $none);
        }
        $this->tapAs(Nav::to('pl'));
        self::assertContains('🟢 مصرفی هلند · مصرفی · ۲٬۵۰۰ تومان هر گیگابایت', $this->buttonLabels(0), 'its row says it is paid as used, not «فقط خرید»');
        $this->usagePlan($this->server, ['name' => 'پلن مصرفی بسیار بلند برای همه مشتری‌های فروشگاه', 'gb_price' => '1500000.00']);
        $this->tapAs(Nav::to('pl'));
        $long = array_values(array_filter($this->buttonLabels(0), static fn(string $label): bool => str_starts_with($label, '🟢 پلن مص')));
        self::assertCount(1, $long);
        self::assertStringEndsWith(' · مصرفی · ۱٬۵۰۰٬۰۰۰ تومان هر گیگابایت', $long[0], 'its price per GB whole, the name the shorter');
    }

    public function testAUsagePlansDraftSendsItsKindAndPricePerGbAndAChangeOfKindOrCurrencyEmptiesWhatItMust(): void
    {
        $plan = ['id' => 7, 'name' => 'مصرفی', 'billing' => 'usage', 'gb_price' => '2500.00', 'price' => '0.00', 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false, 'price_currency' => 'IRT', 'counts' => ['orders' => 0, 'subscriptions' => 1]];
        $draft = PlanDraft::of($plan);
        self::assertSame(['usage', '2500', true], [$draft['billing'], $draft['gb_price'], $draft['billing_fixed']], 'fixed once a service points at it');
        $request = PlanDraft::request($draft);
        self::assertSame(['usage', '2500', '0', '0', false, null], [$request['billing'], $request['gb_price'], $request['duration_hours'], $request['traffic_gb'], $request['for_renewal'], $request['extras']]);
        self::assertArrayNotHasKey('billing_fixed', $request, 'never sent');
        self::assertTrue(PlanDraft::priced($draft), 'its price per GB is written in its currency');
        self::assertNull(PlanDraft::inCurrency($draft, Currency::USD)['gb_price'], 'emptied with a change of currency');

        $term = PlanDraft::fresh();
        self::assertArrayNotHasKey('gb_price', PlanDraft::request($term), 'a plan by the term sends no price per GB');
        $usage = PlanDraft::asKind($term, PlanBilling::Usage);
        self::assertSame(['usage', 0, '0', true, false, null], [$usage['billing'], $usage['duration_hours'], $usage['traffic_gb'], $usage['for_purchase'], $usage['for_renewal'], $usage['extras']]);
        self::assertSame([], PlanDraft::asKind($term, PlanBilling::Term), 'of that kind already: nothing');
        self::assertSame(['term', null, 720, true], array_values(array_intersect_key(PlanDraft::asKind(array_replace($term, $usage), PlanBilling::Term), array_flip(['billing', 'gb_price', 'duration_hours', 'for_renewal']))));
        self::assertSame(['قیمت', 'هزینه ساخت'], [PlanDraft::label('price', $term), PlanDraft::label('price', array_replace($term, $usage))]);
    }

    public function testTheKindIsAskedOnlyWhileTheShopSellsUsagePlansAndChangedInTheSummary(): void
    {
        $this->owner();

        $this->tapAs(Nav::to('ple', 'new'));
        $this->sayAs('ماهانه');
        self::assertStringContainsString('قیمت (تومان)', $this->said()[0], '«پرداخت به ازای مصرف» off: the price next, as ever');

        $this->tapAs(Nav::to('ple', 'sum'));
        self::assertStringContainsString('نوع پلن: <b>⏱ زمانی</b>', $this->said()[0]);
        $this->tapAs(Nav::to('ple', 'f', 'billing'));
        self::assertStringContainsString('در «تنظیمات ربات» خاموش است', $this->said()[0], 'said why it would not be sold');
        $this->tapAs(Nav::to('ple', 'v', 'billing', 'usage'));
        $summary = $this->said()[0];
        self::assertStringContainsString('نوع پلن: <b>📊 پرداخت به ازای مصرف</b>', $summary);
        self::assertStringNotContainsString('مدت اعتبار', $summary);
        self::assertNotContains(Nav::to('ple', 'sw', 'for_renewal', 1), $this->callbacks(0), 'never renewed');

        // An older button of a plan by the term changes nothing of it.
        $this->tapAs(Nav::to('ple', 'sw', 'for_renewal', 1));
        $this->tapAs(Nav::to('ple', 'f', 'traffic_gb'));
        self::assertStringNotContainsString('حجم (گیگابایت)', $this->said()[0]);

        $this->tapAs(Nav::to('ple', 'v', 'billing', 'term'));
        $summary = $this->said()[0];
        self::assertStringContainsString('مدت اعتبار: <b>۳۰ روز</b>', $summary, 'by the term again: the form\'s own term');
        self::assertStringNotContainsString('قیمت هر گیگابایت', $summary);
    }

    public function testAPlansKindIsFixedOnceAnOrderPointsAtItAndItsPricePerGbIsSaved(): void
    {
        $this->owner();
        $plan = $this->usagePlan($this->server, ['name' => 'مصرفی', 'price' => '10000.00']);
        $this->purchaseOrder($this->ali, $plan, $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        self::assertStringContainsString('نوع پلن: <b>📊 پرداخت به ازای مصرف · 🔒 ثابت</b>', $this->said()[0]);
        self::assertContains('🔒 نوع پلن', $this->buttonLabels(0));
        $this->tapAs(Nav::to('ple', 'f', 'billing'));
        self::assertStringContainsString(PlanService::BILLING_FIXED, $this->said()[0]);
        self::assertNotContains(Nav::to('ple', 'v', 'billing', 'term'), $this->callbacks(0), 'no kind offered');
        $this->tapAs(Nav::to('ple', 'v', 'billing', 'term'));
        self::assertSame(PlanService::BILLING_FIXED, $this->popup(), 'an older button: refused');

        $this->tapAs(Nav::to('ple', 'f', 'gb_price'));
        self::assertStringContainsString('قیمت هر گیگابایت', $this->said()[0]);
        $this->sayAs('۷۰۰۰');
        $this->tapAs(Nav::to('ple', 'save'));
        $plan->refresh();
        self::assertSame(['7000.00', '10000.00', true], [$plan->gbPrice(), $plan->price, $plan->isUsage()], 'its price per GB saved, its kind kept');
    }

    public function testAPlanAPrizeGivesIsNotTurnedToUsageAndTheSummarySaysWhereItIsGiven(): void
    {
        $this->owner();
        $this->botSettings('payg', ['payg_enabled' => true]);
        $plan = $this->plan(['name' => 'ماهانه'], [$this->server]);
        $this->botSettings('referral', ['referral_reward_every' => 5, 'referral_reward_plan_id' => $plan->id]);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('ple', 'v', 'billing', 'usage'));
        $this->tapAs(Nav::to('ple', 'f', 'gb_price'));
        $this->sayAs('۳۰۰۰');
        $this->tapAs(Nav::to('ple', 'save'));
        self::assertStringContainsString(sprintf(PlanService::BILLING_GIVEN, '«جایزه دعوت» در «زیرمجموعه‌گیری»'), $this->said()[0]);
        self::assertFalse($plan->refresh()->isUsage());
    }

    public function testAUsagePlansServersAreThoseThatSellNoPackagesAndAPanelThatDoesNotSwitchIsRefusedAtTheSave(): void
    {
        $this->owner();
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver());
        $packages = $this->fakeServer('فروشنده', ['driver' => FakePackageDriver::KEY]);

        $this->tapAs(Nav::to('ple', 'new'));
        $this->sayAs('مصرفی');
        $this->tapAs(Nav::to('ple', 'sum'));
        $this->tapAs(Nav::to('ple', 'f', 'billing'));
        $this->tapAs(Nav::to('ple', 'v', 'billing', 'usage'));
        $this->tapAs(Nav::to('pls', 'add'));
        self::assertContains(Nav::to('pls', 'pick', $this->server->id), $this->callbacks(0));
        self::assertNotContains(Nav::to('pls', 'pick', $packages->id), $this->callbacks(0), 'a package server is not offered');
        $this->tapAs(Nav::to('pls', 'pick', $packages->id));
        self::assertSame(PlanService::USAGE_NO_PACKAGES, $this->popup(), 'an older button: refused');
        self::assertStringContainsString('۱ سرور که پکیج می‌فروشد', $this->said()[0]);

        // A panel that does not switch a client off and on: not offered either, an older button refused.
        $switches = FakeProvider::$capabilities;
        FakeProvider::$capabilities = new Capabilities(inbounds: true, configs: true);
        $this->tapAs(Nav::to('pls', 'add'));
        self::assertNotContains(Nav::to('pls', 'pick', $this->server->id), $this->callbacks(0));
        $this->tapAs(Nav::to('pls', 'pick', $this->server->id));
        self::assertSame(ServerSelector::USAGE_NO_SWITCH, $this->popup());
        FakeProvider::$capabilities = $switches;

        $this->tapAs(Nav::to('pls', 'pick', $this->server->id));
        $this->tapAs(Nav::to('pls', 'all', $this->server->id));
        $this->tapAs(Nav::to('ple', 'f', 'gb_price'));
        $this->sayAs('۳۰۰۰');
        // Its panel stops switching before the save: refused there, over its field.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, configs: true);
        $this->tapAs(Nav::to('ple', 'save'));
        self::assertStringContainsString(ServerSelector::USAGE_NO_SWITCH, $this->said()[0], 'the save\'s refusal, over its field');
        self::assertSame(0, Plan::query()->count());
    }

    public function testAMeteredServicesScreenShowsItsMeterAndItsDeleteGivesNothingBack(): void
    {
        $this->owner();
        $plan = $this->usagePlan($this->server);
        $service = $this->meteredService($this->ali, $plan, $this->server, 'ali_m');
        // The meter's own columns, as its charges wrote them.
        $service->forceFill(['meter_billed_bytes' => 3 * Traffic::GIGABYTE, 'meter_unbilled_bytes' => Traffic::GIGABYTE, 'meter_spent' => '15000.00', 'meter_charged_at' => now()->subMinutes(5)])->save();
        (new UsageCharge())->forceFill(['bot_id' => $this->ali->bot_id, 'user_id' => $this->ali->id, 'subscription_id' => $service->id, 'server_id' => $this->server->id, 'bytes' => 3 * Traffic::GIGABYTE, 'amount' => '15000.00', 'gb_price' => '5000.00', 'created_at' => now()->subMinutes(5)])->save();

        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        $screen = $this->said()[0];
        foreach (['پلن: <b>مصرفی · پرداخت به ازای مصرف</b>', ServiceMeter::TITLE, 'مصرف تا الان: <b>۴ گیگابایت', 'هنوز برداشت نشده', 'هزینه تا الان: <b>۱۵٬۰۰۰ تومان</b>', 'قیمت هر گیگابایت: <b>۵٬۰۰۰ تومان</b>', 'وضعیت: <b>' . ServiceMeter::chip(MeterState::Running), 'آخرین برداشت‌ها', '۳ گیگابایت · ۱۵٬۰۰۰ تومان'] as $fact) {
            self::assertStringContainsString($fact, $screen, $fact);
        }
        self::assertSame(1, substr_count($screen, 'وضعیت:'), 'one state line: the meter\'s');
        self::assertStringNotContainsString('فعال', $screen, '«روشن», never the shared «فعال»');
        foreach (['📶 حجم', '⏳ زمان', 'تمدید خودکار'] as $none) {
            self::assertStringNotContainsString($none, $screen, $none);
        }
        $offered = $this->callbacks(0);
        self::assertNotContains(Nav::to('sbe', 'new', $service->id), $offered, 'never extended');
        self::assertNotContains(Nav::to('sbv', 'tr', $service->id), $offered, 'never handed over');
        self::assertContains(Nav::to('sbv', 'de', $service->id), $offered, 'deleted by support');
        self::assertContains(Nav::to('sbc', 'show', $service->id), $offered, 'all its charges a tap away');

        // Switched off for the balance: said so, back on with a top-up.
        $service->forceFill(['meter_off_at' => now()->subMinute(), 'meter_panel_off' => true])->save();
        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        self::assertStringContainsString('وضعیت: <b>' . ServiceMeter::chip(MeterState::OffForBalance), $this->said()[0]);
        self::assertStringContainsString('با شارژ کیف پول خودکار روشن می‌شود', $this->said()[0]);
        self::assertSame(1, substr_count($this->said()[0], 'وضعیت:'), 'one state line');
        // Off while the wallet would pay (just topped up, or an agent's traffic out): «paused», never «for its balance».
        $this->wallet($this->ali, '50000');
        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        $paused = $this->said()[0];
        self::assertStringContainsString('وضعیت: <b>' . ServiceMeter::chip(MeterState::Paused) . ' · از', $paused);
        self::assertStringContainsString('کیف پول تازه شارژ شده و خودکار روشن می‌شود', $paused);
        self::assertStringNotContainsString(ServiceMeter::chip(MeterState::OffForBalance), $paused);
        $this->tapAs(Nav::to('sb'));
        self::assertNotEmpty(array_filter($this->buttonLabels(0), static fn(string $label): bool => str_contains($label, 'ali_m · مصرفی · خاموش')), 'its row says it');

        // Frozen with its server besides: what it waits for afterwards is said, and of one that is not off, nothing.
        foreach ([true, false] as $off) {
            $service->refresh()->forceFill(['status' => SubscriptionStatus::Frozen, 'frozen_at' => now()] + ($off ? [] : ['meter_off_at' => null]))->save();
            $this->tapAs(Nav::to('sbv', 'show', $service->id));
            self::assertSame([1, $off ? 1 : 0], [substr_count($this->said()[0], 'متوقف‌شده'), substr_count($this->said()[0], ServiceMeter::FROZEN_UNPAID)]);
        }
        $service->refresh()->forceFill(['status' => SubscriptionStatus::Active, 'frozen_at' => null])->save();

        // Its delete: nothing goes back, no «only from the shop», asked once.
        $this->tapAs(Nav::to('sbv', 'de', $service->id));
        $asked = $this->said()[0];
        self::assertStringContainsString(MeteredGates::PRORATED_REFUND, $asked);
        self::assertStringContainsString('مصرف آخر سرویس از پنل خوانده', $asked);
        self::assertEqualsCanonicalizing([Nav::to('sbv', 'den', $service->id, 0, '-'), Nav::to('sbv', 'deg', $service->id, 0, '-'), Nav::to('sbv', 'show', $service->id)], $this->callbacks(0), 'no amount, no client left on its panel');
        $this->tapAs(Nav::to('sbv', 'deg', $service->id, 0, '-'));
        self::assertNull(Subscription::query()->find($service->id), 'deleted');
        self::assertStringContainsString('هزینه مصرف آخرش حساب شد', (string) $this->popup());
    }

    public function testAnAgentsServiceOffForTheAgentsTrafficSaysSo(): void
    {
        $bot = $this->agentBot(traffic: 0);
        $service = CurrentBot::run($bot, function (): Subscription {
            $sara = $this->wallet($this->customer(['telegram_id' => 2002, 'first_name' => 'Sara']), '50000');
            $service = $this->meteredService($sara, $this->usagePlan($this->server), $this->server, 'sara_m');
            $service->forceFill(['meter_off_at' => now()->subMinute(), 'meter_panel_off' => true])->save();

            return $service;
        });

        $this->sendTo($bot, $this->tap(Nav::to('sbv', 'show', $service->id), chat: self::AGENT_TELEGRAM_ID));
        $screen = $this->said()[0];
        self::assertStringContainsString('وضعیت: <b>' . ServiceMeter::chip(MeterState::PoolOut) . ' · از', $screen);
        self::assertStringContainsString('کیف پول مشتری هزینه‌اش را می‌دهد؛ با خرید حجم نمایندگی خودکار روشن می‌شود', $screen, 'the agent\'s traffic, not the wallet');
        self::assertStringNotContainsString(ServiceMeter::chip(MeterState::OffForBalance), $screen);
        self::assertStringNotContainsString(ServiceMeter::chip(MeterState::Paused), $screen);
    }

    public function testTheAgentsTrafficDrawnAloneIsSaidAsThatAmongTheCharges(): void
    {
        $bot = $this->agentBot();
        $service = CurrentBot::run($bot, function (): Subscription {
            $sara = $this->wallet($this->customer(['telegram_id' => 2002, 'first_name' => 'Sara']), '50000');
            $service = $this->meteredService($sara, $this->usagePlan($this->server), $this->server, 'sara_m');
            foreach ([['5000.00', Traffic::GIGABYTE, 2 * Traffic::GIGABYTE], ['0', 0, 512 * 1024 * 1024]] as $n => [$amount, $bytes, $pool]) {
                (new UsageCharge())->forceFill(['bot_id' => $sara->bot_id, 'user_id' => $sara->id, 'subscription_id' => $service->id, 'server_id' => $this->server->id, 'bytes' => $bytes, 'amount' => $amount, 'gb_price' => '5000.00', 'pool_bytes' => $pool, 'created_at' => now()->subMinutes(10 - $n)])->save();
            }

            return $service;
        });

        foreach ([Nav::to('sbv', 'show', $service->id), Nav::to('sbc', 'show', $service->id)] as $screen) {
            $this->sendTo($bot, $this->tap($screen, chat: self::AGENT_TELEGRAM_ID));
            $text = $this->said()[0];
            self::assertStringContainsString('برداشت از حجم نمایندگی: ۵۱۲ مگابایت <i>(از کیف پول مشتری چیزی برداشته نشد)</i>', $text, $screen);
            self::assertStringContainsString('۱ گیگابایت · ۵٬۰۰۰ تومان <i>(۵٬۰۰۰ تومان هر گیگابایت؛ ۲ گیگابایت از حجم نمایندگی)</i>', $text, 'a charge of the wallet as ever');
            self::assertStringNotContainsString('۰ بایت', $text);
            self::assertStringNotContainsString('· ۰ تومان', $text, 'never a charge of nothing');
        }
        self::assertStringContainsString('۲ برداشت', $this->said()[0], 'counted as the pages count them');
    }

    public function testAMeteredServiceEnabledWhileItsWalletKeepsItOffSaysSoAndWhenTheShopDeletesIt(): void
    {
        $this->owner();
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);
        $service = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now(), 'meter_off_at' => now()->subHour(), 'meter_panel_off' => true]);

        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        self::assertStringContainsString('شارژ کیف پول روشنش نمی‌کند', $this->said()[0]);
        self::assertStringNotContainsString('حذف خودکار', $this->said()[0], 'support\'s switch: the shop deletes nothing');

        $this->tapAs(Nav::to('sbv', 'en', $service->id));
        self::assertStringContainsString('دیگر غیرفعال نیست، ولی به‌خاطر موجودی خاموش است؛ با شارژ کیف پول مشتری خودکار روشن می‌شود', (string) $this->popup());
        $screen = $this->lastSaid();
        self::assertStringContainsString('وضعیت: <b>' . ServiceMeter::chip(MeterState::OffForBalance), $screen);
        self::assertStringContainsString('حذف خودکار: <b>', $screen);
        self::assertStringContainsString('۳ روز مانده) <i>(مگر پیش از آن دوباره روشن شود)</i>', $screen);

        // One its wallet pays for is on again at once: said as any service's.
        $on = $this->meteredService($this->wallet($this->ali, '50000'), Plan::query()->sole(), $this->server, 'ali_n', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()]);
        $this->tapAs(Nav::to('sbv', 'en', $on->id));
        self::assertStringContainsString('دوباره فعال شد', (string) $this->popup());
        self::assertStringNotContainsString('حذف خودکار', $this->lastSaid());
    }

    public function testOneTheShopTookOffItsPanelIsNotSaidToBeUnasked(): void
    {
        $this->owner();
        $service = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m', ['last_synced_at' => null]);
        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        self::assertStringContainsString('آخرین پرسش از پنل: <b>هنوز نه', $this->said()[0]);

        $service->forceFill(['status' => SubscriptionStatus::Deleted, 'ended_at' => now()])->save();
        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        self::assertStringNotContainsString('آخرین پرسش از پنل', $this->lastSaid());
    }

    public function testAMeteredServiceWhosePanelFailsItsDeleteStaysAndIsNeverLeftOnItsPanel(): void
    {
        $this->owner();
        $service = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');

        // Its panel refusing the delete after its last usage was read: never «فقط از فروشگاه».
        FakeProvider::$refusing = [$this->server->id => ['deleteClient']];
        $this->tapAs(Nav::to('sbv', 'deg', $service->id, 0, '-'));
        $told = implode("\n", [(string) $this->popup(), ...$this->said()]);
        self::assertStringContainsString('⚠️ پنل «هلند»', $told, 'the panel\'s own words');
        self::assertStringContainsString(MeteredGates::PANEL_DOWN, $told);
        self::assertStringContainsString(ServiceMeter::TITLE, $told, 'the service shown again');
        self::assertStringNotContainsString(Nav::to('sbv', 'dex', $service->id), implode("\n", $this->offered()), 'never «فقط از فروشگاه»');
        self::assertNotNull(Subscription::query()->find($service->id), 'it stays, metered still');

        // Its panel down as its last usage is read: the server's refusal, as it is.
        FakeProvider::$refusing = [];
        FakeProvider::$down = [$this->server->id];
        $this->tapAs(Nav::to('sbv', 'deg', $service->id, 0, '-'));
        self::assertStringContainsString(MeteredGates::PANEL_DOWN, implode("\n", [(string) $this->popup(), ...$this->said()]));
        self::assertStringNotContainsString(Nav::to('sbv', 'dex', $service->id), implode("\n", $this->offered()));
        self::assertTrue(Subscription::query()->findOrFail($service->id)->isMetered());
    }

    public function testAMonthsUsageOrderIsAmongTheCustomersOrdersAndNeverRefunded(): void
    {
        $this->owner();
        $order = Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Usage, 'status' => OrderStatus::Fulfilled, 'amount' => '25000.00', 'traffic_bytes' => 5 * Traffic::GIGABYTE, 'fulfilled_at' => now()]);
        $payment = $this->service(PaymentService::class)->recordUsage($order);

        $this->tapAs(Nav::to('uslo', 'show', $this->ali->id));
        self::assertNotEmpty(array_filter($this->buttonLabels(0), static fn(string $label): bool => str_contains($label, 'پرداخت به ازای مصرف · ۲۵٬۰۰۰ تومان')), 'labelled «پرداخت به ازای مصرف»');

        $this->tapAs(Nav::to('orv', 'show', $order->id));
        self::assertStringContainsString('نوع: <b>پرداخت به ازای مصرف</b>', $this->said()[0]);
        self::assertStringContainsString('مصرف: <b>۵ گیگابایت</b>', $this->said()[0]);

        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        self::assertStringContainsString('بازپرداخت نمی‌شود', $this->said()[0], 'why there is no refund');
        self::assertNotContains(Nav::to('pyv', 'rf', $payment->id), $this->callbacks(0), 'never refunded');
    }

    public function testThePaygCardSavesItsSettings(): void
    {
        $this->owner();

        $this->tapAs(Nav::to('bs'));
        self::assertContains(Nav::to('bsu'), $this->callbacks(0), 'a card of «تنظیمات ربات»');
        $this->tapAs(Nav::to('bsu'));
        $card = $this->said()[0];
        self::assertStringContainsString('پرداخت به ازای مصرف', $card);
        self::assertStringContainsString('کمترین مبلغ هر برداشت: <b>۱٬۰۰۰ تومان</b>', $card, 'shown while it is off too: the services sold go on being charged');

        $this->tapAs(Nav::to('bsu', 'e', 0, 1));
        $settings = $this->service(MeteringSettings::class);
        self::assertTrue($settings->enabled());
        self::assertStringContainsString('کمترین مبلغ هر برداشت: <b>۱٬۰۰۰ تومان</b>', $this->said()[0]);

        $this->tapAs(Nav::to('bsu', 'e', 1));
        self::assertStringContainsString('موجودی خاموش شدن سرویس', $this->said()[0]);
        self::assertStringContainsString('محدوده: از ۰ تا ۱۰۰٬۰۰۰٬۰۰۰ تومان', $this->said()[0], 'the bounds of the panel\'s own form');
        self::assertNotContains(Nav::to('bsu', 'd', 'payg_stop_balance'), $this->callbacks(0), 'nothing to put back: it holds its default');
        $this->sayAs('۵۰۰۰');
        $this->tapAs(Nav::to('bsu', 'e', 3));
        $this->sayAs('۲');
        self::assertSame(['5000.00', 2], [$settings->stopBalance(), $settings->warnGb()]);

        // «⚡️ کلیدهای اصلی» has its switch too, saved as its card saves it.
        $this->tapAs(Nav::to('sw'));
        self::assertContains(Nav::to('sw', 't', 'payg_enabled', 0), $this->callbacks(0));
        $this->tapAs(Nav::to('sw', 't', 'payg_enabled', 0));
        self::assertFalse($settings->enabled());
        self::assertSame('5000.00', $settings->stopBalance(), 'the rest of the card as it was');
    }

    /** The wallet pays for the use: switched off as a way to pay, the plans are not sold — said wherever their sale is. */
    public function testWithTheWalletSwitchedOffEveryScreenSaysWhyNoUsagePlanIsSold(): void
    {
        $this->owner();
        $this->botSettings('payg', ['payg_enabled' => true]);
        $plan = $this->usagePlan($this->server, ['name' => 'مصرفی']);
        $words = Fmt::e(ServerSelector::USAGE_WALLET_OFF);
        $kind = function () use ($plan): string {
            $this->tapAs(Nav::to('ple', 'edit', $plan->id));
            $this->tapAs(Nav::to('ple', 'f', 'billing'));

            return $this->said()[0];
        };
        $this->tapAs(Nav::to('bsu'));
        self::assertStringNotContainsString($words, $this->said()[0], 'nothing to say while it is on');
        self::assertNotContains(Nav::to('pm'), $this->callbacks(0));
        self::assertStringNotContainsString($words, $kind());

        $this->walletMethod()->forceFill(['enabled' => false])->save();
        $this->tapAs(Nav::to('bsu'));
        self::assertStringContainsString($words, $this->said()[0], 'the settings card');
        self::assertContains(Nav::to('pm'), $this->callbacks(0), 'with the way to switch it on');
        $this->tapAs(Nav::to('plv', 'show', $plan->id));
        self::assertStringContainsString($words, $this->said()[0], 'the plan\'s page');
        self::assertStringContainsString($words, $kind(), 'the plan\'s kind');

        $this->botSettings('payg', ['payg_enabled' => false]);
        self::assertStringNotContainsString($words, $kind(), 'their sale off comes first');
        $this->tapAs(Nav::to('bsu'));
        self::assertStringNotContainsString($words, $this->said()[0]);
    }

    public function testAnOrderByHandOfAUsagePlanIsMadeAtThePricePerGbItsSummarySaid(): void
    {
        $this->owner();
        $this->botSettings('payg', ['payg_enabled' => true]);
        $plan = $this->usagePlan($this->server);
        $id = $this->ali->id;
        $this->tapAs(Nav::to('uso', 'new', $id));
        $this->tapAs(Nav::to('uso', 'k', $id, 'plan'));
        $this->tapAs(Nav::to('uso', 'p', $id, $plan->id));
        $this->tapAs(Nav::to('uso', 'pm', $id, 'free'));
        self::assertStringContainsString('پرداخت به ازای مصرف، ۵٬۰۰۰ تومان هر گیگابایت از کیف پول مشتری', $this->said()[0]);

        $plan->forceFill(['gb_price' => '6000.00'])->save();
        $this->tapAs($this->marked(Nav::to('uso', 'make', $id)));
        self::assertSame(sprintf(ManualOrders::GB_REPRICED, '۶٬۰۰۰ تومان'), $this->popup());
        self::assertStringContainsString('پرداخت به ازای مصرف، ۶٬۰۰۰ تومان هر گیگابایت از کیف پول مشتری', $this->said()[0], 'the summary again, at the price now');
        self::assertSame(0, Order::query()->count());

        $this->tapAs($this->marked(Nav::to('uso', 'make', $id)));
        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
        self::assertTrue(Subscription::query()->sole()->isMetered());
    }

    public function testTheScheduleShowsTheMeterAndTheRollup(): void
    {
        $this->owner();

        $this->tapAs(Nav::to('ppj'));
        $tasks = implode("\n", $this->buttonLabels(0));
        self::assertStringContainsString('خواندن مصرف و برداشت از کیف پول', $tasks, 'each a task of its own, as any other');
        self::assertStringContainsString('جمع‌بندی ماهانه مصرف', $tasks);
    }

    public function testThePrizeAndGiftPickersLeaveUsagePlansOut(): void
    {
        $this->owner();
        $this->plan(['name' => 'ماهانه'], $this->server);
        $this->usagePlan($this->server, ['name' => 'پلن مصرفی']);

        // A gift code's plan (a wheel slice's and the draw's alike: Marketing\Words::giftPlans()).
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 1));
        $offered = json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '';
        self::assertStringContainsString('ماهانه', $offered);
        self::assertStringNotContainsString('پلن مصرفی', $offered, 'no gift nor prize of a usage plan');
    }

    public function testTheBulkPriceChangeMovesAUsagePlansPricePerGbWhileTheShopHasOne(): void
    {
        $this->owner();
        $term = $this->plan(['name' => 'ماهانه'], $this->server);

        $this->tapAs(Nav::to('plp', 'new'));
        self::assertNotContains(Nav::to('plp', 'pr', 'gb_price'), $this->callbacks(0), 'no usage plan: no price per GB to move');

        $usage = $this->usagePlan($this->server, ['name' => 'مصرفی', 'price' => '10000.00']);
        $this->tapAs(Nav::to('plp', 'new'));
        self::assertContains(Nav::to('plp', 'pr', 'gb_price'), $this->callbacks(0));
        self::assertStringContainsString('قیمت هر گیگابایت فقط همین پلن‌ها را دارند', $this->said()[0]);
        $this->tapAs(Nav::to('plp', 'pr', 'gb_price'));
        $this->tapAs(Nav::to('plp', 'pr', 'price'));
        $this->tapAs(Nav::to('plp', 'rnd', 1));
        $this->tapAs(Nav::to('plp', 'val'));
        $this->sayAs('۱۰');
        $this->tapAs(Nav::to('plp', 'pv'));
        $preview = $this->said()[0];
        self::assertStringContainsString('قیمت‌هایی که تغییر می‌کنند: <b>قیمت هر گیگابایت</b>', $preview, 'the price per GB alone, the price ticked off');
        self::assertStringContainsString('• <b>مصرفی</b>: ۵٬۰۰۰ تومان ← <b>۵٬۵۰۰ تومان</b>', $preview);
        self::assertStringContainsString('• <b>ماهانه</b>: —', $preview, 'a plan by the term has no price per GB');
        $this->tapAs($this->marked(Nav::to('plp', 'ok')));
        self::assertSame('5500.00', $usage->refresh()->gbPrice(), 'its price per GB moved');
        self::assertSame(['10000.00', '120000.00'], [$usage->price, $term->refresh()->price], 'the prices not ticked stay');
    }

    public function testAUsagePlanRenamedKeepsItsPricePerGb(): void
    {
        $this->owner();
        $plan = $this->usagePlan($this->server, ['name' => 'مصرفی']);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('ple', 'f', 'name'));
        $this->sayAs('مصرفی تازه');
        $this->tapAs(Nav::to('ple', 'save'));
        $plan->refresh();
        self::assertSame(['مصرفی تازه', '5000.00', true], [$plan->name, $plan->gbPrice(), $plan->isUsage()], 'its price per GB sent back as it was');
    }

    public function testAUsagePlanPricedInDollarsShowsItsPricePerGbInWholeToman(): void
    {
        $this->owner();
        $this->botSettings('payg', ['payg_enabled' => true]);
        // Dollars at 90,000 Toman, prices rounded up to the thousand — a price per GB to whole Toman.
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '90000']], 'rounding_step' => 1000]);

        $this->tapAs(Nav::to('ple', 'new'));
        $this->sayAs('مصرفی دلاری');
        $this->tapAs(Nav::to('ple', 'v', 'billing', 'usage'));
        self::assertStringContainsString('ارز قیمت', $this->said()[0]);
        $this->tapAs(Nav::to('plc', 'v', 'USD'));
        self::assertStringContainsString('هزینه ساخت (' . Currency::USD->title() . ')', $this->said()[0]);
        $this->tapAs(Nav::to('ple', 'v', 'price', '0'));
        self::assertStringContainsString('قیمت هر گیگابایت (' . Currency::USD->title() . ')', $this->said()[0], 'asked in the plan\'s currency');
        $this->sayAs('0.00015');
        self::assertStringContainsString('حداکثر با ۴ رقم اعشار', implode("\n", $this->said()), 'more decimals than the dollar\'s own two');
        $this->sayAs('0.025');
        $this->tapAs(Nav::to('ple', 'sum'));
        self::assertStringContainsString("\u{2068}0.025 USD\u{2069} ≈ ۲٬۲۵۰ تومان با نرخ فعلی", $this->said()[0], 'to whole Toman, not the owner\'s step');
        $this->tapAs(Nav::to('pls', 'add'));
        $this->tapAs(Nav::to('pls', 'pick', $this->server->id));
        $this->tapAs(Nav::to('pls', 'all', $this->server->id));
        $this->tapAs(Nav::to('ple', 'save'));

        $plan = Plan::query()->sole();
        self::assertSame([Currency::USD, '0.025', '2250.00'], [$plan->currency(), $plan->basePrices()['gb_price'] ?? null, $plan->gbPrice()]);
    }

    public function testTheInviteRewardsPlanPickerLeavesUsagePlansOut(): void
    {
        $this->owner();
        $term = $this->plan(['name' => 'ماهانه'], $this->server);
        $usage = $this->usagePlan($this->server, ['name' => 'پلن مصرفی']);
        $this->botSettings('referral', ['referral_enabled' => true]);

        $this->tapAs(Nav::to('bsf', 'e', 7));
        self::assertContains(Nav::to('bsf', 'pk', 'referral_reward_plan_id', $term->id), $this->callbacks(0));
        self::assertNotContains(Nav::to('bsf', 'pk', 'referral_reward_plan_id', $usage->id), $this->callbacks(0), 'no prize of a usage plan');
    }

    public function testAllOfAServicesChargesArePagedNewestFirst(): void
    {
        $this->owner();
        $service = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        foreach (range(30, 1) as $minutes) {
            (new UsageCharge())->forceFill(['bot_id' => $this->ali->bot_id, 'user_id' => $this->ali->id, 'subscription_id' => $service->id, 'server_id' => $this->server->id, 'bytes' => $minutes * 1024 * 1024, 'amount' => (string) ($minutes * 1000) . '.00', 'gb_price' => '5000.00', 'created_at' => now()->subMinutes($minutes)])->save();
        }

        $this->tapAs(Nav::to('sbv', 'show', $service->id));
        self::assertStringContainsString('و ۲۵ برداشت دیگر', $this->said()[0], 'the newest five, the rest counted');
        self::assertContains('🧾 همه برداشت‌ها (۳۰)', $this->buttonLabels(0));

        $this->tapAs(Nav::to('sbc', 'show', $service->id));
        $page = $this->said()[0];
        self::assertStringContainsString('۳۰ برداشت', $page);
        self::assertSame(25, substr_count($page, '▫️'), 'a page of the API\'s');
        self::assertStringContainsString('۱ مگابایت · ۱٬۰۰۰ تومان', $page, 'newest first');
        self::assertStringContainsString('۵٬۰۰۰ تومان هر گیگابایت', $page, 'the price per GB it was charged at');
        self::assertContains(Nav::to('sbc', 'show', $service->id, 2), $this->callbacks(0), 'the next page');
        self::assertContains(Nav::to('sbv', 'show', $service->id), $this->callbacks(0), 'back to the service');

        $this->tapAs(Nav::to('sbc', 'show', $service->id, 2));
        self::assertSame(5, substr_count($this->said()[0], '▫️'));
        self::assertStringContainsString('۳۰ مگابایت · ۳۰٬۰۰۰ تومان', $this->said()[0], 'the oldest last');
    }

    public function testTheReportGroupsCardOfAMeteredServiceSaysItsMeter(): void
    {
        $threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $service = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');

        // On: «روشن», not the shared «فعال»; its delete says its last usage is read and charged first.
        $this->send($this->groupTap("us:v:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        self::assertStringContainsString('🚦 وضعیت: 🟢 روشن', (string) ($this->params(0)['text'] ?? ''));
        $this->send($this->groupTap("us:r:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        self::assertStringContainsString('📊 پیش از حذف، مصرف آخر سرویس از پنل خوانده و هزینه‌اش از کیف پول مشتری برداشته می‌شود؛ اگر پنل جواب ندهد سرویس حذف نمی‌شود.', (string) ($this->params(0)['text'] ?? ''));

        $service->forceFill(['meter_billed_bytes' => 2 * Traffic::GIGABYTE, 'meter_spent' => '10000.00', 'meter_off_at' => now()->subHour(), 'meter_panel_off' => true])->save();

        $this->send($this->groupTap("us:v:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        $text = (string) ($this->params(0)['text'] ?? '');
        foreach (['🚦 وضعیت: ⏸ خاموش به‌خاطر موجودی', '📊 پرداخت به ازای مصرف · مصرف تا الان: ۲ گیگابایت · هزینه تا الان: ۱۰٬۰۰۰ تومان', '💵 قیمت هر گیگابایت: ۵٬۰۰۰ تومان', '📅 پایان: ندارد'] as $fact) {
            self::assertStringContainsString($fact, $text, $fact);
        }
        self::assertStringNotContainsString('➕ زمان و حجم', json_encode($this->inlineKeyboard(0), JSON_UNESCAPED_UNICODE) ?: '', 'never extended');

        // Off while the wallet would pay: said so, never «for its balance».
        $this->wallet($this->ali, '50000');
        $this->send($this->groupTap("us:v:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        $text = (string) ($this->params(0)['text'] ?? '');
        self::assertStringContainsString('🚦 وضعیت: ⏸ موقتا خاموش · کیف پول تازه شارژ شده و خودکار روشن می‌شود', $text);
        self::assertStringNotContainsString('خاموش به‌خاطر موجودی', $text);

        // Switched off by support: «غیرفعال», the word every screen says, and what does not switch it on.
        $this->wallet($this->ali, '0');
        $service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        $this->send($this->groupTap("us:v:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        self::assertStringContainsString('🚦 وضعیت: ⏸ غیرفعال · شارژ کیف پول روشنش نمی‌کند', (string) ($this->params(0)['text'] ?? ''));
        // Enabled, the wallet empty: off still, never «فعال شد».
        $this->send($this->groupTap("us:e:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        self::assertSame('⏸ دیگر غیرفعال نیست، ولی هنوز خاموش است؛ دلیلش در وضعیت سرویس آمده است.', $this->popup());
        self::assertStringContainsString('🚦 وضعیت: ⏸ خاموش به‌خاطر موجودی', $this->lastSaid());

        // Frozen with its server besides: what it waits for once that runs again.
        $service->refresh()->forceFill(['status' => SubscriptionStatus::Frozen, 'frozen_at' => now()])->save();
        $this->send($this->groupTap("us:v:{$this->ali->id}:{$service->id}", 5252, $threads['users']));
        self::assertStringContainsString('🚦 وضعیت: ⏸ متوقف‌شده · ' . ServiceMeter::FROZEN_UNPAID, (string) ($this->params(0)['text'] ?? ''));
    }
}
