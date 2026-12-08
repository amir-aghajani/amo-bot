<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Drivers\Custom\Recipe\Absent;
use App\Modules\Providers\Drivers\Custom\Recipe\Values;
use App\Modules\Providers\DTO\ClientSpec;

/**
 * The values one request's placeholders are written with (Templates): typed (a number, true/false, null, text) for a
 * JSON body's placeholder alone, as text everywhere else. A quota of none and a term without end are "no limit" (absent())
 * — written as the recipe's `values` say. Made afresh for every request: `uuid`, `random` and `now_unix` are that
 * request's, and so is `secret` (the caller makes it by the recipe's SecretRule and keeps the one sent).
 */
final class Vars
{
    private const DAY = 86400;

    /** The traffic placeholders and the bytes each is counted in. */
    private const TRAFFIC = ['traffic_bytes' => 1, 'traffic_kb' => 1024, 'traffic_mb' => 1024 ** 2, 'traffic_gb' => 1024 ** 3];

    private const EXPIRE = ['expire_unix', 'expire_unix_ms', 'expire_iso', 'expire_date', 'expire_days'];

    /**
     * @param array<string, mixed> $typed By placeholder
     * @param array<string, string> $texts A placeholder's text where it is not its typed value's (`status`)
     * @param array<string, Absent> $absent The placeholders that came out "no limit", and how that is sent
     */
    private function __construct(
        private readonly array $typed,
        private readonly array $texts = [],
        private readonly array $absent = [],
    ) {}

    /**
     * A client's create or update: its name, its id on the panel when known, its quota, term, IP limit, contact,
     * comment and switch. A term waiting for the first connection is the on-hold placeholders in an on-hold request
     * (`$onHold`, its deadline none); elsewhere a deadline that far from now.
     */
    public static function client(ClientSpec $spec, Values $values, mixed $id = null, bool $onHold = false): self
    {
        $now = now()->getTimestamp();
        $typed = self::common($now) + ['username' => $spec->name, 'id' => $id];
        $absent = [];

        foreach (self::TRAFFIC as $name => $unit) {
            $typed[$name] = self::number($spec->totalBytes, $unit);
            if ($spec->totalBytes <= 0) {
                $absent[$name] = $values->unlimitedTraffic;
            }
        }

        $pending = $spec->expiry->pendingSeconds();
        $deadline = $spec->expiry->deadline()?->getTimestamp();
        if ($pending !== null && !$onHold) {
            $deadline = $now + $pending;
        }
        $typed['on_hold_seconds'] = $pending !== null && $onHold ? $pending : 0;
        $typed['on_hold_days'] = $pending !== null && $onHold ? (int) ceil($pending / self::DAY) : 0;
        if ($deadline !== null) {
            $at = new \DateTimeImmutable('@' . $deadline);
            $typed += [
                'expire_unix' => $deadline,
                'expire_unix_ms' => $deadline * 1000,
                'expire_iso' => $at->format('Y-m-d\TH:i:s\Z'),
                'expire_date' => $at->format('Y-m-d'),
                // Whole days left, rounded up — never 0, which a panel may read as "never ends".
                'expire_days' => max(1, (int) ceil(($deadline - $now) / self::DAY)),
            ];
        } else {
            foreach (self::EXPIRE as $name) {
                $typed[$name] = 0;
                $absent[$name] = $values->neverExpires;
            }
        }

        $status = $spec->enabled ? $values->on : $values->off;
        $typed += [
            'ip_limit' => max(0, $spec->ipLimit),
            'telegram_id' => $spec->telegramId,
            'comment' => $spec->comment ?? '',
            'enabled' => $spec->enabled,
            'status' => self::typedWord($status),
        ];

        return new self($typed, ['status' => $status], $absent);
    }

    /** A request about one client but its terms: who it is, and its id on the panel when known. */
    public static function named(string $name, mixed $id = null): self
    {
        return new self(self::common(now()->getTimestamp()) + ['username' => $name, 'id' => $id]);
    }

    /** A request about no client. */
    public static function panel(): self
    {
        return new self(self::common(now()->getTimestamp()));
    }

