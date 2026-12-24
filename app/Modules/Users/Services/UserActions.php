<?php

declare(strict_types=1);

namespace App\Modules\Users\Services;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Database\Ledger;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\RequestUnderWayException;
use App\Core\Exceptions\RequestUnsureException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Accounts\Exceptions\AccountRefusedException;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Accounts\Services\TwoFactor;
use App\Modules\Auth\Actor;
use App\Modules\Auth\ActorKind;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Bots\Models\Bot;
use App\Modules\Notifications\Enums\Delivery;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Messages;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Enums\WalletTransactionType;
use App\Modules\Users\Exceptions\AccountChangedException;
use App\Modules\Users\Exceptions\BalanceChangedException;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Input;
use App\Support\Money;
use App\Support\Validation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * Support's decisions about a customer's account, from the panels, the website's admin side or the report group: ban,
 * the admin role (the panels and the report group), an excuse from the phone rule, their groups, a wallet adjustment,
 * turning two-factor sign-in off, signing out everywhere — and a message written to them. An admin never adjusts their
 * own wallet, nor from the website or the report group an agent's; from the website never touches an admin's or an
 * agent's account (another admin's wallet aside); from the report group never their own account nor an agent's; from
 * either never a seat of the management that is no admin by role (the owner's linked account, the agent's own in their
 * bot); from the report group never bans an admin (the role goes first), never puts one in a «همکار» group (its agent
 * prices would be theirs) nor makes an admin of someone in one or with their own discount, never touches another
 * admin's website sign-in. Each is logged with who did it.
 */
final class UserActions
{
    /**
     * A support message's longest, as Telegram counts it (Limits::length(): an emoji is two): a message holds 4096, the
     * heading and some room besides.
     */
    public const MESSAGE_MAX = 3500;

    /**
     * How deep support's debit by hand may take a wallet below zero — anyone's, a debt their next top-ups pay off first:
     * a billion Toman (Money::AMOUNT_MAX), a typo's bound rather than a credit; the customer spends nothing of it.
     */
    public const DEBT_MAX = Money::AMOUNT_MAX;

    /** A debit by hand past DEBT_MAX: the most, then the balance now («۲۰٬۰۰۰ تومان بدهی» below zero). */
    public const DEBT_PAST_MAX = 'بدهی کاربر از %s بیشتر نمی‌شود؛ موجودی فعلی: %s.';

    private const BALANCE_UNREAD = 'موجودی نمایش‌داده‌شده (expected_balance) را همان‌طور که API داده بفرستید.';

    public function __construct(
        private readonly WalletService $wallet,
        private readonly TwoFactor $twoFactor,
        private readonly CustomerSessions $sessions,
        private readonly CustomerGroups $groups,
        private readonly CustomerNotifier $notifier,
        private readonly LoggerInterface $logger,
        private readonly OwnerLinks $owners,
        private readonly KeyedRequests $requests,
        private readonly StaffAccounts $staff,
    ) {}

    /**
     * Bans the customer or lifts the ban.
     *
     * @param array<string, mixed> $input {status}
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's; from the report group, their
     *                               own account, an agent's, or an admin banned; from anyone but the owner, a Telegram
     *                               account linked as the owner banned
     * @throws ValidationException 422 on `status`
     */
    public function setStatus(User $user, Actor $actor, array $input): User
    {
        $status = UserStatus::tryFrom(Input::text($input, 'status')) ?? throw ValidationException::on('status', 'وضعیت باید «فعال» یا «مسدود» باشد.');
        $this->mayTouch($user, $actor);
        if ($actor->isGroupAdmin() && $status === UserStatus::Banned && $user->isAdmin()) {
            throw ActorRefusedException::adminBanned();
        }
        // A banned account manages nothing from the bot: one linked as the owner is banned by the owner alone, an agent's
        // own in their bot by the agent or the owner.
        if ($status === UserStatus::Banned && !$actor->isTheOwner()) {
            if ($this->isOwnersAccount($user)) {
                throw ActorRefusedException::ownerBanned();
            }
            if (!$actor->isTheAgent() && $this->isAgentsAccount($user)) {
                throw ActorRefusedException::agentBanned();
            }
        }

        $user->forceFill(['status' => $status])->save();
        $this->logger->info('Customer #{customer} made {status} by {reviewer}', ['customer' => $user->id, 'status' => $status->value, 'reviewer' => $actor->reviewer]);

        return $user;
    }

