<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\Websites;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use Tests\BotTestCase;

/**
 * «🌐 تنظیمات وب‌سایت» in the bot (Telegram\Admin\Sections\Panel\Website): its sections as cards saved a field at a time
 * through PATCH /website — a switch the API refuses said in a popup, the store key renewed on a yes, a secret typed and
 * never shown back, a staff grant switched —, the captcha's described form as a draft saved whole; the owner's and an
 * agent's, and a shop's admin's as theirs.
 */
final class PanelWebsiteTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testTheOwnerSetsTheConnectionAndRenewsTheStoreKeyOnAYes(): void
    {
        $this->tapAs(Nav::to('hc'));
        self::assertContains(Nav::to('ws'), $this->callbacks(0), 'the website on the settings menu');

        $this->tapAs(Nav::to('ws'));
        self::assertStringContainsString('تنظیمات وب‌سایت', $this->said()[0]);
        self::assertContains(Nav::to('wsc'), $this->callbacks(0));
        self::assertContains(Nav::to('wss'), $this->callbacks(0));

        $this->tapAs(Nav::to('wsc', 'e', 0));
        self::assertSame(Websites::URL_NEEDED, $this->popup(), 'switched on without an address: the API\'s refusal');
        self::assertFalse($this->site()->enabled);

        $this->tapAs(Nav::to('wsc', 'e', 1));
        self::assertStringContainsString('آدرس وب‌سایت', $this->said()[0], 'the address asked');
        $this->send($this->message('https://shop.example', chat: self::OWNER));
        self::assertSame('https://shop.example', $this->site()->url);
        self::assertStringContainsString('ذخیره شد', implode("\n", $this->said()));

        $this->tapAs(Nav::to('wsc', 'e', 0));
        self::assertTrue($this->site()->enabled, 'on, now that it has an address');

        $key = $this->site()->key;
        self::assertStringContainsString($key, $this->said()[0], 'the store key to hand over');
        $this->tapAs(Nav::to('wsc', 'key'));
        $yes = $this->marked(Nav::to('wsc', 'rekey'));
        self::assertSame($key, $this->site()->key, 'asked first');
        $this->send($this->tap($yes, chat: self::OWNER, message: ['message_id' => 41]));
        self::assertStringContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertSame($key, $this->site()->key, 'its very yes, in a message left from before: no new key');
        $this->tapAs($yes);
        $new = $this->site()->key;
        self::assertNotSame($key, $new, 'a new key');
        self::assertStringContainsString($new, $this->said()[0]);
        $this->tapAs($yes);
        self::assertSame($new, $this->site()->key, 'tapped twice, one new key: the address handed over still works');
    }

    /** Two of them at the same question: the second yes is of a key gone since, and the one the first handed over stays. */
    public function testAKeyRenewedByAnotherAdminMeanwhileIsNotRenewedAgain(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->tapAs(Nav::to('wsc', 'key'));
        $owners = $this->marked(Nav::to('wsc', 'rekey'));
        $this->send($this->tap(Nav::to('wsc', 'key'), chat: 7100));
        $this->send($this->tap($this->marked(Nav::to('wsc', 'rekey')), chat: 7100));
        $new = $this->site()->key;

        $this->tapAs($owners);
        self::assertSame(Words::CHANGED_SINCE, $this->popup());
        self::assertSame($new, $this->site()->key);
        self::assertStringContainsString($new, $this->lastSaid(), 'the key in force');
    }

    /** What is no web address a browser's request comes from is asked again: another scheme, a login in it, two lines. */
    public function testWhatIsNoWebAddressIsAskedAgain(): void
    {
        $this->tapAs(Nav::to('wsc', 'e', 'url'));
        foreach (['shop.example', 'javascript:alert(1)', 'ftp://shop.example', 'https://', 'https://root:s3cret@shop.example', "https://shop.example\nhttps://evil.example", 'https://shop.example/?a=1', 'https://shop.example/' . str_repeat('a', 255)] as $typed) {
            $this->sayAs($typed);
            self::assertStringContainsString('⚠️', $this->lastSaid(), $typed);
            self::assertStringContainsString('✍️', $this->lastSaid(), "{$typed}: asked again");
            self::assertStringNotContainsString('s3cret', $this->lastSaid());
            self::assertNull($this->site()->url, $typed);
        }
        $this->sayAs(' https://shop.example:۸۴۴۳/ ');
        self::assertSame('https://shop.example:8443', $this->site()->url);

        $this->tapAs(Nav::to('wsc', 'e', 'origins'));
        $this->sayAs("http://localhost:3000\nhttps://root:s3cret@evil.example");
        self::assertStringContainsString('⚠️', $this->lastSaid());
        self::assertSame([], $this->site()->origins ?? [], 'the list whole or none');
    }

    /** Email and SMS are set up by the owner themselves alone: an admin with their seat is told so, not sent to a card they have not. */
    public function testAnAdminIsToldEmailAndSmsAreTheOwnersToSetUp(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        foreach (['wsp' => 'تنظیمات پنل › پیامک', 'wse' => 'تنظیمات پنل › ایمیل'] as $screen => $where) {
            $this->tapAs(Nav::to($screen));
            self::assertStringContainsString($where, $this->said()[0], 'the owner: where to fix it');
            $this->send($this->tap(Nav::to($screen), chat: 7100));
            self::assertStringContainsString('مالک فروشگاه', $this->said()[0], 'an admin: whose it is');
            self::assertStringNotContainsString($where, $this->said()[0]);
        }
    }

    public function testASecretTypedIsNeverShownBackAndAGrantIsSwitchedAlone(): void
    {
        $this->tapAs(Nav::to('wst'));
        self::assertStringContainsString('BotFather', $this->said()[0], 'the steps in BotFather');

        $this->tapAs(Nav::to('wst', 'e', 2));
        $this->send($this->message('client-SECRET-42', chat: self::OWNER));
        self::assertTrue($this->site()->hasTelegramSecret());
        self::assertSame('client-SECRET-42', $this->site()->telegramClientSecret());
        self::assertStringNotContainsString('client-SECRET-42', implode("\n", $this->said()), 'never shown back');
        self::assertContains('deleteMessage', $this->calls(), 'the typed secret taken out of the chat');

        $this->tapAs(Nav::to('wst', 'x', 2));
        self::assertFalse($this->site()->hasTelegramSecret(), 'emptied');

        $this->tapAs(Nav::to('wss'));
        self::assertStringContainsString('دو مدیر این کارها را برای هم انجام می‌دهند', $this->said()[0], 'the panel\'s warning');
        self::assertStringContainsString('رسیدها و روش‌های پرداخت مشتری', $this->said()[0] . implode("\n", $this->buttonLabels(0)), 'the payments grant named for all it gives: receipts at once and each method\'s allow and block lists');
        self::assertStringNotContainsString('رد یکجای رسیدها', $this->said()[0] . implode("\n", $this->buttonLabels(0)));
        $this->tapAs(Nav::to('wss', 'e', 3));
        self::assertSame(['wallet'], $this->site()->staffGrants());
        $this->tapAs(Nav::to('wss', 'e', 2));
        self::assertSame(['catalog', 'wallet'], $this->site()->staffGrants(), 'in the grants\' order');
    }

    public function testTheCaptchaIsADraftSavedWholeWithItsRefusalsUnderEachField(): void
    {
        $this->tapAs(Nav::to('wse'));
        self::assertContains(Nav::to('wsk'), $this->callbacks(0), 'the captcha under email sign-in, as the panel has it');

        $this->tapAs(Nav::to('wsk', 'd'));
        self::assertStringContainsString('Cloudflare Turnstile', $this->said()[0]);
        $this->tapAs(Nav::to('wsk', 'dv', 1));
        self::assertStringContainsString('Site Key', $this->said()[0]);
        self::assertStringContainsString('ذخیره نشده', $this->said()[0], 'a draft until it is saved');
        self::assertNull($this->site()->captchaDriver());
        // One help folded away: the fields' hints, then the note for the site's developer.
        self::assertSame(1, substr_count($this->said()[0], '<blockquote expandable>'), 'one «❔» help');
        self::assertMatchesRegularExpression('~<blockquote expandable>❔ [^<]*<b>Cloudflare Turnstile</b>.*<b>Site Key</b>: عمومی است.*/captcha/verify.*</blockquote>~su', $this->said()[0]);

        $this->tapAs(Nav::to('wsk', 'save'));
        self::assertNotNull($this->popup(), 'refused');
        self::assertStringContainsString('⚠️', $this->said()[0], 'each refusal under its field');
        self::assertNull($this->site()->captchaDriver());

        $this->tapAs(Nav::to('wsk', 'e', 0));
        $this->send($this->message('0x4AAAAAAAsite', chat: self::OWNER));
        $this->tapAs(Nav::to('wsk', 'e', 1));
        $this->send($this->message('0x4AAAAAAAsecret', chat: self::OWNER));
        self::assertStringNotContainsString('0x4AAAAAAAsecret', implode("\n", $this->said()));
        self::assertStringContainsString('تازه نوشته شده', implode("\n", $this->said()));

        $this->tapAs(Nav::to('wsk', 'save'));
        self::assertSame('turnstile', $this->site()->captchaDriver());
        self::assertSame(['site_key' => '0x4AAAAAAAsite', 'secret_key' => '0x4AAAAAAAsecret'], $this->site()->captchaConfig());
        self::assertStringNotContainsString('ذخیره نشده', $this->said()[0], 'saved: the draft gone');
    }

    public function testAnAgentSetsTheirOwnWebsiteAndTheMainShopsAdminTheMainOne(): void
    {
        $bot = $this->agentBot();
        $this->sendTo($bot, $this->tap(Nav::to('hc'), chat: self::AGENT_TELEGRAM_ID));
        self::assertContains(Nav::to('ws'), $this->callbacks(0));
        self::assertContains(Nav::to('ma'), $this->callbacks(0));

        $this->sendTo($bot, $this->tap(Nav::to('wsg', 'e', 0), chat: self::AGENT_TELEGRAM_ID));
        $this->sendTo($bot, $this->message('1234567890-abc123.apps.googleusercontent.com', chat: self::AGENT_TELEGRAM_ID));
        self::assertSame('1234567890-abc123.apps.googleusercontent.com', Website::query()->withoutGlobalScopes()->where('bot_id', $bot->id)->sole()->googleClientId(), 'their shop\'s website');
        self::assertNull(Website::query()->first()?->googleClientId(), 'not the main shop\'s');

        // Their key is their own to renew: the main shop's stays.
        $this->tapAs(Nav::to('ws'));
        $keys = fn(): array => Website::query()->withoutGlobalScopes()->orderBy('bot_id')->pluck('key', 'bot_id')->all();
        $before = $keys();
        $this->sendTo($bot, $this->tap(Nav::to('wsc', 'key'), chat: self::AGENT_TELEGRAM_ID));
        $this->sendTo($bot, $this->tap($this->marked(Nav::to('wsc', 'rekey')), chat: self::AGENT_TELEGRAM_ID));
        self::assertSame([$bot->id], array_keys(array_diff_assoc($keys(), $before)));

        // The main shop's admin: the main shop's website, as the owner sets it.
        $staff = $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->send($this->tap(Nav::to('wsc', 'e', 1), chat: 7100));
        self::assertStringContainsString('آدرس وب‌سایت', $this->said()[0], 'the address asked, not the home');
        $this->send($this->message('https://shop.example', chat: 7100));
        $this->send($this->tap(Nav::to('wsc', 'e', 0), chat: 7100));
        self::assertSame(['https://shop.example', true], [$this->site()->url, $this->site()->enabled], 'through the panel\'s route');

        $seat = $this->service(AdminSeats::class)->of($staff);
        self::assertNotNull($seat);
        $this->service(PanelBridge::class)->for($seat)->patch('/website', ['enabled' => false]);
        self::assertFalse($this->site()->enabled, 'the door lets them in');
        self::assertNull(Website::query()->withoutGlobalScopes()->where('bot_id', $bot->id)->sole()->url, 'the agent\'s website as it was');
    }

    private function site(): Website
    {
        return Website::query()->sole();
    }
}
