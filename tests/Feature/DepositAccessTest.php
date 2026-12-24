<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Payments\Deposits\DTO\IncomingDeposit;
use App\Modules\Payments\Deposits\Enums\AttachOutcome;
use App\Modules\Payments\Deposits\Services\Deposits;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Deposits\Services\RikhtamDeposits;
use App\Modules\Payments\Deposits\Sources\ForApp;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\ReceiptsInReview;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * «تایید خودکار واریز» and who may use a method, and the sums a shop runs out of: an SMS matching a blocked customer's
 * payment approves nothing — support is told, the payment named —, though one attached to it by hand does (a person
 * decided); when no sum of its own is left a card payment asks the amount itself, marked as sharing it when another
 * payment asks that too, which no SMS approves and whose customer sends the receipt — a late SMS of a payment gone never
 * approves it, nor confirms one support approved —; and an SMS whose sum no open payment asks names the order of that sum
 * dropped unpaid lately.
 */
final class DepositAccessTest extends DatabaseTestCase
{
    private Server $server;
    private Plan $plan;
    private PaymentMethod $card;
    private User $ali;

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
        $this->ali = $this->customer(['username' => 'ali']);
        $this->service(DepositSettings::class)->enable(true);
    }

    public function testAnSmsMatchingABlockedCustomersPaymentApprovesNothingAndTellsSupport(): void
    {
        $payment = $this->open($this->ali);
        $this->block($this->ali);

        $deposit = $this->smsOf('sms-1', $payment->amount);

        self::assertSame([DepositStatus::Unmatched, null], [$deposit->status, $deposit->payment_id]);
        self::assertStringContainsString("پرداخت \u{200E}#{$payment->id} همین مبلغ را می‌خواهد، اما مشتری‌اش در لیست سیاه", (string) $deposit->note);
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'support decides it');
        self::assertStringContainsString((string) $deposit->note, $this->lastReport());
    }

    public function testAReceiptMarkedByHandOnlyAsTheSmsFindsItKeepsTheMark(): void
    {
        $payment = $this->open($this->ali);
        Payment::query()->whereKey($payment->id)->update(['status' => PaymentStatus::AwaitingReview->value, 'receipt_at' => now()]);
        $this->block($this->ali);

        // The SMS finds the payment; the block's own marking of the customer's receipts lands that moment, in another process.
        $marked = false;
        $deposit = $this->whileListening('eloquent.retrieved: ' . Payment::class, function (Payment $read) use (&$marked, $payment): void {
            if (!$marked && $read->id === $payment->id) {
                $marked = true;
                self::assertSame(1, $this->service(ReceiptsInReview::class)->byHandFor($this->card->id, $this->ali->id));
            }
        }, fn(): Deposit => $this->smsOf('sms-9', $payment->amount));

        self::assertTrue($marked, 'the SMS read the payment');
        self::assertSame(DepositStatus::Unmatched, $deposit->status);
        $payment->refresh();
        self::assertSame($deposit->id, $payment->invoice[Payment::DEPOSIT_HELD] ?? null, 'held for support');
        self::assertTrue($payment->byHandOnly(), 'and still only support approves it, the block lifted later or not');
    }

    /** The block list holds automatic approval back; a person who checked the money and attaches it decides. */
    public function testADepositAttachedByHandApprovesABlockedCustomersPaymentAllTheSame(): void
    {
        $payment = $this->open($this->ali);
        $other = $this->open($this->customer(['telegram_id' => 5252]));
        $this->block($this->ali);
        $this->block($other->order->user);

        [$outcome, $deposit] = $this->service(Deposits::class)->attach($this->service(ForApp::class), $this->incoming('sms-2', $payment->amount), $payment->id);

        self::assertSame([AttachOutcome::Approved, DepositStatus::Matched, $payment->id], [$outcome, $deposit->status, $deposit->payment_id]);
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);

        // Support attaching one of Rikhtam's deposits from the panel is not refused for the list either: Rikhtam is asked
        // (here, a shop not connected to it says so).
        try {
            $this->service(RikhtamDeposits::class)->attach($other, 'uid-1', $this->panelActor());
            self::fail('no Rikhtam key in this shop');
        } catch (ValidationException $e) {
            self::assertSame(['uid' => [RikhtamDeposits::NOT_CONNECTED]], $e->errors());
        }
    }

    public function testNoSumOfItsOwnLeftAPaymentSharesTheAmountAndNoSmsApprovesIt(): void
    {
        // A sum at most one Toman above the order's: one sum of its own, then the amount itself.
        $this->card->forceFill(['max_amount' => '150001.00'])->save();
        $first = $this->open($this->ali);
        $second = $this->open($this->customer(['telegram_id' => 5252]));
        $third = $this->open($this->customer(['telegram_id' => 5353]));

        self::assertSame(['150001.00', '150000.00', '150000.00'], [$first->amount, $second->amount, $third->amount]);
        self::assertSame([false, false, true], [$first->sharesSum(), $second->sharesSum(), $third->sharesSum()], 'the amount itself was free once, then another payment asked it');
        $settings = $this->service(DepositSettings::class);
        self::assertTrue($settings->approvesItself($first));
        self::assertFalse($settings->approvesItself($third), 'its customer is asked for the receipt');

        // The second goes; its SMS comes late: it may not approve the third, which shares its sum.
        $this->service(PaymentService::class)->cancelWithOrder($second, 'admin', null);
        $deposit = $this->smsOf('sms-3', '150000.00');

        self::assertSame(DepositStatus::Unmatched, $deposit->status);
        self::assertSame(PaymentStatus::Pending, $third->refresh()->status);
        self::assertStringContainsString("پرداخت \u{200E}#{$third->id} همین مبلغ را می‌خواهد", (string) $deposit->note);
        self::assertStringContainsString((string) $deposit->note, $this->lastReport());

        // Support approves it by its receipt; an SMS of that sum confirms nothing either: it may be the gone one's.
        $this->receipt($third);
        $this->service(PaymentService::class)->approve($third, 'admin', receiptOnly: true);
        self::assertSame(DepositStatus::Unmatched, $this->smsOf('sms-4', '150000.00')->status);
    }

    public function testASharingPaymentKeepsAnSmsOfItsSumFromApprovingAnotherAlone(): void
    {
        $other = $this->open($this->ali);
        $shared = $this->cardPayment($this->purchaseOrder($this->customer(['telegram_id' => 5252]), $this->plan, $this->server), $this->card, ['amount' => $other->amount, 'invoice' => [Payment::SHARED_SUM => true]]);
        $this->receipt($shared);
        $this->service(PaymentService::class)->approve($shared, 'admin', receiptOnly: true);

        $deposit = $this->smsOf('sms-5', $other->amount);

        self::assertSame(DepositStatus::Unmatched, $deposit->status, 'the money may be the one that shared the sum');
        self::assertSame(PaymentStatus::Pending, $other->refresh()->status);
        self::assertStringContainsString("\u{200E}#{$shared->id}", (string) $deposit->note);
    }

    /**
     * Support approved a payment of the amount itself by its receipt; another, sharing that sum, was dropped since: a late
     * SMS of the sum confirms neither — it may be the dropped one's —, support is told, both named.
     */
    public function testALateSmsConfirmsNoPaymentSupportApprovedWhileAnotherSharedItsSum(): void
    {
        $this->card->forceFill(['max_amount' => '150001.00'])->save();
        $this->open($this->ali);
        $second = $this->open($this->customer(['telegram_id' => 5252]));
        $third = $this->open($this->customer(['telegram_id' => 5353]));
        self::assertSame(['150000.00', false, true], [$third->amount, $second->sharesSum(), $third->sharesSum()]);
        $this->receipt($second);
        $this->service(PaymentService::class)->approve($second, 'admin', receiptOnly: true);
        $this->service(PaymentService::class)->cancelWithOrder($third, 'admin', null);

        $deposit = $this->smsOf('sms-8', '150000.00');

        self::assertSame([DepositStatus::Unmatched, null], [$deposit->status, $deposit->payment_id], 'the SMS may be the third\'s');
        self::assertStringContainsString("پرداخت \u{200E}#{$second->id} با همین مبلغ پیش‌تر تایید شده بود، اما پرداخت \u{200E}#{$third->id} هم همین مبلغ را داشته است", (string) $deposit->note);
        self::assertStringContainsString((string) $deposit->note, $this->lastReport());
        self::assertSame(PaymentStatus::Paid, $second->refresh()->status);
        self::assertFalse(Deposit::query()->where('payment_id', $second->id)->exists(), 'support matches it by hand');
    }

    /**
     * At a price the method allows no more than (no sum of its own fits), the second payment shares the amount; dropped
     * unpaid by the expiry, its late SMS confirms not the first, approved by its receipt.
     */
    public function testAPaymentDroppedUnpaidKeepsItsLateSmsFromConfirmingTheOneThatAskedItsSumFirst(): void
    {
        $this->card->forceFill(['max_amount' => '150000.00'])->save();
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $first = $this->open($this->ali);
        $second = $this->open($this->customer(['telegram_id' => 5252]));
        self::assertSame(['150000.00', '150000.00', false, true], [$first->amount, $second->amount, $first->sharesSum(), $second->sharesSum()]);
        $this->receipt($first);
        $this->service(PaymentService::class)->approve($first, 'admin', receiptOnly: true);
        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame(PaymentStatus::Cancelled, $second->refresh()->status);

        $deposit = $this->smsOf('sms-9', '150000.00');

        self::assertSame([DepositStatus::Unmatched, null], [$deposit->status, $deposit->payment_id]);
        self::assertStringContainsString("پرداخت \u{200E}#{$first->id} با همین مبلغ پیش‌تر تایید شده بود، اما پرداخت \u{200E}#{$second->id} هم همین مبلغ را داشته است", (string) $deposit->note);
        self::assertStringContainsString((string) $deposit->note, $this->lastReport());
        self::assertSame(PaymentStatus::Paid, $first->refresh()->status);
    }

    /**
     * The other way round: the first payment, asking the amount alone, dropped unpaid; the second, sharing it, approved by
     * its receipt. A late SMS of the sum confirms not the second — and names the first's order, dropped unpaid.
     */
    public function testALateSmsConfirmsNoSharingPaymentSupportApprovedAndNamesTheOrderDropped(): void
    {
        $this->card->forceFill(['max_amount' => '150000.00'])->save();
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $first = $this->open($this->ali);
        $second = $this->open($this->customer(['telegram_id' => 5252]));
        self::assertSame([false, true], [$first->sharesSum(), $second->sharesSum()]);
        $this->receipt($second);
        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame([PaymentStatus::Cancelled, PaymentStatus::AwaitingReview], [$first->refresh()->status, $second->refresh()->status], 'a receipt in review keeps its order');
        $this->service(PaymentService::class)->approve($second, 'admin', receiptOnly: true);

        $deposit = $this->smsOf('sms-10', '150000.00');

        self::assertSame([DepositStatus::Unmatched, null], [$deposit->status, $deposit->payment_id]);
        self::assertStringContainsString("سفارش \u{200E}#{$first->order_id} (پرداخت \u{200E}#{$first->id}) با همین مبلغ، پس از تمام شدن مهلت پرداختش لغو شده است", (string) $deposit->note);
        self::assertStringContainsString((string) $deposit->note, $this->lastReport());
    }

    public function testALateSmsNamesTheOrderOfItsSumDroppedUnpaid(): void
    {
        $this->service(Settings::class)->set('schedule.expire_orders_after_minutes', 30, Bot::MAIN);
        $payment = $this->open($this->ali);
        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(ExpireOrdersTask::class)->run();
        self::assertSame(OrderStatus::Cancelled, $payment->order->refresh()->status);

        $deposit = $this->smsOf('sms-6', $payment->amount);

        self::assertSame(DepositStatus::Unmatched, $deposit->status);
        self::assertStringContainsString("سفارش \u{200E}#{$payment->order_id} (پرداخت \u{200E}#{$payment->id}) با همین مبلغ، پس از تمام شدن مهلت پرداختش لغو شده است", (string) $deposit->note);
        self::assertStringContainsString((string) $deposit->note, $this->lastReport());

        // A sum nobody asked lately: the usual words.
        self::assertSame('پرداخت کارت به کارت در انتظاری با این مبلغ پیدا نشد.', $this->smsOf('sms-7', '99999.00')->note);
    }

    private function open(User $customer): Payment
    {
        return $this->service(PaymentService::class)->createForOrder($this->purchaseOrder($customer, $this->plan, $this->server, ['amount' => '150000.00']), $this->card)['payment'];
    }

    private function block(User $customer): void
    {
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $customer->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => 'admin']);
    }

    /** The bank's SMS of `$toman`, as ForApp brings it, taken. */
    private function smsOf(string $id, string $toman): Deposit
    {
        return $this->service(Deposits::class)->take($this->service(ForApp::class), $this->incoming($id, $toman));
    }

    private function incoming(string $id, string $toman): IncomingDeposit
    {
        return new IncomingDeposit($id, (int) bcmul(Money::normalize($toman), '10', 0), true, false, now(), 'ملت', '+98700070', 'بانک ملت');
    }

    private function lastReport(): string
    {
        return (string) ReportMessage::query()->where('topic', Topic::Receipts->value)->latest('id')->value('text');
    }
}
