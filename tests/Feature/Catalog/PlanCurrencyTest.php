<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Telegram\Admin\Sections\Catalog\PlanDraft;
use Tests\HttpTestCase;

/**
 * A plan priced in a currency («ارز قیمت»): its prices kept as typed in it, its Toman what they come to at the pricing
 * rate rounded up to the owner's step, the rate and step stamped; special prices below the price after rounding too;
 * fixed prices in other currencies; refused while the currency is not usable unless its prices stay as they were; the
 * plans list and the bot's plan draft; a change of several plans' prices.
 */
final class PlanCurrencyTest extends HttpTestCase
{
    private Server $berlin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->berlin = $this->panelServer('Berlin', ['serves_subscriptions' => true]);
        $this->inbound($this->berlin, '1');
        $this->manual('100000');
    }

    public function testAPlanInACurrencyKeepsItsPricesAsTypedAndItsTomanAtThePricingRateRoundedUp(): void
    {
        foreach (['5.255', '۵٫۲۵۱', '-5', 'پنج', '1,5'] as $price) {
            $response = $this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => $price, 'first_purchase_price' => '', 'agent_price' => '']));
            self::assertSame(['price' => ['قیمت را به تتر وارد کنید، حداکثر با ۲ رقم اعشار؛ برای پلن رایگان 0 بگذارید.']], $this->decode($response)['errors'], $price);
        }

        $saved = $this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25', 'first_purchase_price' => '4.99', 'agent_price' => '5']));
        self::assertSame(201, $saved->getStatusCode(), (string) $saved->getBody());
        $row = $this->decode($saved)['plan'];
        self::assertSame(['USDT', ['price' => '5.25', 'first_purchase_price' => '4.99', 'agent_price' => '5.00', 'gb_price' => null], '100000'], [$row['price_currency'], $row['base_prices'], $row['priced_rate']]);
        self::assertSame(['525000.00', '499000.00', '500000.00'], [$row['price'], $row['first_purchase_price'], $row['agent_price']], 'each up to the thousand');
        self::assertStringContainsString('"fixed_prices":{}', (string) $saved->getBody(), 'none: an empty object');
        self::assertSame(1000, Plan::query()->findOrFail($row['id'])->priced_step, 'the step stamped with the rate');

        $toman = $this->decode($this->postJson('/api/admin/plans', $this->input()))['plan'];
        self::assertSame(['IRT', null, null, '120000.00'], [$toman['price_currency'], $toman['base_prices'], $toman['priced_rate'], $toman['price']], 'a Toman plan as ever');
    }

    public function testASpecialPriceBelowThePriceUntilItIsRoundedIsRefused(): void
    {
        $this->manual('100000', step: 10000);

        $errors = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5', 'first_purchase_price' => '4.95', 'agent_price' => '4.90'])))['errors'];

        self::assertSame(['first_purchase_price' => ['قیمت خرید اول بعد از گرد شدن به تومان، دیگر کمتر از قیمت پلن نمی‌ماند؛ آن را کمتر کنید یا خالی بگذارید.']], $errors, '495,000 is 500,000 rounded up to ten thousand; 490,000 stays below');
        $free = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5', 'first_purchase_price' => '0'])))['plan'];
        self::assertSame(['0.00', '0.00'], [$free['base_prices']['first_purchase_price'], $free['first_purchase_price']], 'free stays free');
        self::assertSame(['قیمت نماینده باید کمتر از قیمت پلن باشد.'], $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5', 'agent_price' => '5.00'])))['errors']['agent_price'], 'not below as typed');
    }

    public function testASaveOverARepricedRowLeavesItsTomanAndTheRateTheyWereWorkedOutAtTogether(): void
    {
        $id = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25'])))['plan']['id'];
        $read = Plan::query()->findOrFail($id);
        // Another process prices it at a newer rate after this one read the plan and the rates.
        Plan::query()->whereKey($id)->toBase()->update(['price' => '578000.00', 'priced_rate' => '110000']);

        $this->service(PlanService::class)->update($read, $this->input(['price_currency' => 'USDT', 'price' => '6']));

        $kept = Plan::query()->findOrFail($id);
        self::assertSame(['600000.00', '100000'], [$kept->price, $kept->priced_rate], 'never the Toman of one rate stamped with another');
    }

    public function testACurrencyNotUsableRefusesANewPlanOrNewPricesButLetsAPlanSaveItsPricesAsTheyWere(): void
    {
        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25'])))['plan'];
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        $refused = $this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'دوماهه', 'price_currency' => 'USDT', 'price' => '5.25'])));
        self::assertSame(['price_currency'], array_keys($refused['errors']));
        self::assertStringContainsString('این ارز در «نرخ ارز» روشن نیست.', $refused['errors']['price_currency'][0], "the rate's own reason");

        $listed = $this->decode($this->get('/api/admin/plans'))['plans'][0];
        self::assertStringContainsString('این ارز در «نرخ ارز» روشن نیست.', (string) $listed['unsellable_reason'], 'the plans list says why it is not offered');

        $renamed = $this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['name' => 'یک‌ماهه ویژه', 'price_currency' => 'USDT', 'price' => '5.25']));
        self::assertSame(200, $renamed->getStatusCode(), (string) $renamed->getBody());
        self::assertSame(['525000.00', '100000'], [$this->decode($renamed)['plan']['price'], $this->decode($renamed)['plan']['priced_rate']], 'its prices as they were: its Toman kept');
        self::assertSame(['price_currency'], array_keys($this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USDT', 'price' => '6'])))['errors']), 'new prices come to no Toman');
        self::assertSame(['price_currency'], array_keys($this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USD', 'price' => '5.30'])))['errors']), 'nor another currency switched off');
        self::assertSame('IRT', $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'IRT', 'price' => '130000'])))['plan']['price_currency'], 'back to Toman always');
    }

    public function testFixedPricesAreOtherCurrenciesAboveZeroAtTheirDecimalsAndKeptEvenWhileNotUsable(): void
    {
        $errors = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5', 'fixed_prices' => ['IRT' => '1', 'USDT' => '5', 'BTC' => '0.123456789', 'XYZ' => '1', 'USD' => '0']])))['errors'];
        self::assertSame(['fixed_prices.IRT', 'fixed_prices.USDT', 'fixed_prices.BTC', 'fixed_prices.XYZ', 'fixed_prices.USD'], array_keys($errors));
        self::assertSame(['fixed_prices'], array_keys($this->refusedWith(fn() => $this->service(PlanService::class)->create($this->input(['fixed_prices' => ['5.00']])))), 'a list is no map of currencies');

        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['fixed_prices' => ['USD' => '5.5', 'BTC' => '', 'ETH' => '0.002']])))['plan'];
        self::assertSame(['USD' => '5.50', 'ETH' => '0.00200000'], $plan['fixed_prices'], 'the dollar not switched on is kept: it is passed by while so; a blank one is none');
        self::assertSame(['USD' => '5.50', 'ETH' => '0.00200000'], $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['name' => 'یک‌ماهه ویژه'])))['plan']['fixed_prices'], 'left out: kept');
        self::assertSame(['fixed_prices.USD', 'price_currency'], array_keys($this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USD', 'price' => '5'])))['errors']), "the plan's own currency can be no fixed price of it (nor priced in while switched off)");
        self::assertStringContainsString('"fixed_prices":{}', (string) $this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['fixed_prices' => null]))->getBody(), 'null: none');
    }

    public function testAChangeOfCurrencyAsksForTheSpecialAndExtrasPricesAgainInIt(): void
    {
        $extras = ['traffic_price' => '5000', 'traffic_options' => [], 'traffic_min' => 1, 'traffic_max' => 50, 'time_price' => '', 'time_options' => [], 'time_min' => 1, 'time_max' => 30];
        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['first_purchase_price' => '90000', 'extras' => $extras])))['plan'];

        $errors = $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USDT', 'price' => '5'])))['errors'];
        self::assertSame(['extras', 'first_purchase_price'], array_keys($errors), 'its Toman would be read as Tether');

        $moved = $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USDT', 'price' => '5', 'first_purchase_price' => '4.5', 'extras' => ['traffic_price' => '0.05'] + $extras])))['plan'];
        self::assertSame(['500000.00', '450000.00', '0.05'], [$moved['price'], $moved['first_purchase_price'], $moved['extras']['traffic_price']], 'its own extras in its currency');
        self::assertSame(['extras.traffic_price'], array_keys($this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USDT', 'price' => '5', 'extras' => ['traffic_price' => '0.055'] + $extras])))['errors']), 'at most its decimals');
    }

    public function testASaveOfAForeignPlanThatNamesNoCurrencyIsAFormOutOfDateNeverItsTomanReadInIt(): void
    {
        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25'])))['plan'];

        // As the panel's form made before currencies saves it: the Toman it lists, rounded, and no currency.
        $refused = $this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['name' => 'یک‌ماهه ویژه', 'price' => '525000']));

        self::assertSame(['price_currency' => [sprintf(PlanService::OUT_OF_DATE, 'تتر')]], $this->decode($refused)['errors']);
        self::assertSame(['525000.00', ['price' => '5.25', 'first_purchase_price' => null, 'agent_price' => null, 'gb_price' => null]], [(string) Plan::query()->findOrFail($plan['id'])->price, Plan::query()->findOrFail($plan['id'])->base_prices], 'nothing saved');
        $toman = $this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'تومانی'])))['plan'];
        self::assertSame(200, $this->putJson("/api/admin/plans/{$toman['id']}", $this->input(['name' => 'تومانی ویژه', 'price' => '130000']))->getStatusCode(), 'a Toman plan saves without it as ever');
    }

    public function testAPlanWhosePricesAsWrittenCannotBeReadIsNeverSavedAtItsTomanSentBack(): void
    {
        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25', 'agent_price' => '5'])))['plan'];
        Plan::query()->whereKey($plan['id'])->toBase()->update(['base_prices' => json_encode(['price' => '5.2e1', 'first_purchase_price' => null, 'agent_price' => null])]);

        // As a form that found no prices written in Tether sends what the plan lists: its Toman.
        $errors = $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USDT', 'price' => '525000', 'agent_price' => '500000'])))['errors'];

        self::assertSame(['price' => [sprintf(PlanService::TOMAN_SENT_BACK, 'قیمت', 'تتر')], 'agent_price' => [sprintf(PlanService::TOMAN_SENT_BACK, 'قیمت نماینده', 'تتر')]], $errors);
        self::assertSame('5.30', $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USDT', 'price' => '5.30'])))['plan']['base_prices']['price'], 'written again in Tether: saved');
        Plan::query()->whereKey($plan['id'])->toBase()->update(['base_prices' => null]);
        $toman = $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'IRT', 'price' => '530000'])))['plan'];
        self::assertSame(['IRT', '530000.00'], [$toman['price_currency'], $toman['price']], 'back to Toman at its Toman: as ever');
    }

    public function testTheWebsitesAutoRenewSwitchSaysWhyItsPlansCurrencyStopsIt(): void
    {
        $this->telegram();
        $website = $this->website();
        $customer = $this->customer(['username' => 'ali']);
        $server = $this->sellingServer('Paris');
        $plan = $this->plan(['price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.25', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '525000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $server);
        $service = $this->subscription($customer, $plan, $server, 'ali_1', ['expires_at' => now()->addDays(10)]);
        $this->bearer($this->customerSession($customer));
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        $this->assertRefusedUnder('auto_renew', 'قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.', $this->patchJson($this->storeApi($website, "/subscriptions/{$service->id}"), ['auto_renew' => true]));
    }

    public function testAChangeOfCurrencyThatSendsAPriceAsItWasKeptIsRefused(): void
    {
        $extras = ['traffic_price' => '5000', 'traffic_options' => [['quantity' => 10, 'price' => '45000']], 'traffic_min' => 1, 'traffic_max' => 50, 'time_price' => '', 'time_options' => [], 'time_min' => 1, 'time_max' => 30];
        $plan = $this->decode($this->postJson('/api/admin/plans', $this->input(['agent_price' => '100000', 'extras' => $extras])))['plan'];
        $tether = static fn(array $changes): array => $changes + ['price_currency' => 'USDT', 'price' => '1.20', 'agent_price' => '1.00', 'extras' => ['traffic_price' => '0.05', 'traffic_options' => [['quantity' => 10, 'price' => '0.45']]] + $extras];

        $errors = $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input($tether(['price' => '120000', 'agent_price' => '100000', 'extras' => $extras]))))['errors'];
        self::assertSame(['price', 'extras.traffic_price', 'extras.traffic_options', 'agent_price'], array_keys($errors), 'its Toman sent again as Tether: 120,000 Tether');
        self::assertSame(['ارز قیمت از تومان به تتر عوض شده است ولی قیمت همان عدد قبلی است؛ قیمت‌ها را به تتر بنویسید.'], $errors['price']);
        self::assertSame(['extras.traffic_options'], array_keys($this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input($tether(['extras' => ['traffic_options' => [['quantity' => 10, 'price' => '45000']]] + $tether([])['extras']]))))['errors']), 'an amount\'s own price too');

        $moved = $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input($tether([]))))['plan'];
        self::assertSame(['USDT', '120000.00'], [$moved['price_currency'], $moved['price']], 'written again in Tether');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '98000']]]);
        self::assertSame(['price', 'extras.traffic_price', 'extras.traffic_options', 'agent_price'], array_keys($this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USD'] + $tether([]))))['errors']), 'Tether to dollars as written: the same number, another currency');
        self::assertSame('USD', $this->decode($this->putJson("/api/admin/plans/{$plan['id']}", $this->input(['price_currency' => 'USD', 'price' => '1.22', 'agent_price' => '1.02', 'extras' => ['traffic_price' => '0.06', 'traffic_options' => [['quantity' => 10, 'price' => '0.46']]] + $extras])))['plan']['price_currency']);
        $free = $this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'رایگان', 'price' => '0'])))['plan'];
        self::assertSame(200, $this->putJson("/api/admin/plans/{$free['id']}", $this->input(['name' => 'رایگان', 'price_currency' => 'USDT', 'price' => '0']))->getStatusCode(), 'free stays free in any currency');
    }

    public function testAStaffOrderOfAPlanItsCurrencyStopsIsMadeAtTheStaffsOwnPrice(): void
    {
        $this->telegram();
        $customer = $this->customer(['username' => 'ali']);
        $server = $this->sellingServer('Paris');
        $plan = $this->plan(['price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.25', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '525000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $server);
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        foreach (['free' => [], 'outside' => ['amount' => '400000']] as $payment => $amount) {
            $made = $this->send('POST', "/api/admin/users/{$customer->id}/orders", ['plan_id' => $plan->id, 'server_id' => $server->id, 'payment' => $payment] + $amount, ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => "key-{$payment}"]);
            self::assertLessThan(300, $made->getStatusCode(), (string) $made->getBody());
        }

        self::assertSame([['0.00', OrderStatus::Fulfilled], ['400000.00', OrderStatus::Fulfilled]], Order::query()->orderBy('id')->get()->map(static fn(Order $order): array => [$order->amount, $order->status])->all(), 'delivered, at what support said: never the plan\'s 525,000');
    }

    public function testAChangeOfSeveralPlansPricesTakesAPercentOffWhatIsWrittenAndRefusesTomanOnAForeignPlan(): void
    {
        $tether = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25', 'agent_price' => '4.80', 'fixed_prices' => ['USD' => '5.00']])))['plan'];
        $toman = $this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'تومانی'])))['plan'];
        $change = ['plan_ids' => [$tether['id'], $toman['id']], 'direction' => 'increase', 'mode' => 'percent', 'value' => '10', 'round_to' => 1000, 'prices' => ['price', 'agent_price']];

        $preview = $this->decode($this->postJson('/api/admin/plans/prices/preview', $change))['changes'];
        self::assertSame(['price' => '578000.00', 'first_purchase_price' => null, 'agent_price' => '528000.00', 'gb_price' => null], $preview[0]['after'], '5.775 to 5.78 Tether, 5.28 — then in Toman');
        self::assertSame('132000.00', $preview[1]['after']['price'], 'Toman to its step');

        $this->postJson('/api/admin/plans/prices', $change + ['previewed' => array_map(static fn(array $row): array => ['id' => $row['id'], 'before' => $row['before']], $preview)]);
        $kept = Plan::query()->findOrFail($tether['id']);
        self::assertSame([['price' => '5.78', 'first_purchase_price' => null, 'agent_price' => '5.28', 'gb_price' => null], '578000.00', ['USD' => '5.00']], [$kept->base_prices, (string) $kept->price, $kept->fixed_prices], 'its fixed prices as they are');

        $cent = Plan::query()->findOrFail($this->decode($this->postJson('/api/admin/plans', $this->input(['name' => 'یک سنت', 'price_currency' => 'USDT', 'price' => '0.01'])))['plan']['id']);
        $nothing = $this->decode($this->postJson('/api/admin/plans/prices/preview', ['plan_ids' => [$cent->id], 'direction' => 'decrease', 'value' => '60', 'prices' => ['price']] + $change))['changes'][0];
        self::assertSame('قیمت با این تغییر به کمترین رقم تتر هم نمی‌رسد و صفر (رایگان) می‌شود؛ تغییر را کمتر کنید یا این پلن را از انتخاب بردارید.', $nothing['problem'], '0.004 Tether, to the nearest hundredth');

        $refused = $this->decode($this->postJson('/api/admin/plans/prices/preview', ['mode' => 'amount', 'value' => '10000'] + $change))['changes'];
        self::assertSame([sprintf(PlanService::FIXED_ON_FOREIGN, 'تتر'), null], [$refused[0]['problem'], $refused[1]['problem']]);
        self::assertSame(422, $this->postJson('/api/admin/plans/prices', ['mode' => 'amount', 'value' => '10000'] + $change)->getStatusCode(), 'all or none');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);
        self::assertStringContainsString('روشن نیست', (string) $this->decode($this->postJson('/api/admin/plans/prices/preview', $change))['changes'][0]['problem'], 'no Toman while its rate is not usable');
    }

    public function testTheWebsiteRefusesABuyOfItWhileItsRateIsNotUsableInTheCustomersWords(): void
    {
        $this->telegram();
        $website = $this->website();
        $customer = $this->customer(['username' => 'ali']);
        $this->wallet($customer, '1000000');
        $server = $this->sellingServer('Paris');
        $plan = $this->plan(['price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.25', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '525000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $server);
        $this->bearer($this->customerSession($customer));
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        $refused = $this->placeOrder($website, $plan, $server, $this->walletMethod());

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(['server_id' => ['قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.']], $this->decode($refused)['errors']);
        self::assertSame('1000000.00', $customer->balance(), 'nothing charged');
    }

    public function testTheBotsPlanDraftEditsAForeignPlanInItsCurrency(): void
    {
        $row = $this->decode($this->postJson('/api/admin/plans', $this->input(['price_currency' => 'USDT', 'price' => '5.25', 'agent_price' => '4.5', 'fixed_prices' => ['USD' => '5']])))['plan'];
        $draft = PlanDraft::of(json_decode((string) json_encode($row), true));

        self::assertSame(['5.25', null, '4.50', 'USDT', ['USD' => '5.00']], [$draft['price'], $draft['first_purchase_price'], $draft['agent_price'], $draft['price_currency'], $draft['fixed_prices']], 'never the Toman they come to');
        $request = PlanDraft::request($draft);
        self::assertSame(['USDT', ['USD' => '5.00'], '5.25'], [$request['price_currency'], $request['fixed_prices'], $request['price']]);
        $saved = $this->putJson("/api/admin/plans/{$row['id']}", $request);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(['525000.00', '5.25'], [$this->decode($saved)['plan']['price'], $this->decode($saved)['plan']['base_prices']['price']], 'saved as it was');
        $old = PlanDraft::request(array_diff_key($draft, ['price_currency' => true, 'fixed_prices' => true, 'updated_at' => true]) + ['price' => '525000']);
        self::assertArrayNotHasKey('price_currency', $old, 'a draft begun before currencies sends none');
        self::assertArrayNotHasKey('updated_at', $old, 'nor when its plan was opened: it is held to no copy');
        self::assertSame(['price_currency'], array_keys($this->decode($this->putJson("/api/admin/plans/{$row['id']}", $old))['errors']), 'its Toman never read in Tether: refused');
        self::assertSame(['IRT', []], [PlanDraft::fresh()['price_currency'], PlanDraft::fresh()['fixed_prices']], 'a new plan\'s draft names Toman');
    }

    /**
     * Tether priced by hand at `$rate` Toman, rounded up to `$step`.
     */
    private function manual(string $rate, int $step = 1000): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]], 'rounding_step' => $step]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'یک‌ماهه', 'price' => '120000', 'duration_days' => '30', 'traffic_gb' => '30', 'ip_limit' => '2', 'is_active' => true,
            'servers' => [['server_id' => $this->berlin->id, 'all_inbounds' => true]],
        ];
    }
}
