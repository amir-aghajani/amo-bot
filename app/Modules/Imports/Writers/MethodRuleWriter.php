<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Auth\Actor;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedMethodRule;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Exceptions\RuleChangedException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentCards;
use App\Modules\Payments\Services\PaymentMethodRules;
use Illuminate\Database\ConnectionInterface;

/**
 * The method rules stage: a customer the other bot kept from a way of paying put on the block list of the method it came
 * as, and one it alone showed it on its allow list — as support puts them there (PaymentMethodRules), under the name of
 * who started the import. A block goes onto that method whichever it is, the owner's own card method too: a customer the
 * other bot kept from its cards is kept from the shop's. An allow lets a customer use a method even while it is switched
 * off, so it goes only onto a card method this import made — switched off, its cards too — and only while the shop shows
 * cards at all: while card payments go to support's private chat a card method is offered whatever its cards
 * (PaymentCards::offers()). With «کارت‌های بانکی» off no card rule comes. A customer on a list of the method already keeps
 * their place: theirs is the owner's word.
 */
final class MethodRuleWriter
{
    private const KIND = 'method_rules';

    /** Why the customer is on the list, in their rule's note. */
    private const BLOCKED = 'در %s این روش پرداخت به او نشان داده نمی‌شد';
    private const ALLOWED = 'در %s این روش پرداخت به او نشان داده می‌شد';

    /** Who put them there, when the import keeps no name of who started it. */
    private const BY = 'انتقال از %s';

    public function __construct(
        private readonly PaymentMethodRules $rules,
        private readonly PaymentCards $cards,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedMethodRule $rule): void
    {
        if ($run->broughtBefore(Links::METHOD_RULE, self::KIND, $rule->key, PaymentMethodUser::class)) {
            return;
        }
        if ($rule->methodKey === ImportedPaymentMethod::CARDS && !$run->choices->on('cards')) {
            // «کارت‌های بانکی» off: the owner's choice, only counted — even where an earlier import linked a card method.
            $run->skipped(self::KIND, $rule->key, ProblemReason::NotChosen);

            return;
        }
        $customer = $this->links->customer($run->import, $rule->customerKey);
        if ($customer === null) {
            // A customer brought and deleted by the owner since takes their rules with them (brought once); a reseller
            // bot's, not chosen, theirs.
            $run->skipped(self::KIND, $rule->key, match (true) {
                $this->links->brought($run->import, Links::CUSTOMER, $rule->customerKey) => ProblemReason::Removed,
                $rule->reseller !== null && !$run->choices->on('resellers') => ProblemReason::Reseller,
                default => ProblemReason::NoCustomer,
            });

            return;
        }
        $methodId = $this->links->row($run->import, Links::PAYMENT_METHOD, $rule->methodKey, PaymentMethod::class);
        $method = $methodId === null ? null : PaymentMethod::query()->find($methodId);
        if ($method === null) {
            $run->skipped(self::KIND, $rule->key, ProblemReason::MethodGone);

            return;
        }
        if ($rule->allow && (!PaymentMethodWriter::madeHere($run->import, $method) || $this->cards->toSupport())) {
            // An allow would open the method, switched off, to the customer: the owner's own, or any while card payments
            // go to support's private chat.
            $run->skipped(self::KIND, $rule->key, ProblemReason::AllowWithheld);

            return;
        }
        $kept = PaymentMethodUser::query()->where(['payment_method_id' => $method->id, 'user_id' => $customer])->value('id');
        if ($kept !== null) {
            $this->links->add($run->import, Links::METHOD_RULE, $rule->key, (int) $kept);
            $run->linked(self::KIND);

            return;
        }

        $by = $run->import->reviewer ?? sprintf(self::BY, $run->label);
        $input = [
            'user_id' => $customer,
            'rule' => ($rule->allow ? MethodRule::Allow : MethodRule::Block)->value,
            'note' => sprintf($rule->allow ? self::ALLOWED : self::BLOCKED, Run::isolate($run->label)),
            // On no list now, or nothing is changed: a rule set meanwhile is never moved.
            PaymentMethodRules::EXPECTED => null,
        ];
        try {
            // The rule and its link together.
            $this->db->transaction(function () use ($run, $rule, $method, $by, $input): void {
                $row = $this->rules->add($method, Actor::machine($by), $input);
                $this->links->add($run->import, Links::METHOD_RULE, $rule->key, $row->id);
            });
        } catch (RuleChangedException) {
            // Put on a list meanwhile: theirs stays.
            $row = PaymentMethodUser::query()->where(['payment_method_id' => $method->id, 'user_id' => $customer])->value('id');
            $this->links->add($run->import, Links::METHOD_RULE, $rule->key, $row === null ? null : (int) $row);
            $run->linked(self::KIND);

            return;
        } catch (DomainRuleException $e) {
            // The owner's own Telegram account, say: nobody but the owner rules it.
            $run->skipped(self::KIND, $rule->key, ProblemReason::Refused, Run::words($e));

            return;
        }
        $run->created(self::KIND);
    }
}
