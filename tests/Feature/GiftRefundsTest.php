<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftNotGivenException;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * An order refunded takes its gifts back: wallet credit out of the money, a code switched off, a free service deleted
 * with its own order refunded, whatever became of the order's own service; what was used, paid for or handed on stands and
 * is said so before; what was not given yet never is. A prorated refund counts what was paid for alone: gift days and
 * traffic are used last and are worth nothing, a free service and a code stand, and what was not given yet is closed but
 * for wallet credit. An agent's pool gets back what the gifts drew.
 */
final class GiftRefundsTest extends HttpTestCase
{
    use GiftRows;

    private Server $server;
    private Plan $plan;
    private Plan $week;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->withoutQr();
        $this->loginAsAdmin();
        $this->server = $this->sellingServer();
        // 120,000 Toman for 30 days and 30 GB; the free service's: a week, 5 GB.
        $this->plan = $this->plan([], $this->server);
        $this->week = $this->plan(['name' => 'یک‌هفته‌ای', 'price' => '40000.00', 'duration_hours' => 168, 'traffic_gb' => 5], $this->server);
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali_r']);
    }

    public function testAFullRefundTakesEveryGiftBackAndLeavesNoGiftMoney(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(10);
        $order = $this->bought();
        $payment = $this->paymentOf($order);
        $free = $this->freeOrder($order);
        $code = DiscountCode::query()->sole();
        self::assertSame('32000.00', $this->ali->balance(), 'a gift of 20,000 and 12,000 of cashback');
        [$name, $freeName] = [$order->subscription?->remote_name, $free->subscription?->remote_name];
        $this->telegram()->reset();

        $taken = ['given' => true, 'back' => true, 'replaced' => false, 'why' => null];
        self::assertSame([
            'wallet' => '20000.00',
            'items' => [
                ['id' => $this->gift($order, GiftKind::Wallet)->id, 'kind' => 'wallet', 'words' => '۲۰٬۰۰۰ تومان شارژ کیف پول'] + $taken,
                ['id' => $this->gift($order, GiftKind::Code)->id, 'kind' => 'code', 'words' => 'کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی'] + $taken,
                ['id' => $this->gift($order, GiftKind::Service)->id, 'kind' => 'service', 'words' => 'سرویس رایگان «یک‌هفته‌ای»'] + $taken,
            ],
        ], $this->rowOf($payment)['gifts']);
        self::assertSame('88000.00', $this->rowOf($payment)['refund_amount'], 'what the refund gives, said before it does: 120,000 less the 32,000');
        $response = $this->postJson("/api/admin/payments/{$payment->id}/refund", []);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([null, null], [$this->decode($response)['payment']['gifts'], $this->decode($response)['payment']['refund_amount']], 'refunded: nothing more to say');

        self::assertSame('120000.00', $this->ali->balance(), 'what they paid, not a Toman more: 88,000 back with 32,000 there');
        $line = WalletTransaction::query()->where('user_id', $this->ali->id)->latest('id')->firstOrFail();
        self::assertSame(['88000.00', WalletService::describeRefund($payment, null, lessCashback: true, lessGifts: true)], [$line->amount, $line->description]);
        self::assertSame(['taken_back', 'taken_back', 'taken_back'], $this->statuses($order));
        self::assertFalse($code->refresh()->enabled);
        self::assertSame([OrderStatus::Refunded, 0], [$free->refresh()->status, Subscription::query()->count()]);
        self::assertSame([$freeName, $name], array_column(FakeProvider::$deleted, 'name'), 'the free one first, both off their panel');

        $said = implode("\n", $this->telegram()->sentTo(1001));
        self::assertStringContainsString(self::text(BotText::PaymentRefundedGiftMoney, ['gift_amount' => Money::format('20000')]), $said);
        self::assertStringContainsString(self::text(BotText::PaymentRefundedGifts, ['gifts_back' => 'کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی، سرویس رایگان «یک‌هفته‌ای»']), $said);
        self::assertStringContainsString(self::text(BotText::PaymentRefundedService, ['client' => $name]), $said);
    }

    public function testGiftMoneySpentSinceComesOffTheRefundAllTheSame(): void
    {
        $order = $this->bought([['kind' => GiftKind::Wallet, 'amount' => '20000']]);
        $this->service(WalletService::class)->debit($this->ali, '20000', 'خرج شد');
        self::assertSame('0.00', $this->ali->balance());

        $this->refund($order);

        self::assertSame(['100000.00', ['taken_back']], [$this->ali->balance(), $this->statuses($order)], 'the 120,000 paid, less the 20,000 they had and spent');
    }

    public function testTheOrdersCodeIsSwitchedOffUsedOrNot(): void
    {
        $order = $this->bought([['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 14]]);
        $code = DiscountCode::query()->sole();
        $made = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['discount_code_id' => $code->id]);
        self::assertTrue($this->rowOf($this->paymentOf($order))['gifts']['items'][0]['back'], 'an unpaid order only holds it');

        $made->update(['status' => OrderStatus::Fulfilled]);
        $item = $this->rowOf($this->paymentOf($order))['gifts']['items'][0];
        self::assertSame([true, false, GiftRefunds::CODE_USED], [$item['given'], $item['back'], $item['why']]);
        $this->refund($order);
        self::assertSame([['given'], false], [$this->statuses($order), $code->refresh()->enabled], 'what it took off stands');
        $made->update(['status' => OrderStatus::Refunded]);
        self::assertSame([], $this->service(DiscountCodes::class)->ownOf($this->ali), 'both refunded: the use given back is nobody\'s');

        $other = $this->buy($this->ali, $this->plan, $this->server);
        $held = DiscountCode::query()->latest('id')->firstOrFail();
        $this->purchaseOrder($this->ali, $this->plan, $this->server, ['discount_code_id' => $held->id]);
        $this->refund($other);
        self::assertSame([['taken_back'], false], [$this->statuses($other), $held->refresh()->enabled]);
    }

    public function testAFreeServiceRenewedWithMoneyStands(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $free = $this->freeOrder($order);
        $this->renew($free->subscription ?? self::fail('not delivered'), $this->week);
        self::assertSame(GiftRefunds::SERVICE_PAID, $this->rowOf($this->paymentOf($order))['gifts']['items'][0]['why']);
        $before = $this->ali->balance();

        $this->refund($order);

        self::assertSame(Money::add($before, '120000'), $this->ali->balance());
        self::assertSame([['given'], OrderStatus::Fulfilled], [$this->statuses($order), $free->refresh()->status]);
        self::assertSame([$free->subscription_id], Subscription::query()->pluck('id')->all(), 'the bought one gone, the free one theirs still');
    }

    public function testAFreeServiceHandedToAnotherCustomerStands(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        Subscription::query()->whereKey($this->freeOrder($order)->subscription_id)->update(['user_id' => $sara->id]);
        self::assertSame(GiftRefunds::SERVICE_HANDED_ON, $this->rowOf($this->paymentOf($order))['gifts']['items'][0]['why']);

        $this->refund($order);

        self::assertSame([['given'], 1], [$this->statuses($order), Subscription::query()->where('user_id', $sara->id)->count()]);
    }

    public function testTheFreeServiceGoesThoughTheBoughtOneIsGoneAlready(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $this->service(SubscriptionActions::class)->delete($order->subscription ?? self::fail('not delivered'), $this->panelActor(), null, leavePanel: false);

        $this->refund($order->refresh());

        self::assertSame([['taken_back'], 0], [$this->statuses($order), Subscription::query()->count()]);
        self::assertSame(OrderStatus::Refunded, $this->freeOrder($order)->status);
    }

    /** Its question never says support takes back what is there no more; and the free service's own payment says whose gift it is. */
    public function testAFreeServiceDeletedByHandIsSaidToBeGone(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $free = $this->freeOrder($order);
        self::assertSame([$order->id, null], [$this->rowOf($this->paymentOf($free))['order']['gift_of'], $this->rowOf($this->paymentOf($order))['order']['gift_of']]);
        $this->service(SubscriptionActions::class)->delete($free->subscription ?? self::fail('not delivered'), $this->panelActor(), null, leavePanel: false);

        $item = $this->rowOf($this->paymentOf($order))['gifts']['items'][0];
        self::assertSame([true, true, GiftRefunds::GONE], [$item['given'], $item['back'], $item['why']]);
        $this->refund($order->refresh());
        self::assertSame(['120000.00', ['taken_back']], [$this->ali->balance(), $this->statuses($order)]);
    }

    public function testAReplacedRenewalsRefundTakesItsFreeServiceAndMoneyAlone(): void
    {
        $service = $this->bought([])->subscription ?? self::fail('not delivered');
        $renewal = $this->renew($service);
        $gift = $this->orderGiftRow($renewal, null, OrderGiftStatus::Due, ['kind' => GiftKind::Service, 'plan_id' => $this->week->id, 'plan_name' => 'یک‌هفته‌ای']);
        $this->service(GiftGiving::class)->give($renewal);
        $newer = $this->renew($service, replacing: true);
        self::assertSame($newer->id, $renewal->refresh()->replaced_by);
        $before = $this->ali->balance();

        $this->refund($renewal);

        self::assertSame(Money::add($before, '120000'), $this->ali->balance());
        self::assertSame(OrderGiftStatus::TakenBack, $gift->refresh()->status);
        self::assertSame([$service->id], Subscription::query()->pluck('id')->all(), 'the free one alone');
    }

    public function testTheRefundsQuestionTellsWhatWasNeverGivenAndWhatWentWithAReplacedRenewal(): void
    {
        $service = $this->bought([])->subscription ?? self::fail('not delivered');
        $renewal = $this->renew($service);
        $this->orderGiftRow($renewal, null, OrderGiftStatus::Given, ['kind' => GiftKind::Days, 'amount' => '5']);
        $this->orderGiftRow($renewal, null, OrderGiftStatus::Due, ['kind' => GiftKind::Wallet, 'amount' => '20000']);
        $this->orderGiftRow($renewal, null, OrderGiftStatus::Given, ['kind' => GiftKind::Wallet, 'amount' => '5000']);
        $said = fn(): array => array_map(static fn(array $item): array => [$item['kind'], $item['given'], $item['back'], $item['replaced']], $this->rowOf($this->paymentOf($renewal))['gifts']['items']);

        self::assertSame([['days', true, true, false], ['wallet', false, true, false], ['wallet', true, true, false]], $said());
        self::assertSame('5000.00', $this->rowOf($this->paymentOf($renewal))['gifts']['wallet'], 'what was given alone');

        $this->renew($service, replacing: true);
        self::assertSame([['days', true, true, true], ['wallet', false, true, false], ['wallet', true, true, false]], $said(), 'the days went off the service then');
    }

    public function testAGiftNotGivenYetNeverIsOnceItsOrderIsRefunded(): void
    {
        $order = $this->bought([]);
        $free = $this->service(OrderService::class)->openGift($this->ali, $this->week, $this->server);
        $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Wallet, 'amount' => '20000']);
        $service = $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Service, 'plan_id' => $this->week->id, 'gift_order_id' => $free->id]);
        $this->orderGiftRow($order, null, OrderGiftStatus::Promised, ['kind' => null]);

        $this->refund($order);
        Carbon::setTestNow(now()->addHour());
        $this->service(GiveGiftsTask::class)->run();
        $this->service(GiftGiving::class)->give($order);

        self::assertSame(['void', 'void', 'void'], $this->statuses($order));
        self::assertSame([GiftVoid::Closed, OrderStatus::Cancelled], [$service->refresh()->reason, $free->refresh()->status]);
        self::assertSame(['120000.00', 0], [$this->ali->balance(), Subscription::query()->count()]);
    }

    public function testAFreeServiceBeingDeliveredRefusesTheRefundForNow(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $free = $this->freeOrder($order);
        $free->update(['status' => OrderStatus::Processing]);

        self::assertSame(RefundRefusedException::giftRunning($free->id)->getMessage(), $this->refusal($order));
        self::assertSame([['given'], 2, '0.00'], [$this->statuses($order), Subscription::query()->count(), $this->ali->balance()]);

        // Paid between the check and the money: the refund's own transaction refuses it too, nothing written.
        $free->update(['status' => OrderStatus::Paid]);
        try {
            $this->service(PaymentService::class)->refund($this->paymentOf($order), 'admin', null);
            self::fail('It was refunded.');
        } catch (RefundRefusedException) {
            self::assertSame([OrderStatus::Fulfilled, ['given'], '0.00'], [$order->refresh()->status, $this->statuses($order), $this->ali->balance()]);
        }
    }

    public function testAnOrderOpenOnTheFreeServiceIsNamedAndNothingGoes(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $free = $this->freeOrder($order)->subscription ?? self::fail('not delivered');
        $open = $this->service(OrderService::class)->createRenewal($this->ali, $free, $this->week);

        self::assertSame(RefundRefusedException::giftInUse($open)->getMessage(), $this->refusal($order));
        self::assertSame([2, []], [Subscription::query()->count(), FakeProvider::$deleted]);
    }

    public function testAPanelThatFailsHalfWayRefundsNothingAndRefundingAgainFinishes(): void
    {
        $order = $this->bought();
        $free = $this->freeOrder($order);
        // Down: never reached, so nothing can have been done there — and, its answer lost, it may have been.
        $down = ['deleteClient' => ConnectionFailure::Refused];
        FakeProvider::$failing = [$this->server->id => $down];
        self::assertStringStartsWith("سرویس رایگان \u{2068}{$free->subscription?->remote_name}\u{2069} که هدیه این سفارش است از پنلش حذف نشد و چیزی بازپرداخت نشد: ", $this->refusal($order));
        FakeProvider::$failing = [];
        FakeProvider::$unreachable = true;
        self::assertStringStartsWith("شاید سرویس رایگان \u{2068}{$free->subscription?->remote_name}\u{2069} که هدیه این سفارش است از پنلش حذف شده باشد، ولی چیزی بازپرداخت نشد: ", $this->refusal($order));
        self::assertSame([['given', 'given', 'given'], '20000.00'], [$this->statuses($order), $this->ali->balance()], 'nothing moved');
        FakeProvider::$unreachable = false;

        // The free service goes, then the panel is lost before the bought one does.
        $asked = 0;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$asked, $down): void {
            if ($call === 'deleteClient' && ++$asked === 2) {
                FakeProvider::$failing = [$server => $down];
            }
        };
        self::assertStringStartsWith('سرویس این سفارش روی پنلش تغییر نکرد', $this->refusal($order));
        self::assertSame([['given', 'given', 'taken_back'], '20000.00', OrderStatus::Fulfilled], [$this->statuses($order), $this->ali->balance(), $order->refresh()->status], 'what they paid for is theirs still');

        FakeProvider::$onCall = null;
        FakeProvider::$failing = [];
        $this->refund($order);
        self::assertSame([['taken_back', 'taken_back', 'taken_back'], '120000.00', 0], [$this->statuses($order), $this->ali->balance(), Subscription::query()->count()]);
    }

    public function testAFreeServiceDeletedAsTheProcessDiedIsFinishedByTheNextRefund(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $free = $this->freeOrder($order);
        $this->service(SubscriptionActions::class)->delete($free->subscription ?? self::fail('not delivered'), $this->panelActor(), null, leavePanel: false, refunded: $free);
        self::assertSame(OrderStatus::Fulfilled, $free->refresh()->status);

        $this->refund($order);

        self::assertSame([OrderStatus::Refunded, ['taken_back']], [$free->refresh()->status, $this->statuses($order)]);
    }

    public function testAFreeServiceRefundedByItselfMarksItsGift(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);

        $this->refund($this->freeOrder($order));

        self::assertSame([['taken_back'], 1, '0.00'], [$this->statuses($order), Subscription::query()->count(), $this->ali->balance()]);
        $this->telegram()->reset();
        $this->refund($order);
        self::assertSame('120000.00', $this->ali->balance());
        self::assertStringNotContainsString('سرویس رایگان', implode("\n", $this->telegram()->sentTo(1001)), 'its own refund said it');
    }

    public function testAProratedRefundCountsThePaidDaysAloneAndTheGiftLast(): void
    {
        [$order, $service] = $this->running(days: 10, paid: '120000.00');
        $this->botSettings('refunds', ['refund_basis' => 'time']);

        $this->day(10);
        $quote = $this->quote($service);
        self::assertSame(['120000.00', 0.6667, '80000.00'], [$quote['paid'], $quote['time_left'], $quote['amount']], 'day 10 of 30 and 10 more: 20 of the 30 paid for');
        $this->day(30);
        self::assertSame('0.00', $this->quote($service)['amount'], 'the gift\'s ten days alone are left: worth nothing');
        self::assertSame([$order->id], array_column($this->quote($service)['orders'], 'id'));
    }

    public function testAProratedRefundIsLessTheWalletCreditTheGiftsGave(): void
    {
        [$order, $service] = $this->running(days: 0, paid: '120000.00');
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $this->orderGiftRow($order, null, OrderGiftStatus::Given, ['kind' => GiftKind::Wallet, 'amount' => '20000']);
        Cashback::query()->create(['order_id' => $order->id, 'user_id' => $this->ali->id, 'percent' => 10, 'amount' => '12000']);
        $this->day(15);

        $quote = $this->quote($service);
        self::assertSame(['88000.00', '44000.00'], [$quote['paid'], $quote['amount']]);
    }

    public function testAProratedQuoteSaysWhatStandsWithTheCustomer(): void
    {
        $order = $this->bought();
        $service = $order->subscription ?? self::fail('not delivered');
        $this->orderGiftRow($order, null, OrderGiftStatus::Given, ['kind' => GiftKind::Days, 'amount' => '5']);
        $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Wallet, 'amount' => '10000']);
        $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Code, 'amount' => '10', 'percent' => true]);
        $response = $this->decode($this->get("/api/admin/subscriptions/{$service->id}/refund-quote"))['quote'];

        self::assertSame(['90000.00', '30000.00'], [$response['paid'], $response['gifts']['wallet']], 'given, or still to be given');
        self::assertSame([
            ['wallet', true, true, null],
            ['code', true, false, GiftRefunds::STANDS],
            ['service', true, false, GiftRefunds::STANDS],
            ['days', true, true, null],
            ['wallet', false, false, GiftRefunds::WALLET_COMING],
            ['code', false, true, null],
        ], array_map(static fn(array $item): array => [$item['kind'], $item['given'], $item['back'], $item['why']], $response['gifts']['items']));

        $this->service(SubscriptionActions::class)->delete($this->freeOrder($order)->subscription ?? self::fail('no free service'), $this->panelActor(), null, leavePanel: false);
        self::assertNotContains('service', array_column($this->quote($service)['gifts']['items'], 'kind'), 'deleted since: nothing of it stands');
        $code = DiscountCode::query()->sole();
        $this->purchaseOrder($this->ali, $this->plan, $this->server, ['discount_code_id' => $code->id, 'status' => OrderStatus::Fulfilled]);
        self::assertSame([], array_filter($this->quote($service)['gifts']['items'], static fn(array $item): bool => $item['given'] && !$item['back']), 'used: the customer has no code left');
        [, $plain] = $this->running(days: 0, paid: '120000.00');
        self::assertNull($this->quote($plain)['gifts']);
    }

    public function testAProratedRefundClosesWhatIsStillDueButWalletCredit(): void
    {
        $order = $this->bought([]);
        $free = $this->service(OrderService::class)->openGift($this->ali, $this->week, $this->server);
        $wallet = $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Wallet, 'amount' => '20000']);
        $service = $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Service, 'plan_id' => $this->week->id, 'gift_order_id' => $free->id]);
        $code = $this->orderGiftRow($order, null, OrderGiftStatus::Due, ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true]);
        $failed = $this->orderGiftRow($order, null, OrderGiftStatus::Void, ['kind' => GiftKind::Wallet, 'amount' => '10000', 'reason' => GiftVoid::Failed]);

        self::assertSame('100000.00', $this->deleteGivingBack($order->subscription ?? self::fail('not delivered')), 'less the credit still to be given');

        self::assertSame(['due', 'void', 'void', 'void'], $this->statuses($order));
        self::assertSame([GiftVoid::Closed, GiftVoid::Closed, OrderStatus::Cancelled], [$service->refresh()->reason, $code->refresh()->reason, $free->refresh()->status]);
        $order->refresh();
        self::assertSame([true, false, false], array_map(static fn(OrderGift $gift): bool => GiftGiving::mayGive($gift->refresh(), $order), [$wallet, $service, $failed]));
        foreach ([$service, $failed] as $gift) {
            try {
                $this->service(GiftGiving::class)->again($gift);
                self::fail('It was given.');
            } catch (GiftNotGivenException $e) {
                self::assertSame(GiftNotGivenException::ORDER_CLOSED, $e->getMessage());
            }
        }

        Carbon::setTestNow(now()->addHour());
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame([['given', 'void', 'void', 'void'], '120000.00', 0], [$this->statuses($order), $this->ali->balance(), Subscription::query()->count()], 'what they paid, not a Toman more');
    }

    public function testAFreeServicePaidAsTheProcessDiedStandsThroughAProratedRefund(): void
    {
        $order = $this->bought([['kind' => GiftKind::Service, 'plan_id' => $this->week->id]]);
        $gift = $this->gift($order, GiftKind::Service);
        $gift->forceFill(['status' => OrderGiftStatus::Due, 'given_at' => null])->save();
        $service = $order->subscription ?? self::fail('not delivered');
        self::assertSame([true, GiftRefunds::STANDS], [$this->quote($service)['gifts']['items'][0]['given'], $this->quote($service)['gifts']['items'][0]['why']]);

        $this->deleteGivingBack($service);
        Carbon::setTestNow(now()->addHour());
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([['given'], [$this->freeOrder($order)->subscription_id]], [$this->statuses($order), Subscription::query()->pluck('id')->all()]);
    }

    public function testARenewalQueuedWithGiftDaysStandsBehindThePeriodInUseAndItsGift(): void
    {
        [, $service] = $this->running(days: 10, paid: '120000.00');
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $this->day(20);
        $renewal = $this->renewalWithDays($service, 5);
        self::assertSame('2026-12-11 12:00:00', $service->period_ends_at?->toDateTimeString(), 'it waits for the 40 days');

        $this->day(20);
        $lefts = array_column($this->quote($service)['orders'], 'left');
        self::assertSame(['0.3333', '1.0000'], $lefts, 'ten of the purchase\'s thirty, the renewal whole');
        $this->day(35);
        self::assertSame(['0.0000', '1.0000'], array_column($this->quote($service)['orders'], 'left'), 'on the purchase\'s gift days');
        $this->day(55);
        self::assertSame(['0.0000', '0.5000'], array_column($this->quote($service)['orders'], 'left'), 'fifteen days into the renewal\'s own, its gift after them');
        self::assertSame($renewal->id, $this->quote($service)['orders'][1]['id']);
    }

    public function testAnAgentsPoolGetsBackWhatTheGiftsDrew(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($bot): void {
            $plan = $this->plan([], $this->server);
            $week = $this->plan(['name' => 'یک‌هفته‌ای', 'duration_hours' => 168, 'traffic_gb' => 5], $this->server);
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $this->giftOfferRow('هدیه', [['kind' => GiftKind::Traffic, 'amount' => '10'], ['kind' => GiftKind::Service, 'plan_id' => $week->id]]);

            $order = $this->buy($reza, $plan, $this->server);
            self::assertSame(100 - 30 - 10 - 5, intdiv($bot->trafficBalance(), Traffic::GIGABYTE), 'the package, its gift traffic and the free service');
            $this->service(PaymentActions::class)->refund($order->payments()->firstOrFail(), $this->panelActor(), null);
            self::assertSame(100, intdiv($bot->trafficBalance(), Traffic::GIGABYTE), 'a full refund: all of it');

            // Deleted with a share of its price back: what is left of what it drew, its gift traffic last.
            $second = $this->buy($reza, $plan, $this->server);
            $service = $second->subscription ?? self::fail('not delivered');
            $service->forceFill(['upload_bytes' => 0, 'download_bytes' => 12 * Traffic::GIGABYTE])->save();
            FakeProvider::mirror($service);
            $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
            self::assertSame(18 + 10, intdiv($quote->orders[0]['bytes_left'], Traffic::GIGABYTE));
            self::assertSame('72000.00', $quote->amount, '18 of the 30 GB paid for');
            $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, leavePanel: false, giveBack: $quote->amount, fingerprint: $quote->fingerprint);
            self::assertSame(100 - 12 - 5, intdiv($bot->trafficBalance(), Traffic::GIGABYTE), 'what was used, and the free service, which stands');
        });
    }

    public function testTheCustomersOwnCodesLoseOneTakenBack(): void
    {
        $order = $this->bought([['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 14]]);
        $codes = $this->service(DiscountCodes::class);
        self::assertCount(1, $codes->ownOf($this->ali));

        $this->refund($order);

        self::assertSame([], $codes->ownOf($this->ali));
    }

    /**
     * A purchase of the plan delivered with these gifts of an offer: wallet credit, a code and a free service unless told
     * otherwise.
     *
     * @param list<array<string, mixed>>|null $items
     */
    private function bought(?array $items = null): Order
    {
        $items ??= [
            ['kind' => GiftKind::Wallet, 'amount' => '20000'],
            ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'code_days' => 14],
            ['kind' => GiftKind::Service, 'plan_id' => $this->week->id],
        ];
        if ($items !== []) {
            $this->giftOfferRow('هدیه نوروز', $items);
        }

        return $this->buy($this->ali, $this->plan, $this->server);
    }

    /**
     * A service sold now at `$paid` for the plan's 30 days with `$days` more as a gift, running since.
     *
     * @return array{Order, Subscription}
     */
    private function running(int $days, string $paid): array
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['duration_hours' => (30 + $days) * 24, 'expires_at' => now()->addDays(30 + $days)]));
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'amount' => $paid,
            'fulfilled_at' => now(),
            'delivered_bytes' => $this->plan->trafficBytes(),
            'delivered_hours' => $this->plan->duration_hours,
        ]);
        if ($days > 0) {
            $this->orderGiftRow($order, null, OrderGiftStatus::Given, ['kind' => GiftKind::Days, 'amount' => (string) $days]);
        }

        return [$order, $service];
    }

    /** A renewal queued behind the period in use, delivered with `$days` more as an offer's gift. */
    private function renewalWithDays(Subscription $service, int $days): Order
    {
        $offer = $this->giftOfferRow('تمدید', [['kind' => GiftKind::Days, 'amount' => (string) $days]], ['on_purchase' => false, 'on_renewal' => true]);
        $this->service(WalletService::class)->credit($this->ali, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->plan, RenewalMethod::Extend);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame(1, OrderGift::query()->where('gift_offer_id', $offer->id)->where('status', OrderGiftStatus::Given->value)->count());
        $service->refresh();

        return $order;
    }

    /** Deletes the service with what its quote gives back, and answers that. */
    private function deleteGivingBack(Subscription $service): string
    {
        FakeProvider::mirror($service->refresh());
        $quote = $this->service(RefundQuotes::class)->quote($service);
        $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, leavePanel: false, giveBack: $quote->amount, fingerprint: $quote->fingerprint);

        return $quote->amount;
    }

    /** `$days` days after the test began. */
    private function day(int $days): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00')->addDays($days));
    }

    /** @return array<string, mixed> */
    private function quote(Subscription $service): array
    {
        return $this->service(RefundQuotes::class)->quote($service->refresh())->toArray();
    }

    /** @return list<string> Its gifts' statuses, in order */
    private function statuses(Order $order): array
    {
        return array_values(OrderGift::query()->where('order_id', $order->id)->orderBy('id')->get()->map(static fn(OrderGift $gift): string => $gift->status->value)->all());
    }

    private function gift(Order $order, GiftKind $kind): OrderGift
    {
        return OrderGift::query()->where('order_id', $order->id)->where('kind', $kind->value)->sole();
    }

    private function freeOrder(Order $order): Order
    {
        return Order::query()->findOrFail($this->gift($order, GiftKind::Service)->gift_order_id);
    }

    private function paymentOf(Order $order): Payment
    {
        return Payment::query()->where('order_id', $order->id)->sole();
    }

    private function refund(Order $order): void
    {
        $this->service(PaymentActions::class)->refund($this->paymentOf($order), $this->panelActor(), null);
    }

    /** What the order's refund was refused with. */
    private function refusal(Order $order): string
    {
        try {
            $this->refund($order);
        } catch (RefundRefusedException $e) {
            return $e->getMessage();
        }

        self::fail('It was refunded.');
    }

    /** @return array<string, mixed> The payment as the payments screen shows it */
    private function rowOf(Payment $payment): array
    {
        $response = $this->get('/api/admin/payments?search=' . $payment->id);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        foreach ($this->decode($response)['payments'] as $row) {
            if ($row['id'] === $payment->id) {
                return $row;
            }
        }

        self::fail('The payment is not on the list.');
    }
}
