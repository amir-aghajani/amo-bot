<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Drivers\Custom\Recipe\BalanceMap;
use App\Modules\Providers\Drivers\Custom\Recipe\PackagesMap;
use App\Modules\Providers\Drivers\Custom\Recipe\UserMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Value;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PackageTerms;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\Raw;

/**
 * A user read from a «پنل سفارشی» panel's answer by the recipe's `user` paths and units: traffic in bytes, kb, mb or
 * gb (binary); a deadline in unix seconds or milliseconds, ISO 8601 or days left (0, null or "" is never); a number too
 * large for its column (a panel's "no limit" written so) as no limit, never one that overflows; a term waiting
 * for the first connection while there is no deadline; ended now when `ended` says so (a deadline gone by kept as it
 * is); switched on when its value is one of `enabled.on`; its link made absolute (after the recipe's prefix, else the
 * panel's origin) and then put after the server's own links' address when it has one; its config links cleaned
 * (ConfigLinks); online when seen within ONLINE_SECONDS; its username and password where `credentials` says (the
 * shop's name for a username without a path). A package panel's package is read the same way (package()).
 */
final class Reader
{
    /** How recently a panel must have seen a user to count it online. */
    private const ONLINE_SECONDS = 120;

    private const UNITS = ['bytes' => 1, 'kb' => 1024, 'mb' => 1024 ** 2, 'gb' => 1024 ** 3];

    private const DAY = 86400;

    /** The most bytes taken as a number (2^62): far past any quota, safely below PHP_INT_MAX (a larger one is "no limit"). */
    private const MOST_BYTES = 4_611_686_018_427_387_904;

    /** The latest moment taken as a deadline (9999-12-31T23:59:59Z): one past it is "never". */
    private const LATEST = 253_402_300_799;

    /** The largest device limit taken (the columns keep 32 bits): a larger one is "no limit". */
    private const MOST_DEVICES = 0x7FFFFFFF;

    /** The longest package price kept (its column's). */
    private const PRICE_MOST = 64;

    /** The longest credit kept of a balance read (the server's `panel_balance`). */
    private const AVAILABLE_MOST = 64;

    /**
     * The user `$item` (an object of an answer) is.
     *
     * @param array<mixed> $item
     */
    public static function user(UserMap $map, array $item, PanelConnection $connection): UserReading
    {
        $name = self::scalar($item, $map->name);
        $used = $map->used !== null ? self::traffic($item, $map->used) : null;
        $upload = $map->upload !== null ? self::traffic($item, $map->upload) : 0;
        $download = $map->download !== null ? self::traffic($item, $map->download) : 0;
        $limit = self::traffic($item, $map->limit);
        $deadline = self::deadline($item, $map->expire);
        $ended = $map->ended?->holds($item);
        $onHold = $deadline === null && $map->onHold !== null ? self::term($item, $map->onHold) : 0;
        $expiry = match (true) {
            // Ended now — or when its deadline says, one already gone by.
            $ended === true => Expiry::at($deadline !== null && $deadline->getTimestamp() <= now()->getTimestamp() ? $deadline : new \DateTimeImmutable('@' . now()->getTimestamp())),
            $deadline !== null => Expiry::at($deadline),
            $onHold > 0 => Expiry::afterFirstUse($onHold),
            default => Expiry::never(),
        };
        [$found, $switch] = Paths::get($item, $map->enabledPath);
        $enabled = $found && array_filter($map->enabledOn, static fn(mixed $on): bool => Paths::same($switch, $on)) !== [];
        $link = $map->linkPath !== null ? self::link(self::scalar($item, $map->linkPath), $map->linkPrefix, $connection) : null;
        $configs = $map->configsPath !== null ? self::configs(Paths::get($item, $map->configsPath)[1]) : null;
        [$online, $seen] = $map->online !== null ? self::presence($item, $map->online) : [null, null];
        $devices = $map->ipLimit !== null ? self::number($item, $map->ipLimit->path) : null;
        $ipLimit = $devices === null ? null : ($devices > 0 && $devices <= self::MOST_DEVICES ? (int) $devices : 0);
        $id = $map->id !== null ? Paths::get($item, $map->id)[1] : null;
        $id = is_scalar($id) ? $id : null;
        $secondId = $map->secondId !== null ? Paths::get($item, $map->secondId)[1] : null;
        $secondId = is_scalar($secondId) ? $secondId : null;
        $credentials = $map->credentials === null ? null : new Credentials(
            $map->credentials->username !== null ? self::text($item, $map->credentials->username) : ($name !== '' ? $name : null),
            $map->credentials->password !== null ? self::text($item, $map->credentials->password) : null,
        );

        $client = new ClientInfo(
            name: $name,
            enabled: $enabled,
            uploadBytes: $used !== null ? 0 : $upload,
            downloadBytes: $used ?? $download,
            totalBytes: $limit,
            expiry: $expiry,
            subscriptionUrl: $link,
            online: $online,
            lastOnlineAt: $seen,
            ipLimit: $ipLimit,
            credentials: $credentials,
        );

        return new UserReading($client, $id, $configs, array_filter([
            'name' => $name,
            'id' => $id,
            'second_id' => $secondId,
            'used' => $used,
            'upload' => $map->upload !== null ? $upload : null,
            'download' => $map->download !== null ? $download : null,
            'limit' => $limit,
            'expire' => $expiry->deadline()?->format(\DateTimeInterface::ATOM),
            'on_hold' => $map->onHold !== null ? $onHold : null,
            'ended' => $ended,
            'enabled' => $enabled,
            'link' => $link,
            'configs' => $configs,
            'online' => $online,
            'last_online' => $seen?->format(\DateTimeInterface::ATOM),
            'ip_limit' => $ipLimit,
            'username' => $credentials?->username,
            'password' => $credentials?->password,
        ], static fn(mixed $value): bool => $value !== null) + ['expire' => null], $secondId);
    }

