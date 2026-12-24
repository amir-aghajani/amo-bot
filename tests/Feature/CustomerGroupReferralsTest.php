<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Principal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\SeatKind;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\CustomerGroups;
use App\Modules\Users\Services\Customers;
use App\Modules\Users\Services\UserActions;
use Illuminate\Database\ConnectionInterface;
use Tests\HttpTestCase;
use Tests\Support\Deadlocks;

/**
 * A group's «زیرمجموعه‌ها هم عضو شوند» (`with_referrals`): a newcomer through a member's link joins it; a customer put in
 * it brings their referrals, down the chain — never an admin or an agent, nor the acting admin's own account, the chain
 * stopping at them, the banned too —, from the panels, the website (on the grant that lets its staff add the customer)
 * and the report group alike; switched on, every member's chain comes in; taking someone out takes none of theirs out.
 * And a group a card is shown to alone is not deleted: the card would be everyone's.
 */
final class CustomerGroupReferralsTest extends HttpTestCase
{
    use Deadlocks;

    private int $telegramId = 5_000_000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testANewcomerThroughAMembersLinkJoinsItsGroupsThatTakeReferralsIn(): void
    {
        $this->referralProgram();
        $ali = $this->person('Ali');
        $sara = $this->person('Sara');
        $vip = $this->customerGroup('VIP', [$ali], ['with_referrals' => true]);
        $plain = $this->customerGroup('عادی', [$ali]);
        $others = $this->customerGroup('دیگران', [$sara], ['with_referrals' => true]);
        $referrals = $this->service(ReferralService::class);
        $customers = $this->service(Customers::class);

        $reza = $customers->byTelegram(7_000_001, ['username' => 'reza', 'first_name' => 'Reza', 'last_name' => null], $referrals->codeFor($ali));
        self::assertSame($ali->id, $reza->referred_by);
        self::assertSame([$vip->id], $reza->groups()->get()->modelKeys(), "the referrer's group that takes referrals in, no other");

        $nima = $customers->byTelegram(7_000_002, ['username' => 'nima', 'first_name' => 'Nima', 'last_name' => null], $referrals->codeFor($reza));
        self::assertSame([$vip->id], $nima->groups()->get()->modelKeys(), 'a member by a referral brings theirs in as well');

        $mina = $customers->byTelegram(7_000_003, ['username' => 'mina', 'first_name' => 'Mina', 'last_name' => null], null);
        self::assertSame([], $mina->groups()->get()->all(), 'no link: no group');
        self::assertSame(['Ali'], $this->members($plain));
        self::assertSame(['Sara'], $this->members($others));

        // An admin made as they arrive (an agent's own account in their bot) joins none.
        $boss = $this->person('Boss', ['role' => UserRole::Admin]);
        $this->service(CustomerGroups::class)->referred($boss, $ali);
        self::assertSame([], $boss->groups()->get()->all());

        // An admin or an agent put in the group by hand passes it on to nobody who comes through their link.
        $admin = $this->person('Admin', ['role' => UserRole::Admin]);
        $agent = $this->person('Agent');
        $agent->forceFill(['agency_level_id' => $this->agencyLevel()->id])->save();
        $vip->users()->attach([$admin->id, $agent->id]);
        $omid = $customers->byTelegram(7_000_004, ['username' => 'omid', 'first_name' => 'Omid', 'last_name' => null], $referrals->codeFor($admin));
        $kian = $customers->byTelegram(7_000_005, ['username' => 'kian', 'first_name' => 'Kian', 'last_name' => null], $referrals->codeFor($agent));
        self::assertSame([$admin->id, $agent->id], [$omid->referred_by, $kian->referred_by]);
        self::assertSame([[], []], [$omid->groups()->get()->all(), $kian->groups()->get()->all()]);
    }

    public function testAnAdminOrAnAgentPutInAGroupByHandBringsNoReferralsIn(): void
    {
        $admin = $this->person('Admin', ['role' => UserRole::Admin]);
        $this->person('Reza', ['referred_by' => $admin->id]);
        $agent = $this->person('Agent');
        $agent->forceFill(['agency_level_id' => $this->agencyLevel()->id])->save();
        $this->person('Sara', ['referred_by' => $agent->id]);
        $ali = $this->person('Ali');
        $this->person('Mina', ['referred_by' => $ali->id]);
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);
        $actions = $this->service(UserActions::class);