    /** A page of a list or a catalogue: page `$page` from 1, its offset from 0, `$size` items a page. */
    public static function page(int $page, int $size): self
    {
        return new self(self::common(now()->getTimestamp()) + ['page' => $page, 'offset' => ($page - 1) * $size, 'page_size' => $size]);
    }

    /** The sign-in request: the admin's username and password. */
    public static function login(string $username, #[\SensitiveParameter] string $password): self
    {
        return new self(self::common(now()->getTimestamp()) + ['username' => $username, 'password' => $password]);
    }

    /** The way a token is sent. */
    public static function token(#[\SensitiveParameter] string $token): self
    {
        return new self(['token' => $token]);
    }

    /**
     * The same values with `$names` not known: left out of a body, as an omitted "no limit" is — an update that only
     * switches a client must not blank what the panel keeps of it that the shop never read (its comment, Telegram id,
     * device limit).
     */
    public function unknown(string ...$names): self
    {
        return new self($this->typed, $this->texts, array_fill_keys($names, Absent::Omit) + $this->absent);
    }

    /** The same values with the package panel's key of the package (`{{package}}`), as the catalogue reads it. */
    public function withPackage(mixed $key): self
    {
        return $this->with('package', $key);
    }

    /** The same values with the client's second id as read (`{{second_id}}`). */
    public function withSecondId(mixed $secondId): self
    {
        return $this->with('second_id', $secondId);
    }

    /** The same values with the whole days to add (`{{add_days}}`). */
    public function withAddDays(int $days): self
    {
        return $this->with('add_days', $days);
    }

    /** The same values with the new secret this request sends (`{{secret}}`, SecretRule::generate()). */
    public function withSecret(#[\SensitiveParameter] string $secret): self
    {
        return $this->with('secret', $secret);
    }

    /**
     * The same values with the secrets (the password, the token, a user's new secret) as Exchange::MASK: what a test run
     * shows was sent.
     */
    public function masked(): self
    {
        $typed = $this->typed;
        foreach (['password', 'token', 'secret'] as $secret) {
            if (array_key_exists($secret, $typed)) {
                $typed[$secret] = Exchange::MASK;
            }
        }

        return new self($typed, $this->texts, $this->absent);
    }

    /** The placeholder's typed value — "no limit" as the recipe sends it (an Omitted for `omit`). */
    public function typed(string $name): mixed
    {
        return match ($this->absent[$name] ?? null) {
            Absent::Zero => 0,
            Absent::Null => null,
            Absent::Omit => new Omitted(),
            null => $this->typed[$name] ?? null,
        };
    }

    /** The placeholder's value as text: true/false spelled, null empty, "no limit" 0 or empty. */
    public function text(string $name): string
    {
        return match ($this->absent[$name] ?? null) {
            Absent::Zero => '0',
            Absent::Null, Absent::Omit => '',
            null => $this->texts[$name] ?? self::spelled($this->typed[$name] ?? null),
        };
    }

    /** How the placeholder's "no limit" is sent; null for one that is not "no limit". */
    public function absent(string $name): ?Absent
    {
        return $this->absent[$name] ?? null;
    }

    /** A value as text: true/false spelled, null empty, a number without trailing zeros. */
    public static function spelled(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => rtrim(rtrim(sprintf('%.6F', $value), '0'), '.'),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /** The same values with `$name` as `$value`. */
    private function with(string $name, mixed $value): self
    {
        return new self([$name => $value] + $this->typed, $this->texts, $this->absent);
    }

    /** @return array{uuid: string, random: string, now_unix: int} */
    private static function common(int $now): array
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return [
            'uuid' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4)),
            'random' => bin2hex(random_bytes(8)),
            'now_unix' => $now,
        ];
    }

    /** Bytes counted in `$unit`: whole where they divide, else to six places. */
    private static function number(int $bytes, int $unit): int|float
    {
        $bytes = max(0, $bytes);

        return $bytes % $unit === 0 ? intdiv($bytes, $unit) : round($bytes / $unit, 6);
    }

    /**
     * The switch's word typed: "true"/"false" as true/false, digits as a number, anything else as it is written.
     */
    private static function typedWord(string $word): bool|int|string
    {
        return match (true) {
            $word === 'true' => true,
            $word === 'false' => false,
            preg_match('/^-?\d{1,18}$/', $word) === 1 => (int) $word,
            default => $word,
        };
    }
}
