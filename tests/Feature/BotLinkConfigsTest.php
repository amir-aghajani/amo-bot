<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * «کانفیگ‌های داخل لینک» in the bot: a service whose server hands the subscription link offers «📄 کانفیگ‌ها» too, while
 * the customer can open the configs inside it (ServiceConfigs::offered()). The list is read from the panel when it is
 * entered from the service's screen, never on the way back; it is one message — every config when they fit, else how
 * many there are with «📋 همه لینک‌ها» — with a button of each config, its name set apart for a right-to-left line. A
 * config's screen is its QR card with its link to copy, or its words alone (with «🖼️ کد QR» when only the caption was too
 * long; the config alone past one message), and goes to the configs beside it; a button of a list that changed since it was drawn redraws the list as kept.
 */
#[RequiresPhpExtension('gd')]
final class BotLinkConfigsTest extends BotTestCase
{
    private const VLESS = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=tcp#Berlin-VLESS';

    /** Its name percent-encoded: «🇩🇪 Berlin». */
    private const FLAGGED = 'trojan://secret@de.example.com:8443#%F0%9F%87%A9%F0%9F%87%AA%20Berlin';

    private const NAMELESS = 'ss://YWVzLTI1Ni1nY206cGFzcw@de4.example.com:8388';

    private const PERSIAN = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ac@ir.example.com:443#آلمان';

    private const HANDLE = 'trojan://p1@x.example.com:443#@vpn_channel';

    /** Its name percent-encoded: «#1 Fast». */
    private const NUMBERED = 'trojan://p2@y.example.com:443#%231%20Fast';