    /**
     * The shop's account on the panel as the «اعتبار پنل» answer `$json` (decoded) says it by `$map`: what is left to
     * spend, as the panel writes it (null for none or a blank; cut to AVAILABLE_MOST), and whether it is blocked from
     * selling.
     *
     * @return array{available: string|null, blocked: bool}
     */
    public static function balance(BalanceMap $map, mixed $json): array
    {
        $available = null;
        if ($map->available !== null) {
            [, $value] = Paths::get($json, $map->available);
            $text = is_scalar($value) ? trim(Vars::spelled($value)) : '';
            $available = $text !== '' ? mb_substr($text, 0, self::AVAILABLE_MOST) : null;
        }

        return ['available' => $available, 'blocked' => $map->blocked?->holds($json) ?? false];
    }

    /**
     * The package `$item` (an object of the «خواندن پکیج‌ها» answer) is, as an inbound of a package panel — its key the
     * key, its title the remark —; null for one without a key. Its traffic is no limit when 0, absent, too large or one
     * of `unlimited`'s words; its days and devices whole (0 for none), its price as the panel writes it.
     *
     * @param array<mixed> $item
     */
    public static function package(PackagesMap $map, array $item): ?InboundInfo
    {
        $key = self::scalar($item, $map->key);
        if ($key === '') {
            return null;
        }
        [, $traffic] = Paths::get($item, $map->traffic->path);
        $unlimited = is_string($traffic) && array_filter($map->unlimited, static fn(string $word): bool => strcasecmp(trim($traffic), $word) === 0) !== [];
        $days = self::number($item, $map->days);
        $devices = $map->devices !== null ? self::number($item, $map->devices) : 0.0;
        $price = $map->price !== null ? self::text($item, $map->price) : null;

        return new InboundInfo(
            key: $key,
            tag: $key,
            remark: self::scalar($item, $map->title),
            enabled: true,
            package: new PackageTerms(
                title: self::scalar($item, $map->title),
                totalBytes: $unlimited ? 0 : self::traffic($item, $map->traffic),
                days: $days >= 1 && $days * self::DAY <= self::LATEST ? (int) round($days) : 0,
                ipLimit: $devices >= 1 && $devices <= self::MOST_DEVICES ? (int) round($devices) : 0,
                price: $price === null ? null : mb_substr($price, 0, self::PRICE_MOST),
            ),
        );
    }

    /**
     * The items of `$list` named `$name` (at `$path`): as it is written, or with none so, in any case.
     *
     * @param array<mixed> $list
     * @return list<array<mixed>>
     */
    public static function named(array $list, string $path, string $name): array
    {
        $exact = $loose = [];
        foreach ($list as $item) {
            $value = is_array($item) ? Paths::get($item, $path)[1] : null;
            if (!is_array($item) || !is_scalar($value) || strcasecmp((string) $value, $name) !== 0) {
                continue;
            }
            $loose[] = $item;
            if ((string) $value === $name) {
                $exact[] = $item;
            }
        }

        return $exact !== [] ? $exact : $loose;
    }

    /**
     * A count a panel wrote (a list's total): a whole number, 0 for one below it; one too large for an integer is
     * PHP_INT_MAX — more than any list gives —, never one that overflows. Null for no number.
     */
    public static function count(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }
        $count = (float) $value;

