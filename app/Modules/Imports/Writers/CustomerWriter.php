<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Database\Ledger;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Exceptions\AccountChangedException;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\Customers;
use App\Modules\Users\Services\StaffAccounts;
use App\Modules\Users\Services\WalletService;
use App\Support\Mobile;
use App\Support\Money;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * The customers stage, quietly: a customer of the other bot is the shop's customer of the same Telegram account —
 * linked, gaining only what they lack —, or a new one written as though they had always been here: no newcomer report,
 * no referral gift, joined on the day they joined the other bot (never Users\Services\Customers, which registers a
 * newcomer) — today when the source knows no day, which the report counts (ProblemReason::NoJoinDate). Then their group,
 * and their balance as one wallet line — a debt as a debit their credit covers —, credited once however many imports
 * bring it. One transaction a customer, tried again on a deadlock as every money write is. An account linked as the
 * owner in the bot (OwnerLinks) is never banned nor made an admin by an import — only the owner decides those of their
 * own accounts —: the rest of it comes, and the report says so (ProblemReason::Refused).
 */
final class CustomerWriter
{
    /** The wallet line a balance comes as: «موجودی منتقل‌شده از Faoxima». */
    public const LINE = 'موجودی منتقل‌شده از %s';

    /** Why an account linked as the owner came without the other bot's ban or admin's role (its problem's detail). */
    public const OWNERS_ACCOUNT = 'این حساب تلگرام خود مالک است؛ مسدود یا مدیر بودنش در ربات قبلی منتقل نشد، ولی بقیه اطلاعاتش آمد.';

    /** Why a customer came without the discount of their own the other bot kept (%1$s: as it stands there). */
    public const NO_PERCENT = 'تخفیف شخصی این مشتری در ربات قبلی «%1$s» است که بین %2$d تا %3$d درصد نیست؛ برای همین بدون تخفیف آمد. اگر باید تخفیف داشته باشد، آن را در صفحه مشتری بگذارید.';

    /** Why a customer came without the wallet the other bot kept (%s: as it stands there). */
    private const NO_BALANCE = 'موجودی کیف پول این مشتری در ربات قبلی «%s» است که عدد درستی نیست؛ برای همین موجودی‌اش نیامد. اگر موجودی دارد، آن را در صفحه مشتری به کیف پولش اضافه کنید.';

    /** How much of such a discount or wallet the report shows. */
    private const SHOWN = 20;

    private const KIND = 'customers';
    private const BALANCES = 'balances';

    /** The longest Telegram username the shop keeps. */
    private const USERNAME_MAX = 64;

    /** Telegram's first day: a join before it (or one in the future) is no date at all, and the customer joins today. */
    private const FIRST_DAY = '2013-08-14';

    public function __construct(
        private readonly WalletService $wallet,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
        private readonly OwnerLinks $owners,
    ) {}

