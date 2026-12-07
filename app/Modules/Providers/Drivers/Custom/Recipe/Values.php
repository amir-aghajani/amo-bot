<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * How the recipe's panel is told what has no word of its own (the recipe's `values`): a quota of none, a term without
 * end, and the words `{{status}}` becomes for a client switched on and off.
 */
final readonly class Values
{
    private const WHERE = 'مقدارها';

    public function __construct(
        public Absent $unlimitedTraffic = Absent::Zero,
        public Absent $neverExpires = Absent::Zero,
        public string $on = 'active',
        public string $off = 'disabled',
    ) {}

    public static function read(mixed $raw, Problems $problems): self
    {
        $raw = $problems->object($raw, self::WHERE, ['unlimited_traffic', 'never_expires', 'on', 'off']);
        if ($raw === null) {
            return new self();
        }
        $traffic = $problems->choice($raw['unlimited_traffic'] ?? null, self::WHERE . ' › حجم نامحدود فرستاده شود به شکل', Absent::values());
        $never = $problems->choice($raw['never_expires'] ?? null, self::WHERE . ' › بدون تاریخ پایان فرستاده شود به شکل', Absent::values());
        $on = $problems->text($raw['on'] ?? null, self::WHERE . ' › وضعیت روشن', max: 100);
        $off = $problems->text($raw['off'] ?? null, self::WHERE . ' › وضعیت خاموش', max: 100);
        if ($on !== null && $on === $off) {
            $problems->add(self::WHERE, 'وضعیت روشن و خاموش نباید یکی باشند.');
        }

        return new self(
            $traffic !== null ? Absent::from($traffic) : Absent::Zero,
            $never !== null ? Absent::from($never) : Absent::Zero,
            $on ?? 'active',
            $off ?? 'disabled',
        );
    }

    /** @return array{unlimited_traffic: string, never_expires: string, on: string, off: string} */
    public function toArray(): array
    {
        return ['unlimited_traffic' => $this->unlimitedTraffic->value, 'never_expires' => $this->neverExpires->value, 'on' => $this->on, 'off' => $this->off];
    }
}
