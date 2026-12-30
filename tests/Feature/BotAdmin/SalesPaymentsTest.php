<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\RefundTerms;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Admin\Sections\Owner\Payments\DepositSettingsScreen;
use App\Modules\Telegram\Admin\Sections\Sales\Sales;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Persian;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * «💳 پرداخت‌ها» and «📩 واریزهای پیامکی» in the bot's management (Telegram\Admin\Sections\Sales): a receipt reviewed
 * from its picture and approved, refunded, rejected with a reason typed for the customer; a payment reminded and
 * cancelled; receipts dismissed together; and the bank SMS with what came of each — each through the panel's own
 * routes, a shop's admin's as the owner's, never about their own payment.
 */
final class SalesPaymentsTest extends BotTestCase
{
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->ali = $this->customer(['first_name' => 'Ali']);
        $this->card = $this->cardMethod();
    }

    public function testAReceiptIsPartOfTheQueueOnlyFromThePaymentsAndGoesBackWhereItCameFrom(): void
    {
        $this->staff();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $order = (int) $payment->order_id;

        // From its order: approved alone, no next one; back to the order.
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.orv.' . $order), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('pyv', 'ok', $payment->id, 'r'), $buttons);
        self::assertNotContains(Nav::to('pyv', 'okn', $payment->id), $buttons, 'no «…، بعدی» from an order');
        self::assertNotContains(Nav::to('pyv', 'nx', $payment->id), $buttons);
        self::assertContains(Nav::to('orv', 'show', $order), $buttons, 'back to the order');
        self::assertNotContains(Nav::to('py'), $buttons, 'not to the payments');
        // Its own buttons since keep where it came from.
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7100));
        self::assertNotContains(Nav::to('pyv', 'okn', $payment->id), $this->callbacks($this->windowCall()));

        // From the search: back to what was found.
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.sr.found'), chat: 7100));
        self::assertNotContains(Nav::to('pyv', 'okn', $payment->id), $this->callbacks($this->windowCall()));
        self::assertContains(Nav::to('sr', 'show', 'found'), $this->callbacks($this->windowCall()));

        // From the payments: the queue's «…، بعدی», back to the payments.
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.py'), chat: 7100));
        self::assertContains(Nav::to('pyv', 'okn', $payment->id), $this->callbacks($this->windowCall()));
        self::assertContains(Nav::to('py'), $this->callbacks($this->windowCall()));
    }

    public function testAnOrderAndItsPaymentOpenedFromEachOtherNeverSendBackToEachOther(): void
    {
        $this->staff();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $order = (int) $payment->order_id;
        $fromPayment = Nav::to('orv', 'show', $order, 'from.pyv.' . $payment->id);
        $fromOrder = Nav::to('pyv', 'show', $payment->id, 'from.orv.' . $order);

        // The order once opened from the customer's orders: opened from the payment now, back to the payment.
        $this->send($this->tap(Nav::to('orv', 'show', $order, 'from.uslo'), chat: 7100));
        self::assertContains(Nav::to('uslo'), $this->callbacks($this->windowCall()), 'the older mark, drawn then');
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.py'), chat: 7100));
        self::assertContains($fromPayment, $this->callbacks($this->windowCall()), 'the order\'s way back is this payment');
        $this->send($this->tap($fromPayment, chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertNotContains(Nav::to('uslo'), $buttons, 'never the older mark for the same order');
        self::assertContains(Nav::to('pyv', 'show', $payment->id), $buttons, 'back to the payment');
        self::assertNotContains($fromOrder, $buttons, 'its payment button keeps the payment\'s own way back');
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7100));
        self::assertContains(Nav::to('py'), $this->callbacks($this->windowCall()), 'the payment goes back to the payments still: no loop');

        // The other way round: from the orders, the payment goes back to the order and the order to the orders.
        $this->send($this->tap(Nav::to('orv', 'show', $order, 'from.or'), chat: 7100));
        self::assertContains($fromOrder, $this->callbacks($this->windowCall()));
        $this->send($this->tap($fromOrder, chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('orv', 'show', $order), $buttons, 'back to the order');
        self::assertNotContains($fromPayment, $buttons);
        $this->send($this->tap(Nav::to('orv', 'show', $order), chat: 7100));
        self::assertContains(Nav::to('or'), $this->callbacks($this->windowCall()), 'the order goes back to the orders still');
    }

    public function testAnOlderWindowsButtonNeverMakesAnOrderAndItsPaymentSendBackToEachOther(): void
    {
        $this->staff();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $order = (int) $payment->order_id;
        $fromOrder = Nav::to('pyv', 'show', $payment->id, 'from.orv.' . $order);

        // A window of the order opened from the orders: its payment button says the order is its way back.
        $this->send($this->tap(Nav::to('orv', 'show', $order, 'from.or'), chat: 7100));
        self::assertContains($fromOrder, $this->callbacks($this->windowCall()));
        // Since: the payment from the payments, and its order from it — the order's way back is the payment now.
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.py'), chat: 7100));
        $this->send($this->tap(Nav::to('orv', 'show', $order, 'from.pyv.' . $payment->id), chat: 7100));
        self::assertContains(Nav::to('pyv', 'show', $payment->id), $this->callbacks($this->windowCall()));

        // The older window's payment button: the payment keeps its own way back, never the order that goes back to it.
        $this->send($this->tap($fromOrder, chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertNotContains(Nav::to('orv', 'show', $order), $buttons, 'no back to the order');
        self::assertContains(Nav::to('py'), $buttons, 'the payments, as it was opened from');
        self::assertContains(Nav::to('orv', 'show', $order, 'from.pyv.' . $payment->id), $buttons, 'its order, whose way back is this payment');
    }

    public function testAButtonNamingAScreenTheSeatMayNotOpenAsItsOriginGoesBackToTheList(): void
    {
        $this->staff();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));

        // «📧 ایمیل» is the owner's themselves alone: a bot admin's button naming it (forged) draws no way back to it.
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.ppm'), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertNotContains(Nav::to('ppm'), $buttons);
        self::assertContains(Nav::to('py'), $buttons, 'the payments, its own way back');
    }

    public function testAReceiptIsApprovedFromItsPictureAndRefunded(): void
    {
        $this->staff();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card), 'واریز از ملت');
        $this->receiptPicture();

        $this->send($this->tap(Nav::to('py'), chat: 7100));
        self::assertContains('🧾 در انتظار بررسی (۱)', $this->buttonLabels(0), 'the review tab counts the receipts');
        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7100));
        self::assertContains(Nav::to('pyv', 'show', $payment->id, 'from.py'), $this->callbacks(0));

        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.py'), chat: 7100));
        self::assertContains('editMessageMedia', $this->calls(), 'the screen is the receipt, its facts the caption');
        $caption = implode("\n", $this->said());
        self::assertStringContainsString('پرداخت ' . Fmt::id($payment->id), $caption);
        self::assertStringContainsString('واریز از ملت', $caption, 'the customer\'s note');
        self::assertContains(Nav::to('pyv', 'okn', $payment->id), $this->callbacks($this->windowCall()), 'in the review queue: approved, then the next receipt');

        $this->send($this->tap(Nav::to('pyv', 'ok', $payment->id, 'r'), chat: 7100));
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'approved through the panel\'s route');
        self::assertStringContainsString('کیف پول شارژ شد', (string) $this->popup());
        self::assertContains(Nav::to('pyv', 'rf', $payment->id), $this->callbacks($this->windowCall()), 'the refund, no grant asked');
        $this->send($this->tap(Nav::to('pyv', 'rf', $payment->id), chat: 7100));
        self::assertStringContainsString('با بازپرداخت، همین ۵۰٬۰۰۰ تومان از کیف پول مشتری کم می‌شود و مبلغ را خودتان بیرون از فروشگاه به او برگردانید. اگر خرجش کرده باشد', $this->said()[0], 'a top-up\'s refund, with its figure');
        $yes = $this->carrying(Nav::to('pyv', 'rfg', $payment->id));
        $this->send($this->tap($yes, chat: 7100));
        self::assertSame(PaymentStatus::Refunded, $payment->refresh()->status);

        // The same yes again (a second tap, an old window): refused, the wallet taken from once.
        $balance = $this->ali->refresh()->balance();
        $this->send($this->tap($yes, chat: 7100));
        self::assertNotNull($this->popup(), 'the second refund refused, in the panel\'s words');
        self::assertSame($balance, $this->ali->refresh()->balance(), 'refunded once');
    }

    public function testTheReviewQueueApprovesAndRejectsOneReceiptAfterAnother(): void
    {
        $this->owner();
        $this->receiptPicture();
        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $older = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $newer = $this->receipt($this->cardPayment($this->topUpOrder($sara, '70000.00'), $this->card), messageId: 778);
        $last = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '90000.00'), $this->card), messageId: 779);

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        self::assertContains(Nav::to('pyv', 'nx', 0), $this->callbacks(0), 'the queue started from the review tab');
        $this->send($this->tap(Nav::to('pyv', 'nx', 0), chat: 7001));
        self::assertStringContainsString('پرداخت ' . Fmt::id($last->id), implode("\n", $this->said()), 'the newest receipt first, as the list has them');
        self::assertContains(Nav::to('pyv', 'okn', $last->id), $this->callbacks($this->windowCall()));
        self::assertContains(Nav::to('pyv', 'no', $last->id, 'q'), $this->callbacks($this->windowCall()));

        // Approved, and on to the next receipt in one tap.
        $this->send($this->tap(Nav::to('pyv', 'okn', $last->id), chat: 7001));
        self::assertSame(PaymentStatus::Paid, $last->refresh()->status, 'approved through the panel\'s route');
        self::assertStringContainsString('کیف پول شارژ شد', (string) $this->popup());
        self::assertStringContainsString('پرداخت ' . Fmt::id($newer->id), implode("\n", $this->said()), 'the next receipt drawn');

        // Rejected without a note, and on again.
        $this->send($this->tap(Nav::to('pyv', 'no', $newer->id, 'q'), chat: 7001));
        self::assertContains(Nav::to('pyv', 'nog', $newer->id, 'q'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('pyv', 'nog', $newer->id, 'q'), chat: 7001));
        self::assertSame(PaymentStatus::Failed, $newer->refresh()->status);
        self::assertStringContainsString('پرداخت ' . Fmt::id($older->id), implode("\n", $this->said()));

        // The last one rejected with a reason typed: the queue empty, the list says so.
        $this->send($this->tap(Nav::to('pyv', 'non', $older->id, 'q'), chat: 7001));
        $this->send($this->message('رسید ناخواناست', chat: 7001));
        self::assertSame(PaymentStatus::Failed, $older->refresh()->status);
        self::assertStringContainsString('رسید ناخواناست', (string) $older->note);
        $screen = implode("\n", $this->said());
        self::assertStringContainsString('رسید دیگری در انتظار بررسی نیست', $screen);
        self::assertStringContainsString('فعلا رسیدی منتظر بررسی نیست', $screen, 'the review tab, empty now');
    }

    public function testASkippedReceiptComesRoundAgainAtTheEnd(): void
    {
        $this->owner();
        $this->receiptPicture();
        $oldest = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $middle = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '70000.00'), $this->card), messageId: 778);
        $newest = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '90000.00'), $this->card), messageId: 779);

        // The newest opened from Ali's own payments once: the queue walks it all the same.
        $this->send($this->tap(Nav::to('pyv', 'show', $newest->id, 'from.uslp'), chat: 7001));
        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'nx', 0), chat: 7001));
        self::assertContains(Nav::to('pyv', 'okn', $newest->id), $this->callbacks($this->windowCall()), 'walked to: in the queue');
        self::assertContains(Nav::to('py'), $this->callbacks($this->windowCall()), 'back to the payments, not Ali\'s list');

        $this->send($this->tap(Nav::to('pyv', 'nx', $newest->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'okn', $middle->id), $this->callbacks($this->windowCall()), 'skipped to the next');
        $this->send($this->tap(Nav::to('pyv', 'okn', $middle->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'okn', $oldest->id), $this->callbacks($this->windowCall()), 'on to the one after it, not back to the skipped one');
        $this->send($this->tap(Nav::to('pyv', 'okn', $oldest->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'okn', $newest->id), $this->callbacks($this->windowCall()), 'the skipped one last');
        self::assertSame([PaymentStatus::Paid, PaymentStatus::Paid, PaymentStatus::AwaitingReview], [$middle->refresh()->status, $oldest->refresh()->status, $newest->refresh()->status]);
    }

    public function testSkippingTheLastReceiptComesRoundToTheFirst(): void
    {
        $this->owner();
        $this->receiptPicture();
        $oldest = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $middle = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '70000.00'), $this->card), messageId: 778);
        $newest = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '90000.00'), $this->card), messageId: 779);

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'nx', $middle->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'okn', $oldest->id), $this->callbacks($this->windowCall()), 'on to the last');
        $this->send($this->tap(Nav::to('pyv', 'nx', $oldest->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'okn', $newest->id), $this->callbacks($this->windowCall()), 'past the last, the first skipped comes round');
        self::assertStringNotContainsString('رسید دیگری در انتظار بررسی نیست', (string) $this->popup());

        // The only one waiting skipped: nothing else is, said over the review tab.
        $this->send($this->tap(Nav::to('pyv', 'okn', $newest->id), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'okn', $middle->id), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'nx', $oldest->id), chat: 7001));
        self::assertStringContainsString('رسید دیگری در انتظار بررسی نیست', (string) $this->popup());
        self::assertContains(Nav::to('pyv', 'show', $oldest->id, 'from.py'), $this->callbacks($this->windowCall()), 'the review tab, the one skipped still in it');
        self::assertSame([PaymentStatus::Paid, PaymentStatus::Paid, PaymentStatus::AwaitingReview], [$newest->refresh()->status, $middle->refresh()->status, $oldest->refresh()->status]);
    }

    public function testAnOldWindowNeverApprovesAReceiptDecidedMeanwhile(): void
    {
        $this->owner();
        $this->receiptPicture();
        $older = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $newer = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '70000.00'), $this->card), messageId: 778);

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'nx', 0), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'okn', $newer->id), chat: 7001));
        self::assertSame(PaymentStatus::Paid, $newer->refresh()->status);
        self::assertContains(Nav::to('pyv', 'okn', $older->id), $this->callbacks($this->windowCall()), 'on to the next receipt');

        // The same button again (a second tap, an old window): refused, the next receipt never approved by it.
        $this->send($this->tap(Nav::to('pyv', 'okn', $newer->id), chat: 7001));
        self::assertSame('این پرداخت تایید شده است.', $this->popup());
        self::assertNotContains('editMessageMedia', $this->calls(), 'the window left on the receipt it shows');
        self::assertSame(PaymentStatus::AwaitingReview, $older->refresh()->status);
        self::assertSame('70000.00', $this->ali->balance(), 'the wallet charged once');

        // Rejected by another admin while the owner's window still shows it in review: never approved over, by hand.
        $this->service(PaymentService::class)->reject($older, 'Boss', 'رسید ناخواناست');
        foreach ([Nav::to('pyv', 'okn', $older->id), Nav::to('pyv', 'ok', $older->id, 'r')] as $tap) {
            $this->send($this->tap($tap, chat: 7001));
            self::assertSame('رسید این پرداخت رد شده است.', $this->popup(), $tap);
            self::assertSame(PaymentStatus::Failed, $older->refresh()->status, $tap);
            self::assertSame(OrderStatus::Pending, $older->order->refresh()->status, $tap);
            self::assertStringContainsString('رسید ناخواناست', implode("\n", $this->said()), 'the payment as it stands, with why');
        }
        self::assertSame('70000.00', $this->ali->balance());
    }

    public function testADeliveryThatFailsKeepsTheQueueOnThePayment(): void
    {
        $this->owner();
        $this->receiptPicture();
        $this->withoutQr();
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $server);
        $server->forceFill(['is_active' => false])->save();
        $stuck = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $plan, $server), $this->card));
        $other = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '70000.00'), $this->card), messageId: 778);

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'show', $stuck->id), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'okn', $stuck->id), chat: 7001));
        self::assertSame(PaymentStatus::Paid, $stuck->refresh()->status, 'approved');
        self::assertStringContainsString('تحویل انجام نشد', (string) $this->popup(), 'the failed delivery said');
        $screen = implode("\n", $this->said());
        self::assertStringContainsString('پرداخت ' . Fmt::id($stuck->id), $screen, 'still on the payment');
        self::assertStringNotContainsString('پرداخت ' . Fmt::id($other->id), $screen);
        self::assertSame(PaymentStatus::AwaitingReview, $other->refresh()->status, 'the next receipt untouched');
        self::assertContains(Nav::to('pyv', 'rt', $stuck->id), $this->callbacks($this->windowCall()), 'its retry right there');
    }

    /**
     * Approved, but the delivery taken by another process at that moment and not over yet: never said delivered, and the
     * review queue stays on it.
     */
    public function testADeliveryStillUnderWayIsNeverSaidDone(): void
    {
        $this->owner();
        $this->receiptPicture();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $orderId = $payment->order_id;
        $db = $this->db();
        $taken = false;
        $claim = 'update ' . $db->getQueryGrammar()->wrapTable('orders');
        $db->beforeExecuting(static function (string $query, array $bindings) use ($db, $orderId, $claim, &$taken): void {
            if (!$taken && str_starts_with($query, $claim) && in_array(OrderStatus::Processing->value, $bindings, true)) {
                $taken = true;
                $db->table('orders')->where('id', $orderId)->update(['status' => OrderStatus::Processing->value, 'updated_at' => now()]);
            }
        });

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'okn', $payment->id), chat: 7001));
        self::assertTrue($taken);
        self::assertSame([PaymentStatus::Paid, OrderStatus::Processing], [$payment->refresh()->status, $payment->order->status]);
        self::assertSame('پرداخت ' . Fmt::id($payment->id) . ' تایید شد ولی تحویلش هنوز تمام نشده است. کمی بعد دوباره نگاه کنید.', $this->popup());
        self::assertStringContainsString('پرداخت ' . Fmt::id($payment->id), implode("\n", $this->said()), 'still on the payment');
    }

    /**
     * An order paid and never delivered gave nothing: its refund's question says so, whatever it was for — never that a
     * service goes, days are taken back or the wallet pays —, and the toast says «به کیف پول» only when money went there.
     */
    public function testARefundOfAnOrderNeverDeliveredSaysNothingIsTakenBack(): void
    {
        $this->owner();
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['price' => '50000.00'], $server);
        $paid = fn(Order $order): Payment => $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $question = function (Payment $payment): string {
            $this->send($this->tap(Nav::to('pyv', 'rf', $payment->id), chat: 7001));

            return $this->said()[0];
        };
        $nothing = 'این سفارش تحویل نشده است، پس چیزی از مشتری پس گرفته نمی‌شود؛ بعد از بازپرداخت هم دیگر تحویل داده نمی‌شود.';

        $failed = $paid($this->purchaseOrder($this->ali, $plan, $server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد']));
        $said = $question($failed);
        self::assertStringContainsString('با بازپرداخت، ۵۰٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد. ' . $nothing, $said);
        self::assertStringNotContainsString('حذف می‌شود', $said);
        $this->send($this->tap($this->carrying(Nav::to('pyv', 'rfg', $failed->id)), chat: 7001));
        self::assertStringContainsString('به کیف پول بازپرداخت شد', (string) $this->popup());
        self::assertSame('50000.00', $this->ali->refresh()->balance());

        $topUp = $paid($this->topUpOrder($this->ali, '70000.00', ['status' => OrderStatus::Paid]));
        $said = $question($topUp);
        self::assertStringContainsString('۷۰٬۰۰۰ تومان را خودتان بیرون از فروشگاه به مشتری برگردانید. ' . $nothing, $said);
        self::assertStringNotContainsString('از کیف پول', $said, 'the wallet never had it');
        $this->send($this->tap($this->carrying(Nav::to('pyv', 'rfg', $topUp->id)), chat: 7001));
        self::assertSame('50000.00', $this->ali->refresh()->balance());

        $free = $paid($this->purchaseOrder($this->ali, $this->plan(['name' => 'Free', 'price' => '0'], $server), $server, ['status' => OrderStatus::Failed, 'amount' => '0', 'notes' => 'پنل جواب نداد']));
        self::assertStringContainsString('برای این سفارش پولی پرداخت نشده است', $question($free));
        $this->send($this->tap($this->carrying(Nav::to('pyv', 'rfg', $free->id)), chat: 7001));
        self::assertSame(PaymentStatus::Refunded, $free->refresh()->status);
        self::assertStringNotContainsString('کیف پول', (string) $this->popup(), 'no money went there');
    }

    /**
     * A renewal's receipt approved after another renewal came ahead of it that its checkout had not shown: never said
     * delivered — why it went to the wallet instead, the queue kept on it. A renewal a newer one replaced says by which,
     * its refund only the money; the newer one, onto another plan, the plan it left.
     */
    public function testARenewalApprovedThatWentToTheWalletIsSaidSoAndAReplacedOnesRefundOnlyTheMoney(): void
    {
        $this->owner();
        $this->receiptPicture();
        $this->withoutQr();
        $server = $this->sellingServer('Berlin');
        $basic = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $server);
        $gold = $this->plan(['name' => 'Gold', 'price' => '80000.00'], $server);
        $service = $this->mirrored($this->subscription($this->ali, $basic, $server, 'ali_1'));
        // A card checkout drawn while nothing was ahead; meanwhile a renewal paid from the wallet came ahead of it.
        $late = $this->service(OrderService::class)->openRenewal($this->ali, $service, $gold, RenewalMethod::Extend);
        $ahead = $this->renewing($service, $basic);
        $receipt = $this->receipt($this->cardPayment($late, $this->card));

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'show', $receipt->id), chat: 7001));
        $this->send($this->tap(Nav::to('pyv', 'okn', $receipt->id), chat: 7001));
        self::assertSame([PaymentStatus::Paid, OrderStatus::Cancelled], [$receipt->refresh()->status, $late->refresh()->status], 'its money in the wallet, nothing renewed');
        $said = implode("\n", [(string) $this->popup(), ...$this->said()]);
        self::assertStringContainsString('پرداخت ' . Fmt::id($receipt->id) . ' تایید شد ولی تمدید انجام نشد: ' . RenewalAheadUnseenException::REASON, $said);
        self::assertStringNotContainsString('تحویل داده شد', $said);
        self::assertStringContainsString('💳 پرداخت ' . Fmt::id($receipt->id), implode("\n", $this->said()), 'still on the payment');

        $replacing = $this->renewing($service, $gold);
        $this->send($this->tap(Nav::to('pyv', 'show', $ahead->payments()->sole()->id), chat: 7001));
        self::assertStringContainsString('جایگزین‌شده با: سفارش ' . Fmt::id($replacing->id) . ' — مبلغش برنگشت', Fmt::plain($this->said()[0]));
        self::assertContains(Nav::to('orv', 'show', $replacing->id, 'from.pyv.' . $ahead->payments()->sole()->id), $this->callbacks(0), 'the order that replaced it');
        $this->send($this->tap(Nav::to('pyv', 'rf', $ahead->payments()->sole()->id), chat: 7001));
        self::assertStringContainsString('روزها و حجم این تمدید وقتی سفارش ' . Fmt::id($replacing->id) . ' جایش را گرفت از سرویس برداشته شده بود؛ با بازپرداخت چیزی در سرویس عوض نمی‌شود.', $this->said()[0]);

        $this->send($this->tap(Nav::to('pyv', 'show', $replacing->payments()->sole()->id), chat: 7001));
        self::assertStringContainsString(Fmt::name('Basic') . ' ← ' . Fmt::name('Gold'), Fmt::plain($this->said()[0]), 'onto Gold, from Basic');
    }

    /**
     * A renewal's online page found paid at its gateway after another renewal came ahead of it that its checkout had not
     * shown: never ✅ — why it was not renewed, as an approval says it (its row's `not_renewed`). Refunding the renewal
     * that replaced one says the replaced one stays replaced; that one, refunded since, says its money came back.
     */
    public function testARenewalFoundPaidThatWentToTheWalletIsNoSuccessAndRefundsSayWhatStaysReplaced(): void
    {
        $this->owner();
        $this->withoutQr();
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $server = $this->sellingServer('Berlin');
        $basic = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $server);
        $gold = $this->plan(['name' => 'Gold', 'price' => '80000.00'], $server);
        $service = $this->mirrored($this->subscription($this->ali, $basic, $server, 'ali_1'));
        $orders = $this->service(OrderService::class);
        $late = $this->service(Checkout::class)->pay($this->ali, $this->cubePayMethod(), OrderType::Renewal, $gold->price, fn(?OrderKey $key): Order => $orders->openRenewal($this->ali, $service, $gold, RenewalMethod::Extend, $key))->payment()->refresh();
        $ahead = $this->renewing($service, $basic);

        $this->cubePay()->pay((string) $late->reference);
        $this->send($this->tap(Nav::to('pyv', 'ck', $late->id), chat: 7001));
        self::assertSame([PaymentStatus::Paid, OrderStatus::Cancelled], [$late->refresh()->status, Order::query()->findOrFail($late->order_id)->status], 'its money in the wallet, nothing renewed');
        $said = implode("\n", [(string) $this->popup(), ...$this->said()]);
        self::assertStringContainsString('پرداخت ' . Fmt::id($late->id) . ' در درگاه پرداخت شده بود ولی تمدید انجام نشد: ' . RenewalAheadUnseenException::REASON, $said);
        self::assertStringNotContainsString('✅ پرداخت ' . Fmt::id($late->id), $said, 'no success');

        $replacing = $this->renewing($service, $gold);
        $this->send($this->tap(Nav::to('pyv', 'rf', $replacing->payments()->sole()->id), chat: 7001));
        self::assertStringContainsString('با بازپرداخت، ۸۰٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد. زمان و حجمی که این تمدید به سرویس داده پس گرفته می‌شود', $this->said()[0], 'how much goes back, and what it gave goes');
        self::assertStringContainsString('سفارش ' . Fmt::id($ahead->id) . ' که این تمدید جایش را گرفت جایگزین‌شده می‌ماند: روزها و حجمش به سرویس برنمی‌گردد و بازپرداخت آن هم فقط مبلغش را برمی‌گرداند.', $this->said()[0], 'the one it replaced stays so');

        $this->send($this->tap(Nav::to('pyv', 'rf', $ahead->payments()->sole()->id), chat: 7001));
        $this->send($this->tap($this->carrying(Nav::to('pyv', 'rfg', $ahead->payments()->sole()->id)), chat: 7001));
        self::assertSame(OrderStatus::Refunded, $ahead->refresh()->status);
        $card = Fmt::plain(implode("\n", $this->said()));
        self::assertStringContainsString('جایگزین‌شده با: سفارش ' . Fmt::id($replacing->id) . ' — مبلغش با بازپرداخت برگشت', $card, 'refunded since: its money came back');
        self::assertStringNotContainsString('مبلغش برنگشت', $card);
    }

    public function testAReceiptOpenedFromACustomersListIsApprovedWhereItIs(): void
    {
        $this->owner();
        $this->receiptPicture();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '70000.00'), $this->card), messageId: 778);

        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id, 'from.uslp'), chat: 7001));
        $buttons = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('pyv', 'ok', $payment->id, 'r'), $buttons, 'approved and kept on screen — while it is still in review');
        self::assertNotContains(Nav::to('pyv', 'okn', $payment->id), $buttons, 'no walking the shop\'s queue from a customer\'s page');
        self::assertNotContains(Nav::to('pyv', 'nx', $payment->id), $buttons);
    }

    public function testAReceiptIsRejectedWithAReasonTyped(): void
    {
        $this->owner();
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));

        $this->send($this->tap(Nav::to('pyv', 'no', $payment->id), chat: 7001));
        self::assertStringContainsString('رد شود؟', $this->said()[0]);
        self::assertContains(Nav::to('pyv', 'non', $payment->id), $this->callbacks(0));

        $this->send($this->tap(Nav::to('pyv', 'non', $payment->id), chat: 7001));
        self::assertStringContainsString('دلیل رد کردن', $this->said()[0]);
        $this->send($this->message('مبلغ رسید با سفارش نمی‌خواند', chat: 7001));
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status, 'rejected through the panel\'s route');
        self::assertStringContainsString('مبلغ رسید با سفارش نمی‌خواند', (string) $payment->note);
        self::assertStringContainsString('رد شد', implode("\n", $this->said()));
    }

    public function testAPaymentWithoutAReceiptIsRemindedAndCancelled(): void
    {
        $this->owner();
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);

        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7001));
        self::assertStringContainsString('مشتری هنوز رسیدی نفرستاده است', $this->said()[0]);
        self::assertContains(Nav::to('pyv', 'rm', $payment->id, 0), $this->callbacks(0), 'the reminder carries how many were sent');

        $toAli = fn(): int => count(array_filter($this->telegram()->history, fn(array $call): bool => $call['method'] === 'sendMessage' && (string) ($call['params']['chat_id'] ?? '') === (string) $this->ali->telegram_id));
        $this->send($this->tap(Nav::to('pyv', 'rm', $payment->id, 0), chat: 7001));
        self::assertStringContainsString('یادآوری فرستاده شد', (string) $this->popup());
        self::assertSame(1, $toAli(), 'the customer reminded');
        self::assertContains(Nav::to('pyv', 'rm', $payment->id, 1), $this->callbacks($this->windowCall()), 'the next reminder, a deliberate one');

        // The same button again (a second tap, an old window): the customer is not told twice.
        $this->send($this->tap(Nav::to('pyv', 'rm', $payment->id, 0), chat: 7001));
        self::assertStringContainsString('دوباره فرستاده نشد', (string) $this->popup());
        self::assertSame(0, $toAli(), 'no second reminder');
        $this->send($this->tap(Nav::to('pyv', 'rm', $payment->id, 1), chat: 7001));
        self::assertSame(1, $toAli(), 'one from the window drawn after it reminds again');

        $this->send($this->tap(Nav::to('pyv', 'cx', $payment->id), chat: 7001));
        self::assertStringContainsString('لغو شود؟', $this->said()[0], 'asked first');
        $this->send($this->tap(Nav::to('pyv', 'cxg', $payment->id, 'pending'), chat: 7001));
        self::assertSame(PaymentStatus::Cancelled, $payment->refresh()->status);
    }

    public function testAReminderThatNeverReachedTheCustomerMayBeTriedAgainFromTheSameWindow(): void
    {
        $this->owner();
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);
        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7001));
        $ali = (string) $this->ali->telegram_id;
        $this->telegram()->on('sendMessage', static fn(array $params): mixed => (string) ($params['chat_id'] ?? '') === $ali ? FakeTelegram::error(403, 'Forbidden: bot was blocked by the user') : ['message_id' => 500]);

        $this->send($this->tap(Nav::to('pyv', 'rm', $payment->id, 0), chat: 7001));
        self::assertStringContainsString('یادآوری فرستاده نشد', (string) $this->popup());
        self::assertContains(Nav::to('pyv', 'rm', $payment->id, 0), $this->callbacks($this->windowCall()), 'nothing reached them: nothing counted');

        $this->send($this->tap(Nav::to('pyv', 'rm', $payment->id, 0), chat: 7001));
        self::assertStringContainsString('یادآوری فرستاده نشد', (string) $this->popup(), 'tried again, never «sent a moment ago»');
    }

    /**
     * «لغو پرداخت» on an online payment held for support after its order was dropped unpaid: asked first in its own words —
     * nothing is cancelled, nobody told —, then support's name goes on it.
     */
    public function testSettlingAPaymentHeldAfterItsOrderClosedPromisesNoCancellation(): void
    {
        $this->owner();
        $order = $this->topUpOrder($this->ali, '50000.00', ['status' => OrderStatus::Cancelled]);
        $payment = $this->cardPayment($order, $this->cubePayMethod(), ['status' => PaymentStatus::Cancelled, 'link' => 'https://pay.example/x', 'link_expires_at' => now()->subHour(), 'invoice' => ['held' => 'paid short']]);

        $this->send($this->tap(Nav::to('pyv', 'cx', $payment->id), chat: 7001));
        $asked = $this->said()[0];
        self::assertStringContainsString('تسویه‌شده ثبت شود؟', $asked);
        self::assertStringContainsString('پیامی برای مشتری نمی‌رود', $asked);
        self::assertStringNotContainsString('سفارشش هم لغو می‌شود', $asked);
        self::assertStringContainsString('پرداخت را در پنل درگاه بررسی کنید', $asked);
        // In Telegram Stars there is no gateway's panel to look in.
        $stars = $this->cardPayment($order, $this->starsMethod(), ['status' => PaymentStatus::Cancelled, 'link' => 'https://t.me/$x', 'link_expires_at' => now()->subHour(), 'invoice' => ['held' => 'other Stars']]);
        $this->send($this->tap(Nav::to('pyv', 'cx', $stars->id), chat: 7001));
        self::assertStringContainsString('پرداخت را در تراکنش‌های ستاره ربات در تلگرام بررسی کنید', $this->said()[0]);

        $this->telegram()->reset();
        $this->send($this->tap(Nav::to('pyv', 'cxg', $payment->id, 'cancelled'), chat: 7001));
        self::assertStringContainsString('تسویه‌شده ثبت شد', (string) $this->popup());
        self::assertSame([PaymentStatus::Cancelled, false], [$payment->refresh()->status, $payment->reviewer === null]);
        self::assertSame([], $this->telegram()->sentTo((int) $this->ali->telegram_id), 'the customer is not told');
    }

    public function testAnOnlinePaymentIsAskedOfItsGateway(): void
    {
        $this->owner();
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $method = $this->cubePayMethod();
        $orders = $this->service(OrderService::class);
        $payment = $this->service(Checkout::class)->pay($this->ali, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->ali, 50000, $key))->payment()->refresh();

        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7001));
        self::assertStringContainsString('نتیجه‌اش را درگاه می‌گوید', $this->said()[0], 'no receipt: the gateway says');
        self::assertStringContainsString('شناسه در درگاه', $this->said()[0]);
        self::assertContains(Nav::to('pyv', 'ck', $payment->id), $this->callbacks(0));
        self::assertStringNotContainsString(Nav::to('pyv', 'ok', $payment->id), implode("\n", $this->callbacks(0)), 'nobody approves it by hand');

        $this->send($this->tap(Nav::to('pyv', 'ck', $payment->id), chat: 7001));
        self::assertStringContainsString('هنوز در درگاه پرداخت نشده است', (string) $this->popup());

        $this->cubePay()->pay((string) $payment->reference);
        $this->send($this->tap(Nav::to('pyv', 'ck', $payment->id), chat: 7001));
        self::assertStringContainsString('در درگاه پرداخت شده بود؛ تایید شد و کیف پول شارژ شد', (string) $this->popup());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'settled on the gateway\'s word');
    }

    public function testAnOnlinePaymentPaidAfterItsOrderClosedSaysWhyItWentToTheWallet(): void
    {
        $this->owner();
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $method = $this->cubePayMethod();
        $orders = $this->service(OrderService::class);
        $payment = $this->service(Checkout::class)->pay($this->ali, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->ali, 50000, $key))->payment()->refresh();
        $payment->order()->sole()->forceFill(['status' => OrderStatus::Cancelled])->save();

        $this->cubePay()->pay((string) $payment->reference);
        $this->send($this->tap(Nav::to('pyv', 'ck', $payment->id), chat: 7001));
        self::assertTrue($payment->refresh()->wentToWallet());
        self::assertSame('✅ پرداخت ' . Fmt::id($payment->id) . ' در درگاه پرداخت شده بود؛ ' . PaymentService::NOTE_TO_WALLET, $this->popup(), 'why, in the payment\'s own note');
    }

    /**
     * A renewal's online page paid after its order was cancelled: paid, a renewal, its order cancelled — yet a late
     * payment like any other, no renewal not delivered. Its row's `not_renewed` tells them apart, not the three together.
     */
    public function testARenewalsPagePaidAfterItsOrderWasCancelledIsALatePaymentNotARenewalNotDelivered(): void
    {
        $this->owner();
        $this->withoutQr();
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $server = $this->sellingServer('Berlin');
        $basic = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $server);
        $service = $this->mirrored($this->subscription($this->ali, $basic, $server, 'ali_1'));
        $orders = $this->service(OrderService::class);
        $payment = $this->service(Checkout::class)->pay($this->ali, $this->cubePayMethod(), OrderType::Renewal, $basic->price, fn(?OrderKey $key): Order => $orders->openRenewal($this->ali, $service, $basic, RenewalMethod::Extend, $key))->payment()->refresh();
        $payment->order()->sole()->forceFill(['status' => OrderStatus::Cancelled])->save();

        $this->cubePay()->pay((string) $payment->reference);
        $this->send($this->tap(Nav::to('pyv', 'ck', $payment->id), chat: 7001));
        self::assertSame([true, false], [$payment->refresh()->wentToWallet(), $payment->notRenewed()]);
        self::assertSame('✅ پرداخت ' . Fmt::id($payment->id) . ' در درگاه پرداخت شده بود؛ ' . PaymentService::NOTE_TO_WALLET, $this->popup(), 'a late payment, said as one');
    }

    public function testReceiptsAreDismissedTogether(): void
    {
        $this->staff();
        $first = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card));
        $second = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '70000.00'), $this->card), messageId: 778);
        $third = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '90000.00'), $this->card), messageId: 779);

        $this->send($this->tap(Nav::to('py', 'f', 'status', 'awaiting_review'), chat: 7100));
        self::assertContains(Nav::to('pyx'), $this->callbacks(0), 'a shop\'s admin, no grant asked');
        self::assertContains(Nav::to('pyx', 'all'), $this->callbacks(0));

        $this->send($this->tap(Nav::to('pyx'), chat: 7100));
        $this->send($this->tap(Nav::to('pyx', 't', $first->id), chat: 7100));
        self::assertContains('✅ ۵۰٬۰۰۰ تومان · Ali · ' . Fmt::id($first->id), $this->buttonLabels(0), 'ticked');
        $this->send($this->tap(Nav::to('pyx', 'dis'), chat: 7100));
        self::assertStringContainsString('۱ رسید انتخاب‌شده رد شود؟', $this->said()[0]);
        self::assertSame([Sales::WITHOUT_NOTE, Sales::WITH_NOTE, Words::CANCEL], $this->buttonLabels(0), 'with a note, without (drawn right to left), or not at all');
        $this->send($this->tap($this->marked(Nav::to('pyx', 'dig')), chat: 7100));
        self::assertStringContainsString('۱ رسید رد شد', (string) $this->popup());
        self::assertSame([PaymentStatus::Failed, PaymentStatus::AwaitingReview], [$first->refresh()->status, $second->refresh()->status]);

        $this->send($this->tap(Nav::to('pyx', 'all'), chat: 7100));
        self::assertStringContainsString('همه ۲ رسیدی', $this->said()[0]);
        $shown = now()->getTimestamp();
        self::assertContains(Nav::to('pyx', 'aln', $shown), $this->callbacks(0), 'the moment the confirmation was shown goes with it');
        // A receipt that came while the admin read the confirmation is left for them to see.
        Carbon::setTestNow(now()->addMinute());
        $late = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '30000.00'), $this->card), messageId: 780);
        $this->send($this->tap(Nav::to('pyx', 'aln', $shown), chat: 7100));
        $this->send($this->message('رسید تکراری بود', chat: 7100));
        self::assertSame([PaymentStatus::Failed, PaymentStatus::Failed], [$second->refresh()->status, $third->refresh()->status]);
        self::assertSame(PaymentStatus::AwaitingReview, $late->refresh()->status, 'held to what had come by the confirmation');
        self::assertStringContainsString('۲ رسید رد شد', implode("\n", $this->said()));
    }

    public function testNoReceiptWaitingOffersNothingToDismissOrReview(): void
    {
        $this->owner();
        $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);

        $this->send($this->tap(Nav::to('pyx'), chat: 7001));
        self::assertStringContainsString('فعلا رسیدی منتظر بررسی نیست', $this->said()[0]);
        $buttons = $this->callbacks(0);
        foreach ([Nav::to('pyx', 'pa'), Nav::to('pyx', 'all'), Nav::to('pyv', 'nx', 0)] as $none) {
            self::assertNotContains($none, $buttons, $none);
        }
        self::assertContains(Nav::to('py'), $buttons, 'the way back to the payments');
    }

    public function testAnAdminApprovesAPaymentByHandAsTheOwnerDoes(): void
    {
        $this->staff();
        $this->owner();
        $pending = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);

        $this->send($this->tap(Nav::to('pyv', 'show', $pending->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'ok', $pending->id, 'pending'), $this->callbacks($this->windowCall()), 'the owner approves one by hand');
        $this->send($this->tap(Nav::to('pyv', 'show', $pending->id), chat: 7100));
        self::assertContains(Nav::to('pyv', 'ok', $pending->id, 'pending'), $this->callbacks($this->windowCall()), 'an admin too: no receipt asked first');

        $this->send($this->tap(Nav::to('pyv', 'ok', $pending->id, 'pending'), chat: 7100));
        self::assertSame([PaymentStatus::Paid, 'tg:7100'], [$pending->refresh()->status, $pending->reviewer], 'approved under their own name');
    }

    public function testAnAdminNeverApprovesTheirOwnPayment(): void
    {
        $admin = $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
        $own = $this->receipt($this->cardPayment($this->topUpOrder($admin, '50000.00'), $this->card));

        $this->send($this->tap(Nav::to('pyv', 'ok', $own->id, 'r'), chat: 7100));
        self::assertSame(ActorRefusedException::OWN_PAYMENT, $this->popup(), 'another admin\'s to approve');
        self::assertSame(PaymentStatus::AwaitingReview, $own->refresh()->status);
    }

    public function testTheBankSmsAreListedWithWhatCameOfEach(): void
    {
        $this->owner();
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $matched = Deposit::query()->create(['source' => 'forapp', 'external_id' => 'sms-1', 'status' => DepositStatus::Matched, 'amount_rial' => 500000, 'bank' => 'ملت', 'sender' => '+98700', 'body' => 'واریز ۵۰۰٬۰۰۰ ریال', 'payment_id' => $payment->id, 'received_at' => now()]);
        $lost = Deposit::query()->create(['source' => 'forapp', 'external_id' => 'sms-2', 'status' => DepositStatus::Unmatched, 'amount_rial' => 120000, 'note' => 'پرداختی با این مبلغ باز نیست.', 'received_at' => now()]);

        $this->send($this->tap(Nav::to('dp'), chat: 7001));
        self::assertStringContainsString('تایید خودکار واریز خاموش است', $this->said()[0], 'said while it is off');
        self::assertContains(Nav::to('dpv', 'show', $matched->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('dp', 'f', 'status', 'unmatched'), chat: 7001));
        self::assertSame([Nav::to('dpv', 'show', $lost->id)], array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, 'a:dpv:'))));

        $this->send($this->tap(Nav::to('dp', 'f', 'status', '_'), chat: 7001));
        $this->send($this->tap(Nav::to('dpv', 'show', $matched->id), chat: 7001));
        self::assertStringContainsString('واریز ۵۰۰٬۰۰۰ ریال', $this->said()[0], 'the SMS as it came');
        self::assertStringContainsString('متن پیامک', $this->said()[0]);
        self::assertContains(Nav::to('pyv', 'show', $payment->id, 'from.dpv.' . $matched->id), $this->callbacks(0), 'the payment it approved, its way back the deposit');

        // Rikhtam sends no SMS, only what it read of one: said so, as the panel does.
        $told = Deposit::query()->create(['source' => 'rikhtam', 'external_id' => 'rk-1', 'status' => DepositStatus::Unmatched, 'amount_rial' => 130000, 'body' => 'واریز به حساب ····1234', 'received_at' => now()]);
        $this->send($this->tap(Nav::to('dp'), chat: 7001));
        self::assertStringContainsString('فوراپ از گوشی فروشگاه یا ریختم', $this->said()[0]);
        $this->send($this->tap(Nav::to('dpv', 'show', $told->id), chat: 7001));
        self::assertStringContainsString('ریختم خود پیامک را نمی‌فرستد', $this->said()[0]);
        self::assertStringContainsString('آنچه ریختم فرستاد', $this->said()[0]);
        self::assertStringNotContainsString('متن پیامک', $this->said()[0]);
    }

    public function testAnAdminReadsTheDepositsWithTheWayToTheirSwitch(): void
    {
        $this->staff();
        Deposit::query()->create(['source' => 'forapp', 'external_id' => 'sms-1', 'status' => DepositStatus::Unmatched, 'amount_rial' => 120000, 'received_at' => now()]);

        $this->send($this->tap(Nav::to('hl'), chat: 7100));
        self::assertContains(Nav::to('dp'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('dp'), chat: 7100));
        self::assertStringContainsString('تایید خودکار واریز خاموش است', $this->said()[0], 'said while it is off, as to the owner');
        self::assertContains(Nav::to(DepositSettingsScreen::ID), $this->callbacks(0), 'with the way to its switch');
    }

    public function testAnAdminsOwnPaymentOffersNoApprovalNorRefundAndAnotherAdminBoth(): void
    {
        $boss = $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7200, 'first_name' => 'Reza', 'role' => UserRole::Admin]);
        $this->receiptPicture();
        $inReview = $this->receipt($this->cardPayment($this->topUpOrder($boss, '50000.00'), $this->card));
        $pending = $this->cardPayment($this->topUpOrder($boss, '30000.00'), $this->card);
        $note = 'این پرداخت خود شماست؛ تایید یا بازپرداختش با مدیر دیگری است.';

        // Their receipt in review, in the shop's queue: drawn as its picture, the approvals under it another admin's.
        $this->send($this->tap(Nav::to('pyv', 'show', $inReview->id, 'from.py'), chat: 7100));
        self::assertContains('editMessageMedia', $this->calls(), 'the receipt\'s picture, its facts the caption');
        $buttons = $this->callbacks($this->windowCall());
        self::assertNotContains(Nav::to('pyv', 'okn', $inReview->id), $buttons, '«تایید و …، بعدی»');
        self::assertNotContains(Nav::to('pyv', 'ok', $inReview->id, 'r'), $buttons);
        self::assertContains(Nav::to('pyv', 'no', $inReview->id, 'q'), $buttons, 'rejecting stays');
        self::assertContains(Nav::to('pyv', 'nx', $inReview->id), $buttons, 'and the next receipt');
        self::assertContains(Nav::to('pyv', 'cx', $inReview->id), $buttons, 'and cancelling');
        self::assertStringContainsString($note, implode("\n", $this->said()), 'said in the caption');

        // Opened from a customer's list: the plain approval none either.
        $this->send($this->tap(Nav::to('pyv', 'show', $inReview->id, 'from.uslp'), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertNotContains(Nav::to('pyv', 'ok', $inReview->id, 'r'), $buttons);
        self::assertContains(Nav::to('pyv', 'no', $inReview->id), $buttons);

        // An open card payment without a receipt: no approval by hand; the reminder and the cancel stay.
        $this->send($this->tap(Nav::to('pyv', 'show', $pending->id), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertNotContains(Nav::to('pyv', 'ok', $pending->id, 'pending'), $buttons);
        self::assertContains(Nav::to('pyv', 'rm', $pending->id, 0), $buttons);
        self::assertContains(Nav::to('pyv', 'cx', $pending->id), $buttons);
        self::assertStringContainsString($note, implode("\n", $this->said()));

        // Another admin sees every one of them, and approves it.
        $this->send($this->tap(Nav::to('pyv', 'show', $inReview->id, 'from.py'), chat: 7200));
        self::assertContains(Nav::to('pyv', 'okn', $inReview->id), $this->callbacks($this->windowCall()));
        self::assertStringNotContainsString('خود شماست', implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('pyv', 'show', $pending->id), chat: 7200));
        self::assertContains(Nav::to('pyv', 'ok', $pending->id, 'pending'), $this->callbacks($this->windowCall()));
        $this->send($this->tap(Nav::to('pyv', 'ok', $pending->id, 'pending'), chat: 7200));
        self::assertSame(PaymentStatus::Paid, $pending->refresh()->status);

        // Paid: its refund another admin's too.
        $this->send($this->tap(Nav::to('pyv', 'show', $pending->id), chat: 7100));
        self::assertNotContains(Nav::to('pyv', 'rf', $pending->id), $this->callbacks($this->windowCall()));
        self::assertStringContainsString($note, implode("\n", $this->said()));
        $balance = $boss->refresh()->balance();
        $this->send($this->tap(Nav::to('pyv', 'rfg', $pending->id, RefundTerms::now($pending->refresh())), chat: 7100));
        self::assertSame(ActorRefusedException::OWN_PAYMENT, $this->popup(), 'the refund\'s yes pressed all the same: the server\'s no');
        self::assertSame([PaymentStatus::Paid, $balance], [$pending->refresh()->status, $boss->refresh()->balance()]);
        $this->send($this->tap(Nav::to('pyv', 'show', $pending->id), chat: 7200));
        self::assertContains(Nav::to('pyv', 'rf', $pending->id), $this->callbacks($this->windowCall()));

        // A button kept is one the server takes from them.
        $this->send($this->tap(Nav::to('pyv', 'nog', $inReview->id), chat: 7100));
        self::assertSame([PaymentStatus::Failed, 'tg:7100'], [$inReview->refresh()->status, $inReview->reviewer], 'their own receipt rejected');
    }

    public function testAnAdminsOwnPaymentKeepsItsRetryAndItsGatewaysCheck(): void
    {
        $boss = $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7200, 'first_name' => 'Reza', 'role' => UserRole::Admin]);
        $this->withoutQr();
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $server);
        $server->forceFill(['is_active' => false])->save();
        $stuck = $this->cardPayment($this->purchaseOrder($boss, $plan, $server), $this->card);

        $this->send($this->tap(Nav::to('pyv', 'ok', $stuck->id, 'pending'), chat: 7200));
        self::assertSame(PaymentStatus::Paid, $stuck->refresh()->status, 'approved by another admin');
        self::assertStringContainsString('تحویل انجام نشد', (string) $this->popup());

        $this->send($this->tap(Nav::to('pyv', 'show', $stuck->id), chat: 7100));
        $buttons = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('pyv', 'rt', $stuck->id), $buttons, 'the delivery\'s retry stays');
        self::assertNotContains(Nav::to('pyv', 'rf', $stuck->id), $buttons);
        self::assertStringContainsString('این پرداخت خود شماست', implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('pyv', 'show', $stuck->id), chat: 7200));
        self::assertContains(Nav::to('pyv', 'rf', $stuck->id), $this->callbacks($this->windowCall()));

        $this->send($this->tap(Nav::to('pyv', 'rt', $stuck->id), chat: 7100));
        self::assertStringContainsString('باز هم تحویل نشد', (string) $this->popup(), 'their retry taken, its server still down');

        // An online payment of theirs: asked of its gateway as anyone's; nothing hidden, nothing said.
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $method = $this->cubePayMethod();
        $orders = $this->service(OrderService::class);
        $online = $this->service(Checkout::class)->pay($boss, $method, OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($boss, 50000, $key))->payment()->refresh();
        $this->send($this->tap(Nav::to('pyv', 'show', $online->id), chat: 7100));
        self::assertContains(Nav::to('pyv', 'ck', $online->id), $this->callbacks($this->windowCall()));
        self::assertContains(Nav::to('pyv', 'cx', $online->id), $this->callbacks($this->windowCall()));
        self::assertStringNotContainsString('خود شماست', implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('pyv', 'ck', $online->id), chat: 7100));
        self::assertStringContainsString('هنوز در درگاه پرداخت نشده است', (string) $this->popup());
    }

    /**
     * A BitPay.ir payment whose customer paid and never came back: «استعلام از درگاه» says BitPay could not be asked, and
     * «ثبت شماره تراکنش» takes the transaction id BitPay's panel shows — typed in Persian digits —, asked of BitPay as the
     * return would have been (the panel's route): paid, it settles.
     */
    public function testAPaymentNoReturnNamedIsGivenTheTransactionIdTyped(): void
    {
        $this->owner();
        $this->config(['app.url' => 'https://shop.example']);
        $bitpay = $this->bitPayIr();
        $orders = $this->service(OrderService::class);
        $payment = $this->service(Checkout::class)->pay($this->ali, $this->bitPayIrMethod(), OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->ali, 50000, $key))->payment()->refresh();
        $paid = $bitpay->pay((string) $payment->reference);

        $this->send($this->tap(Nav::to('pyv', 'show', $payment->id), chat: 7001));
        self::assertContains(Nav::to('pyv', 'tx', $payment->id), $this->callbacks($this->windowCall()));
        $this->send($this->tap(Nav::to('pyv', 'ck', $payment->id), chat: 7001));
        self::assertStringContainsString('از درگاه پرسیده نشد', implode("\n", [...$this->said(), (string) $this->popup()]));

        $this->send($this->tap(Nav::to('pyv', 'tx', $payment->id), chat: 7001));
        self::assertStringContainsString('شماره تراکنش', $this->said()[0]);
        self::assertStringContainsString("شماره فاکتورش {$payment->id} است", $this->said()[0]);
        // Not a transaction id of BitPay's: the panel's refusal, in its words — nothing asked.
        $this->send($this->message('12ab', chat: 7001));
        self::assertStringContainsString('این شماره تراکنشی از این درگاه نیست', implode("\n", [...$this->said(), (string) $this->popup()]));
        self::assertSame([PaymentStatus::Pending, null], [$payment->refresh()->status, $payment->invoice['heard'] ?? null]);
        self::assertCount(0, $bitpay->callsTo('/gateway-result-second'));
        $this->send($this->tap(Nav::to('pyv', 'tx', $payment->id), chat: 7001));
        $this->send($this->message(Persian::digits($paid), chat: 7001));
        self::assertSame([PaymentStatus::Paid, $paid], [$payment->refresh()->status, $payment->reference], 'through the panel\'s route');
        self::assertStringContainsString('در درگاه پرداخت شده بود', implode("\n", $this->said()));
    }

    /** A top-up's refund takes the commission it earned out of the referrer's wallet: its question says how much, and that it may be refused for it. */
    public function testATopUpsRefundSaysTheReferrersCommissionGoesBackToo(): void
    {
        $this->owner();
        $this->referralProgram();
        $question = function (Payment $payment): string {
            $this->send($this->tap(Nav::to('pyv', 'rf', $payment->id), chat: 7001));

            return $this->said()[0];
        };
        $orders = $this->service(OrderService::class);

        self::assertStringNotContainsString('پورسانت', $question($this->paidByCard($orders->openTopUp($this->ali, 50000), $this->card)), 'nobody invited them');

        $this->ali->forceFill(['referred_by' => $this->customer(['telegram_id' => 7300])->id])->save();
        self::assertStringContainsString(
            'اگر خرجش کرده باشد، بازپرداخت انجام نمی‌شود. پورسانتی که این شارژ برای معرف مشتری آورد (۶٬۰۰۰ تومان) هم از کیف پول معرف کم می‌شود؛ اگر معرف آن را خرج کرده باشد، بازپرداخت انجام نمی‌شود.',
            $question($this->paidByCard($orders->openTopUp($this->ali->refresh(), 60000), $this->card)),
        );
    }

    /** Telegram hands the receipt's picture over: a JPEG. */
    private function receiptPicture(): void
    {
        $this->telegram()->on('getFile', static fn(): array => ['file_id' => 'receipt-1', 'file_path' => 'photos/file_1.jpg']);
        $this->telegram()->on('file_1.jpg', static fn(): Response => new Response(200, ['Content-Type' => 'image/jpeg'], "\xFF\xD8\xFF\xE0" . str_repeat("\0", 32)));
    }

    /** One of the shop's admins, 7100, managing from the bot. */
    private function staff(): void
    {
        $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);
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
