<?php

declare(strict_types=1);

namespace App\Modules\Users\Services;

use App\Core\Database\Ledger;
use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Database\UniqueName;
use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\StaffGrant;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The customer groups as the panels keep them (a name unique in the shop, the «همکار» agent-pricing switch and
 * «زیرمجموعه‌ها هم عضو شوند», `with_referrals`), and each customer's groups. A group that takes referrals in takes in,
 * with a customer an admin puts in it — or with every member, as the switch goes on —, the referrals they already have
 * and theirs, down the chain (referralsJoin()); a newcomer who signs up through a member's link joins it then
 * (referred()). Taking a customer out takes none of their referrals out. Deleting a group takes its customers out of it,
 * and its cashback rules (`cashback_rules.customer_group_id`) go with it — refused while a card is shown to it alone.
 */
final class CustomerGroups
{
    public const NAME_MAX = 32;

    /** A name another group has: the panel's refusal, and the bot's (GroupsScreen) before it sends one. */
    public const TAKEN = 'گروهی با این نام وجود دارد.';
    private const GONE = 'یکی از گروه‌ها پیدا نشد؛ صفحه را دوباره باز کنید.';

    /**
     * A card shown to the group alone, named last (delete()): what to do comes first, as the bot's popup cuts a long
     * refusal.
     */
    private const CARD_ALONE = 'یک کارت فقط به این گروه نشان داده می‌شود و اگر گروه حذف شود به همه نشان داده می‌شود؛ اول گروه دیگری به آن بدهید یا آن را برای همه بگذارید: %s';

    /** Cards shown to the group alone: how many, then named (delete()). */
    private const CARDS_ALONE = '%s کارت فقط به این گروه نشان داده می‌شوند و اگر گروه حذف شود به همه نشان داده می‌شوند؛ اول گروه دیگری به آن‌ها بدهید یا آن‌ها را برای همه بگذارید: %s';

    /** The cards a refused delete names at most; the rest are counted. */
    private const CARDS_NAMED = 3;

    /** The ids one query looks up, or the rows one insert carries, at most: under any driver's limit (SQLite's oldest, 999). */
    private const CHUNK = 400;

    public function __construct(private readonly ConnectionInterface $db) {}

    /** @return list<array<string, mixed>> Every group in order, with how many customers are in it. */
    public function all(): array
    {
        return CustomerGroup::query()->withCount('users')->oldest('sort')->oldest('id')->get()->map($this->present(...))->values()->all();
    }

    /** @return Collection<int, CustomerGroup> Every group in the admin's order. */
    public function ordered(): Collection
    {
        return CustomerGroup::query()->oldest('sort')->oldest('id')->get();
    }

    /**
     * @param array<string, mixed> $input {name, agent_pricing?, with_referrals?}
     * @throws ValidationException
     */
    public function create(array $input): CustomerGroup
    {
        $group = new CustomerGroup(['sort' => Sorting::next(CustomerGroup::class)]);
        UniqueName::save($group->fill(self::validate($input, $group)), self::TAKEN);

        return $group->loadCount('users');
    }

