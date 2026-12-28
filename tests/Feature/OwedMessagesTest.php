<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Tasks\ResumeDeliveriesTask;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Telegram\Handlers\AgencyHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Handlers\TestAccountHandler;
use App\Modules\Telegram\Handlers\TicketHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Notifications\OwedMessage;
use App\Modules\Telegram\Notifications\OwedMessages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Session\ChatSession;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;
use Tests\Support\Deadlocks;
use Tests\Support\FakeTelegram;

/**
 * Paid and delivered never reads as a failure (Notifications\OwedMessages): when Telegram does not take the message of
 * what was done, the customer is not told to try again — they would pay twice —, and the message goes once Telegram takes
 * it, or once they write to the bot they had blocked; exactly once.
 */
final class OwedMessagesTest extends BotTestCase
{
    use Deadlocks;
    use MeteredServices;

    private User $ali;
    private Server $server;
    private Plan $plan;
    private PaymentMethod $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->wallet = $this->walletMethod();
        $this->ali = $this->wallet($this->customer(), '500000');
    }

    /** @return iterable<string, array{\Closure(self): string, string}> What is tapped, and what its message says once it comes */
    public static function purchases(): iterable
    {
        yield 'a purchase' => [static fn(self $t): string => $t->buying(), 'نام کاربری سرویس'];
        yield 'a renewal' => [static function (self $t): string {
            $service = $t->mirrored($t->subscription($t->ali, $t->plan, $t->server, 'ali_1', ['expires_at' => now()->addDay()]));
            $t->send($t->tap(RenewalHandler::checkoutCallback($service->id)));

            return array_values(array_filter($t->offered(), static fn(string $data): bool => str_starts_with($data, RenewalHandler::PREFIX)))[0];
        }, 'تمدید'];
    }

    /** The checkout of the plan opened; what pays for it from the wallet. */
    private function buying(): string
    {
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));

        return $this->payButton($this->plan, $this->server, $this->wallet);
    }

    /** @param \Closure(self): string $buying */
    #[DataProvider('purchases')]
    public function testOnePaidWhileTelegramAsksForPatienceIsSentOnceItAllows(\Closure $buying, string $says): void
    {
        $pay = $buying($this);
        $orders = Order::query()->count();
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));

        $this->send($this->tap($pay));
        self::assertSame($orders + 1, Order::query()->count());
        self::assertSame(self::text(BotText::MessageComing), $this->popup(), 'done, and its message on the way: never «try again»');
        $balance = $this->ali->refresh()->balance();

        $this->taking();
        $this->minute(30);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'Telegram asked for 40 seconds');
        $this->minute(30);
        self::assertCount(1, $sent = $this->telegram()->sentTo(self::CHAT));
        self::assertStringContainsString($says, $sent[0]);
        $this->minute(60);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'once');
        self::assertSame([$balance, $orders + 1], [$this->ali->refresh()->balance(), Order::query()->count()], 'paid once');
        self::assertArrayNotHasKey(ChatSession::OWED, TelegramSession::of(self::CHAT)->data ?? []);
    }

    /** @param \Closure(self): string $buying */
    #[DataProvider('purchases')]
    public function testOnePaidByACustomerWhoBlockedTheBotIsSentWithTheirNextMessage(\Closure $buying, string $says): void
    {
        $pay = $buying($this);
        $this->refusing(static fn(): Response => FakeTelegram::error(403, 'Forbidden: bot was blocked by the user'));

        $this->send($this->tap($pay));
        self::assertNotSame(self::text(BotText::Error), $this->popup());
        self::assertTrue($this->ali->refresh()->bot_blocked);

        $this->taking();
        $this->minute(120);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'nobody writes to one who turned the bot away');

        $this->send($this->message('/start'));
        self::assertCount(1, array_filter($this->telegram()->sentTo(self::CHAT), static fn(string $said): bool => str_contains($said, $says)), 'after the answer to what they wrote');
        $this->send($this->message('/start'));
        self::assertSame([], array_filter($this->telegram()->sentTo(self::CHAT), static fn(string $said): bool => str_contains($said, $says)), 'once');
    }

    public function testAMessageTelegramRefusesIsFollowedByAShortOneSayingWhereTheServiceIs(): void
    {
        $pay = $this->buying();
        $first = true;
        $this->refusing(static function () use (&$first): ?Response {
            [$refused, $first] = [$first, false];

            return $refused ? FakeTelegram::error(400, 'Bad Request: message is too long') : null;
        });

        $this->send($this->tap($pay));

        self::assertSame(self::text(BotText::DeliveryUnsent), $this->lastSaid());
        self::assertNull($this->popup());
        $this->taking();
        $this->minute(120);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'it would be refused again');
    }

    /** What support decides reaches them the same way: a receipt approved while Telegram takes nothing. */
    public function testAReceiptApprovedWhileTelegramTakesNothingIsToldOnceItDoes(): void
    {
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->cardMethod()));
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->service(PaymentActions::class)->approve($payment, $this->panelActor());
        self::assertSame(1, Subscription::query()->count());

        $this->taking();
        $this->minute(61);
        self::assertCount(1, $this->telegram()->sentTo(self::CHAT));
        $this->minute(61);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT));
    }

    public function testATestAccountAndASpinTelegramDidNotTakeComeLater(): void
    {
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false, 'test_cleanup' => true, 'test_cleanup_hours' => 24, 'test_unused_days' => 7]);
        $test = $this->sellingServer('تست', ['test_enabled' => true, 'test_traffic_bytes' => 500 * Traffic::MEGABYTE, 'test_duration_hours' => 24]);
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->tap(TestAccountHandler::PREFIX . $test->id));
        self::assertSame(self::text(BotText::MessageComing), $this->popup());

        $this->taking();
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize('پوچ', ['kind' => RewardKind::Nothing, 'amount' => null]);
        $this->send($this->tap(MainMenu::WHEEL));
        $spin = $this->carrying('wheel:spin');
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->tap($spin));
        self::assertSame([1, self::text(BotText::MessageComing)], [WheelSpin::query()->count(), $this->popup()]);

        $this->taking();
        $this->minute(61);
        self::assertCount(2, $this->telegram()->sentTo(self::CHAT), 'the test and the spin, each once');
    }

    /** A ticket opened, and a message added to it: written once, the customer told once Telegram allows, the chat still on it. */
    public function testATicketTelegramDidNotTakeTheAnswerOfIsWrittenOnceAndToldLater(): void
    {
        $this->send($this->tap(TicketHandler::START));
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->message("قطعی اتصال\nاز دیشب وصل نمی‌شود."));
        $ticket = Ticket::query()->sole();
        $this->send($this->message('مودم را هم خاموش کردم.'));
        self::assertSame([1, 2], [Ticket::query()->count(), TicketMessage::query()->count()], 'the next joins the ticket, opens no other');

        $this->taking();
        $this->minute(61);
        self::assertSame([
            self::text(BotText::TicketOpened, ['ticket' => (string) $ticket->id, 'subject' => $ticket->subject]),
            self::text(BotText::TicketMessageSent, ['ticket' => (string) $ticket->id]),
        ], $this->telegram()->sentTo(self::CHAT));
        $this->minute(61);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'once');
    }

    public function testAnAgencyRequestTelegramDidNotTakeTheAnswerOfIsToldLater(): void
    {
        $this->agencyProgram();
        $this->agencyLevel();
        $this->send($this->tap('agency:apply'));
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->message('کانالی با ۲ هزار عضو دارم'));
        self::assertSame(1, AgencyRequest::query()->count());

        $this->taking();
        $this->minute(61);
        self::assertSame([self::text(BotText::AgencyRequested)], $this->telegram()->sentTo(self::CHAT));
    }

    public function testAnAgencyRenewalRequestTelegramDidNotTakeTheAnswerOfIsToldLater(): void
    {
        $agent = $this->agent(overrides: ['telegram_id' => 4343]);
        $this->sellingTerms($agent->ownBot ?? self::fail('no bot'), now()->addDays(5));
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->tap(AgencyHandler::RENEW, 4343));
        self::assertSame([1, self::text(BotText::MessageComing)], [AgencyRequest::query()->count(), $this->popup()]);

        $this->taking();
        $this->minute(61);
        self::assertSame([self::text(BotText::AgencyRenewalRequested)], $this->telegram()->sentTo(4343));
    }

    /** A service paid as it is used, deleted by its customer: gone, whatever Telegram takes. */
    public function testAServiceItsCustomerDeletedIsNeverSaidToHaveFailed(): void
    {
        $metered = $this->meteredService($this->ali, $this->usagePlan($this->server), $this->server, 'ali_m');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($metered->id, 'delete')));
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($metered->id, 'delete', 'yes')));
        self::assertNull(Subscription::query()->find($metered->id));
        self::assertSame(self::text(BotText::MessageComing), $this->popup());

        $this->taking();
        $this->minute(61);
        self::assertSame([self::text(BotText::ServiceDeleteDone, ['client' => 'ali_m', 'balance' => Money::format('500000')])], $this->telegram()->sentTo(self::CHAT));
    }

    /** An order refunded, or a service deleted, before its message could go: there is nothing to tell of any more. */
    public function testWhatIsNoLongerThereIsNotToldOf(): void
    {
        $pay = $this->buying();
        $this->refusing(static fn(): Response => FakeTelegram::flood(40));
        $this->send($this->tap($pay));
        Subscription::query()->sole()->delete();

        $this->taking();
        $this->minute(61);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT));
    }

    /** A notice put down while an update of the same chat is served is not lost to what that update saves. */
    public function testWhatIsOwedOutlivesAnUpdateServedMeanwhile(): void
    {
        $this->send($this->tap(MainMenu::WALLET));
        $session = new ChatSession(TelegramSession::of(self::CHAT) ?? self::fail('no session'));
        TelegramSession::query()->where('chat_id', self::CHAT)->update(['data' => json_encode([ChatSession::OWED => [['kind' => 'words', 'what' => 'x', 'at' => null, 'since' => 1]]])]);

        $session->enter('topup.amount', ['x' => 1]);
        $session->save();

        $row = TelegramSession::query()->where('chat_id', self::CHAT)->sole();
        self::assertSame(['topup.amount', 1, 'x'], [$row->state, $row->data['x'] ?? null, $row->data[ChatSession::OWED][0]['what'] ?? null]);
    }

    /**
     * What breaks after the service was paid and made: keeping what is owed (two customers' marks at once deadlock on
     * MariaDB), making the message.
     *
     * @return iterable<string, array{\Closure(self): void}>
     */
    public static function brokenAfterTheAct(): iterable
    {
        yield 'the mark that a chat waits' => [static function (self $t): void {
            $t->refusing(static fn(): Response => FakeTelegram::flood(40));
            $t->deadlockOn('insert into ' . self::sqlTable('settings'), 9);
        }];
        yield 'the chat what is owed is kept in' => [static function (self $t): void {
            $t->refusing(static fn(): Response => FakeTelegram::flood(40));
            $t->deadlockOn('update ' . self::sqlTable('telegram_sessions') . ' set "data"', 9);
        }];
        yield 'the message itself' => [static function (self $t): void {
            $first = true;
            $t->refusing(static function () use (&$first): ?Response {
                [$breaks, $first] = [$first, false];

                return $breaks ? throw new \RuntimeException('no picture could be drawn') : null;
            });
        }];
    }

    /** The answer went, then the chat could not be saved: what was done is not said to have failed after all. */
    public function testATicketOpenedIsNotSaidToHaveFailedWhenItsChatCannotBeSaved(): void
    {
        $this->send($this->tap(TicketHandler::START));
        $this->telegram()->reset();
        $failed = $this->deadlockOn('update ' . self::sqlTable('telegram_sessions'), 9);

        $this->send($this->message("قطعی اتصال\nاز دیشب وصل نمی‌شود."));

        self::assertSame(1, Ticket::query()->count());
        self::assertGreaterThan(0, $failed());
        self::assertSame(self::text(BotText::DoneUnsent), $this->lastSaid());
    }

    /** @param \Closure(self): void $break */
    #[DataProvider('brokenAfterTheAct')]
    public function testWhateverBreaksAfterTheServiceWasMadeTheCustomerReadsThatItIsDone(\Closure $break): void
    {
        $pay = $this->buying();
        $this->telegram()->reset();
        $break($this);

        $this->send($this->tap($pay));

        self::assertSame([1, 1], [Order::query()->where('status', OrderStatus::Fulfilled->value)->count(), Subscription::query()->count()]);
        $read = array_filter([(string) $this->popup(), ...$this->telegram()->sentTo(self::CHAT)]);
        self::assertNotContains(self::text(BotText::Crossed), $read);
        self::assertNotContains(self::text(BotText::Error), $read);
        self::assertStringContainsString(self::text(BotText::DeliveryUnsent), implode("\n", $read));
    }

    /** A paid order whose delivery broke on the shop's own fault: support has it, and nobody is told to pay again. */
    public function testAPaidOrderWhoseDeliveryBrokeIsSaidToBeWithSupport(): void
    {
        $pay = $this->buying();
        FakeProvider::$onCall = static fn(): never => throw new \RuntimeException('a bug');

        $this->send($this->tap($pay));

        self::assertSame(OrderStatus::Failed, Order::query()->sole()->status);
        self::assertSame(self::text(BotText::PayProvisionFailed), $this->lastSaid());
        self::assertNull($this->popup());
    }

    /** One chat that breaks holds up no other, and is taken up again by the next run. */
    public function testAChatThatBreaksIsTakenUpByTheNextRun(): void
    {
        $sara = $this->customer(['telegram_id' => 5252]);
        foreach ([$this->ali, $sara] as $customer) {
            $this->service(OwedMessages::class)->owe($customer, OwedMessage::words('انجام شد'));
        }
        $this->taking();
        $this->deadlockOn('update ' . self::sqlTable('telegram_sessions') . ' set "data"');

        $this->minute(61);
        self::assertSame([[], ['انجام شد']], [$this->telegram()->sentTo(self::CHAT), $this->telegram()->sentTo(5252)]);
        $this->minute(60);
        self::assertSame([['انجام شد'], []], [$this->telegram()->sentTo(self::CHAT), $this->telegram()->sentTo(5252)]);
    }

    /** The words of a delivery go, Telegram then takes nothing: the files are given up on, and said to be there once it does. */
    public function testConfigFilesLostToAnOutageAreToldOfOnceTelegramAnswersAgain(): void
    {
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $secret = 'bm90LWEtcmVhbC1rZXk=';
        $files = array_map(static fn(int $n): string => (string) ConfigFile::line("ali_{$n}.conf", "[Interface]\nPrivateKey = {$secret}\n# {$n}"), range(1, 4));
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['subscription_url' => null, 'configs' => $files]);
        $first = true;
        $this->telegram()->on('sendDocument', static function () use (&$first): ?Response {
            [$taken, $first] = [$first, false];

            return $taken ? null : FakeTelegram::error(502, 'Bad Gateway');
        });

        // After «تغییر لینک»: nothing was paid, and the old files are dead.
        $this->service(ServiceCard::class)->deliver(self::CHAT, $service, BotText::LinkRotated);
        self::assertSame(['sendMessage', 'sendDocument', 'sendDocument', 'sendDocument'], $this->telegram()->calls(), 'the first went; the second outage ends it, and nothing is said into it');
        $kept = json_encode(TelegramSession::of(self::CHAT)->data ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringNotContainsString($secret, $kept, 'the words alone are kept');
        self::assertStringNotContainsString('conf://', $kept);

        $this->taking();
        $this->minute(61);
        self::assertSame([self::text(BotText::ConfigsUnavailable)], $this->telegram()->sentTo(self::CHAT), 'where the files are to be had, whatever was handed over');
        $this->minute(60);
        self::assertSame([], $this->telegram()->sentTo(self::CHAT), 'once');
    }

    /** A file refused as it is says so at once, and is owed only when that word found Telegram out of reach. */
    public function testTheWordOfARefusedFileIsOwedWhenItDidNotGoEither(): void
    {
        $this->server->update(['meta' => ['delivery' => 'configs']]);
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['subscription_url' => null, 'configs' => [(string) ConfigFile::line('ali_1.conf', '[Interface]')]]);
        $this->telegram()->on('sendDocument', static fn(): Response => FakeTelegram::error(400, 'Bad Request: file is refused'));

        $this->service(ServiceCard::class)->deliver(self::CHAT, $service, BotText::PaySuccess);
        self::assertSame(self::text(BotText::ConfigsUnavailable), $this->telegram()->sentTo(self::CHAT)[1] ?? null);
        self::assertArrayNotHasKey(ChatSession::OWED, TelegramSession::of(self::CHAT)->data ?? []);

        $said = 0;
        $this->telegram()->on('sendMessage', static function () use (&$said): ?Response {
            return ++$said === 1 ? null : FakeTelegram::error(502, 'Bad Gateway');
        });
        $this->service(ServiceCard::class)->deliver(self::CHAT, $service, BotText::PaySuccess);
        $this->taking();
        $this->minute(61);
        self::assertSame([self::text(BotText::ConfigsUnavailable)], $this->telegram()->sentTo(self::CHAT));
    }

    /** @param \Closure(): ?Response $answer Null: taken */
    private function refusing(\Closure $answer): void
    {
        foreach (['sendMessage', 'sendPhoto', 'editMessageText'] as $method) {
            $this->telegram()->on($method, $answer);
        }
    }

    private function taking(): void
    {
        $this->refusing(static fn(): ?Response => null);
        $this->telegram()->reset();
    }

    /** `$seconds` on, the minute's task runs. */
    private function minute(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
        $this->telegram()->reset();
        $this->service(ResumeDeliveriesTask::class)->run();
    }
}
