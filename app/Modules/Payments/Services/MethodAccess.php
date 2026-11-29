<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\MethodState;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may use a payment method — the one rule every way to pay asks (PaymentMethods' checkout lists and refusals,
 * PaymentService's payments and receipts, the bank SMS's matching, the review window): a customer on its block list
 * never, one on its allow list even while it is switched off and whatever their account's age, anyone else while it is
 * switched on and their account is at least its `min_account_days` old. No customer known (a website's guest) is
 * offered it only while it is on and asks no age. The built-ins (the wallet, the outside row) take no lists and ask no
 * age: their switch alone.
 */
final class MethodAccess
{
    /** The customer's rule on a method as withRules() reads it beside the method's row. */
    private const RULE = 'customer_rule';

    /**
     * The methods `$query` finds, `$customer`'s rule on each read in the same query (a checkout reads no more than it
     * did), and those rules by method id — what state() takes for a list.
     *
     * @param Builder<PaymentMethod> $query
     * @return array{0: list<PaymentMethod>, 1: array<int, MethodRule>}
     */
    public static function withRules(Builder $query, ?User $customer): array
    {
        if ($customer === null) {
            return [array_values($query->get()->all()), []];
        }
        $rule = PaymentMethodUser::query()->select('rule')->whereColumn('payment_method_users.payment_method_id', 'payment_methods.id')->where('user_id', $customer->id)->limit(1);
        $methods = array_values($query->addSelect([self::RULE => $rule])->get()->all());
        $rules = [];
        foreach ($methods as $method) {
            $read = MethodRule::tryFrom((string) $method->getAttribute(self::RULE));
            // Read alongside, never a column of its own: the row stays as it is kept.
            $method->offsetUnset(self::RULE);
            if ($read !== null) {
                $rules[$method->id] = $read;
            }
        }

        return [$methods, $rules];
    }

    /**
     * Whether `$customer` (null: a guest) is offered the method now, and why. `$rules`: their rules as withRules()
     * reads them, for a list of methods; left out, only their rule on this method is read (rule()).
     *
     * @param array<int, MethodRule>|null $rules
     */
    public function state(PaymentMethod $method, ?User $customer, ?array $rules = null): MethodState
    {
        if (self::builtin($method)) {
            return $method->enabled ? MethodState::On : MethodState::Off;
        }
        $rule = match (true) {
            $customer === null => null,
            $rules !== null => $rules[$method->id] ?? null,
            default => $this->rule($method->id, $customer->id),
        };

        return match (true) {
            $rule === MethodRule::Block => MethodState::Blocked,
            $rule === MethodRule::Allow => MethodState::Allowed,
            !$method->enabled => MethodState::Off,
            self::tooYoung($method, $customer) => MethodState::Young,
            default => MethodState::On,
        };
    }

    /**
     * Whether `$customer` is offered the method for a FREE order: whatever its block list and the account age it asks —
     * nothing is taken, the wallet settles it whichever way it names (Checkout::pay()) —, while it is switched on or they
     * are on its allow list (state()); a built-in, while it is on.
     *
     * @param array<int, MethodRule>|null $rules
     */
    public function offeredFree(PaymentMethod $method, ?User $customer, ?array $rules = null): bool
    {
        return $method->enabled || $this->state($method, $customer, $rules) === MethodState::Allowed;
    }

    /**
     * Why `$customer` may not use the method now, in their words; null when they may. Reads only their rule on it.
     */
    public function refusal(PaymentMethod $method, ?User $customer): ?MethodUnavailableException
    {
        return match ($this->state($method, $customer)) {
            MethodState::Blocked => MethodUnavailableException::blocked($method),
            MethodState::Off => MethodUnavailableException::off($method),
            MethodState::Young => MethodUnavailableException::young($method),
            MethodState::On, MethodState::Allowed => null,
        };
    }

    /** The customer `$userId`'s rule on the method `$methodId`, by the lists' unique key; null for none. */
    public function rule(int $methodId, int $userId): ?MethodRule
    {
        $rule = PaymentMethodUser::query()->where(['payment_method_id' => $methodId, 'user_id' => $userId])->value('rule');

        return $rule instanceof MethodRule ? $rule : MethodRule::tryFrom((string) $rule);
    }

    /** Whether the customer `$userId` is on the block list of the method `$methodId`. */
    public function blocks(int $methodId, int $userId): bool
    {
        return $this->rule($methodId, $userId) === MethodRule::Block;
    }

    /** Whether the payment's customer is on its method's block list: their receipt is refused, and nothing approves it by itself. */
    public function blocksPayment(Payment $payment): bool
    {
        return $this->blocks($payment->payment_method_id, (int) $payment->order->user_id);
    }

    /**
     * Whole days since the customer's account was made (`created_at`: an imported customer's join date in the other bot);
     * null when that is unknown — old enough for any age a method asks (tooYoung()), so no age is shown either.
     */
    public static function accountDays(User $customer): ?int
    {
        return $customer->created_at === null ? null : max(0, (int) floor($customer->created_at->diffInDays(now())));
    }

    /**
     * Payments whose customer is on their method's block list, as a condition on `$payments` — or, `$not`, whose customer
     * is not: what the review window approves (Tasks\AutoApproveReceiptsTask).
     *
     * @param Builder<Payment> $payments
     * @return Builder<Payment>
     */
    public static function whereBlocked(Builder $payments, bool $not = false): Builder
    {
        $rule = PaymentMethodUser::query()
            ->withoutGlobalScope(CurrentBot::SCOPE)
            ->selectRaw('1')
            ->where('rule', MethodRule::Block->value)
            ->whereColumn('payment_method_users.payment_method_id', 'payments.payment_method_id')
            ->whereColumn('payment_method_users.user_id', 'orders.user_id');
        $blocked = static fn(Builder $order): Builder => $order->whereExists($rule);

        return $not ? $payments->whereDoesntHave('order', $blocked) : $payments->whereHas('order', $blocked);
    }

    /** The built-in wallet or outside row: no lists, no age, their switch alone. */
    public static function builtin(PaymentMethod $method): bool
    {
        return $method->isWallet() || $method->isOutside();
    }

    /** Whether the method asks an account age `$customer` has not reached — any, for a guest; never one whose age is unknown. */
    private static function tooYoung(PaymentMethod $method, ?User $customer): bool
    {
        $days = (int) $method->min_account_days;
        if ($days <= 0) {
            return false;
        }
        if ($customer === null) {
            return true;
        }

        return $customer->created_at !== null && $customer->created_at->gt(now()->subDays($days));
    }
}
