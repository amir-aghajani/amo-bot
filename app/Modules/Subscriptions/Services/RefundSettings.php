<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Forms\Fields\Choice;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Form;
use App\Modules\Settings\DeclaresSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Enums\RefundBasis;

/**
 * «بازگشت وجه» (the `refunds` group, each shop its own): how support's delete of a service works out what to give back
 * to the customer's wallet — the share of what was paid for its current period that is left (RefundBasis: the less of
 * the traffic and the time left by default, or one of them alone), less a fee of so many percent (0 by default).
 * Support sees the amount before the delete and may give back less, or nothing.
 */
final class RefundSettings implements DeclaresSettings
{
    /** The highest fee, percent. */
    public const FEE_MAX = 100;

    private readonly Choice $basis;
    private readonly Number $fee;

    public function __construct(private readonly Settings $settings)
    {
        // The panel and the bot word the two fields themselves (wallet-section.tsx, RefundsCard): no FieldSpec here.
        $this->basis = new Choice(
            'refund_basis',
            'refunds.basis',
            RefundBasis::Both->value,
            array_map(static fn(RefundBasis $basis): string => $basis->value, RefundBasis::cases()),
            'مبنای بازگشت وجه یکی از «کمتر حجم و زمان باقی‌مانده»، «فقط زمان باقی‌مانده» یا «فقط حجم باقی‌مانده» است.',
        );
        $this->fee = new Number('refund_fee_percent', 'refunds.fee_percent', 0, 'کسر کارمزد', 0, self::FEE_MAX, 'درصد');
    }

    public function groups(): array
    {
        return [new Form('refunds', [$this->basis, $this->fee])];
    }

    /** What of the service is left to give back: the traffic, the time, or the less of the two. */
    public function basis(): RefundBasis
    {
        return RefundBasis::from($this->settings->read($this->basis));
    }

    /** The percent of the refundable amount kept as a fee, 0 to 100. */
    public function feePercent(): int
    {
        return $this->settings->read($this->fee);
    }
}