    /**
     * Sends the customer a message support wrote (CustomerNotifier::supportMessage()): to their Telegram chat through
     * their shop's bot — their email when they have no Telegram or turned the bot away —, and kept on their website.
     * Plain text, MESSAGE_MAX at most. Logged with who wrote it; what came of it is returned. From the website, never to
     * an admin's account (their own included) nor an agent's, as mayTouch() says.
     *
     * Under the request's Idempotency-Key `$key`, when it sent one, the same message asked again is answered by what came
     * of the first, nothing sent — but one that reached nobody for now (Delivery::Unreachable) goes again; one that may
     * have (Delivery::Unsure) does not.
     *
     * @param array<string, mixed> $input {text}
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     * @throws ValidationException 422 on `text`: empty or too long
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws RequestUnderWayException|RequestUnsureException 409: the first try is still at work, or was cut short
     */
    public function message(User $user, Actor $actor, array $input, ?string $key = null): Delivery
    {
        $text = Input::lines($input, 'text');
        if ($text === '') {
            throw ValidationException::on('text', 'متن پیام را بنویسید.');
        }
        if (Limits::length($text) > self::MESSAGE_MAX) {
            throw ValidationException::on('text', Validation::tooLong('متن پیام', self::MESSAGE_MAX));
        }
        // The report group's card offers it on agents' cards too, and never on the admin's own (CustomerMessage).
        if ($actor->isStaff()) {
            $this->mayTouch($user, $actor);
        }

        $delivery = Delivery::Unreachable;
        $request = KeyedRequest::of($key, $user->shop()->id, 'message', ['customer' => $user->id, 'text' => $text]);
        $earlier = $this->requests->once($request, function () use ($user, $text, &$delivery): ?string {
            $delivery = $this->notifier->supportMessage($user, $text);

            return $delivery === Delivery::Unreachable ? null : $delivery->value;
        }, unsure: static fn(): bool => true);
        if ($earlier !== null) {
            return Delivery::from($earlier);
        }
        $this->logger->info('Support message to customer #{customer} by {reviewer}: {delivery}', ['customer' => $user->id, 'reviewer' => $actor->reviewer, 'delivery' => $delivery->value]);

        return $delivery;
    }

    /**
     * Excuses the customer from the shop's phone rule — never asked for their number (Telegram\Gates\PhoneRequirement)
     * — or ends that.
     *
     * @param array<string, mixed> $input {phone_exempt}
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's; from the report group, their
     *                               own account or an agent's
     * @throws ValidationException 422 on `phone_exempt`
     */
    public function setPhoneExempt(User $user, Actor $actor, array $input): User
    {
        $exempt = Input::switch($input, 'phone_exempt');
        $this->mayTouch($user, $actor);

        $user->forceFill(['phone_exempt' => $exempt])->save();
        $this->logger->info('Customer #{customer} {exempt} the phone rule by {reviewer}', ['customer' => $user->id, 'exempt' => $user->phone_exempt ? 'excused from' : 'held to', 'reviewer' => $actor->reviewer]);

        return $user;
    }

