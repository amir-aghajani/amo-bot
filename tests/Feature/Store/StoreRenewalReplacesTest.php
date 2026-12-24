<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerCheckout;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;

/**
 * A renewal on the website counts the period in use and the one it buys: a renewal already bought whose period has not
 * begun is shown on the service (`renewal_ahead`) and in the next renewal's preview (`replaces`), which is paid only
 * with the fingerprint of what that preview showed (`expected_replaces`) — anything else is a 409 and nothing is
 * ordered —, never replacing one it did not show: such a renewal paid lands in the wallet, said in words of its own — its
 * money back in the wallet, put in it (a card's, a gateway's) or, free, no word of money —, on the website (the 409, its
 * payment's flags and note) and on the gateway's return page. A service with a plan may renew onto another plan of its
 * server, its own plan listed first; a service its panel lost shows nothing ahead.
 */
final class StoreRenewalReplacesTest extends HttpTestCase
{
    private Website $website;

    private User $ali;

    private Server $server;

    /** 120,000 Toman for 30 days and 30 GB: the service's plan. */
    private Plan $monthly;

    /** 300,000 Toman for 90 days and 100 GB, on the same server. */
    private Plan $quarterly;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-19 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->config(['app.url' => 'https://shop.example']);
        $this->website = $this->website();
        $this->server = $this->sellingServer();
        $this->monthly = $this->plan(on: $this->server);
        $this->quarterly = $this->plan(['name' => 'سه‌ماهه', 'price' => '300000.00', 'duration_hours' => 2160, 'traffic_gb' => 100], $this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
        // 18 GB of its 30 used; it ends in 30 days.
        $this->subscription = $this->mirrored($this->subscription($this->ali, $this->monthly, $this->server, 'ali_1', ['download_bytes' => Traffic::bytesOfGb(18)]));
        $this->bearer($this->customerSession($this->ali));
    }

    public function testARenewalAheadIsShownOnTheServiceAndTheNextPreviewSaysItReplacesIt(): void
    {
        self::assertNull($this->shown()['renewal_ahead'], 'nothing bought ahead yet');
        self::assertNull($this->preview()['replaces'], 'nothing to replace');

        $ahead = $this->renew($this->subscription);

        self::assertSame(['starts_at' => '2026-10-19T12:00:00+00:00', 'count' => 1, 'plan_name' => 'یک‌ماهه'], $this->shown()['renewal_ahead'], 'renewed: from the end of the period in use');
        $preview = $this->preview();
        self::assertSame(['count' => 1, 'hours' => 720, 'days' => 30, 'bytes' => Traffic::bytesOfGb(30), 'plans' => ['یک‌ماهه'], 'fingerprint' => self::fingerprint($ahead)], $preview['replaces']);
        self::assertSame('2026-11-18T12:00:00+00:00', $preview['after']['term']['expires_at'], 'the period in use and the one bought now — not the one ahead as well');

        $this->subscription->forceFill(['status' => SubscriptionStatus::Deleted])->save();
        self::assertNull($this->shown()['renewal_ahead'], 'its panel lost it: nothing runs on it, nothing ahead shown (as the bot)');
    }

