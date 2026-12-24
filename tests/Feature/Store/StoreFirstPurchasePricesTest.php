<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Accounts\Http\CustomerAuthMiddleware;
use App\Modules\Auth\Exceptions\SignInRefusedException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Models\Website;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;

/**
 * First-purchase prices on the website: shown to guests and to customers who have bought nothing, charged once, a bad
 * token a 401 (never a guest's catalogue), repeated requests at their own price, renewals at the plan's price.
 */
final class StoreFirstPurchasePricesTest extends HttpTestCase
{
    private Website $website;
    private Server $server;
    private Plan $plan;
    private Plan $plain;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan(['price' => '150000.00', 'first_purchase_price' => '50000.00'], $this->server);
        $this->plain = $this->plan(['name' => 'سه‌ماهه', 'price' => '300000.00'], $this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
    }

    public function testAGuestReadsEveryPlanWithItsFirstPurchasePrice(): void
    {
        $this->buy($this->ali, $this->plain, $this->server);

        self::assertSame([[$this->plan->id, '150000.00', '50000.00'], [$this->plain->id, '300000.00', null]], $this->catalogue(), 'a guest is no customer who has bought');
        $one = $this->get($this->storeApi($this->website, "/plans/{$this->plan->id}"));
        self::assertSame([200, '50000.00'], [$one->getStatusCode(), $this->decode($one)['plan']['first_purchase_price'] ?? null]);
    }

    public function testSignedInTheFirstPurchasePriceIsTheirsUntilTheyHaveBought(): void
    {
        $this->bearer($this->customerSession($this->ali));
        // A card order still to be paid is no purchase.
        self::assertSame('transfer', $this->decode($this->placeOrder($this->website, $this->plain, $this->server, $this->cardMethod(), key: 'card-1'))['checkout']['outcome'] ?? null);
        self::assertSame([[$this->plan->id, '150000.00', '50000.00'], [$this->plain->id, '300000.00', null]], $this->catalogue(), 'one who has bought nothing yet');

        $this->buy($this->ali, $this->plain, $this->server);

        self::assertSame([[$this->plan->id, '150000.00', null], [$this->plain->id, '300000.00', null]], $this->catalogue(), 'once they have bought, it is not theirs');
        $one = $this->get($this->storeApi($this->website, "/plans/{$this->plan->id}"));
        self::assertSame(200, $one->getStatusCode(), 'still on sale to them');
        self::assertNull($this->decode($one)['plan']['first_purchase_price'], 'at its price');

        $this->bearer(null);
        self::assertSame('50000.00', $this->catalogue()[0][2], 'their guests still read it');
    }

    public function testATokenThatOpensNoSessionIsA401NeverTheGuestsCatalogue(): void
    {
        $this->bearer(str_repeat('ab', 32));
        foreach (['/plans', "/plans/{$this->plan->id}"] as $path) {
            $response = $this->get($this->storeApi($this->website, $path));

            self::assertSame([401, CustomerAuthMiddleware::SIGNED_OUT, 'Bearer'], [$response->getStatusCode(), $this->decode($response)['message'], $response->getHeaderLine('WWW-Authenticate')], $path);
        }

        $this->bearer($this->customerSession($this->ali));
        $this->ali->forceFill(['status' => UserStatus::Banned])->save();
        $response = $this->get($this->storeApi($this->website, '/plans'));
        self::assertSame([403, SignInRefusedException::BANNED], [$response->getStatusCode(), $this->decode($response)['message']], 'a banned customer, as on any of their own reads');
    }

    public function testTheirFirstPurchaseIsChargedAtItThenThePlansPrice(): void
    {
        $this->bearer($this->customerSession($this->ali));

        $first = $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod(), key: 'first-1');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $checkout = $this->decode($first)['checkout'];
        self::assertSame(['settled', 'fulfilled', '50000.00'], [$checkout['outcome'], $checkout['order']['status'], $checkout['order']['amount']], 'their first purchase, at its price');
        self::assertSame('450000.00', $this->ali->balance());

