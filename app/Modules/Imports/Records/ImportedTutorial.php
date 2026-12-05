<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A guide of the other bot's tutorials, under the device («دستگاه») it is shown in: made as a guide of «آموزش», switched
 * off for the owner to check first. Its words and install links come; a file it was sent with does not — a Telegram file
 * id is the other bot's alone, and the database never says which bot that was.
 */
final class ImportedTutorial
{
    public function __construct(
        public readonly string $key,
        /** What the device is known by in the other bot (a category's name, or a list of its own), however it is named here. */
        public readonly string $deviceKey,
        /** The device's name, as the shop's device of that name or a new one. */
        public readonly string $device,
        public readonly string $title,
        /** Its steps as Telegram HTML; null for none. */
        public readonly ?string $text = null,
        /** @var list<array{label: string, url: string}> Its install and download links, in order. */
        public readonly array $links = [],
    ) {}
}
