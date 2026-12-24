<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Enums\SellingSuspension;
use App\Modules\Bots\Models\Bot;
use App\Modules\Discounts\Services\PersonalDiscounts;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Customers\CustomerCards;
use App\Modules\Telegram\Reports\GroupButtons;
use App\Modules\Telegram\Reports\ReceiptReview;
use App\Modules\Telegram\Reports\ReportSender;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Reports\UserManagement;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use Tests\BotTestCase;

/**
 * A customer's card in the report group: «⚙️ مدیریت کاربر» under a newcomer's report posts one under it, `/manage`
 * with a Telegram id, an @username or a number in the shop answers with one; its buttons give or take the admin role
 * and ban or lift the ban — each asked again first —, and switch the customer's groups one by one (each switch naming
 * the state it asks for, so it stands however often it is pressed), every press rewriting the card as the account now
 * stands; the front lists as many groups as fit. Only in the shop's report group, only for its bot admins; never the
 * admin's own account, an agent's nor a seat of the management, never an admin banned nor put in a «همکار» group,
 * never an admin made of someone with their own discount or in a «همکار» group. A customer gone takes their own button
 * off a report — no other — for good.
 */
final class UserManagementTest extends BotTestCase
{
    /** The shop's bot, as a group addresses its commands. */
    private const BOT = 'amo_shop_bot';

    /** A card of the bot's in the group, under which the buttons are pressed. */
    private const CARD = 5252;

