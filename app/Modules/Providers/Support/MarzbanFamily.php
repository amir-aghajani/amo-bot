<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;

/**
 * What Marzban and its descendants — PasarGuard, Rebecca, Zagros — share: a user's shape in their answers (`username`,
 * `status`, `on_hold_expire_duration` …) and what the shop makes of it. Where one of them words a thing its own way — its
 * deadline, Rebecca's term and note, Zagros's term that never waits — its connector does, and hands it in.
 * Marzneshin, a fork whose users are shaped otherwise, shares the rest: the note, a write's answer, a refusal's words.
 */
final class MarzbanFamily
{
    /** The longest note Marzban and PasarGuard keep, characters (PasarGuard refuses a longer one). */
    private const NOTE_MAX = 500;

    /**
     * What a subscription token of Marzban or PasarGuard looks like: base64url — a payload and its signature —, or a JWT
     * of three dotted parts.
     */
    private const TOKEN = '/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){0,2}\z/';

    /** The most parts of a link shown to the panel's subscription route at one try. */
    private const TOKENS_MAX = 3;

    /**
     * An answer as the user `$name` it must be about — their databases compare names whatever their case. One without it
     * (an empty body, something in front of the panel) is no user: read as one, it would be a client with no name, limit
     * or end, which the sync would write onto the service.
     *
     * @param array<mixed> $answer
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    public static function held(array $answer, string $name, string $hint = ''): array
    {
        return strcasecmp(Raw::string($answer, 'username'), $name) === 0
            ? $answer
            : throw new UnexpectedResponseException(200, 'an answer without the user asked for', hint: $hint);
    }

    /**
     * The user `$name` a write answered with (held()); an answer without it is a failure after the write.
     *
     * @param array<mixed> $answer
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    public static function written(array $answer, string $name, string $hint = ''): array
    {
        try {
            return self::held($answer, $name, $hint);
        } catch (UnexpectedResponseException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * A user just made, switched off (`$switchOff`) — these panels make a user active or on hold only. One the panel will
     * not switch off is taken back (`$delete`): nothing is left of it (ProviderException::beforeWrite()). One it will not
     * take back either is there switched on, a failure after the write.
     *
     * @param \Closure(): array<mixed> $switchOff
     * @param \Closure(): void $delete
     * @return array<mixed> The user as the panel has it then
     * @throws ProviderException
     */
    public static function switchedOff(\Closure $switchOff, \Closure $delete): array
    {
        try {
            return $switchOff();
        } catch (ProviderException $e) {
            try {
                $delete();
            } catch (ProviderException) {
                throw $e->afterWrite();
            }

            throw $e->beforeWrite();
        }
    }

    /**
     * The term of a client, as Marzban and PasarGuard word it: on hold with its duration, or active with a deadline —
     * `expire: 0` says "none" (null would mean "leave it"). One kept switched off is `disabled` with its term all the
     * same: a term still waiting keeps its duration, which switching it on puts back on hold.
     *
     * @return array<string, int|string>
     */
    public static function term(Expiry $expiry, bool $enabled = true): array
    {
        $pending = $expiry->pendingSeconds();

        return [
            'status' => match (true) {
                !$enabled => 'disabled',
                $pending !== null => 'on_hold',
                default => 'active',
            },
            'expire' => $expiry->deadline()?->getTimestamp() ?? 0,
        ] + ($pending !== null ? ['on_hold_expire_duration' => $pending] : []);
    }

    /**
     * The comment (which carries the Telegram id) as the user's note, cut to what Marzban and PasarGuard keep — their
     * users have no Telegram field; nothing to say leaves the panel's note alone.
     *
     * @return array{note?: string}
     */
    public static function note(ClientSpec $spec): array
    {
        $note = $spec->comment ?? ($spec->telegramId !== null ? (string) $spec->telegramId : null);

        return $note !== null ? ['note' => mb_substr($note, 0, self::NOTE_MAX)] : [];
    }

