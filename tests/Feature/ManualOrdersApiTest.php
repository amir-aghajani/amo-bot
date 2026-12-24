<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\IdempotencyKey;
use App\Modules\Accounts\Http\RecentSignInMiddleware;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Discounts\Services\Loyalty;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientNameRule;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Rewards\DTO\GiftAsk;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\OrderGifts;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ClientNaming;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * «افزودن سفارش» on a customer's page (POST /users/{id}/orders): support makes an order for its customer by hand — a
 * plan, or a service of its own numbers — paid at once as support picks (free, from the wallet, or outside the shop) and
 * delivered, the customer told and the report group's «خریدها» saying who made it. Each way of paying counts as it says:
 * a gift no purchase, the wallet's a purchase without takings (whatever the wallet's least and most amount, which hold a
 * customer's own checkout), an outside payment the shop's takings. Its key answers a
 * retry with the same order; an agent makes one in their shop out of their traffic (given back when the delivery fails),
 * never while its selling is suspended — the owner neither — nor on what the owner keeps from it; the website's admins
 * need the grant, a recent sign-in, and never make one for themselves. The report group never reads the owner's login.
 */
final class ManualOrdersApiTest extends HttpTestCase
{
    use GiftRows;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-14 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->ali = $this->customer(['username' => 'ali_r']);
    }

    public function testAFreeOrderIsAGiftDeliveredAtOnceAndToldToTheCustomer(): void
    {
        $this->loginAsAdmin();
        $this->reportGroup();

        $response = $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'free', 'note' => 'جبران قطعی']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        ['order' => $order, 'subscription' => $service] = $this->decode($response);
        self::assertSame(['fulfilled', '0.00', 'gift'], [$order['status'], $order['amount'], $order['pricing']]);
        self::assertSame(['by' => 'root', 'by_name' => null, 'payment' => 'free', 'note' => 'جبران قطعی'], $order['manual'], "the owner's login, by no name");
        self::assertSame([$this->plan->id, 'ali_r_1', 30 * Traffic::GIGABYTE], [$service['plan']['id'], $service['name'], $service['traffic']['limit']]);
        self::assertSame('0.00', $this->ali->balance(), 'nothing taken');
        self::assertFalse(Order::boughtBy($this->ali->id)->exists(), 'a gift is no purchase of theirs');
        self::assertSame(0.0, (float) Payment::moneyIn()->sum('amount'), 'no takings');
        self::assertCount(1, $this->telegram()->sentTo(self::TELEGRAM_ID), 'the customer is told, as of any delivered purchase');
        self::assertStringContainsString("🎧 ثبت دستی توسط پشتیبانی · رایگان\n📝 توضیح پشتیبانی: جبران قطعی", $this->purchaseReport());
        self::assertStringNotContainsString('root', $this->purchaseReport(), 'the group never reads the owner\'s login');
    }

    public function testAnOrderThatWouldEndPastTheLastDayTheShopKeepsIsRefusedBeforeAnythingIsMadeOrCharged(): void
    {
        // The plan's 30 days, 20 days before the TIMESTAMP columns' last moment (MySQL refuses a later one).
        Carbon::setTestNow(LocalTime::last()->subDays(20));
        $this->loginAsAdmin();
        $this->wallet($this->ali, '500000');

        foreach (['a plan' => ['plan_id' => $this->plan->id], 'its own numbers' => ['traffic_gb' => '10', 'days' => '21', 'devices' => '1']] as $case => $what) {
            $refused = $this->order($this->ali, $what + ['server_id' => $this->server->id, 'payment' => 'wallet', 'amount' => '120000']);
            self::assertSame([422, TermTooLongException::message()], [$refused->getStatusCode(), $this->decode($refused)['message']], $case);
        }
        self::assertSame([0, '500000.00', []], [Order::query()->count(), $this->ali->balance(), FakeProvider::$created]);
    }

    public function testAWalletOrderOfItsOwnNumbersChargesTheWalletAndIsAPurchaseWithoutTakings(): void
    {
        $this->loginAsAdmin();
        $sara = $this->wallet($this->referred(), '200000');

        $response = $this->order($sara, ['traffic_gb' => '۵۰', 'days' => 30, 'devices' => 2, 'server_id' => $this->server->id, 'client_name' => 'sara_vip', 'payment' => 'wallet', 'amount' => '150,000']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        ['order' => $order, 'subscription' => $service] = $this->decode($response);
        self::assertSame(['fulfilled', '150000.00', 'regular', null, 'سرویس دلخواه · ۵۰ گیگ · ۳۰ روز'], [$order['status'], $order['amount'], $order['pricing'], $order['plan'], $order['package_name']]);
        self::assertSame(['by' => 'root', 'by_name' => null, 'payment' => 'wallet', 'note' => null], $order['manual']);
        $row = Subscription::query()->findOrFail($service['id']);
        self::assertSame(['sara_vip', null, 50 * Traffic::GIGABYTE, 720, 2], [$row->remote_name, $row->plan_id, $row->traffic_limit_bytes, $row->duration_hours, $row->ip_limit]);
        self::assertSame('50000.00', $sara->balance());
        self::assertTrue(Order::boughtBy($sara->id)->exists(), 'a purchase of theirs');
        self::assertSame(0.0, (float) Payment::moneyIn()->sum('amount'), 'the wallet\'s money counted when it came in');
        self::assertFalse(ReferralCommission::query()->exists(), 'nor does it earn a commission');
    }

    public function testAnOutsidePaymentIsTheShopsTakingsAndEarnsTheReferrer(): void
    {
        $this->loginAsAdmin();
        $sara = $this->referred();

        $response = $this->order($sara, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'outside', 'amount' => 100000, 'note' => 'نقدی در دفتر']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        ['order' => $order] = $this->decode($response);
        self::assertSame(['fulfilled', '100000.00', 'outside', OutsideGateway::label(), 'root'], [$order['status'], $order['amount'], $order['payments'][0]['gateway'], $order['payments'][0]['method'], Payment::query()->value('reviewer')]);
        self::assertSame(['by' => 'root', 'by_name' => null, 'payment' => 'outside', 'note' => 'نقدی در دفتر'], $order['manual']);
        self::assertSame('0.00', $sara->balance(), 'the wallet untouched');
        self::assertSame(100000.0, (float) Payment::moneyIn()->sum('amount'), 'counted in the takings');
        self::assertSame('10000.00', ReferralCommission::query()->value('commission'), 'money in earns the referrer');
        self::assertTrue(Order::boughtBy($sara->id)->exists());
    }

    public function testAPaidOrderOfAPlanGetsTheShopsGiftsUnlessSupportLeavesThemOut(): void
    {
        $offer = $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Traffic, 'amount' => '10']], ['mode' => GiftMode::Choice]);
        $this->giftOfferRow('درصد', [['kind' => GiftKind::Wallet, 'amount' => '10', 'percent' => true]]);
        [, $traffic] = $offer->items->modelKeys();
        $paid = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'outside', 'amount' => '50000'];
        $made = function (array $body, ?string $key = null): array {
            $order = $this->service(ManualOrders::class)->make($this->ali, $this->panelActor(), $body, $key ?? bin2hex(random_bytes(8)));

            return [$order->id, $order->gifts()->get()->map(static fn(OrderGift $gift): string => $gift->line()?->words() ?? '')->all(), $order->subscription()->sole()->traffic_limit_bytes / Traffic::GIGABYTE];
        };

        self::assertSame([['۵ روز زمان اضافه', '۵٬۰۰۰ تومان شارژ کیف پول'], 30], array_slice($made($paid), 1), 'at what was paid outside the shop, the first of the choice');
        $picked = $made($paid + ['gift_picks' => [$traffic]], 'key-1');
        self::assertSame([['۱۰ گیگابایت حجم اضافه', '۵٬۰۰۰ تومان شارژ کیف پول'], 40], array_slice($picked, 1));
        self::assertSame($picked, $made($paid + ['gift_picks' => [$traffic]], 'key-1'), 'sent again with its key');
        try {
            $made($paid, 'key-1');
            self::fail('Its key with another gift.');
        } catch (KeyReusedException) {
        }
        self::assertSame([[], 30], array_slice($made($paid + ['with_gifts' => false]), 1));
        self::assertSame([[], 30], array_slice($made(['payment' => 'free'] + $paid), 1), 'a free one is a gift itself');

        $orders = Order::query()->count();
        foreach (['no list' => ['x', GiftAsk::NOT_PICKS], 'no ids' => [['x'], GiftAsk::NOT_PICKS], 'no gift of the shop' => [[99999], OrderGifts::NOT_OFFERED]] as $why => [$picks, $message]) {
            try {
                $made($paid + ['gift_picks' => $picks]);
                self::fail($why);
            } catch (ValidationException $e) {
                self::assertSame(['gift_picks' => $message], array_map(static fn(array|string $errors): string => is_array($errors) ? $errors[0] : $errors, $e->errors()), $why);
            }
        }
        self::assertSame($orders, Order::query()->count());

        // As the panel's dialog sends them.
        $this->loginAsAdmin();
        $sent = $this->order($this->ali, $paid + ['with_gifts' => true, 'gift_picks' => [$traffic]]);
        self::assertSame(['traffic', 'wallet'], array_column($this->decode($sent)['order']['gifts'] ?? [], 'kind'), (string) $sent->getBody());
        $without = $this->order($this->ali, $paid + ['with_gifts' => false], 'key-2');
        self::assertSame([201, []], [$without->getStatusCode(), $this->decode($without)['order']['gifts'] ?? null], (string) $without->getBody());
    }

    /** What its form shows is what the order gives: the customer, the panel and the amount all told, and nothing else made. */
    public function testTheGiftsOfAnOrderAreReadBeforeItAndHoldIt(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: false);
        $offer = $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000'], ['kind' => GiftKind::Devices, 'amount' => '1']], ['mode' => GiftMode::Choice]);
        $first = $this->giftOfferRow('خوش‌آمد', [['kind' => GiftKind::Days, 'amount' => '2']], ['first_purchase_only' => true]);
        [$days, $wallet] = $offer->items->modelKeys();
        $this->loginAsAdmin();
        $read = fn(array $query = []): array => $this->decode($this->get("/api/admin/users/{$this->ali->id}/orders/gifts?" . http_build_query($query + ['plan_id' => $this->plan->id, 'server_id' => $this->server->id])));
        $words = static fn(array $answer): array => array_map(static fn(array $deal): array => array_column($deal['gifts'], 'words'), $answer['gifts']);
        $paid = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'outside', 'amount' => '5000'];

        self::assertSame([['۵ روز زمان اضافه', '۲۰٬۰۰۰ تومان شارژ کیف پول'], ['۲ روز زمان اضافه']], $words($read()), 'at the plan\'s price; no device where none is limited');
        $shown = $read(['amount' => '5000', 'gift_picks' => (string) $wallet]);
        self::assertSame([['۵ روز زمان اضافه', '۵٬۰۰۰ تومان شارژ کیف پول'], ['۲ روز زمان اضافه']], $words($shown), 'credit never above what is paid');
        self::assertSame([[$days, 'days', false], [$wallet, 'wallet', true]], array_map(static fn(array $gift): array => [$gift['id'], $gift['kind'], $gift['picked']], $shown['gifts'][0]['gifts']));

        // An offer over since: nothing is made, and the gifts are read again.
        $first->update(['enabled' => false]);
        $late = $this->order($this->ali, $paid + ['gift_picks' => [$wallet], 'expected_gifts' => $shown['gifts_key']]);
        self::assertSame([409, ['expected_gifts'], 0], [$late->getStatusCode(), array_keys($this->decode($late)['errors']), Order::query()->count()], (string) $late->getBody());
        $made = $this->order($this->ali, $paid + ['gift_picks' => [$wallet], 'expected_gifts' => $read(['amount' => '5000'])['gifts_key']]);
        self::assertSame([201, ['۵٬۰۰۰ تومان شارژ کیف پول']], [$made->getStatusCode(), array_column($this->decode($made)['order']['gifts'], 'words')], (string) $made->getBody());

        $first->update(['enabled' => true]);
        self::assertCount(1, $read()['gifts'], 'no first purchase any more');
        foreach (['plan_id' => ['plan_id' => 999], 'server_id' => ['server_id' => 999], 'amount' => ['amount' => '1.5']] as $field => $query) {
            self::assertSame([$field], array_keys($read($query)['errors']), $field);
        }
    }

    public function testCashbackAndLoyaltyCountWhatWasPaidNeverAGift(): void
    {
        $this->loginAsAdmin();
        $this->cashbackOn();
        $this->cashbackRule(10);
        $this->wallet($this->ali, '100000');
        $base = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id];

        foreach ([['payment' => 'free'], ['payment' => 'wallet', 'amount' => 100000], ['payment' => 'outside', 'amount' => 50000]] as $paid) {
            self::assertSame(201, $this->order($this->ali, $base + $paid)->getStatusCode());
        }

        self::assertSame(['10000.00', '5000.00'], Cashback::query()->orderBy('id')->pluck('amount')->all(), 'the wallet\'s and the outside one\'s');
        self::assertSame('15000.00', $this->ali->balance(), 'the wallet spent, then given the cashback');
        self::assertSame('150000.00', $this->service(Loyalty::class)->spent($this->ali), 'spent towards a tier: what was paid');
    }

    /** Any one but a free one is a purchase: made before their order at the first-purchase price is paid, that one is no first. */
    public function testAnOrderPaidForTakesTheCustomersFirstPurchaseAndAFreeOneLeavesIt(): void
    {
        $this->loginAsAdmin();
        $plan = $this->plan(['name' => 'خوش‌آمد', 'price' => '150000.00', 'first_purchase_price' => '50000.00'], $this->server);
        $refused = [OrderStatus::Cancelled, FirstPurchaseUsedException::MESSAGE];
        foreach (['free' => [OrderStatus::Fulfilled, null], 'wallet' => $refused, 'outside' => $refused] as $payment => [$status, $notes]) {
            $buyer = $this->wallet($this->customer(['telegram_id' => 8000 + strlen($payment), 'username' => "buyer_{$payment}"]), '90000');
            $first = $this->service(OrderService::class)->openPurchase($buyer, $plan, $this->server);
            self::assertSame(['50000.00', OrderPricing::FirstPurchase], [$first->amount, $first->pricing], $payment);

            $made = $this->order($buyer, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => $payment] + ($payment === 'free' ? [] : ['amount' => 40000]));
            self::assertSame('fulfilled', $this->decode($made)['order']['status'], (string) $made->getBody());
            $this->service(PaymentService::class)->createForOrder($first, $this->walletMethod());

            self::assertSame([$status, $notes], [$first->refresh()->status, $first->notes], $payment);
        }
    }

    public function testServicesOfNoLimitAreMadeWithEveryNumberAtZero(): void
    {
        $this->loginAsAdmin();

        $response = $this->order($this->ali, ['traffic_gb' => 0, 'days' => 0, 'devices' => 0, 'server_id' => $this->server->id, 'payment' => 'free']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        ['order' => $order, 'subscription' => $service] = $this->decode($response);
        self::assertSame('سرویس دلخواه · حجم نامحدود · بدون پایان', $order['package_name']);
        $row = Subscription::query()->findOrFail($service['id']);
        self::assertSame([0, 0, 0], [$row->traffic_limit_bytes, $row->duration_hours, $row->ip_limit]);
    }

    public function testAShortWalletIsRefusedAndNothingIsMade(): void
    {
        $this->loginAsAdmin();
        $this->wallet($this->ali, '10000');

        $this->assertRefusedUnder('amount', sprintf(ManualOrders::WALLET_SHORT, Money::format('10000'), Money::format('140000')), $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'wallet', 'amount' => 150000]));

        self::assertFalse(Order::query()->exists());
        self::assertSame('10000.00', $this->ali->balance());
        self::assertSame([], FakeProvider::$created);
    }

    public function testTheWalletsLeastAndMostHoldTheCustomersCheckoutNotSupportsOrder(): void
    {
        $this->loginAsAdmin();
        $this->wallet($this->ali, '500000');
        $this->walletMethod()->forceFill(['min_amount' => '200000', 'max_amount' => '300000'])->save();

        foreach ([100000, 400000] as $amount) {
            $response = $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'wallet', 'amount' => $amount]);
            self::assertSame(201, $response->getStatusCode(), "{$amount}: " . $response->getBody());
        }

        self::assertSame('0.00', $this->ali->balance(), 'below its least and above its most, both from the wallet: support\'s order is deliberate');
    }

    public function testEachRefusalIsUnderItsField(): void
    {
        $this->loginAsAdmin();
        $elsewhere = $this->sellingServer('هلند');
        $this->subscription($this->ali, $this->plan, $this->server, 'taken_1');

        $form = $this->decode($this->order($this->ali, ['traffic_gb' => '10001', 'days' => 'سی', 'server_id' => 999999, 'payment' => 'wallet']))['errors'];
        self::assertSame(['amount', 'traffic_gb', 'days', 'devices', 'server_id'], array_keys($form), 'every refusal of the form at once');
        self::assertSame([sprintf(ManualOrders::NOT_GB, 10000)], $form['traffic_gb']);
        $this->assertRefusedUnder('payment', ManualOrders::NO_PAYMENT, $this->unchecked()->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'card']));
        $this->assertRefusedUnder('plan_id', ManualOrders::NO_PLAN, $this->order($this->ali, ['plan_id' => 999999, 'server_id' => $this->server->id, 'payment' => 'free']));
        $this->assertRefusedUnder('server_id', "سرور \u{200E}#{$elsewhere->id} برای پلن «{$this->plan->name}» در دسترس نیست.", $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $elsewhere->id, 'payment' => 'free']));
        $this->assertRefusedUnder('client_name', ClientNaming::NOT_A_NAME, $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'client_name' => 'ab', 'payment' => 'free']));
        $this->assertRefusedUnder('client_name', ClientNaming::TAKEN, $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'client_name' => 'taken_1', 'payment' => 'free']));
        $this->assertRefusedUnder('idempotency_key', IdempotencyKey::MISSING, $this->unchecked()->json('POST', "/api/admin/users/{$this->ali->id}/orders", ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'free']));
        self::assertSame(404, $this->send('POST', '/api/admin/users/999999/orders', ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'free'], ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => 'key-404'])->getStatusCode());
        $this->wallet($this->ali, '500000');
        $this->walletMethod()->forceFill(['enabled' => false])->save();
        $this->assertRefusedUnder('payment', ManualOrders::WALLET_OFF, $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'wallet', 'amount' => 1000]), message: 'no balance is spent while the wallet is off');
        self::assertFalse(Order::query()->exists(), 'nothing made');

        $gift = $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'free']);
        self::assertSame([201, 'fulfilled'], [$gift->getStatusCode(), $this->decode($gift)['order']['status']], 'a gift takes nothing of the wallet, on or off');
        self::assertSame('500000.00', $this->ali->balance());
    }

    public function testARetryWithItsKeyIsAnsweredByTheSameOrder(): void
    {
        $this->loginAsAdmin();
        $this->wallet($this->ali, '150000');
        $body = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'client_name' => 'ali_vip', 'payment' => 'wallet', 'amount' => 150000];

        $first = $this->order($this->ali, $body, 'key-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        // Made again: the wallet it emptied and the name it took refuse nothing — it is the same order.
        $again = $this->order($this->ali, $body, 'key-1');
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame($this->decode($first)['order']['id'], $this->decode($again)['order']['id']);
        self::assertSame(1, Order::query()->count());
        self::assertSame('0.00', $this->ali->balance(), 'charged once');
        self::assertCount(1, FakeProvider::$created, 'delivered once');

        // In an admin's words, not the customer's who orders on the website.
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->order($this->ali, ['payment' => 'wallet', 'amount' => 90000] + $body, 'key-1'));
        $this->assertRefusedUnder('idempotency_key', KeyReusedException::MESSAGE, $this->order($this->ali, ['payment' => 'outside'] + $body, 'key-1'));
    }

    public function testARetryOfAnOrderLeftUnpaidAsItsProcessDiedGoesOnToPayIt(): void
    {
        $this->loginAsAdmin();
        $this->wallet($this->ali, '150000');
        $body = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'client_name' => 'ali_vip', 'payment' => 'wallet', 'amount' => 150000];
        $deaths = 0;
        $this->db()->beforeExecuting(static function (string $query) use (&$deaths): void {
            if (preg_match('/^insert into "\w*payments"/', $query) === 1 && $deaths++ === 0) {
                throw new \RuntimeException('The process died between making the order and paying it.');
            }
        });
        self::assertSame(500, $this->order($this->ali, $body, 'key-1')->getStatusCode());
        $order = Order::query()->sole();
        self::assertSame(['pending', 0, '150000.00'], [$order->status->value, $order->payments()->count(), $this->ali->balance()], 'made, and never paid');

        $again = $this->order($this->ali, $body, 'key-1');

        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame([$order->id, 'fulfilled'], [$this->decode($again)['order']['id'], $this->decode($again)['order']['status']]);
        self::assertSame($order->id, $this->decode($this->order($this->ali, $body, 'key-1'))['order']['id']);
        self::assertSame([1, '0.00', 1], [Order::query()->count(), $this->ali->balance(), count(FakeProvider::$created)], 'one order, charged and delivered once');
    }

    public function testARetryOfANameTypedInPersianDigitsIsTheSameRequest(): void
    {
        $this->loginAsAdmin();
        $body = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'client_name' => 'ali۱۲', 'payment' => 'free'];

        $first = $this->order($this->ali, $body, 'key-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame('ali12', Order::query()->sole()->client_name, 'kept as it is read');

        $again = $this->order($this->ali, $body, 'key-1');
        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame($this->decode($first)['order']['id'], $this->decode($again)['order']['id'], 'the same order, never a refusal of its key');
        self::assertCount(1, FakeProvider::$created);
    }

    public function testARetryOfANameItsPanelTakesInLowerCaseIsTheSameRequest(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, names: new ClientNameRule(min: 3, max: 30, characters: 'a-z0-9_', lowercase: true));
        $this->loginAsAdmin();
        $body = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'client_name' => 'Ali_VIP', 'payment' => 'free'];

        $first = $this->order($this->ali, $body, 'manual-lower-1');
        self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
        self::assertSame('ali_vip', Order::query()->sole()->client_name, 'kept as its panel has it');
        $again = $this->order($this->ali, $body, 'manual-lower-1');

        self::assertSame($this->decode($first)['order']['id'], $this->decode($again)['order']['id'] ?? null, (string) $again->getBody());
        self::assertSame(1, Order::query()->count());
    }

    public function testAFailedDeliveryWaitsForItsRetryWhichTellsTheCustomer(): void
    {
        $this->loginAsAdmin();
        FakeProvider::$refusing[$this->server->id] = ['createClient'];

        $response = $this->order($this->ali, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'outside', 'amount' => 50000]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        ['order' => $order, 'subscription' => $service] = $this->decode($response);
        self::assertSame(['failed', true, null], [$order['status'], $order['actions']['retry'], $service]);
        self::assertSame([], $this->telegram()->sentTo(self::TELEGRAM_ID), 'support sees it at once; the customer hears of it delivered');

        FakeProvider::$refusing = [];
        $retried = $this->postJson("/api/admin/orders/{$order['id']}/retry");
        self::assertSame('fulfilled', $this->decode($retried)['order']['status'], (string) $retried->getBody());
        self::assertCount(1, $this->telegram()->sentTo(self::TELEGRAM_ID));
    }

    public function testAnAgentMakesOneInTheirShopOutOfTheirTraffic(): void
    {
        $bot = $this->agentBot(traffic: 100);
        [$reza, $theirs] = CurrentBot::run($bot, fn(): array => [$this->customer(['telegram_id' => 8080, 'username' => 'reza']), $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0], $this->server)]);
        $this->loginAsAgent($bot);
        $order = fn(array $body): ResponseInterface => $this->send('POST', "/api/agent/users/{$reza->id}/orders", $body + ['server_id' => $this->server->id, 'payment' => 'free'], ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => bin2hex(random_bytes(8))]);

        // The delivery's own refusals (Bot::trafficRefusal()), asked before anything is made.
        $this->assertRefusedUnder('traffic_gb', TrafficShortException::UNLIMITED, $order(['traffic_gb' => 0, 'days' => 30, 'devices' => 1]));
        $this->assertRefusedUnder('traffic_gb', sprintf(TrafficShortException::SHORT, Messages::bytes(500 * Traffic::GIGABYTE), Messages::bytes(100 * Traffic::GIGABYTE)), $order(['traffic_gb' => 500, 'days' => 30, 'devices' => 1]));
        $this->assertRefusedUnder('plan_id', TrafficShortException::UNLIMITED, $order(['plan_id' => $theirs->id]));
        $this->assertRefusedUnder('plan_id', ManualOrders::NO_PLAN, $order(['plan_id' => $this->plan->id]), message: 'the main shop\'s plan is none of theirs');

        $made = $order(['traffic_gb' => 20, 'days' => 30, 'devices' => 1]);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        self::assertSame(['fulfilled', '@agent_shop_bot'], [$this->decode($made)['order']['status'], $this->decode($made)['order']['manual']['by']]);
        self::assertSame(80 * Traffic::GIGABYTE, Bot::query()->findOrFail($bot->id)->trafficBalance(), 'drawn from their pool');
        self::assertSame($bot->id, Order::query()->withoutGlobalScopes()->value('bot_id'));
    }

    public function testAFailedDeliveryInAnAgentsShopGivesTheTrafficBack(): void
    {
        $bot = $this->agentBot(traffic: 100);
        $reza = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 8080, 'username' => 'reza']));
        FakeProvider::$refusing[$this->server->id] = ['createClient'];
        $this->loginAsAgent($bot);

        $made = $this->send('POST', "/api/agent/users/{$reza->id}/orders", ['traffic_gb' => 20, 'days' => 30, 'devices' => 1, 'server_id' => $this->server->id, 'payment' => 'outside', 'amount' => 50000], ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => 'key-agent']);

        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $order = $this->decode($made)['order'];
        self::assertSame('failed', $order['status']);
        self::assertSame(100 * Traffic::GIGABYTE, Bot::query()->findOrFail($bot->id)->trafficBalance(), 'drawn, then given back');

        FakeProvider::$refusing = [];
        self::assertSame('fulfilled', $this->decode($this->postJson("/api/agent/orders/{$order['id']}/retry"))['order']['status']);
        self::assertSame(80 * Traffic::GIGABYTE, Bot::query()->findOrFail($bot->id)->trafficBalance(), 'drawn once it is delivered');
    }

    public function testASuspendedAgentsShopGetsNoOrderWhoeverAsks(): void
    {
        $bot = $this->agentBot();
        $reza = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 8080, 'username' => 'reza']));
        $body = ['traffic_gb' => 20, 'days' => 30, 'devices' => 1, 'server_id' => $this->server->id, 'payment' => 'free'];
        $this->loginAsAgent($bot);
        $byAgent = fn(string $key): ResponseInterface => $this->send('POST', "/api/agent/users/{$reza->id}/orders", $body, ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => $key]);
        self::assertSame(201, $byAgent('key-before')->getStatusCode());

        $this->service(AgencyStanding::class)->suspendByHand($bot, null);

        $this->assertRefusedUnder('status', SellingSuspendedException::STAFF, $byAgent('key-after'));
        self::assertSame(200, $byAgent('key-before')->getStatusCode(), 'an order made before is still the answer to its key');
        $this->loginAsAdmin();
        $this->openShop($bot);
        $this->assertRefusedUnder('status', SellingSuspendedException::OWNER, $this->order($reza, $body), message: 'the owner opens it again first');
        self::assertSame(1, Order::query()->withoutGlobalScopes()->count());
        self::assertSame(80 * Traffic::GIGABYTE, Bot::query()->findOrFail($bot->id)->trafficBalance(), 'nothing drawn since');
    }

    public function testNothingIsMadeOnWhatTheOwnerKeepsFromAnAgentsShop(): void
    {
        $bot = $this->agentBot();
        $hidden = $this->sellingServer('هلند');
        [$reza, $there, $kept] = CurrentBot::run($bot, function () use ($hidden): array {
            $kept = $this->plan(['name' => 'پنهان'], $this->server);
            $kept->forceFill(['hidden_by_owner' => true])->save();

            return [$this->customer(['telegram_id' => 8080, 'username' => 'reza']), $this->plan(['name' => 'هلند'], [$hidden, $this->server]), $kept];
        });
        $bot->hideServers([$hidden->id]);
        $this->loginAsAgent($bot);
        $order = fn(array $body): ResponseInterface => $this->send('POST', "/api/agent/users/{$reza->id}/orders", $body + ['payment' => 'free'], ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => bin2hex(random_bytes(8))]);

        $this->assertRefusedUnder('server_id', ServerSelector::HIDDEN_SERVER, $order(['traffic_gb' => 20, 'days' => 30, 'devices' => 1, 'server_id' => $hidden->id]));
        $this->assertRefusedUnder('server_id', ServerSelector::HIDDEN_SERVER, $order(['plan_id' => $there->id, 'server_id' => $hidden->id]));
        $this->assertRefusedUnder('plan_id', ServerSelector::HIDDEN_PLAN, $order(['plan_id' => $kept->id, 'server_id' => $this->server->id]));
        self::assertFalse(Order::query()->withoutGlobalScopes()->exists());
        self::assertSame([], FakeProvider::$created);

        $made = $order(['plan_id' => $there->id, 'server_id' => $this->server->id]);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
    }

    public function testTheWebsitesAdminsNeedTheGrantARecentSignInAndNeverOrderForThemselves(): void
    {
        $website = $this->website();
        $this->reportGroup();
        $boss = $this->customer(['telegram_id' => 6060, 'username' => 'boss', 'first_name' => 'Boss']);
        $this->loginAsStaff($website, $boss);
        $body = ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => 'free'];
        $order = fn(User $for): ResponseInterface => $this->send('POST', $this->storeApi($website, "/admin/users/{$for->id}/orders"), $body, ['Idempotency-Key' => bin2hex(random_bytes(8))]);

        $refused = $order($this->ali);
        self::assertSame([403, StaffMiddleware::NOT_GRANTED], [$refused->getStatusCode(), $this->decode($refused)['message']]);
        $gifts = fn(User $for): int => $this->get($this->storeApi($website, "/admin/users/{$for->id}/orders/gifts?plan_id={$this->plan->id}&server_id={$this->server->id}"))->getStatusCode();
        self::assertSame(403, $gifts($this->ali), 'nor what it would give');

        $website->forceFill(['staff_grants' => [StaffGrant::ManualOrders->value]])->save();
        self::assertSame([200, 403], [$gifts($this->ali), $gifts($boss)]);
        $own = $order($boss);
        self::assertSame([403, ActorRefusedException::OWN_ORDER], [$own->getStatusCode(), $this->decode($own)['message']]);
        $made = $order($this->ali);
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        self::assertSame(['@boss', 'Boss'], [$this->decode($made)['order']['manual']['by'], $this->decode($made)['order']['manual']['by_name']], 'by their handle and their name');
        self::assertStringContainsString("🎧 ثبت دستی توسط پشتیبانی: \u{200E}@boss · رایگان", $this->purchaseReport(), 'an admin by name');

        Carbon::setTestNow(now()->addSeconds(CustomerSessions::RECENT_SECONDS + 1));
        $stale = $order($this->ali);
        self::assertSame([403, RecentSignInMiddleware::SIGN_IN_AGAIN], [$stale->getStatusCode(), $this->decode($stale)['message']]);
        self::assertSame(1, Order::query()->count());

        $this->loginAsAdmin();
        self::assertSame([['by' => '@boss', 'by_name' => 'Boss', 'payment' => 'free', 'note' => null]], array_column($this->decode($this->get('/api/admin/orders'))['orders'], 'manual'), "the owner's list names them too");
    }

    public function testTheOutsideRowIsNeverOfferedNorListedAmongTheMethods(): void
    {
        $this->loginAsAdmin();

        $methods = array_column($this->decode($this->get('/api/admin/payment-methods'))['methods'], 'driver');
        $drivers = array_column($this->decode($this->get('/api/admin/payment-methods/drivers'))['drivers'], 'key');

        self::assertNotContains(OutsideGateway::key(), $methods);
        self::assertNotContains(OutsideGateway::key(), $drivers);
        self::assertContains('wallet', $methods);
        self::assertSame(1, PaymentMethod::query()->where('driver', OutsideGateway::key())->count(), 'yet the shop has its row');
        // Every checkout picks among these — the bot's, the website's, a renewal, extras, a top-up, an agent's traffic.
        $outside = PaymentMethod::query()->where('driver', OutsideGateway::key())->firstOrFail();
        $offered = $this->service(PaymentMethods::class);
        foreach (OrderType::cases() as $type) {
            self::assertNotContains($outside->id, array_map(static fn(PaymentMethod $method): int => $method->id, $offered->forOrder($type, null)), $type->value);
            self::assertNull($offered->payable($outside->id, $type, '100000.00'), $type->value);
        }
        $bot = $this->agentBot();
        self::assertSame(1, CurrentBot::run($bot, static fn(): int => PaymentMethod::query()->where('driver', OutsideGateway::key())->count()), 'and an agent\'s shop gets one as it opens');
    }

    /**
     * POST /users/{id}/orders from the owner's panel, under `$key` (a fresh one by default).
     *
     * @param array<string, mixed> $body
     */
    private function order(User $customer, array $body, ?string $key = null): ResponseInterface
    {
        return $this->send('POST', "/api/admin/users/{$customer->id}/orders", $body, ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => $key ?? bin2hex(random_bytes(8))]);
    }

    /** Sara, whom Ali's link brought — the referral program on at 10% — with an empty wallet. */
    private function referred(): User
    {
        $this->referralProgram(rate: 10);

        return $this->customer(['telegram_id' => 7070, 'username' => 'sara', 'referred_by' => $this->ali->id]);
    }

    /** What the report group's «خریدها» was told of the delivered purchase. */
    private function purchaseReport(): string
    {
        return (string) ReportMessage::query()->where('text', 'like', '%خرید جدید%')->value('text');
    }
}
