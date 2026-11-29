<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Enums\CancelOutcome;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * Expiring unpaid orders: an order untouched (with its payments) for the shop's order minutes
 * (ScheduleSettings::orderMinutes(), ORDER_MINUTES unless set otherwise in «زمان‌بندی کارها», or in hours before 0.11.1)
 * is cancelled quietly with its
 * unpaid payments, in every shop; a receipt waiting for support, a card transfer taken in support's private chat, a
 * payment that moved within the window, or a receipt that arrived after the task read the order keeps it.
 */
final class ExpireOrdersTest extends DatabaseTestCase
{
    private const OPENED = '2026-09-18 10:00:00';

    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(self::OPENED);
        $this->telegram();
        $this->ali = $this->customer();
        $this->card = $this->cardMethod();
    }

    public function testTheTaskLooksEveryTenMinutesInEveryShop(): void
    {
        self::assertSame(
            ['task' => ExpireOrdersTask::class, 'key' => 'expire_orders', 'interval' => 10 * 60, 'start' => 0, 'eachBot' => true],
            $this->service(Scheduler::class)->tasks()[ExpireOrdersTask::class],
        );
    }

    public function testAnOrderLeftAloneIsDroppedWithItsUnpaidPaymentsQuietly(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $unfinished = $this->cardPayment($order, $this->card);
        $refused = $this->receipt($this->cardPayment($order, $this->cardMethod('کارت دوم')));
        $this->service(PaymentActions::class)->reject($refused, $this->panelActor(), 'ناخوانا');
        $this->telegram()->reset();

        $this->runAfter(ScheduleSettings::ORDER_MINUTES - 1);
        self::assertSame(OrderStatus::Pending, $order->refresh()->status, 'a minute short of the window');

        $this->runAfter(ScheduleSettings::ORDER_MINUTES);
        self::assertSame([OrderStatus::Cancelled, OrderService::NOTE_EXPIRED], [$order->refresh()->status, $order->notes]);
        self::assertSame([PaymentStatus::Cancelled, OrderService::NOTE_EXPIRED], [$unfinished->refresh()->status, $unfinished->note]);
        self::assertSame([PaymentStatus::Cancelled, 'ناخوانا'], [$refused->refresh()->status, $refused->note], 'a refused receipt keeps the reason its customer was told');
        self::assertSame([], $this->telegram()->calls(), 'the customer walked away: nobody is told');
    }

    public function testTheOwnersMinutesTakeTheDefaultsPlace(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $order = $this->topUpOrder($this->ali, '50000.00');
        $this->cardPayment($order, $this->card);

        $this->runAfter(29);
        self::assertSame(OrderStatus::Pending, $order->refresh()->status, 'a minute short of the owner\'s thirty minutes');
        $this->runAfter(30);
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status, 'long before the default two days');
    }

    /**
     * Hours kept before 0.11.1 (a shop that set them then, a backup restored from then) read as so many minutes while no
     * minutes are kept; minutes kept win, and hours no field took are the default.
     */
    public function testTheHoursKeptBeforeMinutesReadAsMinutesUntilMinutesAreKept(): void
    {
        $settings = $this->service(Settings::class);
        $settings->set(ScheduleSettings::ORDER_HOURS_KEY, 3, Bot::MAIN);
        self::assertSame(180, $this->service(ScheduleSettings::class)->orderMinutes());
        $order = $this->topUpOrder($this->ali, '50000.00');
        $this->cardPayment($order, $this->card);

        $this->runAfter(3 * 60 - 1);
        self::assertSame(OrderStatus::Pending, $order->refresh()->status, 'a minute short of the owner\'s three hours');
        $this->runAfter(3 * 60);
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status, 'long before the default two days');

        $settings->set('schedule.expire_orders_after_minutes', 45, Bot::MAIN);
        self::assertSame(45, $this->service(ScheduleSettings::class)->orderMinutes(), 'minutes kept win over the hours');
        $settings->set(ScheduleSettings::ORDER_HOURS_KEY, 'nonsense', Bot::MAIN);
        $settings->forget('schedule.expire_orders_after_minutes', Bot::MAIN);
        self::assertSame(ScheduleSettings::ORDER_MINUTES, $this->service(ScheduleSettings::class)->orderMinutes(), 'hours no field took: the default');
    }

    public function testAReceiptWaitingForSupportKeepsItsOrderWhateverItsAge(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $this->receipt($this->cardPayment($order, $this->card));

        $this->runAfter(30 * 24 * 60);

        self::assertSame(OrderStatus::Pending, $order->refresh()->status);
    }

    public function testACardTransferTakenInSupportsChatKeepsItsOrderWhateverItsAgeTillSupportDecidesIt(): void
    {
        $this->botSettings('general', ['support_contact' => '@amo_support']);
        $this->botSettings('payments', ['card_to_support' => true]);
        $payments = $this->service(PaymentService::class);
        $order = $this->topUpOrder($this->ali, '50000.00');
        $coded = $this->topUpOrder($this->ali, '60000.00', ['discount_code_id' => $this->discountCode('ONCE', 10)->id]);
        $paid = $payments->createForOrder($order, $this->card)['payment'];
        $unpaid = $payments->createForOrder($coded, $this->card)['payment'];
        self::assertSame([null, null], [$paid->card_id, $unpaid->card_id], 'no card shown: the customer was sent to support\'s chat');
        // The shop shows its cards again since: what was sent to support's chat stays there.
        $this->botSettings('payments', ['card_to_support' => false]);

        $this->runAfter(30 * 24 * 60);

        self::assertSame([OrderStatus::Pending, OrderStatus::Pending], [$order->refresh()->status, $coded->refresh()->status], 'neither the two days nor the code\'s hold drop it: the money may be in support\'s chat');
        self::assertSame([PaymentStatus::Pending, PaymentStatus::Pending], [$paid->refresh()->status, $unpaid->refresh()->status]);

        self::assertTrue($payments->approve($paid, 'admin'), 'support approves it once they see the money');
        self::assertSame([OrderStatus::Fulfilled, '50000.00'], [$order->refresh()->status, $this->ali->balance()]);
        self::assertSame(CancelOutcome::WithOrder, $payments->cancel($unpaid, 'admin', null), '«لغو پرداخت» drops one never paid');
        self::assertSame(OrderStatus::Cancelled, $coded->refresh()->status);
    }

    public function testAPaymentThatMovedWithinTheWindowKeepsItsOrder(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $payment = $this->receipt($this->cardPayment($order, $this->card));
        // Support refused the receipt the day after: the customer may pay again, and has the window from then.
        Carbon::setTestNow(Carbon::parse(self::OPENED)->addDay());
        $this->service(PaymentActions::class)->reject($payment, $this->panelActor(), null);

        $this->runAfter(ScheduleSettings::ORDER_MINUTES + 2 * 60);
        self::assertSame(OrderStatus::Pending, $order->refresh()->status, 'idle itself, but its payment moved within the window');

        $this->runAfter(24 * 60 + ScheduleSettings::ORDER_MINUTES);
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status, 'two days after the refusal, it goes');
    }

    public function testAReceiptThatLandedAfterTheTaskReadTheOrderKeepsIt(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $payment = $this->cardPayment($order, $this->card);
        Carbon::setTestNow(Carbon::parse(self::OPENED)->addMinutes(ScheduleSettings::ORDER_MINUTES + 60));
        // The task read the order idle, with its payments; the customer's receipt landed before it got to it.
        $read = Order::payable()->with('payments')->findOrFail($order->id);
        $this->receipt($payment);

        self::assertFalse($this->service(PaymentService::class)->expire($read, now()->subMinutes(ScheduleSettings::ORDER_MINUTES)));

        self::assertSame(OrderStatus::Pending, $order->refresh()->status);
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'the receipt waits for support');
    }

    /** The task's run `$minutes` after the order was opened. */
    private function runAfter(int $minutes): void
    {
        Carbon::setTestNow(Carbon::parse(self::OPENED)->addMinutes($minutes));
        $this->service(ExpireOrdersTask::class)->run();
    }
}
