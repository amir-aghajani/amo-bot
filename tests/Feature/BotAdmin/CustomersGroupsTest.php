<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Telegram\Admin\Sections\Customers\GroupScreen;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Services\CustomerGroups;
use App\Support\Validation;
use Tests\BotTestCase;

/**
 * «👥 گروه‌های کاربران» in the bot's management: the groups in the admin's order with their members, a group added (its
 * name typed, «همکار» switched on the form), renamed, switched, moved and deleted — asked first, saying what it does to
 * the cards shown to it among other groups — through the panel's
 * routes; its customers on the users list; a shop's admin changing them as the owner does, but for «همکار» prices of
 * their own account; «زیرمجموعه‌ها هم عضو شوند» kept by a rename or «همکار», long names cut before the members and
 * marks are, and a group deleted while a customer's groups are open said over them.
 */
final class CustomersGroupsTest extends BotTestCase
{
    private const STAFF = 7100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testManyGroupsGoByPagesInTheirPickers(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $groups = array_map(fn(int $n): CustomerGroup => $this->customerGroup('گروه ' . $n), range(1, 110));
        $last = $groups[109];

        // Telegram takes at most 100 buttons a message: a page of them, and the way to the next.
        $this->send($this->tap(Nav::to('usg', 'show', $ali->id), chat: self::OWNER));
        self::assertLessThan(100, count($this->windowButtons()));
        self::assertNotContains(Nav::to('usg', 'sw', $ali->id, $last->id, 1), $this->windowButtons());
        self::assertContains(Nav::to('usg', 'pg', $ali->id, 2), $this->windowButtons(), 'the next page');
        $this->send($this->tap(Nav::to('usg', 'pg', $ali->id, 3), chat: self::OWNER));
        $this->send($this->tap(Nav::to('usg', 'sw', $ali->id, $last->id, 1), chat: self::OWNER));
        self::assertTrue($ali->groups()->whereKey($last->id)->exists());
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $last->id, 0), $this->windowButtons(), 'still on the page it was switched on');
        self::assertStringNotContainsString('گروه 110', $this->screen(), 'said by its switch on this page, not again');
        $this->send($this->tap(Nav::to('usg', 'pg', $ali->id, 1), chat: self::OWNER));
        self::assertStringContainsString('عضو ۱ · در صفحه‌های دیگر: گروه 110', $this->screen(), 'a page shows some switches: the groups they are in elsewhere named');

        $this->send($this->tap(Nav::to('usf', 'show', 'g'), chat: self::OWNER));
        self::assertLessThan(100, count($this->windowButtons()));
        self::assertContains(Nav::to('usf', 'show', 'g', 2), $this->windowButtons());
        $this->send($this->tap(Nav::to('usf', 'show', 'g', 3), chat: self::OWNER));
        self::assertContains(Nav::to('usf', 'g', $last->id), $this->windowButtons());
    }

    public function testTheOwnerAddsAPartnerGroupThenRenamesMovesAndDeletesIt(): void
    {
        $this->owner(UserRole::Admin);
        $vip = $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('hs'), chat: self::OWNER));
        self::assertContains(Nav::to('ug'), $this->windowButtons(), 'in the shop menu');
        $this->send($this->tap(Nav::to('ug'), chat: self::OWNER));
        self::assertContains(Nav::to('ugv', 'show', $vip->id), $this->windowButtons());

        $this->send($this->tap(Nav::to('ug', 'add', 'new'), chat: self::OWNER));
        $this->send($this->message('همکاران', chat: self::OWNER));
        self::assertStringContainsString('همکاران', $this->screen());
        self::assertContains(Nav::to('ug', 'ap', 1), $this->windowButtons(), 'the switch carries what it sets');
        $this->send($this->tap(Nav::to('ug', 'ap', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('ug', 'ap', 1), chat: self::OWNER));
        self::assertContains(Nav::to('ug', 'ap', 0), $this->windowButtons(), 'a second tap of a stale button sets it the same');
        self::assertSame(1, CustomerGroup::query()->count(), 'nothing added before «✔️»');
        $this->send($this->tap(Nav::to('ug', 'make'), chat: self::OWNER));
        $partners = CustomerGroup::query()->where('name', 'همکاران')->sole();
        self::assertTrue($partners->agent_pricing, 'switched on the form');
        self::assertContains(Nav::to('ugv', 'up', $partners->id, 2), $this->windowButtons(), 'its own screen, last in order');

        $this->send($this->tap(Nav::to('ugv', 'up', $partners->id, 2), chat: self::OWNER));
        self::assertSame([$partners->id, $vip->id], CustomerGroup::query()->oldest('sort')->pluck('id')->all());

        $this->send($this->tap(Nav::to('ugv', 'name', $partners->id), chat: self::OWNER));
        $this->send($this->message('VIP', chat: self::OWNER));
        self::assertStringContainsString('گروهی با این نام وجود دارد', $this->screen(), 'the panel\'s own check, the question waiting');
        $this->send($this->message('همکاران ویژه', chat: self::OWNER));
        self::assertSame('همکاران ویژه', $partners->refresh()->name);

        $this->send($this->tap(Nav::to('ugv', 'ap', $partners->id, 0), chat: self::OWNER));
        self::assertFalse($partners->refresh()->agent_pricing);
        $this->send($this->tap(Nav::to('ugv', 'ap', $partners->id, 0), chat: self::OWNER));
        self::assertFalse($partners->refresh()->agent_pricing, 'a double tap does not switch it back on');
        self::assertNull($this->popup(), 'nor says it switched it off again');

        $this->send($this->tap(Nav::to('ugv', 'del', $partners->id), chat: self::OWNER));
        self::assertStringContainsString('هیچ مشتری‌ای در این گروه نیست', $this->screen());
        self::assertStringContainsString('کارتی از روش‌های کارت به کارت که برای این گروه و گروه‌های دیگر است، بعد از حذف فقط به مشتری‌های آن گروه‌های دیگر نشان داده می‌شود', $this->screen(), 'what it does to the cards, as the panel says');
        self::assertStringContainsString('این گروه حذف شود؟', $this->screen());
        $this->send($this->tap($this->marked(Nav::to('ugv', 'gone', $partners->id)), chat: self::OWNER));
        self::assertNull(CustomerGroup::query()->find($partners->id));
    }

    public function testAGroupsCustomersOpenOnTheUsersList(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $sara = $this->customer(['telegram_id' => 2222, 'first_name' => 'Sara']);
        $vip = $this->customerGroup('VIP', [$ali]);
        // The users list left searched and narrowed by a pill: the group's customers are shown whole all the same.
        $this->send($this->tap(Nav::to('us', 'f', 'status', 'banned'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('us', 'search'), chat: self::OWNER));
        $this->send($this->message('sara', chat: self::OWNER));

        $this->send($this->tap(Nav::to('ugv', 'users', $vip->id), chat: self::OWNER));
        self::assertStringContainsString('۱ کاربر · گروه: ' . Fmt::name('VIP'), $this->screen(), 'as many as the group\'s card counts');
        self::assertStringNotContainsString('«sara»', $this->screen());
        self::assertContains(Nav::to('usv', 'show', $ali->id), $this->windowButtons());
        self::assertNotContains(Nav::to('usv', 'show', $sara->id), $this->windowButtons());
    }

    public function testACustomersGroupsOpenOnTheirOwnFirstPage(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $sara = $this->customer(['telegram_id' => 2222, 'first_name' => 'Sara']);
        $groups = array_map(fn(int $n): CustomerGroup => $this->customerGroup('گروه ' . $n), range(1, 50));

        $this->send($this->tap(Nav::to('usg', 'pg', $ali->id, 2), chat: self::OWNER));
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $groups[49]->id, 1), $this->windowButtons(), 'Ali\'s second page');
        $this->send($this->tap(Nav::to('usg', 'show', $sara->id), chat: self::OWNER));
        self::assertContains(Nav::to('usg', 'sw', $sara->id, $groups[0]->id, 1), $this->windowButtons(), 'Sara\'s groups from their first page');
        $this->send($this->tap(Nav::to('usg', 'show', $ali->id), chat: self::OWNER));
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $groups[0]->id, 1), $this->windowButtons());
    }

    public function testAShopsAdminChangesTheGroupsAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => self::STAFF, 'first_name' => 'Staff', 'role' => UserRole::Admin]);
        $vip = $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('ug'), chat: self::STAFF));
        self::assertContains(Nav::to('ugv', 'show', $vip->id), $this->windowButtons());
        self::assertContains(Nav::to('ug', 'add', 'new'), $this->windowButtons(), 'no grant of the catalogue asked');
        $this->send($this->tap(Nav::to('ugv', 'show', $vip->id), chat: self::STAFF));
        self::assertContains(Nav::to('ugv', 'del', $vip->id), $this->windowButtons());

        $this->send($this->tap(Nav::to('ugv', 'ap', $vip->id, 1), chat: self::STAFF));
        self::assertTrue($vip->refresh()->agent_pricing, 'made a «همکار» group');
        $this->send($this->tap(Nav::to('ugv', 'del', $vip->id), chat: self::STAFF));
        $this->send($this->tap($this->marked(Nav::to('ugv', 'gone', $vip->id)), chat: self::STAFF));
        self::assertNull(CustomerGroup::query()->find($vip->id), 'deleted through the panel\'s route');
    }

    public function testAnAdminsOwnAccountIsPutInNoPartnerGroupByThemselves(): void
    {
        $staff = $this->customer(['telegram_id' => self::STAFF, 'first_name' => 'Staff', 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7200, 'first_name' => 'Reza', 'role' => UserRole::Admin]);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $vip = $this->customerGroup('VIP');
        $partners = $this->customerGroup('همکاران', overrides: ['agent_pricing' => true]);
        $wholesale = $this->customerGroup('عمده', [$staff], ['agent_pricing' => true]);
        $note = 'این حساب خود شماست؛ گذاشتنش در گروه «همکار» با مدیر دیگری است.';

        $this->send($this->tap(Nav::to('usg', 'show', $staff->id), chat: self::STAFF));
        self::assertContains(Nav::to('usg', 'sw', $staff->id, $vip->id, 1), $this->windowButtons(), 'a plain group still switches');
        self::assertNotContains(Nav::to('usg', 'sw', $staff->id, $partners->id, 1), $this->windowButtons(), 'a «همکار» group they are not in: another admin\'s');
        self::assertContains(Nav::to('usg', 'sw', $staff->id, $wholesale->id, 0), $this->windowButtons(), 'one they are in: leaving it stays');
        self::assertStringContainsString('۳ گروه · عضو ۱', $this->screen(), 'every group counted');
        self::assertStringContainsString($note, $this->screen());

        $this->send($this->tap(Nav::to('usg', 'sw', $staff->id, $vip->id, 1), chat: self::STAFF));
        self::assertTrue($staff->groups()->whereKey($vip->id)->exists(), 'a switch kept is one the server takes');
        $this->send($this->tap(Nav::to('usg', 'sw', $staff->id, $partners->id, 1), chat: self::STAFF));
        self::assertSame(ActorRefusedException::OWN_PRICES, $this->popup(), 'the one left out, pressed all the same');
        self::assertFalse($staff->groups()->whereKey($partners->id)->exists());

        $this->send($this->tap(Nav::to('usg', 'show', $staff->id), chat: 7200));
        self::assertContains(Nav::to('usg', 'sw', $staff->id, $partners->id, 1), $this->windowButtons(), 'another admin puts them in it');
        self::assertStringNotContainsString('خود شماست', $this->screen());

        $this->send($this->tap(Nav::to('usg', 'show', $ali->id), chat: self::STAFF));
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $partners->id, 1), $this->windowButtons(), 'another customer\'s, every switch');
        self::assertStringNotContainsString('خود شماست', $this->screen());
    }

    public function testAGroupAnAdminIsInIsMadeAPartnerGroupByAnotherAdmin(): void
    {
        $staff = $this->customer(['telegram_id' => self::STAFF, 'first_name' => 'Staff', 'role' => UserRole::Admin]);
        $this->customer(['telegram_id' => 7200, 'first_name' => 'Reza', 'role' => UserRole::Admin]);
        $vip = $this->customerGroup('VIP', [$staff]);
        $gold = $this->customerGroup('طلایی');
        $partners = $this->customerGroup('همکاران', [$staff], ['agent_pricing' => true]);
        $note = 'حساب خود شما در این گروه است؛ روشن کردن «همکار» آن با مدیر دیگری است.';

        $this->send($this->tap(Nav::to('ugv', 'show', $vip->id), chat: self::STAFF));
        self::assertNotContains(Nav::to('ugv', 'ap', $vip->id, 1), $this->windowButtons(), '«همکار» on: another admin\'s');
        self::assertContains(Nav::to('ugv', 'name', $vip->id), $this->windowButtons(), 'renaming stays');
        self::assertContains(Nav::to('ugv', 'del', $vip->id), $this->windowButtons(), 'and deleting');
        self::assertStringContainsString($note, $this->screen());
        $this->send($this->tap(Nav::to('ugv', 'ap', $vip->id, 1), chat: self::STAFF));
        self::assertSame(ActorRefusedException::OWN_PRICES, $this->popup(), 'pressed all the same');
        self::assertFalse($vip->refresh()->agent_pricing);

        $this->send($this->tap(Nav::to('ugv', 'show', $gold->id), chat: self::STAFF));
        self::assertContains(Nav::to('ugv', 'ap', $gold->id, 1), $this->windowButtons(), 'a group they are not in');
        self::assertStringNotContainsString('خود شماست', $this->screen());
        $this->send($this->tap(Nav::to('ugv', 'show', $partners->id), chat: self::STAFF));
        self::assertContains(Nav::to('ugv', 'ap', $partners->id, 0), $this->windowButtons(), 'a «همکار» one they are in is still switched off');
        self::assertStringNotContainsString('خود شماست', $this->screen());

        $this->send($this->tap(Nav::to('ugv', 'name', $vip->id), chat: self::STAFF));
        $this->send($this->message('VIP ویژه', chat: self::STAFF));
        self::assertSame(['VIP ویژه', false], [$vip->refresh()->name, $vip->agent_pricing], 'renamed by them, «همکار» left off');

        $this->send($this->tap(Nav::to('ugv', 'show', $vip->id), chat: 7200));
        self::assertContains(Nav::to('ugv', 'ap', $vip->id, 1), $this->windowButtons(), 'another admin switches it');
        self::assertStringNotContainsString('خود شماست', $this->screen());
    }

    public function testANewGroupTakesReferralsInWhenSwitchedOnTheForm(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('ug', 'add', 'new'), chat: self::OWNER));
        $this->send($this->message('دعوتی‌ها', chat: self::OWNER));
        self::assertStringContainsString('زیرمجموعه‌ها هم عضو شوند: <b>⏸ خاموش</b>', $this->screen());
        self::assertStringContainsString('مدیران ربات و نماینده‌ها این‌طور عضو نمی‌شوند', $this->screen(), 'what it does, said on the form');
        self::assertContains(Nav::to('ug', 'rf', 1), $this->windowButtons(), 'beside «همکار», carrying what it sets');
        self::assertContains(Nav::to('ug', 'ap', 1), $this->windowButtons());
        $this->send($this->tap(Nav::to('ug', 'rf', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('ug', 'rf', 1), chat: self::OWNER));
        self::assertContains(Nav::to('ug', 'rf', 0), $this->windowButtons(), 'a second tap of a stale button sets it the same');
        $this->send($this->tap(Nav::to('ug', 'make'), chat: self::OWNER));
        $group = CustomerGroup::query()->where('name', 'دعوتی‌ها')->sole();
        self::assertTrue($group->with_referrals);
        self::assertFalse($group->agent_pricing);
        self::assertStringContainsString('زیرمجموعه‌ها هم عضو شوند: <b>🟢 روشن</b>', $this->screen(), 'its state on its own screen');

        $this->send($this->tap(Nav::to('ug'), chat: self::OWNER));
        self::assertContains('دعوتی‌ها · ۰ نفر · 🔗 با زیرمجموعه‌ها', $this->buttonLabels($this->buttonsCall()), 'marked on the list');

        // The next group's form starts with the switch off again.
        $this->send($this->tap(Nav::to('ug', 'add', 'new'), chat: self::OWNER));
        $this->send($this->message('بعدی', chat: self::OWNER));
        self::assertContains(Nav::to('ug', 'rf', 1), $this->windowButtons());
    }

    public function testSwitchingReferralsOnForAGroupWithMembersIsAskedFirstAndBringsTheirChainIn(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $sara = $this->customer(['telegram_id' => 2222, 'first_name' => 'Sara', 'referred_by' => $ali->id]);
        $reza = $this->customer(['telegram_id' => 3333, 'first_name' => 'Reza', 'referred_by' => $sara->id]);
        $vip = $this->customerGroup('VIP', [$ali], ['agent_pricing' => true]);
        $empty = $this->customerGroup('خالی');

        $this->send($this->tap(Nav::to('ugv', 'show', $vip->id), chat: self::OWNER));
        self::assertStringContainsString('زیرمجموعه‌ها هم عضو شوند: <b>⏸ خاموش</b>', $this->screen());
        self::assertContains(Nav::to('ugv', 'rf', $vip->id, 1), $this->windowButtons());

        $this->send($this->tap(Nav::to('ugv', 'rf', $vip->id, 1), chat: self::OWNER));
        self::assertStringContainsString('روشن شود؟', $this->screen(), 'asked first: it is not undone by switching it off');
        self::assertStringContainsString('خاموش کردنش بعدا کسی را بیرون نمی‌آورد', $this->screen());
        self::assertStringContainsString('آن‌ها هم قیمت نماینده می‌پردازند', $this->screen(), 'a «همکار» group: their prices said');
        $yes = $this->marked(Nav::to('ugv', 'rfy', $vip->id));
        self::assertFalse($vip->refresh()->with_referrals, 'nothing sent before the yes');

        $this->send($this->tap($yes, chat: self::OWNER));
        self::assertTrue($vip->refresh()->with_referrals);
        self::assertSame([$ali->id, $sara->id, $reza->id], $vip->users()->orderBy('users.id')->pluck('users.id')->map(intval(...))->all(), 'down the chain');
        self::assertSame('▶️ «زیرمجموعه‌ها هم عضو شوند» روشن شد · ۲ نفر به گروه آمدند', $this->popup());
        self::assertContains(Nav::to('ugv', 'rf', $vip->id, 0), $this->windowButtons());
        $this->send($this->tap($yes, chat: self::OWNER));
        self::assertSame(3, $vip->users()->count(), 'a stale yes changes nothing');

        $this->send($this->tap(Nav::to('ugv', 'rf', $vip->id, 0), chat: self::OWNER));
        self::assertFalse($vip->refresh()->with_referrals);
        self::assertTrue($vip->agent_pricing, '«همکار» left as it was');
        self::assertSame(3, $vip->users()->count(), 'switched off, it takes no one out');

        $this->send($this->tap(Nav::to('ugv', 'rf', $empty->id, 1), chat: self::OWNER));
        self::assertTrue($empty->refresh()->with_referrals, 'a group without members: switched at once');
        self::assertSame('▶️ «زیرمجموعه‌ها هم عضو شوند» روشن شد', $this->popup());
    }

    public function testACustomerPutInAGroupThatTakesReferralsBringsTheirsAndTakingThemOutKeepsThem(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $sara = $this->customer(['telegram_id' => 2222, 'first_name' => 'Sara', 'referred_by' => $ali->id]);
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);

        $this->send($this->tap(Nav::to('usg', 'show', $ali->id), chat: self::OWNER));
        self::assertContains('▫️ ' . Fmt::name('VIP') . ' · ۰ نفر · 🔗 با زیرمجموعه‌ها', $this->buttonLabels($this->buttonsCall()), 'marked on its switch, as on the list');
        self::assertStringContainsString('کسی هم از راه آن‌ها نمی‌آید، حتی وقتی خودتان آن‌ها را در گروه بگذارید', $this->screen(), 'an admin or agent put in by hand brings no one');
        $this->send($this->tap(Nav::to('usg', 'sw', $ali->id, $vip->id, 1), chat: self::OWNER));
        self::assertTrue($sara->groups()->whereKey($vip->id)->exists(), 'their referral came with them');
        self::assertSame('✅ به «' . Fmt::name('VIP') . '» اضافه شد · ۱ زیرمجموعه هم آمد', $this->popup());

        $this->send($this->tap(Nav::to('usg', 'sw', $ali->id, $vip->id, 0), chat: self::OWNER));
        self::assertFalse($ali->groups()->whereKey($vip->id)->exists());
        self::assertTrue($sara->groups()->whereKey($vip->id)->exists(), 'taken out alone');
    }

    public function testADeleteRefusedForCardsShownToTheGroupAloneIsSaidWholeOverTheGroup(): void
    {
        $this->owner(UserRole::Admin);
        $vip = $this->customerGroup('VIP');
        $method = $this->cardMethod();
        foreach ([$method->cards()->sole(), $this->paymentCard($method), $this->paymentCard($method), $this->paymentCard($method)] as $card) {
            $card->groups()->attach($vip->id);
        }

        $this->send($this->tap(Nav::to('ugv', 'del', $vip->id), chat: self::OWNER));
        $this->send($this->tap($this->marked(Nav::to('ugv', 'gone', $vip->id)), chat: self::OWNER));
        self::assertNotNull(CustomerGroup::query()->find($vip->id), 'refused by the panel');
        self::assertNull($this->popup(), 'not in a popup, which cuts past 200 characters');
        self::assertGreaterThan(200, mb_strlen(strip_tags(explode("\n", $this->screen())[0])), 'a refusal longer than a popup shows');
        self::assertStringContainsString('⚠️ ۴ کارت فقط به این گروه نشان داده می‌شوند', $this->screen(), 'over the group');
        self::assertStringContainsString('۱ کارت دیگر', $this->screen(), 'whole: its last words too');
        self::assertContains(Nav::to('ugv', 'del', $vip->id), $this->windowButtons(), 'the group\'s own screen');
    }

    public function testADeleteAsksSayingACardOfThisAndOtherGroupsIsShownToTheOthersAfter(): void
    {
        $this->owner(UserRole::Admin);
        $vip = $this->customerGroup('VIP', [$this->customer()]);
        $gold = $this->customerGroup('طلایی');
        $card = $this->cardMethod()->cards()->sole();
        $card->groups()->attach([$vip->id, $gold->id]);

        $this->send($this->tap(Nav::to('ugv', 'del', $vip->id), chat: self::OWNER));
        self::assertStringContainsString('یک مشتری در این گروه است', $this->screen());
        self::assertStringContainsString(GroupScreen::CARDS_ON_DELETE, $this->screen(), 'the cards shown to it among others, as the panel says');

        $this->send($this->tap($this->marked(Nav::to('ugv', 'gone', $vip->id)), chat: self::OWNER));
        self::assertNull(CustomerGroup::query()->find($vip->id));
        self::assertSame([$gold->id], array_map(intval(...), $card->groups()->pluck('customer_groups.id')->all()), 'shown to the other group alone after');
    }

    public function testANewGroupsNameTooLongOrTakenIsRefusedAtItsQuestion(): void
    {
        $this->owner(UserRole::Admin);
        $this->customerGroup('VIP');

        $this->send($this->tap(Nav::to('ug', 'add', 'new'), chat: self::OWNER));
        $this->send($this->message(str_repeat('ب', CustomerGroups::NAME_MAX + 1), chat: self::OWNER));
        self::assertStringContainsString(Validation::tooLong('نام گروه', CustomerGroups::NAME_MAX), $this->screen(), 'as a rename is refused: at the question, which still waits');
        $this->send($this->message('vip', chat: self::OWNER));
        self::assertStringContainsString('گروهی با این نام وجود دارد', $this->screen(), 'another group\'s, case aside');
        self::assertNotContains(Nav::to('ug', 'make'), $this->windowButtons(), 'no «✔️ ساختن» for a name the panel refuses');

        $this->send($this->message('همکاران', chat: self::OWNER));
        self::assertContains(Nav::to('ug', 'make'), $this->windowButtons());
        $this->send($this->tap(Nav::to('ug', 'make'), chat: self::OWNER));
        self::assertSame(1, CustomerGroup::query()->where('name', 'همکاران')->count());
    }

    public function testADeleteSaysTheGroupsCashbackRulesGoWithIt(): void
    {
        $this->owner(UserRole::Admin);
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('طلایی');
        $plain = $this->customerGroup('عادی');
        $this->cashbackRule(10, ['customer_group_id' => $vip->id]);
        $this->cashbackRule(5, ['customer_group_id' => $gold->id]);
        $this->cashbackRule(7, ['customer_group_id' => $gold->id]);
        $this->cashbackRule(3);

        $this->send($this->tap(Nav::to('ugv', 'del', $vip->id), chat: self::OWNER));
        self::assertStringContainsString('قانون کش‌بک این گروه هم حذف می‌شود؛ کش‌بکی که سفارش‌ها تا امروز گرفته‌اند سر جایش می‌ماند.', $this->screen(), 'its one rule, in the panel\'s words');
        $this->send($this->tap(Nav::to('ugv', 'del', $gold->id), chat: self::OWNER));
        self::assertStringContainsString('۲ قانون کش‌بک این گروه هم حذف می‌شوند؛', $this->screen());
        $this->send($this->tap(Nav::to('ugv', 'del', $plain->id), chat: self::OWNER));
        self::assertStringNotContainsString('کش‌بک', $this->screen(), 'nothing said of a group no rule names');
    }

    public function testThePartnerSwitchIsSaidAsTheShopHasAgentsOrNot(): void
    {
        $this->owner(UserRole::Admin);
        $this->send($this->tap(Nav::to('ug'), chat: self::OWNER));
        self::assertStringContainsString('مشتری‌های این گروه مثل نماینده‌ها قیمت نماینده پلن‌ها را می‌پردازند.', $this->screen());

        $bot = $this->agentBot();
        $this->sendTo($bot, $this->tap(Nav::to('ug'), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString('مشتری‌های این گروه قیمت نماینده پلن‌ها را می‌پردازند.', $this->screen(), 'an agent\'s shop has no agents to be like');
        self::assertStringNotContainsString('مثل نماینده‌ها', $this->screen());
    }

    public function testRenamingAGroupOrSwitchingPartnerKeepsItsReferralsSwitch(): void
    {
        $this->owner(UserRole::Admin);
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);

        $this->send($this->tap(Nav::to('ugv', 'ap', $vip->id, 1), chat: self::OWNER));
        self::assertTrue($vip->refresh()->agent_pricing);
        self::assertTrue($vip->with_referrals, '«همکار» switched on: the other switch left out, kept');
        $this->send($this->tap(Nav::to('ugv', 'ap', $vip->id, 0), chat: self::OWNER));
        self::assertTrue($vip->refresh()->with_referrals, 'and off');

        $this->send($this->tap(Nav::to('ugv', 'name', $vip->id), chat: self::OWNER));
        $this->send($this->message('ویژه', chat: self::OWNER));
        self::assertSame('ویژه', $vip->refresh()->name);
        self::assertTrue($vip->with_referrals, 'renamed: kept');
        self::assertStringContainsString('زیرمجموعه‌ها هم عضو شوند: <b>🟢 روشن</b>', $this->screen());
    }

    public function testOneReferralBroughtInIsSaidInTheSingular(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $this->customer(['telegram_id' => 2222, 'first_name' => 'Sara', 'referred_by' => $ali->id]);
        $vip = $this->customerGroup('VIP', [$ali]);

        $this->send($this->tap(Nav::to('ugv', 'rf', $vip->id, 1), chat: self::OWNER));
        self::assertStringContainsString('مدیران ربات و نماینده‌ها این‌طور عضو نمی‌شوند و کسی هم از راه آن‌ها نمی‌آید، حتی اگر خودشان عضو گروه باشند.', $this->screen(), 'an admin or agent in the group brings no one');
        $this->send($this->tap($this->marked(Nav::to('ugv', 'rfy', $vip->id)), chat: self::OWNER));
        self::assertSame('▶️ «زیرمجموعه‌ها هم عضو شوند» روشن شد · ۱ نفر به گروه آمد', $this->popup());
    }

    public function testLongGroupNamesKeepTheirMembersAndMarksWhole(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        // A name as long as a group's may be (CustomerGroups::NAME_MAX), both marks on.
        $long = $this->customerGroup('مشتری‌های ویژه نمایندگی شهر ساری', [$ali], ['agent_pricing' => true, 'with_referrals' => true]);
        $middle = $this->customerGroup('دعوتی‌های پاییز', [$ali], ['with_referrals' => true]);

        $this->send($this->tap(Nav::to('ug'), chat: self::OWNER));
        $labels = $this->buttonLabels($this->buttonsCall());
        self::assertContains('مشتری‌های ویژه نمایندگی شهر ساری · ۱ نفر · 🤝 · 🔗', $labels, 'past a button\'s most in words: the marks by their emoji, the name and the members whole');
        self::assertContains('دعوتی‌های پاییز · ۱ نفر · 🔗 با زیرمجموعه‌ها', $labels, 'within it: in words');
        self::assertStringContainsString('🤝 گروه «همکار»', $this->screen(), 'the help says which emoji is which');
        self::assertStringContainsString('🔗 «زیرمجموعه‌ها هم عضو شوند»', $this->screen());

        $this->send($this->tap(Nav::to('usg', 'show', $ali->id), chat: self::OWNER));
        $labels = $this->buttonLabels($this->buttonsCall());
        $switch = array_values(array_filter($labels, static fn(string $label): bool => str_contains($label, 'مشتری‌های ویژه')))[0] ?? '';
        self::assertStringStartsWith('✅ مشتری‌های ویژه', $switch);
        self::assertStringEndsWith('… · ۱ نفر · 🤝 · 🔗', $switch, 'a customer\'s switch: the name cut, its members and marks whole');
        self::assertSame(Button::LABEL_MOST, mb_strlen($switch));
        self::assertContains('✅ دعوتی‌های پاییز · ۱ نفر · 🔗 با زیرمجموعه‌ها', $labels);
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $long->id, 0), $this->windowButtons());
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $middle->id, 0), $this->windowButtons());
    }

    public function testAGroupDeletedSinceACustomersGroupsWereDrawnIsSaidOverThemAgain(): void
    {
        $this->owner(UserRole::Admin);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $vip = $this->customerGroup('VIP', [$ali]);
        $gold = $this->customerGroup('طلایی');

        $this->send($this->tap(Nav::to('usg', 'show', $ali->id), chat: self::OWNER));
        $gold->delete();
        $this->send($this->tap(Nav::to('usg', 'sw', $ali->id, $gold->id, 1), chat: self::OWNER));
        self::assertSame([$vip->id], $ali->groups()->pluck('customer_groups.id')->map(intval(...))->all(), 'refused by the panel: their groups as they were');
        self::assertStringStartsWith('<b>⚠️ ', $this->screen(), 'the refusal over their groups');
        self::assertNotContains(Nav::to('usg', 'sw', $ali->id, $gold->id, 1), $this->windowButtons(), 'the dead switch gone');
        self::assertContains(Nav::to('usg', 'sw', $ali->id, $vip->id, 0), $this->windowButtons());
    }

    public function testAGroupsArrowMovesItOnceFromThePlaceItWasDrawnAt(): void
    {
        $this->owner(UserRole::Admin);
        [$first, $second, $third] = [$this->customerGroup('الف'), $this->customerGroup('ب'), $this->customerGroup('ج')];

        $this->send($this->tap(Nav::to('ugv', 'show', $third->id), chat: self::OWNER));
        self::assertContains(Nav::to('ugv', 'up', $third->id, 3), $this->windowButtons(), 'its place carried');
        $this->send($this->tap(Nav::to('ugv', 'up', $third->id, 3), chat: self::OWNER));
        // The same 🔼 again (a double tap, the old window): from a place it is no longer at, nothing moves.
        $this->send($this->tap(Nav::to('ugv', 'up', $third->id, 3), chat: self::OWNER));
        self::assertSame([$first->id, $third->id, $second->id], CustomerGroup::query()->oldest('sort')->oldest('id')->pluck('id')->all(), 'one place up, once');
        self::assertContains(Nav::to('ugv', 'up', $third->id, 2), $this->windowButtons(), 'shown where it now is');
    }

    /** An agent's own groups alone: the main shop's is none of theirs to rename, switch or delete, whatever button they make up. */
    public function testAnAgentReachesNoGroupOfTheMainShop(): void
    {
        $vip = $this->customerGroup('VIP');
        $bot = $this->agentBot();

        foreach ([Nav::to('ugv', 'ap', $vip->id, 1), Nav::to('ugv', 'rfy', $vip->id), Nav::to('ugv', 'gone', $vip->id), Nav::to('ugv', 'name', $vip->id), 'Gold'] as $step) {
            $this->sendTo($bot, str_starts_with($step, Nav::PREFIX) ? $this->tap($step, chat: self::AGENT_TELEGRAM_ID) : $this->message($step, chat: self::AGENT_TELEGRAM_ID));
        }
        $kept = CustomerGroup::query()->find($vip->id);
        self::assertSame(['VIP', false, false], [$kept?->name, $kept?->agent_pricing, $kept?->with_referrals]);
    }

    /** What the window says now. */
    private function screen(): string
    {
        return $this->params($this->windowCall())['text'] ?? '';
    }
}