    public function testARenewalReplacingOneAheadIsPaidOnlyWithTheFingerprintItsPreviewShowed(): void
    {
        $ahead = $this->renew($this->subscription);
        $fingerprint = $this->preview()['replaces']['fingerprint'];

        foreach (['none' => [], 'other' => ['expected_replaces' => 'deadbeef']] as $case => $fields) {
            $this->assertRefusedUnder('expected_replaces', CheckoutRefusedException::REPLACES_CHANGED, $this->renewing($this->walletMethod(), 'renew-' . $case, $fields), 409, $case);
        }
        self::assertSame([1, '500000.00'], [Order::query()->count(), $this->ali->balance()], 'nothing ordered, nothing paid');

        $response = $this->renewing($this->walletMethod(), 'renew-seen', ['expected_replaces' => $fingerprint]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $checkout = $this->decode($response)['checkout'];
        self::assertSame(['settled', 'fulfilled'], [$checkout['outcome'], $checkout['order']['status']]);
        self::assertSame([$checkout['order']['id'], [$ahead->id]], [$ahead->refresh()->replaced_by, Order::query()->findOrFail($checkout['order']['id'])->replaces_seen], 'the one shown replaced, as the order keeps what was shown');
        self::assertSame('2026-11-18T12:00:00+00:00', $checkout['subscription']['term']['expires_at'], 'what the preview said');
        self::assertSame(['starts_at' => '2026-10-19T12:00:00+00:00', 'count' => 1, 'plan_name' => 'یک‌ماهه'], $checkout['subscription']['renewal_ahead'], 'the new one ahead now');
        self::assertSame('380000.00', $this->ali->balance());
    }

    public function testAPageDrawnBeforeTheRenewalsAheadChangedIsRefusedNeverReplacingWhatItDidNotShow(): void
    {
        // Drawn while nothing was ahead; a renewal is bought in the bot meanwhile.
        self::assertNull($this->preview()['replaces']);
        $first = $this->renew($this->subscription);

        $this->assertRefusedUnder('expected_replaces', CheckoutRefusedException::REPLACES_CHANGED, $this->renewing($this->walletMethod(), 'renew-1'), 409);

        // Drawn showing that one; another replaces it in the bot meanwhile.
        $shown = $this->preview()['replaces']['fingerprint'];
        $second = $this->renew($this->subscription, replacing: true);

        $this->assertRefusedUnder('expected_replaces', CheckoutRefusedException::REPLACES_CHANGED, $this->renewing($this->walletMethod(), 'renew-2', ['expected_replaces' => $shown]), 409);
        self::assertSame([$second->id, null], [$first->refresh()->replaced_by, $second->refresh()->replaced_by]);
        self::assertSame(2, Order::query()->count(), 'nothing ordered on the website');
    }

    public function testAKeyOfARenewalStillOpenIsNoWayToReplaceWhatItWasNotOpenedWith(): void
    {
        $card = $this->cardMethod();
        $opened = $this->decode($this->renewing($card, 'card-1'))['checkout']['order'];
        $ahead = $this->renew($this->subscription);
        $fingerprint = self::fingerprint($ahead);

        // The same key, the fingerprint brought up to date: its order was opened showing nothing ahead.
        $this->assertRefusedUnder('expected_replaces', CheckoutRefusedException::REPLACES_CHANGED, $this->renewing($card, 'card-1', ['expected_replaces' => $fingerprint]), 409);
        self::assertNull(Order::query()->findOrFail($opened['id'])->replaces_seen);

        // A new attempt finds the same open order, now opened showing it — and its delivery replaces it.
        $again = $this->decode($this->renewing($card, 'card-2', ['expected_replaces' => $fingerprint]))['checkout'];
        $order = Order::query()->findOrFail($opened['id']);
        self::assertSame(['transfer', $opened['id'], [$ahead->id]], [$again['outcome'], $again['order']['id'], $order->replaces_seen]);
        $this->approved($order);
        self::assertSame([OrderStatus::Fulfilled, $order->id], [$order->refresh()->status, $ahead->refresh()->replaced_by]);
    }

    public function testARenewalPaidThatLandedInTheWalletIsSaidSoNotCancelledUnpaid(): void
    {
        $card = $this->cardMethod();
        $opened = $this->decode($this->renewing($card, 'card-1'))['checkout']['order'];
        // A renewal bought in the bot before this card payment is approved: its checkout never showed that one.
        $ahead = $this->renew($this->subscription);
        $order = Order::query()->findOrFail($opened['id']);
        $this->approved($order);
        self::assertSame([OrderStatus::Cancelled, RenewalAheadUnseenException::REASON, null], [$order->refresh()->status, $order->notes, $ahead->refresh()->replaced_by]);
        self::assertSame(Money::add('500000.00', $order->payments()->sole()->amount), $this->ali->balance(), 'what paid it back in the wallet');

        $again = $this->renewing($card, 'card-1');

        self::assertSame([409, CheckoutRefusedException::NOT_RENEWED_DEPOSITED], [$again->getStatusCode(), $this->decode($again)['message']], 'paid and in the wallet: not «پرداخت نشد» — a card\'s money put in it, never there before');
        self::assertSame(2, Order::query()->count());
        $payment = $this->shownOrder($order)['payments'][0];
        self::assertSame(
            ['paid', true, true, CheckoutRefusedException::NOT_RENEWED_DEPOSITED],
            [$payment['status'], $payment['to_wallet'], $payment['not_renewed'], $payment['note']],
            "its payment says where its money went, in the customer's words — not the core's reason for support",
        );
    }

    public function testAWalletPaidRenewalThatLandedSaysItsMoneyCameBackAndAFreeOneSaysNoWordOfMoney(): void
    {
        $free = $this->plan(['name' => 'هدیه', 'price' => '0.00'], $this->server);
        foreach (['wallet' => [$this->monthly, CheckoutRefusedException::NOT_RENEWED, '120000.00'], 'free' => [$free, CheckoutRefusedException::NOT_RENEWED_FREE, '0.00']] as $case => [$plan, $words, $paid]) {
            // Opened as the website's request opens it, nothing ahead shown — paid only after a renewal bought in the bot
            // was delivered (a renewal paid from the wallet settles within its own request: the two at once).
            $order = $this->keyedRenewal("{$case}-1", $plan);
            $this->renew($this->subscription, replacing: true);
            $balance = $this->ali->balance();
            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
            self::assertSame([OrderStatus::Cancelled, RenewalAheadUnseenException::REASON, $balance], [$order->refresh()->status, $order->notes, $this->ali->balance()], "{$case}: what it was paid with back where it came from");

            $again = $this->renewing($this->walletMethod(), "{$case}-1", ['plan_id' => $plan->id]);

            self::assertSame([409, $words], [$again->getStatusCode(), $this->decode($again)['message']], $case);
            $payment = $this->shownOrder($order)['payments'][0];
            self::assertSame([$paid, true, true, $words], [$payment['amount'], $payment['to_wallet'], $payment['not_renewed'], $payment['note']], $case);

            // Support's own notes on the order since: its payment's mark still says what came of it.
            $order->forceFill(['notes' => 'پشتیبانی بررسی کرد.'])->save();
            $again = $this->renewing($this->walletMethod(), "{$case}-1", ['plan_id' => $plan->id]);
            self::assertSame([409, $words], [$again->getStatusCode(), $this->decode($again)['message']], "{$case}: not «این سفارش لغو شده است»");
        }
        self::assertStringNotContainsString('کیف پول', CheckoutRefusedException::NOT_RENEWED_FREE, 'free: no word of money');
    }

    public function testARenewalThatLandedInTheWalletWithinItsOwnRequestIsSaidSoNotClosedElsewhere(): void
    {
        $cubePay = $this->cubePay();
        $online = $this->cubePayMethod();
        $link = $this->decode($this->renewing($online, 'online-1'))['checkout']['link'];
        $cubePay->pay((string) Payment::query()->findOrFail($link['payment_id'])->reference);
        // Its page about to close: the next tap asks CubePay about it before opening another (OnlinePayments::paidBefore()).
        Carbon::setTestNow(Carbon::parse((string) $link['expires_at'])->subMinute());
        // While CubePay is asked, a renewal bought in the bot is delivered: this one's checkout never showed it.
        $bought = false;
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(function (RequestInterface $request, array $options) use ($cubePay, &$bought): PromiseInterface {
            if (!$bought) {
                $bought = true;
                $this->renew($this->subscription);
            }

            return $cubePay($request, $options);
        });

        $again = $this->renewing($online, 'online-1');

        self::assertTrue($bought, 'CubePay was asked within the request');
        self::assertSame([409, CheckoutRefusedException::NOT_RENEWED_DEPOSITED], [$again->getStatusCode(), $this->decode($again)['message']], 'settled within the request and landed in the wallet: not «… جای دیگری پرداخت یا بسته شد»');
        $order = Payment::query()->findOrFail($link['payment_id'])->order;
        self::assertSame([OrderStatus::Cancelled, RenewalAheadUnseenException::REASON], [$order->status, $order->notes]);
    }

    public function testTheGatewaysReturnPageSaysARenewalThatLandedInTheWalletWasNotMade(): void
    {
        $cubePay = $this->cubePay();
        $online = $this->cubePayMethod();
        $link = $this->decode($this->renewing($online, 'online-1'))['checkout']['link'];
        $this->renew($this->subscription);
        $payment = Payment::query()->findOrFail($link['payment_id']);
        $cubePay->pay((string) $payment->reference);
        $return = (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($payment), PHP_URL_PATH);

        // The customer's return asks the gateway, settles it — and its delivery lands it in the wallet.
        $html = (string) $this->send('GET', $return, null, ['Accept' => 'text/html'])->getBody();

        self::assertTrue($payment->refresh()->wentToWallet());

        self::assertStringContainsString('تمدید انجام نشد؛ مبلغ به کیف پول شما واریز شد', $html, "a gateway's money: put in the wallet, never there before");
        self::assertStringContainsString('در پیش‌فاکتور شما نیامده بود', $html);
        self::assertStringNotContainsString('پیش از رسیدن این پرداخت بسته شده بود', $html, 'not a payment that came after its order closed');
        self::assertStringNotContainsString('پرداخت شما تایید شد', $html);
        $check = $this->decode($this->send('POST', $this->storeApi($this->website, "/payments/{$payment->id}/check")))['check'];
        self::assertSame(['paid', 'cancelled', 'paid', true, true], [$check['state'], $check['order']['status'], $check['order']['payments'][0]['status'], $check['order']['payments'][0]['to_wallet'], $check['order']['payments'][0]['not_renewed']], 'the website reads the order cancelled, its payment paid and flagged: gone to the wallet, a renewal not made');

        // Paid after its order closed, a renewal's payment keeps the words of one.
        $late = $this->decode($this->renewing($online, 'online-2', ['expected_replaces' => $this->preview()['replaces']['fingerprint']]))['checkout']['link'];
        $closed = Payment::query()->findOrFail($late['payment_id']);
        $this->service(PaymentService::class)->cancelWithOrder($closed, 'admin', null);
        $cubePay->pay((string) $closed->reference);
        Carbon::setTestNow(now()->addMinutes(2));
        $lateReturn = (string) parse_url($this->service(OnlineInvoices::class)->callbackUrl($closed), PHP_URL_PATH);
        $html = (string) $this->send('GET', $lateReturn, null, ['Accept' => 'text/html'])->getBody();
        self::assertStringContainsString('پیش از رسیدن این پرداخت بسته شده بود', $html);
        self::assertSame([true, false], [$closed->refresh()->wentToWallet(), $closed->notRenewed()]);

        // Its note another since (support's word on it): still a payment that came after its order closed — the page goes
        // by the payment's mark, not by its note.
        $closed->forceFill(['note' => 'پشتیبانی بررسی کرد.'])->save();
        $html = (string) $this->send('GET', $lateReturn, null, ['Accept' => 'text/html'])->getBody();
        self::assertStringContainsString('پیش از رسیدن این پرداخت بسته شده بود', $html);
        self::assertStringNotContainsString('تمدید انجام نشد', $html);
    }

    public function testAServiceWithAPlanRenewsOntoAnotherOfItsServerItsOwnPlanListedFirst(): void
    {
        // The other plan filed under a category, which the catalogue lists before the plans of none.
        $this->quarterly->forceFill(['category_id' => $this->category()->id])->save();
        self::assertTrue($this->shown()['plan_change']);
        self::assertSame([[$this->monthly->id, true], [$this->quarterly->id, false]], array_map(static fn(array $plan): array => [$plan['id'], $plan['current']], $this->renewalPlans()), 'its own plan first');

        $preview = $this->preview("?plan_id={$this->quarterly->id}");
        self::assertSame([$this->quarterly->id, '300000.00', '2027-01-17T12:00:00+00:00'], [$preview['plan']['id'], $preview['price'], $preview['after']['term']['expires_at']]);

        $response = $this->renewing($this->walletMethod(), 'switch', ['plan_id' => $this->quarterly->id]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $checkout = $this->decode($response)['checkout'];
        $order = Order::query()->findOrFail($checkout['order']['id']);
        self::assertSame([$this->quarterly->id, $this->monthly->id], [$order->plan_id, $order->plan_was]);
        self::assertSame(['id' => $this->quarterly->id, 'name' => 'سه‌ماهه'], $checkout['subscription']['plan'], 'on the plan picked from now on');
        self::assertSame('200000.00', $this->ali->balance(), "the plan's price");

        $again = $this->decode($this->renewing($this->walletMethod(), 'switch', ['plan_id' => $this->quarterly->id]))['checkout'];
        self::assertSame(['settled', $order->id], [$again['outcome'], $again['order']['id']], 'made again: its order');
        self::assertSame([[$this->quarterly->id, true], [$this->monthly->id, false]], array_map(static fn(array $plan): array => [$plan['id'], $plan['current']], $this->renewalPlans()));
    }

    public function testAServiceWhoseOwnPlanRenewsNothingPicksAnotherOfItsServer(): void
    {
        $this->monthly->forceFill(['duration_hours' => 0, 'traffic_gb' => 0])->save();

        $service = $this->shown();
        self::assertSame([false, false, true], [$service['renewable'], $service['picks_plan'], $service['plan_change']]);
        self::assertSame([[$this->quarterly->id, false]], array_map(static fn(array $plan): array => [$plan['id'], $plan['current']], $this->renewalPlans()), 'its own plan is no choice');
        $this->assertRefusedUnder('plan_id', CustomerCheckout::PICK_A_PLAN, $this->get($this->storeApi($this->website, "/subscriptions/{$this->subscription->id}/renewal")));
        self::assertSame($this->quarterly->id, $this->preview("?plan_id={$this->quarterly->id}")['plan']['id']);
    }

    public function testARequestMadeAgainWithoutAPlanIsAnsweredByItsOrderAfterAnotherMovedTheServicesPlan(): void
    {
        $own = $this->decode($this->renewing($this->walletMethod(), 'own'))['checkout']['order'];
        $fingerprint = $this->preview("?plan_id={$this->quarterly->id}")['replaces']['fingerprint'];
        $switched = $this->renewing($this->walletMethod(), 'switch', ['plan_id' => $this->quarterly->id, 'expected_replaces' => $fingerprint]);
        self::assertSame(200, $switched->getStatusCode(), (string) $switched->getBody());
        self::assertSame($this->quarterly->id, $this->subscription->refresh()->plan_id);

        $again = $this->renewing($this->walletMethod(), 'own');

        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame(['settled', $own['id']], [$this->decode($again)['checkout']['outcome'], $this->decode($again)['checkout']['order']['id']], 'the order its key made, on the plan it was made on');
    }

    /**
     * A renewal of the service on `$plan` opened as the website's request under `$key`, paid from the wallet, opens it —
     * by the shop's first renewal method, nothing ahead shown — and left to be paid.
     */
    private function keyedRenewal(string $key, Plan $plan): Order
    {
        $by = $this->service(CustomerRenewal::class)->methods()[0];

        return $this->service(OrderService::class)->openRenewal($this->ali, $this->subscription, $plan, $by, new OrderKey($key, $this->walletMethod()->id));
    }

    /** @return array<string, mixed> The order as `GET /orders/{id}` answers it. */
    private function shownOrder(Order $order): array
    {
        $response = $this->get($this->storeApi($this->website, "/orders/{$order->id}"));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['order'];
    }

    /** The first 8 hex of the sha1 of the orders' ids, sorted and joined by "," — what `expected_replaces` says. */
    private static function fingerprint(Order ...$orders): string
    {
        $ids = array_map(static fn(Order $order): int => $order->id, $orders);
        sort($ids);

        return substr(sha1(implode(',', $ids)), 0, 8);
    }

    /** The card payment of the order with its receipt, approved by support. */
    private function approved(Order $order): void
    {
        $payment = $this->receipt($order->payments()->sole());
        $this->service(PaymentService::class)->approve($payment, 'admin');
    }

    /** @return array<string, mixed> The service as `GET /subscriptions/{id}` answers it. */
    private function shown(): array
    {
        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$this->subscription->id}"));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['subscription'];
    }

    /** @return array<string, mixed> The renewal's preview, `$query` its query string. */
    private function preview(string $query = ''): array
    {
        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$this->subscription->id}/renewal{$query}"));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['renewal'];
    }

    /** @return list<array<string, mixed>> The plans `GET …/renewal-plans` lists. */
    private function renewalPlans(): array
    {
        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$this->subscription->id}/renewal-plans"));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['plans'];
    }

    /**
     * A renewal paid with the way to pay under the key, `$fields` beside it.
     *
     * @param array<string, mixed> $fields
     */
    private function renewing(PaymentMethod $method, string $key, array $fields = []): ResponseInterface
    {
        return $this->send('POST', $this->storeApi($this->website, "/subscriptions/{$this->subscription->id}/renewal"), ['method_id' => $method->id] + $fields, ['Idempotency-Key' => $key]);
    }
}
