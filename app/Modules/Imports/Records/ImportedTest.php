<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/** One free test a customer took in the other bot, as it kept it (ImportedTestUse::$tests). */
final class ImportedTest
{
    public function __construct(
        /** When it was taken; null when the other bot kept no day. */
        public readonly ?\DateTimeImmutable $takenAt = null,
        /** The panel it was made on (ImportedPanel::$key); null for none known. */
        public readonly ?string $panelKey = null,
        /** The service it is, while it lives (ImportedService::$key); null for one gone. */
        public readonly ?string $serviceKey = null,
        public readonly int $trafficBytes = 0,
        public readonly int $durationHours = 0,
        /** Its term counted from the first connection. */
        public readonly bool $onHold = false,
    ) {}
}