    /**
     * Gives or takes the admin role (UserRole). From the report group, never to someone with their own discount or in a
     * «همکار» group: an admin's prices are the panel's to set (PersonalDiscounts, assignGroups()), and the role taken
     * off, either set and the role given back would go round that.
     *
     * @param array<string, mixed> $input {role}
     * @throws ActorRefusedException 403 from the report group, their own account or an agent's, or made an admin with
     *                               their own discount or in a «همکار» group
     * @throws AccountChangedException 409 its Telegram account changed since `$user` was read
     * @throws ModelNotFoundException the account was merged into another since
     * @throws ValidationException 422 on `role`
     */
    public function setRole(User $user, Actor $actor, array $input): User
    {
        $role = UserRole::tryFrom(Input::text($input, 'role')) ?? throw ValidationException::on('role', 'نقش باید «مشتری» یا «مدیر» باشد.');
        StaffAccounts::change($user, function () use ($user, $actor, $role): void {
            $this->mayTouch($user, $actor);
            if ($actor->isGroupAdmin() && $role === UserRole::Admin && !$user->isAdmin() && ($user->discount_percent > 0 || $user->paysAgentPrices())) {
                throw ActorRefusedException::adminWithOwnPrices();
            }
            // Set by hand, a linked account's role outlives its link (OwnerLinks::chosen()): the owner's own choice alone (or
            // the shop's itself, no person's).
            if (!$actor->isTheOwner() && $actor->kind !== ActorKind::System && $this->isOwnersAccount($user)) {
                throw ActorRefusedException::ownerRole();
            }

            $user->forceFill(['role' => $role])->save();
        });
        // Set by hand: the owner's choice, which unlinking an owner account no longer takes back.
        if ((int) $user->bot_id === Bot::MAIN && $user->telegram_id !== null) {
            $this->owners->chosen((int) $user->telegram_id);
        }
        $this->logger->info('Customer #{customer} made {role} by {reviewer}', ['customer' => $user->id, 'role' => $role->value, 'reviewer' => $actor->reviewer]);

        return $user;
    }

    /**
     * Credits or debits the wallet by hand, with a note the customer sees, under the actor's name — a debit past the
     * balance too, anyone's (an agent's past their credit), down to a debt of DEBT_MAX: a debt, nothing they may spend —,
     * and under the request's Idempotency-Key `$key` when it sent one: the same change asked again is answered by the line
     * it wrote (`wasRecentlyCreated` false), never made twice. With `expected_balance`, the balance the screen showed, it is
     * made at that balance alone: a debit never leaves a debt its screen did not say.
     *
     * @param array<string, mixed> $input {type: credit|debit, amount, description?, expected_balance?}
     * @throws BalanceChangedException 409 on `expected_balance`: the balance is another now
     * @throws ActorRefusedException 403 one of the shop's admins' own wallet; from the report group or the website, an
     *                               agent's or a seat of the management's (walletRefusal())
     * @throws ValidationException 422 under the field refused — on `amount`, a debit past DEBT_MAX (DEBT_PAST_MAX)
     * @throws KeyReusedException 422 on `idempotency_key`: the key wrote another line
     */
    public function adjustWallet(User $user, Actor $actor, array $input, ?string $key = null): WalletTransaction
    {
        $errors = [];

        $type = WalletTransactionType::tryFrom(Input::text($input, 'type'));
        if ($type === null) {
            $errors['type'][] = 'نوع تغییر باید افزایش یا کاهش باشد.';
        }

        $amount = Input::amount($input, 'amount');
        if ($amount === null || $amount <= 0 || $amount > Money::AMOUNT_MAX) {
            $errors['amount'][] = Validation::notAnAmount(Money::AMOUNT_MAX);
        }

        $note = null;
        try {
            $note = Input::note($input, 'description', Ledger::NOTE_MAX);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }
        $seen = Input::text($input, 'expected_balance');
        if ($seen !== '' && preg_match('/^-?[0-9]{1,12}(\.[0-9]{1,2})?\z/', $seen) !== 1) {
            $errors['expected_balance'][] = self::BALANCE_UNREAD;
        }
        if ($type === null || $amount === null || $errors !== []) {
            throw new ValidationException($errors);
        }
        $refusal = $this->walletRefusal($user, $actor);
        if ($refusal !== null) {
            throw $refusal;
        }

        try {
            $shown = $seen === '' ? null : $seen;
            $line = $type === WalletTransactionType::Credit
                ? $this->wallet->credit($user, $amount, $note ?? WalletService::LINE_CREDIT_BY_SUPPORT, $actor->reviewer, $key, $shown)
                : $this->wallet->debit($user, $amount, $note ?? WalletService::LINE_DEBIT_BY_SUPPORT, self::DEBT_MAX, $actor->reviewer, $key, $shown);
        } catch (InsufficientBalanceException $e) {
            throw ValidationException::on('amount', sprintf(self::DEBT_PAST_MAX, Money::format(self::DEBT_MAX), Messages::balance($e->balance)));
        }
        // The key's line answered again was logged when it was written.
        if ($line->wasRecentlyCreated) {
            $this->logger->info('A {type} of {amount} on the wallet of customer #{customer} by {reviewer} (line #{line})', ['type' => $type->value, 'amount' => $line->amount, 'customer' => $user->id, 'reviewer' => $actor->reviewer, 'line' => $line->id]);
        }

        return $line;
    }

