<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Accounts\Services\TwoFactor;
use App\Modules\Accounts\Tasks\PruneAccountsTask;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Enums\SellingSuspension;
use App\Modules\Bots\Models\Bot;
use App\Modules\Bots\Services\Bots;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Enums\Delivery;
use App\Modules\Notifications\Enums\NoticeSubject;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Notifications\Services\Notices;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Rewards\DTO\Given;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Subscriptions\Tasks\SendRemindersTask;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Services\Tickets;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Telegram\Texts\WebText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\Customers;
use App\Modules\Users\Services\WalletTransfers;
use App\Support\JalaliMonth;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\RecordingMailTransport;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * Every notice is kept for the customer's website (its kind, what it is about — a payment's order, an order, a service, a
 * ticket; nothing for the account or for someone else's row — and the exact words the bot sent) and goes to their Telegram
 * chat, else by email when they have an address and the shop's email works (the kind as the subject, the words as safe
 * HTML and plain text), else nowhere but the website. The hourly housekeeping forgets notices half a year old.
 */
final class NoticesTest extends HttpTestCase
{
    use GiftRows;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
    }

    /** @return iterable<string, array{NoticeType}> */
    public static function kinds(): iterable
    {
        foreach (NoticeType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    /** A new kind has no case in told(), and fails here until it is given one. */
    #[DataProvider('kinds')]
    public function testEveryKindIsKeptUnderItsNameWithWhatItIsAboutInTheWordsTheBotWrote(NoticeType $type): void
    {
        $subject = $this->told($type);

        $this->assertKept($this->ali, $type, $subject);
        self::assertNotSame('', trim($this->latest($this->ali)->text));
    }

    /** Ali told a notice of `$type` as the shop tells it; answers what it is about, null for the account or someone else's row. */
    private function told(NoticeType $type): Order|Subscription|Ticket|null
    {
        $notifier = $this->service(CustomerNotifier::class);
        $friend = $this->customer(['telegram_id' => 7_000_009, 'first_name' => 'Reza', 'username' => 'reza']);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['expires_at' => now()->addDays(2)]));
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'fulfilled_at' => now()]);
        $payment = $this->cardPayment($order, $this->cardMethod());
        $topUp = $this->cardPayment($this->topUpOrder($this->ali, '50000'), $this->cardMethod());
        $renewal = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['type' => OrderType::Renewal, 'status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'fulfilled_at' => now()]);
        $ticket = $this->ticket($this->ali);

        [$about, $tell] = match ($type) {
            NoticeType::PaymentSettled => [$order, fn() => $notifier->paymentSettled($payment)],
            NoticeType::PaymentCredited => [$order, fn() => $notifier->paymentCredited($payment)],
            NoticeType::PaymentHeld => [$order, fn() => $notifier->paymentHeld($payment)],
            NoticeType::PaymentRejected => [$order, fn() => $notifier->paymentRejected($payment)],
            NoticeType::OrderCancelled => [$order, fn() => $notifier->orderCancelled($payment)],
            NoticeType::PaymentRefunded => [$order, fn() => $notifier->paymentRefunded($payment)],
            NoticeType::TopUpRefunded => [$topUp->order, fn() => $notifier->paymentRefunded($topUp)],
            NoticeType::PaymentReminder => [$order, fn() => $notifier->paymentReminder($payment)],
            NoticeType::WalletSent => [null, fn() => $this->sent($this->ali, $friend)],
            NoticeType::WalletReceived => [null, fn() => $this->sent($friend, $this->ali)],
            NoticeType::ServiceDisabled => [$service, fn() => $notifier->serviceDisabled($service, null)],
            NoticeType::ServiceEnabled => [$service, fn() => $notifier->serviceEnabled($service)],
            NoticeType::ServiceFrozen => [$service, fn() => $notifier->serviceFrozen($service, null)],
            NoticeType::ServiceUnfrozen => [$service, fn() => $notifier->serviceUnfrozen($service)],
            NoticeType::ServiceDeleted => [null, fn() => $notifier->serviceDeleted($service, null)],
            NoticeType::ServiceMoved => [$service, fn() => $notifier->serviceMoved($service)],
            NoticeType::ServiceTransferred => [null, fn() => $notifier->serviceTransferred($this->subscription($friend, $this->plan, $this->server, 'reza_1'), $this->ali, [], 'ali_1')],
            NoticeType::ServiceReceived => [$service, fn() => $notifier->serviceReceived($service, rotates: false)],
            NoticeType::ServiceGranted => [$service, fn() => $notifier->serviceGranted($service, 3, 0, null)],
            NoticeType::ExpiryReminder => [$service, fn() => $notifier->expiryReminder($service, autoRenewHint: false)],
            NoticeType::TrafficReminder => [$service, fn() => $notifier->trafficReminder($service)],
            NoticeType::UsageLow => [$service, fn() => $notifier->usageLow($service, '3000', Traffic::GIGABYTE)],
            NoticeType::UsageOff => [$service, fn() => $notifier->usageOff($service)],
            NoticeType::UsageOn => [$service, fn() => $notifier->usageOn($service)],
            NoticeType::UsageDeleted => [null, fn() => $notifier->usageDeleted($service, 7)],
            NoticeType::AutoRenewed => [$renewal, fn() => $notifier->autoRenewed($renewal)],
            NoticeType::AutoRenewShort => [$service, fn() => $notifier->autoRenewShort($service, '120000.00')],
            NoticeType::RenewalFailed => [$renewal, fn() => $notifier->renewalFailed($renewal)],
            NoticeType::ReferralJoined => [null, fn() => $notifier->referralJoined($this->ali, $friend)],
            NoticeType::ReferralCommission => [null, fn() => $notifier->commissionSettled($this->commission($friend)->payment)],
            NoticeType::ReferralCommissionTakenBack => [null, fn() => $notifier->commissionTakenBack($this->commission($friend))],
            NoticeType::ReferralStartGift => [null, fn() => $notifier->referralStartGift($this->ali, '10000.00', $friend)],
            NoticeType::ReferralReward => [null, fn() => $notifier->referralRewarded($this->ali, PremiumText::plan($this->plan), 2)],
            NoticeType::AgencyApproved => [null, fn() => $notifier->agencyApproved($this->asAgent())],
            NoticeType::AgencyRejected => [null, fn() => $notifier->agencyRejected($this->ali, null)],
            NoticeType::AgencyChanged => [null, fn() => $notifier->agencyChanged($this->asAgent())],
            NoticeType::AgencyRevoked => [null, fn() => $notifier->agencyRevoked($this->ali, null)],
            NoticeType::AgencyTrafficShort => [null, fn() => $notifier->agencyTrafficShort($this->orderOfTheirBot())],
            NoticeType::AgencyExpiring => [null, fn() => $notifier->agencyExpiring($this->ali, now()->addDays(3))],
            NoticeType::AgencyMinimumShort => [null, fn() => $notifier->agencyMinimumShort($this->ali, JalaliMonth::now(), '100000.00', '500000.00', 5)],
            NoticeType::AgencySuspended => [null, fn() => $notifier->agencySuspended($this->ali, SellingSuspension::Minimum, null)],
            NoticeType::AgencyResumed => [null, fn() => $notifier->agencyResumed($this->ali)],
            NoticeType::AgencyRenewed => [null, fn() => $notifier->agencyRenewed($this->ali, now()->addDays(30))],
            NoticeType::AgencyRenewalRejected => [null, fn() => $notifier->agencyRenewalRejected($this->ali, null)],
            NoticeType::TwoFactorDisabled => [null, fn() => $notifier->twoFactorDisabled($this->ali)],
            NoticeType::TwoFactorEnabled => [null, fn() => $notifier->twoFactorEnabled($this->ali)],
            NoticeType::WayInAdded => [null, fn() => $notifier->wayInAdded($this->ali, 'ایمیل')],
            NoticeType::WayInRemoved => [null, fn() => $notifier->wayInRemoved($this->ali, 'ایمیل')],
            NoticeType::PasswordChanged => [null, fn() => $notifier->passwordChanged($this->ali)],
            NoticeType::AccountMerged => [null, fn() => $notifier->accountMerged($this->ali)],
            NoticeType::SecondStepLocked => [null, fn() => $notifier->secondStepLocked($this->ali)],
            NoticeType::EmailCodesFailed => [null, fn() => $notifier->emailCodesFailed($this->ali)],
            NoticeType::TicketAnswered => [$ticket, fn() => $notifier->ticketAnswered($ticket, $ticket->messages()->firstOrFail())],
            NoticeType::TicketClosed => [$ticket, fn() => $notifier->ticketClosed($ticket)],
            NoticeType::LoyaltyTierUp => [null, fn() => $notifier->loyaltyTierUp($this->ali, $this->loyaltyTier())],
            NoticeType::CashbackEarned => [$order, fn() => $notifier->cashbackEarned(Cashback::query()->create(['order_id' => $order->id, 'user_id' => $this->ali->id, 'percent' => 10, 'amount' => '12000.00']), $order)],
            NoticeType::PurchaseGifts => [$order, fn() => $notifier->purchaseGifts($order, [$this->orderGiftRow($order, $this->giftOfferRow(items: [['kind' => GiftKind::Wallet, 'amount' => '20000.00']])->items->firstOrFail())])],
            NoticeType::LotteryWon => [null, fn() => $notifier->lotteryWon($this->ali, Reward::wallet('50000.00'))],
            NoticeType::WheelWon => [null, fn() => $notifier->wheelPrizeGiven($this->ali, '۵۰ هزار تومان', new Given(Reward::wallet('50000.00')))],
            NoticeType::PrizeNotAdded => [null, fn() => $notifier->wheelPrizeNotAdded($this->ali, '۵ گیگ', refunded: true)],
            NoticeType::SupportMessage => [null, fn() => $notifier->supportMessage($this->ali, 'سلام')],
        };
        $tell();

        return $about;
    }

    /** `$from` sends `$to` money from the website, so both are told in their chats. */
    private function sent(User $from, User $to): void
    {
        $this->walletTransfersOn();
        $this->service(WalletTransfers::class)->transfer($this->wallet($from, '50000'), $to, '20000', 'send-1');
    }

    /** What a payment of `$friend`'s earned Ali, not told yet. */
    private function commission(User $friend): ReferralCommission
    {
        $payment = $this->cardPayment($this->topUpOrder($friend, '100000'), $this->cardMethod());

        return ReferralCommission::query()->create(['payment_id' => $payment->id, 'referrer_id' => $this->ali->id, 'rate' => 10, 'commission' => '10000.00']);
    }

    private function asAgent(): User
    {
        $this->ali->forceFill(['agency_level_id' => $this->agencyLevel()->id])->save();

        return $this->ali->refresh();
    }

    /** An order of a customer of Ali's own bot. */
    private function orderOfTheirBot(): Order
    {
        $this->agencyProgram();
        $this->service(AgencyActions::class)->approve($this->agencyRequest($this->ali), $this->panelActor(), $this->agencyLevel(), null);

        return CurrentBot::run($this->agentBot($this->ali->refresh(), traffic: 1), fn(): Order => $this->purchaseOrder($this->customer(['telegram_id' => 7_000_010]), $this->plan(['traffic_gb' => 30], $this->server), $this->server));
    }

    public function testEveryNoticeOfAPaymentIsKeptWithItsOrder(): void
    {
        $payments = $this->service(PaymentActions::class);
        $card = $this->cardMethod();

        $approved = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $card));
        $payments->approve($approved, $this->panelActor());
        $this->assertKept($this->ali, NoticeType::PaymentSettled, $approved->order);
        self::assertStringContainsString('<code>ali_1</code>', $this->latest($this->ali)->text, 'the service delivered, as the bot words it');

        $rejected = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000'), $card));
        $payments->reject($rejected, $this->panelActor(), 'مبلغ نمی‌خواند');
        $this->assertKept($this->ali, NoticeType::PaymentRejected, $rejected->order);

        $reminded = $this->cardPayment($rejected->order, $card);
        self::assertSame(Delivery::Told, $payments->remind($reminded));
        $this->assertKept($this->ali, NoticeType::PaymentReminder, $reminded->order);

        $cancelled = $this->cardPayment($this->topUpOrder($this->ali, '70000'), $card);
        $payments->cancel($cancelled, $this->panelActor(), null);
        $this->assertKept($this->ali, NoticeType::OrderCancelled, $cancelled->order);

        $payments->refund($approved->refresh(), $this->panelActor(), 'درخواست مشتری');
        $this->assertKept($this->ali, NoticeType::PaymentRefunded, $approved->order);

        $topUp = $this->paidByCard($this->topUpOrder($this->ali, '250000'));
        $payments->refund($topUp, $this->panelActor(), null);
        $this->assertKept($this->ali, NoticeType::TopUpRefunded, $topUp->order);

        self::assertSame(6, Notification::query()->where('user_id', $this->ali->id)->count(), 'one a notice');
    }

    public function testAServiceDeliveredAsItsQrCardIsKeptAsItsCaption(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('The QR card needs GD.');
        }
        $this->service(Settings::class)->set('bot.qr_enabled', true);
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->cardMethod()));
        $this->telegram()->reset();

        $this->service(PaymentActions::class)->approve($payment, $this->panelActor());

        self::assertSame(['sendPhoto'], $this->telegram()->calls(), 'the QR card');
        $this->assertKept($this->ali, NoticeType::PaymentSettled, $payment->order);
    }

    public function testEveryNoticeOfAServiceIsKeptWithTheServiceAndOneDeletedWithNothing(): void
    {
        $subscriptions = $this->service(SubscriptionActions::class);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));

        $subscriptions->disable($service, $this->panelActor(), 'استفاده خارج از قوانین');
        $this->assertKept($this->ali, NoticeType::ServiceDisabled, $service);

        $subscriptions->enable($service->refresh(), $this->panelActor());
        $this->assertKept($this->ali, NoticeType::ServiceEnabled, $service);

        $subscriptions->extend($service->refresh(), $this->panelActor(), ['days' => 3, 'traffic_gb' => 5, 'note' => 'جبران قطعی']);
        $this->assertKept($this->ali, NoticeType::ServiceGranted, $service);

        $target = $this->fakeServer('هلند');
        $this->inbound($target, '7');
        $subscriptions->move($service->refresh(), $this->panelActor(), $target->id, false);
        $this->assertKept($this->ali, NoticeType::ServiceMoved, $service);

        $subscriptions->delete($service->refresh(), $this->panelActor(), 'درخواست خود مشتری', false);
        $this->assertKept($this->ali, NoticeType::ServiceDeleted, null);
    }

    public function testTheRemindersAreKeptWithTheirService(): void
    {
        $this->botSettings('reminders', ['expiry_reminder' => true, 'expiry_reminder_days' => 3, 'traffic_reminder' => true, 'traffic_reminder_percent' => 80]);
        $ending = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['expires_at' => now()->addDay()]);
        $low = $this->subscription($this->ali, $this->plan, $this->server, 'ali_2', ['download_bytes' => 25 * Traffic::GIGABYTE]);

        $this->service(SendRemindersTask::class)->run();

        $kept = Notification::query()->where('user_id', $this->ali->id)->orderBy('id')->get();
        self::assertSame([
            [NoticeType::ExpiryReminder, NoticeSubject::Subscription, $ending->id],
            [NoticeType::TrafficReminder, NoticeSubject::Subscription, $low->id],
        ], $kept->map(static fn(Notification $notice): array => [$notice->type, $notice->subject_type, $notice->subject_id])->all());
        self::assertSame($this->telegram()->sentTo(self::TELEGRAM_ID), $kept->pluck('text')->all(), 'in the words the bot wrote them');
    }

    public function testTheAutomaticRenewalsNoticesAreKept(): void
    {
        $renewing = $this->due('ali_1');
        $this->wallet($this->ali, '50000');
        $this->service(AutoRenewTask::class)->run();
        $this->assertKept($this->ali, NoticeType::AutoRenewShort, $renewing);

        $this->wallet($this->ali, '300000');
        $this->service(AutoRenewTask::class)->run();
        $this->assertKept($this->ali, NoticeType::AutoRenewed, Order::query()->sole());

        $failing = $this->due('ali_2');
        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        $this->service(AutoRenewTask::class)->run();
        $this->assertKept($this->ali, NoticeType::RenewalFailed, Order::query()->where('subscription_id', $failing->id)->sole());
    }

    public function testAReferrersNoticesAreAboutNothingOfTheirOwn(): void
    {
        $this->referralProgram();
        $code = $this->service(ReferralService::class)->codeFor($this->ali);

        $friend = $this->service(Customers::class)->byTelegram(7_000_001, ['username' => 'reza', 'first_name' => 'Reza', 'last_name' => null], $code);
        $this->assertKept($this->ali, NoticeType::ReferralJoined, null);

        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($friend, $this->plan, $this->server), $this->cardMethod()));
        $this->service(PaymentActions::class)->approve($payment, $this->panelActor());
        $this->assertKept($this->ali, NoticeType::ReferralCommission, null);
        self::assertSame([NoticeType::PaymentSettled, NoticeSubject::Order], [$this->latest($friend)->type, $this->latest($friend)->subject_type], 'the friend hears of their own payment');
    }

    public function testTheAgencysNoticesAreKeptAndAnAgentHearsOfTheirBotsOrderAboutNothingOfTheirOwn(): void
    {
        $this->agencyProgram();
        $gold = $this->agencyLevel();
        $actions = $this->service(AgencyActions::class);

        $actions->reject($this->agencyRequest($this->ali), $this->panelActor(), 'فعلا نه');
        $this->assertKept($this->ali, NoticeType::AgencyRejected, null);

        $actions->approve($this->agencyRequest($this->ali), $this->panelActor(), $gold, null);
        $agent = $this->ali->refresh();
        $this->assertKept($agent, NoticeType::AgencyApproved, null);

        self::assertSame(Delivery::Told, $actions->change($agent, ['level_id' => $this->agencyLevel(['name' => 'نقره‌ای'])->id, 'credit_limit' => '50000']));
        $this->assertKept($agent, NoticeType::AgencyChanged, null);

        // Their bot cannot deliver its customer's renewal: the agent hears it in the main bot.
        $bot = $this->agentBot($agent, traffic: 10);
        $order = CurrentBot::run($bot, function (): Order {
            $this->withoutQr();
            $plan = $this->plan(['traffic_gb' => 30], $this->server);
            $subscription = $this->subscription($this->customer(['telegram_id' => 7_000_002]), $plan, $this->server, 'mina_1');
            $order = $this->service(OrderService::class)->createRenewal($this->wallet($subscription->user, $plan->price), $subscription, $plan);
            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

            return $order->refresh();
        });
        self::assertSame(OrderStatus::Failed, $order->status);
        $this->assertKept($agent, NoticeType::AgencyTrafficShort, null);
        self::assertSame(CurrentBot::main()->id, $this->latest($agent)->bot_id, "in the main bot's shop, the agent's own");

        $actions->revoke($agent->refresh(), 'همکاری تمام شد');
        $this->assertKept($agent, NoticeType::AgencyRevoked, null);
    }

    public function testACustomerWithoutTelegramIsToldByEmailInTheBotsWordsAndThePanelSaysSo(): void
    {
        $mail = $this->mail();
        $sara = $this->webCustomer();
        $payment = $this->cardPayment($this->topUpOrder($sara, '50000.00'), $this->cardMethod());
        $this->loginAsAdmin();

        $reminder = $this->postJson("/api/admin/payments/{$payment->id}/remind");

        self::assertSame('emailed', $this->decode($reminder)['delivery'], 'the panel says it went by email');
        self::assertSame([], $this->telegram()->calls(), 'Telegram is not asked');
        $notice = $this->latest($sara);
        self::assertSame([NoticeType::PaymentReminder, NoticeSubject::Order, $payment->order_id], [$notice->type, $notice->subject_type, $notice->subject_id]);
        self::assertSame(self::text(BotText::PaymentReminder, ['order' => (string) $payment->order_id, 'amount' => Money::format('50000.00')]), $notice->text, "the bot's words, as the bot would have sent them");

        $email = $mail->to(self::WEB_EMAIL)[0] ?? self::fail('No email went to her.');
        self::assertCount(1, $mail->sent());
        self::assertSame(NoticeType::PaymentReminder->subject(), $email->getSubject());
        self::assertStringContainsString(WebText::html($notice->text), (string) $email->getHtmlBody(), 'the notice, as safe HTML');
        self::assertStringContainsString(WebText::plain($notice->text), (string) $email->getTextBody(), 'and as plain text beside it');
        self::assertStringContainsString('<h1 style="margin:0 0 16px;font-size:18px;line-height:1.6;">' . NoticeType::PaymentReminder->subject() . '</h1>', (string) $email->getHtmlBody(), "in the look of the shop's every email");
    }

    public function testAServiceHandedOverAsConfigsIsKeptAndEmailedWithItsConfigs(): void
    {
        $mail = $this->mail();
        $sara = $this->webCustomer();
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $config = 'vless://8f1c2a7e-4b3d-4e6f-9a10-2c5d7e9f1b3a@de.example.com:443?type=tcp&security=none#DE-1';
        $service = $this->subscription($sara, $this->plan, $this->server, 'sara_1', ['subscription_url' => null, 'configs' => [$config]]);

        $this->service(CustomerNotifier::class)->serviceMoved($service);

        self::assertSame([], $this->telegram()->calls(), 'no Telegram account');
        $notice = $this->latest($sara);
        self::assertStringContainsString('<code>' . htmlspecialchars($config) . '</code>', $notice->text, 'the configs, as the bot words them');
        $email = $this->emailOf($mail, $sara);
        self::assertStringContainsString(WebText::html($notice->text), (string) $email->getHtmlBody());
        self::assertStringContainsString($config, (string) $email->getTextBody(), 'the config whole, to copy from the email');
    }

    public function testANoticeEmailedCarriesItsFormattingSafelyAndTheShopsName(): void
    {
        $sara = $this->webCustomer();
        $this->twoFactorOn($this->website(), $sara);
        $mail = $this->mail();

        $this->service(TwoFactor::class)->turnOff($sara->refresh(), $this->panelActor());

        $email = $this->emailOf($mail, $sara);
        self::assertSame(NoticeType::TwoFactorDisabled->subject(), $email->getSubject());
        self::assertSame($this->service(Bots::class)->name(CurrentBot::main()), $email->getFrom()[0]->getName(), 'from the shop');
        self::assertStringContainsString('پشتیبانی ورود دو مرحله‌ای حساب شما در وب‌سایت را خاموش کرد.<br><br>', (string) $email->getHtmlBody(), 'its lines, as the bot breaks them');
        $this->assertKept($sara, NoticeType::TwoFactorDisabled, null);
    }

    public function testWithNeitherDoorOpenTheNoticeIsStillKeptForTheWebsite(): void
    {
        $sara = $this->webCustomer();
        $payment = $this->cardPayment($this->topUpOrder($sara, '50000.00'), $this->cardMethod());
        $payments = $this->service(PaymentActions::class);

        self::assertSame(Delivery::NoTelegram, $payments->remind($payment), "the shop's email is not set up");
        $mail = $this->mail();
        $sara->forceFill(['email' => null, 'password_hash' => null, 'google_sub' => 'sara-google'])->save();
        self::assertSame(Delivery::NoTelegram, $payments->remind($payment->refresh()), 'nor has she an address: a Google account signs her in');

        self::assertSame([], $this->telegram()->calls());
        self::assertSame([], $mail->sent());
        self::assertSame([NoticeType::PaymentReminder, NoticeType::PaymentReminder], Notification::query()->where('user_id', $sara->id)->pluck('type')->all(), 'both kept, nobody told');
    }

    public function testACustomerWithTelegramGetsNoEmail(): void
    {
        $mail = $this->mail();
        $this->ali->forceFill(['email' => 'ali@example.com'])->save();

        $this->service(CustomerNotifier::class)->serviceEnabled($this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1')));

        self::assertSame(['sendMessage'], $this->telegram()->calls());
        self::assertSame([], $mail->sent(), 'Telegram is their door');
        $this->assertKept($this->ali, NoticeType::ServiceEnabled, Subscription::query()->sole());
    }

    public function testACustomerWhoTurnedTheBotAwayIsToldByEmail(): void
    {
        $mail = $this->mail();
        $this->ali->forceFill(['email' => 'ali@example.com'])->save();
        $payment = $this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->cardMethod());
        $payments = $this->service(PaymentActions::class);

        // Learned as it is sent: Telegram says they blocked the bot — their email is the door left.
        $this->telegram()->fail(403, 'Forbidden: bot was blocked by the user');
        self::assertSame(Delivery::Emailed, $payments->remind($payment));
        self::assertTrue($this->ali->refresh()->bot_blocked);
        self::assertSame([NoticeType::PaymentReminder->subject()], array_map(static fn(Email $email): string => (string) $email->getSubject(), $mail->to('ali@example.com')));

        // Known before: Telegram is not asked, the email goes.
        $this->telegram()->reset();
        self::assertSame(Delivery::Emailed, $payments->remind($payment->refresh()));
        self::assertSame([], $this->telegram()->calls());
        self::assertCount(2, $mail->to('ali@example.com'));

        // Without an address no door is open: turned away, as before — and kept for the website all the same.
        $this->ali->forceFill(['email' => null])->save();
        self::assertSame(Delivery::TurnedAway, $payments->remind($payment->refresh()));
        self::assertCount(3, Notification::query()->where(['user_id' => $this->ali->id, 'type' => NoticeType::PaymentReminder->value])->get());
    }

    public function testItsCustomersRowIsTakenBeforeTheNoticeIsWritten(): void
    {
        $outside = $this->db()->transactionLevel();
        $asked = [];
        $this->db()->beforeExecuting(function (string $query) use (&$asked): void {
            $asked[] = [$query, $this->db()->transactionLevel()];
        });

        $this->service(Notices::class)->deliver($this->ali, NoticeType::UsageOff, 'خاموش شد.', null, static fn(): null => null);

        $written = array_key_first(array_filter($asked, static fn(array $one): bool => str_starts_with($one[0], 'insert into ' . self::sqlTable('notifications'))));
        self::assertGreaterThan(0, $written);
        self::assertStringContainsString('from ' . self::sqlTable('users'), $asked[$written - 1][0], 'the meter\'s order: the customer, then the shop');
        self::assertSame([$outside + 1, $outside + 1], [$asked[$written - 1][1], $asked[$written][1]], 'in one transaction');
    }

    public function testAMailServerThatRefusesLosesTheEmailButNotTheNotice(): void
    {
        $logs = $this->logs();
        $this->mail()->failing('Connection refused');
        $sara = $this->webCustomer();

        $delivery = $this->service(PaymentActions::class)->remind($this->cardPayment($this->topUpOrder($sara, '50000.00'), $this->cardMethod()));

        self::assertSame(Delivery::Unreachable, $delivery);
        self::assertTrue($logs->hasWarningThatContains('did not go'), 'the Mailer says why');
        self::assertSame(NoticeType::PaymentReminder, $this->latest($sara)->type, 'kept for her website all the same');
    }

    public function testTheHousekeepingForgetsWhatIsHalfAYearOld(): void
    {
        $customer = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $notifier = $this->service(CustomerNotifier::class);
        Carbon::setTestNow('2026-03-01 12:00:00');
        $notifier->serviceEnabled($customer);
        Carbon::setTestNow('2026-05-01 12:00:00');
        $notifier->serviceEnabled($customer);
        $theirs = CurrentBot::run($this->agentBot(), function (): Subscription {
            Carbon::setTestNow('2026-03-01 12:00:00');

            return $this->subscription($this->customer(), $this->plan(['traffic_gb' => 10], $this->server), $this->server, 'reza_1');
        });
        $notifier->serviceEnabled($theirs);

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->service(PruneAccountsTask::class)->run();

        $left = CurrentBot::everywhere(static fn() => Notification::query()->pluck('created_at')->map(static fn(Carbon $at): string => $at->format('Y-m-d'))->all());
        self::assertSame(['2026-05-01'], $left, "every shop's notices older than " . ScheduleSettings::NOTICE_DAYS . ' days gone, by default');
    }

    public function testTheHousekeepingKeepsNoticesAsLongAsTheOwnerSays(): void
    {
        $customer = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $this->service(Settings::class)->set('schedule.notices_keep_days', 30, Bot::MAIN);
        Carbon::setTestNow('2026-09-01 12:00:00');
        $this->service(CustomerNotifier::class)->serviceEnabled($customer);
        Carbon::setTestNow('2026-09-25 12:00:00');
        $this->service(CustomerNotifier::class)->serviceEnabled($customer);

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->service(PruneAccountsTask::class)->run();

        self::assertSame(['2026-09-25'], Notification::query()->pluck('created_at')->map(static fn(Carbon $at): string => $at->format('Y-m-d'))->all(), 'older than the owner\'s thirty days: gone');
    }

    public function testSupportsAnswerToATicketAndItsClosingAreKeptWithTheTicket(): void
    {
        $tickets = $this->service(Tickets::class);
        $ticket = $this->ticket($this->ali, 'قطعی اتصال');

        $tickets->answer($ticket, $this->panelActor(), ['body' => 'مشکل برطرف شد.'], null);
        $this->assertKept($this->ali, NoticeType::TicketAnswered, $ticket);
        self::assertSame(self::text(BotText::TicketAnswered, ['ticket' => (string) $ticket->id, 'subject' => 'قطعی اتصال', 'answer' => 'مشکل برطرف شد.', 'picture' => '']), $this->latest($this->ali)->text);

        $tickets->close($ticket->refresh(), $this->panelActor());
        $this->assertKept($this->ali, NoticeType::TicketClosed, $ticket);
    }

    public function testACustomerWithoutTelegramHearsOfTheirTicketByEmailSupportsWordsAsTyped(): void
    {
        $mail = $this->mail();
        $sara = $this->webCustomer();
        $ticket = $this->ticket($sara, 'قطعی اتصال');

        $this->service(Tickets::class)->answer($ticket, $this->panelActor(), ['body' => "سلام\n<b>مشکل</b> برطرف شد."], null);

        $email = $this->emailOf($mail, $sara);
        self::assertSame(NoticeType::TicketAnswered->subject(), $email->getSubject());
        self::assertStringContainsString('&lt;b&gt;مشکل&lt;/b&gt; برطرف شد.', (string) $email->getHtmlBody(), "support's words as they typed them, never markup");
        $this->assertKept($sara, NoticeType::TicketAnswered, $ticket);
        self::assertSame([], $this->telegram()->calls());
    }

    public function testALongAnswerIsCutToWhatAMessageHolds(): void
    {
        $ticket = $this->ticket($this->ali);

        $this->service(Tickets::class)->answer($ticket, $this->panelActor(), ['body' => str_repeat('ب', Tickets::BODY_MAX)], null);

        $text = $this->latest($this->ali)->text;
        self::assertLessThanOrEqual(Limits::MESSAGE, TelegramHtml::visibleLength($text));
        self::assertStringEndsWith('ب…', $text, 'the whole is on their website');
        self::assertSame([$text], $this->telegram()->sentTo(self::TELEGRAM_ID));
    }

    /**
     * The customer's latest notice is `$type`, about `$subject`, in the very words the bot last sent them (when it did).
     */
    private function assertKept(User $customer, NoticeType $type, Order|Subscription|Ticket|null $subject): void
    {
        $notice = $this->latest($customer);
        self::assertSame([$type, match (true) {
            $subject instanceof Order => NoticeSubject::Order,
            $subject instanceof Subscription => NoticeSubject::Subscription,
            $subject instanceof Ticket => NoticeSubject::Ticket,
            default => null,
        }, $subject?->id], [$notice->type, $notice->subject_type, $notice->subject_id], $type->value);

        if ($customer->telegram_id !== null) {
            $said = $this->telegram()->sentTo((int) $customer->telegram_id);
            self::assertSame(end($said), $notice->text, "{$type->value}: the words the bot wrote them");
        }
    }

    private function latest(User $customer): Notification
    {
        return Notification::query()->where('user_id', $customer->id)->latest('id')->firstOrFail();
    }

    /** The one email that went to the customer's address. */
    private function emailOf(RecordingMailTransport $mail, User $customer): Email
    {
        $emails = $mail->to((string) $customer->email);
        self::assertCount(1, $emails);

        return $emails[0];
    }

    /** A service of Ali's within the automatic renewal's days, its switch on, mirrored on the panel. */
    private function due(string $name): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name, ['auto_renew' => true, 'expires_at' => now()->addDay()]));
    }
}
