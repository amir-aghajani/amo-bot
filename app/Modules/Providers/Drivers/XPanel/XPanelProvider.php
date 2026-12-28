<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

use App\Core\Security\ReadableCode;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\Raw;
use App\Support\Traffic;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for X-Panel (XPanelClient::FLOOR and later), on XPanelClient — the client of one server's panel, built
 * by XPanelDriver::connect().
 *
 * A client is a user of the panel, which is a row of its database and, while its status is `active`, a Linux account of
 * the same name and password: the panel deletes the account when the user is switched off (`deactive`), its end comes
 * (`expired`) or its traffic is over (`traffic`), and makes it again when it is switched on. It says nothing of how
 * that went. A server is sold whole; the customer gets the username and password, and the `ssh://` links of the panel's
 * own page (configsOf()). The panel's sing-box users are out of its API's reach.
 *
 * The quota is in MB, 0 for none, kept as text, so a part of a MB is kept as it is sent. The usage is whole MB, sampled
 * by the panel: an estimate. `multiuser` is how many connections a user may have at once, held while the panel's own
 * setting for it is on, which no answer says. The term is XPanelTerm's: whole days, or counted from the first
 * connection.
 *
 * **An edit replaces the whole user**: a field left out is emptied, and no `expdate` is no end. So every change reads the
 * user first and sends everything back, and reads it again after, as the panel answers a write with one sentence. Three
 * things an edit cannot do, and what is sent instead (put()): change the wait of a user whose clock has not started —
 * the panel writes its end over any other at the first connection —, so its clock is started first; keep an end that
 * has passed; and leave a user it gives such an end to switched off.
 */
final class XPanelProvider implements ProviderInterface
{
    /** The largest amount of MB read: its bytes are half of what an integer holds, so that adding two never overflows. */
    private const MB_MOST = (PHP_INT_MAX >> 1) >> 20;

    /** The most connections read: the largest number the shop's column for them keeps (subscriptions.ip_limit). */
    private const CONNECTIONS_MOST = 4_294_967_295;

    private const ACTIVE = 'active';
    private const OFF = 'deactive';

    /** The status of a user whose traffic is over. */
    private const USED_UP = 'traffic';

    /** The panel's words for each write done (ApiController). */
    private const CREATED = 'User Created';
    private const UPDATED = 'User Updated';
    private const DELETED = 'User Deleted';
    private const SWITCHED_ON = 'User Activated';
    private const SWITCHED_OFF = 'User Deactivated';
    private const RENEWED = 'User Renewal';
    private const RESET = 'User Reset Traffic';

    /** A name no user is expected by, asked for to see that the token is taken: any answer about it will do. */
    private const NOBODY = 'connection-test-0';

    /** How long a password the shop makes is: capitals and digits a customer can type (ReadableCode), about 80 bits. */
    private const PASSWORD_LENGTH = 16;

    /** The longest note the shop writes, characters. */
    private const NOTE_MAX = 500;

    /** The days given meanwhile to a user that is to have no end, while its clock is started: the edit after takes them off. */
    private const FAR = 3650;

    /** The port the panel's page writes for TLS where its settings keep none (home.blade.php, line 244). */
    private const TLS_PORT = '444';

    public function __construct(
        private readonly XPanelClient $client,
        /** The host customers connect to: the server's own field, or its address's. */
        private readonly string $host,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The panel's own words about a user that is not there, which only a token it takes is told — a token has no scopes:
     * one that reads may do every write —, then the list of who is connected, a route the panels before
     * XPanelClient::FLOOR lack; no route says a version. That list is made from the output of a command, which may fail
     * on the panel's side: an error there is the route's all the same.
     */
    public function testConnection(): void
    {
        $this->read(self::NOBODY);

        try {
            $this->online();
        } catch (UnexpectedResponseException $e) {
            throw $e->httpStatus === 404 ? XPanelApiException::tooOld('/api/{token}/online') : $e;
        } catch (XPanelApiException $e) {
            if ($e->httpStatus < 500) {
                throw $e;
            }
        }
    }

    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('X-Panel\'s API says nothing of its host.');
    }

