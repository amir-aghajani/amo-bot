<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentChangedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Support\Enums\TicketStatus;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\WholeDatabase;

/**
 * A yes is to exactly what was asked: what a confirmation asked of may change under the live window too — a delivery
 * that went through, a renewal paid, a receipt sent, another admin's save. The yes to a question no longer true does
 * nothing and shows the question, or its screen, as it now is. (That every yes carries what it was asked, or why it need
 * not: Tests\Unit\Telegram\EveryYesTest.)
 */
final class YesToWhatWasAskedTest extends BotTestCase
{
    use WholeDatabase;

    private User $ali;

    private Server $server;

    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->fakePanel();
        $this->withoutQr();
        $this->owner(UserRole::Admin);
        $this->ali = $this->customer(['telegram_id' => 1001, 'first_name' => 'Ali']);
        $this->server = $this->sellingServer();
        $this->card = $this->cardMethod();
    }

    /** «چیزی از مشتری پس گرفته نمی‌شود» was asked, and the delivery went through: the running service is not that yes's to delete. */
    public function testARefundAskedOfAnUndeliveredOrderNeverTakesTheServiceDeliveredSince(): void
    {
        $payment = $this->undelivered();
        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        self::assertStringContainsString('این سفارش تحویل نشده است، پس چیزی از مشتری پس گرفته نمی‌شود', $this->lastSaid());
        $yes = $this->carrying(Nav::to('pyv', 'rfg', $payment->id));
        $note = $this->carrying(Nav::to('pyv', 'rfn', $payment->id));
        $this->service(OrderActions::class)->retry($payment->order);
        self::assertSame(1, Subscription::query()->count(), 'delivered while the question stood');

        $this->tapAs($yes);
        self::assertSame(PaymentChangedException::REFUND, $this->popup());
        self::assertStringContainsString('سرویسی که با این خرید ساخته شده از پنل و فروشگاه حذف می‌شود', $this->lastSaid(), 'asked again, in the words that are true');
        $true = $this->carrying(Nav::to('pyv', 'rfg', $payment->id));

        $this->tapAs($note);
        $this->sayAs('سرویس وصل نشد');
        self::assertSame([1, PaymentStatus::Paid, '0.00'], [Subscription::query()->count(), $payment->refresh()->status, $this->ali->balance()], 'nor with a note');
        self::assertStringContainsString(PaymentChangedException::REFUND, $this->lastSaid());

        $this->tapAs($true);
        self::assertSame([0, PaymentStatus::Refunded], [Subscription::query()->count(), $payment->refresh()->status], 'a yes to that is one');
    }

    /** «چیزی برنمی‌گردد: تمام شده است» was asked, and the customer renewed: what they paid is not deleted unseen. */
    public function testADeleteAskedOfAnEndedServiceNeverTakesTheRenewalPaidSince(): void
    {
        $service = $this->endedService();
        $this->tapAs(Nav::to('sbv', 'de', $service->id));
        self::assertStringContainsString('سرویس تمام شده است', $this->lastSaid());
        $yes = $this->carrying(Nav::to('sbv', 'deg', $service->id, 0));
        $this->renew($service->refresh());

        $this->tapAs($yes);
        self::assertSame(1, Subscription::query()->count());
        self::assertStringContainsString('سرویس حذف نشد', (string) $this->popup());
        self::assertStringContainsString('چه مقدار به کیف پول مشتری برگردد؟', $this->lastSaid(), 'the delete as it now is, with what may go back');
    }

    /** The report group's card asks the same delete. */
    public function testTheCardsDeleteOfAnEndedServiceNeverTakesTheRenewalPaidSince(): void
    {
        $threads = $this->reportGroup();
        $service = $this->endedService();
        $press = fn(string $data) => $this->send($this->groupTap($data, 3030, $threads['users'], self::OWNER));
        $press("us:r:{$this->ali->id}:{$service->id}");
        $yes = $this->carrying("us:rs:{$this->ali->id}:{$service->id}");
        $this->renew($service->refresh());

        $press($yes);
        self::assertSame(1, Subscription::query()->count());
        self::assertStringContainsString('سرویس حذف نشد', (string) $this->popup());
        self::assertStringContainsString('بازگشت وجه', $this->lastSaid(), 'asked again');
    }

    public function testADebitNeverLeavesADebtItsQuestionDidNotSay(): void
    {
        $wallet = $this->service(WalletService::class);
        $wallet->credit($this->ali, '100000', 'x');
        $this->tapAs(Nav::to('usw', 'sub', $this->ali->id));
        $this->sayAs('۱۰۰۰۰۰');
        $this->tapAs(Nav::to('usw', 'skip', $this->ali->id));
        self::assertStringNotContainsString('بدهکار', $this->lastSaid());
        $do = $this->marked(Nav::to('usw', 'do', $this->ali->id));
        $wallet->debit($this->ali->refresh(), '100000', 'a purchase');

        $this->tapAs($do);
        self::assertSame([Words::CHANGED_SINCE, '0.00'], [$this->popup(), $this->ali->refresh()->balance()]);
        self::assertStringContainsString('<b>۱۰۰٬۰۰۰ تومان</b> بدهکار می‌شود', $this->lastSaid(), 'said now');

        // One that moved and still covers it is the change that was asked: no second question.
        $wallet->credit($this->ali->refresh(), '500000', 'x');
        $this->tapAs($do);
        self::assertSame('400000.00', $this->ali->refresh()->balance());
    }

    /** The group's debit into a debt says the balance it leaves: another by then is asked again, and written once. */
    public function testTheCardsDebitIsHeldToTheBalanceItSaid(): void
    {
        $threads = $this->reportGroup();
        $wallet = $this->service(WalletService::class);
        $wallet->credit($this->ali, '30000', 'x');
        $press = fn(string $data) => $this->send($this->groupTap($data, 3030, $threads['users'], self::OWNER));
        $press("uw:d:{$this->ali->id}");
        $prompt = (int) ReportMessage::query()->where('ref', 'like', 'ask:%')->latest('id')->firstOrFail()->message_id;
        $this->send($this->groupReply('…', '50000', $threads['users'], $prompt, self::OWNER));
        $yes = $this->carrying("uw:y:{$this->ali->id}");
        $wallet->debit($this->ali->refresh(), '30000', 'a purchase');

        $press($yes);
        self::assertSame('0.00', $this->ali->refresh()->balance());
        self::assertStringContainsString('موجودی مشتری بعد از این سوال عوض شده', (string) $this->popup());
        self::assertStringContainsString('موجودی بعد از آن: <b>۵۰٬۰۰۰ تومان بدهی</b>', $this->lastSaid());

        $again = $this->carrying("uw:y:{$this->ali->id}");
        self::assertNotSame($yes, $again);
        $press($again);
        self::assertSame('-50000.00', $this->ali->refresh()->balance());
        $press($again);
        self::assertSame('-50000.00', $this->ali->refresh()->balance(), 'once');
    }

    /** Two taps on one «انتقال بدون حذف»: the second is no answer about the next server, whose question nobody read. */
    public function testASecondTapNeverAnswersForTheNextServer(): void
    {
        $finland = $this->fakeServer('فنلاند');
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '7');
        $plan = $this->plan();
        $first = $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'on_de'));
        $second = $this->mirrored($this->subscription($this->ali, $plan, $finland, 'on_fi'));
        $this->tapAs(Nav::to('sbm'));
        $this->tapAs(Nav::to('sbm', 't', $first->id));
        $this->tapAs(Nav::to('sbm', 't', $second->id));
        FakeProvider::$down = [$this->server->id, $finland->id];
        $this->tapAs(Nav::to('sbm', 'to', $target->id));
        $this->tapAs($this->marked(Nav::to('sbm', 'go', $target->id)));
        $yes = $this->marked(Nav::to('sbm', 'yes'));
        $no = $this->marked(Nav::to('sbm', 'nope'));

        $this->tapAs($yes);
        self::assertStringContainsString('بدون حذف از «فنلاند»', strip_tags($this->lastSaid()), 'on to the other server');
        foreach ([$yes, $no] as $stale) {
            $this->tapAs($stale);
            self::assertSame($finland->id, $second->refresh()->server_id);
            self::assertStringContainsString('بدون حذف از «فنلاند»', strip_tags($this->lastSaid()), 'still asked');
        }
        $this->tapAs($this->marked(Nav::to('sbm', 'yes')));
        self::assertSame([$target->id, $target->id], [$first->refresh()->server_id, $second->refresh()->server_id]);
    }

    /** «لغو شود؟» is no word that a payment held for support since is settled: nobody looked at it. */
    public function testACancelAskedOfAPendingPaymentNeverSettlesOneHeldSince(): void
    {
        $order = $this->topUpOrder($this->ali, '50000.00');
        $payment = $this->cardPayment($order, $this->cubePayMethod(), ['link' => 'https://pay.example/x', 'link_expires_at' => now()->addHour()]);
        $this->tapAs(Nav::to('pyv', 'cx', $payment->id));
        self::assertStringContainsString('لغو شود؟', $this->lastSaid());
        $yes = $this->carrying(Nav::to('pyv', 'cxg', $payment->id));
        $note = $this->carrying(Nav::to('pyv', 'cxn', $payment->id));
        $order->forceFill(['status' => OrderStatus::Cancelled])->save();
        $payment->forceFill(['status' => PaymentStatus::Cancelled, 'invoice' => ['held' => 'paid short']])->save();

        $this->tapAs($yes);
        self::assertNull($payment->refresh()->reviewer);
        self::assertStringContainsString('تسویه‌شده ثبت شود؟', $this->lastSaid(), 'what it would be now, asked');
        $this->tapAs($note);
        $this->sayAs('تکراری');
        self::assertNull($payment->refresh()->reviewer);

        $this->tapAs($this->carrying(Nav::to('pyv', 'cxg', $payment->id)));
        self::assertNotNull($payment->refresh()->reviewer);
    }

    public function testAnOrdersCancelNeverDropsAReceiptSentSinceItWasAsked(): void
    {
        $order = $this->purchaseOrder($this->ali, $this->plan(), $this->server);
        $payment = $this->cardPayment($order, $this->card);
        $this->tapAs(Nav::to('orv', 'cx', $order->id));
        $yes = $this->marked(Nav::to('orv', 'cxg', $order->id));
        $note = $this->marked(Nav::to('orv', 'cxn', $order->id));
        $this->receipt($payment);

        $this->tapAs($yes);
        self::assertSame([PaymentStatus::AwaitingReview, OrderStatus::Pending], [$payment->refresh()->status, $order->refresh()->status]);
        self::assertStringContainsString('از جمله ۱ رسید در انتظار بررسی', $this->lastSaid());
        $this->tapAs($note);
        $this->sayAs('تکراری');
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);
    }

    /** A message the customer wrote while the ticket's closing was asked is shown, never closed over unread. */
    public function testATicketIsNeverClosedOverAMessageThatCameSince(): void
    {
        $ticket = $this->ticket($this->ali);
        $this->tapAs(Nav::to('tkv', 'cls', $ticket->id));
        $yes = $this->marked(Nav::to('tkv', 'clsd', $ticket->id));
        $ticket->messages()->create(['author' => 'customer', 'body' => 'هنوز وصل نمی‌شود', 'channel' => 'bot']);

        $this->tapAs($yes);
        self::assertSame(TicketStatus::Open, $ticket->refresh()->status);
        self::assertStringContainsString('هنوز وصل نمی‌شود', $this->lastSaid());
    }

    /**
     * Each question, and what its yes is about: asked, then said yes to with another mark, and with none — as a window
     * drawn before what it asked of changed, or before the yes said it at all. Nothing moves; the true yes then acts.
     *
     * @return iterable<string, array{\Closure(self): list{string, string}}> The tap that asks, and the yes's data before what it carries
     */
    public static function questions(): iterable
    {
        yield 'a refund' => [static fn(self $t): array => [Nav::to('pyv', 'rf', $id = $t->undelivered()->id), Nav::to('pyv', 'rfg', $id)]];
        yield 'a payment cancelled' => [static fn(self $t): array => [Nav::to('pyv', 'cx', $id = $t->cardPayment($t->topUpOrder($t->ali, '50000.00'), $t->card)->id), Nav::to('pyv', 'cxg', $id)]];
        yield 'a payment approved by hand' => [static fn(self $t): array => [Nav::to('pyv', 'show', $id = $t->cardPayment($t->topUpOrder($t->ali, '50000.00'), $t->card)->id), Nav::to('pyv', 'ok', $id)]];
        yield 'an order cancelled' => [static fn(self $t): array => [Nav::to('orv', 'cx', $id = $t->topUpOrder($t->ali, '50000.00')->id), Nav::to('orv', 'cxg', $id)]];
        yield 'a service deleted' => [static fn(self $t): array => [Nav::to('sbv', 'de', $id = $t->endedService()->id), Nav::to('sbv', 'deg', $id, 0)]];
        yield 'a ticket closed' => [static fn(self $t): array => [Nav::to('tkv', 'cls', $id = $t->ticket($t->ali)->id), Nav::to('tkv', 'clsd', $id)]];
        yield 'a group deleted' => [static fn(self $t): array => [Nav::to('ugv', 'del', $id = $t->customerGroup('VIP', [$t->ali])->id), Nav::to('ugv', 'gone', $id)]];
        yield 'referrals brought into a group' => [static fn(self $t): array => [Nav::to('ugv', 'rf', $id = $t->customerGroup('VIP', [$t->ali])->id, 1), Nav::to('ugv', 'rfy', $id)]];
        yield 'a device\'s tutorials deleted' => [static fn(self $t): array => [Nav::to('tup', 'del', $id = $t->tutorials()->platform_id), Nav::to('tup', 'gone', $id)]];
        yield 'a tutorial deleted' => [static fn(self $t): array => [Nav::to('tug', 'del', $id = $t->tutorials()->id), Nav::to('tug', 'gone', $id)]];
        yield 'a text put back' => [static function (self $t): array {
            $t->service(BotTexts::class)->save(BotText::Welcome, 'سلام %name%');

            return [Nav::to('txv', 'rs', 'welcome'), Nav::to('txv', 'rsd', 'welcome')];
        }];
        yield 'clients left on a panel forgotten' => [static function (self $t): array {
            MigrationLeftover::query()->create(['server_id' => $t->server->id, 'remote_name' => 'ali_1']);

            return [Nav::to('svm', 'forget', $t->server->id), Nav::to('svm', 'forgot', $t->server->id)];
        }];
    }

    /** @param \Closure(self): list{string, string} $question */
    #[DataProvider('questions')]
    public function testAYesToAnotherQuestionActsOnNothing(\Closure $question): void
    {
        [$ask, $yes] = $question($this);
        $this->tapAs($ask);
        $true = $this->carrying($yes);
        $before = $this->everyRow('telegram_sessions', 'telegram_updates');

        // Not zeros: they are the mark of nothing (an order with no receipt, a tutorial with no media).
        foreach ([$yes . ':' . str_repeat('f', strlen($true) - strlen($yes) - 1), $yes] as $other) {
            $this->tapAs($other);
            $this->assertNothingWritten($before, $other);
            self::assertNotSame('', $this->popup() . $this->lastSaid(), $other);
        }

        $this->tapAs($true);
        self::assertNotSame($before, $this->everyRow('telegram_sessions', 'telegram_updates'), 'the yes that was asked is done');
    }

    /** A paid order whose delivery failed: its refund takes nothing back. */
    private function undelivered(): Payment
    {
        $order = $this->purchaseOrder($this->ali, $this->plan(on: $this->server), $this->server, ['status' => OrderStatus::Failed]);

        return $this->cardPayment($order, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
    }

    /** A service bought and over. */
    private function endedService(): Subscription
    {
        $order = $this->buy($this->ali, $this->plan(on: $this->server), $this->server);
        $service = Subscription::query()->findOrFail($order->subscription_id);
        $service->forceFill(['expires_at' => now()->subDay(), 'starts_at' => now()->subDays(31)])->save();
        FakeProvider::mirror($service->refresh());

        return $service;
    }

    private function tutorials(): TutorialGuide
    {
        $this->service(DefaultTutorials::class)->seed();

        return TutorialPlatform::query()->oldest('id')->firstOrFail()->guides()->firstOrFail();
    }
}
