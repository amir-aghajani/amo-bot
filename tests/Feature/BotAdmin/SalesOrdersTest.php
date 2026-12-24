<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftNotGivenException;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Tests\BotTestCase;
use Tests\Support\GiftRows;

/**
 * «🛒 سفارش‌ها» in the bot's management (Telegram\Admin\Sections\Sales): the stuck tab with its count, an order's page
 * with its payments, a failed delivery retried until it is delivered, an unpaid order cancelled with a note typed for the
 * customer, and the list narrowed by type, days, a customer and a search — each through the panel's own routes.
 */
final class SalesOrdersTest extends BotTestCase
{
    use GiftRows;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->withoutQr();
        $this->ali = $this->customer(['first_name' => 'Ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $this->server);
    }

    public function testAnOrderOpenedAfreshFromTheShopsListGoesBackThereWhateverACustomersListSaidBefore(): void
    {
        $this->owner();
        $order = $this->topUpOrder($this->ali, '50000.00');

        $this->send($this->tap(Nav::to('orv', 'show', $order->id, 'from.uslo'), chat: 7001));
        self::assertContains(Nav::to('uslo'), $this->callbacks(0), 'from the customer\'s orders: back there');
        $this->send($this->tap(Nav::to('orv', 'show', $order->id), chat: 7001));
        self::assertContains(Nav::to('uslo'), $this->callbacks(0), 'its own buttons keep it');

        $this->send($this->tap(Nav::to('orv', 'show', $order->id, 'from.or'), chat: 7001));
        self::assertContains(Nav::to('or'), $this->callbacks(0), 'opened again from the shop\'s list: back to the list');
        self::assertNotContains(Nav::to('uslo'), $this->callbacks(0));
    }

    public function testAStuckOrderIsRetriedUntilItIsDelivered(): void
    {
        $this->owner();
        $this->server->forceFill(['is_active' => false])->save();
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->cardMethod()));
        $this->service(PaymentActions::class)->approve($payment, $this->panelActor());
        $order = $payment->order()->sole();
        self::assertSame(OrderStatus::Failed, $order->status, 'paid, and its delivery failed');

        $this->send($this->tap(Nav::to('hl'), chat: 7001));
        self::assertContains(Nav::to('or'), $this->callbacks(0), 'the sales menu leads to the orders');

        $this->send($this->tap(Nav::to('or'), chat: 7001));
        self::assertContains('🆘 نیازمند رسیدگی (۱)', $this->buttonLabels(0), 'the stuck tab counts what waits');
        $this->send($this->tap(Nav::to('or', 'f', 'status', 'stuck'), chat: 7001));
        self::assertContains(Nav::to('orv', 'show', $order->id, 'from.or'), $this->callbacks(0), 'opened afresh from the list');

        $this->send($this->tap(Nav::to('orv', 'show', $order->id), chat: 7001));
        self::assertStringContainsString('سفارش ' . Fmt::id($order->id), $this->said()[0]);
        self::assertStringContainsString('تحویل انجام نشد', $this->said()[0], 'why it is stuck, said first');

        self::assertContains(Nav::to('pyv', 'show', $payment->id, 'from.orv.' . $order->id), $this->callbacks(0), 'its payment, on its own screen, its way back the order');
        self::assertContains(Nav::to('orv', 'rt', $order->id), $this->callbacks(0));
        self::assertNotContains(Nav::to('orv', 'cx', $order->id), $this->callbacks(0), 'paid: not cancelled here');

        $this->send($this->tap(Nav::to('orv', 'rt', $order->id), chat: 7001));
        self::assertStringContainsString('باز هم تحویل نشد', (string) $this->popup());
        self::assertSame(OrderStatus::Failed, $order->refresh()->status);