    /**
     * From the website, a group a shop's admin is in is not switched to «همکار»: their prices would be the agents'
     * (UserActions::assignGroups() keeps them out of one the same way); from anywhere, an admin does not switch on one
     * they are in themselves — their own prices (one working the bot's management with the owner's seat too).
     * «زیرمجموعه‌ها هم عضو شوند» switched on takes in every member's referrals at once, down the chain, in the same
     * transaction as the save (referralsJoin()); switched off, or on already, it takes in no one. The members are read
     * as they stand once the group's row is written (a locking read): one put in it at that moment either came first, and
     * is read, or waits for the save and finds the switch on (assign(), join()). Tried again on a deadlock
     * (Ledger::ATTEMPTS), as assign() and join() are: the locking reads of members and referrals may find none.
     *
     * @param array<string, mixed> $input {name, agent_pricing?, with_referrals?}, saved on the group as it was opened (OpenedRow)
     * @param int|null $brought Set to how many customers the save brought in through the referrals (0 but switching on)
     * @param-out int $brought
     * @throws ActorRefusedException 403 from the website, «همکار» switched on with an admin in the group; from anywhere,
     *                               with the admin themselves in it
     * @throws ValidationException
     */
    public function update(CustomerGroup $group, Actor $actor, array $input, ?int &$brought = null): CustomerGroup
    {
        $brought = 0;
        $save = function () use ($group, $actor, $input, &$brought): void {
            $fields = self::validate($input, $group);
            if ($fields['agent_pricing'] && !$group->agent_pricing) {
                if ($actor->isStaff() && $group->users()->where('role', UserRole::Admin)->exists()) {
                    throw ActorRefusedException::adminInGroup($group->name);
                }
                if ($actor->userId !== null && $group->users()->whereKey($actor->userId)->exists()) {
                    throw ActorRefusedException::ownPrices();
                }
            }
            $switchedOn = $fields['with_referrals'] && !$group->with_referrals;
            UniqueName::save($group->fill($fields), self::TAKEN);
            if ($switchedOn) {
                $members = array_map(intval(...), $this->db->table('customer_group_user')->where('customer_group_id', $group->id)->sharedLock()->pluck('user_id')->all());
                $brought = $this->referralsJoin($members, [$group->id], $actor);
            }
        };
        // OpenedRow reads the group anew each try: the model of a try taken back would hold nothing left to save.
        $this->db->transaction(static fn() => OpenedRow::save($group, $input, $save), Ledger::ATTEMPTS);

        return $group->loadCount('users');
    }

    /**
     * Deletes the group, its customers taken out of it and its cashback rules with it (the foreign key's cascade) —
     * refused while a card-to-card card, switched off or not, is shown to it alone: with no group left, the card would be
     * shown to everyone (PaymentCard::groups()).
     *
     * The cards of its cards' methods are locked first, by sort and id as every locker of them reads them, then the
     * group's row — a card form's order (PaymentCards::keep()) —, and the cards' groups are then read as they stand: a
     * form saving this group at the same moment came first, and its card is counted, or waits, and finds the group gone;
     * of a card's two groups deleted at once, the second finds the card shown to it alone. Tried again on a deadlock.
     *
     * @throws ValidationException 422 on `cards`, naming them
     */
    public function delete(CustomerGroup $group): void
    {
        $this->db->transaction(function () use ($group): void {
            $cards = $this->db->table('payment_card_groups')->where('customer_group_id', $group->id)->pluck('payment_card_id')->all();
            $methods = $cards === [] ? [] : PaymentCard::query()->whereKey($cards)->distinct()->orderBy('payment_method_id')->pluck('payment_method_id')->all();
            foreach ($methods as $method) {
                PaymentCard::query()->where('payment_method_id', $method)->orderBy('sort')->orderBy('id')->lockForUpdate()->get(['id']);
            }
            CustomerGroup::query()->whereKey($group->id)->lockForUpdate()->first();

            // Its cards now — one given the group since the read above counted too —, and every group of each.
            $cards = $this->db->table('payment_card_groups')->where('customer_group_id', $group->id)->lockForUpdate()->pluck('payment_card_id')->all();
            $others = [];
            foreach ($cards === [] ? [] : $this->db->table('payment_card_groups')->whereIn('payment_card_id', $cards)->lockForUpdate()->get(['payment_card_id', 'customer_group_id']) as $row) {
                if ((int) $row->customer_group_id !== $group->id) {
                    $others[(int) $row->payment_card_id] = true;
                }
            }
            $alone = array_values(array_filter(array_map(intval(...), $cards), static fn(int $card): bool => !isset($others[$card])));
            if ($alone !== []) {
                $named = PaymentCard::query()->whereKey($alone)->orderBy('payment_method_id')->orderBy('sort')->orderBy('id')->lockForUpdate()->get();

                throw ValidationException::on('cards', self::shownAlone($named));
            }
            // By its key, not the model: tried again, the model would say it is gone and delete nothing.
            CustomerGroup::query()->whereKey($group->id)->delete();
        }, Ledger::ATTEMPTS);
    }

    /** @param list<int> $ids The new order; groups left out keep their place after the listed ones. */
    public function reorder(array $ids): void
    {
        Sorting::reorder(CustomerGroup::class, $ids);
    }