    /** Nothing to pick from: a server is sold whole. */
    public function listInbounds(): array
    {
        return [];
    }

    /** X-Panel has no subscription links (Capabilities::$noLinks says what the owner does then). */
    public function servesSubscriptions(): bool
    {
        return false;
    }

    /**
     * Only under the shop's own prefix (XPanelNames::PREFIX), whoever asks: the panel looks for the name in its own table
     * alone, then sets the password of whatever Linux account has it — the owner's own login, say — and deletes that
     * account when the service ends. A name without it is refused before anything is sent.
     *
     * One POST, the password the shop's own, then the user read: held to what was sent, as the panel's answer is one
     * sentence. Another password there is another sale's of the same name at the same moment, so nothing is taken back
     * for it: a delete by name would be the other's too. The panel makes a user switched on and with an end to come, so
     * one wanted off, or already ended, is made so right after, and taken back when that is refused.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if (!XPanelNames::isTheShops($spec->name)) {
            throw XPanelApiException::notUnderThePrefix();
        }

        $now = now()->getTimestamp();
        $wait = $spec->expiry->pendingSeconds();
        $end = $wait === null ? $spec->expiry->endFrom($now) : null;
        $passed = $end !== null && $end <= $now;
        $password = ReadableCode::make(self::PASSWORD_LENGTH);
        $limits = ['multiuser' => max(0, $spec->ipLimit), 'traffic' => self::megabytes($spec->totalBytes)];
        $date = $end !== null ? XPanelTerm::date($passed ? $now + 1 : $end) : null;
        $this->client->write('adduser', $spec->name, self::CREATED, $limits + [
            'password' => $password,
            'type_traffic' => 'mb',
            'expdate' => $date,
            'connection_start' => $wait !== null ? XPanelTerm::days($wait) : null,
            'desc' => self::note($spec),
        ]);
        $user = $this->kept('/api/adduser', $spec->name, $limits + ['password' => $password] + ($wait !== null ? ['date_one_connect' => XPanelTerm::days($wait)] : []), $wait !== null ? false : $date);
        if ($spec->enabled && !$passed) {
            return $this->written($user);
        }

        try {
            if ($passed) {
                $this->end($spec->name);
            }
            if (!$spec->enabled) {
                $this->switchOff($spec->name);
            }
        } catch (ProviderException $e) {
            throw $this->takenBack($spec->name) ? $e->beforeWrite() : $e->afterWrite();
        }

        return $this->written($this->after($spec->name));
    }

    /** The user read, then changed as put() says; its password, e-mail and mobile stay, and its note where the shop has none. */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $before = $this->before($spec->name);

