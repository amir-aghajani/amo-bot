<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\Page;
use App\Core\Database\PageRequest;
use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\MethodState;
use App\Modules\Payments\Exceptions\NoRulesException;
use App\Modules\Payments\Exceptions\OwnersRuleException;
use App\Modules\Payments\Exceptions\OwnRuleException;
use App\Modules\Payments\Exceptions\RuleChangedException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\UserDirectory;
use App\Support\Input;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * The payment methods' allow lists («لیست سفید») and block lists («لیست سیاه») as support keeps them (MethodRule,
 * PaymentMethodUser; what they do: MethodAccess): a method's two lists from its dialog, and one customer's rule on each
 * method from their page — and the report group's card, through the same API. Any method of the shop but the built-ins
 * (the wallet, the outside row), which take none: as missing as no row (404). Each rule keeps why (`note`, at most
 * NOTE_MAX) and who set it or last changed it (`created_by`, as a decision keeps its admin: Reviewers). Whose accounts an
 * actor may rule is UserActions' rule for changing an account (mayRule()): nobody their own, a website's admin no admin's
 * or agent's, a report group's admin no agent's — nor either the agent's own account in their bot —, and an account
 * linked as the owner the owner alone. A change drawn from a screen may say what that screen showed (`rule` of a removal,
 * `expected_rule` of a change): one that no longer holds changes nothing (RuleChangedException). A block marks the
 * customer's receipts in review for the method «by hand only» (ReceiptsInReview::byHand()). Each change is logged with
 * who made it.
 */
final class PaymentMethodRules
{
    /** The longest note a rule keeps. */
    public const NOTE_MAX = 255;

    /** What a change carries as the customer's rule its screen showed (null: on neither list); left out, not asked. */
    public const EXPECTED = 'expected_rule';

    /** The longest name of who set a rule (`created_by`). */
    private const BY_MAX = 64;

    private const NO_RULE = 'لیست را انتخاب کنید: «allow» (لیست سفید) یا «block» (لیست سیاه).';
    private const NO_EXPECTED = 'لیستی که صفحه نشان می‌داد باید «allow»، «block» یا خالی (هیچ‌کدام) باشد.';
    private const NO_CUSTOMER = 'این کاربر در این فروشگاه نیست.';