    private User $user;
    private Plan $plan;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $this->sellingServer('آلمان');
        $this->plan = $this->plan(on: $this->server);
        $this->user = $this->customer();
    }

    public function testTheScreenOffersTheConfigsInsideTheLinkWhileTheyCanBeOpened(): void
    {
        $service = $this->owned('ali_1');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        $keyboard = $this->inlineKeyboard(0);
        self::assertSame([self::text(BotText::ServiceLink), self::text(BotText::ServiceConfigsButton)], array_column($keyboard[1], 'text'), 'beside the link');
        self::assertSame(SubscriptionHandler::serviceCallback($service->id, 'configs'), $keyboard[1][1]['callback_data']);
        self::assertSame([self::text(BotText::ServiceRenew)], array_column($keyboard[2], 'text'), 'renew under them');
        self::assertSame([], FakeProvider::$configsAsked, 'the screen asks the panel for none');

        // The owner switched them off: the link alone, renew beside it.
        $this->linkConfigs(false);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertSame([self::text(BotText::ServiceLink), self::text(BotText::ServiceRenew)], array_column($this->inlineKeyboard(0)[1], 'text'));

        // A connector that gives none.
        $this->linkConfigs(true);
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertNotContains(SubscriptionHandler::serviceCallback($service->id, 'configs'), $this->callbacks(0));
    }

    public function testAServiceThatDoesNotRunOffersNoneAndItsButtonsDrawTheScreen(): void
    {
        $service = $this->owned('ali_1', [self::VLESS, self::FLAGGED], ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay()]);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id)));
        self::assertNotContains(SubscriptionHandler::serviceCallback($service->id, 'configs'), $this->callbacks(0), 'an ended client\'s panel may give notice configs');

        foreach ([
            SubscriptionHandler::serviceCallback($service->id, 'configs'),
            SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST),
            SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS),
            SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS),
            SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG_QR, 0, self::VLESS),
        ] as $button) {
            $this->send($this->tap($button));
            self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), $button);
            self::assertStringContainsString('📊 وضعیت سرویس', $this->params(0)['text'], "{$button}: the service's screen");
        }
        self::assertSame([], FakeProvider::$configsAsked);

        $service->update(['status' => SubscriptionStatus::Deleted, 'ended_at' => now()]);
        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS)));
        self::assertSame(self::text(BotText::ServiceNotFound), $this->params(0)['text'], 'gone: not found');
    }

    public function testTheListReadsTheConfigsInsideTheLinkAndShowsThemAllWhenTheyFitWithAButtonEach(): void
    {
        $service = $this->owned('ali_1');
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::VLESS, self::NAMELESS];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'read from the panel on entering');
        self::assertSame([self::VLESS, self::NAMELESS], $service->refresh()->configs, 'and kept');
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame(self::text(BotText::ConfigsRequested, [
            'client' => 'ali_1',
            'plan' => $this->plan->name,
            'server' => $this->server->name,
            'configs' => "Berlin-VLESS\n<code>" . self::VLESS . "</code>\n\n<code>" . self::NAMELESS . '</code>',
        ]), $this->params(0)['text']);
        self::assertSame([
            [$this->configButton($service, 0, self::VLESS, "\u{200F}\u{2068}Berlin-VLESS\u{2069}")],
            [$this->configButton($service, 1, self::NAMELESS, 'کانفیگ ۲')],
            [$this->qrAllButton($service)],
            [$this->backTo(SubscriptionHandler::serviceCallback($service->id))],
        ], $this->inlineKeyboard(0), 'a nameless config by its place');

        // Entered again: read again.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));
        self::assertSame(['ali_1', 'ali_1'], FakeProvider::$configsAsked);
    }

    public function testOneConfigInsideTheLinkHasNoQrCardsOfAll(): void
    {
        $service = $this->owned('ali_1');
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::VLESS];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame([
            [$this->configButton($service, 0, self::VLESS, "\u{200F}\u{2068}Berlin-VLESS\u{2069}")],
            [$this->backTo(SubscriptionHandler::serviceCallback($service->id))],
        ], $this->inlineKeyboard(0), 'its own card is on its screen');
    }

    public function testConfigsInsideTheLinkTooManyForOneMessageAreListedAsTheOnesInsideIt(): void
    {
        $configs = self::longConfigs();
        $service = $this->owned('ali_1');
        FakeProvider::$configs[$this->server->id]['ali_1'] = $configs;

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));

        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'one message');
        self::assertSame(self::text(BotText::LinkConfigsList, [
            'client' => 'ali_1',
            'plan' => $this->plan->name,
            'server' => $this->server->name,
            'count' => '۱۲',
        ]), $this->params(0)['text']);
        $keyboard = $this->inlineKeyboard(0);
        self::assertCount(14, $keyboard, 'twelve configs, the links and the QR cards of all, the way back');
        self::assertSame([
            ['text' => self::text(BotText::ConfigsLinksButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS)],
            $this->qrAllButton($service),
        ], $keyboard[12]);

        // Their links: the list as kept, the panel not asked again; back to the list.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LINKS)));
        self::assertSame(12, substr_count(implode("\n", $this->said()), '<code>vless://'), 'every config, once');
        self::assertContains(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST), array_merge(...array_map($this->callbacks(...), array_keys($this->calls()))));
        self::assertSame(['ali_1'], FakeProvider::$configsAsked);

        // The QR cards of all: the list as kept too.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::QR)));
        self::assertSame(['answerCallbackQuery', 'sendMediaGroup'], $this->calls());
        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'never read again for the cards');
    }

    public function testAConfigIsItsQrCardWithItsLinkAndGoesToTheConfigsBesideIt(): void
    {
        $service = $this->owned('ali_1', [self::VLESS, self::FLAGGED, self::NAMELESS]);

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS)));

        self::assertSame(['editMessageMedia', 'answerCallbackQuery'], $this->calls(), 'the card in place of the list');
        self::assertSame($this->shown("\u{200F}\u{2068}Berlin-VLESS\u{2069}", '۱', '۳', self::VLESS), $this->caption(0));
        $size = getimagesizefromstring($this->telegram()->files(0)['photo']);
        self::assertNotFalse($size);
        self::assertSame('image/jpeg', $size['mime']);
        self::assertSame([
            [['text' => self::text(BotText::PageNext), 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::FLAGGED)]],
            [['text' => self::text(BotText::ConfigsBackButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)]],
            [$this->backTo(SubscriptionHandler::serviceCallback($service->id))],
        ], $this->inlineKeyboard(0), 'the first: no previous one');

        // The next, tapped on the card: the card edited in its place.
        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::FLAGGED), message: self::onCard()));
        self::assertSame(['editMessageMedia', 'answerCallbackQuery'], $this->calls());
        self::assertSame($this->shown("\u{200F}🇩🇪 \u{2068}Berlin\u{2069}", '۲', '۳', self::FLAGGED), $this->caption(0), 'a flag-led name keeps the line right to left');
        self::assertSame([
            SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 2, self::NAMELESS),
            SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS),
        ], array_column($this->inlineKeyboard(0)[0], 'callback_data'), '«بعدی» first, «قبلی» after it');

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 2, self::NAMELESS), message: self::onCard()));
        self::assertSame($this->shown('کانفیگ ۳', '۳', '۳', self::NAMELESS), $this->caption(0));
        self::assertSame([['text' => self::text(BotText::PagePrev), 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::FLAGGED)]], $this->inlineKeyboard(0)[0], 'the last: no next one');

        // Back to the list, from the card: as kept, in a message of its own.
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST), message: self::onCard()));
        self::assertSame(['deleteMessage', 'sendMessage', 'answerCallbackQuery'], $this->calls());
        self::assertStringContainsString('<code>' . self::NAMELESS . '</code>', $this->params(1)['text']);
        self::assertSame([], FakeProvider::$configsAsked, 'a config and the way back ask the panel nothing');
    }

    public function testNamesAreSetApartForARightToLeftLineInTheirButtonsAndOnTheirScreen(): void
    {
        $service = $this->owned('ali_1', [self::PERSIAN, self::HANDLE, self::NUMBERED]);
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::PERSIAN, self::HANDLE, self::NUMBERED];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, 'configs')));
        self::assertSame(
            ['🔹 آلمان', "🔹 \u{200F}\u{2068}@vpn_channel\u{2069}", "🔹 \u{200F}\u{2068}#1 Fast\u{2069}"],
            array_column(array_merge(...array_slice($this->inlineKeyboard(0), 0, 3)), 'text'),
            'a Persian name as it is, a handle or a number with Latin letters in an isolate',
        );

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::HANDLE)));
        self::assertStringStartsWith("🔹 \u{200F}\u{2068}@vpn_channel\u{2069} (۲ از ۳)\n", $this->caption(0), '«(۲ از ۳)» after it in a right-to-left line');
    }

    public function testAPremiumEmojiTagInAConfigsNameIsItsPlainEmoji(): void
    {
        // A remark that spells out a premium emoji: only the shop's own words draw one.
        $tagged = 'trojan://p3@z.example.com:443#%3Ctg-emoji%20emoji-id%3D%225368324170671202286%22%3E%F0%9F%98%80%3C%2Ftg-emoji%3E%20Fast';
        $service = $this->owned('ali_1', [$tagged, self::VLESS]);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)));
        $button = $this->inlineKeyboard(0)[0][0];
        self::assertSame("🔹 \u{200F}😀 \u{2068}Fast\u{2069}", $button['text']);
        self::assertArrayNotHasKey('icon_custom_emoji_id', $button, 'never the button\'s icon');

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, $tagged)));
        self::assertStringStartsWith("🔹 \u{200F}😀 \u{2068}Fast\u{2069} (۱ از ۲)\n", $this->caption(0));
        self::assertStringNotContainsString('<tg-emoji', $this->caption(0));
    }

    public function testAPremiumEmojiTagInsideAnotherInAConfigsNameIsItsPlainEmojiToo(): void
    {
        // One pass would leave the outer tag whole — and longer than a name is shown, cut in two had it been cut first.
        $nested = 'trojan://p4@z.example.com:443#' . rawurlencode('<tg-emoji emoji-id="5368324170671202286"><tg-emoji emoji-id="5368324170671202287">😀</tg-emoji></tg-emoji> Fast');
        $service = $this->owned('ali_1', [$nested, self::VLESS]);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)));
        $button = $this->inlineKeyboard(0)[0][0];
        self::assertSame("🔹 \u{200F}😀 \u{2068}Fast\u{2069}", $button['text']);
        self::assertArrayNotHasKey('icon_custom_emoji_id', $button, 'never the button\'s icon');

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, $nested)));
        self::assertStringStartsWith("🔹 \u{200F}😀 \u{2068}Fast\u{2069} (۱ از ۲)\n", $this->caption(0));
        self::assertStringNotContainsString('<tg-emoji', $this->caption(0));
    }

    public function testWithoutTheQrCardAConfigIsItsWordsAlone(): void
    {
        $this->withoutQr();
        $service = $this->owned('ali_1', [self::VLESS, self::FLAGGED]);

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::FLAGGED)));

        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame($this->shown("\u{200F}🇩🇪 \u{2068}Berlin\u{2069}", '۲', '۲', self::FLAGGED), $this->params(0)['text']);
        self::assertSame([
            [['text' => self::text(BotText::PagePrev), 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS)]],
            [['text' => self::text(BotText::ConfigsBackButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)]],
            [$this->backTo(SubscriptionHandler::serviceCallback($service->id))],
        ], $this->inlineKeyboard(0), 'no «🖼️ کد QR»');
        self::assertSame([[$this->configButton($service, 0, self::VLESS, "\u{200F}\u{2068}Berlin-VLESS\u{2069}")], [$this->configButton($service, 1, self::FLAGGED, "\u{200F}🇩🇪 \u{2068}Berlin\u{2069}")], [$this->backTo(SubscriptionHandler::serviceCallback($service->id))]], $this->listKeyboard($service), 'nor the QR cards of all under the list');
    }

    public function testAConfigTooLongForACaptionIsItsWordsWithItsQrCardOnAButtonAndOneTooLongForACodeHasNone(): void
    {
        $long = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=ws&path=' . str_repeat('p', 1100) . '#Long';
        $huge = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=ws&path=' . str_repeat('p', 3000) . '#Huge';
        $service = $this->owned('ali_1', [$long, $huge]);

        // A photo shows it, tapped on a card: words cannot be edited into a picture's place.
        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, $long), message: self::onCard()));
        self::assertSame(['deleteMessage', 'sendMessage', 'answerCallbackQuery'], $this->calls());
        self::assertSame($this->shown("\u{200F}\u{2068}Long\u{2069}", '۱', '۲', $long), $this->params(1)['text']);
        self::assertSame([['text' => self::text(BotText::ConfigQrButton), 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG_QR, 0, $long)]], $this->inlineKeyboard(1)[0], 'its QR card a tap away');

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG_QR, 0, $long)));
        self::assertSame(['answerCallbackQuery', 'sendPhoto'], $this->calls(), 'the tap answered first, then the card under the words');
        self::assertSame(['Long', 'config.jpg'], [$this->params(1)['caption'], $this->params(1)['photo']]);

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, $huge)));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertNotContains(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG_QR, 1, $huge), $this->callbacks(0), 'too long for a code: no card to offer');
    }

    public function testAConfigAtItsLongestWithANameAtTheMostShownGoesAloneWithTheScreensButtons(): void
    {
        // ConfigShown around it would pass what one message holds.
        $name = str_repeat('N', 64);
        $prefix = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=xhttp&path=';
        $longest = $prefix . str_repeat('p', ConfigLinks::MAX_LENGTH - strlen($prefix) - strlen($name) - 1) . '#' . $name;
        self::assertSame([$longest], ConfigLinks::clean([$longest]), 'one a panel may give');
        $service = $this->owned('ali_1', [$longest, self::VLESS]);
        $alone = $name . "\n<code>" . htmlspecialchars($longest) . '</code>';

        // Tapped on a card: the card deleted, the config alone sent in its place — with the way on and back.
        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, $longest), message: self::onCard()));
        self::assertSame(['deleteMessage', 'sendMessage', 'answerCallbackQuery'], $this->calls());
        self::assertSame($alone, $this->params(1)['text']);
        self::assertLessThanOrEqual(Limits::MESSAGE, TelegramHtml::visibleLength($this->params(1)['text']));
        self::assertSame([
            [['text' => self::text(BotText::PageNext), 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::VLESS)]],
            [['text' => self::text(BotText::ConfigsBackButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)]],
            [$this->backTo(SubscriptionHandler::serviceCallback($service->id))],
        ], $this->inlineKeyboard(1), 'too long for a code: no card to offer');

        // Tapped on words: edited in.
        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, $longest)));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame($alone, $this->params(0)['text']);
    }

    public function testTheShopsLongerWordingPastWhatOneMessageHoldsLeavesTheConfigAlone(): void
    {
        $this->service(BotTexts::class)->save(BotText::ConfigShown, str_repeat('ک', 800) . "\n\n<code>%config%</code>");
        $long = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=ws&path=' . str_repeat('p', 3300) . '#Long';
        $nameless = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=ws&path=' . str_repeat('q', 3300);
        $service = $this->owned('ali_1', [$long, $nameless]);

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, $long)));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame("Long\n<code>" . htmlspecialchars($long) . '</code>', $this->params(0)['text']);
        self::assertContains(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST), $this->callbacks(0));

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, $nameless)));
        self::assertSame('<code>' . htmlspecialchars($nameless) . '</code>', $this->params(0)['text'], 'one without a name: its code alone');
    }

    public function testACardTelegramRefusesLeavesTheConfigsWordsInItsPlace(): void
    {
        $service = $this->owned('ali_1', [self::VLESS, self::FLAGGED]);
        $logs = $this->logs();
        // Not edited in, nor taken as a photo of its own: a picture Telegram will not have.
        $this->telegram()->fail(400, 'Bad Request: message can\'t be edited');
        $this->telegram()->reply(true);
        $this->telegram()->fail(400, 'Bad Request: wrong file identifier/HTTP URL specified');

        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS)));

        self::assertSame(['editMessageMedia', 'deleteMessage', 'sendPhoto', 'deleteMessage', 'sendMessage', 'answerCallbackQuery'], $this->calls());
        self::assertSame($this->shown("\u{200F}\u{2068}Berlin-VLESS\u{2069}", '۱', '۲', self::VLESS), $this->params(4)['text'], 'the words, the link to copy in them');
        self::assertContains(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST), $this->callbacks(4), 'with the way back');
        self::assertTrue($logs->hasWarningThatContains("Telegram refused the QR card of subscription {$service->id}"));
    }

    public function testAButtonOfAListThatChangedRedrawsTheListAsKeptWithAPopup(): void
    {
        $service = $this->owned('ali_1', [self::VLESS, self::NAMELESS]);

        foreach ([
            'another config at its place' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 1, self::FLAGGED),
            'a place the list no longer has' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 5, self::FLAGGED),
            'its QR card' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG_QR, 1, self::FLAGGED),
        ] as $why => $button) {
            $this->send($this->tap($button));
            self::assertSame(['answerCallbackQuery', 'editMessageText'], $this->calls(), $why);
            self::assertSame([self::text(BotText::ConfigChanged), 'true'], [$this->popup(), $this->params(0)['show_alert'] ?? null], $why);
            self::assertStringContainsString('<code>' . self::NAMELESS . '</code>', $this->params(1)['text'], "{$why}: the list as kept");
        }
        self::assertSame([], FakeProvider::$configsAsked, 'the panel not asked');

        // None kept any more: that they are not available now.
        $service->update(['configs' => null]);
        $this->send($this->tap(SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, 0, self::VLESS)));
        self::assertSame(self::text(BotText::ConfigsUnavailable), $this->params(1)['text']);
    }

    public function testAPanelThatFailsShowsTheConfigsLastKeptOrSaysTheyAreUnavailable(): void
    {
        $kept = $this->owned('ali_1', [self::VLESS]);
        $never = $this->owned('ali_2');
        FakeProvider::$failing[$this->server->id] = ['configsOf' => ConnectionFailure::Timeout];

        $this->send($this->tap(SubscriptionHandler::serviceCallback($kept->id, 'configs')));
        self::assertStringContainsString('<code>' . self::VLESS . '</code>', $this->params(0)['text'], 'the last kept');

        $this->send($this->tap(SubscriptionHandler::serviceCallback($never->id, 'configs')));
        self::assertSame(self::text(BotText::ConfigsUnavailable), $this->params(0)['text']);
        self::assertSame([SubscriptionHandler::serviceCallback($never->id)], $this->callbacks(0), 'back to the screen');
    }

    /**
     * The customer's service on the server, on its panel, its configs as last kept (null: never).
     *
     * @param list<string>|null $configs
     * @param array<string, mixed> $overrides
     */
    private function owned(string $name, ?array $configs = null, array $overrides = []): Subscription
    {
        return $this->mirrored($this->subscription($this->user, $this->plan, $this->server, $name, $overrides + ['configs' => $configs]));
    }

    /** The server's «کانفیگ‌های داخل لینک» from now on. */
    private function linkConfigs(bool $on): void
    {
        $this->server->forceFill(['meta' => ['link_configs' => $on]])->save();
    }

    /** @return list<string> Twelve configs, each long enough that they never fit one message together. */
    private static function longConfigs(): array
    {
        $configs = [];
        foreach (range(1, 12) as $n) {
            $configs[] = sprintf('vless://%08d-4b3d-4e6f-9a10-2c5d7e9f1b3a@de%d.example.com:443?type=ws&security=tls&path=%s#DE-%d', $n, $n, str_repeat('p', 900), $n);
        }

        return $configs;
    }

    /** ConfigShown as the customer reads it: `$name` as the line carries it, its place among how many, the config. */
    private function shown(string $name, string $place, string $count, string $config): string
    {
        return self::text(BotText::ConfigShown, ['config_name' => $name, 'place' => $place, 'count' => $count, 'config' => htmlspecialchars($config)]);
    }

    /** The caption of call `$call`'s picture, edited into the tapped message. */
    private function caption(int $call): string
    {
        $media = json_decode($this->params($call)['media'], true);
        self::assertIsArray($media);
        self::assertIsString($media['caption'] ?? null);

        return $media['caption'];
    }

    /** @return list<list<array<string, mixed>>> The list's buttons as the service's configs are kept now. */
    private function listKeyboard(Subscription $service): array
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::CONFIG_LIST)));

        return $this->inlineKeyboard(0);
    }

    /** @return array<string, mixed> A tapped message that is a picture (a config's QR card). */
    private static function onCard(): array
    {
        return ['photo' => [['file_id' => 'config-card', 'width' => 1024, 'height' => 1024]]];
    }

    /** @return array<string, string> The button of the service's config at `$index`, `$name` as the label carries it. */
    private function configButton(Subscription $service, int $index, string $config, string $name): array
    {
        return ['text' => '🔹 ' . $name, 'callback_data' => SubscriptionHandler::configCallback($service->id, SubscriptionHandler::CONFIG, $index, $config)];
    }

    /** @return array<string, string> «کد QR کانفیگ‌ها» of the service. */
    private function qrAllButton(Subscription $service): array
    {
        return ['text' => self::text(BotText::ConfigsQrButton), 'callback_data' => SubscriptionHandler::serviceCallback($service->id, SubscriptionHandler::QR)];
    }

    /** @return array<string, string> «بازگشت» to `$screen`. */
    private function backTo(string $screen): array
    {
        return ['text' => self::text(BotText::Back), 'callback_data' => $screen];
    }
}