        $this->server->forceFill(['is_active' => true])->save();
        $this->send($this->tap(Nav::to('orv', 'rt', $order->id), chat: 7001));
        self::assertStringContainsString('تحویل داده شد', (string) $this->popup());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, 'delivered through the panel\'s route');
        self::assertContains(Nav::to('sbv', 'show', (int) $order->subscription_id, 'from.orv.' . $order->id), $this->callbacks($this->windowCall()), 'the service it made, its way back the order');
        self::assertNotContains(Nav::to('orv', 'rt', $order->id), $this->callbacks($this->windowCall()), 'delivered: nothing to retry');
    }

    public function testAnAdminCancelsAnUnpaidOrderWithANoteForTheCustomer(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $this->cardPayment($order, $this->cardMethod());

        $this->send($this->tap(Nav::to('orv', 'show', $order->id), chat: 7100));
        self::assertContains(Nav::to('orv', 'cx', $order->id), $this->callbacks(0));

        $this->send($this->tap(Nav::to('orv', 'cx', $order->id), chat: 7100));
        self::assertStringContainsString('لغو شود؟', $this->said()[0], 'asked first');
        self::assertStringContainsString('مشتری پرداختی را شروع کرده بود', $this->said()[0], 'in the panel\'s words');
        self::assertSame(OrderStatus::Pending, $order->refresh()->status);

        $this->send($this->tap($this->marked(Nav::to('orv', 'cxn', $order->id)), chat: 7100));
        self::assertStringContainsString('توضیح برای مشتری', $this->said()[0]);

        $this->send($this->message('سفارش تکراری بود', chat: 7100));
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status, 'cancelled through the panel\'s route');
        self::assertStringContainsString('سفارش تکراری بود', (string) $order->notes);
        self::assertStringContainsString('لغو شد', implode("\n", $this->said()));
        self::assertNotContains(Nav::to('orv', 'cx', $order->id), $this->callbacks($this->windowCall()), 'cancelled: no cancelling again');
    }

    public function testTheSalesTotalSaysItIsCountedAfterRefundsAsThePanelDoes(): void
    {
        $this->owner();
        $this->buy($this->ali, $this->plan, $this->server);
        $this->topUpOrder($this->ali, '20000.00');

        $this->send($this->tap(Nav::to('or'), chat: 7001));

        self::assertStringContainsString('💰 ۱ سفارش فروخته‌شده · جمع ' . Fmt::money('50000') . ' (بعد از بازپرداخت)', $this->said()[0], 'the unpaid top-up not counted');
    }

    /**
     * A renewal ahead replaced by a newer one onto another plan: the replaced one says by which order (its money kept),
     * the newer one which it replaced and the plan it moved the service from, as the panel's dialog does; each leads to
     * the other, whose way back is the order it was opened from — never two orders sending back to each other.
     */
    public function testARenewalSaysWhichReplacedItAndThePlanItLeftAndLeadsThere(): void
    {
        $this->owner();
        $gold = $this->plan(['name' => 'Gold', 'price' => '80000.00'], $this->server);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $ahead = $this->renewing($service, $this->plan);
        $replacing = $this->renewing($service, $gold);
        self::assertSame($replacing->id, $ahead->refresh()->replaced_by);

        $this->send($this->tap(Nav::to('orv', 'show', $ahead->id, 'from.or'), chat: 7001));
        self::assertStringContainsString('جایگزین‌شده با: سفارش ' . Fmt::id($replacing->id) . ' — مبلغش برنگشت', Fmt::plain($this->said()[0]));
        self::assertStringNotContainsString('←', $this->said()[0], 'on its own plan');
        self::assertContains(Nav::to('orv', 'show', $replacing->id, 'from.orv.' . $ahead->id), $this->callbacks(0), 'the order that replaced it, its way back this one');

        $this->send($this->tap(Nav::to('orv', 'show', $replacing->id, 'from.orv.' . $ahead->id), chat: 7001));
        $card = Fmt::plain($this->said()[0]);
        self::assertStringContainsString('جایگزین سفارش: ' . Fmt::id($ahead->id), $card);
        self::assertStringContainsString('پلن: ' . Fmt::name('Basic') . ' ← ' . Fmt::name('Gold'), $card, 'the plan it left, then its own, each set apart');
        self::assertContains(Nav::to('orv', 'show', $ahead->id), $this->callbacks(0), 'to the one it was opened from: no mark, that one keeps its own way back');

        $this->send($this->tap(Nav::to('orv', 'show', $ahead->id), chat: 7001));
        self::assertContains(Nav::to('or'), $this->callbacks(0), 'and from there back to the list, not to the newer order again');
        self::assertNotContains(Nav::to('orv', 'show', $replacing->id), $this->callbacks(0));
    }

    /** A replaced renewal refunded since: its card no longer says its money stayed with the shop, but came back. */
    public function testAReplacedRenewalRefundedSinceSaysItsMoneyCameBack(): void
    {
        $this->owner();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $ahead = $this->renewing($service, $this->plan);
        $replacing = $this->renewing($service, $this->plan);
        self::assertTrue($this->service(PaymentService::class)->refund($ahead->payments()->sole(), 'admin', null));
        self::assertSame(OrderStatus::Refunded, $ahead->refresh()->status);

        $this->send($this->tap(Nav::to('orv', 'show', $ahead->id, 'from.or'), chat: 7001));
        $card = Fmt::plain($this->said()[0]);
        self::assertStringContainsString('جایگزین‌شده با: سفارش ' . Fmt::id($replacing->id) . ' — مبلغش با بازپرداخت برگشت', $card);
        self::assertStringNotContainsString('مبلغش برنگشت', $card);
    }

    /** What an order was promised with it («هدیه همراه خرید») and what became of each, and one given up on given again. */
    public function testAnOrderSaysItsGiftsAndGivesAgainOneThatWasNotGiven(): void
    {
        $this->owner();
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'paid_at' => now()]);
        $free = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '0.00', 'pricing' => OrderPricing::Gift, 'paid_at' => now()]);
        $code = $this->discountCode('GIFT-ABC234', overrides: ['ends_at' => now()->addDays(30)]);
        $offer = $this->giftOfferRow('نوروز', [
            ['kind' => GiftKind::Days, 'amount' => '5'],
            ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 30],
            ['kind' => GiftKind::Service, 'plan_id' => $this->plan->id],
            ['kind' => GiftKind::Wallet, 'amount' => '20000'],
            ['kind' => GiftKind::Wallet, 'amount' => '10000'],
        ]);
        [$days, $codes, $service, $failed, $void] = $offer->items->all();
        $this->orderGiftRow($order, $days);
        $this->orderGiftRow($order, $codes, columns: ['percent' => true, 'discount_code_id' => $code->id]);
        $this->orderGiftRow($order, $service, columns: ['plan_name' => 'Basic', 'gift_order_id' => $free->id, 'worth' => '50000.00']);
        $waiting = $this->orderGiftRow($order, $failed, OrderGiftStatus::Void, ['reason' => GiftVoid::Failed]);
        $this->orderGiftRow($order, $void, OrderGiftStatus::Void, ['reason' => GiftVoid::Used]);

        $this->send($this->tap(Nav::to('orv', 'show', $order->id), chat: 7001));
        $card = Fmt::plain($this->said()[0]);
        self::assertStringContainsString("• ۵ روز زمان اضافه · نوروز\n✅ داده شد", $card);
        self::assertStringContainsString('✅ داده شد · کد GIFT-ABC234 تا ' . Fmt::plain(Fmt::date($code->ends_at?->toIso8601String())), $card);
        self::assertStringContainsString("• سرویس رایگان «Basic» · نوروز · به ارزش ۵۰٬۰۰۰ تومان\n✅ داده شد", $card);
        self::assertStringContainsString("• ۲۰٬۰۰۰ تومان شارژ کیف پول · نوروز\n🆘 داده نشد: " . GiftVoid::Failed->label(), $card, 'given up on: support\'s to give, why in its own words');
        self::assertStringContainsString("• ۱۰٬۰۰۰ تومان شارژ کیف پول · نوروز\n❌ داده نشد: " . GiftVoid::Used->label(), $card, 'never to be given');
        self::assertContains(Nav::to('orv', 'show', $free->id, 'from.orv.' . $order->id), $this->callbacks(0), 'the free service\'s own order, its way back this one');
        $again = array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, Nav::to('orv', 'gv'))));
        self::assertSame([Nav::to('orv', 'gv', $order->id, $waiting->id)], $again, 'only the one that can be given');

        // The free service's own order says what it came with, and leads there.
        $this->send($this->tap(Nav::to('orv', 'show', $free->id), chat: 7001));
        self::assertStringContainsString('هدیه همراه: سفارش ' . Fmt::id($order->id), Fmt::plain($this->lastSaid()));
        self::assertContains(Nav::to('orv', 'show', $order->id, 'from.orv.' . $free->id), $this->callbacks($this->windowCall()));
        $paid = $this->cardPayment($free, $this->walletMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $this->send($this->tap(Nav::to('pyv', 'rf', $paid->id), chat: 7001));
        self::assertStringContainsString('چیزی به کیف پول برنمی‌گردد و آن سفارش سر جایش می‌ماند. سرویس از پنل و فروشگاه حذف می‌شود.', $this->lastSaid(), 'refunded alone: a gift, bought by nobody');
        $this->send($this->tap(Nav::to('orv', 'show', $order->id), chat: 7001));

        $this->send($this->tap($again[0], chat: 7001));
        self::assertSame('✅ ۲۰٬۰۰۰ تومان شارژ کیف پول داده شد', $this->popup());
        self::assertSame(OrderGiftStatus::Given, $waiting->refresh()->status);
        self::assertSame('20000.00', $this->ali->refresh()->balance(), 'given for real');
        self::assertNotContains($again[0], $this->callbacks($this->windowCall()));

        $this->send($this->tap($again[0], chat: 7001));
        self::assertSame(GiftNotGivenException::NOT_WAITING, $this->popup(), 'an older window\'s button: refused in its own words');
        self::assertSame('20000.00', $this->ali->refresh()->balance(), 'and given once');
        self::assertStringContainsString('سفارش ' . Fmt::id($order->id), Fmt::plain($this->lastSaid()), 'over the order as it now stands');
    }

    public function testTheListIsNarrowedByTypeDaysACustomerAndASearch(): void
    {
        $this->owner();
        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        $topUp = $this->topUpOrder($sara, '20000.00');

        $this->send($this->tap(Nav::to('orf'), chat: 7001));
        self::assertContains(Nav::to('orf', 's', 'type', 'wallet_topup'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('orf', 's', 'type', 'wallet_topup'), chat: 7001));
        self::assertContains('● شارژ کیف پول', $this->buttonLabels(0), 'the pick in force is marked');

        $this->send($this->tap(Nav::to('or'), chat: 7001));
        self::assertStringContainsString('نوع: شارژ کیف پول', $this->said()[0]);
        self::assertContains(Nav::to('orv', 'show', $topUp->id, 'from.or'), $this->callbacks(0));
        self::assertNotContains(Nav::to('orv', 'show', $purchase->id, 'from.or'), $this->callbacks(0));

        // Days typed: a range half written is no single day, and is asked again.
        $this->send($this->tap(Nav::to('orf', 'dc'), chat: 7001));
        $this->send($this->message('۱۴۰۰/۰۱/۰۱ تا ۱۵', chat: 7001));
        self::assertStringContainsString('برای یک بازه، دو تاریخ', $this->lastSaid());

        // A range long before these orders leaves nothing.
        $this->send($this->message('۱۴۰۰/۰۱/۰۱ تا ۱۴۰۰/۰۱/۰۲', chat: 7001));
        $this->send($this->tap(Nav::to('or'), chat: 7001));
        self::assertStringContainsString('۱ فروردین ۱۴۰۰ تا ۲ فروردین ۱۴۰۰', $this->said()[0]);
        self::assertStringContainsString('سفارشی پیدا نشد', $this->said()[0]);

        $this->send($this->tap(Nav::to('or', 'unx'), chat: 7001));
        self::assertContains(Nav::to('orv', 'show', $purchase->id, 'from.or'), $this->callbacks(0), 'every narrowing off');
        self::assertContains(Nav::to('orv', 'show', $topUp->id, 'from.or'), $this->callbacks(0));

        // A customer's own orders, as a customer's page links them.
        $this->send($this->tap(Nav::to('or', 'user', $sara->id), chat: 7001));
        self::assertSame([Nav::to('orv', 'show', $topUp->id, 'from.or')], array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, 'a:orv:'))));

        $this->send($this->tap(Nav::to('or', 'unx'), chat: 7001));
        $this->send($this->tap(Nav::to('or', 'search'), chat: 7001));
        $this->send($this->message('Basic', chat: 7001));
        self::assertSame([Nav::to('orv', 'show', $purchase->id, 'from.or')], array_values(array_filter($this->callbacks($this->windowCall()), static fn(string $data): bool => str_starts_with($data, 'a:orv:'))));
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
}
