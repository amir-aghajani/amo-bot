<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Ibsng;

use App\Core\Security\ReadableCode;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\Raw;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for the free IBSng (A1.24), on IbsngClient — the client of one server's panel, built by
 * IbsngDriver::connect().
 *
 * IBSng is no VPN server: one asks it, by RADIUS, whether a user may connect and tells it what the user did. A client is
 * a user, found by its Internet username (the contract's `name`) and changed by its number; what a plan picks from is
 * its group, one a user, which gives it a charge, addresses and a speed. Everything a service is sold by is the user's
 * own attributes, which go before its group's:
 *
 * - **Traffic** is a periodic quota in bytes, up and down together (`traffic_periodic_accounting_daily`: so many bytes in
 *   so many days). A period of ten years (PERIOD) makes it a quota for once. None is a quota no one reaches (UNLIMITED):
 *   without one the panel counts nothing. IBSng refuses the sign-in of a user past it, and ends a session as it is used
 *   up.
 * - **A deadline** is `abs_exp_date`, which the panel reads in its own server's time zone, a zone no call says: the first
 *   is sent as minutes from now, and what the panel answers of it tells the zone (endingAt()).
 * - **A term from the first connection** is never the panel's: it is sent as a deadline that far from now. IBSng has one
 *   (`rel_exp_date`, counted from `first_login`), but forgets the first login of a user who opens a second session
 *   before the first one ends (plugins/rel_exp.py, RelExpDate: each login takes back the mark that has it written), and
 *   the term then waits without end. One set on the panel by hand is read as it is.
 * - **Devices** are `multi_login`, sessions at once. A user without it has its group's, or one.
 * - **Off** is `lock`. IBSng asks it at a sign-in alone, so whoever is connected is cut besides (cut()).
 *
 * IBSng's credit is money, not traffic: a charge takes it by the minute or the byte, and a user without any may not sign
 * in. The shop sells on groups whose charge takes none (unusable()), gives each new user one unit (CREDIT) so that it is
 * let in, and never touches it again.
 *
 * Each change of a user is one call, which the panel keeps whole or not at all, then read back and held to what was sent.
 */
final class IbsngProvider implements ProviderInterface
{
    private const QUOTA = 'traffic_periodic_accounting_daily';
    private const LIMIT = self::QUOTA . '_limit';
    private const USED = self::QUOTA . '_usage';

    /**
     * The days of a quota's period: ten years, so it is given once. The panel empties a user's counter as the period
     * becomes another number of days, so a reset writes the one of the two the user does not have.
     */
    private const PERIOD = 3650;
    private const OTHER_PERIOD = self::PERIOD + 1;

    /** The quota of an unlimited service: a pebibyte. IBSng reads 0 and less as nothing allowed (clientOf()). */
    private const UNLIMITED = 1024 ** 5;

    /** The most sessions IBSng lets a user have, what a service without a limit gets: it reads 0 as none allowed. */
    private const ANY_DEVICES = 255;

    /** The largest limit of devices told apart from none (Capabilities::$mostDevices). */
    public const MOST_DEVICES = self::ANY_DEVICES - 1;

    /** What a new user is given of IBSng's money, for the panel lets nobody in without any. */
    private const CREDIT = 1;

    /** Attributes of a user or a group that limit it besides what the shop writes, by a period of the panel's own. */
    private const OTHER_QUOTAS = ['traffic_periodic_accounting_monthly', 'time_periodic_accounting_monthly', 'time_periodic_accounting_daily'];

    /** Why the shop's lock is there, as the panel shows it. */
    private const LOCKED = 'Switched off by the shop';

    /**
     * The last second IBSng tells an end by (a 32-bit clock's): one past it reads as none, or — counted from a first
     * connection — breaks every answer that holds the user. No end the shop sends is later.
     */
    private const LAST_END = 2_147_483_646;

    /** The units IBSng tells a term from the first connection in, in seconds (core/lib/date.py, RelativeDate). */
    private const TERM_UNITS = ['Minutes' => 60, 'Hours' => 3600, 'Days' => 86_400, 'Months' => 30 * 86_400, 'Years' => 365 * 86_400];

    /** No place's clock is further than this from UTC, in seconds. */
    private const ZONE_MOST = 86_400;

    /** How much later than asked an end may be: the hour a clock set back goes through twice (endingAt()). */
    private const REPEATED_HOUR = 3600;

    /** How often a deadline is written: enough to meet both passes of a repeated hour. */
    private const END_WRITES = 3;

    /**
     * The least speed, KB/s, a charge's rules may say its users have at most: 100 Mbit/s. IBSng looks at a session's
     * traffic again only once the rest of its quota could have gone by at that speed (plugins/periodic_accounting.py),
     * so one said too low lets a customer pass the quota by as many times as they are faster — its form starts at 8 —,
     * and one too high only has IBSng look sooner, at no cost on a charge without a price. A rule that says none is worse:
     * the sum fails, the time left comes out 0, which to IBSng is never to look at that session again.
     */
    private const LEAST_SPEED = 12_800;

    /** How long a password the shop makes is: small letters and digits (ReadableCode's), about 50 bits. */
    private const PASSWORD_LENGTH = 10;

    /** Users whose numbers one search answers, the most IBSng gives; and users read in one call. */
    private const FOUND = 3000;
    private const PAGE_SIZE = 100;

    /** The most users one listing reads: past it, each is asked for on its own. */
    private const MOST = 50_000;

    /** What an owner does about a charge's speed. */
    private const RAISE_SPEED = "در قانون شارژ \u{2068}12800\u{2069} یا بیشتر بگذارید، که فقط باعث می‌شود \u{2068}IBSng\u{2069} زودتر حجم را نگاه کند";

    /** How often a listing the panel's users changed under is begun. */
    private const LISTINGS = 3;

    /** Users IBSng fails to tell of that one listing leaves out; past them, each user is asked for on its own. */
    private const MOST_UNREAD = 10;

    /**
     * The calls one listing makes beyond one a page, to find the users a page failed for: enough for MOST_UNREAD of them
     * in as many pages, some 14 each, and for a few deleted meanwhile.
     */
    private const MOST_ASKED_AGAIN = 200;

    /** What IBSng takes as a username: any other names nobody, and `,` or `{1-9}` would name several. */
    private const USERNAME = '/^[A-Za-z0-9_.-]+$/D';

    /** The panel's time zone, in seconds from UTC, as the last end read told it; null before one did. */
    private ?int $zone = null;

    public function __construct(
        private readonly IbsngClient $client,
        private readonly LoggerInterface $logger,
        /** Whether the server signs in as every new IBSng lets anyone. */
        private readonly bool $factoryLogin = false,
    ) {}

    /**
     * Not the sign-in every IBSng comes with; IBSng, and the free one — it alone has no method that tells its version,
     * and says so in its own words before it looks at who asks —; an admin it lets in; and one with GOD, without which no
     * user is given its traffic.
     */
    public function testConnection(): void
    {
        if ($this->factoryLogin) {
            throw AuthenticationException::loginFailed('the sign-in every new IBSng comes with', false, IbsngClient::HINT_FACTORY);
        }
        $this->isFree();
        $this->groups();
        if (!$this->isGod()) {
            throw AuthenticationException::insufficientScope(IbsngClient::GOD, IbsngClient::HINT_RIGHT);
        }
    }

    /** IBSng tells nothing of its host. */
    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('IBSng reports no host statistics.');
    }

    /**
     * Every group, by its name — what each call takes it by, so a group renamed on the panel is another —, beside it the
     * speed its charge says, which its quotas are held by (LEAST_SPEED). One no service can run on (judged()) is listed
     * switched off, why beside its name instead. A call for each group and each charge.
     */
    public function listInbounds(): array
    {
        $charges = [];
        $inbounds = [];
        foreach ($this->groups() as $name) {
            ['why' => $why, 'speed' => $speed] = $this->judged($name, $charges);
            $beside = $why ?? ($speed !== null ? "Max BW: {$speed} KB/s" : null);
            $inbounds[] = new InboundInfo(key: $name, tag: $name, remark: $beside === null ? $name : "{$name} ({$beside})", enabled: $why === null);
        }

        return $inbounds;
    }

    /** IBSng has no links. */
    public function servesSubscriptions(): bool
    {
        return false;
    }

    /**
     * The group and the username looked at first, then two writes: a user of that group, which has no name yet and nobody
     * can use, then all it is sold by at once, its lock too when it is wanted off. A user the panel refuses the second for
     * is taken back. One read back otherwise than sent is taken back too (settled()).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if (count($inboundKeys) !== 1) {
            throw new \InvalidArgumentException('An IBSng user is in one group: pass exactly one inbound key.');
        }
        [$group] = $inboundKeys;
        ProviderException::readBefore(function () use ($group, $spec): void {
            $charges = [];
            $why = $this->judged($group, $charges)['why'];
            if ($why !== null) {
                throw IbsngApiException::unusableGroup($group, $why);
            }
            if ($this->found($spec->name) !== null) {
                throw IbsngApiException::nameTaken($spec->name);
            }
        });
        $end = $spec->expiry->endFrom(now()->getTimestamp());
        $ending = $this->ending($end);
        $password = self::password();
        $attributes = [
            ...$this->terms($spec, self::PERIOD),
            ...$ending,
            'normal_username' => $spec->name,
            'normal_password' => $password,
            // The panel's own page can make passwords and keep them in a list; it wants to be told it should not.
            'normal_generate_password' => 0,
            'normal_generate_password_len' => 0,
            'normal_save_usernames' => false,
        ] + ($spec->enabled ? [] : ['lock' => self::LOCKED]);

        $id = $this->added($group);
        try {
            $this->write($id, $attributes, [], [$password]);
        } catch (ProviderException $e) {
            if ($e->mayHaveBeenDone()) {
                // Looked for by its name, it may not be there: the panel then has a user without one, known by its number alone.
                $this->logger->warning('IBSng did not answer as user number {id} was named {name}: without that name on the panel, delete the number there ({reason})', ['id' => $id, 'name' => $spec->name, 'reason' => $e->getMessage()]);

                throw $e;
            }

            throw $this->takenBack($id, $e);
        }
        try {
            return $this->clientOf($this->settled($spec, $end, $ending));
        } catch (IbsngApiException $e) {
            throw $e->mayHaveBeenDone() ? $e->afterWrite() : $this->takenBack($id, $e->ofNewUser());
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /**
     * The user read, then one write of its quota, term, devices, comment and lock, read back and held to them. Its
     * counter stays: the period the user has is sent back as it is, a shorter one of a user made by hand too, until the
     * shop counts it afresh (resetClientTraffic()). One switched off is cut from what it is connected to.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $before = ProviderException::readBefore(fn(): array => $this->user($spec->name));
        $has = self::attributes($before);
        $end = $spec->expiry->endFrom(now()->getTimestamp());
        $ending = $this->ending($end);
        $attributes = [...$this->terms($spec, self::periodOf($has)), ...$ending];
        if (!$spec->enabled && !array_key_exists('lock', $has)) {
            $attributes['lock'] = self::LOCKED;
        }

        $this->write(self::idOf($before), $attributes, [
            // A term the owner had it count from the first connection gives way to the shop's.
            'rel_exp_date',
            ...($end === null ? ['abs_exp_date'] : []),
            ...($spec->enabled ? ['lock'] : []),
        ]);
        $client = ProviderException::afterwards(fn(): ClientInfo => $this->clientOf($this->settled($spec, $end, $ending)));
        if (!$spec->enabled && Raw::bool($before, 'online_status')) {
            $this->cut($spec->name);
        }

        return $client;
    }

    /** A new password, the username staying; whoever is connected with the old one is cut, then the user is read back. */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $before = ProviderException::readBefore(fn(): array => $this->user($name));
        $password = self::password();
        $this->client->call(Method::ChangePassword, ['normal_username' => $name, 'password' => $password], [$password]);
        if (Raw::bool($before, 'online_status')) {
            $this->cut($name);
        }
        $client = ProviderException::afterwards(fn(): ClientInfo => $this->clientOf($this->user($name)));
        if ($client->credentials?->password !== $password) {
            throw IbsngApiException::notKept(Method::ChangePassword, 'password')->afterWrite();
        }

        return $client;
    }

    /**
     * The user read, then its lock written or taken away, once it is not as asked already. One wanted off that is
     * connected still is cut either way, so asking again ends a session the last try did not.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        $locked = array_key_exists('lock', self::attributes($user));
        if ($locked === $enabled) {
            $this->write(self::idOf($user), $enabled ? [] : ['lock' => self::LOCKED], $enabled ? ['lock'] : []);
        }
        if (!$enabled && Raw::bool($user, 'online_status')) {
            $this->cut($name);
        }
    }

    /**
     * The user read, then deleted. IBSng deletes nobody who is connected: such a user is locked, so that it does not come
     * back, its sessions are cut and struck off the panel's list — a cut alone is confirmed only when the VPN server
     * says so —, and it is deleted then. Stopped anywhere after the lock, the user is there and switched off, and asking
     * again finishes it. Its connection logs stay on the panel.
     */
    public function deleteClient(string $name): void
    {
        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        $id = self::idOf($user);
        if (!Raw::bool($user, 'online_status')) {
            try {
                $this->delete($id);

                return;
            } catch (IbsngApiException $e) {
                if (!$e->online()) {
                    throw $e;
                }
                // Connected since it was read.
            }
        }

        if (!array_key_exists('lock', self::attributes($user))) {
            $this->write($id, ['lock' => self::LOCKED], []);
        }
        $this->cut($name, strike: true);
        try {
            $this->delete($id);
        } catch (IbsngApiException $e) {
            throw ($e->online() ? IbsngApiException::stillOnline($e) : $e)->afterWrite();
        } catch (NotFoundException $e) {
            throw $e;
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /** Whether it is connected comes with the user. */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $user = $this->found($name);

        return $user === null ? null : $this->clientOf($user, $presence);
    }

    /**
     * Every user with an Internet username: the numbers of all, at most FOUND a call, then the users themselves,
     * PAGE_SIZE a call, one call after another. Only for an admin still GOD: any other may be shown its own users alone,
     * and says nothing of it, so the caller then asks for each. As it does past MOST users.
     *
     * One whose numbers cannot be read (IbsngApiException::unreadable()) is left out as one IBSng cannot tell of is
     * (usersOf()). However the panel answers, the calls are few: those of idsInOrder(), one a page, MOST_ASKED_AGAIN.
     */
    public function listClients(): array
    {
        if (!$this->isGod()) {
            throw new UnsupportedOperationException('The IBSng admin signed in with has no GOD permission and may be shown only its own users; its clients are read one by one.');
        }

        $clients = [];
        $unread = 0;
        $askedAgain = 0;
        foreach (array_chunk($this->everyId(), self::PAGE_SIZE) as $ids) {
            foreach ($this->usersOf($ids, $unread, $askedAgain) as $user) {
                try {
                    $client = $this->clientOf($user);
                } catch (IbsngApiException $e) {
                    $this->leaveOut(self::idOf($user), $e, $unread);

                    continue;
                }
                if ($client->name !== '') {
                    $clients[] = $client;
                }
            }
        }

        return $clients;
    }

    /** IBSng gives no links, so none is anybody's. */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        return null;
    }

    /**
     * The user's quota written again over another period, at which IBSng drops what it counted, that of a session under
     * way too; nothing for a user without a quota, whom the panel counts nothing of. A user made by hand loses any other
     * quota the panel gave it by the month or the hour: from here on its traffic is its service's alone.
     *
     * For a user connected now, what it has is written once as it is first. IBSng keeps a connected user in memory and
     * does not put there what a session leaves in its table as it ends beside another (s_commit()); it deletes only what
     * it has in memory, so the reset would leave that counter — brought back by the next change, and in the way of the
     * next session's end, which then never finishes. Any write has the user read from the table again.
     */
    public function resetClientTraffic(string $name): void
    {
        $before = ProviderException::readBefore(fn(): array => $this->user($name));
        $has = self::attributes($before);
        $others = array_values(array_filter(self::OTHER_QUOTAS, static fn(string $quota): bool => array_key_exists($quota, $has)));
        if (!array_key_exists(self::QUOTA, $has) && $others === []) {
            return;
        }

        $period = self::periodOf($has) === self::PERIOD ? self::OTHER_PERIOD : self::PERIOD;
        $limit = Raw::string($has, self::LIMIT, (string) self::UNLIMITED);
        if (Raw::bool($before, 'online_status')) {
            // It changes nothing the shop goes by: failed, the reset is not begun.
            ProviderException::readBefore(fn() => $this->write(self::idOf($before), [self::QUOTA => self::periodOf($has), self::LIMIT => $limit], []));
        }
        $this->write(self::idOf($before), [self::QUOTA => $period, self::LIMIT => $limit], $others);
        $kept = ProviderException::afterwards(fn(): int => self::periodOf(self::attributes($this->user($name))));
        // The period alone: what a connected user has used goes on moving, and says nothing of the reset.
        if ($kept !== $period) {
            throw IbsngApiException::notKept(Method::UpdateUser, 'quota period')->afterWrite();
        }
    }

    public function configsOf(string $name): array
    {
        throw new UnsupportedOperationException('IBSng gives a username and a password, no config links.');
    }

    /** The panel is the free IBSng: the one that has no Version method. */
    private function isFree(): void
    {
        try {
            $version = $this->client->call(Method::Version);
        } catch (IbsngApiException $e) {
            if ($e->noMethod()) {
                return;
            }

            throw $e;
        }

        throw is_array($version) && is_scalar($version['version'] ?? null)
            ? IbsngApiException::commercial((string) $version['version'])
            : IbsngClient::misshapen(Method::Version);
    }

    private function isGod(): bool
    {
        $has = $this->client->call(Method::HasPermission, ['perm_name' => IbsngClient::GOD, 'admin_username' => $this->client->admin()]);

        return is_bool($has) ? $has : throw IbsngClient::misshapen(Method::HasPermission);
    }

    /** @return list<string> */
    private function groups(): array
    {
        $groups = [];
        foreach ($this->client->rows(Method::Groups) as $name) {
            $groups[] = is_string($name) ? $name : throw IbsngClient::misshapen(Method::Groups);
        }

        return $groups;
    }

    /**
     * Why no service can run on a group, in the owner's words, null when one can; and its charge's speed. A user has its
     * group's attributes where it has none of its own, so a group's lock, end or periodic limit would be each service's
     * too; and it signs in by its group's Internet charge, whose every rule must cost nothing — a price is taken from the
     * user's credit, which the shop does not fill — and say a speed its quota can be held by (LEAST_SPEED).
     *
     * @param array<string, array{why: string|null, speed: int|null}> $charges Each charge's own answer, kept from one group to the next
     * @return array{why: string|null, speed: int|null}
     */
    private function judged(string $group, array &$charges): array
    {
        $answer = $this->client->rows(Method::Group, ['group_name' => $group]);
        $has = Raw::nullableArray($answer, 'attrs');
        if (Raw::string($answer, 'group_name') !== $group || $has === null) {
            throw IbsngClient::misshapen(Method::Group);
        }
        $charge = Raw::string($has, 'normal_charge');

        $why = match (true) {
            array_key_exists('lock', $has) => 'خود گروه قفل است',
            array_key_exists('rel_exp_date', $has), array_key_exists('abs_exp_date', $has) => 'خود گروه تاریخ انقضا دارد',
            array_intersect(self::OTHER_QUOTAS, array_keys($has)) !== [] => 'خود گروه سقف دوره‌ای دارد',
            $charge === '' => 'شارژ اینترنت ندارد',
            default => null,
        };

        return $why === null ? $charges[$charge] ??= $this->charge($charge) : ['why' => $why, 'speed' => null];
    }

    /**
     * Why a charge lets no service run, null when it does; and the lowest speed its rules say, 0 when one says none.
     *
     * @return array{why: string|null, speed: int|null}
     */
    private function charge(string $charge): array
    {
        $rules = $this->client->rows(Method::ChargeRules, ['charge_name' => $charge]);
        $priced = false;
        $speeds = [];
        foreach ($rules as $rule) {
            if (!is_array($rule) || !is_numeric($rule['cpm'] ?? null) || !is_numeric($rule['cpk'] ?? null)) {
                throw IbsngClient::misshapen(Method::ChargeRules);
            }
            $priced = $priced || (float) $rule['cpm'] > 0 || (float) $rule['cpk'] > 0;
            $speeds[] = Raw::int($rule, 'assumed_kps');
        }
        $speed = $speeds === [] ? null : min($speeds);

        return ['why' => match (true) {
            $rules === [] => 'شارژ آن قانونی ندارد',
            $priced => 'شارژ آن قیمت دارد',
            $speed < 1 => 'سرعت در شارژ آن نوشته نشده؛ ' . self::RAISE_SPEED,
            $speed < self::LEAST_SPEED => "\u{2068}Max BW\u{2069} شارژ آن فقط \u{2068}{$speed}\u{2069} است؛ " . self::RAISE_SPEED,
            default => null,
        }, 'speed' => $speed];
    }

    /** A new user of a group, without a name: its number. */
    private function added(string $group): string
    {
        $ids = $this->client->rows(Method::AddUsers, [
            'count' => 1,
            'credit' => self::CREDIT,
            'owner_name' => $this->client->admin(),
            'group_name' => $group,
            'credit_comment' => '',
        ]);

        return self::numbers($ids, Method::AddUsers)[0] ?? throw IbsngClient::misshapen(Method::AddUsers);
    }

    /**
     * What a user is sold by, its term aside. The limit goes as text: the protocol's numbers end at two gibibytes.
     *
     * @return array<string, mixed>
     */
    private function terms(ClientSpec $spec, int $period): array
    {
        $comment = $spec->comment ?? ($spec->telegramId !== null ? (string) $spec->telegramId : null);

        return [
            self::QUOTA => $period,
            self::LIMIT => (string) self::limitOf($spec),
            'multi_login' => self::devicesOf($spec),
        ] + ($comment !== null ? ['comment' => $comment] : []);
    }

    private static function limitOf(ClientSpec $spec): int
    {
        return $spec->totalBytes > 0 ? min($spec->totalBytes, self::UNLIMITED) : self::UNLIMITED;
    }

    private static function devicesOf(ClientSpec $spec): int
    {
        return $spec->ipLimit > 0 ? min($spec->ipLimit, self::ANY_DEVICES) : self::ANY_DEVICES;
    }

    /**
     * The attributes that end a user at `$end`; none for null. They are the panel's own time once its zone is known, else
     * minutes from now.
     *
     * @return array{}|array{abs_exp_date: string, abs_exp_date_unit: string}
     */
    private function ending(?int $end): array
    {
        if ($end === null) {
            return [];
        }
        if ($end > self::LAST_END) {
            throw IbsngApiException::endsTooFar()->beforeWrite();
        }

        return $this->zone !== null
            ? self::endingLocally(gmdate('Y-m-d H:i:s', $end + $this->zone))
            : ['abs_exp_date' => number_format(($end - now()->getTimestamp()) / 60, 4, '.', ''), 'abs_exp_date_unit' => 'minutes'];
    }

    /** @return array{abs_exp_date: string, abs_exp_date_unit: string} */
    private static function endingLocally(string $time): array
    {
        return ['abs_exp_date' => $time, 'abs_exp_date_unit' => 'gregorian'];
    }

    /**
     * The user as the panel has it once `$spec` was written, held to it: its quota, devices, lock and `$end`, which was
     * written as `$ending`.
     *
     * @param array{}|array{abs_exp_date: string, abs_exp_date_unit: string} $ending
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function settled(ClientSpec $spec, ?int $end, array $ending): array
    {
        $user = $this->user($spec->name);
        if ($end !== null) {
            $user = $this->endingAt($user, $spec->name, $end, ($ending['abs_exp_date_unit'] ?? '') === 'gregorian' ? $ending['abs_exp_date'] ?? null : null);
        }

        $has = self::attributes($user);
        $other = match (true) {
            Raw::int($has, self::LIMIT) !== self::limitOf($spec) => 'quota',
            Raw::int($has, 'multi_login') !== self::devicesOf($spec) => 'login limit',
            array_key_exists('lock', $has) === $spec->enabled => 'lock',
            !self::endsAt($user, $end) => 'end',
            default => null,
        };

        return $other === null ? $user : throw IbsngApiException::notKept(Method::UpdateUser, $other);
    }

    /**
     * Whether a user ends at `$end` — or, a repeated hour in the way, an hour after at most —, or never for null.
     *
     * @param array<string, mixed> $user
     */
    private static function endsAt(array $user, ?int $end): bool
    {
        $term = self::expiryOf($user);
        $kept = $term->deadline()?->getTimestamp();

        return $end === null ? $kept === null && $term->pendingSeconds() === null : $kept !== null && $kept >= $end && $kept <= $end + self::REPEATED_HOUR;
    }

    /**
     * The user with its end brought to `$end`. It may be off: sent as minutes from now, which the panel counts by its own
     * clock as the call arrives; or in a zone whose hour changes between then and the end last read. The panel's answer
     * tells the zone at that end, in which it is written again. `$time` is the local time it was written as, if it was.
     *
     * An end in the hour a clock goes through twice as it is set back has one local time for two moments, and IBSng takes
     * the one its system likes: the time meant may be out of reach, each write telling the other zone. Of the local times
     * tried, the one that came out soonest after `$end` then stays: later by an hour at most, never earlier.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function endingAt(array $user, string $name, int $end, ?string $time): array
    {
        $came = [];
        for ($writes = 0; $writes < self::END_WRITES; $writes++) {
            $kept = self::expiryOf($user)->deadline()?->getTimestamp();
            if ($kept === $end || $kept === null || $this->zone === null) {
                return $user;
            }
            if ($time !== null) {
                $came[$time] = $kept;
            }
            $time = gmdate('Y-m-d H:i:s', $end + $this->zone);
            if (array_key_exists($time, $came)) {
                $late = array_filter($came, static fn(int $kept): bool => $kept > $end);
                $soonest = $late === [] ? null : array_search(min($late), $late, true);
                if ($soonest === null || $came[$soonest] === $kept) {
                    return $user;
                }
                $time = $soonest;
            }
            $this->write(self::idOf($user), self::endingLocally($time), []);
            $user = $this->user($name);
        }

        return $user;
    }

    /**
     * One change of a user, whole or not at all.
     *
     * @param array<string, mixed> $attributes
     * @param list<string> $dropped Attributes taken away; one the user does not have is passed over
     * @param list<string> $carries The secrets among the attributes
     */
    private function write(string $id, #[\SensitiveParameter] array $attributes, array $dropped, #[\SensitiveParameter] array $carries = []): void
    {
        $this->client->call(Method::UpdateUser, ['user_id' => $id, 'attrs' => (object) $attributes, 'to_del_attrs' => $dropped], $carries);
    }

    private function delete(string $id): void
    {
        $this->client->call(Method::DeleteUser, ['user_id' => $id, 'delete_comment' => '', 'del_connection_logs' => false, 'del_audit_logs' => false]);
    }

    /**
     * A new user taken off the panel again: why it could not stay, with nothing left of it — or, when that fails too,
     * all that may be.
     */
    private function takenBack(string $id, ProviderException $why): ProviderException
    {
        try {
            $this->delete($id);
        } catch (NotFoundException) {
            // Gone already.
        } catch (ProviderException $e) {
            $this->logger->warning('IBSng user number {id} could not be used ({why}), nor deleted again: {reason}', ['id' => $id, 'why' => $why->getMessage(), 'reason' => $e->getMessage()]);

            return $why->afterWrite();
        }

        return $why->beforeWrite();
    }

    /**
     * The sessions of a user ended — by IBSng asking the VPN server, which answers it nothing —, and with `$strike` taken
     * off the panel's list too, what they used since it last heard not counted. A failure is logged and no more: the
     * change this follows is made, and the user's next sign-in meets it.
     */
    private function cut(string $name, bool $strike = false): void
    {
        try {
            foreach ($this->sessions($name) as $session) {
                foreach ($strike ? [true, false] : [true] as $kill) {
                    try {
                        $this->client->call(Method::KillUser, $session + ['kill' => $kill]);
                    } catch (IbsngApiException $e) {
                        if (!$e->notOnline()) {
                            throw $e;
                        }
                    }
                }
            }
        } catch (ProviderException $e) {
            $this->logger->warning('IBSng may not have ended the open session of user {name}: {reason}', ['name' => $name, 'reason' => $e->getMessage()]);
        }
    }

    /**
     * A user's open sessions, as a kill names one: no more than IBSng lets anyone have, whatever the panel lists.
     *
     * @return list<array{user_id: string, ras_ip: string, unique_id_val: string}>
     */
    private function sessions(string $name): array
    {
        $answer = $this->client->rows(Method::OnlineUsers, [
            'normal_sort_by' => 'user_id',
            'normal_desc' => false,
            'voip_sort_by' => 'user_id',
            'voip_desc' => false,
            'conds' => (object) ['username_starts_with' => [$name]],
        ]);
        $sessions = [];
        foreach (Raw::objectsOf($answer[0] ?? null) as $session) {
            // The filter is by how a username begins.
            if (Raw::string($session, 'normal_username') === $name) {
                $sessions[] = ['user_id' => Raw::string($session, 'user_id'), 'ras_ip' => Raw::string($session, 'ras_ip'), 'unique_id_val' => Raw::string($session, 'unique_id_val')];
            }
        }

        return array_slice($sessions, 0, self::ANY_DEVICES);
    }

    /**
     * The user of a name, or null when IBSng says it has none.
     *
     * @return array<string, mixed>|null
     */
    private function found(string $name): ?array
    {
        try {
            return $this->user($name);
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * The one user of a name, which its answer must be.
     *
     * @return array<string, mixed>
     * @throws NotFoundException
     */
    private function user(string $name): array
    {
        if (preg_match(self::USERNAME, $name) !== 1) {
            throw new NotFoundException('IBSng has no user of a name it does not take.');
        }
        $users = self::users($this->client->rows(Method::UserInfo, ['normal_username' => $name]));
        if (count($users) !== 1 || Raw::string(self::attributes($users[0]), 'normal_username') !== $name) {
            throw IbsngClient::misshapen(Method::UserInfo);
        }
        $this->learnZone($users[0]);

        return $users[0];
    }

    /**
     * The panel's zone, from an end it tells both by its clock, to the minute, and in seconds since 1970. Two that no
     * zone puts together teach nothing.
     *
     * @param array<string, mixed> $user
     */
    private function learnZone(array $user): void
    {
        $has = self::attributes($user);
        $end = Raw::int($has, 'nearest_exp_date_epoch');
        $local = Raw::moment(Raw::string($has, 'nearest_exp_date'));
        if ($end <= 0 || $end > self::LAST_END || $local === null) {
            return;
        }
        $zone = $local->getTimestamp() - ($end - $end % 60);
        if (abs($zone) <= self::ZONE_MOST) {
            $this->zone = $zone;
        }
    }

    /**
     * The numbers of all users, in their order, which is that of their making. A user deleted between two pages moves
     * those after it up, one of them past the page's edge unseen, which would pass for a service gone: so each page
     * starts with the last number of the one before, and where another stands there the listing begins again.
     *
     * @return list<string>
     */
    private function everyId(): array
    {
        for ($tries = self::LISTINGS; $tries > 0; $tries--) {
            $ids = $this->idsInOrder();
            if ($ids !== null) {
                return $ids;
            }
        }

        throw new UnsupportedOperationException('The users of IBSng changed under each listing; its clients are read one by one.');
    }

    /**
     * One listing of everyId(); null when a user was deleted under it. IBSng fills its pages, so one with fewer numbers
     * than were asked for is the last: a user deleted between a page's count and its numbers makes one short too, and the
     * next then ends the list. One that does not is no list of IBSng's.
     *
     * @return list<string>|null
     */
    private function idsInOrder(): ?array
    {
        [$count, $page] = $this->search(0);
        $ids = $page;
        while (count($ids) < $count) {
            if ($count > self::MOST) {
                throw new UnsupportedOperationException("IBSng has {$count} users, more than one listing reads; its clients are read one by one.");
            }
            if ($ids === []) {
                throw self::cameShort();
            }
            $short = count($page) < self::FOUND;
            [$count, $page] = $this->search(count($ids) - 1);
            if (($page[0] ?? null) !== $ids[count($ids) - 1]) {
                return null;
            }
            $ids = [...$ids, ...array_slice($page, 1)];
            if ($short && count($ids) < $count) {
                throw self::cameShort();
            }
        }

        return $ids;
    }

    private static function cameShort(): UnexpectedResponseException
    {
        return new UnexpectedResponseException(200, 'a list of users shorter than their count');
    }

    /** @return array{int, list<string>} How many users there are, and the numbers of those from `$from` on */
    private function search(int $from): array
    {
        $answer = $this->client->rows(Method::SearchUsers, ['conds' => (object) [], 'from' => $from, 'to' => $from + self::FOUND, 'order_by' => 'user_id', 'desc' => false]);
        $count = $answer[0] ?? null;
        $ids = $answer[1] ?? null;
        if (count($answer) !== 2 || !is_int($count) || $count < 0 || !is_array($ids) || count($ids) > self::FOUND) {
            throw IbsngClient::misshapen(Method::SearchUsers);
        }

        return [$count, self::numbers($ids, Method::SearchUsers)];
    }

    /**
     * The users of these numbers. One deleted since it was listed fails the call for all of them, or is left out of
     * those IBSng reads 35 at a time: they are asked for again in halves, or the one alone, until the panel says so. A
     * user IBSng cannot tell of — an end its protocol has no number for, a charge that is gone — fails the call too, and
     * is left out, its number in the log: the shop asks for a service missing here by its name, and takes none for gone
     * at such an answer.
     *
     * @param non-empty-list<string> $ids
     * @param int $unread How many the listing left out so far (leaveOut())
     * @param int $askedAgain How many calls it made so far beyond one a page (askAgain())
     * @return list<array<string, mixed>>
     */
    private function usersOf(array $ids, int &$unread, int &$askedAgain): array
    {
        try {
            $users = self::users($this->client->rows(Method::UserInfo, ['user_id' => implode(',', $ids)]));
        } catch (NotFoundException|IbsngApiException $e) {
            $half = intdiv(count($ids), 2);
            if ($half > 0) {
                return [...$this->askAgain(array_slice($ids, 0, $half), $unread, $askedAgain), ...$this->askAgain(array_slice($ids, $half), $unread, $askedAgain)];
            }
            if ($e instanceof IbsngApiException) {
                $this->leaveOut($ids[0], $e, $unread);
            }

            return [];
        }

        $missing = array_values(array_diff($ids, array_map(self::idOf(...), $users)));
        if ($missing === $ids) {
            throw IbsngClient::misshapen(Method::UserInfo);
        }
        foreach ($missing as $id) {
            $users = [...$users, ...$this->askAgain([$id], $unread, $askedAgain)];
        }

        return $users;
    }

    /**
     * usersOf() for some of a page that failed or came without them, within the calls a listing has for that: a panel
     * that lists users it then does not tell of would have each looked for here. Past them the caller asks for each
     * itself: it looks at its clock between two, and an owner deleting many users at once is no panel out of reach.
     *
     * @param non-empty-list<string> $ids
     * @return list<array<string, mixed>>
     */
    private function askAgain(array $ids, int &$unread, int &$askedAgain): array
    {
        if (++$askedAgain > self::MOST_ASKED_AGAIN) {
            throw new UnsupportedOperationException('IBSng listed many users it then did not tell of; its clients are read one by one.');
        }

        return $this->usersOf($ids, $unread, $askedAgain);
    }

    /** One user a listing goes without, told in the log; past MOST_UNREAD of them the caller asks for each. */
    private function leaveOut(string $id, IbsngApiException $why, int &$unread): void
    {
        if (++$unread > self::MOST_UNREAD) {
            throw new UnsupportedOperationException('IBSng could not tell of more than ' . self::MOST_UNREAD . ' of its users in one listing; its clients are read one by one. The last of them: ' . $why->getMessage());
        }
        $this->logger->warning('IBSng could not tell of user number {id}, which the list of its users is read without: {reason}', ['id' => $id, 'reason' => $why->getMessage()]);
    }

    /**
     * The users an answer holds, by their numbers.
     *
     * @param array<mixed> $answer
     * @return list<array<string, mixed>>
     */
    private static function users(array $answer): array
    {
        $users = [];
        foreach ($answer as $user) {
            if (!is_array($user) || !is_array($user['attrs'] ?? null) || !is_scalar($user['basic_info']['user_id'] ?? null)) {
                throw IbsngClient::misshapen(Method::UserInfo);
            }
            $users[] = $user;
        }

        return $users;
    }

    /**
     * @param array<mixed> $ids
     * @return list<string>
     */
    private static function numbers(array $ids, Method $method): array
    {
        return array_values(array_map(static fn(mixed $id): string => is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : throw IbsngClient::misshapen($method), $ids));
    }

    /** @param array<string, mixed> $user */
    private static function idOf(array $user): string
    {
        return Raw::string(Raw::array($user, 'basic_info'), 'user_id');
    }

    /**
     * What a user has of its own, not its group's.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function attributes(array $user): array
    {
        return Raw::array($user, 'attrs');
    }

    /**
     * A whole number among a user's attributes, a fraction cut off; null where it has no such attribute of its own. One
     * that is no number, or past what an integer holds, is a failure: read as 0, it would be no limit.
     *
     * @param array<string, mixed> $has
     */
    private static function number(array $has, string $name): ?int
    {
        if (!array_key_exists($name, $has)) {
            return null;
        }
        $number = Raw::int($has, $name, PHP_INT_MIN);

        return $number !== PHP_INT_MIN ? $number : throw IbsngApiException::unreadable($name);
    }

    /** @param array<string, mixed> $has */
    private static function periodOf(array $has): int
    {
        $days = self::number($has, self::QUOTA) ?? 0;

        return $days > 0 ? $days : self::PERIOD;
    }

    /**
     * When a user ends: the nearest of its ends that have begun, as the panel works it out — its group's among them —,
     * else a term that waits for the first connection, else an end past the panel's clock, read as written, near enough
     * so far away. An end before 1970 and a term of nothing let nobody in: each is read as the least there is, never as
     * "never ends".
     *
     * @param array<string, mixed> $user
     */
    private static function expiryOf(array $user): Expiry
    {
        $has = self::attributes($user);
        $end = self::number($has, 'nearest_exp_date_epoch');
        $term = self::number($has, 'rel_exp_date');

        return match (true) {
            $end !== null => $end <= self::LAST_END ? Expiry::at(new \DateTimeImmutable('@' . max(1, $end))) : throw IbsngApiException::unreadable('nearest_exp_date_epoch'),
            $term !== null => Expiry::afterFirstUse(self::termOf($term, Raw::string($has, 'rel_exp_date_unit'))),
            array_key_exists('abs_exp_date', $has) => Expiry::at(self::momentOf(Raw::string($has, 'abs_exp_date'))),
            default => Expiry::never(),
        };
    }

    /** A term of `$count` units in seconds, one for none; one longer than the panel's clock runs is none of IBSng's. */
    private static function termOf(int $count, string $unit): int
    {
        $seconds = self::TERM_UNITS[$unit] ?? throw IbsngApiException::unreadable('rel_exp_date_unit');
        if ($count > intdiv(self::LAST_END, $seconds)) {
            throw IbsngApiException::unreadable('rel_exp_date');
        }

        return $count > 0 ? $count * $seconds : 1;
    }

    /** A date as IBSng writes one, to the minute; its zone is not known here. */
    private static function momentOf(string $written): \DateTimeImmutable
    {
        $moment = preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d\z/', $written) === 1 ? Raw::moment($written) : null;

        return $moment ?? throw IbsngApiException::unreadable('abs_exp_date');
    }

    /**
     * The quota of its own a user has in bytes, 0 for none. IBSng reads one of 0 or less as nothing allowed, which is a
     * byte here: 0 is the contract's "unlimited", and the shop would write it back as one.
     *
     * @param array<string, mixed> $has
     */
    private static function quotaOf(array $has): int
    {
        if (!array_key_exists(self::QUOTA, $has)) {
            return 0;
        }
        $limit = self::number($has, self::LIMIT) ?? throw IbsngApiException::unreadable(self::LIMIT);

        return $limit >= self::UNLIMITED ? 0 : max(1, $limit);
    }

    /**
     * The sessions at once a user may have, 0 for any number; null where it has none of its own but its group's, which the
     * panel does not say here. None allowed is one, as quotaOf() has it.
     *
     * @param array<string, mixed> $has
     */
    private static function loginsOf(array $has): ?int
    {
        $logins = self::number($has, 'multi_login');

        return $logins === null ? null : ($logins >= self::ANY_DEVICES ? 0 : max(1, $logins));
    }

    /**
     * @param array<string, mixed> $user
     * @throws IbsngApiException for one with a number or a date that cannot be read
     */
    private function clientOf(array $user, bool $presence = false): ClientInfo
    {
        $has = self::attributes($user);
        $name = Raw::string($has, 'normal_username');
        $password = Raw::string($has, 'normal_password');

        return new ClientInfo(
            name: $name,
            enabled: !array_key_exists('lock', $has),
            // One figure, up and down together; below nothing where an admin took some off it.
            downloadBytes: max(0, self::number($has, self::USED) ?? 0),
            totalBytes: self::quotaOf($has),
            expiry: self::expiryOf($user),
            online: $presence ? Raw::bool($user, 'online_status') : null,
            ipLimit: self::loginsOf($has),
            credentials: new Credentials($name, $password !== '' ? $password : null),
        );
    }

    private static function password(): string
    {
        return strtolower(ReadableCode::make(self::PASSWORD_LENGTH));
    }
}