    public function write(Run $run, ImportedCustomer $customer): void
    {
        if ($run->resellersOwn($customer->reseller)) {
            $run->skipped(self::KIND, $customer->key, ProblemReason::Reseller);

            return;
        }
        if ($customer->telegramId <= 0) {
            $run->skipped(self::KIND, $customer->key, ProblemReason::NotATelegramAccount, self::who($customer));

            return;
        }

        // What the transaction did is counted once it is committed: a try the database took back counts nothing.
        [$outcome, $credited, $spared, $first] = $this->db->transaction(function () use ($run, $customer): array {
            if ($this->links->brought($run->import, Links::CUSTOMER, $customer->key)) {
                // Merged into another account since: that one (Links::customer()).
                $id = $this->links->customer($run->import, $customer->key);
                $user = $id === null ? null : User::query()->find($id);
                if ($user === null) {
                    // Deleted by the owner since: theirs to remove — never brought back, nor their balance.
                    return ['removed', false, false, false];
                }
                // Brought before: nothing of theirs is written again, but what came to be known since — that they bought
                // there, their group, a balance that did not come then — comes now; and an earlier join day than their
                // row has (an import before the shop kept it on a known customer).
                $since = array_filter([
                    'bought_elsewhere_at' => $customer->boughtBefore && !$user->boughtElsewhere() ? now() : null,
                    'created_at' => self::earlier($user, $customer),
                ], static fn(mixed $value): bool => $value !== null);
                if ($since !== []) {
                    $user->forceFill($since)->save();
                }
                $this->join($run, $user, $customer);

                return ['linked', $this->balance($run, $user, $customer), false, false];
            }

            [$user, $outcome, $spared] = $this->find($run, $customer);
            $this->join($run, $user, $customer);
            $this->links->add($run->import, Links::CUSTOMER, $customer->key, $user->id);

            return [$outcome, $this->balance($run, $user, $customer), $spared, true];
        }, Ledger::ATTEMPTS);

        match ($outcome) {
            'created' => $run->created(self::KIND),
            'removed' => $run->skipped(self::KIND, $customer->key, ProblemReason::Removed),
            default => $run->linked(self::KIND),
        };
        if ($outcome === 'created' && self::joined($customer) === null) {
            // No join day the source knows: joined today here — what a payment method's account age reads (counted).
            $run->problem(self::KIND, $customer->key, ProblemReason::NoJoinDate);
        }
        if ($credited) {
            $run->created(self::BALANCES);
        }
        if ($spared) {
            $run->problem(self::KIND, $customer->key, ProblemReason::Refused, self::OWNERS_ACCOUNT);
        }
        $noPercent = self::noPercent($customer);
        if ($first && $noPercent !== null && $run->choices->on('discounts')) {
            $run->problem(self::KIND, $customer->key, ProblemReason::Refused, sprintf(self::NO_PERCENT, Text::isolated(Text::fit($noPercent, self::SHOWN)), Validation::PERCENT_MIN, Validation::PERCENT_MAX));
        }
        // With each import that was to bring it: one that can be read would come with the next.
        if ($customer->balanceRefused !== null && $outcome !== 'removed' && $run->choices->on('balances') && !$this->links->brought($run->import, Links::BALANCE, $customer->key)) {
            $run->problem(self::KIND, $customer->key, ProblemReason::Unreadable, sprintf(self::NO_BALANCE, Text::isolated(Text::fit($customer->balanceRefused, self::SHOWN))));
        }
    }

    /**
     * The shop's customer of their Telegram account, given what they lack (linked), or a new one (created) — the one the
     * bot made of them a moment ago, should they arrive meanwhile: the row is the unique index's to decide. And whether a
     * ban or an admin's role was left out for an account linked as the owner (spared()).
     *
     * @return array{User, 'created'|'linked', bool}
     */
    private function find(Run $run, ImportedCustomer $customer): array
    {
        $user = User::query()->where('telegram_id', $customer->telegramId)->first();
        if ($user === null) {
            try {
                [$user, $spared] = $this->db->transaction(fn(): array => $this->make($run, $customer));

                return [$user, 'created', $spared];
            } catch (UniqueConstraintViolationException) {
                // A locking read: MySQL's snapshot of this transaction would not show the row the bot just committed.
                $user = User::query()->where('telegram_id', $customer->telegramId)->lockForUpdate()->firstOrFail();
            }
        }
        [$user, $spared] = $this->fill($run, $user, $customer);

        return [$user, 'linked', $spared];
    }

