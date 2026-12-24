<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakeTelegram;

/**
 * A server's «تحویل سرویس» decides what its customers are handed in the bot: the subscription link as before; its
 * configs — each in `<code>` under its name, in messages of their own, never in a caption, split where Telegram's length
 * ends but never inside a config, with «کد QR کانفیگ‌ها» under them while the QR card is on —; or both: the link's card,
 * then the configs. Deliveries (a purchase, a move, a new link, a test) read the row only; the service screen's
 * «📄 کانفیگ‌ها» reads the row too, and asks the panel once when it has none. A link the customer is not handed is never
 * shown, nor drawn as a QR card.
 */
#[RequiresPhpExtension('gd')]
final class BotConfigDeliveryTest extends BotTestCase
{
    /** A VLESS config named «DE-1» — its `&` escaped in the HTML. */
    private const DE1 = 'vless://8f1c2a7e-4b3d-4e6f-9a10-2c5d7e9f1b3a@de.example.com:443?type=tcp&security=reality#DE-1';

    /** A Trojan config whose name is percent-encoded: «🇩🇪 DE-2». */
    private const DE2 = 'trojan://k7m2p9qa@de2.example.com:443?security=tls#%F0%9F%87%A9%F0%9F%87%AA%20DE-2';

    /** A config without a name. */
    private const NAMELESS = 'ss://YWVzLTI1Ni1nY206cGFzcw@de4.example.com:8388';