    /**
     * The groups a customer is in, as the admin ticked them: every one listed, no other. A «همکار» group they are not in
     * yet sets their prices as the catalogue does: from the website it asks the `catalog` grant (the plain groups, and
     * one they are in already, do not). Whose account an admin may put in a group is UserActions::assignGroups()'s to say.
     * A group they join that takes referrals in takes in their referrals too, down the chain, in the same transaction
     * (referralsJoin()); one they were in already, or leave, takes in or out no one. The groups they join are judged
     * after the write, as they stand (a locking read): one switched to «همکار» or to take referrals in at that moment is
     * judged switched, or waits for this write (update()).
     *
     * @param mixed $ids The `group_ids` the panel sent
     * @return list<int> The groups' ids
     * @throws ActorRefusedException 403 from the website without `catalog`, a «همکار» group added — nothing saved
     * @throws ValidationException on `group_ids` when one is not a group
     */
    public function assign(User $user, Actor $actor, mixed $ids): array
    {
        // Whole numbers only: "2abc" or a list is no group's id.
        $ids = is_array($ids) ? array_values(array_unique(array_map(static fn(mixed $id): int => Input::integerOf($id) ?? 0, $ids))) : null;
        if ($ids === null || in_array(0, $ids, true) || CustomerGroup::query()->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::on('group_ids', self::GONE);
        }

        $this->db->transaction(function () use ($user, $actor, $ids): void {
            // Joined by this write itself — not a group they were in already.
            $joined = $user->groups()->sync($ids)['attached'];
            $groups = $joined === [] ? [] : CustomerGroup::query()->whereIn('id', $joined)->sharedLock()->get(['id', 'agent_pricing', 'with_referrals'])->all();
            if (!$actor->holds(StaffGrant::Catalog) && array_filter($groups, static fn(CustomerGroup $group): bool => $group->agent_pricing) !== []) {
                throw ActorRefusedException::agentGroupNotGranted();
            }
            $taking = array_values(array_map(static fn(CustomerGroup $group): int => $group->id, array_filter($groups, static fn(CustomerGroup $group): bool => $group->with_referrals)));
            $this->referralsJoin([$user->id], $taking, $actor);
        }, Ledger::ATTEMPTS);
        $user->unsetRelation('groups');

        return $ids;
    }

    /**
     * The customer put in one group, their others as they are — a switch that names the group and the state it asks for
     * (the report group's), so it stands however often it is pressed: added once (a second insert of the same row is
     * ignored), whoever switches another group meanwhile. A «همکار» group they are not in yet asks the `catalog` grant
     * from the website, as assign() does; whose account may be put in one is UserActions::switchGroup()'s to say. A group
     * that takes referrals in takes in theirs too when this put them in it (not when they were in it already), as
     * assign() does — the group judged after the write, as it stands, as there.
     *
     * @return list<int> The groups they are in now
     * @throws ActorRefusedException 403 from the website without `catalog`, a «همکار» group added — nothing saved
     * @throws ValidationException on `group_ids` when it is not a group
     */
    public function join(User $user, Actor $actor, int $groupId): array
    {
        $group = CustomerGroup::query()->find($groupId) ?? throw ValidationException::on('group_ids', self::GONE);

        $this->db->transaction(function () use ($user, $actor, $group): void {
            // Of two presses at once, the one whose row went in.
            $joined = $user->groups()->newPivotStatement()->insertOrIgnore(['customer_group_id' => $group->id, 'user_id' => $user->id]) === 1;
            if (!$joined) {
                return;
            }
            $now = CustomerGroup::query()->whereKey($group->id)->sharedLock()->first(['id', 'agent_pricing', 'with_referrals']) ?? throw ValidationException::on('group_ids', self::GONE);
            if ($now->agent_pricing && !$actor->holds(StaffGrant::Catalog)) {
                throw ActorRefusedException::agentGroupNotGranted();
            }
            if ($now->with_referrals) {
                $this->referralsJoin([$user->id], [$group->id], $actor);
            }
        }, Ledger::ATTEMPTS);

        return self::groupsOf($user);
    }