    /**
     * Whether `$actor` may credit or debit the customer's wallet, whose it is counted (adjustWallet()'s 403s): the
     * customer's page offers it by this (`wallet_adjustable`). A grant the website withholds is its own refusal.
     */
    public function mayAdjustWallet(User $user, Actor $actor): bool
    {
        return $this->walletRefusal($user, $actor) === null;
    }

    /**
     * Why `$actor` may not change the customer's wallet by hand, whatever the change: their own, whoever they are; from
     * the report group or the website, an agent's — it carries their credit and their bot's traffic buying — or a seat of
     * the management (seatRefusal()): the panels'. Another admin's wallet is no refusal: two admins may credit each
     * other's. Null when they may.
     */
    private function walletRefusal(User $user, Actor $actor): ?ActorRefusedException
    {
        if ($actor->is($user->id)) {
            return ActorRefusedException::ownWallet();
        }
        if (!$actor->isGroupAdmin() && !$actor->isStaff()) {
            return null;
        }

        return $user->isAgent() ? ActorRefusedException::agentAccount() : $this->seatRefusal($user);
    }

    /**
     * Puts the customer in the groups the admin ticked, every one listed and no other (CustomerGroups::assign()) — from
     * the website never an admin's account, their own included, nor an agent's: a «همکار» group would set their prices.
     *
     * @param mixed $ids The `group_ids` the panel sent
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's — or a «همکار» group added
     *                               without the `catalog` grant; from the report group, their own account, an
     *                               agent's, or an admin put in a «همکار» group; from anywhere, a «همکار» group added
     *                               to the admin's own account
     * @throws ValidationException 422 on `group_ids` when one is not a group
     */
    public function assignGroups(User $user, Actor $actor, mixed $ids): void
    {
        $this->mayTouch($user, $actor);
        $this->mayPutIn($user, $actor, is_array($ids) ? $ids : []);

        $groups = $this->groups->assign($user, $actor, $ids);
        $this->logger->info('Customer #{customer} put in groups {groups} by {reviewer}', ['customer' => $user->id, 'groups' => $groups, 'reviewer' => $actor->reviewer]);
    }

    /**
     * Puts the customer in one group (`$in`) or takes them out of it, their other groups as they are — the report group's
     * switch, which names the group and the state it asks for, so it stands however often it is pressed and whoever
     * switches another group meanwhile (CustomerGroups::join(), leave()). By assignGroups()'s rules, and logged as it is.
     *
     * @throws ActorRefusedException 403 as assignGroups()
     * @throws ValidationException 422 on `group_ids` when it is not a group
     */
    public function switchGroup(User $user, Actor $actor, int $groupId, bool $in): void
    {
        $this->mayTouch($user, $actor);
        $this->mayPutIn($user, $actor, $in ? [$groupId] : []);

        $groups = $in ? $this->groups->join($user, $actor, $groupId) : $this->groups->leave($user, $groupId);
        $this->logger->info('Customer #{customer} put in groups {groups} by {reviewer}', ['customer' => $user->id, 'groups' => $groups, 'reviewer' => $actor->reviewer]);
    }

