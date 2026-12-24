<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Admin\Api\PaymentsController;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\OrderNotPayableException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\CubePay\CubePayGateway;
use App\Modules\Payments\Enums\CancelOutcome;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\ReceiptHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Input;
use App\Support\Money;
use App\Support\Validation;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;

/**
 * The payments screen: tabs, search, days and the paid total, the receipt served from Telegram, and the review operations —
 * approve (even a refused receipt), reject, cancel (with the open order unless another receipt is in review), remind, retry
 * — each told as a bare reply to the receipt; an online payment asked of its gateway («استعلام از درگاه»), and one paid
 * after its order closed read as gone to the wallet. Refunds are PaymentRefundsTest's.
 */
final class AdminPaymentsApiTest extends HttpTestCase
{
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->loginAsAdmin();

        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali_r']);
        $this->card = $this->cardMethod();
    }

    public function testTheListCarriesTheReviewQueueCountAndFilters(): void
    {
        $sara = $this->customer(['telegram_id' => 1002, 'first_name' => 'Sara']);
        // An order nobody started paying: the orders and the payments are numbered apart from here on.
        $this->topUpOrder($sara, '10000.00');
        $waiting = $this->topUpAwaitingReview('50000.00', note: 'واریز از ملت');
        $server = $this->sellingServer();
        $bought = $this->buy($sara, $this->plan(on: $server), $server);
        $paid = $bought->payments()->sole();

        $data = $this->decode($this->get('/api/admin/payments'));
        self::assertSame([$paid->id, $waiting->id], array_column($data['payments'], 'id'), 'newest first');
        self::assertSame(1, $data['meta']['awaiting_review']);
        self::assertSame(2, $data['meta']['total']);

        $row = $data['payments'][1];
        self::assertSame('awaiting_review', $row['status']);
        self::assertSame($this->card->label, $row['method']);
        self::assertSame('manual', $row['kind'], 'how the driver settles, from its descriptor');
        self::assertSame(['id' => $this->ali->id, 'name' => 'Ali', 'username' => 'ali_r', 'telegram_id' => 1001, 'email' => null], $row['user']);
        self::assertSame(OrderType::WalletTopUp->value, $row['order']['type'], 'the panel words the type itself');
        self::assertSame(['name' => null, 'note' => 'واریز از ملت', 'sent_at' => $row['receipt']['sent_at']], $row['receipt']);
        self::assertNotNull($row['receipt']['sent_at']);
        self::assertNull($row['reviewer']);
        self::assertSame('6037 •••• •••• 1119 · AmoBot', $row['summary'], 'the card the customer was told to pay to, and whose it is');
        self::assertSame(['approve' => true, 'reject' => true, 'cancel' => true, 'remind' => false, 'retry' => false, 'refund' => false, 'check' => false, 'transaction' => false, 'rikhtam' => false], $row['actions']);

        $wallet = $data['payments'][0];
        self::assertSame(['instant', null, null], [$wallet['kind'], $wallet['summary'], $wallet['receipt']], 'the wallet has no card to show, and no receipt');
        self::assertSame(['approve' => false, 'reject' => false, 'cancel' => false, 'remind' => false, 'retry' => false, 'refund' => true, 'check' => false, 'transaction' => false, 'rikhtam' => false], $wallet['actions']);

        $ids = fn(string $query): array => array_column($this->decode($this->get("/api/admin/payments?{$query}"))['payments'], 'id');
        self::assertSame([$waiting->id], $ids('status=awaiting_review'));
        self::assertSame([$paid->id], $ids('search=Sara'));
        self::assertSame([$waiting->id], $ids('search=@ali'));
        self::assertSame([$waiting->id], $ids('search=1001'), 'by Telegram id');
        self::assertSame([$waiting->id], $ids('search=' . urlencode("#{$waiting->id}")), 'by its number');
        self::assertSame([$paid->id], $ids("search={$bought->id}"), "a bare number: its own, or its order's");
        self::assertNotSame($paid->id, $bought->id, 'numbered apart');
        self::assertSame([], $ids('search=' . urlencode("#{$bought->id}")), '«#n» is the payment numbered n alone — how another screen links to one');
    }

    public function testOnePaymentIsReadAsTheListShowsIt(): void
    {
        $waiting = $this->topUpAwaitingReview('50000.00');

        $listed = $this->decode($this->get('/api/admin/payments'))['payments'][0];
        self::assertSame(['payment' => $listed], $this->decode($this->get("/api/admin/payments/{$waiting->id}")));
        self::assertSame(404, $this->get('/api/admin/payments/999999')->getStatusCode());
    }

    /** Who of the shop's admins decided each, by their account's name — read once for the whole list, not once a row. */
    public function testEachAdminsDecisionCarriesTheirNameReadOnceForTheList(): void
    {
        $this->admin(['telegram_id' => 7101, 'first_name' => 'Reza', 'last_name' => null]);
        $this->admin(['telegram_id' => 7103, 'username' => 'nima', 'first_name' => 'Nima']);
        $decided = function (string $reviewer): Payment {
            $payment = $this->topUpAwaitingReview('50000.00');
            $payment->forceFill(['status' => PaymentStatus::Cancelled, 'reviewer' => $reviewer])->save();

            return $payment;
        };
        $byOwner = $decided(self::ADMIN_USERNAME);
        // What the list reads (a request may also write down a change of its own).
        $queries = function (): int {
            $this->db()->flushQueryLog();
            $this->get('/api/admin/payments');

            return count(array_filter(array_column($this->db()->getQueryLog(), 'query'), static fn(string $query): bool => str_starts_with($query, 'select')));
        };
        $this->db()->enableQueryLog();
        try {
            $queries(); // whatever a first request reads once
            $one = $queries();
            $byReza = $decided('tg:7101');
            $byNima = $decided('@nima');
            $three = $queries();
        } finally {
            $this->db()->disableQueryLog();
            $this->db()->flushQueryLog();
        }

        $rows = $this->decode($this->get('/api/admin/payments'))['payments'];
        self::assertSame([$byNima->id => 'Nima', $byReza->id => 'Reza', $byOwner->id => null], array_column($rows, 'reviewer_name', 'id'), "the admins' names; none for the owner");
        self::assertSame(['@nima', 'tg:7101', self::ADMIN_USERNAME], array_column($rows, 'reviewer'), 'each as kept, beside it');
        self::assertSame($one + 1, $three, 'one query for the names of every row');
        self::assertSame('Reza', $this->decode($this->get("/api/admin/payments/{$byReza->id}"))['payment']['reviewer_name'], 'one payment as the list shows it');
    }

    public function testARenewalIsShownOnItsServicesServerAsTheOrdersScreenShowsIt(): void
    {
        $server = $this->sellingServer();
        $bought = $this->buy($this->ali, $this->plan(on: $server), $server);
        $renewal = $this->renew($bought->refresh()->subscription ?? self::fail('The purchase made no service.'));
        $topUp = $this->topUpAwaitingReview('50000.00');

        $servers = array_column(array_column($this->decode($this->get('/api/admin/payments'))['payments'], 'order'), 'server', 'id');
        self::assertSame([$topUp->order_id => null, $renewal->id => 'آلمان', $bought->id => 'آلمان'], $servers, 'a renewal names no server of its own: it is where its service is; a top-up is on none');
        self::assertSame('آلمان', $this->decode($this->get("/api/admin/orders/{$renewal->id}"))['order']['server']['name'], 'as on the orders screen');
    }

    public function testTheListNarrowsToTheShopsDaysAndSaysWhatItTookIn(): void
    {
        // 20:00 UTC on the 5th is 23:30 on the 5th in Tehran; 21:00 UTC is already 00:30 on the 6th there.
        Carbon::setTestNow(Carbon::parse('2026-10-05 20:00:00', 'UTC'));
        $fifth = $this->cardPayment($this->topUpOrder($this->ali, '10000.00'), $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-10-05 21:00:00', 'UTC'));
        $paid = $this->cardPayment($this->topUpOrder($this->ali, '30000.00'), $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $waiting = $this->topUpAwaitingReview('50000.00');
        Carbon::setTestNow(Carbon::parse('2026-10-06 21:00:00', 'UTC'));
        $seventh = $this->cardPayment($this->topUpOrder($this->ali, '7000.00'), $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2026-10-08 12:00:00', 'UTC'));
        $list = fn(string $query): array => $this->decode($this->get("/api/admin/payments?{$query}"));
        $ids = static fn(array $data): array => array_column($data['payments'], 'id');

        $sixth = $list('from=2026-10-06&to=2026-10-06');
        self::assertSame([$waiting->id, $paid->id], $ids($sixth), "the shop's day, not UTC's");
        self::assertSame([1, '30000.00', 1], [$sixth['meta']['paid'], $sixth['meta']['paid_amount'], $sixth['meta']['awaiting_review']], 'what came in: the paid ones alone; the queue whatever the days');

        self::assertSame([$seventh->id, $waiting->id, $paid->id], $ids($list('from=2026-10-06')), 'from a day on');
        self::assertSame([$fifth->id], $ids($list('to=2026-10-05')), 'up to a day');
        $this->unchecked(); // bounds no panel sends: its date picker gives dates
        $all = $list('from=yesterday&to=2026-13-01');
        self::assertCount(4, $all['payments'], 'a bound that is no date is no bound');
        self::assertSame([3, '47000.00'], [$all['meta']['paid'], $all['meta']['paid_amount']]);
    }

    public function testTheReceiptIsFetchedFromTelegramAndServedInline(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00');
        $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\0", 32);
        $this->telegram()->reply(['file_id' => 'receipt-1', 'file_path' => 'photos/file_1.jpg']);
        $this->telegram()->raw(new Response(200, ['Content-Type' => 'image/jpeg'], $jpeg));

        $response = $this->get("/api/admin/payments/{$payment->id}/receipt");

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/jpeg', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('inline', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('private, max-age=300', $response->getHeaderLine('Cache-Control'), 'kept a while by the reviewer\'s browser alone');
        self::assertSame($jpeg, (string) $response->getBody());
        self::assertSame('receipt-1', $this->telegram()->params(0)['file_id']);
        self::assertStringEndsWith('/file/bot' . FakeTelegram::TOKEN . '/photos/file_1.jpg', (string) $this->telegram()->history[1]['request']->getUri());

        // Read again a moment later: the bytes kept a while, Telegram not asked — even out of reach.
        $this->telegram()->fail(502, 'Bad Gateway');
        $again = $this->get("/api/admin/payments/{$payment->id}/receipt");
        self::assertSame([200, $jpeg], [$again->getStatusCode(), (string) $again->getBody()]);

        // Once that while is over, Telegram out of reach: the receipt is still there — ask again later.
        $this->fileCacheExpired();
        $response = $this->get("/api/admin/payments/{$payment->id}/receipt");
        self::assertSame(502, $response->getStatusCode());
        self::assertSame('تلگرام در دسترس نبود؛ چند لحظه بعد دوباره امتحان کنید.', $this->decode($response)['message']);

        // Telegram no longer hands it over.
        $this->telegram()->fail(400, 'Bad Request: wrong file_id or the file is temporarily unavailable');
        $response = $this->get("/api/admin/payments/{$payment->id}/receipt");
        self::assertSame([404, 'فایل این رسید دیگر در تلگرام نیست.'], [$response->getStatusCode(), $this->decode($response)['message']]);

        // No receipt at all: the transfer's picture never came.
        $unsent = $this->cardPayment($this->topUpOrder($this->ali, '20000.00'), $this->card);
        $response = $this->get("/api/admin/payments/{$unsent->id}/receipt");
        self::assertSame([404, 'این پرداخت رسیدی ندارد.'], [$response->getStatusCode(), $this->decode($response)['message']]);
    }

    public function testAReceiptThePanelDoesNotShowIsAFileToSaveUnderASafeName(): void
    {
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);
        $this->service(PaymentService::class)->submitReceipt($payment, 'receipt-1', null, "رسید\"\r\nX-Evil: 1.svg", self::RECEIPT_MESSAGE);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->telegram()->reply(['file_id' => 'receipt-1', 'file_path' => 'documents/file_2.svg']);
        $this->telegram()->raw(new Response(200, ['Content-Type' => 'image/svg+xml'], $svg));

        $response = $this->get("/api/admin/payments/{$payment->id}/receipt");

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'), 'never rendered on the panel\'s origin');
        $disposition = $response->getHeaderLine('Content-Disposition');
        self::assertStringStartsWith('attachment; filename="', $disposition);
        self::assertStringNotContainsString("\r", $disposition);
        self::assertStringNotContainsString("\n", $disposition);
        self::assertStringContainsString("filename*=UTF-8''", $disposition, 'the real name, encoded');
        self::assertSame($svg, (string) $response->getBody());
    }

    public function testApprovingSettlesThePaymentFulfilsTheOrderAndTellsTheCustomer(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00');

        $response = $this->postJson("/api/admin/payments/{$payment->id}/approve");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['payment'];
        self::assertSame('paid', $row['status']);
        self::assertSame(self::ADMIN_USERNAME, $row['reviewer']);
        self::assertFalse($row['auto_approved']);
        self::assertSame('fulfilled', $row['order']['status']);
        self::assertNotNull($row['receipt']['sent_at'], 'the receipt details survive the verdict');
        self::assertSame('50000.00', $this->ali->balance(), 'the top-up landed');

        self::assertSame([self::charged('50000.00')], $this->telegram()->sentTo(1001));
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0), 'sent as a reply to the receipt');
        self::assertArrayNotHasKey('reply_markup', $this->telegram()->params(0), 'and nothing attached');

        $again = $this->postJson("/api/admin/payments/{$payment->id}/approve");
        self::assertSame(422, $again->getStatusCode(), 'reviewed once');
        self::assertSame('50000.00', $this->ali->balance(), 'and credited once');
    }

    public function testRejectingKeepsTheOrderOpenAndTellsTheCustomerWhy(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00', note: 'واریز کردم');

        $response = $this->postJson("/api/admin/payments/{$payment->id}/reject", ['note' => 'مبلغ رسید با سفارش نمی‌خواند']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['payment'];
        self::assertSame('failed', $row['status']);
        self::assertSame('مبلغ رسید با سفارش نمی‌خواند', $row['description'], 'the reason');
        self::assertSame('واریز کردم', $row['receipt']['note'], "the customer's own note is untouched");
        self::assertSame(self::ADMIN_USERNAME, $row['reviewer']);
        self::assertSame('pending', $row['order']['status'], 'the order can still be paid');
        self::assertSame(['approve' => true, 'reject' => false, 'cancel' => true, 'remind' => true, 'retry' => false, 'refund' => false, 'check' => false, 'transaction' => false, 'rikhtam' => false], $row['actions'], 'support may still find the money, drop it or nudge');
        self::assertSame('0.00', $this->ali->balance());

        self::assertSame([self::text(BotText::ReceiptRejected, [
            'order' => $payment->order_id,
            'note' => self::text(BotText::AdminNote, ['comment' => 'مبلغ رسید با سفارش نمی‌خواند']),
        ])], $this->telegram()->sentTo(1001));
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0), 'sent as a reply to the receipt');
        self::assertArrayNotHasKey('reply_markup', $this->telegram()->params(0), 'and nothing attached');

        // A nudge about a rejected payment offers paying again, not the receipt that was just refused.
        $this->telegram()->reset();
        self::assertSame(200, $this->postJson("/api/admin/payments/{$payment->id}/remind")->getStatusCode());
        self::assertSame([self::text(BotText::PaymentReminderRejected, ['order' => $payment->order_id, 'amount' => Money::format('50000')])], $this->telegram()->sentTo(1001));
        self::assertSame([[self::button(BotText::PayAgain, PurchaseHandler::reopenCallback($payment->order_id))]], $this->keyboard(0));

        self::assertSame(422, $this->postJson("/api/admin/payments/{$payment->id}/reject", ['note' => 'دوباره'])->getStatusCode(), 'a rejected payment cannot be rejected again');
        self::assertSame(404, $this->postJson('/api/admin/payments/999999/approve')->getStatusCode());
    }

    public function testARefusedReceiptIsApprovedAfterAllWhenSupportFindsTheMoney(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00');
        $this->postJson("/api/admin/payments/{$payment->id}/reject", ['note' => 'ناخوانا']);
        $this->telegram()->reset();

        $response = $this->postJson("/api/admin/payments/{$payment->id}/approve");

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['payment'];
        self::assertSame(['paid', null, 'fulfilled'], [$row['status'], $row['description'], $row['order']['status']], 'the word on the refusal goes with it');
        self::assertSame('50000.00', $this->ali->balance());
        self::assertSame([self::charged('50000.00')], $this->telegram()->sentTo(1001));
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0));
    }

    public function testTheAdminsNoteIsCappedAndOptional(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00');

        $long = $this->postJson("/api/admin/payments/{$payment->id}/reject", ['note' => str_repeat('x', Input::NOTE_MAX + 1)]);
        self::assertSame(422, $long->getStatusCode());
        self::assertSame(['note' => [Validation::tooLong('توضیح', Input::NOTE_MAX)]], $this->decode($long)['errors']);
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'refused before anything moved');

        self::assertSame(200, $this->postJson("/api/admin/payments/{$payment->id}/reject", [])->getStatusCode());
        self::assertSame([self::text(BotText::ReceiptRejected, ['order' => $payment->order_id, 'note' => ''])], $this->telegram()->sentTo(1001), 'no note, no note line');
        self::assertStringStartsWith("❌ رسید شما برای سفارش \u{200E}#{$payment->order_id} تایید نشد.", $this->telegram()->sentTo(1001)[0], 'the order\'s number marked to read left to right: bare, «سفارش #12» reads «12# سفارش»');
    }

    public function testAnUnpaidCardPaymentCanBeApprovedByHandRemindedOrCancelled(): void
    {
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);
        self::assertSame(['approve' => true, 'reject' => false, 'cancel' => true, 'remind' => true, 'retry' => false, 'refund' => false, 'check' => false, 'transaction' => false, 'rikhtam' => false], $this->service(PaymentActions::class)->allowed($payment));

        // A nudge: send the receipt, or pay again.
        $reminded = $this->postJson("/api/admin/payments/{$payment->id}/remind");
        self::assertSame(200, $reminded->getStatusCode(), (string) $reminded->getBody());
        self::assertSame(['told', $payment->id], [$this->decode($reminded)['delivery'], $this->decode($reminded)['payment']['id']], 'the answer says the customer was told');
        self::assertSame([self::text(BotText::PaymentReminder, ['order' => $payment->order_id, 'amount' => Money::format('50000')])], $this->telegram()->sentTo(1001));
        self::assertSame([
            [self::button(BotText::SendReceipt, ReceiptHandler::stateFor($payment))],
            [self::button(BotText::PayAgain, PurchaseHandler::reopenCallback($payment->order_id))],
        ], $this->keyboard(0));

        // The admin saw the transfer some other way: approve without a receipt.
        $this->telegram()->reset();
        $approved = $this->postJson("/api/admin/payments/{$payment->id}/approve");
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());
        self::assertSame('paid', $this->decode($approved)['payment']['status']);
        self::assertNull($this->telegram()->replyTarget(0), 'no receipt to reply to: a plain message');
        self::assertSame('50000.00', $this->ali->balance());
        self::assertSame([self::charged('50000.00')], $this->telegram()->sentTo(1001));

        // Another one, dropped with a word to the customer.
        $second = $this->cardPayment($this->topUpOrder($this->ali, '20000.00'), $this->card);
        $this->telegram()->reset();
        $cancelled = $this->postJson("/api/admin/payments/{$second->id}/cancel", ['note' => 'سفارش تکراری بود']);
        self::assertSame(200, $cancelled->getStatusCode(), (string) $cancelled->getBody());
        $row = $this->decode($cancelled)['payment'];
        self::assertSame(['cancelled', 'cancelled', self::ADMIN_USERNAME], [$row['status'], $row['order']['status'], $row['reviewer']]);
        self::assertSame([self::text(BotText::OrderCancelledByAdmin, [
            'order' => $second->order_id,
            'note' => self::text(BotText::AdminNote, ['comment' => 'سفارش تکراری بود']),
        ])], $this->telegram()->sentTo(1001));
        self::assertArrayNotHasKey('reply_markup', $this->telegram()->params(0), 'no keyboard on a verdict');
        self::assertSame(['approve' => false, 'reject' => false, 'cancel' => false, 'remind' => false, 'retry' => false, 'refund' => false, 'check' => false, 'transaction' => false, 'rikhtam' => false], $row['actions']);

        self::assertSame(422, $this->postJson("/api/admin/payments/{$second->id}/remind")->getStatusCode(), 'nothing to remind about');
    }

    public function testAReminderSaysWhenItCouldNotBeSentAndWhy(): void
    {
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->card);
        $delivery = fn(): string => $this->decode($this->postJson("/api/admin/payments/{$payment->id}/remind"))['delivery'];

        $this->telegram()->fail(502, 'Bad Gateway');
        self::assertSame('unreachable', $delivery(), 'Telegram out of reach: try again later');
        $this->telegram()->fail(400, 'Bad Request: message is too long');
        self::assertSame('refused', $delivery());
        $this->telegram()->fail(403, 'Forbidden: bot was blocked by the user');
        self::assertSame('turned_away', $delivery());
        self::assertTrue($this->ali->refresh()->bot_blocked, 'learned');

        $this->telegram()->reset();
        self::assertSame('turned_away', $delivery(), 'known: not even tried');
        self::assertSame([], $this->telegram()->calls());
    }

    public function testCancellingAPaymentSentWithAReceiptRepliesToItAndWithoutANoteSaysOnlyThat(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00');

        self::assertSame(200, $this->postJson("/api/admin/payments/{$payment->id}/cancel", [])->getStatusCode());

        self::assertSame([self::text(BotText::OrderCancelledByAdmin, ['order' => $payment->order_id, 'note' => ''])], $this->telegram()->sentTo(1001), 'no note, no note line');
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0), 'a reply to the receipt that was sent');
        self::assertArrayNotHasKey('reply_markup', $this->telegram()->params(0));
    }

    public function testCancellingAPaymentDropsTheOtherOpenPaymentsOfItsOrderWithIt(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $other = $this->cardPayment($order, $this->cardMethod('کارت دوم'));
        $payment = $this->cardPayment($order, $this->card);

        $row = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/cancel", ['note' => 'سفارش تکراری بود']))['payment'];

        self::assertSame(['cancelled', 'cancelled'], [$row['status'], $row['order']['status']]);
        $other->refresh();
        self::assertSame([PaymentStatus::Cancelled, 'سفارش تکراری بود', self::ADMIN_USERNAME], [$other->status, $other->note, $other->reviewer], 'an order dropped leaves none of its payments open — as the orders screen drops one');
        self::assertCount(1, $this->telegram()->sentTo(1001), 'the customer told once');
    }

    /**
     * The customer began paying with one card, gave up, and paid with another, whose receipt waits for support: «لغو
     * پرداخت» on the first tidies it away alone — the order and the receipt in review, which may be the money, stay
     * support's to decide, and the customer hears nothing.
     */
    public function testCancellingAPaymentWhileAnotherOfItsOrderWaitsOnItsReceiptDropsItAlone(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $stale = $this->cardPayment($order, $this->cardMethod('کارت اول'));
        $inReview = $this->receipt($this->cardPayment($order, $this->card));
        $this->telegram()->reset();

        $response = $this->postJson("/api/admin/payments/{$stale->id}/cancel", ['note' => 'پرداخت ناتمام']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['payment'];
        self::assertSame(['cancelled', 'pending'], [$row['status'], $row['order']['status']]);
        self::assertSame(PaymentStatus::AwaitingReview, $inReview->refresh()->status, "the receipt in review stays support's");
        self::assertSame([], $this->telegram()->calls(), 'nothing of theirs dropped: tidied away quietly');

        self::assertSame(200, $this->postJson("/api/admin/payments/{$inReview->id}/approve")->getStatusCode());
        self::assertSame('50000.00', $this->ali->balance(), 'the receipt approved, the order delivered');
    }

    /** So with a card transfer taken in support's private chat (shown no card): the customer may have paid it there. */
    public function testCancellingAPaymentWhileAnotherOfItsOrderWasTakenInSupportsChatDropsItAlone(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $stale = $this->cardPayment($order, $this->cardMethod('کارت اول'));
        $inChat = $this->cardPayment($order, $this->card, ['card_id' => null]);

        $response = $this->postJson("/api/admin/payments/{$stale->id}/cancel", ['note' => 'پرداخت ناتمام']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['payment'];
        self::assertSame(['cancelled', 'pending'], [$row['status'], $row['order']['status']]);
        self::assertSame(PaymentStatus::Pending, $inChat->refresh()->status, "the one in support's chat stays support's");
    }

    public function testAPaymentLeftBehindByAnOrderPaidAnotherWayGoesQuietly(): void
    {
        $rejected = $this->topUpAwaitingReview('50000.00');
        $this->postJson("/api/admin/payments/{$rejected->id}/reject", ['note' => 'ناخوانا']);
        $unfinished = $this->cardPayment($rejected->order, $this->cardMethod('کارت دوم'));
        // The customer paid the same order again and that one went through.
        $again = $this->cardPayment($rejected->order, $this->card);
        $this->telegram()->reset();
        $this->postJson("/api/admin/payments/{$again->id}/approve");
        self::assertSame(OrderStatus::Fulfilled, $rejected->order->refresh()->status);

        // The others went with the order's payment — no word about them to the customer, who heard of the top-up —, the
        // rejected one keeping the reason its customer was told.
        $row = $this->decode($this->get("/api/admin/payments/{$rejected->id}"))['payment'];
        self::assertSame(['cancelled', 'ناخوانا'], [$row['status'], $row['description']]);
        $row = $this->decode($this->get("/api/admin/payments/{$unfinished->id}"))['payment'];
        self::assertSame(['cancelled', PaymentService::NOTE_PAID_OTHERWISE], [$row['status'], $row['description']]);
        self::assertSame([self::charged('50000.00')], $this->telegram()->sentTo(1001));
        self::assertSame(422, $this->postJson("/api/admin/payments/{$rejected->id}/cancel", [])->getStatusCode(), 'nothing left to cancel');
    }

    public function testCancellingAReceiptOfAnOrderPaidAnotherWayIsQuiet(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $inReview = $this->receipt($this->cardPayment($order, $this->card));
        // The customer paid the same order with another card too, and support accepted that one first.
        $this->paidByCard($order, $this->cardMethod('کارت دوم'));
        $this->telegram()->reset();

        $response = $this->postJson("/api/admin/payments/{$inReview->id}/cancel", ['note' => 'دو بار پرداخت شد']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $row = $this->decode($response)['payment'];
        self::assertSame(['cancelled', 'fulfilled'], [$row['status'], $row['order']['status']]);
        self::assertSame([], $this->telegram()->calls(), 'it dropped nothing of theirs: tidied away quietly');
    }

    /**
     * A cancel and an approval take the order's row before its payments', as an expiry, an online settlement and a
     * refund do: one payment of an order cancelled while another is approved would otherwise each hold a row the other
     * waits for.
     */
    public function testACancelAndAnApprovalLockTheOrderBeforeItsPayments(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $stale = Payment::query()->findOrFail($this->cardPayment($order, $this->cardMethod('کارت اول'))->id);
        $inReview = Payment::query()->findOrFail($this->receipt($this->cardPayment($order, $this->card))->id);
        $payments = $this->service(PaymentService::class);

        self::assertMatchesRegularExpression('/^select "id" from "\w*orders"/', $this->firstTouch(fn() => self::assertSame(CancelOutcome::Alone, $payments->cancel($stale, 'support', null))), 'the cancel: its order first');
        self::assertMatchesRegularExpression('/^select "status" from "\w*orders"/', $this->firstTouch(fn() => self::assertTrue($payments->approve($inReview, 'support', receiptOnly: true))), 'the approval: its order first');
        self::assertSame([PaymentStatus::Cancelled, PaymentStatus::Paid], [$stale->refresh()->status, $inReview->refresh()->status]);
    }

    /** As a cancel takes them: on MySQL the payment's foreign key would share the order's row, a lock taken over later. */
    public function testAWalletPaymentLocksItsOrderBeforeItIsMade(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '50000.00'], $server);
        $this->wallet($this->ali, '200000');
        $wallet = $this->service(PaymentMethods::class)->wallet();
        $payments = $this->service(PaymentService::class);

        $checkout = $this->purchaseOrder($this->ali, $plan, $server);
        self::assertMatchesRegularExpression('/^select "id" from "\w*orders"/', $this->firstTouch(fn() => $payments->createForOrder($checkout, $wallet)), 'the checkout: its order first');
        $bySupport = $this->purchaseOrder($this->ali, $plan, $server);
        self::assertMatchesRegularExpression('/^select "status" from "\w*orders"/', $this->firstTouch(fn() => $payments->payBySupport($bySupport, $wallet, 'support')), 'support\'s order: its order first');
        self::assertSame([OrderStatus::Fulfilled, OrderStatus::Fulfilled], [$checkout->refresh()->status, $bySupport->refresh()->status]);
    }

    public function testARefusalSaysWhatThePaymentCameTo(): void
    {
        $refusal = function (Payment $payment, string $action): string {
            $response = $this->postJson("/api/admin/payments/{$payment->id}/{$action}", in_array($action, ['reject', 'cancel', 'refund'], true) ? [] : null);
            self::assertSame(422, $response->getStatusCode(), $action);

            return $this->decode($response)['errors']['status'][0];
        };

        // Decided elsewhere a moment ago — another tab, the report group, the review window —: said as it was decided.
        $approved = $this->topUpAwaitingReview('50000.00');
        $this->service(PaymentService::class)->approve($approved, '@boss');
        self::assertSame('این پرداخت تایید شده است.', $refusal($approved, 'approve'));
        self::assertSame('این پرداخت تایید شده است.', $refusal($approved, 'reject'));
        self::assertSame('این پرداخت انجام شده است و لغو نمی‌شود؛ برای برگرداندن مبلغ، بازپرداختش کنید.', $refusal($approved, 'cancel'));
        self::assertSame('سفارش این پرداخت تحویل شده است.', $refusal($approved, 'retry'));
        $this->postJson("/api/admin/payments/{$approved->id}/refund", []);
        self::assertSame('این پرداخت بازپرداخت شده است.', $refusal($approved, 'refund'));

        $cancelled = $this->cardPayment($this->topUpOrder($this->ali, '20000.00'), $this->card);
        $this->postJson("/api/admin/payments/{$cancelled->id}/cancel", []);
        self::assertSame('این پرداخت لغو شده است.', $refusal($cancelled, 'approve'));
        self::assertSame('این پرداخت لغو شده است.', $refusal($cancelled, 'remind'));

        $waiting = $this->cardPayment($this->topUpOrder($this->ali, '30000.00'), $this->card);
        self::assertSame('رسید این پرداخت هنوز نرسیده است.', $refusal($waiting, 'reject'));
        self::assertSame('این پرداخت انجام نشده است.', $refusal($waiting, 'refund'));
        self::assertSame('رسید این پرداخت رسیده و در انتظار بررسی است.', $refusal($this->receipt($waiting), 'remind'));

        // Its order paid with another card meanwhile: the receipt still in review is not what paid it.
        $this->paidByCard($waiting->order, $this->cardMethod('کارت دوم'));
        self::assertSame('این سفارش با پرداخت دیگری تسویه شده است.', $refusal($waiting, 'approve'));
    }

    public function testAnApprovalThatMeetsItsOrderClosedInTheSameMomentIsRefusedAndChangesNothing(): void
    {
        $payment = $this->topUpAwaitingReview('50000.00');

        $response = $this->whileTheOrderClosesOnceRead(fn() => $this->postJson("/api/admin/payments/{$payment->id}/approve"));

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['status' => [(new OrderNotPayableException($payment->order))->getMessage()]], $this->decode($response)['errors']);
        self::assertSame([PaymentStatus::AwaitingReview, null], [$payment->refresh()->status, $payment->reviewer], 'the approval unwound');
        self::assertSame('0.00', $this->ali->balance());
        self::assertSame([], $this->telegram()->calls());
    }

    public function testARetryTellsTheCustomerOnlyWhenTheDeliveryWorked(): void
    {
        $this->withoutQr();
        $server = $this->sellingServer('Berlin', ['is_active' => false]);
        $plan = $this->plan(['price' => '50000.00'], $server);
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $plan, $server), $this->card));

        // The server is off: the payment is accepted, the delivery fails, the customer is notified once.
        $approved = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/approve"))['payment'];
        self::assertSame(['paid', 'failed'], [$approved['status'], $approved['order']['status']]);
        self::assertNotNull($approved['order']['notes'], 'the admin sees why');
        self::assertTrue($approved['actions']['retry']);
        self::assertSame([self::text(BotText::PayProvisionFailed)], $this->telegram()->sentTo(1001));
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0));

        // Still off: the retry fails again — the admin's problem, not news for the customer.
        $this->telegram()->reset();
        $retried = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/retry"))['payment'];
        self::assertSame('failed', $retried['order']['status']);
        self::assertSame([], $this->telegram()->calls(), 'no second "it failed"');

        // Back on: delivered, and the service goes out as a reply to the receipt.
        $server->forceFill(['is_active' => true])->save();
        $retried = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/retry"))['payment'];
        self::assertSame('fulfilled', $retried['order']['status']);
        self::assertCount(1, FakeProvider::$created);
        self::assertSame([self::text(BotText::PaySuccess, $this->service(ServiceCard::class)->values(Subscription::query()->sole()))], $this->telegram()->sentTo(1001));
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0));
        self::assertArrayNotHasKey('reply_markup', $this->telegram()->params(0));
    }

    public function testADeliveryWhoseProcessDiedCanBeRetriedOnceItsClaimIsStale(): void
    {
        // The money is in, and the process delivering it died holding its claim: the customer has nothing.
        $order = $this->topUpOrder($this->ali, '50000.00', ['status' => OrderStatus::Processing]);
        $payment = $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        $row = $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment'];
        self::assertSame('processing', $row['order']['status']);
        self::assertFalse($row['actions']['retry'], 'a live claim may still be delivering');
        self::assertSame(422, $this->postJson("/api/admin/payments/{$payment->id}/retry")->getStatusCode());

        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES + 1));
        self::assertTrue($this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment']['actions']['retry'], 'stale: nobody is delivering it');
        $retried = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/retry"))['payment'];
        self::assertSame('fulfilled', $retried['order']['status']);
        self::assertSame('50000.00', $this->ali->balance(), 'delivered by the retry, once');
        self::assertSame([self::charged('50000.00')], $this->telegram()->sentTo(1001));
    }

    public function testADeliveryBrokenByAFaultOfTheShopsOwnFailsTheOrderAndIsAnError(): void
    {
        // A traffic order of a customer on an agency level whose shop was never opened: no bot to add the traffic to.
        $order = $this->service(OrderService::class)->openTraffic($this->customer(['telegram_id' => 7007, 'agency_level_id' => $this->agencyLevel()->id]), 20);
        $payment = $this->receipt($this->cardPayment($order, $this->card));
        $logs = $this->logs();

        $response = $this->postJson("/api/admin/payments/{$payment->id}/approve");

        self::assertSame(500, $response->getStatusCode());
        self::assertTrue($logs->hasErrorThatContains("The agent of traffic order #{$order->id} has no bot."), 'the fault is in the log, in full');
        self::assertSame([OrderStatus::Failed, OrderService::DELIVERY_BROKEN], [$order->refresh()->status, $order->notes], 'the order says so, in the shop\'s words, for the retry');
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'the money is in');
        self::assertTrue($this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment']['actions']['retry']);
    }

    /**
     * An online payment shows its gateway, its id there and its page's end; nobody approves or rejects it — support asks
     * the gateway, which alone settles it, and the customer is told once.
     */
    public function testAnOnlinePaymentIsAskedOfItsGatewayNeverApprovedByHand(): void
    {
        $payment = $this->onlinePayment('50000');

        $row = $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment'];
        self::assertSame(['cubepay', 'CubePay', 'online', 'پرداخت آنلاین', null, null], [$row['gateway'], $row['gateway_label'], $row['kind'], $row['method'], $row['summary'], $row['receipt']]);
        self::assertSame($payment->reference, $row['reference'], "CubePay's authority");
        self::assertSame($payment->link_expires_at?->toIso8601String(), $row['link_expires_at']);
        self::assertNotNull($row['link_expires_at']);
        self::assertSame([null, false], [$row['checked_at'], $row['to_wallet']]);
        self::assertSame(['approve' => false, 'reject' => false, 'cancel' => true, 'remind' => false, 'retry' => false, 'refund' => false, 'check' => true, 'transaction' => false, 'rikhtam' => false], $row['actions']);

        $refused = fn(string $action): string => $this->decode($this->postJson("/api/admin/payments/{$payment->id}/{$action}", $action === 'reject' ? [] : null))['errors']['status'][0];
        self::assertSame('پرداخت آنلاین تایید دستی ندارد؛ نتیجه‌اش را درگاه می‌گوید.', $refused('approve'));
        self::assertSame('پرداخت آنلاین رسیدی ندارد؛ نتیجه‌اش را درگاه می‌گوید.', $refused('reject'));
        self::assertSame('یادآوری فقط برای پرداخت کارت به کارت است.', $refused('remind'));

        // Not paid yet: nothing moves, and the customer hears nothing.
        $asked = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));
        self::assertSame(['waiting', 'pending'], [$asked['state'], $asked['payment']['status']]);
        self::assertNotNull($asked['payment']['checked_at'], 'when it was last asked');
        self::assertSame([], $this->telegram()->calls());

        $this->cubePay()->pay((string) $payment->reference);
        $asked = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));
        self::assertSame(['paid', 'paid', 'fulfilled', null], [$asked['state'], $asked['payment']['status'], $asked['payment']['order']['status'], $asked['payment']['reviewer']], 'settled on its word: nobody approved it');
        self::assertSame(['approve' => false, 'reject' => false, 'cancel' => false, 'remind' => false, 'retry' => false, 'refund' => true, 'check' => false, 'transaction' => false, 'rikhtam' => false], $asked['payment']['actions']);
        self::assertSame($payment->amount, $this->ali->balance(), 'a top-up credits its own amount, not the few Toman the gateway added');
        self::assertSame([self::charged($payment->amount)], $this->telegram()->sentTo(1001), 'told once');
        self::assertSame('این پرداخت انجام شده است.', $refused('check'));
    }

    public function testAGatewayOutOfReachIsA503AndChangesNothing(): void
    {
        $payment = $this->onlinePayment('50000');
        $logs = $this->logs();
        $this->cubePay()->down();

        $response = $this->postJson("/api/admin/payments/{$payment->id}/check");

        self::assertSame([503, PaymentsController::GATEWAY_DOWN], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertTrue($logs->hasWarningThatContains('CubePay is out of reach'), 'why, for the owner');
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);
    }

    /**
     * «استعلام از درگاه» whose answer does not fit the payment (CubePay took less than it was asked) holds it for support:
     * a 422 saying so — not "nothing changed" —, as the next press says too; its row then shows it held, only «لغو» left.
     */
    public function testACheckThatHoldsThePaymentSaysSo(): void
    {
        $payment = $this->onlinePayment('50000');
        $fake = $this->cubePay();
        $order = $fake->onlyOrder();
        $fake->orders[$order]['price'] -= 1000;
        $fake->pay($order);

        $response = $this->postJson("/api/admin/payments/{$payment->id}/check");

        self::assertSame([422, PaymentService::NOTE_HELD . '.'], [$response->getStatusCode(), $this->decode($response)['errors']['status'][0] ?? null]);
        $row = $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment'];
        self::assertSame([true, 'pending', PaymentService::NOTE_HELD], [$row['held'], $row['status'], $row['description']]);
        self::assertSame(['approve' => false, 'reject' => false, 'cancel' => true, 'remind' => false, 'retry' => false, 'refund' => false, 'check' => false, 'transaction' => false, 'rikhtam' => false], $row['actions']);
        $orders = $this->decode($this->get("/api/admin/orders/{$payment->order_id}"))['order']['payments'];
        self::assertSame([true], array_column($orders, 'held'), 'its order\'s payments say so too');
        $again = $this->postJson("/api/admin/payments/{$payment->id}/check");
        self::assertSame([422, PaymentService::NOTE_HELD . '.'], [$again->getStatusCode(), $this->decode($again)['errors']['status'][0] ?? null], 'the same words');
        self::assertSame('0.00', $this->ali->balance(), 'nothing credited');
    }

    /**
     * The online payments held for support and still waiting — pending, or failed with their page — are a tab of their
     * own («نگه داشته شده»), counted whatever the tab; one support cancelled holds nothing more.
     */
    public function testThePaymentsHeldForSupportAndNotSettledByThemAreATabOfTheirOwn(): void
    {
        $online = $this->cubePayMethod();
        $held = fn(PaymentStatus $status, array $more = [], array $order = []): Payment => $this->cardPayment($this->topUpOrder($this->ali, '50000.00', $order), $online, $more + ['status' => $status, 'invoice' => ['held' => 'paid short']]);
        $pending = $held(PaymentStatus::Pending);
        $failed = $held(PaymentStatus::Failed);
        $held(PaymentStatus::Cancelled, ['reviewer' => 'root']);
        // Held after its order was dropped unpaid, nobody's word on it yet: the money may be the customer's.
        $closed = $held(PaymentStatus::Cancelled, ['link' => 'https://pay.example/x'], ['status' => OrderStatus::Cancelled]);
        $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $online);
        $this->topUpAwaitingReview('50000.00');

        $list = $this->decode($this->get('/api/admin/payments?status=held'));

        self::assertSame([$closed->id, $failed->id, $pending->id], array_column($list['payments'], 'id'), 'one support cancelled is settled');
        self::assertSame([true, true, true], array_column($list['payments'], 'held'));
        self::assertSame([true, true, true], array_column(array_column($list['payments'], 'actions'), 'cancel'), '«لغو پرداخت» on each');
        self::assertSame([3, 1], [$list['meta']['held'], $list['meta']['awaiting_review']]);
        self::assertSame(3, $this->decode($this->get('/api/admin/payments?status=paid'))['meta']['held'], 'whatever the tab');

        // «لغو پرداخت» on the one whose order had closed: support's word that they settled it, nothing else moves.
        $this->telegram()->reset();
        $row = $this->decode($this->postJson("/api/admin/payments/{$closed->id}/cancel", ['note' => 'در درگاه بررسی شد']))['payment'];
        self::assertSame(['cancelled', 'در درگاه بررسی شد', false], [$row['status'], $row['description'], $row['actions']['cancel']]);
        self::assertSame(self::ADMIN_USERNAME, $closed->refresh()->reviewer);
        self::assertSame([$failed->id, $pending->id], array_column($this->decode($this->get('/api/admin/payments?status=held'))['payments'], 'id'));
        self::assertSame([], $this->telegram()->calls(), 'nobody is told: its order had closed already');
    }

    public function testAPageClosedUnpaidFailsAndMayStillBeAskedAbout(): void
    {
        $payment = $this->onlinePayment('50000');
        $this->cubePay()->close((string) $payment->reference);

        $asked = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));

        self::assertSame(['closed', 'failed', PaymentService::NOTE_LINK_CLOSED, 'pending'], [$asked['state'], $asked['payment']['status'], $asked['payment']['description'], $asked['payment']['order']['status']]);
        self::assertTrue($asked['payment']['actions']['check'], 'the gateway may yet take money on it');

        // One the gateway would not open has nothing there to ask.
        $this->cubePay()->refuse(503, 'ظرفیت پر است.');
        $refused = $this->onlinePayment('30000');
        self::assertSame([PaymentStatus::Failed, null], [$refused->status, $refused->link]);
        self::assertFalse($this->decode($this->get("/api/admin/payments/{$refused->id}"))['payment']['actions']['check']);
        $response = $this->postJson("/api/admin/payments/{$refused->id}/check");
        self::assertSame([422, 'این پرداخت در درگاه باز نشد؛ چیزی برای استعلام ندارد.'], [$response->getStatusCode(), $this->decode($response)['errors']['status'][0]]);
        $card = $this->cardPayment($this->topUpOrder($this->ali, '10000.00'), $this->card);
        self::assertSame('استعلام از درگاه فقط برای پرداخت آنلاین است.', $this->decode($this->postJson("/api/admin/payments/{$card->id}/check"))['errors']['status'][0]);
    }

    /**
     * The customer paid the order by card while its online page was still open, then paid that page too: the second
     * money went to their wallet. Its row says so, and it is neither retried nor refunded — a refund would take back the
     * service the card paid for and give the money twice.
     */
    public function testMoneyTheGatewayTookAfterItsOrderClosedReadsAsGoneToTheWallet(): void
    {
        $payment = $this->onlinePayment('50000');
        $this->paidByCard($payment->order, $this->card);
        self::assertSame(PaymentStatus::Cancelled, $payment->refresh()->status, 'paid another way');
        self::assertTrue($this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment']['actions']['check'], 'its page still takes money');
        $this->telegram()->reset();

        $this->cubePay()->pay((string) $payment->reference);
        $asked = $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"));

        $row = $asked['payment'];
        self::assertSame(['paid', 'paid', true, PaymentService::NOTE_TO_WALLET, 'fulfilled'], [$asked['state'], $row['status'], $row['to_wallet'], $row['description'], $row['order']['status']]);
        self::assertSame(['approve' => false, 'reject' => false, 'cancel' => false, 'remind' => false, 'retry' => false, 'refund' => false, 'check' => false, 'transaction' => false, 'rikhtam' => false], $row['actions']);
        $balance = Money::add('50000.00', $payment->amount);
        self::assertSame($balance, $this->ali->balance(), 'the top-up once, and the late payment beside it');
        self::assertSame(WalletService::describeLatePayment($payment), WalletTransaction::query()->where('user_id', $this->ali->id)->latest('id')->value('description'));
        self::assertSame([self::text(BotText::PaymentCredited, ['amount' => Money::format($payment->amount), 'order' => $payment->order_id, 'balance' => Messages::balance($balance)])], $this->telegram()->sentTo(1001));

        $response = $this->postJson("/api/admin/payments/{$payment->id}/refund", []);
        self::assertSame([422, 'این پرداخت بعد از بسته شدن سفارشش رسید و مبلغش به کیف پول مشتری رفت؛ نه تحویلی دارد نه بازپرداختی.'], [$response->getStatusCode(), $this->decode($response)['errors']['status'][0]]);
        self::assertSame($balance, $this->ali->balance(), 'nothing given twice');
    }

    /** An order cancelled before its page was paid stays unpaid on the orders screen: the money is the wallet's. */
    public function testAnOrderClosedBeforeItsPageWasPaidStaysUnpaid(): void
    {
        $payment = $this->onlinePayment('50000');
        self::assertSame(200, $this->postJson("/api/admin/payments/{$payment->id}/cancel", [])->getStatusCode());
        $this->cubePay()->pay((string) $payment->reference);

        self::assertSame('paid', $this->decode($this->postJson("/api/admin/payments/{$payment->id}/check"))['state']);

        $order = $this->decode($this->get("/api/admin/orders/{$payment->order_id}"))['order'];
        self::assertSame(['cancelled', null], [$order['status'], $order['paid_at']], 'never paid by it');
        self::assertSame([[$payment->id, 'paid', true]], array_map(static fn(array $row): array => [$row['id'], $row['status'], $row['to_wallet']], $order['payments']));
        self::assertSame($payment->amount, $this->ali->balance());
        self::assertFalse($this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment']['not_renewed'], 'paid after its order closed: no renewal not delivered');
    }

    /**
     * A renewal's online page paid after another renewal of the service was delivered that its checkout had not shown:
     * its money went to the wallet and its row says why it was not renewed (`not_renewed`), which both doors read in
     * place of guessing from paid, renewal and cancelled.
     */
    public function testARenewalFoundPaidAfterAnotherCameAheadSaysItWasNotRenewed(): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $this->withoutQr();
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['name' => 'Basic', 'price' => '50000.00'], $server);
        $gold = $this->plan(['name' => 'Gold', 'price' => '80000.00'], $server);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $server, 'ali_r_1'));
        $orders = $this->service(OrderService::class);
        $late = $this->service(Checkout::class)->pay($this->ali, $this->cubePayMethod(), OrderType::Renewal, $gold->price, fn(?OrderKey $key): Order => $orders->openRenewal($this->ali, $service, $gold, RenewalMethod::Extend, $key))->payment()->refresh();
        self::assertFalse($this->decode($this->get("/api/admin/payments/{$late->id}"))['payment']['not_renewed'], 'open: nothing landed yet');
        // Meanwhile a renewal from the wallet came ahead of it (on its own plan: another order): the page's checkout
        // never showed it.
        $this->service(WalletService::class)->credit($this->ali, $plan->price, 'test');
        $ahead = $orders->openRenewal($this->ali, $service, $plan, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($ahead, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $ahead->refresh()->status, (string) $ahead->notes);

        $this->cubePay()->pay((string) $late->reference);
        $asked = $this->decode($this->postJson("/api/admin/payments/{$late->id}/check"));
        self::assertSame(['paid', 'paid', 'cancelled', true, true], [$asked['state'], $asked['payment']['status'], $asked['payment']['order']['status'], $asked['payment']['to_wallet'], $asked['payment']['not_renewed']]);
        self::assertSame(RenewalAheadUnseenException::REASON, $asked['payment']['description']);
        self::assertTrue(array_column($this->decode($this->get('/api/admin/payments'))['payments'], 'not_renewed', 'id')[$late->id] ?? null, 'the list says it as the row does');
        self::assertFalse($this->decode($this->get('/api/admin/payments/' . $ahead->payments()->sole()->id))['payment']['not_renewed'], 'the renewal delivered');
    }

    /** The first statement `$work` reads or writes an order or a payment with: the row it locks first. */
    private function firstTouch(\Closure $work): string
    {
        $this->db()->enableQueryLog();
        try {
            $this->db()->flushQueryLog();
            $work();
            $queries = array_column($this->db()->getQueryLog(), 'query');
        } finally {
            $this->db()->disableQueryLog();
            $this->db()->flushQueryLog();
        }

        return array_values(array_filter($queries, static fn(string $query): bool => preg_match('/^(select .* from|update|insert into) "\w*(orders|payments)"/', $query) === 1))[0] ?? self::fail('neither row was touched');
    }

    /** Ali's wallet top-up, opened on CubePay — or refused there — through the checkout every door uses. */
    private function onlinePayment(string $amount): Payment
    {
        $this->config(['app.url' => 'https://shop.example']);
        $this->cubePay();
        $method = PaymentMethod::query()->where('driver', CubePayGateway::key())->first() ?? $this->cubePayMethod();
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->ali, $method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->ali, (int) $amount, $key))->payment()->refresh();
    }

    /** Ali's wallet top-up paid by card, its receipt (a photo) waiting for review. */
    /** @return iterable<string, array{string, OrderStatus, NoticeType}> The action, what the order comes to, and the notice of it */
    public static function decisions(): iterable
    {
        yield 'approved' => ['approve', OrderStatus::Fulfilled, NoticeType::PaymentSettled];
        yield 'delivered again' => ['retry', OrderStatus::Fulfilled, NoticeType::PaymentSettled];
        yield 'refunded' => ['refund', OrderStatus::Refunded, NoticeType::PaymentRefunded];
    }

    /** Decided and committed, then the customer's account merged into their older one: done all the same, and told there. */
    #[DataProvider('decisions')]
    public function testWhatWasDecidedAsTheCustomersAccountIsMergedAwayIsAnsweredAsDone(string $action, OrderStatus $ends, NoticeType $notice): void
    {
        $stays = $this->customer(['telegram_id' => null, 'email' => 'ali@example.com']);
        $stays->forceFill(['created_at' => now()->subYear()])->save();
        $server = $this->sellingServer();
        $order = $this->purchaseOrder($this->ali, $this->plan(on: $server), $server, $action === 'approve' ? [] : ['status' => OrderStatus::Failed]);
        $payment = $action === 'approve' ? $this->receipt($this->cardPayment($order, $this->card)) : $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        $merged = false;
        $response = $this->whileListening(TransactionCommitted::class, function () use ($order, $ends, $stays, &$merged): void {
            if (!$merged && Order::query()->whereKey($order->id)->where('status', $ends->value)->exists()) {
                $merged = true;
                $this->service(AccountMerger::class)->merge($stays, $this->ali, 'root');
            }
        }, fn() => $this->postJson("/api/admin/payments/{$payment->id}/{$action}", $action === 'refund' ? [] : null));

        self::assertTrue($merged);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([$ends, $stays->id], [$order->refresh()->status, $order->user_id]);
        self::assertSame([$stays->id], Notification::query()->where('type', $notice->value)->pluck('user_id')->all(), 'told once, on the account that stays');
    }

    private function topUpAwaitingReview(string $amount, ?string $note = null): Payment
    {
        return $this->receipt($this->cardPayment($this->topUpOrder($this->ali, $amount), $this->card), $note);
    }

    /** What the customer reads once their wallet was charged up to `$balance`. */
    private static function charged(string $balance): string
    {
        return self::text(BotText::WalletCharged, ['balance' => Messages::balance($balance)]);
    }

    /** @return array{text: string, callback_data: string} A button of the bot's, as Telegram is handed it. */
    private static function button(BotText $label, string $data): array
    {
        return ['text' => self::text($label), 'callback_data' => $data];
    }

    /** @return list<list<array<string, mixed>>> The inline buttons the n-th Bot API call put under its message, row by row. */
    private function keyboard(int $call): array
    {
        return $this->telegram()->markup($call)['inline_keyboard'] ?? [];
    }
}
