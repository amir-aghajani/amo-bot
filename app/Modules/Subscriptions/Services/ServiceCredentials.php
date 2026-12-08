<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Providers\DTO\Credentials;
use App\Modules\Subscriptions\Models\Subscription;

/**
 * The one place a service's username and password («نام کاربری و رمز») are kept on its row (`subscriptions.credentials`,
 * encrypted: Subscription::credentials()), as its panel was last read (ClientInfo::$credentials) — where configs are kept
 * (ProvisioningService). On a server delivering them (Delivery::credentials()) they are what the customer signs in with:
 * an account panel's, or a secret the shop made and sent with the client (CustomProvider hands it back in the read).
 * Never logged.
 */
final class ServiceCredentials
{
    /**
     * The longest part kept, in characters: a username or password longer than this is no login a customer types — a
     * recipe that reads another field as one —, and left out, so the encrypted row always fits its TEXT column (64 KB on
     * MySQL and MariaDB) and a sync never fails on it.
     */
    public const PART_MOST = 512;

    /**
     * Keep `$read` on the service as it was last read: a part it does not know (null or blank — a panel that never shows
     * a password —, or longer than any login, PART_MOST) keeps the one kept; a read of none (a connector that gives none,
     * a client gone) leaves what is kept, so a gone service keeps what it had. Written quietly by the row's key, at once —
     * a change's own write is a plain UPDATE (Lease::write()) that would leave it behind — and only when it changes: each
     * encryption is a new ciphertext. A row not made yet only gets the attribute, which its own save writes.
     */
    public static function keep(Subscription $subscription, ?Credentials $read): void
    {
        if ($read === null) {
            return;
        }
        $kept = $subscription->credentials;
        $now = new Credentials(self::known($read->username) ?? $kept?->username, self::known($read->password) ?? $kept?->password);
        if ($now->isEmpty() || ($now->username === $kept?->username && $now->password === $kept?->password)) {
            return;
        }

        $subscription->credentials = $now;
        if (!$subscription->exists) {
            return;
        }
        $subscription->newModelQuery()->whereKey($subscription->getKey())->toBase()->update(['credentials' => $subscription->getAttributes()['credentials']]);
        $subscription->syncOriginalAttribute('credentials');
    }

    /** A part as read, null when it says nothing or is longer than any login (PART_MOST). */
    private static function known(?string $part): ?string
    {
        return $part === null || $part === '' || mb_strlen($part) > self::PART_MOST ? null : $part;
    }
}