        return match (true) {
            !($count > 0) => 0,
            // A float below 2^63 (what PHP_INT_MAX reads as) is an integer that fits.
            $count >= (float) PHP_INT_MAX => PHP_INT_MAX,
            default => (int) $count,
        };
    }

    /**
     * Config links as a panel gives them: a list of links, or one text of lines (or base64 of them).
     *
     * @return list<string>
     */
    public static function configs(mixed $value): array
    {
        return match (true) {
            is_array($value) => ConfigLinks::clean($value),
            is_string($value) => ConfigLinks::fromBody($value),
            default => [],
        };
    }

    /** @param array<mixed> $item */
    private static function scalar(array $item, string $path): string
    {
        [, $value] = Paths::get($item, $path);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * A value as text — true/false spelled, a number without trailing zeros —; null for none, a blank or one that is no
     * scalar.
     *
     * @param array<mixed> $item
     */
    private static function text(array $item, string $path): ?string
    {
        [, $value] = Paths::get($item, $path);
        $text = is_scalar($value) ? trim(Vars::spelled($value)) : '';

        return $text !== '' ? $text : null;
    }

    /** @param array<mixed> $item */
    private static function number(array $item, string $path): float
    {
        [, $value] = Paths::get($item, $path);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * Traffic in bytes; anything but a positive number is 0 (a quota of none), and so is one past MOST_BYTES — a panel's
     * "no limit" written as a huge number, which no integer column could keep.
     *
     * @param array<mixed> $item
     */
    private static function traffic(array $item, Value $value): int
    {
        $amount = self::number($item, $value->path) * (self::UNITS[$value->unit ?? 'bytes'] ?? 1);

        return $amount > 0 && $amount < self::MOST_BYTES ? (int) round($amount) : 0;
    }

    /**
     * The deadline; null for never (0, null, "", a moment at or before 1970 or past the year 9999, or none at all).
     *
     * @param array<mixed> $item
     */
    private static function deadline(array $item, Value $value): ?\DateTimeImmutable
    {
        [, $raw] = Paths::get($item, $value->path);
        if ($value->unit === 'iso') {
            $moment = Raw::moment($raw);

            return $moment !== null && $moment->getTimestamp() > 0 ? $moment : null;
        }
        if (!is_numeric($raw) || (float) $raw === 0.0) {
            return null;
        }
        $at = match ($value->unit) {
            'unix' => (float) $raw,
            'unix_ms' => floor((float) $raw / 1000),
            // Days left, from now: a negative count is a deadline gone by.
            default => now()->getTimestamp() + round((float) $raw * self::DAY),
        };

        return $at > 0 && $at <= self::LATEST ? new \DateTimeImmutable('@' . (int) $at) : null;
    }

    /**
     * A term waiting for the first connection, in seconds; 0 for none.
     *
     * @param array<mixed> $item
     */
    private static function term(array $item, Value $value): int
    {
        $seconds = self::number($item, $value->path) * ($value->unit === 'days' ? self::DAY : 1);

        return $seconds > 0 && $seconds <= self::LATEST ? (int) round($seconds) : 0;
    }

    /**
     * Whether the user is online, and when it was last seen.
     *
     * @param array<mixed> $item
     * @return array{bool|null, \DateTimeImmutable|null}
     */
    private static function presence(array $item, Value $value): array
    {
        [$found, $raw] = Paths::get($item, $value->path);
        if (!$found) {
            return [null, null];
        }
        if ($value->unit === 'bool') {
            return [Raw::bool(['v' => $raw], 'v'), null];
        }
        // A number at or before 1970 or past the year 9999 is none: no moment, and no integer to cast to.
        $number = is_numeric($raw) ? (float) $raw / ($value->unit === 'unix_ms' ? 1000 : 1) : null;
        $seen = match (true) {
            $value->unit === 'iso' => Raw::moment($raw),
            $number === null || $number <= 0 || $number > self::LATEST => null,
            default => Raw::seconds((int) $number),
        };
        if ($seen !== null && $seen->getTimestamp() <= 0) {
            $seen = null;
        }

        return [$seen !== null && $seen->getTimestamp() >= now()->getTimestamp() - self::ONLINE_SECONDS, $seen];
    }

    /**
     * The link a customer gets: absolute — a relative one after the recipe's prefix, else the panel's origin (one that
     * starts with `//` too: a panel's empty address joined to a path, never another host to send the customer to) —, then
     * after the server's own links' address when it has one (PanelConnection::subscriptionLink()).
     */
    private static function link(string $link, ?string $prefix, PanelConnection $connection): ?string
    {
        if ($link === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $link) !== 1) {
            $link = ($prefix ?? $connection->origin()) . '/' . ltrim($link, '/');
        }

        return $connection->subscriptionLink($link);
    }
}
