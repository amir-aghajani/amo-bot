<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * Some of the other bot's settings the shop has a home for, all of one group of the shop's own settings (the group its
 * bot settings screen saves them by): each written only while the shop has never set it, through the group's own form,
 * so the shop's checks hold. What moves money or gives access comes switched off — such a switch is never among them.
 */
final class ImportedSettings
{
    public function __construct(
        /** What the report calls them when writing fails: «reminders», «phone». */
        public readonly string $key,
        /** The shop's settings group they belong to, as its screen saves it («reminders», «general»). */
        public readonly string $group,
        /** @var array<string, mixed> By the shop's setting key, each as its group's form takes it. */
        public readonly array $values = [],
        /** @var array<string, string> By the shop's setting key: the other bot's setting it comes from, as the report names it. */
        public readonly array $sources = [],
        /**
         * By the shop's setting key: the other bot's panels (by key) whose servers it is set to — the servers they map to
         * as the import writes it; a panel that came to none is left out.
         *
         * @var array<string, list<string>>
         */
        public readonly array $servers = [],
        /**
         * The shop's switch of the feature they belong to: while the owner has it on, the feature is theirs and runs as
         * they set it, so none of them is written.
         */
        public readonly ?string $guard = null,
    ) {}

    /**
     * Every shop's setting key it would write.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_values(array_unique([...array_map(strval(...), array_keys($this->values)), ...array_map(strval(...), array_keys($this->servers))]));
    }
}
