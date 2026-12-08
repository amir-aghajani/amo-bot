<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\DTO\ClientInfo;

/**
 * A user as the recipe read it from an answer: the contract's client, its id on the panel (what `{{id}}` stands for;
 * null when the recipe maps none), its config links when the recipe maps them (null otherwise), what was read, for a
 * test run to show (CustomPanelStep's `read`), and its second id (what `{{second_id}}` stands for: a package panel's
 * current plan; null when the recipe maps none or the answer has none).
 */
final readonly class UserReading
{
    /**
     * @param list<string>|null $configs
     * @param array<string, mixed> $read
     */
    public function __construct(
        public ClientInfo $client,
        public mixed $id,
        public ?array $configs,
        public array $read,
        public mixed $secondId = null,
    ) {}
}