    /**
     * The term still waiting for the user's first connection, in seconds: on hold, or switched off before its clock
     * started (switched on, it goes back on hold); null otherwise. On an active, limited or expired user, or beside a
     * `$deadline`, a duration is a leftover, never a term: Marzban's and PasarGuard's APIs cannot clear one (their
     * validator reads 0 as "no change"), only the panel's own start of a term does. On a switched-off user without a
     * deadline it is read as waiting, as the panels read it: they cannot tell it from a leftover — not by `online_at`
     * either, since a term starts only at traffic since the user's last edit, and a user that connected before is put
     * back on hold when an ended service is renewed.
     *
     * @param array<string, mixed> $user
     */
    public static function waitingTerm(array $user, ?\DateTimeImmutable $deadline): ?int
    {
        $seconds = Raw::int($user, 'on_hold_expire_duration');
        $waits = $seconds > 0 && $deadline === null && in_array(Raw::string($user, 'status'), ['on_hold', 'disabled'], true);

        return $waits ? $seconds : null;
    }

    /**
     * The parts of a customer's link that can be a subscription token Marzban or PasarGuard signed — `$shortest`
     * characters at least: neither reads a shorter one —, TOKENS_MAX at most: each is a request to the panel.
     *
     * @return list<string>
     */
    public static function tokens(ClientLink $link, int $shortest): array
    {
        $tokens = array_filter($link->tokens, static fn(string $token): bool => strlen($token) >= $shortest && preg_match(self::TOKEN, $token) === 1);

        return array_slice(array_values($tokens), 0, self::TOKENS_MAX);
    }

    /**
     * The credentials in a user's proxy settings, by protocol, as Marzban and PasarGuard keep them: the values under
     * `$keys` (an id, a password) of each.
     *
     * @param array<mixed>|null $settings
     * @param list<string> $keys
     * @return list<string>
     */
    public static function credentials(?array $settings, array $keys): array
    {
        $credentials = [];
        foreach ($settings ?? [] as $protocol) {
            foreach (is_array($protocol) ? $protocol : [] as $key => $value) {
                if (is_string($value) && in_array($key, $keys, true)) {
                    $credentials[] = $value;
                }
            }
        }

        return $credentials;
    }

    /**
     * A user as the contract's client, its `$deadline` as its panel writes one. These panels count one total, reported as
     * download (the shop adds the two); `$ipLimit` is null for a panel, or an answer, that says none.
     *
     * @param array<string, mixed> $user
     */
    public static function client(PanelConnection $connection, array $user, ?\DateTimeImmutable $deadline, ?bool $online = null, ?int $ipLimit = null): ClientInfo
    {
        $pending = self::waitingTerm($user, $deadline);

        return new ClientInfo(
            name: Raw::string($user, 'username'),
            enabled: Raw::string($user, 'status') !== 'disabled',
            downloadBytes: Raw::int($user, 'used_traffic'),
            totalBytes: Raw::int($user, 'data_limit'),
            expiry: match (true) {
                $pending !== null => Expiry::afterFirstUse($pending),
                $deadline !== null => Expiry::at($deadline),
                default => Expiry::never(),
            },
            subscriptionUrl: $connection->subscriptionLink(Raw::string($user, 'subscription_url')),
            online: $online,
            lastOnlineAt: Raw::moment($user['online_at'] ?? null),
            ipLimit: $ipLimit,
        );
    }

    /**
     * A refusal's `detail` as one line, as Marzban and PasarGuard (FastAPI) write it: a sentence, their field → message
     * map (their 422s), or the framework's list.
     *
     * @param array<mixed> $body
     */
    public static function detail(array $body): string
    {
        $detail = $body['detail'] ?? null;
        if (!is_array($detail)) {
            return is_scalar($detail) ? (string) $detail : '';
        }

        $lines = [];
        foreach ($detail as $field => $message) {
            if (is_array($message)) {
                $location = is_array($message['loc'] ?? null) ? $message['loc'] : [];
                $field = end($location);
                $message = $message['msg'] ?? '';
            }
            $text = is_scalar($message) ? (string) $message : '';
            $lines[] = is_string($field) && $field !== '' ? "{$field}: {$text}" : $text;
        }

        return implode('; ', $lines);
    }
}
