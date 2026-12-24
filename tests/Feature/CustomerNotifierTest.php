<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerChats;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * How a notice reaches a customer's chat: composed and sent in the customer's own shop (that bot's wording, from that bot)
 * whoever acted, and kept in that shop; a customer who blocked the bot or whose chat is gone is remembered and not written
 * to again; Telegram out of reach costs one message, and a message Telegram refuses is logged as an error; a bug in the
 * code is never swallowed as a delivery problem.
 */
final class CustomerNotifierTest extends BotTestCase
{
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $server = $this->fakeServer();
        $this->subscription = $this->subscription($this->customer(), $this->plan([], $server), $server, 'ali_1');
    }

    public function testACustomerWhoBlockedTheBotIsRememberedAndNotWrittenToAgain(): void
    {
        $logs = $this->logs();
        $this->telegram()->fail(403, 'Forbidden: bot was blocked by the user');

        $this->notifier()->serviceEnabled($this->subscription);

        self::assertSame(['sendMessage'], $this->calls());
        self::assertTrue($this->subscription->user->refresh()->bot_blocked);
        self::assertTrue($logs->hasInfoThatContains('turned the bot away'));
        self::assertFalse($logs->hasErrorThatContains('Could not tell user'), 'nothing for the shop to fix');

        $this->telegram()->reset();
        $this->notifier()->serviceDisabled($this->subscription->refresh(), 'تست');
        self::assertSame([], $this->calls(), 'not written to again until they write to the bot');
    }

    public function testAChatThatIsGoneCountsAsTurnedAway(): void
    {
        $this->telegram()->fail(400, 'Bad Request: chat not found');

        $this->notifier()->serviceEnabled($this->subscription);

        self::assertTrue($this->subscription->user->refresh()->bot_blocked);
    }

    public function testTelegramOutOfReachCostsTheOneMessageAndARefusedOneIsTheShopsToSee(): void
    {
        $logs = $this->logs();

        $this->telegram()->fail(502, 'Bad Gateway');
        $this->notifier()->serviceEnabled($this->subscription);
        self::assertTrue($logs->hasWarningThatContains('Could not tell user'));

        $this->telegram()->fail(400, 'Bad Request: message is too long');
        $this->notifier()->serviceEnabled($this->subscription);
        self::assertTrue($logs->hasErrorThatContains('Could not tell user'));

        self::assertFalse($this->subscription->user->refresh()->bot_blocked, 'still there to hear the next one');
    }

    public function testAMistakeOfTheCodeIsNotSwallowedAsADeliveryProblem(): void
    {
        $this->expectExceptionObject(new \LogicException('A text was filled wrong.'));

        $this->service(CustomerChats::class)->send($this->subscription->user, static fn(): never => throw new \LogicException('A text was filled wrong.'), 'a test');
    }

    public function testARefundedTopUpSaysTheChargeLeftTheWallet(): void
    {
        $customer = $this->subscription->user;
        $payment = $this->paidByCard($this->topUpOrder($customer, '250000'));
        $this->telegram()->reset();

        $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), 'اشتباه');

        self::assertSame([self::text(BotText::TopupRefunded, [
            'amount' => Money::format('250000'),
            'order' => $payment->order_id,
            'note' => self::text(BotText::AdminNote, ['comment' => 'اشتباه']),
            'balance' => Messages::balance($customer->refresh()->balance()),
        ])], $this->said(), 'not the purchase wording: the charge went out of the wallet again');
    }

    public function testAnAgentsCustomerHearsTheAgentsWordsFromTheAgentsBotWhoeverActsAndTheNoticeIsTheAgentsShops(): void
    {
        $bot = $this->agentBot();
        $server = $this->fakeServer('فرانسه');
        $theirs = CurrentBot::run($bot, function () use ($server): Subscription {
            $this->service(BotTexts::class)->save(BotText::ServiceEnabledBySupport, '✅ <code>%client%</code> دوباره روشن شد؛ خوش برگشتید!');

            return $this->subscription($this->customer(), $this->plan(['traffic_gb' => 10], $server), $server, 'reza_1');
        });

        // Support acts from the owner's panel, in the main bot's shop: each customer hears it from their own bot.
        $this->notifier()->serviceEnabled($theirs);
        $this->notifier()->serviceEnabled($this->subscription);

        self::assertSame([FakeTelegram::AGENT_TOKEN, FakeTelegram::TOKEN], [$this->telegram()->tokenOf(0), $this->telegram()->tokenOf(1)]);
        self::assertSame([
            '✅ <code>reza_1</code> دوباره روشن شد؛ خوش برگشتید!',
            self::text(BotText::ServiceEnabledBySupport, ['client' => 'ali_1']),
        ], $this->said(), "the agent's wording for theirs, the shop's for its own");

        $notice = CurrentBot::run($bot, static fn(): Notification => Notification::query()->sole());
        self::assertSame([$bot->id, $theirs->user_id, NoticeType::ServiceEnabled], [$notice->bot_id, $notice->user_id, $notice->type], "kept in the agent's shop");
        self::assertSame([$this->subscription->user_id], Notification::query()->pluck('user_id')->all(), "the main shop keeps only its own customer's");
    }

    public function testANoticeSaysItsAmountsInTheBotsMessageStyleButAPaymentsSumToPayStaysExact(): void
    {
        $this->messageStyle();
        $customer = $this->wallet($this->subscription->user, '120000');

        $this->notifier()->referralStartGift($customer, '50000', null);
        $this->notifier()->lotteryWon($customer, Reward::wallet(30_000));

        $told = [
            self::text(BotText::ReferralStartGiftInvitee, ['amount' => '۵۰ ت', 'balance' => '۱۲۰ ت']),
            self::text(BotText::LotteryWon, ['draw_prize' => '۳۰ ت شارژ کیف پول']),
        ];
        self::assertSame($told, $this->said(), "the bot's message style, buttons and website styles aside");
        self::assertSame($told, Notification::query()->orderBy('id')->pluck('text')->all(), 'the website keeps the words the bot sent');

        $this->telegram()->reset();
        $payment = $this->cardPayment($this->purchaseOrder($customer, $this->subscription->plan, $this->subscription->server), $this->cardMethod());
        $this->notifier()->paymentReminder($payment);
        self::assertSame([self::text(BotText::PaymentReminder, ['order' => $payment->order_id, 'amount' => Money::format($payment->amount)])], $this->said(), 'the sum its card invoice asked, exactly');
    }

    public function testEachNoticeTakesTheStyleOfTheShopItIsToldIn(): void
    {
        $this->messageStyle();
        $agent = $this->agent($this->agencyLevel(['price_per_gb' => '3000']), '500000', ['telegram_id' => self::AGENT_TELEGRAM_ID]);
        $bot = $this->agentBot($agent);
        $this->sellingTerms($bot, null, '2000000');
        $theirs = CurrentBot::run($bot, function (): User {
            $this->botSettings('prices', ['price_main_currency' => 'rial', 'price_main_unit' => 'ریال']);

            return $this->customer(['telegram_id' => 3001]);
        });
        $this->telegram()->reset();

        // An agent is the main shop's customer: their terms in its style, the minimum under them too.
        $this->notifier()->agencyChanged($agent->refresh());
        $terms = $this->said()[0];
        self::assertStringStartsWith(self::text(BotText::AgencyChanged, ['level' => 'طلایی', 'price' => '۳ ت', 'credit' => '۵۰۰ ت']), $terms);
        self::assertStringContainsString('۲٬۰۰۰ ت', $terms, 'the monthly minimum');
        self::assertStringNotContainsString('تومان', $terms);

        // Told by the main shop's support, the agent's customer hears the agent's shop in its style.
        $this->telegram()->reset();
        $this->notifier()->referralStartGift($theirs, '50000', null);
        self::assertSame(FakeTelegram::AGENT_TOKEN, $this->telegram()->tokenOf(0));
        self::assertSame([self::text(BotText::ReferralStartGiftInvitee, ['amount' => '۵۰۰٬۰۰۰ ریال', 'balance' => '۰ ریال'])], $this->said());
    }

    private function notifier(): CustomerNotifier
    {
        return $this->service(CustomerNotifier::class);
    }

    /** The main shop's bot messages in the custom style: three zeros dropped, «ت». */
    private function messageStyle(): void
    {
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 3, 'price_custom_unit' => 'ت', 'price_bot_messages' => 'custom']);
    }
}