    private User $user;
    private Plan $plan;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $this->sellingServer('آلمان', ['meta' => ['delivery' => 'configs']]);
        $this->plan = $this->plan(on: $this->server);
        $this->user = $this->wallet($this->customer(), '200000.00');
    }

    public function testAPurchaseOnAServerDeliveringConfigsArrivesAsTheConfigsWithoutACard(): void
    {
        // A panel that serves no subscription links: a configs server sells without them.
        FakeProvider::$subscriptionBase = null;
        FakeProvider::$configs[$this->server->id]['USER_1'] = [self::DE1, self::DE2];

        $this->send($this->tap(PurchaseHandler::serverCallback($this->plan->id, $this->server->id)));
        $pay = array_column(array_merge(...$this->inlineKeyboard(0)), 'callback_data', 'text')[$this->walletMethod()->label] ?? self::fail('The checkout offers no wallet.');
        $this->send($this->tap($pay));

        self::assertSame(['deleteMessage', 'sendMessage', 'answerCallbackQuery'], $this->calls(), 'the checkout goes, the configs come — no picture');
        $service = Subscription::query()->sole();
        self::assertNull($service->subscription_url);
        self::assertSame([self::DE1, self::DE2], $service->configs);
        self::assertSame($this->delivered('USER_1', self::block(self::DE1, 'DE-1') . "\n\n" . self::block(self::DE2, '🇩🇪 DE-2')), $this->params(1)['text']);
        self::assertSame([[$this->qrButton($service)]], $this->inlineKeyboard(1), 'the QR cards of the configs under them');
    }

    public function testASettledPurchaseOnAConfigsServerIsTheConfigsTextAsAReplyToTheReceiptAndTheWebsiteKeepsIt(): void
    {
        $service = $this->owned('ali_1', [self::DE1, self::NAMELESS], link: null);
        $payment = $this->settled($service, receiptMessage: 77);

        $this->service(CustomerNotifier::class)->paymentSettled($payment);

        self::assertSame(['sendMessage'], $this->calls());
        $text = $this->delivered('ali_1', self::block(self::DE1, 'DE-1') . "\n\n" . self::block(self::NAMELESS));
        self::assertSame($text, $this->params(0)['text'], 'a nameless config is its code alone');
        self::assertSame(77, $this->telegram()->replyTarget(0));
        self::assertSame([[$this->qrButton($service)]], $this->inlineKeyboard(0));
        self::assertSame($text, Notification::query()->sole()->text, 'the very words sent');
    }

    public function testAServerDeliveringBothSendsTheCardOfTheLinkThenTheConfigs(): void
    {
        $this->delivering('both');
        $service = $this->owned('ali_1', [self::DE1, self::DE2]);
        $payment = $this->settled($service, receiptMessage: 77);

        $this->service(CustomerNotifier::class)->paymentSettled($payment);

        self::assertSame(['sendPhoto', 'sendMessage'], $this->calls(), 'the card, then the configs');
        $caption = $this->service(ServiceCard::class)->text($service, BotText::PaySuccess);
        self::assertSame($caption, $this->params(0)['caption']);
        self::assertStringContainsString('<code>https://fake.test/sub/ali_1</code>', $caption);
        self::assertSame(77, $this->telegram()->replyTarget(0), 'the card replies to the receipt');
        $followUp = self::text(BotText::ConfigsFollowUp, ['client' => 'ali_1', 'configs' => self::block(self::DE1, 'DE-1') . "\n\n" . self::block(self::DE2, '🇩🇪 DE-2')]);
        self::assertSame($followUp, $this->params(1)['text']);
        self::assertNull($this->telegram()->replyTarget(1));
        self::assertSame([[$this->qrButton($service)]], $this->inlineKeyboard(1));
        self::assertSame(BotTexts::paragraphs($caption, $followUp), Notification::query()->sole()->text, 'the website keeps all of it');
    }

    public function testWithTheQrCardOffTheConfigsComeWithoutItsButtonAndTheCardIsWords(): void
    {
        $this->withoutQr();
        $this->delivering('both');
        $service = $this->owned('ali_1', [self::DE1]);

        $this->service(CustomerNotifier::class)->paymentSettled($this->settled($service));

        self::assertSame(['sendMessage', 'sendMessage'], $this->calls());
        self::assertSame([], $this->inlineKeyboard(1));
    }

    public function testConfigsTooManyForOneMessageFollowInMessagesOfTheirOwnEachWhole(): void
    {
        $configs = [];
        foreach (range(1, 12) as $n) {
            $configs[] = sprintf('vless://%08d-4b3d-4e6f-9a10-2c5d7e9f1b3a@de%d.example.com:443?type=ws&security=tls&path=%s#DE-%d', $n, $n, str_repeat('p', 900), $n);
        }
        $service = $this->owned('ali_1', $configs, link: null);
        $payment = $this->settled($service, receiptMessage: 77);

        $this->service(CustomerNotifier::class)->paymentSettled($payment);

        $calls = $this->calls();
        self::assertGreaterThanOrEqual(3, count($calls));
        self::assertSame(array_fill(0, count($calls), 'sendMessage'), $calls);
        $said = $this->said();
        self::assertStringStartsWith('✅ سرویس شما آماده است', $said[0], 'the service text first, with the configs that fit it');
        foreach ($said as $i => $message) {
            self::assertLessThanOrEqual(Limits::MESSAGE, TelegramHtml::visibleLength($message), "message {$i} within Telegram's length");
            self::assertNull(TelegramHtml::problem($message), "message {$i} is Telegram HTML");
            if ($i > 0) {
                self::assertMatchesRegularExpression('/^DE-\d+\n<code>/', $message, 'the rest: configs alone');
            }
        }
        $all = implode("\n", $said);
        foreach ($configs as $n => $config) {
            self::assertSame(1, substr_count($all, self::block($config, 'DE-' . ($n + 1))), "config {$n} once, whole");
        }
        self::assertSame(77, $this->telegram()->replyTarget(0), 'the first replies to the receipt');
        $last = count($calls) - 1;
        foreach (range(1, $last) as $i) {
            self::assertNull($this->telegram()->replyTarget($i));
        }
        foreach (range(0, $last - 1) as $i) {
            self::assertSame([], $this->inlineKeyboard($i), 'no buttons before the last');
        }
        self::assertSame([[$this->qrButton($service)]], $this->inlineKeyboard($last));
        self::assertSame(12, substr_count(Notification::query()->sole()->text, '<code>vless://'), 'the website keeps every config in one text');
    }

    public function testAMessageAfterTheFirstThatTelegramRefusesIsOnlyLogged(): void
    {
        $this->delivering('both');
        $service = $this->owned('ali_1', [self::DE1]);
        // The card goes; the configs after it are refused: telling the notice again would send the card twice.
        $this->telegram()->reply(['message_id' => 1]);
        $this->telegram()->fail(400, 'Bad Request: message is too long');
        $logs = $this->logs();

        $this->service(ServiceCard::class)->deliver(self::TELEGRAM_ID, $service, BotText::PaySuccess);

        self::assertSame(['sendPhoto', 'sendMessage'], $this->calls());
        self::assertTrue($logs->hasWarningThatContains("Sent subscription {$service->id} but not all of its configs: "), 'logged');
    }

    public function testAMoveToAConfigsServerIsToldWithTheNewConfigs(): void
    {
        $service = $this->owned('ali_1', [self::DE2], link: null);

        $this->service(CustomerNotifier::class)->serviceMoved($service);

        self::assertSame(['sendMessage'], $this->calls());
        $text = $this->params(0)['text'];
        self::assertStringStartsWith('🔄 سرویس شما به سرور دیگری منتقل شد', $text);
        self::assertSame($this->service(ServiceCard::class)->delivery($service, BotText::ServiceMoved)->words, $text);
        self::assertStringEndsWith(self::block(self::DE2, '🇩🇪 DE-2'), $text);
        self::assertSame([[$this->qrButton($service)]], $this->inlineKeyboard(0));
        self::assertSame($text, Notification::query()->sole()->text);
    }

    public function testAFreeTestOnAConfigsServerIsItsConfigsWithItsButtonsUnder(): void
    {
        $test = $this->owned('ali_t', [self::DE1], link: null, overrides: ['is_test' => true, 'plan_id' => null]);
        $open = $this->service(Buttons::class)->serviceOnly($test->id);

        $this->service(ServiceCard::class)->deliver(self::TELEGRAM_ID, $test, BotText::TestDelivered, ['reply_markup' => $open]);

        self::assertSame(['sendMessage'], $this->calls());
        self::assertStringStartsWith('🧪 <b>اکانت تست رایگان شما آماده است</b>', $this->params(0)['text']);
        self::assertStringContainsString(self::block(self::DE1, 'DE-1'), $this->params(0)['text']);
        self::assertSame([[$this->qrButton($test)], ...$open['inline_keyboard']], $this->inlineKeyboard(0), 'the QR cards first, its screen under them');
    }

    public function testTheScreenOffersTheConfigsAndTheLinkOnlyWhileItIsHandedOver(): void
    {
        // Configs alone: the row's link (the panel serves one) is not the customer's.
        $service = $this->mirrored($this->owned('ali_1', [self::DE1]));

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        $row = $this->inlineKeyboard(0)[1];
        self::assertSame([self::text(BotText::ServiceConfigsButton), self::text(BotText::ServiceRenew)], array_column($row, 'text'));
        self::assertSame(SubscriptionHandler::serviceCallback($service->id, 'configs'), $row[0]['callback_data']);
        self::assertNotContains(SubscriptionHandler::serviceCallback($service->id, 'link'), $this->callbacks(0));

        // Both: the two on a row, renew under them.
        $this->delivering('both');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        $keyboard = $this->inlineKeyboard(0);
        self::assertSame([self::text(BotText::ServiceLink), self::text(BotText::ServiceConfigsButton)], array_column($keyboard[1], 'text'));
        self::assertSame([self::text(BotText::ServiceRenew)], array_column($keyboard[2], 'text'));

        // A link button from before the server stopped handing links over draws the screen again.
        $this->delivering('configs');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'link')));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'no card of a link not handed over');
        self::assertStringContainsString('📊 وضعیت سرویس', $this->params(0)['text']);
    }

    public function testTheConfigsButtonShowsTheKeptConfigsInPlaceOfTheScreen(): void
    {
        $service = $this->owned('ali_1', [self::DE1, self::DE2]);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame(self::text(BotText::ConfigsRequested, [
            'client' => 'ali_1',
            'plan' => $this->plan->name,
            'server' => $this->server->name,
            'configs' => self::block(self::DE1, 'DE-1') . "\n\n" . self::block(self::DE2, '🇩🇪 DE-2'),
        ]), $this->params(0)['text']);
        self::assertSame([
            [$this->configButton($service, 0, self::DE1, "\u{200F}\u{2068}DE-1\u{2069}")],
            [$this->configButton($service, 1, self::DE2, "\u{200F}🇩🇪 \u{2068}DE-2\u{2069}")],
            [$this->qrButton($service)],
            [['text' => self::text(BotText::Back), 'callback_data' => SubscriptionHandler::serviceCallback($service->id)]],
        ], $this->inlineKeyboard(0), 'a button of each config, its name set apart for a right-to-left line, then the QR cards of all and the way back');
        self::assertSame([], FakeProvider::$configsAsked, 'the row\'s: no panel asked');
    }

    public function testTheConfigsButtonAsksThePanelOnceWhenNoneAreKept(): void
    {
        $service = $this->mirrored($this->owned('ali_1', null));
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::DE2];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'asked once');
        self::assertSame([self::DE2], $service->refresh()->configs, 'and kept');
        self::assertStringContainsString(self::block(self::DE2, '🇩🇪 DE-2'), $this->params(0)['text']);
    }

    public function testConfigsThePanelCouldNotGiveAreSaidToBeUnavailable(): void
    {
        $service = $this->mirrored($this->owned('ali_1', null));
        FakeProvider::$down = [$this->server->id];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame(self::text(BotText::ConfigsUnavailable), $this->params(0)['text']);
        self::assertSame([SubscriptionHandler::serviceCallback($service->id)], $this->callbacks(0), 'back to the screen');
        self::assertNull($service->refresh()->configs);
    }

    public function testAPanelThatGivesNoConfigsLeavesThemUnavailable(): void
    {
        $service = $this->mirrored($this->owned('ali_1', []));
        FakeProvider::$configs[$this->server->id]['ali_1'] = [];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'none kept: asked once');
        self::assertSame(self::text(BotText::ConfigsUnavailable), $this->params(0)['text']);
        self::assertSame([], $service->refresh()->configs);
    }

    public function testTheQrButtonSendsACardOfEachConfigNamedSkippingOneTooLongAndTenAtMost(): void
    {
        $configs = [sprintf('vless://%s@de.example.com:443?path=%s#TooLong', str_repeat('a', 36), str_repeat('p', 3000))];
        foreach (range(1, 11) as $n) {
            $configs[] = sprintf('trojan://pass%d@de%d.example.com:443#DE-%d', $n, $n, $n);
        }
        $service = $this->owned('ali_1', $configs);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'qr')));

        self::assertSame(['answerCallbackQuery', 'sendMediaGroup'], $this->calls(), 'the tap answered first, then the ten cards in one album');
        $media = json_decode($this->params(1)['media'], true);
        self::assertIsArray($media);
        self::assertSame(array_map(static fn(int $n): string => "DE-{$n}", range(1, ServiceCard::QR_MOST)), array_column($media, 'caption'), 'each named; the one too long for a code left out');
        self::assertSame(array_map(static fn(int $n): string => "attach://card{$n}", range(0, 9)), array_column($media, 'media'));
        self::assertSame(['photo'], array_values(array_unique(array_column($media, 'type'))));
        self::assertSame('config.jpg', $this->params(1)['card0']);
        $size = getimagesizefromstring($this->telegram()->files(1)['card9']);
        self::assertNotFalse($size);
        self::assertSame('image/jpeg', $size['mime']);
    }

    public function testOneQrCardGoesAsAPhotoAndCardsTelegramRefusesAreLogged(): void
    {
        $service = $this->owned('ali_1', [self::DE1]);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'qr')));
        self::assertSame(['answerCallbackQuery', 'sendPhoto'], $this->calls(), 'an album takes two at the least');
        self::assertSame(['DE-1', 'config.jpg'], [$this->params(1)['caption'], $this->params(1)['photo']]);

        $service->update(['configs' => [self::DE1, self::DE2]]);
        $logs = $this->logs();
        $this->telegram()->reply(true);
        $this->telegram()->fail(400, 'Bad Request: wrong file identifier/HTTP URL specified');
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'qr')));
        self::assertSame(['answerCallbackQuery', 'sendMediaGroup', 'sendMessage'], $this->calls(), 'none went: something went wrong, said once');
        self::assertSame(self::text(BotText::Error), $this->params(2)['text']);
        self::assertTrue($logs->hasWarningThatContains("Telegram refused the QR cards of the configs of subscription {$service->id}"));
    }

    public function testAStaleConfigsOrQrButtonOffersNoLaterToTryIn(): void
    {
        // The service gone: neither button finds it.
        $gone = $this->owned('ali_1', [self::DE1], overrides: ['status' => SubscriptionStatus::Deleted]);
        foreach (['configs', 'qr'] as $button) {
            $this->send($this->tap(SubscriptionHandler::serviceCallback($gone->id, $button)));
            self::assertSame(self::text(BotText::ServiceNotFound), $this->params(0)['text'], $button);
        }

        // Its server hands the link alone now, the configs inside it switched off: the QR button under an old configs
        // message says so, nothing sent.
        $live = $this->owned('ali_2', [self::DE1]);
        $this->server->forceFill(['meta' => ['delivery' => 'subscription', 'link_configs' => false]])->save();
        $this->send($this->tap(SubscriptionHandler::serviceCallback($live->id, 'qr')));
        self::assertSame(['answerCallbackQuery'], $this->calls());
        self::assertSame(self::text(BotText::ConfigsNotHandedOver), $this->popup());
    }

    public function testConfigsPastOneMessageAreListedAndTheirLinksShownSplitWithTheButtonsUnderTheLastAndARefusalLeavesThemUnderTheLastThatWent(): void
    {
        $configs = [];
        foreach (range(1, 12) as $n) {
            $configs[] = sprintf('vless://%08d-4b3d-4e6f-9a10-2c5d7e9f1b3a@de%d.example.com:443?type=ws&security=tls&path=%s#DE-%d', $n, $n, str_repeat('p', 900), $n);
        }
        $service = $this->owned('ali_1', $configs);

        // Too many for one message: how many there are, a button each, and the links of all with the QR cards of all.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'one message in place of the screen');
        self::assertSame(self::text(BotText::ConfigsList, [
            'client' => 'ali_1',
            'plan' => $this->plan->name,
            'server' => $this->server->name,
            'count' => '۱۲',
        ]), $this->params(0)['text']);
        $keyboard = $this->inlineKeyboard(0);
        foreach ($configs as $n => $config) {
            self::assertSame([$this->configButton($service, $n, $config, "\u{200F}\u{2068}DE-" . ($n + 1) . "\u{2069}")], $keyboard[$n], "config {$n}'s button");
        }
        self::assertSame([
            ['text' => self::text(BotText::ConfigsLinksButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS)],
            $this->qrButton($service),
        ], $keyboard[12]);
        self::assertSame([['text' => self::text(BotText::Back), 'callback_data' => SubscriptionHandler::serviceCallback($service->id)]], $keyboard[13]);
        self::assertCount(14, $keyboard);

        // «📋 همه لینک‌ها»: today's text, split, its buttons under the last — the way back to the list.
        $buttons = [[$this->qrButton($service)], [['text' => self::text(BotText::Back), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)]]];
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS)));
        $calls = $this->calls();
        self::assertSame('editMessageText', $calls[0], 'the first in place of the list');
        $last = array_search('answerCallbackQuery', $calls, true) - 1;
        self::assertGreaterThanOrEqual(2, $last);
        self::assertSame(array_fill(1, $last, 'sendMessage'), array_slice($calls, 1, $last, true), 'the rest after it');
        foreach (range(0, $last) as $i) {
            self::assertLessThanOrEqual(Limits::MESSAGE, TelegramHtml::visibleLength($this->params($i)['text']), "message {$i} within Telegram's length");
            self::assertSame($i === $last ? $buttons : [], $this->inlineKeyboard($i), $i === $last ? 'the buttons under the last' : "none under message {$i}");
        }
        self::assertSame(12, substr_count(implode("\n", $this->said()), '<code>vless://'), 'every config, once');
        self::assertSame([], FakeProvider::$configsAsked, 'the row\'s: no panel asked');

        // The second refused — Telegram asks to wait longer than a call ever waits (BotApi::MAX_FLOOD_WAIT): logged, the
        // rest left, the buttons put under the first. Asked to wait a little for that too, the edit waits once and goes.
        $logs = $this->logs();
        $this->telegram()->reply(true);
        $this->telegram()->raw(FakeTelegram::flood(30));
        $this->telegram()->raw(FakeTelegram::flood(3));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS)));
        self::assertSame(['editMessageText', 'sendMessage', 'editMessageReplyMarkup', 'editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls(), 'the edit asked again after its short wait');
        self::assertSame(['77', '77'], [$this->params(2)['message_id'], $this->params(3)['message_id']], 'the tapped message, which shows the first');
        self::assertSame($buttons, $this->inlineKeyboard(3));
        self::assertTrue($logs->hasWarningThatContains("Showed the configs of subscription {$service->id} but not all of them"));
        self::assertFalse($logs->hasWarningThatContains('were left without their buttons'));

        // Asked to wait as long for the edit — a flood refuses what comes right after it too —: no wait, logged.
        $this->telegram()->reply(true);
        $this->telegram()->raw(FakeTelegram::flood(30));
        $this->telegram()->raw(FakeTelegram::flood(29));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS)));
        self::assertSame(['editMessageText', 'sendMessage', 'editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls());
        self::assertTrue($logs->hasWarningThatContains("The configs of subscription {$service->id} were left without their buttons"));
    }

    public function testTheQrButtonOfAServiceWithoutConfigsSaysSoAndOneLeftFromBeforeTheCardWasOffDoesNothing(): void
    {
        $service = $this->mirrored($this->owned('ali_1', null));
        FakeProvider::$configs[$this->server->id]['ali_1'] = [];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'qr')));
        self::assertSame(['answerCallbackQuery', 'sendMessage'], $this->calls());
        self::assertSame(self::text(BotText::ConfigsUnavailable), $this->params(1)['text']);

        $this->withoutQr();
        $service->update(['configs' => [self::DE1]]);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'qr')));
        self::assertSame(['answerCallbackQuery'], $this->calls());
    }

    public function testANewLinkOnAConfigsServerSendsTheNewConfigs(): void
    {
        $service = $this->mirrored($this->owned('ali_1', [self::DE1]));
        // What the panel gives after the change (the same here: a panel's own draws are no test's business).
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::DE1];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate')));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate', 'yes')));

        self::assertSame(['ali_1'], FakeProvider::$rotated);
        self::assertSame(['answerCallbackQuery', 'deleteMessage', 'sendMessage'], $this->calls(), 'no card: the link is not handed over');
        self::assertStringStartsWith('🔄 کانفیگ‌های سرویس شما تغییر کرد', $this->params(2)['text']);
        self::assertStringEndsWith(self::block(self::DE1, 'DE-1'), $this->params(2)['text']);
        self::assertSame([[$this->qrButton($service)]], $this->inlineKeyboard(2));
    }

    public function testANewLinkOnAServerDeliveringBothSendsTheCardThenTheConfigs(): void
    {
        $this->delivering('both');
        $service = $this->mirrored($this->owned('ali_1', [self::DE1]));
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::DE1];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate')));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate', 'yes')));

        self::assertSame(['answerCallbackQuery', 'deleteMessage', 'sendPhoto', 'sendMessage'], $this->calls());
        self::assertStringContainsString('<code>https://fake.test/sub/sub-rotated-1</code>', $this->params(2)['caption']);
        self::assertSame(self::text(BotText::ConfigsFollowUp, ['client' => 'ali_1', 'configs' => self::block(self::DE1, 'DE-1')]), $this->params(3)['text']);
    }

    public function testNewConfigsThePanelWouldNotGiveAreSaidToBeUnavailable(): void
    {
        $service = $this->mirrored($this->owned('ali_1', null));
        FakeProvider::$refusing[$this->server->id] = ['configsOf'];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate')));
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate', 'yes')));

        self::assertSame(['ali_1'], FakeProvider::$rotated, 'the change itself is done');
        self::assertSame(['answerCallbackQuery', 'deleteMessage', 'sendMessage'], $this->calls());
        $text = $this->params(2)['text'];
        self::assertStringStartsWith('🔄 کانفیگ‌های سرویس شما تغییر کرد', $text, 'the text keeps its headline');
        self::assertStringContainsString('👤 نام کاربری سرویس: <code>ali_1</code>', $text, 'and the service');
        self::assertStringContainsString(self::text(BotText::ConfigsUnavailable), $text, 'the configs not available, where they go');
        self::assertSame($this->service(ServiceCard::class)->delivery($service->refresh(), BotText::LinkRotated)->words, $text, 'as the website keeps it');
        self::assertSame([], $this->inlineKeyboard(2), 'no QR button for configs it does not have');
    }

    public function testANewLinkTelegramWouldNotTakeOffersTheConfigsButton(): void
    {
        $service = $this->mirrored($this->owned('ali_1', [self::DE1]));
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::DE1];
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate')));
        $this->telegram()->reply(true, true);
        $this->telegram()->fail(400, 'Bad Request: message is too long');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'rotate', 'yes')));

        self::assertSame(self::text(BotText::ServiceRotatedUnsent), $this->params(3)['text']);
        self::assertSame([SubscriptionHandler::serviceCallback($service->id, 'configs')], $this->callbacks(3), 'the configs again, not a link it does not hand over');
    }

    public function testALinkTheCustomerIsNotHandedIsNeverShownNorDrawn(): void
    {
        // A server delivering the link, a service whose panel served none.
        $this->delivering('subscription');
        $service = $this->mirrored($this->owned('ali_1', null, link: null));

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertSame([self::text(BotText::ServiceRenew)], array_column($this->inlineKeyboard(0)[1], 'text'), 'no link button');
        self::assertNotContains(SubscriptionHandler::serviceCallback($service->id, 'configs'), $this->callbacks(0));

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'link')));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'the screen again, no card');
        // A configs button from before the server stopped delivering them draws the screen again too.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));
        self::assertStringContainsString('📊 وضعیت سرویس', $this->params(0)['text']);

        $this->telegram()->reset();
        $this->service(ServiceCard::class)->send(self::TELEGRAM_ID, $service, BotText::LinkRequested);
        self::assertSame(['sendMessage'], $this->calls(), 'a link of nothing is no QR card');

        // Configs alone, the row keeping a link: the delivery never carries it.
        $this->delivering('configs');
        $kept = $this->owned('ali_2', [self::DE1]);
        $this->telegram()->reset();
        $this->service(ServiceCard::class)->deliver(self::TELEGRAM_ID, $kept, BotText::PaySuccess);
        self::assertSame(['sendMessage'], $this->calls());
        self::assertStringNotContainsString('https://fake.test/sub/ali_2', $this->params(0)['text']);
        self::assertSame('', $this->service(ServiceCard::class)->values($kept)['subscription'], '%subscription% is empty for it');
    }

    /** The server's «تحویل سرویس» from now on. */
    private function delivering(string $delivery): void
    {
        $this->server->forceFill(['meta' => ['delivery' => $delivery]])->save();
    }

    /**
     * The customer's service on the server, its configs as last read (null: never) and its link.
     *
     * @param list<string>|null $configs
     * @param array<string, mixed> $overrides
     */
    private function owned(string $name, ?array $configs, ?string $link = 'default', array $overrides = []): Subscription
    {
        return $this->subscription($this->user, $this->plan, $this->server, $name, $overrides + [
            'configs' => $configs,
            'subscription_url' => $link === 'default' ? 'https://fake.test/sub/' . $name : $link,
        ]);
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

    /** What the customer reads when the plan is delivered as configs: the service named `$client`, `$configs` its blocks. */
    private function delivered(string $client, string $configs): string
    {
        return self::text(BotText::PaySuccessConfigs, [
            'client' => $client,
            'plan' => $this->plan->name,
            'server' => $this->server->name,
            'duration' => Messages::duration($this->plan->duration_hours),
            'traffic' => Messages::traffic($this->plan->trafficBytes()),
            'configs' => $configs,
        ]);
    }

    /** A config as `%configs%` shows it: its name over it when it has one, the config in `<code>`, both escaped. */
    private static function block(string $config, ?string $name = null): string
    {
        return ($name === null ? '' : htmlspecialchars($name) . "\n") . '<code>' . htmlspecialchars($config) . '</code>';
    }

    /** @return array<string, string> The button of the service's config at `$index`, `$name` as the label carries it. */
    private function configButton(Subscription $service, int $index, string $config, string $name): array
    {
        return ['text' => '🔹 ' . $name, 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, $index, $config)];
    }

    /** @return array<string, string> «کد QR کانفیگ‌ها» of the service. */
    private function qrButton(Subscription $service): array
    {
        return ['text' => self::text(BotText::ConfigsQrButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::QR)];
    }
}