        $actions->assignGroups($admin, $this->panelActor(), [$vip->id]);
        $actions->switchGroup($agent, $this->panelActor(), $vip->id, true);
        self::assertSame(['Admin', 'Agent'], $this->members($vip), 'their referrals stay out');

        $plain = $this->customerGroup('عادی', [$admin, $agent, $ali]);
        $this->putJson("/api/admin/customer-groups/{$plain->id}", ['name' => 'عادی', 'with_referrals' => true]);
        self::assertSame(['Admin', 'Agent', 'Ali', 'Mina'], $this->members($plain), 'switched on: a customer member brings theirs, an admin or an agent none');
    }

    public function testACustomerPutInAGroupBringsTheirChainInNeverAnAdmin(): void
    {
        $ali = $this->person('Ali');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        $sara = $this->person('Sara', ['referred_by' => $reza->id]);
        $this->person('Mina', ['referred_by' => $sara->id]);
        $this->person('Banned', ['referred_by' => $reza->id, 'status' => UserStatus::Banned]);
        $boss = $this->person('Boss', ['referred_by' => $ali->id, 'role' => UserRole::Admin]);
        $this->person('Nima', ['referred_by' => $boss->id]);
        $agent = $this->person('Agent', ['referred_by' => $reza->id]);
        $agent->forceFill(['agency_level_id' => $this->agencyLevel()->id])->save();
        $this->person('Omid', ['referred_by' => $agent->id]);
        $this->person('Stranger');
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);
        $friends = $this->customerGroup('دوستان', [$sara], ['with_referrals' => true]);
        $plain = $this->customerGroup('عادی');

        $this->service(UserActions::class)->assignGroups($ali, $this->panelActor(), [$vip->id, $friends->id, $plain->id]);

        self::assertSame(['Ali', 'Reza', 'Sara', 'Mina', 'Banned'], $this->members($vip), 'three levels down, the banned too — never an admin or an agent, nor anyone below them');
        self::assertSame(['Ali', 'Reza', 'Sara', 'Mina', 'Banned'], $this->members($friends), 'every group joined that takes referrals in, a member already in it kept');
        self::assertSame(['Ali'], $this->members($plain), 'a group that takes no referrals in: the customer alone');
    }

    public function testAGroupTheyWereInAlreadyBringsNoOneIn(): void
    {
        $ali = $this->person('Ali');
        $this->person('Reza', ['referred_by' => $ali->id]);
        $vip = $this->customerGroup('VIP', [$ali], ['with_referrals' => true]);
        $plain = $this->customerGroup('عادی');
        $actions = $this->service(UserActions::class);

        $actions->assignGroups($ali, $this->panelActor(), [$vip->id, $plain->id]);
        self::assertSame(['Ali'], $this->members($vip), 'in it already: their referrals not brought by this');

        $actions->switchGroup($ali, $this->panelActor(), $vip->id, true);
        self::assertSame(['Ali'], $this->members($vip), 'the switch pressed again: the same');
    }

    public function testTheReportGroupsSwitchBringsTheChainInOnceAndTakingOutTakesNoneOut(): void
    {
        $ali = $this->person('Ali');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        $this->person('Sara', ['referred_by' => $reza->id]);
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);
        $actions = $this->service(UserActions::class);

        $actions->switchGroup($ali, $this->panelActor(), $vip->id, true);
        self::assertSame(['Ali', 'Reza', 'Sara'], $this->members($vip));

        $actions->switchGroup($ali, $this->panelActor(), $vip->id, false);
        self::assertSame(['Reza', 'Sara'], $this->members($vip), 'their referrals stay in');

        $actions->switchGroup($reza, $this->panelActor(), $vip->id, false);
        $actions->assignGroups($ali, $this->panelActor(), []);
        self::assertSame(['Sara'], $this->members($vip), 'a list without it takes none of theirs out either');
    }

    public function testSwitchedOnAGroupTakesInEveryMembersChainOnce(): void
    {
        $ali = $this->person('Ali');
        $sara = $this->person('Sara');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        $this->person('Nima', ['referred_by' => $reza->id]);
        $this->person('Mina', ['referred_by' => $sara->id]);
        $boss = $this->person('Boss', ['referred_by' => $sara->id, 'role' => UserRole::Admin]);
        $this->person('Stranger');
        $vip = $this->customerGroup('VIP', [$ali, $sara]);

        $renamed = $this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'ویژه']);
        self::assertSame([false, 2], [$this->decode($renamed)['group']['with_referrals'], $this->decode($renamed)['group']['counts']['users']], 'left out: off as it was, no one brought');

        $switched = $this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'ویژه', 'with_referrals' => true]);
        self::assertSame(200, $switched->getStatusCode(), (string) $switched->getBody());
        self::assertSame([true, 5], [$this->decode($switched)['group']['with_referrals'], $this->decode($switched)['group']['counts']['users']]);
        self::assertSame(['Ali', 'Sara', 'Reza', 'Nima', 'Mina'], $this->members($vip), 'every member\'s chain — never the admin');
        self::assertFalse($boss->groups()->exists());

        // Taken out by hand, they stay out: on already, the switch brings no one in again.
        $vip->users()->detach($reza->id);
        self::assertTrue($this->decode($this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'VIP']))['group']['with_referrals'], 'left out: kept on');
        $this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'VIP', 'with_referrals' => true]);
        self::assertSame(['Ali', 'Sara', 'Nima', 'Mina'], $this->members($vip));

        self::assertFalse($this->decode($this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'VIP', 'with_referrals' => false]))['group']['with_referrals']);
        self::assertSame(['Ali', 'Sara', 'Nima', 'Mina'], $this->members($vip), 'switched off: everyone stays');
    }

    public function testTheSaveSaysHowManyItBroughtIn(): void
    {
        $ali = $this->person('Ali');
        $sara = $this->person('Sara');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        $this->person('Nima', ['referred_by' => $reza->id]);
        $this->person('Mina', ['referred_by' => $sara->id]);
        $omid = $this->person('Omid', ['referred_by' => $ali->id]);
        $this->person('Boss', ['referred_by' => $sara->id, 'role' => UserRole::Admin]);
        $vip = $this->customerGroup('VIP', [$ali, $sara, $omid]);

        $renamed = $this->decode($this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'ویژه']));
        self::assertSame([0, false], [$renamed['brought'], $renamed['group']['with_referrals']], 'a rename brings no one');

        $switched = $this->decode($this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'ویژه', 'with_referrals' => true]));
        self::assertSame([3, 6], [$switched['brought'], $switched['group']['counts']['users']], 'Reza, Nima and Mina: never the admin, nor Omid, a member already');

        $again = $this->decode($this->putJson("/api/admin/customer-groups/{$vip->id}", ['name' => 'ویژه', 'with_referrals' => true]));
        self::assertSame(0, $again['brought'], 'on already: no one brought again');

        $empty = $this->customerGroup('خالی');
        $none = $this->decode($this->putJson("/api/admin/customer-groups/{$empty->id}", ['name' => 'خالی', 'with_referrals' => true]));
        self::assertSame([0, true], [$none['brought'], $none['group']['with_referrals']], 'switched on with no members: no one to bring');
    }

    public function testTheWebsitesStaffBringTheChainInOnTheGrantThatLetsThemAddTheCustomer(): void
    {
        $staff = $this->person('Staff', ['role' => UserRole::Admin]);
        $ali = $this->person('Ali');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        $this->person('Sara', ['referred_by' => $reza->id]);
        $boss = $this->person('Boss', ['referred_by' => $ali->id, 'role' => UserRole::Admin]);
        $this->person('Nima', ['referred_by' => $boss->id]);
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);
        $partners = $this->customerGroup('همکار', overrides: ['agent_pricing' => true, 'with_referrals' => true]);
        $actions = $this->service(UserActions::class);

        $actions->assignGroups($ali, $this->staff($staff), [$vip->id]);
        self::assertSame(['Ali', 'Reza', 'Sara'], $this->members($vip), 'a plain group, the daily work: the chain too, never an admin nor anyone below one');

        foreach ([
            'the list' => static fn(Actor $actor) => $actions->assignGroups($ali, $actor, [$vip->id, $partners->id]),
            'the switch' => static fn(Actor $actor) => $actions->switchGroup($ali, $actor, $partners->id, true),
        ] as $way => $add) {
            try {
                $add($this->staff($staff));
                self::fail("{$way}: a «همکار» group without the catalogue's grant");
            } catch (ActorRefusedException $e) {
                self::assertSame(ActorRefusedException::AGENT_GROUP_NOT_GRANTED, $e->getMessage());
            }
            self::assertSame([], $this->members($partners), "{$way}: nothing saved, neither the customer nor their chain");
            self::assertSame([$vip->id], $ali->groups()->get()->modelKeys());
        }

        $actions->switchGroup($ali, $this->staff($staff, StaffGrant::Catalog), $partners->id, true);
        self::assertSame(['Ali', 'Reza', 'Sara'], $this->members($partners), 'with the grant: the chain comes along');
    }

    public function testTheReportGroupsAdminBringsTheChainInByTheSwitch(): void
    {
        $ali = $this->person('Ali');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        $this->person('Sara', ['referred_by' => $reza->id]);
        $boss = $this->person('Boss', ['username' => 'boss', 'referred_by' => $ali->id, 'role' => UserRole::Admin]);
        $this->person('Nima', ['referred_by' => $boss->id]);
        $agent = $this->person('Agent', ['referred_by' => $reza->id]);
        $agent->forceFill(['agency_level_id' => $this->agencyLevel()->id])->save();
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);
        $partners = $this->customerGroup('همکار', overrides: ['agent_pricing' => true, 'with_referrals' => true]);
        $actions = $this->service(UserActions::class);
        $actor = $this->groupAdminActor();
        self::assertSame($boss->id, $actor->userId, 'Boss, brought by Ali, presses it');

        $actions->switchGroup($ali, $actor, $vip->id, true);
        $actions->switchGroup($reza, $actor, $partners->id, true);

        self::assertSame(['Ali', 'Reza', 'Sara'], $this->members($vip), 'never the admin who presses it, an agent, nor anyone below them');
        self::assertSame(['Reza', 'Sara'], $this->members($partners), 'a «همکار» group the same');

        $actions->switchGroup($ali, $actor, $vip->id, false);
        self::assertSame(['Reza', 'Sara'], $this->members($vip), 'taken out: their chain stays');
    }

    public function testTheActingAdminsOwnAccountIsNeverBroughtInNorAnyoneBelowIt(): void
    {
        $admin = $this->person('Admin', ['role' => UserRole::Admin]);
        $shop = $this->agentBot();
        // One of the main shop's admins working an agent's shop from the bot: a customer there, whom Ali brought.
        $seat = new AdminSeat(SeatKind::Owner, new Principal(PrincipalKind::Owner, 'Admin', Bot::query()->findOrFail(Bot::MAIN), $admin), $admin);

        CurrentBot::run($shop, function () use ($seat, $shop, $admin): void {
            $ali = $this->person('Ali');
            $me = $this->person('Me', ['telegram_id' => $admin->telegram_id, 'referred_by' => $ali->id]);
            $this->person('Reza', ['referred_by' => $me->id]);
            $this->person('Sara', ['referred_by' => $ali->id]);
            $actor = $seat->in($shop)->principal->actor();
            self::assertSame($me->id, $actor->userId, 'their customer account in the agent\'s shop acts');
            $actions = $this->service(UserActions::class);

            $partners = $this->customerGroup('همکار', overrides: ['agent_pricing' => true, 'with_referrals' => true]);
            try {
                $actions->assignGroups($me, $actor, [$partners->id]);
                self::fail('their own account in a «همکار» group');
            } catch (ActorRefusedException $e) {
                self::assertSame(ActorRefusedException::OWN_PRICES, $e->getMessage());
            }
            $actions->assignGroups($ali, $actor, [$partners->id]);
            self::assertSame(['Ali', 'Sara'], $this->members($partners), 'through a referral neither: their account left out, and the chain below it');
            self::assertFalse(User::query()->findOrFail($me->id)->paysAgentPrices());

            $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);
            $actions->switchGroup($ali, $actor, $vip->id, true);
            self::assertSame(['Ali', 'Sara'], $this->members($vip), 'any group, by the switch too');

            $later = $this->customerGroup('همکار ۲', [$ali], ['agent_pricing' => true]);
            $this->service(CustomerGroups::class)->update($later, $actor, ['name' => 'همکار ۲', 'with_referrals' => true]);
            self::assertSame(['Ali', 'Sara'], $this->members($later), 'nor when the switch goes on');
        });
    }

    /**
     * A sign-up at the same moment may deadlock with the walk's locks: the whole write is made again, the switch and the
     * members it brings alike.
     */
    public function testAWalkADeadlockAbortedIsMadeAgain(): void
    {
        $this->swap(ConnectionInterface::class, $this->outermost(), CustomerGroups::class, UserActions::class);
        $ali = $this->person('Ali');
        $this->person('Reza', ['referred_by' => $ali->id]);
        $groups = $this->service(CustomerGroups::class);
        $vip = $this->customerGroup('VIP', [$ali]);
        $met = $this->deadlockOn('insert or ignore into ' . self::sqlTable('customer_group_user'));

        $saved = $groups->update($vip, $this->panelActor(), ['name' => 'VIP ۲', 'with_referrals' => true], $brought);

        self::assertSame([1, 1, 'VIP ۲', true, 2], [$met(), $brought, $saved->name, $saved->with_referrals, (int) $saved->users_count]);
        self::assertTrue($vip->newQuery()->findOrFail($vip->id)->with_referrals, 'saved, not only in memory');
        self::assertSame(['Ali', 'Reza'], $this->members($vip));

        $gold = $this->customerGroup('طلایی', overrides: ['with_referrals' => true]);
        $silver = $this->customerGroup('نقره‌ای', overrides: ['with_referrals' => true]);
        $met = $this->deadlockOn('insert or ignore into ' . self::sqlTable('customer_group_user'));
        $groups->assign($ali, $this->panelActor(), [$gold->id]);
        self::assertSame([1, ['Ali', 'Reza']], [$met(), $this->members($gold)]);

        $met = $this->deadlockOn('insert or ignore into ' . self::sqlTable('customer_group_user'));
        $groups->join($ali, $this->panelActor(), $silver->id);
        self::assertSame([1, ['Ali', 'Reza']], [$met(), $this->members($silver)]);
    }

    public function testATieThatLoopsIsWalkedOnce(): void
    {
        $ali = $this->person('Ali');
        $reza = $this->person('Reza', ['referred_by' => $ali->id]);
        // An import's ties may loop back: Ali brought by his own referral.
        $ali->forceFill(['referred_by' => $reza->id])->save();
        $vip = $this->customerGroup('VIP', overrides: ['with_referrals' => true]);

        $this->service(UserActions::class)->assignGroups($ali, $this->panelActor(), [$vip->id]);

        self::assertSame(['Ali', 'Reza'], $this->members($vip));
    }

    public function testTheSwitchIsOffForANewGroupAndRefusedWhenNoSwitch(): void
    {
        self::assertFalse($this->decode($this->postJson('/api/admin/customer-groups', ['name' => 'VIP']))['group']['with_referrals'], 'a new group: off');
        $on = $this->decode($this->postJson('/api/admin/customer-groups', ['name' => 'دوستان', 'with_referrals' => true]))['group'];
        self::assertSame([true, false], [$on['with_referrals'], $on['agent_pricing']]);

        $refused = $this->unchecked()->postJson('/api/admin/customer-groups', ['name' => '', 'agent_pricing' => 'maybe', 'with_referrals' => 'maybe']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(['name', 'agent_pricing', 'with_referrals'], array_keys($this->decode($refused)['errors'] ?? []), 'every refusal at once');
        $kept = $this->unchecked()->putJson("/api/admin/customer-groups/{$on['id']}", ['name' => 'دوستان', 'with_referrals' => 'yes please']);
        self::assertSame(422, $kept->getStatusCode());
        self::assertTrue(CustomerGroup::query()->findOrFail($on['id'])->with_referrals, 'a refused change changes nothing');
    }

    public function testAGroupACardIsShownToAloneIsNotDeleted(): void
    {
        $vip = $this->customerGroup('VIP');
        $gold = $this->customerGroup('Gold');
        $method = $this->cardMethod();
        $first = PaymentCard::query()->sole();
        $second = $this->paymentCard($method, ['enabled' => false]);
        $shared = $this->paymentCard($method, ['number' => '6219861012345674']);
        $other = $this->cardMethod('کارت به کارت (ملی)', overrides: ['config' => ['card_number' => '5022291012345678']])->cards()->sole();
        $first->groups()->attach($vip->id);
        $second->groups()->attach($vip->id);
        $shared->groups()->attach([$vip->id, $gold->id]);
        $other->groups()->attach($vip->id);

        $refused = $this->deleteJson("/api/admin/customer-groups/{$vip->id}");
        self::assertSame(422, $refused->getStatusCode(), (string) $refused->getBody());
        $message = $this->decode($refused)['message'];
        self::assertSame($message, $this->decode($refused)['errors']['cards'][0]);
        // Each card between a left-to-right mark and a right-to-left one: after the Persian words its masked number would
        // read backwards, and a holder ending in a Latin letter would take the next card's number with it.
        self::assertStringContainsString("«\u{200E}" . $first->summary() . "\u{200F}»", $message);
        self::assertStringContainsString("«\u{200E}" . $second->summary() . "\u{200F}»", $message, 'a switched-off card too: on again, it would be everyone\'s');
        self::assertStringContainsString("«\u{200E}" . $other->summary() . "\u{200F}»", $message, "another method's card too");
        self::assertStringNotContainsString(substr($shared->number, -4), $message, 'a card with another group stays limited');
        self::assertTrue(CustomerGroup::query()->whereKey($vip->id)->exists());

        $second->groups()->detach();
        $other->groups()->detach();
        $one = $this->decode($this->deleteJson("/api/admin/customer-groups/{$vip->id}"))['message'];
        self::assertStringStartsWith('یک کارت', $one);
        self::assertStringEndsWith("«\u{200E}" . $first->summary() . "\u{200F}»", $one);

        $first->groups()->attach($gold->id);
        self::assertSame(204, $this->deleteJson("/api/admin/customer-groups/{$vip->id}")->getStatusCode(), 'every card given another group, or none');
        self::assertSame([[$gold->id], [], [$gold->id]], [$first->groups()->get()->modelKeys(), $second->groups()->get()->modelKeys(), $shared->groups()->get()->modelKeys()]);
    }

    public function testARefusedDeleteNamesSomeCardsAndCountsTheRest(): void
    {
        $vip = $this->customerGroup('VIP');
        $method = $this->cardMethod();
        foreach (['5022291012345678', '6104337012345678', '6274121212345678', '6037991212345678'] as $number) {
            $this->paymentCard($method, ['number' => $number]);
        }
        foreach (PaymentCard::query()->get() as $card) {
            $card->groups()->attach($vip->id);
        }

        $message = $this->decode($this->deleteJson("/api/admin/customer-groups/{$vip->id}"))['message'];

        self::assertStringStartsWith('۵ کارت', $message, 'what to do first, as the bot\'s popup cuts a long refusal');
        self::assertSame(3, substr_count($message, '«'), 'three named');
        self::assertStringEndsWith('۲ کارت دیگر', $message);
    }

    /**
     * A customer with a Telegram account of their own.
     *
     * @param array<string, mixed> $overrides
     */
    private function person(string $name, array $overrides = []): User
    {
        return $this->customer($overrides + ['telegram_id' => ++$this->telegramId, 'first_name' => $name]);
    }

    /** One of the shop's admins on its website, by their account, holding `$grants` beyond the daily work. */
    private function staff(User $admin, StaffGrant ...$grants): Actor
    {
        return (new Principal(PrincipalKind::Staff, '@staff', CurrentBot::get(), $admin, array_map(static fn(StaffGrant $grant): string => $grant->value, $grants)))->actor();
    }

    /** @return list<string> The group's members' names, oldest account first. */
    private function members(CustomerGroup $group): array
    {
        return array_values(array_map(strval(...), $group->users()->orderBy('users.id')->pluck('first_name')->all()));
    }
}