        $next = $this->decode($this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod(), key: 'first-2'))['checkout'];
        self::assertSame(['settled', '150000.00'], [$next['outcome'], $next['order']['amount']], 'the next one at the plan\'s price');
        self::assertSame('300000.00', $this->ali->balance());

        $madeAgain = $this->decode($this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod(), key: 'first-1'))['checkout'];
        self::assertSame([$checkout['order']['id'], '50000.00'], [$madeAgain['order']['id'], $madeAgain['order']['amount']], 'made again with its key: its own order, at its own price');
        self::assertSame('300000.00', $this->ali->balance(), 'nothing charged again');
    }

    /**
     * Several orders opened on an online gateway while none is paid, each at a newcomer's price; every page paid, then
     * the shop asked about each, a second apart or within one: whichever way, one of them is the first purchase.
     */
    #[TestWith([false, 1], 'the oldest first, a second apart')]
    #[TestWith([true, 1], 'the newest first, a second apart')]
    #[TestWith([false, 0], 'the oldest first, within one second')]
    #[TestWith([true, 0], 'the newest first, within one second')]
    public function testOfOrdersMadeAsAFirstPurchaseAndAllPaidOneIsDelivered(bool $newestFirst, int $secondsApart): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $cubePay = $this->cubePay();
        $online = $this->cubePayMethod();
        $this->bearer($this->customerSession($this->ali));
        $payments = [];
        foreach ([$this->plan, ...array_map(fn(string $name): Plan => $this->plan(['name' => $name, 'price' => '150000.00', 'first_purchase_price' => '50000.00'], $this->server), ['دوماهه', 'یک‌ساله'])] as $plan) {
            $opened = $this->decode($this->placeOrder($this->website, $plan, $this->server, $online, key: "online-{$plan->id}"))['checkout'];
            self::assertSame(['link', '50000.00'], [$opened['outcome'], $opened['order']['amount']], 'none of them paid: each may be their first');
            $payments[] = Payment::query()->findOrFail($opened['link']['payment_id']);
        }
        foreach ($payments as $payment) {
            $cubePay->pay((string) $payment->reference);
        }

        $came = [];
        foreach ($newestFirst ? array_reverse($payments) : $payments as $payment) {
            $order = $this->decode($this->send('POST', $this->storeApi($this->website, "/payments/{$payment->id}/check")))['check']['order'];
            $came[] = [$order['status'], $order['payments'][0]['to_wallet'], $order['payments'][0]['note']];
            Carbon::setTestNow(now()->addSeconds($secondsApart));
        }

        $refused = ['cancelled', true, CheckoutRefusedException::NOT_FIRST . ' مبلغ آن به کیف پول شما واریز شد.'];
        self::assertSame([['fulfilled', false, null], $refused, $refused], $came, 'the others say why, in the customer\'s words, and where the money is');
        self::assertSame('600000.00', $this->ali->balance(), 'both sums in the wallet, beside the 500,000 it held');
    }

    public function testAnOrderPaidFromTheWalletThatIsNoLongerTheFirstPurchaseIsRefusedWithItsMoneyBack(): void
    {
        $this->bearer($this->customerSession($this->ali));
        $orders = $this->service(OrderService::class);
        // Priced and opened by one request; another of theirs is paid before it is.
        $wallet = $this->walletMethod();
        $first = $orders->openPurchase($this->ali, $this->plan, $this->server, new OrderKey('late', $wallet->id));
        self::assertSame(200, $this->placeOrder($this->website, $this->plain, $this->server, $wallet, key: 'other')->getStatusCode());
        self::assertSame('200000.00', $this->ali->balance());

        foreach (['paid now', 'the same request again'] as $which) {
            $answer = $this->placeOrder($this->website, $this->plan, $this->server, $wallet, ['expected_amount' => '50000'], 'late');

            self::assertSame([409, CheckoutRefusedException::NOT_FIRST . ' مبلغ آن به کیف پول شما برگشت.'], [$answer->getStatusCode(), $this->decode($answer)['message']], $which);
            self::assertSame([OrderStatus::Cancelled, '200000.00'], [$first->refresh()->status, $this->ali->balance()], $which);
        }
    }

    public function testAWalletThatCoversTheFirstPurchasePriceBuysIt(): void
    {
        $this->wallet($this->ali, '60000.00');
        $this->bearer($this->customerSession($this->ali));

        $first = $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod(), key: 'first-1');

        self::assertSame(['settled', '50000.00'], [$this->decode($first)['checkout']['outcome'] ?? null, $this->decode($first)['checkout']['order']['amount'] ?? null], 'judged by what it costs them, not by the plan\'s price');
        self::assertSame('10000.00', $this->ali->balance());
    }

    public function testItsServiceRenewsAtThePlansPrice(): void
    {
        $this->bearer($this->customerSession($this->ali));
        $service = $this->buy($this->ali, $this->plan, $this->server)->subscription ?? self::fail('nothing delivered');
        self::assertSame(OrderPricing::FirstPurchase, Order::query()->sole()->pricing);

        $read = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}")))['subscription'];
        self::assertSame([true, true], [$read['renewable'], $read['auto_renew']['offered']]);

        $preview = $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal"));
        self::assertSame([200, '150000.00'], [$preview->getStatusCode(), $this->decode($preview)['renewal']['price'] ?? null]);
    }

    /** @return list<array{int, string, string|null}> The plans GET /plans offers, each with its price and its first-purchase price. */
    private function catalogue(): array
    {
        $response = $this->get($this->storeApi($this->website, '/plans'));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $plans = [];
        foreach ($this->decode($response)['groups'] as $group) {
            foreach ($group['plans'] as $plan) {
                $plans[] = [$plan['id'], $plan['price'], $plan['first_purchase_price']];
            }
        }

        return $plans;
    }
}