    /**
     * A «همکار» group among `$groups` that the customer is not in yet sets their prices: the report group never puts an
     * admin in one, nor any admin their own account.
     *
     * @param array<array-key, mixed> $groups
     * @throws ActorRefusedException 403
     */
    private function mayPutIn(User $user, Actor $actor, array $groups): void
    {
        $refusal = match (true) {
            $actor->isGroupAdmin() && $user->isAdmin() => ActorRefusedException::adminToAgentGroup(),
            $actor->is($user->id) => ActorRefusedException::ownPrices(),
            default => null,
        };
        if ($refusal !== null && $groups !== [] && $this->groups->addsAgentPricing($user, $groups)) {
            throw $refusal;
        }
    }

    /**
     * Turns the customer's website two-factor sign-in off (they lost the phone); they are notified.
     *
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     * @throws AccountRefusedException 422 it is not on
     */
    public function disableTwoFactor(User $user, Actor $actor): void
    {
        $this->mayTouch($user, $actor);
        $this->notAnAdminsSignIn($user, $actor);
        $this->twoFactor->turnOff($user, $actor);
    }

    /**
     * Signs the customer out of the website on every device.
     *
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     */
    public function endSessions(User $user, Actor $actor): void
    {
        $this->mayTouch($user, $actor);
        $this->notAnAdminsSignIn($user, $actor);
        $this->sessions->signOutEverywhere($user, $actor);
    }

    /**
     * From the report group, another admin's website sign-in — their two-factor, their devices — is the panel's: an
     * admin's sign-in opens the website's admin side.
     *
     * @throws ActorRefusedException 403
     */
    private function notAnAdminsSignIn(User $user, Actor $actor): void
    {
        if ($actor->isGroupAdmin() && $user->isAdmin()) {
            throw ActorRefusedException::adminAccount();
        }
    }

    /** Whether `$user` is a Telegram account linked as the owner (OwnerLinks), in the main bot. */
    public function isOwnersAccount(User $user): bool
    {
        return $this->staff->isOwners($user);
    }

    /** Whether `$user` is the agent's own account in their bot (the one AdminSeats seats as the agent). */
    public function isAgentsAccount(User $user): bool
    {
        return $this->staff->isAgentsOwn($user);
    }

    /**
     * A seat of the shop's management that is no admin by role (AdminSeats::exempt()): a Telegram account linked as the
     * owner in the main bot — its role set back to customer too —, or the agent's own account in their bot. Neither the
     * website nor the report group touches it: the panels' to change — here, and wherever else they decide about an
     * account (a payment method's lists, a customer's own discount, the report group's card). Null for any other account.
     */
    public function seatRefusal(User $user): ?ActorRefusedException
    {
        return match (true) {
            $this->isOwnersAccount($user) => ActorRefusedException::adminAccount(),
            $this->isAgentsAccount($user) => ActorRefusedException::agentAccount(),
            default => null,
        };
    }

    /**
     * From the website, an admin's or an agent's account is off limits (the panels' to change); from the report group, the
     * admin's own account and an agent's. From either, a seat of the management besides (seatRefusal()).
     *
     * @throws ActorRefusedException 403
     */
    private function mayTouch(User $user, Actor $actor): void
    {
        if ($actor->isGroupAdmin()) {
            if ($actor->is($user->id)) {
                throw ActorRefusedException::ownAccount();
            }
            if ($user->isAgent()) {
                throw ActorRefusedException::agentAccount();
            }
        } elseif ($actor->isStaff()) {
            if ($user->isAdmin()) {
                throw ActorRefusedException::adminAccount();
            }
            if ($user->isAgent()) {
                throw ActorRefusedException::agentAccount();
            }
        } else {
            return;
        }
        $refusal = $this->seatRefusal($user);
        if ($refusal !== null) {
            throw $refusal;
        }
    }
}
