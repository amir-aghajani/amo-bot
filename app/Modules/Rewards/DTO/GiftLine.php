<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Telegram\Messages;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;

/**
 * One gift of an offer worked out for one order: a percent already the days, traffic or Toman it comes to. What a checkout
 * shows, an order keeps (Models\OrderGift, or a lucky box's `options`) and a delivery gives are all this.
 */
final readonly class GiftLine
{
    public function __construct(
        public GiftKind $kind,
        /** The offer's item it is; null once that item was deleted. */
        public ?int $itemId,
        /** Days, devices, Toman (wallet), or a code's percent or Toman (`percent`); null for traffic and a service. */
        public ?string $amount = null,
        /** Traffic's. */
        public ?int $bytes = null,
        /** A code's `amount` is a percent off, not Toman. */
        public bool $percent = false,
        /** A percent code takes at most this much Toman off; null: no limit. */
        public ?string $maxAmount = null,
        /** A free service's plan, by its name as it was. */
        public ?int $planId = null,
        public ?string $planName = null,
        /** How many days a code is good for, from when it is given. */
        public ?int $codeDays = null,
        /** The code is for a friend of the buyer's (their first purchase), not for the buyer. */
        public bool $codeForFriend = false,
        /** Its weight in a lucky box's draw. */
        public int $weight = 1,
        /** What it costs the shop in Toman where that is known: wallet credit's amount, a free service's price. */
        public ?string $worth = null,
    ) {}

    /** The whole number of days or devices it gives (0 for any other kind). */
    public function count(): int
    {
        return $this->kind === GiftKind::Days || $this->kind === GiftKind::Devices ? (int) $this->amount : 0;
    }

    /** Its amount as the APIs answer it: Toman in full, a count or a percent as the whole number it is; null for none. */
    public function apiAmount(): ?string
    {
        if ($this->amount === null) {
            return null;
        }
        $toman = $this->kind === GiftKind::Wallet || ($this->kind === GiftKind::Code && !$this->percent);

        return $toman ? Money::normalize($this->amount) : (string) (int) $this->amount;
    }

    /** Its traffic in GB, to a hundredth; null for any other kind. */
    public function gb(): ?float
    {
        return $this->bytes === null ? null : round($this->bytes / Traffic::GIGABYTE, 2);
    }

    /**
     * What it gives, worded for the customer: «۵ روز زمان اضافه», «۱۰ گیگابایت حجم اضافه», «۱ کاربر اضافه»,
     * «۲۰٬۰۰۰ تومان شارژ کیف پول», «سرویس رایگان «یک‌ماهه»», «کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید
     * بعدی» — Toman in `$style`, the place's price style a customer reads it in; full Toman without one (what is kept,
     * logged or shown to admins).
     */
    public function words(?PriceStyle $style = null): string
    {
        $style ??= PriceStyle::canonical();

        return match ($this->kind) {
            GiftKind::Days => Persian::number($this->count()) . ' روز زمان اضافه',
            GiftKind::Traffic => Messages::bytes((int) $this->bytes) . ' حجم اضافه',
            GiftKind::Devices => Persian::number($this->count()) . ' کاربر اضافه',
            GiftKind::Wallet => $style->format($this->amount ?? '0') . ' شارژ کیف پول',
            GiftKind::Service => 'سرویس رایگان «' . ($this->planName ?? '') . '»',
            GiftKind::Code => 'کد ' . ($this->percent ? Persian::percent((int) $this->amount) : $style->format($this->amount ?? '0')) . ' تخفیف'
                . ($this->percent && $this->maxAmount !== null ? ' تا سقف ' . $style->format($this->maxAmount) : '')
                . ($this->codeForFriend ? ' برای خرید اول یک دوست' : ' برای خرید یا تمدید بعدی'),
        };
    }

    /** words() before it is given, where a customer weighs it: a code with how long it will be good for. */
    public function offered(?PriceStyle $style = null): string
    {
        return $this->words($style) . self::goodFor($this->codeDays);
    }

    /** How long a code of `$days` days is good for, after its words; '' for no code. */
    public static function goodFor(?int $days): string
    {
        return $days === null ? '' : ' با ' . Persian::number($days) . ' روز مهلت';
    }

    /**
     * As an order keeps it: an OrderGift's columns, or an entry of a lucky box's `options` (with its `weight`).
     *
     * @return array{kind: string, gift_item_id: int|null, amount: string|null, bytes: int|null, percent: bool, max_amount: string|null, plan_id: int|null, plan_name: string|null, code_days: int|null, code_for_friend: bool, worth: string|null}
     */
    public function columns(): array
    {
        return [
            'kind' => $this->kind->value,
            'gift_item_id' => $this->itemId,
            'amount' => $this->amount,
            'bytes' => $this->bytes,
            'percent' => $this->percent,
            'max_amount' => $this->maxAmount,
            'plan_id' => $this->planId,
            'plan_name' => $this->planName,
            'code_days' => $this->codeDays,
            'code_for_friend' => $this->codeForFriend,
            'worth' => $this->worth,
        ];
    }

    /**
     * A line from what columns() kept (an entry of `options`: with its weight).
     *
     * @param array<string, mixed> $kept
     */
    public static function of(array $kept): self
    {
        $text = static fn(string $key): ?string => isset($kept[$key]) ? (string) $kept[$key] : null;
        $whole = static fn(string $key): ?int => isset($kept[$key]) ? (int) $kept[$key] : null;

        return new self(
            GiftKind::from((string) $kept['kind']),
            $whole('gift_item_id'),
            $text('amount'),
            $whole('bytes'),
            (bool) ($kept['percent'] ?? false),
            $text('max_amount'),
            $whole('plan_id'),
            $text('plan_name'),
            $whole('code_days'),
            (bool) ($kept['code_for_friend'] ?? false),
            max(1, $whole('weight') ?? 1),
            $text('worth'),
        );
    }
}