    /**
     * A customer the shop does not have: their row as a newcomer's, but the day they joined the other bot.
     *
     * @return array{User, bool} The row, and whether a ban or an admin's role was left out (spared())
     */
    private function make(Run $run, ImportedCustomer $customer): array
    {
        $profile = Customers::profile($customer->username, $customer->firstName, $customer->lastName);
        $joined = self::joined($customer);
        $banned = $customer->banned && $run->choices->on('banned');
        $admin = $customer->admin && $run->choices->on('admins');
        $spared = $this->spared($customer, $banned, $admin);
        $user = new User();
        $user->forceFill([
            'telegram_id' => $customer->telegramId,
            'username' => $profile['username'] === null ? null : Text::fit($profile['username'], self::USERNAME_MAX),
            'first_name' => $profile['first_name'],
            'last_name' => $profile['last_name'],
            'phone' => $run->choices->on('phones') ? self::mobile($customer->phone) : null,
            'phone_exempt' => $customer->phoneExempt && $run->choices->on('phones'),
            'status' => $banned && !$spared ? UserStatus::Banned : UserStatus::Active,
            'role' => $admin && !$spared ? UserRole::Admin : UserRole::Customer,
            'discount_percent' => $run->choices->on('discounts') ? self::percent($customer->discountPercent) : 0,
            // Bought there: no newcomer here (User::boughtElsewhere()).
            'bought_elsewhere_at' => $customer->boughtBefore ? now() : null,
            'created_at' => $joined ?? now(),
        ])->save();

        return [$user, $spared];
    }

    /**
     * The day the customer joined the other bot, when the source knows one that can be (from Telegram's first day to
     * now); null otherwise — a newcomer then joins today (NoJoinDate in the report).
     */
    private static function joined(ImportedCustomer $customer): ?Carbon
    {
        $joined = $customer->joinedAt === null ? null : Carbon::instance($customer->joinedAt)->utc();

        return $joined !== null && $joined->gte(self::FIRST_DAY) && $joined->lte(now()) ? $joined : null;
    }

    /**
     * The customer's join day here moved back to the other bot's, when that is earlier (their account's age — the age a
     * payment method may ask — counts from the first of the two); null when it is not, or theirs here is unknown (old
     * enough for any age already: MethodAccess).
     */
    private static function earlier(User $user, ImportedCustomer $customer): ?Carbon
    {
        $joined = self::joined($customer);

        return $joined !== null && $user->created_at !== null && $joined->lt($user->created_at) ? $joined : null;
    }

    /**
     * A customer the shop has already: only what their row lacks — a username, a name, a mobile or an excuse from giving
     * one, a discount of their own, that they bought there, the day they joined the other bot when it is earlier than
     * theirs here (earlier()) — and what the owner chose to bring over it: a ban, an admin's role.
     *
     * @return array{User, bool} The row, and whether a ban or an admin's role was left out (spared())
     */
    private function fill(Run $run, User $user, ImportedCustomer $customer): array
    {
        $profile = Customers::profile($customer->username, $customer->firstName, $customer->lastName);
        $banned = $customer->banned && $run->choices->on('banned') && !$user->isBanned();
        $admin = $customer->admin && $run->choices->on('admins') && !$user->isAdmin();
        $spared = $this->spared($customer, $banned, $admin);
        $fill = array_filter([
            'username' => $user->username === null && $profile['username'] !== null ? Text::fit($profile['username'], self::USERNAME_MAX) : null,
            'first_name' => $user->first_name === null ? $profile['first_name'] : null,
            'last_name' => $user->last_name === null ? $profile['last_name'] : null,
            'phone' => $user->phone === null && $run->choices->on('phones') ? self::mobile($customer->phone) : null,
            'phone_exempt' => $customer->phoneExempt && $run->choices->on('phones') && !$user->phone_exempt ? true : null,
            'discount_percent' => $user->discount_percent === 0 && $run->choices->on('discounts') && self::percent($customer->discountPercent) > 0 ? self::percent($customer->discountPercent) : null,
            'status' => $banned && !$spared ? UserStatus::Banned : null,
            'role' => $admin && !$spared ? UserRole::Admin : null,
            'bought_elsewhere_at' => $customer->boughtBefore && !$user->boughtElsewhere() ? now() : null,
            'created_at' => self::earlier($user, $customer),
        ], static fn(mixed $value): bool => $value !== null);
        if (isset($fill['role'])) {
            try {
                StaffAccounts::change($user, static fn(): bool => $user->forceFill($fill)->save());
            } catch (AccountChangedException|ModelNotFoundException) {
                // Its Telegram account left it this very moment: whose it is now is found by the next step.
                throw new TryAgain();
            }
        } elseif ($fill !== []) {
            $user->forceFill($fill)->save();
        }

        return [$user, $spared];
    }

