<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

/** A gift under way or not known to be given, as Services\KeptGifts keeps it. */
final readonly class KeptGift
{
    /**
     * @param int $row The row it is kept in
     * @param int $shop The shop of the service
     * @param int $service The service it goes to; 0 for a prize that goes to none (Toman, a plan), and for a free test's
     *                     client, whose service is not recorded yet
     * @param string $kind GiftFor's, KeptGifts::TEST or KeptGifts::PERIOD
     * @param int $id The spin's, the winner's, the grant part's or the test's
     * @param bool $unsure Whether nobody can say if the panel took it
     * @param array<string, mixed> $values What it is of (GiftFor::$besides); once it is being sent, the change as an order
     *                                     keeps one (ProvisioningService::sending()) or `package`; then `landed` (found on
     *                                     the panel and recorded) or `passed` (not found, another change sent since).
     *                                     A plan's prize: `order`, its free service's, once opened. A test's: its client (KeptClient::toArray())
     */
    public function __construct(
        public int $row,
        public int $shop,
        public int $service,
        public string $kind,
        public int $id,
        public bool $unsure,
        public array $values,
    ) {}

    public function is(string $what): bool
    {
        return (bool) ($this->values[$what] ?? false);
    }

    /** Whether its panel was asked for it, or was about to be. */
    public function sent(): bool
    {
        return isset($this->values['terms']) || $this->is('package');
    }

    public function number(string $what): int
    {
        return is_numeric($this->values[$what] ?? null) ? (int) $this->values[$what] : 0;
    }

    public function text(string $what): string
    {
        return is_string($this->values[$what] ?? null) ? $this->values[$what] : '';
    }
}
