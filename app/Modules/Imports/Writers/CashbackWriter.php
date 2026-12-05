<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Exceptions\ValidationException;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedCashbackRule;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Services\CashbackRules;
use App\Modules\Users\Models\CustomerGroup;
use Illuminate\Database\ConnectionInterface;

/**
 * The cashback stage: each cashback of the other bot made as the shop's rule, as the panels make one (CashbackRules) —
 * always switched off, and the shop's cashback switch left as it is —, on the method its way of paying came as and the
 * group its agents came into. A rule the shop has already, alike in all of it, is linked.
 */
final class CashbackWriter
{
    private const KIND = 'cashback';

    public function __construct(
        private readonly CashbackRules $rules,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
    ) {}

    public function write(Run $run, ImportedCashbackRule $record): void
    {
        if ($run->broughtBefore(Links::CASHBACK, self::KIND, $record->key, CashbackRule::class)) {
            return;
        }
        if ($record->methodKey === ImportedPaymentMethod::CARDS && !$run->choices->on('cards')) {
            // «کارت‌های بانکی» off: the owner's choice, only counted — even where an earlier import linked a card method.
            $run->skipped(self::KIND, $record->key, ProblemReason::NotChosen);

            return;
        }
        $method = $record->methodKey === null ? null : $this->links->row($run->import, Links::PAYMENT_METHOD, $record->methodKey, PaymentMethod::class);
        if ($record->methodKey !== null && $method === null) {
            $run->skipped(self::KIND, $record->key, ProblemReason::MethodGone);

            return;
        }
        $group = $record->groupKey === null ? null : $this->links->row($run->import, Links::GROUP, $record->groupKey, CustomerGroup::class);
        if ($record->groupKey !== null && $group === null) {
            // Its group did not come: «گروه‌ها» off, or the group deleted since.
            $run->skipped(self::KIND, $record->key, $this->links->brought($run->import, Links::GROUP, $record->groupKey) ? ProblemReason::Removed : ProblemReason::NotChosen);

            return;
        }
        $types = $record->orderTypes ?? CashbackRule::DEFAULT_TYPES;
        $alike = self::alike($record->percent, $types, $group, $method);
        if ($alike !== null) {
            $this->links->add($run->import, Links::CASHBACK, $record->key, $alike);
            $run->linked(self::KIND);

            return;
        }
        try {
            // The rule and its link together.
            $this->db->transaction(function () use ($run, $record, $types, $group, $method): void {
                $rule = $this->rules->create(['percent' => $record->percent, 'order_types' => $types, 'customer_group_id' => $group, 'payment_method_id' => $method, 'enabled' => false]);
                $this->links->add($run->import, Links::CASHBACK, $record->key, $rule->id);
            });
        } catch (ValidationException $e) {
            $run->skipped(self::KIND, $record->key, ProblemReason::Refused, sprintf('%s٪: %s', $record->percent, Run::words($e)));

            return;
        }
        $run->created(self::KIND);
    }

    /**
     * The shop's rule alike in its percent, kinds of order, group and method, switched on or not; null for none.
     *
     * @param list<string> $types
     */
    private static function alike(string $percent, array $types, ?int $group, ?int $method): ?int
    {
        sort($types);
        foreach (CashbackRule::query()->where('customer_group_id', $group)->where('payment_method_id', $method)->get() as $rule) {
            $theirs = $rule->types();
            sort($theirs);
            if ((string) $rule->percent === $percent && $theirs === $types) {
                return $rule->id;
            }
        }

        return null;
    }
}
