<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Actor;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Input;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * The orders screen: status tabs and the stuck queue, filters, search and the sold total; retrying a stalled delivery and
 * cancelling an unpaid order with its open payments, the customer told as a reply to their receipt.
 */
final class AdminOrdersApiTest extends HttpTestCase
{
    private User $ali;
    private PaymentMethod $card;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->withoutQr();
        $this->telegram();
        $this->loginAsAdmin();

        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali_r']);
        $this->card = $this->cardMethod();
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $this->server);
    }

    public function testTheListFiltersSearchesAndCountsTheStuckOnes(): void
    {
        $sara = $this->customer(['telegram_id' => 1002, 'first_name' => 'Sara']);
        $bought = $this->buy($this->ali, $this->plan, $this->server);
        $renewal = $this->paid($this->purchaseOrder($this->ali, $this->plan, $this->server, ['type' => OrderType::Renewal, 'server_id' => null, 'subscription_id' => $bought->subscription_id, 'status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد.', 'renewal_method' => RenewalMethod::ResetTraffic]));
        $topUp = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '20000.00'), $this->card))->order;
        $walkedAway = $this->purchaseOrder($sara, $this->plan, $this->server);

        $data = $this->decode($this->get('/api/admin/orders'));
        self::assertSame([$walkedAway->id, $topUp?->id, $renewal->id, $bought->id], array_column($data['orders'], 'id'), 'newest first');
        self::assertSame(4, $data['meta']['total']);
        self::assertSame(1, $data['meta']['stuck'], "what the dashboard's attention card and the sidebar count");
        self::assertSame([2, '100000.00'], [$data['meta']['sold'], $data['meta']['sold_amount']], 'what the list sold: the failed renewal too, its money taken');

        $row = $data['orders'][3];
        self::assertSame(['purchase', 'fulfilled', '50000.00'], [$row['type'], $row['status'], $row['amount']]);
        self::assertSame(['id' => $this->ali->id, 'name' => 'Ali', 'username' => 'ali_r', 'telegram_id' => 1001, 'email' => null], $row['user']);
        self::assertSame(['id' => $this->plan->id, 'name' => 'Basic'], $row['plan']);
        self::assertSame(['id' => $this->server->id, 'name' => 'Berlin'], $row['server']);
        self::assertSame(['id' => $bought->subscription_id, 'name' => 'ali_r_1', 'status' => 'active'], $row['subscription']);
        self::assertSame([['paid', 'wallet', $this->walletMethod()->label]], array_map(static fn(array $payment): array => [$payment['status'], $payment['gateway'], $payment['method']], $row['payments']));
        self::assertNotNull($row['paid_at']);
        self::assertNotNull($row['fulfilled_at']);
        self::assertSame(['retry' => false, 'cancel' => false], $row['actions']);
        self::assertNull($row['renewal_method'], 'a purchase is renewed by none');

        $renewed = $data['orders'][2];
        self::assertSame(['id' => $this->server->id, 'name' => 'Berlin'], $renewed['server'], 'a renewal is where its service is');
        self::assertSame('reset_traffic', $renewed['renewal_method'], 'how it renews');
        self::assertSame('پنل جواب نداد.', $renewed['notes']);
        self::assertSame(['retry' => true, 'cancel' => false], $renewed['actions'], 'stuck: delivered again from here');
        self::assertSame(['retry' => false, 'cancel' => true], $data['orders'][0]['actions']);
        self::assertSame([], $data['orders'][0]['payments'], 'a checkout the customer walked away from');

        $ids = fn(string $query): array => array_column($this->decode($this->get("/api/admin/orders?{$query}"))['orders'], 'id');
        self::assertSame([$renewal->id], $ids('status=failed'));
        self::assertSame([$renewal->id], $ids('status=stuck'));
        self::assertSame([$walkedAway->id, $topUp?->id], $ids('status=pending'));
        self::assertSame([$topUp?->id], $ids('type=wallet_topup'));
        self::assertSame([$walkedAway->id, $bought->id], $ids('type=purchase'));
        self::assertSame([$bought->id], $ids('search=' . urlencode('#' . $bought->id)));
        self::assertSame([$walkedAway->id], $ids('search=Sara'), 'by the customer');
        self::assertSame([$renewal->id, $bought->id], $ids('search=ali_r_1'), 'by the service\'s name on the panel');
        self::assertSame([$walkedAway->id, $renewal->id, $bought->id], $ids('search=Basic'), 'by the plan');
    }

    public function testTheStuckTabHoldsWhatWasPaidAndNotDelivered(): void
    {
        $failed = $this->paid($this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد.']));
        $neverStarted = $this->paid($this->topUpOrder($this->ali, '50000.00', ['status' => OrderStatus::Paid]));
        $claimed = $this->paid($this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Processing]));
        $this->paid($this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled]));
        $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $stuck = function (): array {
            $data = $this->decode($this->get('/api/admin/orders?status=stuck'));

            return [array_column($data['orders'], 'id'), $data['meta']['stuck']];
        };

        self::assertSame([[$failed->id], 1], $stuck(), 'the others may still be on their way');

        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES));
        self::assertSame([[$claimed->id, $neverStarted->id, $failed->id], 3], $stuck(), 'nobody is delivering them');
        self::assertSame([$neverStarted->id], array_column($this->decode($this->get('/api/admin/orders?status=stuck&type=wallet_topup'))['orders'], 'id'), 'narrowed like any tab');
    }

    public function testAnOrderWhoseMoneyWentBackIsStuckNowhere(): void
    {
        // As an older release left one: its delivery failed and the payment that paid it was refunded, the order left failed.
        $givenBack = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد.']);
        $this->cardPayment($givenBack, $this->card, ['status' => PaymentStatus::Refunded, 'paid_at' => now()]);
        $owed = $this->paid($this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد.']));

        $tab = $this->decode($this->get('/api/admin/orders?status=stuck'));
        self::assertSame([[$owed->id], 1], [array_column($tab['orders'], 'id'), $tab['meta']['stuck']], 'nothing is owed for what was given back');
        self::assertSame(1, $this->decode($this->get('/api/admin/queues'))['queues']['stuck_orders'], "the sidebar's count");
        self::assertSame(1, $this->decode($this->get('/api/admin/dashboard'))['attention']['stuck_orders'], "the dashboard's");

        $actions = array_column($this->decode($this->get('/api/admin/orders'))['orders'], 'actions', 'id');
        self::assertSame(['retry' => false, 'cancel' => false], $actions[$givenBack->id]);
        self::assertSame(['retry' => true, 'cancel' => false], $actions[$owed->id], 'what is counted is what support can act on');

        $refused = $this->postJson("/api/admin/orders/{$givenBack->id}/retry");
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(['مبلغ این سفارش بازپرداخت شده است؛ چیزی برای تحویل نمانده.'], $this->decode($refused)['errors']['status']);
    }

    public function testTheListNarrowsToTheShopsDaysAndSaysWhatItSold(): void
    {
        // 20:00 UTC on the 5th is 23:30 on the 5th in Tehran; 21:00 UTC is already 00:30 on the 6th there.
        Carbon::setTestNow(Carbon::parse('2026-10-05 20:00:00', 'UTC'));
        $fifth = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled]);
        Carbon::setTestNow(Carbon::parse('2026-10-05 21:00:00', 'UTC'));
        $bought = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled]);
        $charged = $this->topUpOrder($this->ali, '20000.00', ['status' => OrderStatus::Fulfilled]);
        $unpaid = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $dropped = $this->topUpOrder($this->ali, '5000.00', ['status' => OrderStatus::Cancelled]);
        Carbon::setTestNow(Carbon::parse('2026-10-06 21:00:00', 'UTC'));
        $seventh = $this->topUpOrder($this->ali, '7000.00', ['status' => OrderStatus::Fulfilled]);
        Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
        $list = fn(string $query): array => $this->decode($this->get("/api/admin/orders?{$query}"));
        $ids = static fn(array $data): array => array_column($data['orders'], 'id');

        $sixth = $list('from=2026-10-06&to=2026-10-06');
        self::assertSame([$dropped->id, $unpaid->id, $charged->id, $bought->id], $ids($sixth), "the shop's day, not UTC's");
        self::assertSame([2, '70000.00'], [$sixth['meta']['sold'], $sixth['meta']['sold_amount']], 'its sales alone: not the unpaid, not the cancelled');
        self::assertSame([1, '20000.00'], [($topUps = $list('from=2026-10-06&to=2026-10-06&type=wallet_topup'))['meta']['sold'], $topUps['meta']['sold_amount']], 'of what the list shows');

        self::assertSame([$seventh->id, $dropped->id, $unpaid->id, $charged->id, $bought->id], $ids($list('from=2026-10-06')), 'from a day on');
        self::assertSame([$fifth->id], $ids($list('to=2026-10-05')), 'up to a day');
        $this->unchecked(); // bounds no panel sends: its date picker gives dates
        $all = $list('from=2026-02-31&to=never');
        self::assertCount(6, $all['orders'], 'a bound that is no date is no bound');
        self::assertSame([4, '127000.00'], [$all['meta']['sold'], $all['meta']['sold_amount']]);
    }

    /**
     * What the list sold is what its orders kept, as the daily report and loyalty count it: an order paid and not given
     * back — a failed delivery's too —, less the share a service's delete gave back of it; each row its whole amount and
     * that share, so the rows add up to it.
     */
    public function testWhatTheListSoldIsWhatItsOrdersKept(): void
    {
        $partly = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'refunded_amount' => '20000.00']);
        $failed = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Failed]);
        $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Refunded]);
        $settled = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'refunded_amount' => '0.00']);

        $data = $this->decode($this->get('/api/admin/orders'));

        self::assertSame([3, '130000.00'], [$data['meta']['sold'], $data['meta']['sold_amount']], '30,000 kept of the first, the failed one whole, the refunded one none');
        $rows = array_column($data['orders'], null, 'id');
        self::assertSame(['50000.00', '20000.00'], [$rows[$partly->id]['amount'], $rows[$partly->id]['refunded_amount']], 'its own row its whole amount, and what went back of it');
        self::assertSame(['0.00', '0.00'], [$rows[$failed->id]['refunded_amount'], $rows[$settled->id]['refunded_amount']], 'none given back: 0');
        self::assertSame($data['meta']['sold_amount'], Money::add(Money::subtract($rows[$partly->id]['amount'], $rows[$partly->id]['refunded_amount']), Money::add($rows[$failed->id]['amount'], Money::subtract($rows[$settled->id]['amount'], $rows[$settled->id]['refunded_amount']))), 'the sold rows add up to the total');
    }

    public function testOneOrderIsReadAsTheListShowsIt(): void
    {
        $bought = $this->buy($this->ali, $this->plan, $this->server);

        $listed = $this->decode($this->get('/api/admin/orders'))['orders'][0];
        self::assertSame(['order' => $listed], $this->decode($this->get("/api/admin/orders/{$bought->id}")));
        self::assertSame(404, $this->get('/api/admin/orders/999999')->getStatusCode());
    }

    public function testExtraTrafficAndTimeAreOrdersOfTheirOwnSayingWhatTheyBring(): void
    {
        $bought = $this->buy($this->ali, $this->plan, $this->server);
        $service = Subscription::query()->sole();
        $traffic = $this->paidExtra($service, ExtraKind::Traffic, 10, '20000');
        $time = $this->paidExtra($service, ExtraKind::Time, 7, '7000');

        $data = $this->decode($this->get('/api/admin/orders'));
        $rows = array_column($data['orders'], null, 'id');
        self::assertSame(['extra_traffic', 10 * Traffic::GIGABYTE, null], [$rows[$traffic->id]['type'], $rows[$traffic->id]['traffic_bytes'], $rows[$traffic->id]['days']]);
        self::assertSame(['extra_time', null, 7], [$rows[$time->id]['type'], $rows[$time->id]['traffic_bytes'], $rows[$time->id]['days']]);
        self::assertSame(
            [['id' => $this->plan->id, 'name' => 'Basic'], ['id' => $this->server->id, 'name' => 'Berlin'], $bought->subscription_id],
            [$rows[$traffic->id]['plan'], $rows[$traffic->id]['server'], $rows[$traffic->id]['subscription']['id']],
            'its service, where that is, and its plan',
        );
        self::assertSame([null, null], [$rows[$bought->id]['traffic_bytes'], $rows[$bought->id]['days']], 'a purchase brings neither');
        self::assertSame([3, '77000.00'], [$data['meta']['sold'], $data['meta']['sold_amount']], 'sales like any other');

        $ids = fn(string $query): array => array_column($this->decode($this->get("/api/admin/orders?{$query}"))['orders'], 'id');
        self::assertSame([$traffic->id], $ids('type=extra_traffic'));
        self::assertSame([$time->id], $ids('type=extra_time'));
    }

    public function testAFailedDeliveryIsRetriedAndTheCustomerHearsOnlyWhenItWorked(): void
    {
        $this->server->forceFill(['is_active' => false])->save();
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->card));
        $this->postJson("/api/admin/payments/{$payment->id}/approve");
        $order = $this->decode($this->get('/api/admin/orders'))['orders'][0];
        self::assertSame('failed', $order['status']);
        self::assertNotNull($order['notes'], 'the admin sees why');
        self::assertTrue($order['actions']['retry']);

        // Still off: it fails again — the admin's problem, not news for the customer.
        $this->telegram()->reset();
        $retried = $this->decode($this->postJson("/api/admin/orders/{$order['id']}/retry"))['order'];
        self::assertSame('failed', $retried['status']);
        self::assertSame([], $this->telegram()->calls(), 'no second "it failed"');

        // Back on: delivered, and the service goes out as a reply to the receipt.
        $this->server->forceFill(['is_active' => true])->save();
        $response = $this->postJson("/api/admin/orders/{$order['id']}/retry");
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $retried = $this->decode($response)['order'];
        self::assertSame('fulfilled', $retried['status']);
        self::assertSame('ali_r_1', $retried['subscription']['name'] ?? null);
        self::assertNull($retried['notes']);
        self::assertCount(1, FakeProvider::$created);
        self::assertSame([self::text(BotText::PaySuccess, $this->service(ServiceCard::class)->values(Subscription::query()->sole()))], $this->telegram()->sentTo(1001));
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0));

        self::assertSame(422, $this->postJson("/api/admin/orders/{$order['id']}/retry")->getStatusCode(), 'delivered: nothing to retry');
    }

    public function testAFailedDeliveryIsSaidAsItsReaderMayReadIt(): void
    {
        $bot = $this->agentBot();
        $order = CurrentBot::run($bot, fn(): Order => $this->purchaseOrder($this->customer(['telegram_id' => 1009]), $this->plan([], $this->server), $this->server, [
            'status' => OrderStatus::Failed,
            'notes' => 'سرور در دسترس نبود.',
            'diagnosis' => 'پنل جواب نداد (تایم‌اوت).',
        ]));

        $this->openShop($bot);
        self::assertSame('پنل جواب نداد (تایم‌اوت).', $this->decode($this->get("/api/admin/orders/{$order->id}"))['order']['notes'], "the owner, who runs the servers, reads the diagnosis — in an agent's shop too");

        $this->loginAsAgent($bot);
        self::assertSame('سرور در دسترس نبود.', $this->decode($this->get("/api/agent/orders/{$order->id}"))['order']['notes'], 'the agent reads the word: nothing of the panel');
    }

    public function testAnOrderPaidButNeverDeliveredCanBeRetriedOnceNobodyIsOnIt(): void
    {
        // The money is in, and the process that was to deliver died before it started.
        $order = $this->topUpOrder($this->ali, '50000.00', ['status' => OrderStatus::Paid]);
        $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        self::assertFalse($this->decode($this->get('/api/admin/orders'))['orders'][0]['actions']['retry'], 'a delivery may still be on its way');
        self::assertSame(422, $this->postJson("/api/admin/orders/{$order->id}/retry")->getStatusCode());

        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES + 1));
        self::assertTrue($this->decode($this->get('/api/admin/orders'))['orders'][0]['actions']['retry']);
        $retried = $this->decode($this->postJson("/api/admin/orders/{$order->id}/retry"))['order'];

        self::assertSame('fulfilled', $retried['status']);
        self::assertSame('50000.00', $this->ali->balance(), 'delivered once');
        self::assertSame([self::text(BotText::WalletCharged, ['balance' => Messages::balance('50000.00')])], $this->telegram()->sentTo(1001));
    }

    public function testAnUnpaidOrderIsCancelledWithItsPaymentsAndTheCustomerIsTold(): void
    {
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $older = $this->cardPayment($order, $this->card);
        $receipt = $this->receipt($this->cardPayment($order, $this->card));

        $response = $this->postJson("/api/admin/orders/{$order->id}/cancel", ['note' => 'سفارش تکراری بود']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['order'];
        self::assertSame(['cancelled', 'سفارش تکراری بود'], [$row['status'], $row['notes']]);
        self::assertSame(['cancelled', 'cancelled'], array_column($row['payments'], 'status'));
        self::assertSame([$receipt->id, $older->id], array_column($row['payments'], 'id'));
        self::assertSame(self::ADMIN_USERNAME, $receipt->refresh()->reviewer);
        self::assertSame([self::text(BotText::OrderCancelledByAdmin, [
            'order' => $order->id,
            'note' => self::text(BotText::AdminNote, ['comment' => 'سفارش تکراری بود']),
        ])], $this->telegram()->sentTo(1001), 'told once, about the newest payment');
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0), 'a reply to its receipt');
    }

    /** The orders screen's cancel drops every open payment, a receipt in review too — whichever payment is the newest. */
    public function testCancellingTheOrderDropsAReceiptInReviewToo(): void
    {
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $receipt = $this->receipt($this->cardPayment($order, $this->card));
        $newer = $this->cardPayment($order, $this->cardMethod('کارت دوم'));

        $row = $this->decode($this->postJson("/api/admin/orders/{$order->id}/cancel", []))['order'];

        self::assertSame('cancelled', $row['status']);
        self::assertSame([PaymentStatus::Cancelled, PaymentStatus::Cancelled], [$receipt->refresh()->status, $newer->refresh()->status]);
    }

    public function testAnOrderNobodyStartedPayingIsCancelledQuietly(): void
    {
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server);

        $row = $this->decode($this->postJson("/api/admin/orders/{$order->id}/cancel", []))['order'];

        self::assertSame(['cancelled', OrderService::NOTE_CANCELLED_BY_SUPPORT], [$row['status'], $row['notes']]);
        self::assertSame([], $this->telegram()->calls());
    }

    public function testOnlyAnUnpaidOrderIsCancelledAndTheNoteIsCheckedFirst(): void
    {
        $bought = $this->buy($this->ali, $this->plan, $this->server);
        $response = $this->postJson("/api/admin/orders/{$bought->id}/cancel", []);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['status' => ['این سفارش پرداخت شده است و لغو نمی‌شود؛ برای برگرداندن مبلغ، پرداختش را بازپرداخت کنید.']], $this->decode($response)['errors']);

        $open = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $payment = $this->cardPayment($open, $this->card);
        $response = $this->postJson("/api/admin/orders/{$open->id}/cancel", ['note' => str_repeat('ا', Input::NOTE_MAX + 1)]);
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('note', $this->decode($response)['errors']);
        self::assertSame([OrderStatus::Pending, PaymentStatus::Pending], [$open->refresh()->status, $payment->refresh()->status], 'nothing changed');

        self::assertSame(404, $this->postJson('/api/admin/orders/999/cancel', [])->getStatusCode());
        self::assertSame(OrderStatus::Fulfilled, Order::query()->findOrFail($bought->id)->status);
    }

    public function testAnOrderPaidInTheSameMomentIsRefusedNotSaidCancelled(): void
    {
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        // A receipt in review, which paying the order another way leaves for support (PaymentService::settle()).
        $inReview = $this->receipt($this->cardPayment($order, $this->card));
        $admin = Actor::groupAdmin($this->customer(['telegram_id' => 1002, 'role' => 'admin']));
        $seen = Order::query()->with('payments')->findOrFail($order->id);
        // Paid another way after the screen read it: its wallet, at the same moment.
        Order::query()->whereKey($order->id)->update(['status' => OrderStatus::Paid->value]);

        try {
            $this->service(OrderActions::class)->cancel($seen, $admin, null);
            self::fail('a paid order is not cancelled');
        } catch (ValidationException $e) {
            self::assertSame(['status' => ['این سفارش پرداخت شده است و لغو نمی‌شود؛ برای برگرداندن مبلغ، پرداختش را بازپرداخت کنید.']], $e->errors());
        }
        self::assertSame(OrderStatus::Paid, $order->refresh()->status);
        $inReview->refresh();
        self::assertSame([PaymentStatus::AwaitingReview, null], [$inReview->status, $inReview->reviewer], 'refused, so nothing of it dropped: its receipt still support\'s to look at');
        self::assertSame([], $this->telegram()->calls(), 'the customer told nothing');
    }

    public function testARefusalSaysWhatTheOrderCameTo(): void
    {
        $refusal = function (Order $order, string $action): string {
            $response = $this->postJson("/api/admin/orders/{$order->id}/{$action}", $action === 'cancel' ? [] : null);
            self::assertSame(422, $response->getStatusCode(), $action);

            return $this->decode($response)['errors']['status'][0];
        };
        // Bought first: a purchase takes up the customer's open order of the same plan.
        $delivered = $this->buy($this->ali, $this->plan, $this->server);
        $open = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $cancelled = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Cancelled]);
        $refunded = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Refunded]);
        $delivering = $this->paid($this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Processing]));

        // Cancelled elsewhere a moment ago — another tab, the bot's checkout expiring —: the refusal says so, not the rule.
        self::assertSame('این سفارش لغو شده است.', $refusal($cancelled, 'cancel'));
        self::assertSame('مبلغ این سفارش بازپرداخت شده است.', $refusal($refunded, 'cancel'));
        self::assertSame('این سفارش هنوز پرداخت نشده است.', $refusal($open, 'retry'));
        self::assertSame('این سفارش لغو شده است.', $refusal($cancelled, 'retry'));
        self::assertSame('این سفارش تحویل شده است.', $refusal($delivered, 'retry'));
        self::assertSame('تحویل این سفارش در جریان است؛ اگر تا چند دقیقه دیگر تمام نشد، دوباره امتحان کنید.', $refusal($delivering, 'retry'));
    }

    /**
     * A renewal ahead replaced by a newer one onto another plan: the replaced one names the renewal that replaced it, that
     * one the renewals it replaced and the plan it moved the service from — its payment as well —, read once for the
     * whole page however many services renewed so (no read a row).
     */
    public function testARenewalSaysWhatItReplacedAndThePlanItLeft(): void
    {
        $gold = $this->plan(['name' => 'Gold', 'price' => '80000.00'], $this->server);
        $first = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $second = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2'));
        $ahead = $this->renewing($first, $this->plan);
        $replacing = $this->renewing($first, $gold);
        $otherAhead = $this->renewing($second, $this->plan);
        $otherReplacing = $this->renewing($second, $this->plan);
        self::assertSame([$replacing->id, $otherReplacing->id], [$ahead->refresh()->replaced_by, $otherAhead->refresh()->replaced_by]);

        $lookups = 0;
        $data = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$lookups): void {
            $lookups += preg_match('/replaced_by["`]? in /', $query->sql);
        }, fn(): array => $this->decode($this->get('/api/admin/orders?type=renewal')));
        self::assertSame(1, $lookups, 'the renewals replaced read once for the page');
        $rows = array_column($data['orders'], null, 'id');
        self::assertSame([$replacing->id, [], null], [$rows[$ahead->id]['replaced_by'], $rows[$ahead->id]['replaced'], $rows[$ahead->id]['plan_was']], 'replaced, its money kept: it says by which');
        self::assertSame([null, [$ahead->id], ['id' => $this->plan->id, 'name' => 'Basic']], [$rows[$replacing->id]['replaced_by'], $rows[$replacing->id]['replaced'], $rows[$replacing->id]['plan_was']], 'the renewal that replaced it, onto Gold from Basic');
        self::assertSame(['id' => $gold->id, 'name' => 'Gold'], $rows[$replacing->id]['plan']);
        self::assertSame([null, [$otherAhead->id], null], [$rows[$otherReplacing->id]['replaced_by'], $rows[$otherReplacing->id]['replaced'], $rows[$otherReplacing->id]['plan_was']], 'on its own plan: none left');
        self::assertSame(['order' => $rows[$replacing->id]], $this->decode($this->get("/api/admin/orders/{$replacing->id}")), 'one order read as the list shows it');

        $payment = $this->decode($this->get('/api/admin/payments/' . $replacing->payments()->sole()->id))['payment']['order'];
        self::assertSame([null, [$ahead->id], 'Basic'], [$payment['replaced_by'], $payment['replaced'], $payment['plan_was']]);
        $payment = $this->decode($this->get('/api/admin/payments/' . $ahead->payments()->sole()->id))['payment']['order'];
        self::assertSame([$replacing->id, [], null], [$payment['replaced_by'], $payment['replaced'], $payment['plan_was']]);
        // The payments screen reads them once for its page too, its rows' orders' as the orders screen's.
        $lookups = 0;
        $payments = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$lookups): void {
            $lookups += preg_match('/replaced_by["`]? in /', $query->sql);
        }, fn(): array => $this->decode($this->get('/api/admin/payments')));
        self::assertSame(1, $lookups, 'the renewals replaced read once for the payments page');
        $byOrder = array_column(array_column($payments['payments'], 'order'), 'replaced', 'id');
        self::assertSame([[$ahead->id], [], [$otherAhead->id], []], [$byOrder[$replacing->id], $byOrder[$ahead->id], $byOrder[$otherReplacing->id], $byOrder[$otherAhead->id]]);

        // The plan it left deleted since: no plan to name.
        $replacing->forceFill(['plan_was' => 999_999])->save();
        self::assertNull($this->decode($this->get("/api/admin/orders/{$replacing->id}"))['order']['plan_was']);
    }

    /** A renewal of `$service` on `$plan` from the wallet, its checkout having shown the renewals ahead it replaces. */
    private function renewing(Subscription $service, Plan $plan): Order
    {
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openRenewal($service->user, $service, $plan, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    /** The order's money in: a card payment of it, paid. */
    private function paid(Order $order): Order
    {
        $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        return $order;
    }
}
