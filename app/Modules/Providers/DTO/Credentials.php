<?php

declare(strict_types=1);

namespace App\Modules\Providers\DTO;

/**
 * The username and password a customer signs in with on a panel that hands them over (Capabilities::$credentials: an
 * SSH or OpenVPN account, an app login) — as the panel gave them, or as the shop made them; null where unknown.
 */
final readonly class Credentials
{
    public function __construct(
        public ?string $username,
        #[\SensitiveParameter]
        public ?string $password,
    ) {}

    /** Whether there is anything to hand over. */
    public function isEmpty(): bool
    {
        return ($this->username ?? '') === '' && ($this->password ?? '') === '';
    }
}