    /**
     * Whether the ban or the admin's role the import would write (`$banned`, `$admin`) is left out: the account is linked
     * as the owner in the bot (OwnerLinks), whose standing only the owner decides — UserActions refuses anyone else a ban
     * of it, and an admin's role there would outlive the link.
     */
    private function spared(ImportedCustomer $customer, bool $banned, bool $admin): bool
    {
        return ($banned || $admin) && $this->owners->isOwner($customer->telegramId);
    }

    /**
     * Into the group of their name (a group link the groups stage made), when the owner brings groups — once (a
     * membership link): taken out of it by the owner since, they stay out. Alone, whatever the group's «زیرمجموعه‌ها هم
     * عضو شوند»: an import brings no one in by their referrer (ReferralWriter).
     */
    private function join(Run $run, User $user, ImportedCustomer $customer): void
    {
        if ($customer->group === null || !$run->choices->on('groups') || $this->links->brought($run->import, Links::MEMBERSHIP, $customer->key)) {
            return;
        }
        // Never a group the owner deleted since: its row would refuse the customer, and their balance with them; nor is it
        // made again (brought once).
        $group = $this->links->row($run->import, Links::GROUP, $customer->group, CustomerGroup::class);
        if ($group !== null) {
            $user->groups()->syncWithoutDetaching([$group]);
            $this->links->add($run->import, Links::MEMBERSHIP, $customer->key, $group);
        }
    }

    /**
     * Their balance as one wallet line, when the owner brings balances and no import of this bot brought it before (its
     * `balance` link — whatever became of that line since: a balance is credited once, ever): a credit, or for a debt a
     * debit the credit allows — the debt, below whatever the customer is in debt here already. True when a line was
     * written.
     */
    private function balance(Run $run, User $user, ImportedCustomer $customer): bool
    {
        if (!$run->choices->on('balances') || !is_numeric($customer->balance) || Money::compare($customer->balance, 0) === 0 || $this->links->brought($run->import, Links::BALANCE, $customer->key)) {
            return false;
        }
        $description = sprintf(self::LINE, $run->label);
        $debt = Money::subtract(0, $customer->balance);
        $line = Money::isPositive($customer->balance)
            ? $this->wallet->credit($user, $customer->balance, $description)
            : $this->wallet->debit($user, $debt, $description, credit: Money::add($debt, Money::atLeastZero(Money::subtract(0, $user->balance()))));
        $this->links->add($run->import, Links::BALANCE, $customer->key, $line->id);

        return true;
    }

    /** A number Support\Mobile reads as an Iranian mobile, as the shop keeps one; null for anything else. */
    private static function mobile(?string $phone): ?string
    {
        return $phone === null ? null : Mobile::of($phone);
    }

    /** Their own discount; 0 for one that is no percent, never cut to 100: everything here would be free for them. */
    private static function percent(int $percent): int
    {
        return $percent >= Validation::PERCENT_MIN && $percent <= Validation::PERCENT_MAX ? $percent : 0;
    }

    /** What stands for their discount in the other bot when it is no percent, for the report; null when it is one, or none. */
    private static function noPercent(ImportedCustomer $customer): ?string
    {
        return $customer->discountRefused ?? ($customer->discountPercent !== 0 && self::percent($customer->discountPercent) === 0 ? (string) $customer->discountPercent : null);
    }

    /** What finds a customer without a Telegram account in the other bot: their username and names, when they have any. */
    private static function who(ImportedCustomer $customer): ?string
    {
        $profile = Customers::profile($customer->username, $customer->firstName, $customer->lastName);
        $words = array_filter([$profile['username'] === null ? null : Text::isolated('@' . $profile['username']), trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''))], static fn(?string $part): bool => $part !== null && $part !== '');

        return $words === [] ? null : implode(' — ', $words);
    }
}
