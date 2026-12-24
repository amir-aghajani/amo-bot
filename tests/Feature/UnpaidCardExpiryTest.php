<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Deposits\DTO\IncomingDeposit;
use App\Modules\Payments\Deposits\Enums\AttachOutcome;
use App\Modules\Payments\Deposits\Services\Deposits;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Deposits\Sources\ForApp;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PayDeadline;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\Receipts;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Enums\PictureFolder;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\CustomerPictures;
use App\Support\LocalTime;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * Unpaid card payments at a short «مهلت سفارش پرداخت‌نشده» (30 minutes): a bank deposit held for a blocked customer keeps
 * its order for support; two payments of one plain sum from before the shop listened to its bank SMS share it, so the
 * late SMS of one never pays the other; a refused website receipt's picture outlives its expired order as long as the
 * bank SMS are kept; «یادآوری پرداخت» restarts the idle time and says the deadline; «فردا» is the shop's next calendar
 * day; an order whose service changed hands is kept only by an open page.
 */
final class UnpaidCardExpiryTest extends DatabaseTestCase
{
    private Server $server;
    private Plan $plan;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->reportGroup();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['price' => '150000.00'], $this->server);
        $this->card = $this->cardMethod();
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
    }

    public function testABankDepositHeldForABlockedCustomerKeepsItsOrderForSupport(): void
    {
        $this->service(DepositSettings::class)->enable(true);
        $ali = $this->customer(['username' => 'ali']);
        $payment = $this->openCard($ali);
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => 'admin']);

        // The customer transfers 25 minutes after the invoice; the SMS comes then.
        Carbon::setTestNow(now()->addMinutes(25));
        $deposit = $this->bankSms('sms-1', $payment->amount);

        self::assertSame([DepositStatus::Unmatched, null], [$deposit->status, $deposit->payment_id]);
        self::assertStringContainsString('تا تصمیم پشتیبانی باز می‌ماند', (string) $deposit->note);
        self::assertStringContainsString('تا تصمیم پشتیبانی باز می‌ماند', (string) ReportMessage::query()->where('topic', Topic::Receipts->value)->latest('id')->value('text'), 'the report says the money waits for support');
        self::assertSame($deposit->id, $payment->refresh()->invoice[Payment::DEPOSIT_HELD] ?? null);

        foreach ([5, 15, 3 * 24 * 60] as $later) {
            Carbon::setTestNow(Carbon::parse('2026-11-14 10:25:00')->addMinutes($later));
            $this->service(ExpireOrdersTask::class)->run();
        }
        self::assertSame(OrderStatus::Pending, $payment->order->refresh()->status, 'the order waits for support');

        [$outcome] = $this->service(Deposits::class)->attach($this->service(ForApp::class), $this->incoming('sms-1', $payment->amount), $payment->id);
        self::assertSame([AttachOutcome::Approved, PaymentStatus::Paid], [$outcome, $payment->refresh()->status], 'support attaches the deposit and it pays the order');
    }

    /**
     * A and B ask one plain sum, made before the shop listened to its bank SMS (neither marked as sharing it); B's customer
     * taps the card again at minute 25, A's order expires at 31. A's late transfer's SMS must not pay B.
     */
    public function testALateSmsOfOnePlainSumNeverPaysAnotherPaymentOfIt(): void
    {
        $a = $this->openCard($this->customer(['telegram_id' => 7001]));
        $bOrder = $this->purchaseOrder($this->customer(['telegram_id' => 7002]), $this->plan, $this->server);
        $b = $this->service(PaymentService::class)->createForOrder($bOrder, $this->card)['payment'];
        $this->service(DepositSettings::class)->enable(true);
        Carbon::setTestNow(now()->addMinutes(25));
        $this->service(PaymentService::class)->createForOrder($bOrder->refresh(), $this->card);
        Carbon::setTestNow(now()->addMinutes(6));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame([PaymentStatus::Cancelled, false, false], [$a->refresh()->status, $a->sharesSum(), $b->refresh()->sharesSum()]);
        self::assertSame($a->amount, $b->amount);

        $deposit = $this->bankSms('twin-1', $a->amount);

        self::assertSame([DepositStatus::Unmatched, null, PaymentStatus::Pending], [$deposit->status, $deposit->payment_id, $b->refresh()->status]);
        self::assertStringContainsString("\u{200E}#{$a->id}", (string) $deposit->note, 'the note names the other payment of that sum');
    }

    public function testARefusedReceiptsPictureOutlivesItsExpiredOrderAsLongAsTheBankSmsAreKept(): void
    {
        $payment = $this->openCard($this->customer(['telegram_id' => null, 'email' => 'x@example.com']));
        $path = $this->service(Receipts::class)->keep($payment, $this->png(), 'png');
        $this->service(PaymentService::class)->submitUpload($payment, $path, 'paid', 'r.png');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->service(PaymentService::class)->reject($payment->refresh(), 'admin', 'رسید جعلی');

        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame([OrderStatus::Cancelled, PaymentStatus::Cancelled], [$payment->order->refresh()->status, $payment->refresh()->status]);
        self::assertTrue($this->kept($path), 'the refused picture stays: what support refused, maybe why they blocked its customer');

        Carbon::setTestNow(now()->addDays(Deposit::KEEP_DAYS)->subMinute());
        $this->service(ExpireOrdersTask::class)->run();
        self::assertTrue($this->kept($path));
        Carbon::setTestNow(now()->addMinutes(11));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertFalse($this->kept($path), 'gone once as old as the bank SMS kept');
        self::assertSame($path, $payment->refresh()->receipt_path, 'the payment still says one was sent');
    }

    public function testARefusedReceiptOfAnOrderCancelledByAServiceTransferIsPrunedAlike(): void
    {
        $order = $this->purchaseOrder($this->customer(['telegram_id' => null, 'email' => 'y@example.com']), $this->plan, $this->server, ['status' => OrderStatus::Cancelled, 'notes' => ServiceTransfers::NOTE_CANCELLED]);
        $payment = $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Cancelled]);
        $path = $this->service(Receipts::class)->keep($payment, $this->png(), 'png');
        $payment->forceFill(['receipt_path' => $path, 'receipt_at' => now()])->save();

        Carbon::setTestNow(now()->addDays(Deposit::KEEP_DAYS)->addMinutes(10));
        $this->service(ExpireOrdersTask::class)->run();

        self::assertFalse($this->kept($path));
    }

    /**
     * Two sums of their own left under the method's most (150001, 150002): one asked by an open payment, the other by one
     * support approved and then refunded — its late SMS may still come. A new payment asks neither (the order's own
     * amount), as Deposits judges a shared sum by the same rule (Deposits::stillNamed()).
     */
    public function testARefundedPaymentsSumIsStillTaken(): void
    {
        $this->service(DepositSettings::class)->enable(true);
        $card = $this->cardMethod('کارت محدود', overrides: ['max_amount' => '150002.00']);
        $other = $this->purchaseOrder($this->customer(['telegram_id' => 7601]), $this->plan, $this->server);
        $this->cardPayment($other, $card, ['amount' => '150001.00', 'status' => PaymentStatus::Refunded, 'paid_at' => now()->subHour()]);
        $this->cardPayment($this->purchaseOrder($this->customer(['telegram_id' => 7602]), $this->plan, $this->server), $card, ['amount' => '150002.00']);

        $payment = $this->service(PaymentService::class)->createForOrder($this->purchaseOrder($this->customer(['telegram_id' => 7603]), $this->plan, $this->server), $card)['payment'];

        self::assertSame('150000.00', $payment->amount, 'not the refunded one\'s 150001');
        self::assertTrue(Deposits::stillNamed(Payment::query()->where('amount', '150001.00'))->exists(), 'and a deposit of it is judged shared with it');
    }

    public function testAReminderRestartsTheIdleTimeAndSaysTheDeadline(): void
    {
        $ali = $this->customer(['telegram_id' => 7300]);
        $payment = $this->openCard($ali);

        Carbon::setTestNow(now()->addMinutes(20));
        $this->service(PaymentActions::class)->remind($payment->refresh());
        $reminder = (string) last($this->telegram()->sentTo(7300));
        self::assertStringContainsString(self::text(BotText::OrderDeadline, ['until' => PayDeadline::words(now()->addMinutes(30))]), $reminder);

        Carbon::setTestNow(now()->addMinutes(15));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame(OrderStatus::Pending, $payment->order->refresh()->status, 'thirty minutes count from the reminder');
        Carbon::setTestNow(now()->addMinutes(16));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame(OrderStatus::Cancelled, $payment->order->refresh()->status);
    }

    public function testTomorrowIsTheShopsNextCalendarDay(): void
    {
        LocalTime::use('Europe/Berlin');
        // 23:30 on the night the clocks go forward: 23 h 40 min later is not tomorrow but the day after.
        Carbon::setTestNow('2026-03-28 22:30:00');
        self::assertSame('فردا ساعت ۱۰:۰۰', PayDeadline::words(Carbon::parse('2026-03-29 08:00:00')));
        self::assertStringNotContainsString('فردا', PayDeadline::words(Carbon::parse('2026-03-29 22:10:00')));
        self::assertStringEndsWith('، ساعت ۰۰:۱۰', PayDeadline::words(Carbon::parse('2026-03-29 22:10:00')));

        // Midnight is skipped (Cairo, 00:00 on to 01:00), then comes twice (Havana, 01:00 back to 00:00): the day before, that
        // day itself in both its first hours, and the day after it.
        foreach (['Africa/Cairo' => ['2026-04-23 21:30:00', '2026-04-23 22:30:00', '2026-04-24 21:30:00'], 'America/Havana' => ['2026-11-01 03:30:00', '2026-11-01 05:30:00', '2026-11-02 05:30:00']] as $zone => [$before, $night, $after]) {
            LocalTime::use($zone);
            Carbon::setTestNow($before);
            self::assertStringStartsWith('فردا', PayDeadline::words(Carbon::parse($night)), $zone);
            Carbon::setTestNow($night);
            self::assertStringStartsWith('ساعت', PayDeadline::words(Carbon::parse($night)->addMinutes(10)), $zone);
            self::assertStringStartsWith('فردا', PayDeadline::words(Carbon::parse($after)), $zone);
        }

        LocalTime::use('Asia/Tehran');
        Carbon::setTestNow('2026-11-14 20:20:00');
        self::assertSame('فردا ساعت ۰۰:۲۰', PayDeadline::words(now()->addMinutes(30)), '23:50 in Tehran');
        self::assertSame('ساعت ۲۳:۵۵', PayDeadline::words(now()->addMinutes(5)));
    }

    /**
     * A renewal of a service handed to another customer since can never be paid: an online page that closed is no reason
     * to keep it (money that comes goes to the wallet), only an open one is; the same page keeps an order still its own.
     */
    public function testAnOrderWhoseServiceChangedHandsIsKeptOnlyByAnOpenPage(): void
    {
        $ali = $this->customer(['telegram_id' => 7400]);
        $bob = $this->customer(['telegram_id' => 7401]);
        $online = $this->zarinpalMethod();
        $service = $this->subscription($ali, $this->plan, $this->server, 'ali-1');
        $renewal = static fn(): Order => Order::query()->create(['user_id' => $ali->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Pending, 'plan_id' => $service->plan_id, 'subscription_id' => $service->id, 'amount' => '150000.00']);
        $page = static fn(Order $order, int $closes): Payment => Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $online->id, 'status' => PaymentStatus::Pending, 'amount' => $order->amount, 'link' => 'https://pay.example/x', 'link_expires_at' => now()->addMinutes($closes), 'checked_at' => now()->subMinutes(40)]);
        $closed = $renewal();
        $page($closed, -30);
        $open = $renewal();
        $page($open, 5);
        $payments = $this->service(PaymentService::class);

        self::assertFalse($payments->expire($closed, now()), 'its own: the shop still asks about the page that closed');
        $service->forceFill(['user_id' => $bob->id])->save();
        self::assertTrue($payments->expire($closed->refresh(), now()), 'handed on: the page that closed keeps it no more');
        self::assertFalse($payments->expire($open->refresh(), now()), 'an open page keeps it, as before');
    }

    public function testTheLifetimesHintSaysWhatKeepsAnOrder(): void
    {
        $hint = (string) $this->service(ScheduleSettings::class)->timingFields('expire_orders')[0]->spec?->hint;

        self::assertStringContainsString('«پرسیدن پس از بسته شدن صفحه»', $hint);
        self::assertStringContainsString("دست\u{200C}نخورده", $hint);
        self::assertStringNotContainsString('دست نخورده', $hint . ScheduleSettings::TASKS['expire_orders'][1]);
    }

    private function openCard(User $customer): Payment
    {
        return $this->service(PaymentService::class)->createForOrder($this->purchaseOrder($customer, $this->plan, $this->server), $this->card)['payment'];
    }

    private function bankSms(string $id, string $toman): Deposit
    {
        return $this->service(Deposits::class)->take($this->service(ForApp::class), $this->incoming($id, $toman));
    }

    private function incoming(string $id, string $toman): IncomingDeposit
    {
        return new IncomingDeposit($id, (int) bcmul(Money::normalize($toman), '10', 0), true, false, now(), 'ملت', '+98700070', 'بانک ملت');
    }

    private function kept(string $path): bool
    {
        return $this->service(CustomerPictures::class)->read(PictureFolder::Receipts, $path) !== null;
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(40, 40);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
