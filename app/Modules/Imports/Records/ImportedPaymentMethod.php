<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A way of paying the other bot offered: an online gateway's keys, made as one of the shop's own methods of that driver
 * — always switched off, for the owner to check —, or the card-to-card method's own settings (driver `manual`), which
 * configure the method the cards stage made. A gateway its driver's form would refuse for a value the other bot never
 * kept (a dollar rate, say) is never one: the survey counts it among what stays behind.
 */
final class ImportedPaymentMethod
{
    /** The key of the card-to-card settings, every migrator's: what a card rule or cashback names the card method by. */
    public const CARDS = 'card';

    public function __construct(
        /** The other bot's own name for it (`zarinpal`, `iranpay4`, `card`), the same every run: what a rule or a cashback names it by. */
        public readonly string $key,
        /** The shop's driver (GatewayDriver::key()). */
        public readonly string $driver,
        /**
         * @var array<string, string> The driver's form values the other bot kept, by field — secrets in the clear (the
         *                            staged copy keeps them encrypted); the form's own defaults fill the rest
         */
        public readonly array $config = [],
        /** Whole Toman, or null for no bound. */
        public readonly ?string $minAmount = null,
        public readonly ?string $maxAmount = null,
        /** What customers see it as; null: the driver's own name. */
        public readonly ?string $label = null,
    ) {}
}
