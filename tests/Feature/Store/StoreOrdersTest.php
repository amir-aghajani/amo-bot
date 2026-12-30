<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\ErrorHandler;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/** A customer's own orders with their payments (a payment's verdict note shown, support's own notes never). */
final class StoreOrdersTest extends HttpTestCase
{
    private Website $website;

    private User $customer;

    private Server $server;

    private Plan $plan;

    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->customer = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->card = $this->cardMethod();
        $this->bearer($this->customerSession($this->customer));
    }

    public function testTheyReadTheirOwnOrdersNewestFirstWithTheirPayments(): void
    {
        $bought = $this->purchaseOrder($this->customer, $this->plan, $this->server);
        $paid = $this->paidByCard($bought, $this->card);
        Carbon::setTestNow(now()->addMinute());
        $topUp = $this->topUpOrder($this->customer, '50000.00');
        $pending = $this->cardPayment($topUp, $this->card);
        $theirs = $this->topUpOrder($this->customer(['telegram_id' => 7272]), '10000.00');

        $answer = $this->decode($this->get($this->storeApi($this->website, '/orders')));
        $delivered = Subscription::query()->findOrFail($bought->refresh()->subscription_id);

        self::assertSame([$topUp->id, $bought->id], array_column($answer['orders'], 'id'));
        self::assertSame(['page' => 1, 'per_page' => 25, 'total' => 2, 'last_page' => 1], $answer['meta']);
        self::assertSame([
            'id' => $bought->id,
            'type' => 'purchase',
            'status' => 'fulfilled',
            'failure' => null,
            'amount' => '120000.00',
            'pricing' => 'regular',
            'discount_amount' => '0.00',
            'discounts' => [],
            'discount_code' => null,
            'created_at' => '2026-10-07T12:00:00+00:00',
            'fulfilled_at' => '2026-10-07T12:00:00+00:00',
            'plan' => ['id' => $this->plan->id, 'name' => 'یک‌ماهه'],
            'package_name' => 'یک‌ماهه',
            'server' => ['id' => $this->server->id, 'name' => 'Berlin'],
            'subscription' => ['id' => $delivered->id, 'name' => $delivered->remote_name],
            'traffic_bytes' => null,
            'days' => null,
            'devices' => null,
            'pay_until' => null,
            'payments' => [[
                'id' => $paid->id,
                'method' => ['id' => $this->card->id, 'label' => 'کارت به کارت (ملت)', 'kind' => 'manual', 'min_amount' => null, 'max_amount' => null, 'currency' => 'IRT', 'currency_amount' => null],
                'status' => 'paid',
                'amount' => '120000.00',
                'created_at' => '2026-10-07T12:00:00+00:00',
                'paid_at' => '2026-10-07T12:00:00+00:00',
                'receipt' => ['sent_at' => '2026-10-07T12:00:00+00:00'],
                'note' => null,
                'reference' => null,
                'held' => false,
                'money_in' => false,
                'money_short' => false,
                'takes_transaction' => false,
                'unasked' => false,
                'to_wallet' => false,
                'not_renewed' => false,
                'link' => null,
                'currency' => null,
                'currency_amount' => null,
            ]],
            'priced' => [],
            'gifts' => [],
            'gift_of' => null,
        ], $answer['orders'][1]);
        self::assertNotNull($bought->subscription_id, 'the service it delivered');
        self::assertSame([
            'id' => $topUp->id,
            'type' => 'wallet_topup',
            'status' => 'pending',
            'failure' => null,
            'amount' => '50000.00',
            'pricing' => 'regular',
            'discount_amount' => '0.00',
            'discounts' => [],
            'discount_code' => null,
            'created_at' => '2026-10-07T12:01:00+00:00',
            'fulfilled_at' => null,
            'plan' => null,
            'package_name' => null,
            'server' => null,
            'subscription' => null,
            'traffic_bytes' => null,
            'days' => null,
            'devices' => null,
            // Unpaid: dropped once untouched for the shop's two days (ScheduleSettings::orderMinutes()).
            'pay_until' => '2026-10-09T12:01:00+00:00',
            'payments' => [[
                'id' => $pending->id,
                'method' => ['id' => $this->card->id, 'label' => 'کارت به کارت (ملت)', 'kind' => 'manual', 'min_amount' => null, 'max_amount' => null, 'currency' => 'IRT', 'currency_amount' => null],
                'status' => 'pending',
                'amount' => '50000.00',
                'created_at' => '2026-10-07T12:01:00+00:00',
                'paid_at' => null,
                'receipt' => null,
                'note' => null,
                'reference' => null,
                'held' => false,
                'money_in' => false,
                'money_short' => false,
                'takes_transaction' => false,
                'unasked' => false,
                'to_wallet' => false,
                'not_renewed' => false,
                'link' => null,
                'currency' => null,
                'currency_amount' => null,
            ]],
            'priced' => [],
            'gifts' => [],
            'gift_of' => null,
        ], $this->decode($this->get($this->storeApi($this->website, "/orders/{$topUp->id}")))['order']);

        $response = $this->get($this->storeApi($this->website, "/orders/{$theirs->id}"));
        self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']], "another customer's order is not there");
    }

    public function testSupportsWordOnAVerdictIsTheirsTheOrdersNotesNever(): void
    {
        $unpaid = $this->purchaseOrder($this->customer, $this->plan, $this->server);
        $rejected = $this->receipt($this->cardPayment($unpaid, $this->card));
        $this->service(PaymentService::class)->reject($rejected, 'admin', 'مبلغ رسید با سفارش نمی‌خواند.');
        $retried = $this->cardPayment($unpaid, $this->card);

        $payments = $this->decode($this->get($this->storeApi($this->website, "/orders/{$unpaid->id}")))['order']['payments'];
        self::assertSame([[$retried->id, 'pending', null], [$rejected->id, 'failed', 'مبلغ رسید با سفارش نمی‌خواند.']], array_map(static fn(array $payment): array => [$payment['id'], $payment['status'], $payment['note']], $payments), 'the newest first; the rejection\'s reason is theirs to read');

        // Approved while the panel is out of reach: the delivery fails, with why on the order — the shop's screens' words.
        $failed = $this->purchaseOrder($this->customer, $this->plan, $this->server);
        FakeProvider::$unreachable = true;
        $this->paidByCard($failed, $this->card);
        self::assertSame(OrderStatus::Failed, $failed->refresh()->status);
        self::assertNotNull($failed->notes);
        self::assertNotNull($failed->diagnosis);

        $response = $this->get($this->storeApi($this->website, "/orders/{$failed->id}"));

        self::assertSame(['failed', 'delivery', 'paid'], [$this->decode($response)['order']['status'], $this->decode($response)['order']['failure'], $this->decode($response)['order']['payments'][0]['status']], 'why, in a word: support finishes it');
        self::assertStringNotContainsString((string) $failed->notes, (string) $response->getBody(), "support's words stay in the shop");
        self::assertStringNotContainsString((string) $failed->diagnosis, (string) $response->getBody(), "and the owner's diagnosis");
    }

    public function testAFailedOrderSaysWhyInAWordForTheWebsiteToTellItsCustomer(): void
    {
        $subscription = $this->buy($this->customer, $this->plan, $this->server)->subscription ?? self::fail('Nothing was delivered.');
        $failed = fn(string $notes, array $overrides = []): Order => $this->purchaseOrder($this->customer, $this->plan, $this->server, $overrides + ['status' => OrderStatus::Failed, 'notes' => $notes]);
        $orders = [
            ['first_purchase_used', $failed((new FirstPurchaseUsedException())->leftToSupport())],
            // The same with a code for a first purchase only.
            ['first_purchase_used', $failed(FirstPurchaseUsedException::code('WELCOME')->leftToSupport())],
            ['service_changed_hands', $failed((new ServiceChangedHandsException())->leftToSupport(), ['type' => OrderType::Renewal, 'server_id' => null, 'subscription_id' => $subscription->id])],
            ['delivery', $failed('سرور در دسترس نیست.')],
        ];

        foreach ($orders as [$failure, $order]) {
            $row = $this->decode($this->get($this->storeApi($this->website, "/orders/{$order->id}")))['order'];
            self::assertSame(['failed', $failure], [$row['status'], $row['failure']], $failure);
            self::assertStringNotContainsString((string) $order->notes, (string) json_encode($row, JSON_UNESCAPED_UNICODE), "{$failure}: support's words stay in the shop");
        }
        // Support's words on an order that did not fail say nothing of it.
        $cancelled = $this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Cancelled, 'notes' => FirstPurchaseUsedException::MESSAGE]);
        self::assertNull($this->decode($this->get($this->storeApi($this->website, "/orders/{$cancelled->id}")))['order']['failure']);
    }

    public function testARenewalIsWhereItsServiceIsAndAWalletPaymentIsInstant(): void
    {
        $subscription = $this->buy($this->customer, $this->plan, $this->server)->subscription ?? self::fail('Nothing was delivered.');
        $renewal = $this->renew($subscription);

        $row = $this->decode($this->get($this->storeApi($this->website, "/orders/{$renewal->id}")))['order'];

        self::assertSame(['renewal', ['id' => $this->server->id, 'name' => 'Berlin'], ['id' => $subscription->id, 'name' => $subscription->remote_name]], [$row['type'], $row['server'], $row['subscription']], 'a renewal names no server of its own: its service\'s');
        self::assertSame(['id' => $this->walletMethod()->id, 'label' => $this->walletMethod()->label, 'kind' => 'instant', 'min_amount' => null, 'max_amount' => null, 'currency' => 'IRT', 'currency_amount' => null], $row['payments'][0]['method']);
        self::assertStringStartsWith('wallet-tx-', (string) $renewal->payments()->value('reference'), 'the shop keeps its own reference of the wallet line');
        self::assertNull($row['payments'][0]['reference'], 'which is no gateway\'s tracking code to quote');
    }

    public function testTheListIsNarrowedToAStateAndAKind(): void
    {
        $bought = $this->purchaseOrder($this->customer, $this->plan, $this->server);
        $topUp = $this->topUpOrder($this->customer, '50000.00');
        $paidTopUp = $this->topUpOrder($this->customer, '20000.00');
        $this->paidByCard($paidTopUp, $this->card);

        $ids = fn(string $query): array => array_column($this->decode($this->get($this->storeApi($this->website, "/orders?{$query}")))['orders'], 'id');

        self::assertSame([$topUp->id, $bought->id], $ids('status=pending'));
        self::assertSame([$paidTopUp->id, $topUp->id], $ids('type=wallet_topup'));
        self::assertSame([$topUp->id], $ids('status=pending&type=wallet_topup'));
        self::assertSame([$paidTopUp->id, $topUp->id, $bought->id], array_column($this->decode($this->unchecked()->get($this->storeApi($this->website, '/orders?status=lost&type=gift')))['orders'], 'id'), 'no such state or kind: no filter');
    }
}