    /**
     * A newcomer who signed up through the referrer's link joins the referrer's groups that take referrals in — in the
     * transaction that makes them the referrer's (Customers::register()). Never an admin (an agent's own account, made in
     * their bot), and nobody through an admin's or an agent's link, though one was put in a group by hand: they pass no
     * group on (referralsJoin()). Plain reads: a sign-up takes no lock here, so two through one link never wait on or
     * turn back each other (a sign-up is not retried). A newcomer whose row went in before an admin's walk read their
     * referrer's level is found by that walk (it reads the chain as it stands and waits for the newcomer's row). One whose
     * row comes after waits for the admin's save, and on MySQL/MariaDB may still miss it: these plain reads see the
     * picture the sign-up's transaction took at its first read, which may be older than the save — so the window is the
     * whole of a walk going on meanwhile (seconds, when the switch goes on for a big group), not a single moment. Rare,
     * and accepted: such a newcomer is put in by hand.
     */
    public function referred(User $newcomer, User $referrer): void
    {
        if ($newcomer->isAdmin() || $referrer->isAdmin() || $referrer->isAgent()) {
            return;
        }
        $in = $this->db->table('customer_group_user')->where('user_id', $referrer->id)->pluck('customer_group_id')->all();
        $groups = $in === [] ? [] : CustomerGroup::query()->whereIn('id', $in)->where('with_referrals', true)->pluck('id')->all();
        if ($groups !== []) {
            $newcomer->groups()->newPivotStatement()->insertOrIgnore(array_map(static fn(mixed $group): array => ['customer_group_id' => (int) $group, 'user_id' => $newcomer->id], $groups));
        }
    }

    /**
     * The customer taken out of one group, their others as they are (join()'s other half); a group they are not in is
     * left so.
     *
     * @return list<int> The groups they are in now
     * @throws ValidationException on `group_ids` when it is not a group
     */
    public function leave(User $user, int $groupId): array
    {
        $group = CustomerGroup::query()->find($groupId) ?? throw ValidationException::on('group_ids', self::GONE);
        $user->groups()->detach($group->id);
        $user->unsetRelation('groups');

        return self::groupsOf($user);
    }

    /**
     * Whether `$ids` adds the customer to a «همکار» group they are not in yet.
     *
     * @param array<array-key, mixed> $ids
     */
    public function addsAgentPricing(User $user, array $ids): bool
    {
        $ids = array_map(static fn(mixed $id): int => Input::integerOf($id) ?? 0, $ids);

        return CustomerGroup::query()->whereIn('id', $ids)->where('agent_pricing', true)->whereDoesntHave('users', static fn(Builder $member) => $member->whereKey($user->id))->exists();
    }

