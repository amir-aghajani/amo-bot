<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

/**
 * One online way of paying a bot of MirzaBot's line offers, as its pay settings name it (Payments' catalogues): the
 * switch that turns it on, the settings its key and other values are kept under, its bounds and its cashback — and the
 * shop's driver it comes as, or none.
 */
final class Gateway
{
    /**
     * @param array<string, list<string>> $fields The driver's form fields the bot keeps, each with the settings that may
     *                                            hold it, the first one set winning; the first is its key, without which
     *                                            the bot never had it
     * @param list<string> $required The driver's fields its form cannot do without, beside the key: one the bot did not
     *                               keep leaves the gateway behind
     * @param (\Closure(): (array<string, string>|string))|null $more More of its form from the settings, or why it cannot come
     * @param array<string, string> $unkept Its settings the shop's method has nothing of, each in the owner's words: set
     *                                      above 0, it stays behind
     */
    public function __construct(
        /** The bot's own name for it, the same every run: its record's key. */
        public readonly string $slot,
        /** As the owner reads it, a Latin name set apart. */
        public readonly string $name,
        /** Its switch, and the value that turns it on. */
        public readonly string $switch,
        public readonly string $on,
        /** The shop's driver it comes as; null for none. */
        public readonly ?string $driver,
        public readonly array $fields = [],
        public readonly array $required = [],
        /** Its bounds' settings, `minbalance…` and `maxbalance…` after this. */
        public readonly ?string $bounds = null,
        /** The setting of its cashback percent. */
        public readonly ?string $cashback = null,
        public readonly ?\Closure $more = null,
        public readonly array $unkept = [],
        /** The setting of the fee it added to a payment, CubePay's alone; null while it added none. */
        public readonly ?string $fee = null,
    ) {}
}
