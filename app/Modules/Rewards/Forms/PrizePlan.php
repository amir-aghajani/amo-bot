<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Forms;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\FieldType;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Support\Input;

/**
 * A plan of the current shop given as a prize (switched on or not: a prize is no sale), kept by its id, held to
 * refusal() — the one rule of every plan given free: a gift code's, a wheel slice's and a purchase gift's too. Required,
 * or — with `$neededWhen` — optional (blank or 0 is none) and asked for only while that number is above 0. A plan deleted
 * since reads back as kept; whoever gives the prize then finds it gone (Reward::of()).
 *
 * @extends Field<int|null>
 */
final class PrizePlan extends Field
{
    public const PICK = 'پلن جایزه را انتخاب کنید.';
    public const NOT_A_PLAN = 'این پلن در فروشگاه نیست.';
    public const HIDDEN = 'این پلن از فروش پنهان شده است؛ پلن دیگری را انتخاب کنید.';

    public function __construct(string $name, string $key, ?FieldSpec $spec = null, private readonly ?Number $neededWhen = null)
    {
        parent::__construct($name, $key, null, $spec);
    }

    /**
     * Why a service of the plan cannot be given free: it is none of the current shop's, its service runs on nothing but
     * its customer's wallet (a usage plan), or the owner keeps it from the agent's shop (Plan::$hidden_by_owner) — but one
     * picked before it was hidden (`$kept`) stands, so the rest of its form is still saved; null when it can.
     */
    public static function refusal(int $planId, ?int $kept = null): ?string
    {
        // BelongsToBot: another shop's plan is no plan of this one.
        $plan = Plan::query()->find($planId);

        return match (true) {
            $plan === null => self::NOT_A_PLAN,
            $plan->isUsage() => MeteredGates::PRIZE_PLAN,
            $plan->hidden_by_owner && $planId !== $kept => self::HIDDEN,
            default => null,
        };
    }

    public function type(): FieldType
    {
        return FieldType::Number;
    }

    public function required(): bool
    {
        return $this->neededWhen === null;
    }

    public function read(array $input, mixed $kept): ?int
    {
        $value = $input[$this->name] ?? null;
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return $this->required() ? throw new FieldRefused(self::PICK) : null;
        }

        $id = Input::integerOf($value);
        $refusal = $id === null ? self::NOT_A_PLAN : self::refusal($id, $this->cast($kept));

        return $refusal === null ? $id : throw new FieldRefused($refusal);
    }

    public function cast(mixed $kept): ?int
    {
        $id = Input::integerOf($kept);

        return $id !== null && $id > 0 ? $id : null;
    }

    public function conflict(array $values): ?string
    {
        if ($this->neededWhen === null) {
            return null;
        }
        $needed = $values[$this->neededWhen->name] ?? 0;

        return is_int($needed) && $needed > 0 && ($values[$this->name] ?? null) === null ? self::PICK : null;
    }
}