    /** @var array<string, int> */
    private array $threads;

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => self::BOT]);
        $this->threads = $this->reportGroup();
        $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $this->ali = $this->customer(['telegram_id' => 7070, 'username' => 'ali']);
    }

    public function testANewcomersReportCarriesTheButtonThatPostsTheirCardUnderIt(): void
    {
        $this->send($this->message('/start', ['from' => ['id' => 8080, 'first_name' => 'Sara']], 8080));
        $sara = User::query()->where('telegram_id', 8080)->sole();
        $report = ReportMessage::query()->where('topic', Topic::Users->value)->sole();
        self::assertSame(UserManagement::buttons($sara->id), (array) $report->keyboard);
        self::assertSame([["um:n:{$sara->id}"]], array_map(static fn(array $row): array => array_column($row, 'callback_data'), (array) $report->keyboard));

        $this->send($this->groupTap("um:n:{$sara->id}", 6161, $this->threads['users']));

        self::assertSame(['sendMessage', 'answerCallbackQuery'], $this->calls());
        $card = $this->params(0);
        self::assertSame('HTML', $card['parse_mode']);
        self::assertSame((string) $this->threads['users'], $card['message_thread_id'], 'in the newcomers\' topic');
        self::assertSame(6161, json_decode($card['reply_parameters'], true)['message_id'], 'under the report');
        self::assertStringStartsWith(implode("\n", [
            "⚙️ <b>مدیریت کاربر</b> · \u{200E}#{$sara->id}",
            '👤 <a href="tg://user?id=8080">Sara</a> · بدون نام کاربری · <code>8080</code>',
        ]), $card['text']);
        self::assertStringEndsWith(implode("\n", [
            '👛 موجودی: ۰ تومان',
            '🛍 سرویس‌ها: ۰ فعال از ۰ · سفارش پرداخت‌شده: ۰',
            '🏷 تخفیف اختصاصی: ندارد',
            '🎖 نقش: مشتری',
            '🚦 وضعیت: فعال',
            '👥 گروه‌ها: ندارد',
        ]), $card['text']);
        self::assertSame([
            "uw:o:{$sara->id}", "us:o:{$sara->id}",
            "ud:o:{$sara->id}", "uo:o:{$sara->id}",
            "uh:o:{$sara->id}", "um:g:{$sara->id}",
            "ua:o:{$sara->id}", "um:r:{$sara->id}",
            "up:o:{$sara->id}",
            "ux:a:{$sara->id}", "um:ps:{$sara->id}:1",
            "um:o:{$sara->id}", "um:b:{$sara->id}",
        ], $this->callbacks(0), 'the sections, the groups and the role, a message and the phone rule\'s excuse, then refresh and the ban — each row\'s first on the right');
    }

    public function testTheCardOpensTheCustomersPrivateChatAndGoesWithoutItWhenTheirPrivacyRefusesTheLink(): void
    {
        $chat = static fn(array $rows): array => array_values(array_filter(array_merge(...$rows), static fn(array $button): bool => ($button['text'] ?? '') === '💬 باز کردن پیوی'));

        $this->send($this->groupText('/manage 7070'));
        self::assertSame([['text' => '💬 باز کردن پیوی', 'url' => 'https://t.me/ali']], $chat($this->inlineKeyboard(0)), 'by his @username');

        $this->customer(['telegram_id' => 8080, 'username' => null, 'first_name' => 'Sara']);
        $this->send($this->groupText('/manage 8080'));
        self::assertSame([['text' => '💬 باز کردن پیوی', 'url' => 'tg://user?id=8080']], $chat($this->inlineKeyboard(0)), 'no @username: by her Telegram id');

        // Her privacy forbids that link: Telegram refuses the card, which goes again without it, once.
        $this->telegram()->fail(400, 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED');
        $this->send($this->groupText('/manage 8080'));
        self::assertSame(['sendMessage', 'sendMessage'], $this->calls());
        self::assertSame([], $chat($this->inlineKeyboard(1)));
        self::assertNotSame([], array_merge(...$this->inlineKeyboard(1)), 'every other button kept');
        $sara = User::query()->where('telegram_id', 8080)->sole();
        $this->telegram()->fail(400, 'Bad Request: BUTTON_USER_PRIVACY_RESTRICTED');
        $this->send($this->press("um:o:{$sara->id}"));
        self::assertSame(['editMessageText', 'editMessageText', 'answerCallbackQuery'], $this->calls(), 'a card rewritten too');
        self::assertSame([], $chat($this->inlineKeyboard(1)));

        $this->send($this->groupText('/manage @boss'));
        self::assertSame([], $chat($this->inlineKeyboard(0)), "not on the admin's own card");
    }

    public function testTheChatButtonGoesOnlyForABadRequestAndIsOnEveryCardWithATelegramAccount(): void
    {
        $chat = static fn(array $rows): array => array_values(array_filter(array_merge(...$rows), static fn(array $button): bool => ($button['text'] ?? '') === '💬 باز کردن پیوی'));
        $byId = [['text' => '💬 باز کردن پیوی', 'url' => 'tg://user?id=8080']];
        $sara = $this->customer(['telegram_id' => 8080, 'username' => null, 'first_name' => 'Sara']);

        // An id Telegram does not know for the link: refused as a bad request too — the card goes again without it, once.
        $this->telegram()->fail(400, 'Bad Request: BUTTON_USER_INVALID');
        $this->send($this->groupText('/manage 8080'));
        self::assertSame(['sendMessage', 'sendMessage'], $this->calls());
        self::assertSame($byId, $chat($this->inlineKeyboard(0)), 'asked with it first');
        self::assertSame([], $chat($this->inlineKeyboard(1)));

        // Nothing to change is no reason to take it off: one rewrite, the button in it.
        $this->telegram()->fail(400, 'Bad Request: message is not modified: specified new message content and reply markup are exactly the same as a current content and reply markup of the message');
        $this->send($this->press("um:o:{$sara->id}"));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'not asked again');
        self::assertSame($byId, $chat($this->inlineKeyboard(0)));

        // A customer without Telegram (a website sign-up): no private chat to open, the card itself all there.
        $web = $this->webCustomer();
        $this->send($this->groupText("/manage #{$web->id}"));
        self::assertSame(['sendMessage'], $this->calls());
        self::assertSame([], $chat($this->inlineKeyboard(0)));
        self::assertContains("um:o:{$web->id}", $this->callbacks(0));

        // An agent's card, locked to reading: the button stays — opening a chat changes nothing of the account.
        $this->agent(overrides: ['telegram_id' => 9292, 'username' => 'agent_reza']);
        $this->send($this->groupText('/manage @agent_reza'));
        self::assertStringEndsWith('🔒 حساب نماینده است؛ فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.', $this->params(0)['text']);
        self::assertSame([['text' => '💬 باز کردن پیوی', 'url' => 'https://t.me/agent_reza']], $chat($this->inlineKeyboard(0)));
    }

    public function testManageFindsTheCustomerByTelegramIdUsernameOrNumberInAnyDigits(): void
    {
        foreach (['/manage 7070', '/manage @ALI', '/manage ali', "/manage #{$this->ali->id}", "/manage \u{200E}#{$this->ali->id}", "/manage \u{200E}@ali", '/manage ۷۰۷۰', '/manage@' . self::BOT . ' 7070'] as $command) {
            $this->send($this->groupText($command));

            self::assertSame(['sendMessage'], $this->calls(), $command);
            self::assertStringStartsWith("⚙️ <b>مدیریت کاربر</b> · \u{200E}#{$this->ali->id}", $this->params(0)['text'], $command);
            self::assertSame(9, json_decode($this->params(0)['reply_parameters'], true)['message_id'], "{$command}: under the command");
        }
    }

    public function testManageSaysHowWhenNothingIsNamedAndWhenNobodyAnswers(): void
    {
        $this->send($this->groupText('/manage'));
        self::assertStringStartsWith("برای مدیریت یک کاربر بنویسید \u{200E}/manage", $this->params(0)['text']);
        self::assertArrayNotHasKey('parse_mode', $this->params(0), 'plain words');

        $this->send($this->groupText('/manage @nobody_here'));
        self::assertSame("کاربری با «\u{2068}@nobody_here\u{2069}» در این فروشگاه پیدا نشد.", $this->params(0)['text']);
    }

    public function testOnlyTheReportGroupsBotAdminsManageAndOnlyThere(): void
    {
        $this->send($this->groupText('/manage 7070', chatId: -1009999));
        self::assertSame([], $this->calls(), 'another group sees no customer');
        $this->send($this->groupText('/manage@another_bot 7070'));
        self::assertSame([], $this->calls(), 'another bot\'s command');

        $this->send($this->groupTap("um:r:{$this->ali->id}", self::CARD, $this->threads['users'], from: 9090));
        self::assertSame(GroupButtons::onlyAdmins('کاربرها را مدیریت کنند'), $this->popup());
        $this->send($this->groupTap("um:rs:{$this->ali->id}:admin", self::CARD, $this->threads['users'], from: 9090));
        self::assertSame(UserRole::Customer, $this->ali->refresh()->role, 'a press is no decision of anyone but a bot admin');

        User::query()->where('telegram_id', self::GROUP_ADMIN)->update(['role' => UserRole::Customer->value]);
        $this->send($this->groupText('/manage 7070'));
        self::assertSame(GroupButtons::onlyAdmins('کاربرها را مدیریت کنند'), $this->params(0)['text'], 'told who may');
    }

    public function testTheRoleIsAskedThenGivenAndTakenBackTheCardFollowing(): void
    {
        $this->send($this->press("um:r:{$this->ali->id}"));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertStringContainsString('❓ <b>مدیر ربات شود؟</b> مدیر ربات با «⚙️ مدیریت» در ربات', $this->params(0)['text']);
        self::assertStringContainsString('با دسترسی مالک', $this->params(0)['text'], 'what it hands over: the owner\'s seat in the bot\'s management');
        self::assertSame(["um:o:{$this->ali->id}", "um:rs:{$this->ali->id}:admin"], $this->callbacks(0), '«انصراف», then «بله» on the right');
        self::assertSame(UserRole::Customer, $this->ali->refresh()->role, 'asked, not made');

        $this->send($this->press("um:rs:{$this->ali->id}:admin"));
        self::assertSame(UserRole::Admin, $this->ali->refresh()->role);
        self::assertStringContainsString("\n🎖 نقش: مدیر ربات\n", $this->params(0)['text']);
        self::assertSame([['🔄 تازه‌سازی']], array_map(static fn(array $row): array => array_column($row, 'text'), array_slice($this->inlineKeyboard(0), -1)), 'an admin is no one to ban');
        self::assertSame('🎖 برداشتن نقش مدیر', $this->inlineKeyboard(0)[3][1]['text']);
        self::assertSame('🎖 مدیر ربات شد.', $this->popup());

        // A card older than the change asks to make him admin again: made what it names, nothing flipped.
        $this->send($this->press("um:rs:{$this->ali->id}:admin"));
        self::assertSame(UserRole::Admin, $this->ali->refresh()->role);

        $this->send($this->press("um:rs:{$this->ali->id}:customer"));
        self::assertSame(UserRole::Customer, $this->ali->refresh()->role);
        self::assertSame('🎖 نقش مدیر برداشته شد.', $this->popup());
    }

    public function testTheBanIsAskedThenMadeAndLiftedAndNoAdminIsBanned(): void
    {
        $this->send($this->press("um:b:{$this->ali->id}"));
        self::assertStringEndsWith('❓ <b>مسدود شود؟</b> ربات به هر پیامش فقط می‌گوید حسابش مسدود شده و کاری برایش انجام نمی‌دهد؛ به وب‌سایت هم نمی‌تواند وارد شود. سرویس‌های فعلی‌اش دست نمی‌خورد.', $this->params(0)['text']);

        $this->send($this->press("um:bs:{$this->ali->id}:banned"));
        self::assertSame(UserStatus::Banned, $this->ali->refresh()->status);
        self::assertStringContainsString("\n🚦 وضعیت: ⛔️ مسدود\n", $this->params(0)['text']);
        self::assertSame('✅ رفع مسدودی', $this->inlineKeyboard(0)[7][1]['text'], 'the last row, beside «🔄 تازه‌سازی»');
        self::assertSame('⛔️ مسدود شد.', $this->popup());

        $this->send($this->press("um:bs:{$this->ali->id}:active"));
        self::assertSame(UserStatus::Active, $this->ali->refresh()->status);

        $other = $this->admin(['telegram_id' => 9191, 'username' => 'sara']);
        $this->send($this->press("um:bs:{$other->id}:banned"));
        self::assertSame(ActorRefusedException::ADMIN_BANNED, $this->popup());
        self::assertSame('true', $this->params(1)['show_alert']);
        self::assertSame(UserStatus::Active, $other->refresh()->status);
    }

    public function testGroupsAreSwitchedOneByOneAndNoAdminIsMadeAColleague(): void
    {
        $this->send($this->press("um:g:{$this->ali->id}"));
        self::assertSame('هنوز گروهی ساخته نشده است؛ در پنل، صفحه «کاربران»، بخش «گروه‌ها» یکی بسازید.', $this->popup());

        $vip = $this->customerGroup('VIP');
        $colleagues = $this->customerGroup('همکاران', [], ['agent_pricing' => true]);
        $this->send($this->press("um:g:{$this->ali->id}"));
        self::assertSame([['▫️ همکاران · همکار', '▫️ VIP'], ['⬅️ بازگشت']], array_map(static fn(array $row): array => array_column($row, 'text'), $this->inlineKeyboard(0)), 'a switch a group, the first on the right');

        self::assertSame(["um:gs:{$this->ali->id}:{$colleagues->id}:1", "um:gs:{$this->ali->id}:{$vip->id}:1", "um:o:{$this->ali->id}"], $this->callbacks(0), 'each switch names the state it asks for');

        $this->send($this->press("um:gs:{$this->ali->id}:{$vip->id}:1"));
        self::assertSame([$vip->id], $this->ali->groups()->get()->modelKeys());
        self::assertSame('✅ به «VIP» اضافه شد.', $this->popup());
        self::assertSame('✅ VIP', $this->inlineKeyboard(0)[0][1]['text'], 'the switches stay, for the next');
        self::assertSame("um:gs:{$this->ali->id}:{$vip->id}:0", $this->callbacks(0)[1]);
        self::assertStringContainsString("\n👥 گروه‌ها: VIP", $this->params(0)['text']);

        $this->send($this->press("um:gs:{$this->ali->id}:{$colleagues->id}:1"));
        $this->send($this->press("um:gs:{$this->ali->id}:{$vip->id}:0"));
        self::assertSame([$colleagues->id], $this->ali->groups()->get()->modelKeys());
        self::assertSame('▫️ از «VIP» برداشته شد.', $this->popup());

        $other = $this->admin(['telegram_id' => 9191, 'username' => 'sara']);
        $this->send($this->press("um:gs:{$other->id}:{$colleagues->id}:1"));
        self::assertSame(ActorRefusedException::ADMIN_TO_AGENT_GROUP, $this->popup());
        self::assertSame([], $other->groups()->get()->modelKeys());
        $this->send($this->press("um:gs:{$other->id}:{$vip->id}:1"));
        self::assertSame([$vip->id], $other->groups()->get()->modelKeys(), 'any other group is fine');
    }

    public function testAGroupSwitchStandsHoweverOftenItIsPressed(): void
    {
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('Gold');
        $this->admin(['telegram_id' => 9191, 'username' => 'sara']);
        $id = $this->ali->id;

        // A double tap, or two admins on the same card: in the group, not in and out again.
        $this->send($this->press("um:gs:{$id}:{$vip->id}:1"));
        $this->send($this->press("um:gs:{$id}:{$vip->id}:1", 9191));
        self::assertSame([$vip->id], $this->ali->groups()->get()->modelKeys());
        self::assertSame('✅ به «VIP» اضافه شد.', $this->popup());

        // Two admins switching two groups on cards drawn before either pressed: each switch stands.
        $this->send($this->press("um:gs:{$id}:{$gold->id}:1", 9191));
        $this->send($this->press("um:gs:{$id}:{$vip->id}:0"));
        $this->send($this->press("um:gs:{$id}:{$vip->id}:0"));
        self::assertSame([$gold->id], $this->ali->groups()->get()->modelKeys());

        foreach (["um:gs:{$id}:{$gold->id}", "um:gs:{$id}:{$gold->id}:2", "um:gs:{$id}:{$gold->id}:0:1"] as $forged) {
            $this->send($this->press($forged));
            self::assertSame(['answerCallbackQuery'], $this->calls(), $forged);
        }
        self::assertSame([$gold->id], $this->ali->groups()->get()->modelKeys());
    }

    public function testTheAdminsRulesHoldWhenTheirRoleIsTakenAndGivenBack(): void
    {
        $sara = $this->admin(['telegram_id' => 9191, 'username' => 'sara']);
        $partners = $this->customerGroup('Partners', [], ['agent_pricing' => true]);

        $this->send($this->press("ud:s:{$sara->id}:50"));
        self::assertSame(ActorRefusedException::ADMIN_DISCOUNT, $this->popup());

        // Taken off, given a discount and the agents' prices as a customer — then not made an admin again here.
        $this->send($this->press("um:rs:{$sara->id}:customer"));
        $this->send($this->press("ud:s:{$sara->id}:50"));
        $this->send($this->press("um:gs:{$sara->id}:{$partners->id}:1"));
        self::assertSame([50, [$partners->id]], [$sara->refresh()->discount_percent, $sara->groups()->get()->modelKeys()]);

        $this->send($this->press("um:rs:{$sara->id}:admin"));
        self::assertSame(ActorRefusedException::ADMIN_WITH_OWN_PRICES, $this->popup());
        self::assertSame('true', $this->params(1)['show_alert']);
        self::assertSame(UserRole::Customer, $sara->refresh()->role);
        self::assertStringContainsString("\n🎖 نقش: مشتری\n", $this->params(0)['text'], 'the card as the account stands');
    }

    public function testTheGroupsLineKeepsTheFrontWithinAMessage(): void
    {
        for ($i = 1; $i <= 150; ++$i) {
            $this->customerGroup(sprintf('گروه شماره %03d با نامی بلند', $i), [$this->ali]);
        }

        $this->send($this->groupText("/manage #{$this->ali->id}"));

        $text = $this->params(0)['text'];
        self::assertSame(1, preg_match('/\n👥 گروه‌ها: (گروه شماره 001 با نامی بلند، گروه شماره 002 [^\n]*) و ([۰-۹]+) گروه دیگر\z/u', $text, $line), 'a few, then how many more');
        self::assertLessThanOrEqual(300, mb_strlen($line[1]));
        self::assertSame(150, substr_count($line[1], 'گروه شماره') + (int) Persian::latinDigits($line[2]), 'every group counted');
        self::assertLessThan(1000, mb_strlen($text));
    }

    public function testTheirOwnAccountAndAnAgentsAreShownNotChanged(): void
    {
        $boss = User::query()->where('telegram_id', self::GROUP_ADMIN)->sole();
        $this->send($this->groupText('/manage @boss'));
        self::assertStringEndsWith("\n\n🔒 حساب خودتان است؛ با مدیر دیگری یا از پنل تغییر می‌کند.", $this->params(0)['text']);
        self::assertSame(["uw:o:{$boss->id}", "us:o:{$boss->id}", "ua:o:{$boss->id}", "uh:o:{$boss->id}", "up:o:{$boss->id}", "um:o:{$boss->id}"], $this->callbacks(0), 'only what reads, and «تازه‌سازی»');

        $this->send($this->press("um:rs:{$boss->id}:customer"));
        self::assertSame(ActorRefusedException::OWN_ACCOUNT, $this->popup());
        self::assertSame(UserRole::Admin, $boss->refresh()->role);

        $agent = $this->agent(overrides: ['telegram_id' => 9292, 'username' => 'agent_reza']);
        $this->send($this->groupText('/manage @agent_reza'));
        self::assertStringContainsString("\n🎖 نقش: مشتری · نماینده\n", $this->params(0)['text']);
        self::assertStringEndsWith('🔒 حساب نماینده است؛ فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.', $this->params(0)['text']);

        $this->send($this->press("um:bs:{$agent->id}:banned"));
        self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $this->popup());
        self::assertSame(UserStatus::Active, $agent->refresh()->status);
    }

    /**
     * A seat of the management that is no admin by role — the owner's linked account, the agent's own in their bot — is
     * the panel's, as UserActions refuses it: its card only reads (a message still goes), and a forged press is refused.
     */
    public function testASeatOfTheManagementIsShownNotChanged(): void
    {
        $this->service(Settings::class)->set(OwnerLinks::IDS, [7005], Bot::MAIN);
        $amir = $this->customer(['telegram_id' => 7005, 'username' => 'amir']);

        $this->send($this->groupText('/manage @amir'));
        self::assertStringEndsWith("\n\n🔒 حساب تلگرام مالک فروشگاه است؛ فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.", $this->params(0)['text']);
        $callbacks = $this->callbacks(0);
        self::assertContains("ux:a:{$amir->id}", $callbacks, 'a message changes nothing of the account');
        foreach (['um:r:', 'um:b:', 'um:g:', 'ud:o:', 'uo:o:'] as $change) {
            self::assertNotContains($change . $amir->id, $callbacks, 'only what reads');
        }

        $this->send($this->press("um:bs:{$amir->id}:banned"));
        self::assertSame(ActorRefusedException::ADMIN_ACCOUNT, $this->popup());
        $this->send($this->press("ud:s:{$amir->id}:10"));
        self::assertSame(ActorRefusedException::ADMIN_ACCOUNT, $this->popup());
        $amir->refresh();
        self::assertSame([UserStatus::Active, 0], [$amir->status, $amir->discount_percent]);

        CurrentBot::run($this->agentBot(), function (): void {
            $agents = $this->customer(['telegram_id' => self::AGENT_TELEGRAM_ID]);
            $admin = $this->admin(['telegram_id' => 9494, 'username' => 'shop_admin']);
            $cards = $this->service(CustomerCards::class);
            self::assertSame('🔒 حساب خود نماینده در این ربات است؛ فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.', $cards->lockOf($agents, $admin));
            try {
                $cards->mayChange($agents, $admin);
                self::fail('the agent\'s own account was changed from the report group');
            } catch (ActorRefusedException $e) {
                self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $e->getMessage());
            }
            try {
                $this->service(PersonalDiscounts::class)->set($agents, Actor::groupAdmin($admin), ['percent' => 10]);
                self::fail('the agent\'s own account was given a discount from the report group');
            } catch (ActorRefusedException $e) {
                self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $e->getMessage());
            }
            self::assertSame(0, $agents->refresh()->discount_percent);
        });
    }

    public function testACustomerGoneMeanwhileTakesTheButtonsAway(): void
    {
        $id = $this->ali->id;
        $admin = User::query()->where('telegram_id', self::GROUP_ADMIN)->sole();
        self::assertSame([], UserManagement::kept($this->service(UserManagement::class)->main($this->ali, $admin)), 'nothing of a card stays: only a report\'s «⚙️ مدیریت کاربر» does');
        $this->ali->delete();

        $this->send($this->press("um:o:{$id}"));
        self::assertSame(['editMessageReplyMarkup', 'answerCallbackQuery'], $this->calls());
        self::assertSame('این کاربر دیگر پیدا نشد.', $this->popup());
    }

    public function testTheyAreExcusedFromThePhoneRuleAndHeldToItAgainTheCardFollowing(): void
    {
        $this->send($this->press("um:ps:{$this->ali->id}:1"));

        self::assertTrue($this->ali->refresh()->phone_exempt);
        self::assertSame('📱 دیگر برای شماره موبایل نگه داشته نمی‌شود.', $this->popup());
        $card = $this->params(0);
        self::assertStringContainsString('📱 موبایل: ثبت نشده · بدون نیاز به شماره', $card['text']);
        self::assertContains("um:ps:{$this->ali->id}:0", $this->callbacks(0), 'the button names the way back');

        // Pressed again from the same (stale) card, it stands: the state the button names, never flipped back.
        $this->send($this->press("um:ps:{$this->ali->id}:1"));
        self::assertTrue($this->ali->refresh()->phone_exempt);

        $this->send($this->press("um:ps:{$this->ali->id}:0"));
        self::assertFalse($this->ali->refresh()->phone_exempt);
        self::assertContains("um:ps:{$this->ali->id}:1", $this->callbacks(0));
    }

    public function testNoAdminsCardOffersThePhoneExcuseNorDoesALockedOne(): void
    {
        $boss = User::query()->where('telegram_id', self::GROUP_ADMIN)->sole();
        $other = $this->admin(['telegram_id' => 9191, 'username' => 'other']);
        $agent = $this->agent(overrides: ['telegram_id' => 9292]);

        foreach ([[$other, 'another admin: the rule never asks them'], [$agent, "an agent's: only what reads"], [$boss, 'their own: only what reads']] as [$user, $why]) {
            $callbacks = array_column(array_merge(...$this->service(UserManagement::class)->main($user, $boss)), 'callback_data');
            self::assertSame([], array_values(array_filter($callbacks, static fn(string $data): bool => str_starts_with($data, 'um:ps:'))), $why);
        }

        $this->send($this->press("um:ps:{$agent->id}:1"));
        self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $this->popup());
        self::assertFalse($agent->refresh()->phone_exempt);
    }

    public function testEveryReportAboutACustomerCarriesTheButtonATransferOneForEach(): void
    {
        $server = $this->fakeServer();
        $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1');
        $sara = $this->customer(['telegram_id' => 8080, 'username' => 'sara']);
        $reports = $this->service(ShopReports::class);

        $reports->serviceClaimed($service);
        self::assertSame(UserManagement::buttons($this->ali->id), ReportMessage::query()->latest('id')->firstOrFail()->keyboard);

        $service->forceFill(['user_id' => $sara->id])->save();
        $reports->serviceTransferred($service->load('user'), $this->ali, Actor::customer($this->ali));
        $row = (array) ReportMessage::query()->latest('id')->firstOrFail()->keyboard;
        self::assertSame(
            [[['⚙️ مدیریت مالک جدید', "um:n:{$sara->id}"], ['⚙️ مدیریت مالک قبلی', "um:n:{$this->ali->id}"]]],
            array_map(static fn(array $buttons): array => array_map(static fn(array $button): array => [$button['text'], $button['callback_data']], $buttons), $row),
            'one row, whose first is read first: on the right',
        );

        $this->send($this->groupTap("um:n:{$sara->id}", 6262, $this->threads['purchases']));
        self::assertStringStartsWith("⚙️ <b>مدیریت کاربر</b> · \u{200E}#{$sara->id}", $this->params(0)['text']);
        self::assertSame([(string) $this->threads['purchases'], 6262], [$this->params(0)['message_thread_id'], json_decode($this->params(0)['reply_parameters'], true)['message_id']], 'under the report, in its topic');
    }

    public function testTheButtonStaysWhenAReportsOtherButtonsGo(): void
    {
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '250000'), $this->cardMethod()));
        $this->service(ReportSender::class)->flush();
        $post = (int) ReportMessage::query()->where('topic', Topic::Receipts->value)->sole()->message_id;
        $manage = UserManagement::buttons($this->ali->id);

        $this->send($this->groupTap("rv:no:{$payment->id}", $post, $this->threads['receipts']));
        self::assertSame($manage, array_slice($this->buttonsUnder($post) ?? [], -1), 'asked why: under the reasons');

        $this->send($this->groupTap("rv:nx:{$payment->id}", $post, $this->threads['receipts']));
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status, 'rejected');
        self::assertSame($manage, $this->buttonsUnder($post), 'decided: only «⚙️ مدیریت کاربر» left');
    }

    public function testACustomerGoneTakesOnlyTheirButtonOffAReport(): void
    {
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '250000'), $this->cardMethod()));
        $this->service(ReportSender::class)->flush();
        $post = (int) ReportMessage::query()->where('topic', Topic::Receipts->value)->sole()->message_id;
        $id = $this->ali->id;
        User::query()->whereKey($id)->delete();

        $this->send($this->groupTap("um:n:{$id}", $post, $this->threads['receipts']));
        self::assertSame('این کاربر دیگر پیدا نشد.', $this->popup());
        self::assertSame(ReceiptReview::buttons($payment->id), $this->buttonsUnder($post), 'the receipt\'s own buttons stay');
    }

    public function testACustomerGoneTakesOnlyTheirButtonOffATransferReport(): void
    {
        $server = $this->fakeServer();
        $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1');
        $sara = $this->customer(['telegram_id' => 8080, 'username' => 'sara']);
        $service->forceFill(['user_id' => $sara->id])->save();
        $this->service(ShopReports::class)->serviceTransferred($service->load('user'), $this->ali, Actor::customer($this->ali));
        $this->service(ReportSender::class)->flush();
        $report = ReportMessage::query()->latest('id')->firstOrFail();
        $post = (int) $report->message_id;
        $id = $this->ali->id;
        User::query()->whereKey($id)->delete();

        $this->send($this->groupTap("um:n:{$id}", $post, $this->threads[$report->topic->value]));

        $saras = [[UserManagement::button($sara->id, '⚙️ مدیریت مالک جدید')]];
        self::assertSame($saras, $this->buttonsUnder($post), "the new owner's button stays, on the row they shared");
        self::assertSame($saras, $report->refresh()->keyboard, "and in the report's record");
    }

    public function testAGoneCustomersButtonStaysGoneWhenAFollowUpClearsTheReportsButtons(): void
    {
        $close = InlineKeyboard::make()->row(InlineKeyboard::callback('بستن', 'tc:c:1'))->build()['inline_keyboard'];
        ReportMessage::query()->create(['topic' => Topic::Tickets, 'priority' => Topic::Tickets->priority(), 'text' => 'تیکت', 'keyboard' => [...$close, ...UserManagement::buttons($this->ali->id)], 'ref' => 'ticket:1']);
        $this->service(ReportSender::class)->flush();
        $post = (int) ReportMessage::query()->where('ref', 'ticket:1')->value('message_id');
        $id = $this->ali->id;
        User::query()->whereKey($id)->delete();
        $this->send($this->groupTap("um:n:{$id}", $post, $this->threads['tickets']));
        self::assertSame($close, $this->buttonsUnder($post));

        ReportMessage::query()->create(['topic' => Topic::Tickets, 'priority' => Topic::Tickets->priority(), 'text' => 'بسته شد', 'reply_ref' => 'ticket:1', 'clears_buttons' => true]);
        $this->telegram()->reset();
        $this->service(ReportSender::class)->flush();

        self::assertSame([], $this->buttonsUnder($post), 'cleared: no «⚙️ مدیریت کاربر» of theirs brought back from the record');
    }

    public function testTheAgentsSellingStoppedAndOpenedAgainCarryTheirButton(): void
    {
        $agent = $this->agent(overrides: ['telegram_id' => 9292]);
        $bot = $agent->ownBot ?? self::fail('no shop');
        $reports = $this->service(ShopReports::class);

        $reports->agencySuspended($bot, SellingSuspension::Expired);
        $reports->agencyResumed($bot);

        $keyboards = ReportMessage::query()->where('topic', Topic::Agency->value)->oldest('id')->get()->map(static fn(ReportMessage $report): ?array => $report->keyboard)->all();
        self::assertSame([UserManagement::buttons($agent->id), UserManagement::buttons($agent->id)], $keyboards, 'stopped, then open again');
    }

    /** The tests' own press (BotTestCase::groupTap()): it carries the buttons as the bot last set them, steps before. */
    public function testAPressCarriesTheButtonsAnEarlierStepSet(): void
    {
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '250000'), $this->cardMethod()));
        $this->service(ReportSender::class)->flush();
        $post = (int) ReportMessage::query()->where('topic', Topic::Receipts->value)->sole()->message_id;
        $this->send($this->groupTap("rv:no:{$payment->id}", $post, $this->threads['receipts']));
        $asked = $this->buttonsUnder($post);
        self::assertNotNull($asked);
        $this->send($this->groupText('/manage @ali'));

        $press = $this->groupTap("rv:no:{$payment->id}", $post, $this->threads['receipts']);
        self::assertSame($asked, $press->raw['callback_query']['message']['reply_markup']['inline_keyboard'] ?? null, 'as the first step left them, not as the report went out');
    }

    /** A press on the card's buttons, by the report group's bot admin. */
    private function press(string $data, int $from = self::GROUP_ADMIN): Update
    {
        return $this->groupTap($data, self::CARD, $this->threads['users'], $from);
    }
}
