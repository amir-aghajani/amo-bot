<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Catalog\Services\PlanCategoryService;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Handlers\CustomServiceHandler;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakeRates;

/**
 * What is priced in a currency whose rate is not usable now — switched off, too old — sells nothing: a plan leaves the
 * lists (the owner told why) and is refused at its server in the customer's words, but a paid order is delivered and a
 * gift still given; its services neither renew on it nor pick it, nor renew themselves from the wallet; an extras list
 * or the builder's tiers in it offer nothing and refuse a quote in the customer's words. Back usable, all sells again.
 */
final class CurrencySellabilityTest extends BotTestCase
{
    /** What a customer reads of anything priced in Tether while its rate is not usable. */
    private const PAUSED = 'قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.';

    private User $ali;
    private Server $server;
    private Plan $tether;
    private Plan $toman;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 16:35:00');
        $this->fakePanel();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->manual('100000');
        $this->tether = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $this->toman = $this->plan(['name' => 'تومانی'], $this->server);
    }

    public function testAPlanInACurrencySwitchedOffLeavesTheListsAndIsRefusedAtItsServerButIsDeliveredAndGiven(): void
    {
        $selector = $this->service(ServerSelector::class);
        self::assertSame([$this->tether->id, $this->toman->id], $this->listed(), 'usable: on sale');

        $this->off();

        self::assertSame([$this->toman->id], $this->listed(), 'left out of what customers browse');
        self::assertStringContainsString('این ارز در «نرخ ارز» روشن نیست.', (string) $selector->judge(Plan::query()->whereKey($this->tether->id)->get())[$this->tether->id], 'the owner told why');
        try {
            $selector->resolve($this->tether, $this->server->id);
            self::fail('a sale of it refused');
        } catch (NoServerAvailableException $refused) {
            self::assertSame(self::PAUSED, $refused->getMessage(), "in the customer's words");
        }
        self::assertSame($this->server->id, $selector->resolve($this->tether, $this->server->id, paid: true)['server']->id, 'what was paid is delivered');
        self::assertNotSame([], $selector->choices($this->tether), 'a gift or a prize of it asks no price');
        self::assertTrue($selector->covers($this->tether));
        self::assertSame($this->server->id, $selector->resolve($this->toman, $this->server->id)['server']->id, 'a Toman plan sells as ever');

        $this->manual('100000');
        self::assertSame([$this->tether->id, $this->toman->id], $this->listed(), 'back on sale');
    }

    public function testARateTooOldStopsTheSaleUntilAFreshOneComes(): void
    {
        $this->outgoingFake(FakeRates::class);
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]]);
        $this->service(RateUpdater::class)->run();
        self::assertSame([$this->tether->id, $this->toman->id], $this->listed());
        self::assertSame('356000.00', (string) $this->tether->refresh()->price, '1.20 Tether at 296,112, up to the thousand: the repricer told');

        Carbon::setTestNow(Carbon::now()->addHours(7));

        self::assertSame([$this->toman->id], $this->listed(), 'past the six hours: stale');
        self::assertStringContainsString('به‌روز نشده است', (string) $this->service(ServerSelector::class)->judge(Plan::query()->whereKey($this->tether->id)->get())[$this->tether->id]);
    }

    public function testItsServicesNeitherRenewOnItNorPickItNorRenewThemselvesWhileItIsNotUsable(): void
    {
        $renewals = $this->service(CustomerRenewal::class);
        $own = $this->subscription($this->ali, $this->tether, $this->server, 'ali_1', ['auto_renew' => true, 'expires_at' => now()->addDay()]);
        FakeProvider::mirror($own);
        $claimed = $this->claimedSubscription($this->ali, $this->server, 'ali_2');
        $this->wallet($this->ali, '500000');
        self::assertSame([$this->tether->id], [$renewals->planFor($own)?->id]);
        self::assertSame([$this->tether->id, $this->toman->id], $renewals->choices($claimed)->modelKeys());
        self::assertTrue($this->service(AutoRenewal::class)->renews($own, $this->walletMethod()));

        $this->off();

        self::assertNull($renewals->planFor($own), 'not renewed on its own plan');
        self::assertSame([$this->toman->id], $renewals->choices($claimed)->modelKeys(), 'nor picked');
        self::assertFalse($this->service(AutoRenewal::class)->renews($own, $this->walletMethod()), 'the switch not offered: its customer is reminded instead');
        $this->service(AutoRenewTask::class)->run();
        self::assertSame([0, '500000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing charged');

        $this->manual('100000');
        $this->service(AutoRenewTask::class)->run();
        self::assertSame(1, Order::query()->count(), 'renewed from the wallet once its rate is back');
    }

    public function testAnExtrasListInACurrencySellsAtItsRateUnitByUnitAndNothingWhileItIsNotUsable(): void
    {
        $this->manual('100100');
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [['quantity' => 10, 'price' => '0.24'], ['quantity' => 50, 'price' => null]], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        self::assertSame(['extra_traffic_price' => ['قیمت هر گیگابایت باید مبلغی بیشتر از صفر به تتر باشد، با حداکثر ۲ رقم اعشار، یا خالی بماند.']], $this->refusedSettings('extras', ['extra_traffic_price' => '0.025']), 'at most its decimals');
        $service = $this->subscription($this->ali, $this->toman, $this->server, 'ali_1');
        $extras = $this->service(CustomerExtras::class);

        $traffic = $extras->offer($service, ExtraKind::Traffic) ?? self::fail('sold');
        self::assertSame(['3003.00', [['quantity' => 10, 'price' => '24024.00'], ['quantity' => 50, 'price' => '150150.00']]], [$traffic->unitPrice(), $traffic->choices()], "a unit's Toman to whole Toman — never the owner's thousand, a plan's —, times the amount; an amount's own price whole");
        self::assertSame('21021.00', $extras->quote($service, ExtraKind::Traffic, 7), 'what the unit shown times the amount says: the website works the price out so');

        $this->off();

        self::assertNull($extras->offer($service, ExtraKind::Traffic), 'nothing offered');
        self::assertSame(['status' => [self::PAUSED]], $this->refusedWith(static fn() => $extras->quote($service, ExtraKind::Traffic, 7)), "in the customer's words, as a service that cannot take one is");
        self::assertSame(['قیمت به دلار آمریکا است و نرخ آن الان قابل استفاده نیست؛ تا نرخ آن در «نرخ ارز» آماده نشود فروخته نمی‌شود. این ارز در «نرخ ارز» روشن نیست.'], $this->refusedSettings('extras', ['extras_currency' => 'USD'])['extras_currency'] ?? null, 'a change to a currency not usable refused');
        $this->botSettings('extras', ['extra_time_price' => '0.02']);
        self::assertSame('USDT', $this->settings()['extras_currency'], 'its own not usable now: the rest still saved');
    }

    public function testTheBuildersTiersInACurrencySellAtItsRateAndNotAtAllWhileItIsNotUsable(): void
    {
        $this->manual('100001');
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03'], ['from' => 50, 'price' => '0.02']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $custom = $this->service(CustomServices::class);

        self::assertTrue($custom->offered());
        self::assertSame([['from' => 1, 'price' => '3001.00'], ['from' => 50, 'price' => '2001.00']], $custom->tiers(CustomQuantity::Traffic)->tiers, "each unit's Toman, to whole Toman");
        $quote = $custom->quote(60, 30);
        self::assertSame(['120002.00', '60000.00', '180002.00'], [$quote->traffic, $quote->time, $quote->total()], '1.80 Tether (180,001.8) to whole Toman once; the gigabytes\' line (120,001.2) up, the days\' what is left');
        self::assertSame(['1.20', '0.60'], [$custom->exact(CustomQuantity::Traffic, 60), $custom->exact(CustomQuantity::Days, 30)]);
        self::assertSame(['custom_traffic_tiers' => ['قیمت پله از ۵۰ گیگابایت باید مبلغی بیشتر از صفر به تتر باشد، با حداکثر ۲ رقم اعشار.']], $this->refusedSettings('custom_services', ['custom_traffic_tiers' => [['from' => 1, 'price' => '0.03'], ['from' => 50, 'price' => '0.025']]]));

        $this->off();

        self::assertFalse($custom->offered(), 'not offered');
        self::assertSame([], $custom->tiers(CustomQuantity::Traffic)->tiers);
        self::assertSame(['status' => [self::PAUSED]], $this->refusedWith(static fn() => $custom->quote(60, 30)));
    }

    public function testEveryBotDoorAStaleButtonReachesAnswersInItsOwnWordsNothingFailingNothingOrdered(): void
    {
        $logs = $this->logs();
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $own = $this->subscription($this->ali, $this->tether, $this->server, 'ali_1');
        FakeProvider::mirror($own);
        $claimed = $this->claimedSubscription($this->ali, $this->server, 'ali_2');
        $this->wallet($this->ali, '1000000');
        $wallet = $this->walletMethod();
        $this->off();

        foreach ([
            "a plan's server" => PurchaseHandler::serverCallback($this->tether->id, $this->server->id),
            'its renewal' => RenewalHandler::checkoutCallback($own->id),
            'its renewal paid' => RenewalHandler::payCallback($own->id, 0, $wallet->id),
            'extra traffic paid' => CallbackData::build(ExtrasHandler::checkoutCallback($own->id, ExtraKind::Traffic, 10), $wallet->id),
            'a built service' => CustomServiceHandler::checkoutCallback(10, 30, $this->server->id),
            'a built renewal' => CustomServiceHandler::renewalCheckoutCallback($claimed->id, 0, 10, 30),
        ] as $door => $data) {
            $this->send($this->tap($data));
            self::assertStringEndsWith(self::PAUSED, $this->popup() ?? $this->lastSaid(), "{$door}: in its currency's words");
            self::assertFalse($logs->hasErrorThatContains('failed'), "{$door}: no update failed");
        }
        self::assertSame([0, '1000000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing charged');

        $this->send($this->tap(PurchaseHandler::planCallback($this->tether->id)));
        self::assertStringContainsString(self::PAUSED, (string) $this->said()[0], 'its details say why');
        self::assertNotContains(PurchaseHandler::serverCallback($this->tether->id, $this->server->id), $this->callbacks(0), 'and offer no server');
    }

    public function testAPlanNotYetWorkedOutAtTheRateNowIsNotSoldUntilItIs(): void
    {
        $own = $this->subscription($this->ali, $this->tether, $this->server, 'ali_1', ['auto_renew' => true, 'expires_at' => now()->addDay()]);
        FakeProvider::mirror($own);
        $this->wallet($this->ali, '500000');
        $selector = $this->service(ServerSelector::class);
        Plan::query()->whereKey($this->tether->id)->toBase()->update(['priced_rate' => '99000']);
        $tether = Plan::query()->findOrFail($this->tether->id);

        self::assertSame([$this->toman->id], $this->listed(), 'priced at another rate: not offered');
        self::assertStringContainsString('هنوز با نرخ تازه تتر حساب نشده است', (string) $selector->judge(new Collection([$tether]))[$tether->id]);
        try {
            $selector->resolve($tether, $this->server->id);
            self::fail('a sale of it refused');
        } catch (NoServerAvailableException $refused) {
            self::assertSame(self::PAUSED, $refused->getMessage());
        }
        self::assertNull($this->service(CustomerRenewal::class)->planFor($own->refresh()), 'nor renewed on it');
        self::assertFalse($this->service(AutoRenewal::class)->renews($own, $this->walletMethod()));
        Plan::query()->whereKey($this->tether->id)->toBase()->update(['priced_step' => 100, 'priced_rate' => '100000']);
        self::assertSame([$this->toman->id], $this->listed(), 'nor at another step');

        $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '100000', 1000);

        self::assertSame([$this->tether->id, $this->toman->id], $this->listed(), 'worked out at the rate now: on sale');
    }

    public function testAPlanWhoseTomanCannotBeWorkedOutAtAUsableRateAsksForSupportAndTellsTheOwnerWhy(): void
    {
        $selector = $this->service(ServerSelector::class);
        $huge = $this->plan(['name' => 'گران', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '20000000.00', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '99000', 'priced_step' => 1000], $this->server);
        $unreadable = $this->plan(['name' => 'خراب', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.2e1', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '99000', 'priced_step' => 1000], $this->server);
        $waiting = $this->plan(['name' => 'منتظر', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '118800.00', 'priced_rate' => '99000', 'priced_step' => 1000], $this->server);
        $support = 'قیمت این پلن الان در دسترس نیست؛ به پشتیبانی پیام بدهید.';
        $refused = static function (Plan $plan) use ($selector): string {
            try {
                $selector->resolve($plan, (int) $plan->servers()->value('server_id'));
            } catch (NoServerAvailableException $e) {
                return $e->getMessage();
            }

            return '';
        };

        self::assertSame([$support, $support, self::PAUSED], [$refused($huge), $refused($unreadable), $refused($waiting)], 'no rate to wait for: support; one only not yet worked out: a while later');
        $reasons = $selector->judge(new Collection([$huge, $unreadable]));
        self::assertStringContainsString('بیشتر از بیشترین قیمت مجاز', (string) $reasons[$huge->id], 'the owner: lower it');
        self::assertSame('قیمت‌های این پلن به تتر خوانده نشد؛ آن‌ها را در فرم پلن دوباره بنویسید.', $reasons[$unreadable->id], 'the owner: write them again');

        $this->send($this->tap(PurchaseHandler::serverCallback($huge->id, $this->server->id)));
        self::assertSame([$support], $this->said(), 'the bot says so too');
    }

    public function testTheAutoRenewSwitchOfAServiceItsPlansCurrencyStopsSaysWhy(): void
    {
        $own = $this->subscription($this->ali, $this->tether, $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]);
        $this->wallet($this->ali, '500000');
        $this->service(AutoRenewal::class)->set($own, true);
        $this->service(AutoRenewal::class)->set($own, false);
        $this->off();

        try {
            $this->service(AutoRenewal::class)->set($own, true);
            self::fail('refused');
        } catch (AutoRenewUnavailableException $refused) {
            self::assertSame(['auto_renew' => [self::PAUSED]], $refused->errors(), "its currency's words, on its field");
        }
        self::assertFalse($own->refresh()->auto_renew);
    }

    public function testAPriceOfAListPastTheMostInTomanIsRefusedAtItsSaveAndNeverOrderedOnceTheRateRises(): void
    {
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '1000']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '1000', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $past = 'قیمت هر گیگابایت به نرخ الان ۱۰۰٬۰۰۱٬۰۰۰ تومان می‌شود؛ هر قیمت این فهرست حداکثر ۱۰۰٬۰۰۰٬۰۰۰ تومان می‌تواند باشد.';
        self::assertSame(['extra_traffic_price' => [$past]], $this->refusedSettings('extras', ['extra_traffic_price' => '1000.01']), '100,000,000 Toman at most');
        self::assertSame(['custom_traffic_tiers'], array_keys($this->refusedSettings('custom_services', ['custom_traffic_tiers' => [['from' => 1, 'price' => '1000.01']]])));
        $service = $this->subscription($this->ali, $this->toman, $this->server, 'ali_1');
        self::assertSame('1000000000.00', $this->service(CustomerExtras::class)->quote($service, ExtraKind::Traffic, 10));

        $this->manual('100100');

        self::assertNull($this->service(CustomerExtras::class)->offer($service, ExtraKind::Traffic), 'its unit is past the most now: not offered');
        foreach ([fn() => $this->service(CustomerExtras::class)->quote($service, ExtraKind::Traffic, 10), fn() => $this->service(CustomServices::class)->quote(10, 30)] as $quote) {
            self::assertSame(['status'], array_keys($this->refusedWith($quote)), 'unavailable, never ordered');
        }
    }

    public function testAChangeOfAListsCurrencyThatSendsItsPricesAsTheyWereIsRefused(): void
    {
        $this->extrasOnSale();
        // Tiers small enough in Tether to stay under the most a price may be: only their being the same refuses them.
        $this->customServicesOn([$this->server], ['custom_traffic_tiers' => [['from' => 1, 'price' => '300']], 'custom_days_tiers' => [['from' => 1, 'price' => '200']]]);

        self::assertSame(['extra_traffic_price', 'extra_traffic_options', 'extra_time_price', 'extra_time_options'], array_keys($this->refusedSettings('extras', ['extras_currency' => 'USDT'])), 'its Toman would be read as Tether');
        self::assertSame(['ارز قیمت از تومان به تتر عوض شده است ولی قیمت هر گیگابایت همان عدد قبلی است؛ قیمت‌ها را به تتر بنویسید.'], $this->refusedSettings('extras', ['extras_currency' => 'USDT'])['extra_traffic_price']);
        self::assertSame([
            'custom_traffic_tiers' => ['ارز قیمت از تومان به تتر عوض شده است ولی قیمت ۱ گیگابایت همان عدد قبلی است؛ قیمت‌ها را به تتر بنویسید.'],
            'custom_days_tiers' => ['ارز قیمت از تومان به تتر عوض شده است ولی قیمت ۱ روز همان عدد قبلی است؛ قیمت‌ها را به تتر بنویسید.'],
        ], $this->refusedSettings('custom_services', ['custom_currency' => 'USDT']));
        $this->botSettings('custom_services', ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        self::assertSame('USDT', $this->settings()['custom_currency'], 'written again in Tether: saved');

        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.02', 'extra_traffic_options' => [['quantity' => 10, 'price' => '0.18']], 'extra_time_price' => '0.01', 'extra_time_options' => [['quantity' => 30, 'price' => '0.25']]]);
        self::assertSame('USDT', $this->settings()['extras_currency'], 'written again in Tether: saved');
        $this->botSettings('extras', ['extra_time_price' => '0.02']);
        self::assertSame('0.02', $this->settings()['extra_time_price'], 'a price changed in the same currency: as ever');
    }

    public function testTheBotsPlanEditorAsksAndReadsAForeignPlansPricesInItsCurrency(): void
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();

        $this->tapAs(Nav::to('ple', 'edit', $this->tether->id));
        $this->tapAs(Nav::to('ple', 'f', 'price'));
        self::assertStringContainsString('قیمت (تتر)', $this->said()[0], 'asked in its currency');
        self::assertStringContainsString('<code>1.20</code>', $this->said()[0], 'the price it has, as written: in Latin, to copy back');
        $this->sayAs('۱۲۰ هزار تومان');
        self::assertStringContainsString('مبلغ را به تتر بنویسید، حداکثر با ۲ رقم اعشار', implode("\n", $this->said()), 'never read as Toman');
        $this->sayAs('۱٫۳۵');
        $this->tapAs(Nav::to('ple', 'save'));

        $plan = Plan::query()->findOrFail($this->tether->id);
        self::assertSame([Currency::USDT, '1.35', '135000.00'], [$plan->currency(), $plan->basePrices()['price'] ?? null, (string) $plan->price]);
    }

    /** Tether priced by hand at `$rate` Toman, rounded up to the thousand. */
    private function manual(string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]], 'rounding_step' => 1000]);
    }

    /** Tether switched off in «نرخ ارز». */
    private function off(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);
    }

    /** @return list<int> The plans customers browse now, by id */
    private function listed(): array
    {
        $ids = [];
        foreach ($this->service(PlanCategoryService::class)->catalogue()['groups'] as $group) {
            array_push($ids, ...$group['plans']->modelKeys());
        }

        return $ids;
    }

    /**
     * The bot settings group's save refused, by field.
     *
     * @param array<string, mixed> $values
     * @return array<string, list<string>>
     */
    private function refusedSettings(string $group, array $values): array
    {
        return $this->refusedWith(fn() => $this->botSettings($group, $values));
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return $this->service(BotSettingsScreen::class)->present();
    }
}