    public function __construct(
        private readonly MethodAccess $access,
        private readonly GatewayRegistry $gateways,
        private readonly Reviewers $reviewers,
        private readonly ReceiptsInReview $receipts,
        private readonly UserActions $accounts,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * One of the shop's methods that take lists, by id.
     *
     * @throws ModelNotFoundException 404: no such row
     * @throws NoRulesException 404: a built-in, said in words
     */
    public function method(int $id): PaymentMethod
    {
        $method = PaymentMethod::query()->findOrFail($id);
        if (MethodAccess::builtin($method)) {
            throw new NoRulesException($method);
        }

        return $method;
    }

    /**
     * The method's lists, the latest change first (a customer put on one, moved or their note changed) — one of them with
     * `?rule=` —, searched by the customer's name, @username, email or Telegram id (`#12`: customer 12).
     */
    public function search(PaymentMethod $method, PageRequest $list): Page
    {
        $query = PaymentMethodUser::query()->where('payment_method_id', $method->id)->with('user');
        $rule = $list->enum('rule', MethodRule::class);
        if ($rule !== null) {
            $query->where('rule', $rule->value);
        }
        $list->search($query, static function (Builder $rows, string $term): void {
            $rows->whereIn('user_id', User::idsMatching($term));
        }, 'user_id');

        return Page::fetchTogether($query->latest('updated_at')->latest('id'), $list, $this->presentAll(...));
    }

    /**
     * Put the customer `user_id` on the method's list `rule`, with why (`note`); one on the other list moves to this one,
     * its note replaced; one on this list already keeps their note unless another is sent (set()).
     *
     * @param array<string, mixed> $input {user_id, rule, note?, expected_rule?}
     * @throws ValidationException 422 on `user_id` (no customer of the shop), `rule`, `note` or `expected_rule`
     * @throws RuleChangedException 422 on `expected_rule`: they are on another list, or none, than it says
     * @throws OwnRuleException|OwnersRuleException|ActorRefusedException 403: an account the actor may not rule (mayRule())
     */
    public function add(PaymentMethod $method, Actor $actor, array $input): PaymentMethodUser
    {
        $id = Input::integerOf($input['user_id'] ?? null);
        $user = $id === null ? null : User::query()->find($id);
        if ($user === null) {
            throw ValidationException::on('user_id', self::NO_CUSTOMER);
        }

        return $this->set($method, $user, $actor, $input);
    }

    /**
     * The customer's rule on the method again: the list (`rule`) and why (`note`).
     *
     * @param array<string, mixed> $input {rule, note?, expected_rule?}
     * @throws ModelNotFoundException 404: they are on neither of its lists
     * @throws ValidationException 422 on `rule`, `note` or `expected_rule`
     * @throws RuleChangedException 422 on `expected_rule`
     * @throws OwnRuleException|OwnersRuleException|ActorRefusedException 403
     */
    public function change(PaymentMethod $method, User $user, Actor $actor, array $input): PaymentMethodUser
    {
        self::listed($method, $user);

        return $this->set($method, $user, $actor, $input);
    }

    /**
     * Take the customer off the method's lists: its own rules hold for them again. With `rule` (the list the screen showed
     * them on), only off that list: on the other one now, nothing is taken off (a block is never lifted unseen).
     *
     * @param array<string, mixed> $input {rule?}
     * @throws ModelNotFoundException 404: they are on neither of its lists
     * @throws ValidationException 422 on `rule` that is no list
     * @throws RuleChangedException 422 on `rule`: they are on the other list now
     * @throws OwnRuleException|OwnersRuleException|ActorRefusedException 403
     */
    public function remove(PaymentMethod $method, User $user, Actor $actor, array $input = []): void
    {
        $row = self::listed($method, $user);
        $this->mayRule($user, $actor);
        $seen = self::expected($input, 'rule', listOnly: true);
        $this->drop($row, $user, $actor, $seen === false ? null : $seen, 'rule');
    }

    /**
     * «روش‌های پرداخت» of a customer: how old their account is (null: unknown, counted old enough), and every method of the
     * shop that takes lists in checkout order with their rule on it and whether it is offered to them now, and why
     * (MethodAccess) — never offered while its driver is not installed, or its gateway takes only a payer with a Telegram
     * account and they have none (state `off`, whatever the lists but its block list).
     *
     * @return array{account_days: int|null, methods: list<array<string, mixed>>}
     */
    public function forCustomer(User $user): array
    {
        $rows = PaymentMethodUser::query()->where('user_id', $user->id)->get()->keyBy('payment_method_id')->all();
        $rules = array_map(static fn(PaymentMethodUser $row): MethodRule => $row->rule, $rows);
        $methods = array_filter(PaymentMethod::query()->oldest('sort')->oldest('id')->get()->all(), static fn(PaymentMethod $method): bool => !MethodAccess::builtin($method));

        return [
            'account_days' => MethodAccess::accountDays($user),
            'methods' => array_values(array_map(function (PaymentMethod $method) use ($user, $rows, $rules): array {
                $row = $rows[$method->id] ?? null;
                $state = $this->access->state($method, $user, $rules);
                if ($state->offered() && !$this->usable($method, $user)) {
                    $state = MethodState::Off;
                }

                return [
                    'id' => $method->id,
                    'label' => $method->label,
                    'driver' => $method->driver,
                    'kind' => $this->gateways->kind($method->driver)?->value,
                    'enabled' => $method->enabled,
                    'min_account_days' => $method->min_account_days,
                    'rule' => $row?->rule->value,
                    'note' => $row?->note,
                    'created_by' => $this->reviewers->present($row?->created_by),
                    'ruled_at' => $row?->updated_at?->toIso8601String(),
                    'state' => $state->value,
                ];
            }, $methods)),
        ];
    }

    /**
     * The customer's rule on one method from their page: `allow`, `block` or null (neither list), with why (`note`, not
     * read with null); every method as forCustomer() answers. With `expected_rule` (what the page showed: `allow`,
     * `block`, or null for neither), nothing changes when they are on another list, or none, now.
     *
     * @param array<string, mixed> $input {rule: allow|block|null, note?, expected_rule?}
     * @return array{account_days: int|null, methods: list<array<string, mixed>>}
     * @throws ValidationException 422 on `rule`, `note` or `expected_rule`
     * @throws RuleChangedException 422 on `expected_rule`
     * @throws OwnRuleException|OwnersRuleException|ActorRefusedException 403
     */
    public function setForCustomer(User $user, PaymentMethod $method, Actor $actor, array $input): array
    {
        if (!array_key_exists('rule', $input) || $input['rule'] !== null) {
            $this->set($method, $user, $actor, $input);

            return $this->forCustomer($user);
        }
        $this->mayRule($user, $actor);
        $seen = self::expected($input, self::EXPECTED);
        $row = PaymentMethodUser::query()->where(['payment_method_id' => $method->id, 'user_id' => $user->id])->first();
        if ($seen !== false && $row?->rule !== $seen) {
            throw new RuleChangedException(self::EXPECTED, $row?->rule);
        }
        if ($row !== null) {
            $this->drop($row, $user, $actor, $seen === false ? null : $seen, self::EXPECTED);
        }

        return $this->forCustomer($user);
    }

    /** @return array<string, mixed> One customer on a list, as the screens show them. */
    public function present(PaymentMethodUser $row): array
    {
        return $this->presentAll([$row])[0];
    }

    /**
     * The customer's rule on the method set — the row made, or moved and its note replaced —, who set it kept. Their rule
     * unchanged and no `note` sent, the row stays as it was, its note and who set it too. A block marks their receipts in
     * review for the method «by hand only» (ReceiptsInReview::byHandFor()).
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `rule`, `note` or `expected_rule`, all at once
     * @throws RuleChangedException 422 on `expected_rule`
     * @throws OwnRuleException|OwnersRuleException|ActorRefusedException 403
     */
    private function set(PaymentMethod $method, User $user, Actor $actor, array $input): PaymentMethodUser
    {
        $this->mayRule($user, $actor);
        $errors = [];
        $rule = MethodRule::tryFrom(is_string($input['rule'] ?? null) ? $input['rule'] : '');
        if ($rule === null) {
            $errors['rule'][] = self::NO_RULE;
        }
        $note = null;
        try {
            $note = Input::note($input, 'note', self::NOTE_MAX);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }
        $seen = false;
        try {
            $seen = self::expected($input, self::EXPECTED);
        } catch (ValidationException $e) {
            $errors += $e->errors();
        }
        ValidationException::ifAny($errors);

        $keys = ['payment_method_id' => $method->id, 'user_id' => $user->id];
        $kept = PaymentMethodUser::query()->where($keys)->first();
        if ($seen !== false && $kept?->rule !== $seen) {
            throw new RuleChangedException(self::EXPECTED, $kept?->rule);
        }
        $values = ['rule' => $rule, 'note' => $note, 'created_by' => mb_substr($actor->name(), 0, self::BY_MAX)];
        $sendsNote = array_key_exists('note', $input);
        if ($kept !== null && $kept->rule === $rule && !$sendsNote) {
            $row = $kept;
        } else {
            $row = $seen === false ? self::write($keys, $values, $sendsNote) : self::writeOver($kept, $keys, $values);
            $this->logger->info('Customer #{customer} put on the {rule} list of payment method #{method} by {reviewer}', ['customer' => $user->id, 'rule' => $rule?->value, 'method' => $method->id, 'reviewer' => $actor->reviewer]);
        }
        if ($rule === MethodRule::Block) {
            $this->receipts->byHandFor($method->id, $user->id);
        }

        return $row->setRelation('user', $user);
    }

    /**
     * The customer's row (`$keys`) made or written whichever list they are on: this request's word is the last.
     *
     * @param array{payment_method_id: int, user_id: int} $keys
     * @param array{rule: MethodRule, note: string|null, created_by: string} $values
     */
    private static function write(array $keys, array $values, bool $sendsNote): PaymentMethodUser
    {
        try {
            return PaymentMethodUser::query()->updateOrCreate($keys, $values);
        } catch (UniqueConstraintViolationException) {
            // Put there by another request at the same moment: this one's word is the last — but a note it did not send.
            $row = PaymentMethodUser::query()->where($keys)->firstOrFail();
            if ($row->rule !== $values['rule'] || $sendsNote) {
                $row->fill($values)->save();
            }

            return $row;
        }
    }

    /**
     * The customer's row (`$keys`) written while they still are where the screen showed them, compared as it is written:
     * on `$kept`'s list, or — none — on neither. Moved, taken off or put on one by another admin at the same moment,
     * nothing is written over their change.
     *
     * @param array{payment_method_id: int, user_id: int} $keys
     * @param array{rule: MethodRule, note: string|null, created_by: string} $values
     * @throws RuleChangedException 422 on `expected_rule`
     */
    private static function writeOver(?PaymentMethodUser $kept, array $keys, array $values): PaymentMethodUser
    {
        if ($kept === null) {
            try {
                return PaymentMethodUser::query()->create($keys + $values);
            } catch (UniqueConstraintViolationException) {
                throw new RuleChangedException(self::EXPECTED, self::ruleNow($keys));
            }
        }
        $values['rule'] = $values['rule']->value;
        if (PaymentMethodUser::query()->whereKey($kept->id)->where('rule', $kept->rule->value)->update($values) === 0) {
            throw new RuleChangedException(self::EXPECTED, self::ruleNow($keys));
        }

        return $kept->refresh();
    }

    /**
     * The list the customer is on now; null for neither.
     *
     * @param array{payment_method_id: int, user_id: int} $keys
     */
    private static function ruleNow(array $keys): ?MethodRule
    {
        return PaymentMethodUser::query()->where($keys)->first()?->rule;
    }

    /**
     * Take the customer of `$row` off the method's lists — with `$from`, only while they are still on that list, compared
     * as the row is deleted —; otherwise nothing is, and the refusal names the field that carried `$from` and where they
     * are now. Taken off meanwhile by another: a removal is told so (404), a reset has what it asked.
     *
     * @throws RuleChangedException
     * @throws ModelNotFoundException 404
     */
    private function drop(PaymentMethodUser $row, User $user, Actor $actor, ?MethodRule $from, string $field): void
    {
        $keys = ['payment_method_id' => $row->payment_method_id, 'user_id' => $row->user_id];
        if (PaymentMethodUser::query()->where($keys)->when($from !== null, static fn(Builder $rows) => $rows->where('rule', $from?->value))->delete() === 0) {
            $now = PaymentMethodUser::query()->where($keys)->first();
            if ($now !== null) {
                throw new RuleChangedException($field, $now->rule);
            }
            if ($field === 'rule') {
                throw (new ModelNotFoundException())->setModel(PaymentMethodUser::class);
            }

            return;
        }
        $this->logger->info('Customer #{customer} taken off the {rule} list of payment method #{method} by {reviewer}', ['customer' => $user->id, 'rule' => ($from ?? $row->rule)->value, 'method' => $row->payment_method_id, 'reviewer' => $actor->reviewer]);
    }

    /**
     * What a change says its screen showed, `$field` of `$input`: a list, or — not `$listOnly` — null for neither; false
     * when it is left out (nothing asked). A blank value is left out too.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `$field`
     */
    private static function expected(array $input, string $field, bool $listOnly = false): MethodRule|false|null
    {
        if (!array_key_exists($field, $input) || $input[$field] === '' || ($listOnly && $input[$field] === null)) {
            return false;
        }
        if ($input[$field] === null) {
            return null;
        }

        return MethodRule::tryFrom(is_string($input[$field]) ? $input[$field] : '') ?? throw ValidationException::on($field, $listOnly ? self::NO_RULE : self::NO_EXPECTED);
    }

    /**
     * The customer's row on the method's lists.
     *
     * @throws ModelNotFoundException 404: on neither list
     */
    private static function listed(PaymentMethod $method, User $user): PaymentMethodUser
    {
        return PaymentMethodUser::query()->where(['payment_method_id' => $method->id, 'user_id' => $user->id])->firstOrFail();
    }

    /**
     * Whether the actor may put the customer on a list or take them off — UserActions' rule for changing an account:
     * nobody their own; from the website, no admin's or agent's (the panels'); from the report group, no agent's; an
     * account linked as the owner (UserActions::isOwnersAccount()), the owner themselves alone; and from either, no other
     * seat of the management — the agent's own account in their bot (UserActions::seatRefusal()).
     *
     * @throws OwnRuleException 403: their own account
     * @throws ActorRefusedException 403: an admin's, an agent's or the agent's seat, as above
     * @throws OwnersRuleException 403: the owner's, by anyone else
     */
    private function mayRule(User $user, Actor $actor): void
    {
        if ($actor->is($user->id)) {
            throw new OwnRuleException();
        }
        if (($actor->isStaff() || $actor->isGroupAdmin()) && $user->isAgent()) {
            throw ActorRefusedException::agentAccount();
        }
        if ($actor->isStaff() && $user->isAdmin()) {
            throw ActorRefusedException::adminAccount();
        }
        if (!$actor->isTheOwner() && $this->accounts->isOwnersAccount($user)) {
            throw new OwnersRuleException();
        }
        $seat = $actor->isStaff() || $actor->isGroupAdmin() ? $this->accounts->seatRefusal($user) : null;
        if ($seat !== null) {
            throw $seat;
        }
    }

    /**
     * Whether the method can take this customer at all, whatever the lists: its driver installed, and — a gateway whose
     * payer is a Telegram account (Rialit) — a customer who has one.
     */
    private function usable(PaymentMethod $method, User $user): bool
    {
        return $this->gateways->find($method->driver) !== null && !$this->gateways->lacksPayer($method, $user);
    }

    /**
     * Customers on a list, as the screens show them: who, which list, why, and who put them there (as its reader may see
     * an admin: Reviewers::present()).
     *
     * @param iterable<PaymentMethodUser> $rows
     * @return list<array<string, mixed>>
     */
    private function presentAll(iterable $rows): array
    {
        $presented = [];
        foreach ($rows as $row) {
            $presented[] = [
                'user' => UserDirectory::presentRef($row->user),
                'rule' => $row->rule->value,
                'note' => $row->note,
                'created_by' => $this->reviewers->present($row->created_by),
                'created_at' => $row->created_at?->toIso8601String(),
                'updated_at' => $row->updated_at?->toIso8601String(),
            ];
        }

        return $presented;
    }
}
