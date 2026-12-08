<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServiceCredentials;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Users\Models\User;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A server delivering the username and password («تحویل سرویس»: «نام کاربری و رمز», alone or beside the link) hands
 * them over in the bot: each on its line in `<code>` (one tap copies it), in a message of their own — in place of the
 * card, or after it —, never in a caption, never with «کد QR کانفیگ‌ها»; a half not read is left out, none read says so.
 * The copy the website keeps (and an email sends) points at the service's page instead. The service's screen shows them
 * while the server hands them over; the report group's customer card never does.
 */
final class BotCredentialsDeliveryTest extends BotTestCase
{
    /** A login whose password Telegram's HTML must escape. */
    private const USERNAME = 'vpn_ali';
    private const PASSWORD = 'k7<m&2>p';

    /** The two lines of `%credentials%`, escaped. */
    private const LINES = "👤 نام کاربری: <code>vpn_ali</code>\n🔑 رمز عبور: <code>k7&lt;m&amp;2&gt;p</code>";

    private User $user;
    private Plan $plan;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakePanel();
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, credentials: true);
        $this->server = $this->sellingServer('آلمان', ['meta' => ['delivery' => 'credentials']]);
        $this->plan = $this->plan(on: $this->server);
        $this->user = $this->wallet($this->customer(), '200000.00');
    }

    public function testASettledPurchaseHandsThemOverEachToCopyAndTheWebsiteKeepsThemOut(): void
    {
        $service = $this->owned('ali_1');
        $payment = $this->settled($service, receiptMessage: 77);

        $this->service(CustomerNotifier::class)->paymentSettled($payment);

        self::assertSame(['sendMessage'], $this->calls(), 'no card: the server hands no link over');
        $text = $this->params(0)['text'];
        self::assertSame($this->delivered('ali_1', self::LINES), $text);
        self::assertNull(TelegramHtml::problem($text), 'Telegram HTML, the password escaped');
        self::assertSame(77, $this->telegram()->replyTarget(0));
        self::assertSame([], $this->inlineKeyboard(0), 'no QR button: there are no configs');

        $kept = Notification::query()->sole()->text;
        self::assertSame($this->delivered('ali_1', self::text(BotText::CredentialsKeptElsewhere)), $kept, 'the website and email point at the service page');
        self::assertStringNotContainsString(self::PASSWORD, $kept);
        self::assertStringNotContainsString('k7&lt;m', $kept);
    }

    public function testBesideTheLinkTheCardComesFirstThenThem(): void
    {
        $this->withoutQr();
        $this->delivering('subscription_credentials');
        $service = $this->owned('ali_1');

        $this->service(CustomerNotifier::class)->paymentSettled($this->settled($service));

        self::assertSame(['sendMessage', 'sendMessage'], $this->calls(), 'the card\'s words, then the username and password');
        $caption = $this->service(ServiceCard::class)->text($service, BotText::PaySuccess);
        self::assertSame($caption, $this->params(0)['text']);
        self::assertStringContainsString('<code>https://fake.test/sub/ali_1</code>', $caption);
        self::assertStringNotContainsString(self::USERNAME, $caption, 'never in the caption');
        $followUp = self::text(BotText::CredentialsFollowUp, ['client' => 'ali_1', 'credentials' => self::LINES]);
        self::assertSame($followUp, $this->params(1)['text']);
        self::assertSame([], $this->inlineKeyboard(1));
        self::assertSame(BotTexts::paragraphs($caption, self::text(BotText::CredentialsFollowUp, ['client' => 'ali_1', 'credentials' => self::text(BotText::CredentialsKeptElsewhere)])), Notification::query()->sole()->text);
    }

    public function testAHalfNotReadIsLeftOutAndNoneReadIsSaid(): void
    {
        $card = $this->service(ServiceCard::class);

        self::assertSame('👤 نام کاربری: <code>vpn_ali</code>', $card->credentials(new Credentials(self::USERNAME, null))->html, 'no empty <code> for the password');
        self::assertSame('🔑 رمز عبور: <code>k7&lt;m&amp;2&gt;p</code>', $card->credentials(new Credentials('', self::PASSWORD))->html);
        self::assertSame(self::text(BotText::CredentialsUnavailable), $card->credentials(null)->html);
        self::assertSame(self::text(BotText::CredentialsUnavailable), $card->credentials(new Credentials(str_repeat('a', 513), null))->html, 'one too long is never shown cut');

        $service = $this->subscription($this->user, $this->plan, $this->server, 'ali_2');
        self::assertSame($this->delivered('ali_2', self::text(BotText::CredentialsUnavailable)), $card->delivery($service, BotText::PaySuccess)->messages[0], 'none read yet: said where they go');
    }

    public function testAWordingTooLongForThemGivesWayToThemAlone(): void
    {
        // A wording the admin may save, and a long login beside it: together past what one message holds.
        $this->service(BotTexts::class)->save(BotText::PaySuccessCredentials, str_repeat('سرویس آماده است. ', 200) . "\n%credentials%");
        $service = $this->subscription($this->user, $this->plan, $this->server, 'ali_1');
        ServiceCredentials::keep($service, new Credentials(str_repeat('u', 400), str_repeat('p', 400)));

        $delivery = $this->service(ServiceCard::class)->delivery($service, BotText::PaySuccess);

        self::assertSame(['👤 نام کاربری: <code>' . str_repeat('u', 400) . "</code>\n🔑 رمز عبور: <code>" . str_repeat('p', 400) . '</code>'], $delivery->messages, 'within one message, the username and password whole');
    }

    public function testARotationAMoveAndATestHandThemOverInTheirOwnTexts(): void
    {
        $service = $this->owned('ali_1');
        $card = $this->service(ServiceCard::class);

        $card->deliver(self::TELEGRAM_ID, $service, BotText::LinkRotated);
        self::assertStringStartsWith('🔄 اطلاعات ورود سرویس شما تغییر کرد', $this->params(0)['text']);
        self::assertStringEndsWith(self::LINES, $this->params(0)['text']);

        $this->telegram()->reset();
        $this->service(CustomerNotifier::class)->serviceMoved($service);
        self::assertSame(['sendMessage'], $this->calls());
        self::assertStringStartsWith('🔄 سرویس شما به سرور دیگری منتقل شد', $this->params(0)['text']);
        self::assertStringEndsWith(self::LINES, $this->params(0)['text']);
        self::assertStringNotContainsString(self::USERNAME, Notification::query()->sole()->text);

        $this->telegram()->reset();
        $test = $this->owned('ali_t', ['is_test' => true, 'plan_id' => null]);
        $open = $this->service(Buttons::class)->serviceOnly($test->id);
        $card->deliver(self::TELEGRAM_ID, $test, BotText::TestDelivered, ['reply_markup' => $open]);
        self::assertStringStartsWith('🧪 <b>اکانت تست رایگان شما آماده است</b>', $this->params(0)['text']);
        self::assertStringContainsString(self::LINES, $this->params(0)['text']);
        self::assertSame($open['inline_keyboard'], $this->inlineKeyboard(0), 'its screen under it, no QR button');
    }

    public function testTheScreenShowsThemWhileTheServerHandsThemOver(): void
    {
        $service = $this->mirrored($this->owned('ali_1'));
        $part = self::text(BotText::ServiceCredentials, ['credentials' => self::LINES]);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertStringContainsString($part, $this->params(0)['text']);
        self::assertSame(self::PASSWORD, $service->refresh()->credentials?->password, 'a read of the panel that gives none keeps them');

        $this->delivering('subscription_credentials');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertStringContainsString($part, $this->params(0)['text'], 'beside the link too');

        $this->delivering('subscription');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertStringNotContainsString(self::USERNAME, $this->params(0)['text'], 'kept, but no longer handed over');
    }

    public function testAGoneServicesScreenShowsThemNoMore(): void
    {
        $service = $this->owned('ali_1', ['status' => SubscriptionStatus::Deleted]);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));

        self::assertStringNotContainsString(self::USERNAME, $this->params(0)['text']);
    }

    public function testANewLinkTelegramWouldNotTakeOffersTheServiceScreenWhereTheyAre(): void
    {
        $service = $this->mirrored($this->owned('ali_1'));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate')));
        $this->telegram()->reply(true, true);
        $this->telegram()->fail(400, 'Bad Request: message is too long');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate', 'yes')));

        self::assertSame(['ali_1'], FakeProvider::$rotated);
        self::assertSame(self::text(BotText::ServiceRotatedUnsent), $this->params(3)['text']);
        self::assertSame([SubscriptionHandler::serviceCallback($service->id)], $this->callbacks(3), '«مشاهده سرویس»: the screen shows them');
    }

    public function testTheReportGroupsCustomerCardNeverShowsThem(): void
    {
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $service = $this->owned('ali_1');

        $this->send($this->groupTap("us:v:{$this->user->id}:{$service->id}", 5252, $threads['users']));

        $card = $this->params(0)['text'];
        self::assertStringContainsString('<code>ali_1</code>', $card, 'the service\'s own card');
        self::assertStringNotContainsString(self::USERNAME, $card);
        self::assertStringNotContainsString('k7&lt;m', $card);
    }

    /** The server's «تحویل سرویس» from now on. */
    private function delivering(string $delivery): void
    {
        $this->server->forceFill(['meta' => ['delivery' => $delivery]])->save();
    }

    /**
     * The customer's service on the server, its username and password kept as a read of its panel keeps them.
     *
     * @param array<string, mixed> $overrides
     */
    private function owned(string $name, array $overrides = []): Subscription
    {
        $service = $this->subscription($this->user, $this->plan, $this->server, $name, $overrides + ['subscription_url' => 'https://fake.test/sub/' . $name]);
        ServiceCredentials::keep($service, new Credentials(self::USERNAME, self::PASSWORD));

        return $service;
    }

    /** The service's purchase, fulfilled, and a card payment of it (replying to a receipt when one is given). */
    private function settled(Subscription $service, ?int $receiptMessage = null): Payment
    {
        $order = $this->purchaseOrder($this->user, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id]);
        $payment = $this->cardPayment($order, $this->cardMethod());
        if ($receiptMessage !== null) {
            $payment->forceFill(['receipt_message_id' => $receiptMessage])->save();
        }
        $this->telegram()->reset();

        return $payment;
    }

    /** What the customer reads when the plan is delivered as a username and password: `$credentials` where they go. */
    private function delivered(string $client, string $credentials): string
    {
        return self::text(BotText::PaySuccessCredentials, [
            'client' => $client,
            'plan' => $this->plan->name,
            'server' => $this->server->name,
            'duration' => Messages::duration($this->plan->duration_hours),
            'traffic' => Messages::traffic($this->plan->trafficBytes()),
            'credentials' => $credentials,
        ]);
    }
}
