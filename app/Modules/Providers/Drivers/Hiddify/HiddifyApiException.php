<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

use App\Modules\Providers\Exceptions\PanelApiException;

/**
 * Hiddify answered and refused the call: `panelMessage` is its `msg` (or `message`) — a limit of the key's admin, a
 * field its validation refused, a user of another admin —; the message names the call, for the log, a user's UUID in
 * its path masked. Its own errors (a 5xx) carry no words of the panel's beyond a short sentence of its own: Hiddify
 * answers an exception with its whole text, which may quote the statement and values it failed on.
 *
 * A UUID already taken (a clash) — Hiddify's «The user exists», or the database's duplicate key on a 13.x panel that
 * keeps a deleted user's — made nothing. A 5xx on any other write may have come after the write was done
 * (mayHaveBeenDone()). An address whose path is not the admin's, a User-Agent refused, a child node (its users are
 * the parent panel's), a panel too old: every call fails so (unavailable()). A name a user has already is refused by
 * the shop itself, before anything is sent (nameTaken()): Hiddify would take it.
 */
final class HiddifyApiException extends PanelApiException
{
    /** What to do about a panel before 10.50, which the shop cannot drive. */
    private const HINT_VERSION = "فروشگاه با \u{2068}Hiddify Manager\u{2069} نسخه 10.50 و بالاتر کار می‌کند؛ پنل را به‌روز کنید.";

    /** The conflict's status, which the shop reads as a name taken (ProvisioningService::named()): the next is tried. */
    private const CONFLICT = 409;

    /** Whether the call was a write: anything but a GET. */
    private readonly bool $write;

    public function __construct(
        string $method,
        string $path,
        int $httpStatus,
        string $panelMessage,
        string $hint = '',
        /** The UUID sent is another user's already: nothing was made. */
        private readonly bool $clash = false,
        /** Every call fails so: the server is left alone a while. */
        private readonly bool $broken = false,
    ) {
        parent::__construct(self::callFailed('Hiddify', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint);
        $this->write = $method !== 'GET';
    }

    /** A panel older than the shop drives, by the version it reports. */
    public static function tooOld(string $path, string $version): self
    {
        return new self('GET', $path, 200, "Hiddify Manager {$version} is older than 10.50", self::HINT_VERSION, broken: true);
    }

    /**
     * A create (POST `$path`) refused before it is sent: a user of the key's admin has the name already. Hiddify takes
     * any number of users by one name, and the shop finds its client by its name: one made beside another would be
     * found as the other, or the other as it.
     */
    public static function nameTaken(string $path): self
    {
        return new self('POST', $path, self::CONFLICT, 'a user by this name is on the panel already');
    }

    public function unavailable(): bool
    {
        return $this->broken;
    }

    /** A 403 is another admin's user; one of the calls that all fail so is not. */
    public function hidesAnothersClient(): bool
    {
        return parent::hidesAnothersClient() && !$this->broken;
    }

    /**
     * A 5xx on a write may be Hiddify's error after its database took the write: asked about before it is done again. A
     * duplicate key was the database refusing it.
     */
    public function mayHaveBeenDone(): bool
    {
        return !$this->sentNoWrite() && (parent::mayHaveBeenDone() || ($this->write && $this->httpStatus >= 500 && !$this->clash));
    }
}