        return $this->written($this->put($spec, $before));
    }

    /**
     * The user read, then one edit with a new password and all else as it was, then its open sessions ended: the
     * password is asked for at a sign-in alone, so one connected already would stay on — as one through Dropbear does all
     * the same, which the panel's kill does not reach (it ends the processes of the user's own account, and Dropbear's run
     * as root). A kill that failed leaves the change there in part (ProviderException::inPart()). The username stays: the
     * panel cannot change it. A user that waited, and whose clock started meanwhile, keeps its end (withItsEnd()).
     *
     * Two are refused before anything is sent: one whose end has come — the panel's edit takes no end that has passed,
     * and sent none it would never end again —, and one the shop cannot read, whose new password it could not tell.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $before = $this->before($name);
        $end = $this->clientOf($before)->expiry->deadline();
        if ($end !== null && $end->getTimestamp() <= now()->getTimestamp()) {
            throw XPanelApiException::ended();
        }

        $password = ReadableCode::make(self::PASSWORD_LENGTH);
        try {
            $this->client->write('edituser', $name, self::UPDATED, ['password' => $password, 'expdate' => $end !== null ? Raw::string($before, 'end_date') : null] + self::asItIs($before));
            if (Raw::string($before, 'status') === self::ACTIVE) {
                ProviderException::afterwards(fn() => $this->client->kill($name));
            }
        } catch (ProviderException $e) {
            throw $e->mayHaveBeenDone() ? $e->inPart() : $e;
        }

        $user = $this->kept('/api/edituser', $name, ['password' => $password]);

        return $this->written(XPanelTerm::waits($before) ? $this->withItsEnd($user) : $user);
    }

    /**
     * The user read, then switched — once its status is not the one asked already. One the panel stopped is switched on
     * by asking so, whatever its numbers: with its end come or its traffic used the panel stops it again within a minute.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $status = Raw::string($this->before($name), 'status');
        if ($status === ($enabled ? self::ACTIVE : self::OFF)) {
            return;
        }

        $enabled ? $this->client->write(self::ACTIVE, $name, self::SWITCHED_ON) : $this->switchOff($name);
    }

    /**
     * The user read — the panel's delete of one it does not have is an error of its own —, its password made one nobody
     * knows (lockOut()), then deleted. The panel says so of an active user alone: one of any other status it deletes
     * without a word, so that is read again.
     */
    public function deleteClient(string $name): void
    {
        $locked = $this->lockOut($this->before($name));
        $delete = function () use ($name): void {
            if (!$this->client->write('delete', $name, self::DELETED) && ProviderException::afterwards(fn(): ?array => $this->read($name)) !== null) {
                throw XPanelApiException::notDeleted();
            }
        };

        $locked ? ProviderException::afterwards($delete) : $delete();
    }

    /**
     * The password of a user about to be deleted made one nobody knows; whether the panel took it. Its delete_user() ends
     * the sessions of an active user and asks Linux once to delete the account, then drops the row whatever came of it:
     * a customer who is back in between keeps an account no cron knows of any more, and of a user that is not active the
     * account is not touched at all. Locked out first, nobody is back, and an account left behind opens to no one; the
     * edit of one that is `deactive` tries to delete its account again besides. A user the panel stopped (`expired`,
     * `traffic`) has none: that status is written only once the account is gone (cronexp()). An edit the panel refuses —
     * a row with a field it would not take today — stops no delete.
     *
     * @param array<string, mixed> $user
     * @throws ProviderException
     */
    private function lockOut(array $user): bool
    {
        if (!in_array(Raw::string($user, 'status'), [self::ACTIVE, self::OFF], true)) {
            return false;
        }
        $end = Raw::string($user, 'end_date');
        $soonest = XPanelTerm::date(now()->getTimestamp() + 1);
        try {
            $this->client->write('edituser', Raw::string($user, 'username'), self::UPDATED, [
                'password' => ReadableCode::make(self::PASSWORD_LENGTH),
                'expdate' => match (true) {
                    $end === '' => null,
                    XPanelTerm::begins($end) !== null && $end >= $soonest => $end,
                    default => $soonest,
                },
            ] + self::asItIs($user));

            return true;
        } catch (XPanelApiException $e) {
            if ($e->mayHaveBeenDone()) {
                throw $e;
            }

            return false;
        }
    }

    /** Presence is asked for apart (isOnline()). */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $user = $this->read($name);

        return $user === null ? null : $this->clientOf($user, $presence ? $this->isOnline($name) : null);
    }

    /**
     * Every user, in one answer: the panel does not page. One too large for this host's memory is no list, and the caller
     * then asks for each client. Two by one name, whatever its case (found()), and one whose end is no date or whose
     * numbers are none, are left out: asked for by name, they are refused in words that say why, and the others are read.
     */
    public function listClients(): array
    {
        try {
            $users = $this->users();
        } catch (ResponseTooLargeException) {
            throw new UnsupportedOperationException('X-Panel answers its users in one list, which is larger than this host reads; its clients are read one by one.');
        }

        $rows = array_count_values(array_map(static fn(array $user): string => strtolower(Raw::string($user, 'username')), $users));
        $clients = [];
        foreach ($users as $user) {
            $name = Raw::string($user, 'username');
            try {
                $clients[] = $rows[strtolower($name)] === 1 ? $this->clientOf($user) : throw XPanelApiException::twoByName();
            } catch (XPanelApiException $e) {
                $this->logger->warning('X-Panel: the user {name} is left out of the list: {reason}', ['name' => $name, 'reason' => $e->getMessage()]);
            }
        }

        return $clients;
    }

    /**
     * The user an `ssh://` link names, proved by its password: the pair before the link's host, whole, names one user by
     * what is before its first `:`, which is read on its own and must have the password after it. Neither half alone
     * says whose it is — an owner may type one password for several, and a username is no secret. A name no call may
     * carry claims nothing: the shop could neither renew nor stop such a user. Any other link asks nothing of the panel.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        foreach ($link->credentials as $pair) {
            [$name, $password] = explode(':', $pair, 2) + ['', ''];
            if ($password === '' || !XPanelNames::allows($name)) {
                continue;
            }
            $user = $this->read($name);
            if ($user !== null && hash_equals(Raw::string($user, 'password'), $password)) {
                return $this->clientOf($user);
            }
        }

        return null;
    }

    /**
     * One POST: the counters to zero. The panel leaves a user it stopped for its traffic stopped, so the user is read
     * after and switched on again when it was.
     */
    public function resetClientTraffic(string $name): void
    {
        $this->client->write('retraffic', $name, self::RESET);
        ProviderException::afterwards(function () use ($name): void {
            if (Raw::string($this->after($name), 'status') === self::USED_UP) {
                $this->client->write(self::ACTIVE, $name, self::SWITCHED_ON);
            }
        });
    }

    /**
     * The links the panel's own page writes for the user: `resources/views/users/home.blade.php`, lines 427, 433 and 439
     * (the same as its QR codes' at 488 to 490) — `ssh://{username}:{password}@{host}:{port}/#{username}`, nothing
     * encoded, for the direct port, TLS and Dropbear in that order, whether or not that service runs on the server. The
     * API gives no link: the ports are its answer's (`port_direct`, `port_tls` — 444 on the page where the settings keep
     * none — and `port_dropbear`), and the host is the server's own field where the page takes the one it was opened by.
     * None for a user that is not active: it has no account to sign in to.
     */
    public function configsOf(string $name): array
    {
        $answer = $this->client->user($name);
        $user = self::found($answer, $name);
        if (Raw::string($user, 'status') !== self::ACTIVE) {
            return [];
        }

        $ports = array_values(array_filter(Raw::objectsOf($answer), static fn(array $row): bool => array_key_exists('port_direct', $row)))[0] ?? throw XPanelApiException::tooOld('/api/{token}/user/{name}');
        $tls = Raw::string($ports, 'port_tls');
        $host = str_contains($this->host, ':') ? "[{$this->host}]" : $this->host;
        $password = Raw::string($user, 'password');

        $links = [];
        foreach ([Raw::string($ports, 'port_direct'), $tls === '' || $tls === 'NULL' ? self::TLS_PORT : $tls, Raw::string($ports, 'port_dropbear')] as $port) {
            if ($port !== '') {
                $links[] = "ssh://{$name}:{$password}@{$host}:{$port}/#{$name}";
            }
        }

        return ConfigLinks::clean($links);
    }

    /**
     * The user `$before` left as `$spec` says, and read again. One edit, but for:
     * - a user still waiting for its first connection, given anything but the same wait: its clock is started first, by
     *   the panel's renewal, or the end sent would be written over as the customer connects. So a wait of another length
     *   becomes an end that far from now, as it does for a user whose clock has started: the panel sets a wait only as
     *   it makes a user, and never starts one it cannot see connected (XPanelNames::isSeen()). The renewal switches the
     *   user on, so one to be off is taken off twice (takeOffAgain()), whatever it was before;
     * - an end that has passed: the edit takes none but one to come, so the user is edited with the next midnight and
     *   then ended (end()), which switches it on: one to be off is switched off last.
     *
     * @param array<string, mixed> $before
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function put(ClientSpec $spec, array $before): array
    {
        $name = $spec->name;
        $now = now()->getTimestamp();
        $wait = $spec->expiry->pendingSeconds();
        $waits = XPanelTerm::waits($before);
        $stays = $waits && XPanelNames::isSeen($name) && $wait !== null && XPanelTerm::days($wait) === Raw::int($before, 'date_one_connect');
        $starts = $waits && !$stays;
        $end = $stays ? null : $spec->expiry->endFrom($now);
        $passed = $end !== null && $end <= $now;
        $date = $end !== null ? XPanelTerm::date($passed ? $now + 1 : $end) : null;
        $limits = ['multiuser' => max(0, $spec->ipLimit), 'traffic' => self::megabytes($spec->totalBytes), 'password' => Raw::string($before, 'password')];
        $note = self::note($spec);
        $edit = fn(): bool => $this->client->write('edituser', $name, self::UPDATED, $limits + [
            'expdate' => $date,
            'activate' => $spec->enabled ? self::ACTIVE : self::OFF,
        ] + ($note !== null ? ['desc' => $note] : []) + self::asItIs($before));

        if ($starts) {
            $this->renew($name, $end === null ? self::FAR : max(1, intdiv($end - $now, 86400) + 1), startsClock: true);
            ProviderException::afterwards($edit);
        } else {
            $edit();
        }
        if ($passed) {
            ProviderException::afterwards(function () use ($name, $spec): void {
                $this->end($name);
                if (!$spec->enabled) {
                    $this->switchOff($name);
                }
            });
        } elseif (!$spec->enabled && ($starts || Raw::string($before, 'status') === self::ACTIVE)) {
            $this->takeOffAgain($name);
        }

        $user = $this->kept('/api/edituser', $name, $limits, $passed || $stays ? false : $date);

        return $stays ? $this->withItsEnd($user) : $user;
    }

    /**
     * The user switched off, and its account taken off the server once more (takeOffAgain()).
     *
     * @throws ProviderException
     */
    private function switchOff(string $name): void
    {
        $this->client->write(self::OFF, $name, self::SWITCHED_OFF);
        $this->takeOffAgain($name);
    }

    /**
     * The panel's switch-off sent again for a user that is off by now. It ends the user's sessions and deletes its account
     * once (deactive_user(), and edit() to any status but `active`), and does not look whether that worked: a customer
     * who is back in between the two makes Linux keep the account, its password good still. Sent again it does both again,
     * whatever the status. The user is off already, so this one's failure is no failure of the change.
     */
    private function takeOffAgain(string $name): void
    {
        try {
            $this->client->write(self::OFF, $name, self::SWITCHED_OFF);
        } catch (ProviderException $e) {
            $this->logger->warning('X-Panel switched the user {name} off, but could not be asked a second time to take its account off the server: {reason}', ['name' => $name, 'reason' => $e->getMessage()]);
        }
    }

    /**
     * `$user`, read after an edit that sent no end because it was waiting, with the end it lost if its first connection
     * came between the read and that edit: the panel had written one as the clock started, the edit emptied it, and the
     * panel writes none again. It is written once more, from the day the clock started. One that has none still would run
     * for ever: a failure after the write. Only for a user that waited before the edit (XPanelTerm::lost()).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function withItsEnd(array $user): array
    {
        $end = ProviderException::afterwards(static fn(): ?string => XPanelTerm::lost($user));
        if ($end === null) {
            return $user;
        }
        $name = Raw::string($user, 'username');
        $end = max($end, XPanelTerm::date(now()->getTimestamp() + 1));
        $password = Raw::string($user, 'password');
        ProviderException::afterwards(fn() => $this->client->write('edituser', $name, self::UPDATED, ['password' => $password, 'expdate' => $end] + self::asItIs($user)));

        return $this->kept('/api/edituser', $name, ['password' => $password], $end);
    }

    /**
     * The user ended: its end set to today by the panel's renewal, which looks at no date, and which the panel acts on
     * within a minute. The renewal switches the user on.
     *
     * @throws ProviderException
     */
    private function end(string $name): void
    {
        $this->renew($name, 0, startsClock: false);
    }

    /**
     * The panel's renewal: the end set to `$days` from today, the user switched on, its counters left alone, and its
     * clock started when asked (`start_date`, which nothing else in the API sets).
     *
     * @throws ProviderException
     */
    private function renew(string $name, int $days, bool $startsClock): void
    {
        $this->client->write('renewal', $name, self::RENEWED, ['day_date' => $days, 're_date' => $startsClock ? 'yes' : 'no', 're_traffic' => 'no']);
    }

    /**
     * What an edit sends of the user as it was: the panel empties what it is not sent.
     *
     * @param array<string, mixed> $user
     * @return array<string, string|null>
     */
    private static function asItIs(array $user): array
    {
        $kept = static fn(string $field): ?string => Raw::string($user, $field) !== '' ? Raw::string($user, $field) : null;

        return [
            'multiuser' => Raw::string($user, 'multiuser', '0'),
            'traffic' => Raw::string($user, 'traffic', '0'),
            'type_traffic' => 'mb',
            'activate' => Raw::string($user, 'status'),
            'email' => $kept('email'),
            'mobile' => $kept('mobile'),
            'desc' => $kept('desc'),
        ];
    }

    /** Whether the user just made is taken back; one the panel would not delete is there still. */
    private function takenBack(string $name): bool
    {
        try {
            $this->deleteClient($name);

            return true;
        } catch (NotFoundException) {
            return true;
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * The user read after a write.
     *
     * @return array<string, mixed>
     * @throws ProviderException marked afterWrite()
     */
    private function after(string $name): array
    {
        return ProviderException::afterwards(fn(): array => $this->read($name) ?? throw new UnexpectedResponseException(200, 'no user where one was just written', hint: XPanelClient::HINT_NOT_API));
    }

    /**
     * The user read after a write, held to what was sent: `$limits` by the panel's fields and its end, `$date` — null for
     * none, and false where it is not to be looked at: a wait, which a customer connecting meanwhile has started, or an
     * end the panel's renewal set. Another is a failure after the write.
     *
     * @param array<string, int|string> $limits
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function kept(string $path, string $name, array $limits, string|false|null $date = false): array
    {
        $user = $this->after($name);
        $same = $date === false || Raw::string($user, 'end_date') === (string) $date;
        foreach ($limits as $field => $sent) {
            $has = Raw::string($user, $field);
            $same = $same && ($field === 'password' ? $has === (string) $sent : (float) $has === (float) $sent);
        }

        return $same ? $user : throw XPanelApiException::notKept($path)->afterWrite();
    }

    /**
     * A user read after a write, as the contract's client: one that cannot be read leaves the write done.
     *
     * @param array<string, mixed> $user
     * @throws ProviderException marked afterWrite()
     */
    private function written(array $user): ClientInfo
    {
        return ProviderException::afterwards(fn(): ClientInfo => $this->clientOf($user));
    }

    /**
     * The user read before a write on it: a failure of the read sent no write.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function before(string $name): array
    {
        return ProviderException::readBefore(fn(): array => self::found($this->client->user($name), $name));
    }

    /**
     * The user `$name`, or null when the panel has none.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function read(string $name): ?array
    {
        try {
            return self::found($this->client->user($name), $name);
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * The one user an answer about `$name` holds. The panel's database compares names whatever their case, so a user of
     * the owner's in capitals answers for its name in small letters: another's, its name taken (anothers()). Two rows
     * are a failure, and an answer without a user is none about one.
     *
     * @param array<mixed> $answer
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private static function found(array $answer, string $name): array
    {
        $users = array_values(array_filter(array_is_list($answer) ? Raw::objectsOf($answer) : [], static fn(array $row): bool => Raw::string($row, 'username') !== ''));
        $own = array_values(array_filter($users, static fn(array $user): bool => Raw::string($user, 'username') === $name));

        return match (true) {
            count($users) > 1 => throw XPanelApiException::twoByName(),
            $own !== [] => $own[0],
            $users !== [] && strcasecmp(Raw::string($users[0], 'username'), $name) === 0 => throw XPanelApiException::anothers(),
            default => throw new UnexpectedResponseException(200, 'an answer without the user asked for', hint: XPanelClient::HINT_NOT_API),
        };
    }

    /**
     * Every user of the panel.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function users(): array
    {
        $answer = $this->client->get('listuser');
        $users = Raw::objectsOf($answer);
        foreach ($users as $user) {
            if (Raw::string($user, 'username') === '' || !array_key_exists('multiuser', $user)) {
                throw new UnexpectedResponseException(200, 'a list of something else than users', hint: XPanelClient::HINT_NOT_API);
            }
        }
        if (!array_is_list($answer) || count($users) !== count($answer)) {
            throw new UnexpectedResponseException(200, 'an answer that is no list of users', hint: XPanelClient::HINT_NOT_API);
        }

        return $users;
    }

    /**
     * The names of those connected to the panel's direct SSH port now.
     *
     * @return list<string>
     * @throws ProviderException
     */
    private function online(): array
    {
        $answer = $this->client->get('online');
        if (!array_is_list($answer)) {
            throw new UnexpectedResponseException(200, 'an answer that is no list of connections', hint: XPanelClient::HINT_NOT_API);
        }

        return array_map(static fn(array $connection): string => Raw::string($connection, 'username'), Raw::objectsOf($answer));
    }

    /**
     * Whether the user is connected: true when the panel lists it. One it does not list may be connected through Dropbear,
     * which the list leaves out, so that is no "no" but null, as is a list that could not be had: the user itself was read.
     */
    private function isOnline(string $name): ?bool
    {
        try {
            return in_array($name, $this->online(), true) ? true : null;
        } catch (ProviderException) {
            return null;
        }
    }

    /** The plan's bytes in the panel's MB, to the byte: the panel keeps a part of one as it is sent. */
    private static function megabytes(int $bytes): string
    {
        $bytes = max(0, $bytes);
        $whole = intdiv($bytes, Traffic::MEGABYTE);
        $part = rtrim(substr(sprintf('%.8F', ($bytes % Traffic::MEGABYTE) / Traffic::MEGABYTE), 2), '0');

        return $part === '' ? (string) $whole : "{$whole}.{$part}";
    }

    /**
     * An amount of the panel's MB in bytes.
     *
     * @param array<string, mixed> $row
     * @throws XPanelApiException
     */
    private static function bytes(array $row, string $field): int
    {
        return (int) round(max(0.0, XPanelNumber::of($row, $field, self::MB_MOST)) * Traffic::MEGABYTE);
    }

    /** The comment, which carries the Telegram id, or that id alone; null for neither. */
    private static function note(ClientSpec $spec): ?string
    {
        $note = $spec->comment ?? ($spec->telegramId !== null ? (string) $spec->telegramId : null);

        return $note !== null ? mb_substr($note, 0, self::NOTE_MAX) : null;
    }

    /**
     * Whether the user is switched on: `active`, or stopped by the panel for what its own numbers say — its end has come,
     * or its traffic is used. One stopped that they do not explain (its counters set to zero on the panel, its end moved
     * there) has no account and would not start by itself: off, so that support sees it and can switch it on.
     *
     * @param array<string, mixed> $user
     */
    private static function isOn(array $user): bool
    {
        $status = Raw::string($user, 'status');
        if ($status === self::ACTIVE || $status === self::OFF) {
            return $status === self::ACTIVE;
        }
        $end = XPanelTerm::of($user)->deadline();
        $quota = self::bytes($user, 'traffic');

        return ($end !== null && $end->getTimestamp() <= now()->getTimestamp()) || ($quota > 0 && self::used($user) >= $quota);
    }

    /**
     * What the user used, in bytes: the panel's `total`, which it holds the quota to.
     *
     * @param array<string, mixed> $user
     */
    private static function used(array $user): int
    {
        return self::bytes(Raw::objectsOf($user['traffics'] ?? null)[0] ?? [], 'total');
    }

    /**
     * A user as the contract's client. The panel's `total` is what it holds the quota to; its two halves add up to it but
     * for rounding, so the total alone is given, as download.
     *
     * @param array<string, mixed> $user
     * @throws XPanelApiException for one whose end or numbers cannot be read
     */
    private function clientOf(array $user, ?bool $online = null): ClientInfo
    {
        return new ClientInfo(
            name: Raw::string($user, 'username'),
            enabled: self::isOn($user),
            downloadBytes: self::used($user),
            totalBytes: self::bytes($user, 'traffic'),
            expiry: XPanelTerm::of($user),
            online: $online,
            ipLimit: XPanelNumber::count($user, 'multiuser', self::CONNECTIONS_MOST),
            credentials: new Credentials(Raw::string($user, 'username'), Raw::string($user, 'password') !== '' ? Raw::string($user, 'password') : null),
        );
    }
}