    /** @return array<string, mixed> One row, its customers counted with it (withCount()/loadCount()). */
    public function present(CustomerGroup $group): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'agent_pricing' => $group->agent_pricing,
            'with_referrals' => $group->with_referrals,
            'sort' => $group->sort,
            'counts' => ['users' => (int) $group->users_count],
            'created_at' => $group->created_at?->toIso8601String(),
            'updated_at' => $group->updated_at?->toIso8601String(),
        ];
    }

    /** @return array{id: int, name: string} A group as a customer's row carries it. */
    public static function presentRef(CustomerGroup $group): array
    {
        return ['id' => $group->id, 'name' => $group->name];
    }

    /**
     * The group's name and its switches, every refusal at once; a switch left out keeps the group's (a new one's off).
     *
     * @param array<string, mixed> $input
     * @return array{name: string, agent_pricing: bool, with_referrals: bool}
     * @throws ValidationException
     */
    private static function validate(array $input, CustomerGroup $group): array
    {
        $errors = [];
        $name = Input::text($input, 'name');
        $message = match (true) {
            Text::blank($name) => 'نام گروه را وارد کنید؛ مثلا «VIP» یا «همکاران».',
            mb_strlen($name) > self::NAME_MAX => Validation::tooLong('نام گروه', self::NAME_MAX),
            UniqueName::taken($group, $name) => self::TAKEN,
            default => null,
        };
        if ($message !== null) {
            $errors['name'][] = $message;
        }

        $switches = ['agent_pricing' => $group->exists && $group->agent_pricing, 'with_referrals' => $group->exists && $group->with_referrals];
        foreach (array_keys($switches) as $switch) {
            if (!array_key_exists($switch, $input)) {
                continue;
            }
            if (Input::isBoolean($input[$switch])) {
                $switches[$switch] = Input::truthy($input[$switch]);
            } else {
                $errors[$switch][] = Validation::NOT_A_SWITCH;
            }
        }
        ValidationException::ifAny($errors);

        return ['name' => $name] + $switches;
    }

    /** @return list<int> The groups the customer is in now, read again. */
    private static function groupsOf(User $user): array
    {
        $user->unsetRelation('groups');

        return array_values(array_map(intval(...), $user->groups()->get()->modelKeys()));
    }

    /**
     * The referral chain below `$from` (users.referred_by) put in each of `$groups`: level by level, each customer once
     * whatever loops the ties make, in chunks — the banned ones too, never one of the shop's admins or agents (their
     * groups are set by hand: an admin's prices are the panels' to set, an agent's account the website's staff do not
     * touch) nor the acting admin's own account (`$actor`, Actor::is(): one of the main shop's admins working another
     * shop from the bot is a customer there, whom their own hand puts in no «همکار» group, ActorRefusedException::
     * ownPrices(), so no referral of theirs does either), and the chain stops at them, as a newcomer through their link
     * joins nothing (referred()): membership passes only from member to referral. One of them put in a group by hand
     * brings no one either. The ones in a group already stay as they are, and so do `$from` themselves. Each level is
     * read as it stands (a locking read, never the transaction's first picture): a newcomer through a member's link whose
     * row went in before the walk read that level is found, the walk waiting for their row; one whose row comes after
     * waits for this save to commit, and is the one referred() can miss — for as long as the walk takes. An import's
     * referral ties bring no one in (Imports\Writers\ReferralWriter).
     *
     * @param list<int> $from
     * @param list<int> $groups
     * @return int How many memberships it added, across `$groups`
     */
    private function referralsJoin(array $from, array $groups, Actor $actor): int
    {
        // Admins, agents and the acting admin's own account pass no group on, whoever put them in it.
        $passing = [];
        foreach (array_chunk($from, self::CHUNK) as $ids) {
            foreach (User::query()->whereIn('id', $ids)->where('role', '!=', UserRole::Admin->value)->whereNull('agency_level_id')->pluck('id') as $id) {
                if (!$actor->is((int) $id)) {
                    $passing[] = (int) $id;
                }
            }
        }
        $from = $passing;
        if ($from === [] || $groups === []) {
            return 0;
        }

        $seen = array_fill_keys($from, true);
        $level = $from;
        $chain = [];
        while ($level !== []) {
            $next = [];
            foreach (array_chunk($level, self::CHUNK) as $ids) {
                foreach (User::query()->whereIn('referred_by', $ids)->sharedLock()->toBase()->get(['id', 'role', 'agency_level_id']) as $row) {
                    $id = (int) $row->id;
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    if ($row->role !== UserRole::Admin->value && $row->agency_level_id === null && !$actor->is($id)) {
                        $next[] = $id;
                        $chain[] = $id;
                    }
                }
            }
            $level = $next;
        }

        $added = 0;
        $pivot = $this->db->table('customer_group_user');
        foreach ($groups as $group) {
            foreach (array_chunk($chain, self::CHUNK) as $ids) {
                $added += $pivot->insertOrIgnore(array_map(static fn(int $id): array => ['customer_group_id' => $group, 'user_id' => $id], $ids));
            }
        }

        return $added;
    }

    /**
     * The refusal of a delete: the cards shown to the group alone, CARDS_NAMED of them named and the rest counted — each
     * after a left-to-right mark (U+200E): after the Persian words, «6037 •••• •••• 1119» would read «1119 •••• •••• 6037».
     *
     * @param Collection<int, PaymentCard> $cards
     */
    private static function shownAlone(Collection $cards): string
    {
        $named = $cards->take(self::CARDS_NAMED)->map(static fn(PaymentCard $card): string => "«\u{200E}" . $card->summary() . "\u{200F}»")->all();
        if ($cards->count() > self::CARDS_NAMED) {
            $named[] = Persian::number($cards->count() - self::CARDS_NAMED) . ' کارت دیگر';
        }

        return $cards->count() === 1
            ? sprintf(self::CARD_ALONE, $named[0])
            : sprintf(self::CARDS_ALONE, Persian::number($cards->count()), implode('، ', $named));
    }
}
