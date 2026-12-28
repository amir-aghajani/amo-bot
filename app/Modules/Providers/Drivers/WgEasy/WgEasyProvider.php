<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgEasy;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\MarzbanFamily;
use App\Modules\Providers\Support\Raw;
use App\Modules\Providers\Support\UserPages;
use Psr\Log\LoggerInterface;

/**
 * ProviderInterface for wg-easy panels (WgEasyClient::FLOOR and later), on WgEasyClient — the client of one server's
 * panel, built by WgEasyDriver::connect().
 *
 * wg-easy is one WireGuard interface with its clients, each a key pair with an address of its own: a server is sold
 * whole, and a client is one device's. It holds a client to an end date and to nothing else: **no traffic limit** — one
 * asked for is refused before anything is sent —, no limit of devices, no term from the first connection — written as
 * the deadline that far from now. Its customer gets the client's file (configsOf()); there is no subscription link, and
 * no released version renews a client's keys.
 *
 * **A name is not unique there**, nor is a client addressed by it: the panel's routes take its id. So each call looks
 * the name up in the panel's list, matched whole here; a new client is refused by the shop itself where the name is
 * there, and two by one name are a failure, never a guess.
 *
 * **A write is confirmed by the list, never by its answer**, which is `{"success": true}` alone — to a client the panel
 * does not have too, as it answers an admin. So a client is read before every write, and read back after it.
 *
 * **The panel's row is not WireGuard's word.** Every write is kept in the panel's database first and handed to WireGuard
 * after (its saveConfig()); when that fails — one client's bad address stops it for all — the row stays as written. What
 * WireGuard has shows in the count: the list gives a number to a client it has, 0 to a new one, and null to one it has
 * not. So a client is on here when WireGuard has it (connected()), whatever its row says, and a write is done when both
 * say so (keeps()).
 *
 * Its traffic is WireGuard's own count, which the panel keeps nowhere: it starts from zero whenever the panel's
 * container, its host or its interface restarts and whenever the client is switched off, and one switched off or ended
 * has none. The panel switches a client that ended off by itself, within a minute, and says so in no other way.
 */
final class WgEasyProvider implements ProviderInterface
{
    private const CLIENTS = '/api/client';

    /** The most clients master's list gives at once; the released versions give every one. */
    private const PAGE_SIZE = 100;

    /** The most pages one listing reads (50,000 clients), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 500;

    /** How recent a client's last handshake must be to count it online: WireGuard renews one at least every two minutes. */
    private const ONLINE_WINDOW_SECONDS = 180;

    /** How far ahead a new client's deadline is put when it has passed: master makes none already ended. */
    private const SOONEST_SECONDS = 120;

    /** The names the panel takes for no client, nor in its filter: JavaScript's own. */
    private const RESERVED = ['__proto__', 'constructor', 'prototype'];

    /** What the connection test filters the clients by: no part of any one's name or address. */
    private const NOBODY = 'connection test: no client is called this';

    /** What is kept of each client the panel lists: all that is read of one, a fraction of its row. */
    private const LISTED = ['id' => true, 'name' => true, 'enabled' => true, 'expiresAt' => true, 'transferRx' => true, 'transferTx' => true, 'latestHandshakeAt' => true];

    /** From how many free bits a network's addresses are not counted: more clients than any panel has. */
    private const HUGE_BITS = 32;

    /** The bytes of a client's file without what its settings bring: its keys, addresses, words and line breaks. */
    private const FILE_FRAME = 346;

    /** The bytes about a parameter's value: « = », a name of two letters and a line break. */
    private const PARAMETER_FRAME = 6;

    /** What 15.2 and 15.3 show of a client that is its secret: never sent back. */
    private const SECRETS = ['privateKey' => true, 'preSharedKey' => true];

    /** The line of a client's file with its private key, 32 bytes in base64. */
    private const KEY = '/^PrivateKey\s*=\s*[A-Za-z0-9+\/]{43}=\s*$/m';

    /** The most clients one warning names. */
    private const NAMED_MOST = 10;

    public function __construct(
        private readonly WgEasyClient $client,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The panel's interface, which its admin alone may read: another site's JSON does not look so, a wrong password and a
     * user who is no admin are refused, and wg-easy 14 answers it in words of its own (WgEasyClient). `jC` in it came
     * with 15.2, the release the shop needs: the version itself is told by `/api/information` alone, which the panel
     * fails to answer while it cannot reach GitHub. Then the list of clients, in the shape every call reads, asked for a
     * name none has (NOBODY): a released panel gives all that match, whatever page is asked. And the settings every new
     * client starts with: where they alone make its file longer than the shop carries, each sale would end in a client
     * made, its file refused and the client deleted (fileLength()).
     */
    public function testConnection(): void
    {
        $interface = $this->client->get('/api/admin/interface');
        if (Raw::string($interface, 'name') === '' || Raw::string($interface, 'publicKey') === '' || Raw::string($interface, 'ipv4Cidr') === '') {
            throw new UnexpectedResponseException(200, 'an answer that is not wg-easy\'s', hint: WgEasyClient::HINT_NOT_API);
        }
        if (!array_key_exists('jC', $interface)) {
            throw WgEasyApiException::tooOld(WgEasyClient::FLOOR);
        }
        $this->client->clients(self::CLIENTS, ['filter' => self::NOBODY, 'page' => 1, 'pageSize' => 1]);
        $defaults = $this->client->get('/api/admin/userconfig');
        $length = self::fileLength($interface, $defaults, amnezia: true);
        if ($length > ConfigFile::TEXT_MOST && $this->isPlain()) {
            $length = self::fileLength($interface, $defaults, amnezia: false);
        }
        if ($length > ConfigFile::TEXT_MOST) {
            throw WgEasyApiException::filesTooLong($length, ConfigFile::TEXT_MOST);
        }
    }

    /** The panel reads neither its host's load nor its memory. */
    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('wg-easy reports no host statistics.');
    }

    /** One interface, sold whole. */
    public function listInbounds(): array
    {
        return [];
    }

    /** The panel has no subscription links: its customers get their file (configsOf()). */
    public function servesSubscriptions(): bool
    {
        return false;
    }

    /**
     * The name looked up — one client by it or several, it is taken — and the network's room (withRoom()), then one POST
     * of the name and the end, which are all the panel takes: a client wanted off is switched off next, and taken back
     * when that is refused. The list then says what was made: of two made by one name at once the one made first keeps it
     * (alone()), and one with another end than was sent is taken back (cutShort()).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        self::unlimited($spec);
        if (ProviderException::readBefore(fn(): array => $this->byName($spec->name)) !== []) {
            throw WgEasyApiException::taken($spec->name);
        }
        if (in_array($spec->name, self::RESERVED, true)) {
            throw WgEasyApiException::reservedName();
        }
        ProviderException::readBefore($this->withRoom(...));

        $deadline = $spec->expiry->endFrom(now()->getTimestamp());
        $deadline = $deadline === null ? null : max($deadline, now()->getTimestamp() + self::SOONEST_SECONDS);
        $id = Raw::int($this->client->post(self::CLIENTS, ['name' => $spec->name, 'expiresAt' => self::written($deadline)]), 'clientId');
        if ($id <= 0) {
            throw (new UnexpectedResponseException(200, 'an answer without the client made', hint: WgEasyClient::HINT_NOT_API))->afterWrite();
        }
        if (!$spec->enabled) {
            MarzbanFamily::switchedOff(fn(): array => $this->client->post(self::path($id) . '/disable'), fn() => $this->drop($id, $spec->name));
        }

        $client = $this->alone($id, $spec->name);
        if (!self::keeps($client, $deadline, $spec->enabled)) {
            throw $this->cutShort($id, $spec->name, self::endOf($client) === $deadline);
        }

        return self::clientOf($client);
    }

    /**
     * The client read whole, then posted back whole, its end and its switch alone changed: the panel takes no part of a
     * client, and what the shop does not know of it — a release's new fields too — goes back as it was read. Its keys and
     * address stay, and its count too while it stays on. One whose new end has passed is sent switched off, as the panel
     * itself would have it within the minute: master refuses it on.
     *
     * One the panel has switched on that WireGuard has not (a write before this one, never applied) was read as off, and
     * a change that is no switch is asked for as it was read: nobody switched it off, so it goes on.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        self::unlimited($spec);
        [$id, $whole, $unapplied] = ProviderException::readBefore(function () use ($spec): array {
            $listed = $this->existing($spec->name);
            $id = Raw::int($listed, 'id');
            $whole = $this->client->get(self::path($id));
            if (Raw::string($whole, 'name') !== $spec->name) {
                throw new UnexpectedResponseException(200, 'an answer that is not the client asked for', hint: WgEasyClient::HINT_NOT_API);
            }

            return [$id, $whole, Raw::bool($listed, 'enabled') && !self::connected($listed)];
        });

        $deadline = $spec->expiry->endFrom(now()->getTimestamp());
        $enabled = ($spec->enabled || $unapplied) && !self::passed($deadline);
        $this->client->post(self::path($id), ['expiresAt' => self::written($deadline), 'enabled' => $enabled] + array_diff_key($whole, self::SECRETS));
        $client = $this->readBack($id, $spec->name);
        self::hold($client, $deadline, $enabled);

        return self::clientOf($client);
    }

    /** No released wg-easy renews a client's keys: its master has a route for it, not out yet. */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        throw new UnsupportedOperationException('wg-easy does not renew a client\'s keys.');
    }

    /**
     * The client read, then switched (switchTo()) — once its row and WireGuard are not both as asked already: a switch the
     * panel kept and never applied is sent again, which has it try once more. One that ended is off by the panel's own
     * hand, which refuses to switch it on: nothing is sent, its end says the rest, and its renewal switches it on.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $before = ProviderException::readBefore(fn(): array => $this->existing($name));
        if ((Raw::bool($before, 'enabled') === $enabled && self::connected($before) === $enabled) || ($enabled && self::passed(self::endOf($before)))) {
            return;
        }

        $this->switchTo($before, $enabled);
    }

    /**
     * The client read — the panel says that it deleted one it does not have as well —, then deleted (drop()); its address
     * is free at once.
     *
     * One WireGuard has is switched off first, and seen to be gone from it: deleted at once on a panel that fails to tell
     * WireGuard, it would stay connected with no row left to see it by. Such a panel keeps it, on as it was, and the
     * delete fails (switchTo()). It also puts right a panel that failed because of this very client: one switched off is
     * left out of what WireGuard is told.
     */
    public function deleteClient(string $name): void
    {
        $before = ProviderException::readBefore(fn(): array => $this->existing($name));
        if (self::connected($before)) {
            $this->switchTo($before, false);
        }

        $this->drop(Raw::int($before, 'id'), $name);
    }

    /** Presence comes with the client (online()). */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $client = $this->named($name);
        $this->warnOfUnapplied($client === null ? [] : [$client]);

        return $client === null ? null : self::clientOf($client, $presence ? self::online($client) : null);
    }

    /**
     * Every client of the panel. Those that share a name are left out: the sync then asks for the name on its own, and is
     * told what is wrong (named()).
     */
    public function listClients(): array
    {
        $clients = $shared = $unapplied = [];
        foreach ($this->clients() as $client) {
            if (self::connected($client) !== Raw::bool($client, 'enabled')) {
                $unapplied[] = $client;
            }
            $name = Raw::string($client, 'name');
            if (isset($clients[$name])) {
                $shared[$name] = true;
            }
            $clients[$name] = self::clientOf($client);
        }

        $this->warnOfUnapplied($unapplied);

        return array_values(array_diff_key($clients, $shared));
    }

    /** A client has no link, and a link pasted by a customer is none of this panel's. */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        return null;
    }

    /**
     * Nothing to do but to see that the client is there: the panel has no route that zeroes a count, and here a count
     * holds no one to anything — no client has a traffic limit. A client switched off and on would start from zero, but
     * its customer would be cut off for it, for good if the second call failed. One that ended has no count already, and
     * its renewal starts a new one.
     */
    public function resetClientTraffic(string $name): void
    {
        ProviderException::readBefore(fn(): array => $this->existing($name));
    }

    /**
     * The client's file as the panel writes it, WireGuard's or — on a panel that runs it — AmneziaWG's: the one config it
     * has. One without its private key, whose device made the key itself, or too long to carry, is a failure: a customer
     * is never handed nothing, nor a file that does not connect.
     */
    public function configsOf(string $name): array
    {
        $path = self::path(Raw::int($this->existing($name), 'id')) . '/configuration';
        $text = $this->client->file($path);
        if (preg_match(self::KEY, $text) !== 1) {
            throw WgEasyApiException::noKey($path);
        }

        return [ConfigFile::line("{$name}.conf", $text) ?? throw WgEasyApiException::fileNotCarried($path)];
    }

    /** @throws WgEasyApiException for a client with a traffic limit, before anything is sent */
    private static function unlimited(ClientSpec $spec): void
    {
        if ($spec->totalBytes > 0) {
            throw WgEasyApiException::noQuota();
        }
    }

    /**
     * The one client by that name.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function existing(string $name): array
    {
        return $this->named($name) ?? throw self::missing($name);
    }

    /**
     * The client `$name`, or null when the panel has none.
     *
     * @return array<string, mixed>|null
     * @throws WgEasyApiException when two have the name
     * @throws ProviderException
     */
    private function named(string $name): ?array
    {
        $found = $this->byName($name);

        return count($found) > 1 ? throw WgEasyApiException::twoByName() : $found[0] ?? null;
    }

    /**
     * Every client by that name. The panel's filter looks for the words anywhere in a name or an address, whatever their
     * case, so every match is held to the name asked. It folds the case of Latin letters alone: a name with any other is
     * looked for among them all, or one with a capital would seem gone; and so is one of RESERVED, which it refuses.
     *
     * @return list<array<string, mixed>>
     * @throws ProviderException
     */
    private function byName(string $name): array
    {
        $found = [];
        $filters = preg_match('/^[\x21-\x7E]+\z/', $name) === 1 && !in_array($name, self::RESERVED, true);
        foreach ($this->clients($filters ? ['filter' => $name] : []) as $client) {
            if (Raw::string($client, 'name') === $name) {
                $found[] = $client;
            }
        }

        return $found;
    }

    /**
     * Every client the panel lists for `$filter`, each held to being one, with what is LISTED of it. Master's pages are
     * read one after another (UserPages), the oldest first, so one made meanwhile moves no other across pages; UserPages
     * counts them by a name, which here may be shared: each goes by its id.
     *
     * @param array<string, string> $filter
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past MAX_PAGES
     * @throws ProviderException
     */
    private function clients(array $filter = []): \Generator
    {
        return UserPages::each('wg-easy', self::PAGE_SIZE, self::MAX_PAGES, function (int $offset, int $size) use ($filter): array {
            $page = $this->client->clients(self::CLIENTS, $filter + ['sortBy' => 'createdAt', 'sort' => 'asc', 'page' => intdiv($offset, $size) + 1, 'pageSize' => $size]);
            $users = array_map(static fn(array $client): array => ['username' => '#' . self::idOf($client)] + array_intersect_key($client, self::LISTED), $page['clients']);

            return ['users' => $users] + ($page['total'] !== null ? ['total' => $page['total']] : []);
        });
    }

    /**
     * Switches the client `$before`, as it was just read, on or off, and holds it to that (hold()). What the list says
     * then counts, whatever the call answered: the panel may fail once WireGuard took the change (its firewall's rules).
     *
     * A switch that was not made is taken out of the panel's row again: the panel writes it down before it hands it to
     * WireGuard, and one left there takes effect with the next change that gets through, long after the shop said that
     * nothing changed. Not on a client that ended: the panel switches that one off itself, and on no more.
     *
     * @param array<string, mixed> $before
     * @throws NotFoundException when it was deleted meanwhile
     * @throws ProviderException
     */
    private function switchTo(array $before, bool $enabled): void
    {
        [$id, $name, $deadline] = [Raw::int($before, 'id'), Raw::string($before, 'name'), self::endOf($before)];
        $failure = null;
        try {
            $this->flip($id, $enabled);
        } catch (ProviderException $failure) {
            if (!$failure->mayHaveBeenDone()) {
                throw $failure;
            }
        }

        try {
            self::hold($this->readBack($id, $name), $deadline, $enabled);
        } catch (NotFoundException $e) {
            throw $e;
        } catch (ProviderException $e) {
            if (Raw::bool($before, 'enabled') !== $enabled && !self::passed($deadline)) {
                $this->switchBack($id, $name, !$enabled);
            }

            throw $failure ?? $e;
        }
    }

    /**
     * The client's row put back as it was before a switch that failed. One try: the failure of the switch is what is
     * told. While WireGuard takes no change the panel fails at this one too, once it is written down: the list then says
     * whether the client is back, its row and WireGuard both — a switch WireGuard took unseen leaves the two apart.
     */
    private function switchBack(int $id, string $name, bool $enabled): void
    {
        try {
            $this->flip($id, $enabled);
        } catch (ProviderException $e) {
            try {
                $client = $this->readBack($id, $name);
                $back = Raw::bool($client, 'enabled') === $enabled && self::connected($client) === $enabled;
            } catch (ProviderException) {
                $back = false;
            }
            if (!$back) {
                $this->logger->error('Client {name} on wg-easy could not be switched {to} again after a switch that failed; look at its switch in the panel, which takes effect with the panel\'s next change that works: {reason}', ['name' => $name, 'to' => $enabled ? 'on' : 'off', 'reason' => $e->getMessage()]);
            }
        }
    }

    /** @throws ProviderException */
    private function flip(int $id, bool $enabled): void
    {
        $this->client->post(self::path($id) . ($enabled ? '/enable' : '/disable'));
    }

    /**
     * Deletes the client `$id`. The panel deletes its row before it tells WireGuard and answers an error when that fails:
     * a delete that may have been done is looked for, and one whose client is gone from the list was. The caller sees to
     * it that WireGuard has the client no more, or that nobody was given its file.
     *
     * @throws ProviderException when it is there still, or the list does not say
     */
    private function drop(int $id, string $name): void
    {
        try {
            $this->client->delete(self::path($id));
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone()) {
                throw $e;
            }
            try {
                $this->readBack($id, $name);
            } catch (NotFoundException) {
                return;
            } catch (ProviderException) {
                // The list does not say: the delete's own failure is what is told.
            }

            throw $e;
        }
    }

    /**
     * The client just made, as the panel lists it, its name its alone — or another's first: a sale of the same name at
     * the same moment found it free as this one did. The one with the lower id keeps it; the other takes its own back,
     * and its name is taken. One it cannot take back, or a look that fails, leaves it there: a failure after the write.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function alone(int $id, string $name): array
    {
        $ids = ProviderException::afterwards(fn(): array => array_column($this->byName($name), null, 'id'));
        $client = $ids[$id] ?? throw (new UnexpectedResponseException(200, 'a list without the client just made', hint: WgEasyClient::HINT_NOT_API))->afterWrite();
        if (min(array_keys($ids)) === $id) {
            return $client;
        }

        try {
            $this->drop($id, $name);
        } catch (ProviderException) {
            throw WgEasyApiException::twoByName()->afterWrite();
        }

        throw WgEasyApiException::taken($name);
    }

    /**
     * The client `$id` as the panel lists it once a write on it was taken: a read that fails is a failure after the
     * write. One that is not there any more is gone, whatever the panel said of the write.
     *
     * @return array<string, mixed>
     * @throws NotFoundException
     * @throws ProviderException
     */
    private function readBack(int $id, string $name): array
    {
        $ids = ProviderException::afterwards(fn(): array => array_column($this->byName($name), null, 'id'));

        return $ids[$id] ?? throw self::missing($name);
    }

    /**
     * The refusal of a client just made with another end or switch than was sent, once it is deleted again: nothing of
     * it is left. One the panel will not delete is there still, a failure after the write. `$sameEnd`: it was the switch
     * that was not kept, which for a new client means that WireGuard was not told.
     */
    private function cutShort(int $id, string $name, bool $sameEnd): WgEasyApiException
    {
        try {
            $this->drop($id, $name);
        } catch (ProviderException) {
            return ($sameEnd ? WgEasyApiException::notApplied(self::CLIENTS) : WgEasyApiException::notKept(self::CLIENTS))->afterWrite();
        }

        return ($sameEnd ? WgEasyApiException::notApplied(self::CLIENTS) : WgEasyApiException::notKept(self::CLIENTS, deleted: true))->beforeWrite();
    }

    /**
     * Whether the panel has the client's end and switch as they were sent, and WireGuard the client accordingly; one that
     * ended since is off by the panel's own hand, or about to be.
     *
     * @param array<string, mixed> $client
     */
    private static function keeps(array $client, ?int $deadline, bool $enabled): bool
    {
        return self::endOf($client) === $deadline && ((Raw::bool($client, 'enabled') === $enabled && self::connected($client) === $enabled) || ($enabled && self::passed($deadline)));
    }

    /**
     * Holds a client read back to what a write sent it (keeps()).
     *
     * @param array<string, mixed> $client
     * @throws WgEasyApiException after the write
     */
    private static function hold(array $client, ?int $deadline, bool $enabled): void
    {
        if (!self::keeps($client, $deadline, $enabled)) {
            $path = self::path(Raw::int($client, 'id'));
            $written = self::endOf($client) === $deadline && Raw::bool($client, 'enabled') === $enabled;

            throw ($written ? WgEasyApiException::notApplied($path) : WgEasyApiException::notKept($path))->afterWrite();
        }
    }

    /**
     * Whether WireGuard has the client: the panel counts the traffic of those it has alone, from 0.
     *
     * @param array<string, mixed> $client
     */
    private static function connected(array $client): bool
    {
        return ($client['transferRx'] ?? null) !== null;
    }

    /**
     * Says in the log which of `$clients` the panel's rows and WireGuard disagree about: the shop shows such a service as
     * it was sold, and no one would be told.
     *
     * @param list<array<string, mixed>> $clients
     */
    private function warnOfUnapplied(array $clients): void
    {
        foreach (['switched on in wg-easy, but WireGuard does not have them: they cannot connect' => true, 'switched off in wg-easy, but WireGuard has them still: they stay connected' => false] as $what => $on) {
            $names = [];
            foreach ($clients as $client) {
                if (Raw::bool($client, 'enabled') === $on && self::connected($client) !== $on) {
                    $names[] = Raw::string($client, 'name');
                }
            }
            if ($names !== []) {
                $this->logger->warning('{count} client(s) ' . $what . ' ({names}). Look at the clients\' Server Allowed IPs and the log of the panel\'s container', ['count' => count($names), 'names' => implode(', ', array_slice($names, 0, self::NAMED_MOST))]);
            }
        }
    }

    /**
     * Refuses a new client on a network without an address left for it: on v15 the panel fails at one with no more than a
     * 500, once its buyer has paid. Its clients are counted, the ones switched off too: each holds an address. A released
     * panel gives its whole list for that: one larger than this host's memory holds is not counted, and stops no sale —
     * the panel makes no client on a full network.
     *
     * @throws ProviderException
     */
    private function withRoom(): void
    {
        $interface = $this->client->get('/api/admin/interface');
        $room = min(self::room(Raw::string($interface, 'ipv4Cidr'), 32), self::room(Raw::string($interface, 'ipv6Cidr'), 128));
        if ($room === PHP_INT_MAX) {
            return;
        }
        try {
            $total = $this->client->clients(self::CLIENTS, ['page' => 1, 'pageSize' => 1])['total'] ?? 0;
        } catch (ResponseTooLargeException) {
            return;
        }
        if ($total >= $room) {
            throw WgEasyApiException::full($room);
        }
    }

    /**
     * How many clients a network has addresses for: all of its own but its first, its last and the server's. The largest
     * number for one too large to matter, and for one that is not read.
     */
    private static function room(string $cidr, int $bits): int
    {
        $free = preg_match('~/(\d{1,3})\z~', $cidr, $prefix) === 1 ? $bits - (int) $prefix[1] : $bits;

        return $free >= self::HUGE_BITS ? PHP_INT_MAX : max(0, 2 ** max(0, $free) - 3);
    }

    /**
     * Whether the panel says that it runs plain WireGuard. Only `/api/information` tells, which v15 fails to answer while
     * it cannot reach GitHub: no word is not one, and AmneziaWG's settings are then counted.
     */
    private function isPlain(): bool
    {
        try {
            return ($this->client->get('/api/information')['isAwg'] ?? null) === false;
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * About how long the file of a client made now is, in bytes: what every one has, and the settings of the interface and
     * of new clients that go into it: AmneziaWG's only where the panel runs it (`$amnezia`), which writes none into a plain
     * WireGuard file, though it keeps what was filled in before.
     *
     * @param array<string, mixed> $interface
     * @param array<string, mixed> $defaults
     */
    private static function fileLength(array $interface, array $defaults, bool $amnezia): int
    {
        $length = self::FILE_FRAME + strlen(Raw::string($defaults, 'host'))
            + strlen(implode(', ', Raw::stringsOf($defaults['defaultAllowedIps'] ?? null))) + strlen(implode(', ', Raw::stringsOf($defaults['defaultDns'] ?? null)));
        if (!$amnezia) {
            return $length;
        }
        foreach ([[$interface, ['s1', 's2', 's3', 's4', 'h1', 'h2', 'h3', 'h4', 'headerProtectionKey']], [$defaults, ['defaultJC', 'defaultJMin', 'defaultJMax', 'defaultI1', 'defaultI2', 'defaultI3', 'defaultI4', 'defaultI5']]] as [$from, $keys]) {
            foreach ($keys as $key) {
                $value = Raw::string($from, $key);
                // «I1 = …» and its line break.
                $length += $value === '' ? 0 : strlen($value) + self::PARAMETER_FRAME;
            }
        }

        return $length;
    }

    /** @param array<string, mixed> $client */
    private static function clientOf(array $client, ?bool $online = null): ClientInfo
    {
        $deadline = self::endOf($client);

        return new ClientInfo(
            name: Raw::string($client, 'name'),
            enabled: self::connected($client),
            // What the interface received is what the customer sent.
            uploadBytes: max(0, Raw::int($client, 'transferRx')),
            downloadBytes: max(0, Raw::int($client, 'transferTx')),
            expiry: $deadline === null ? Expiry::never() : Expiry::at(new \DateTimeImmutable("@{$deadline}")),
            online: $online,
            lastOnlineAt: Raw::moment($client['latestHandshakeAt'] ?? null),
        );
    }

    /** @param array<string, mixed> $client */
    private static function online(array $client): bool
    {
        $seen = Raw::moment($client['latestHandshakeAt'] ?? null);

        return self::connected($client) && $seen !== null && $seen->getTimestamp() >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS;
    }

    /**
     * When the client ends, in unix seconds; null for never. One the panel cannot read ends nothing there.
     *
     * @param array<string, mixed> $client
     */
    private static function endOf(array $client): ?int
    {
        return Raw::moment($client['expiresAt'] ?? null)?->getTimestamp();
    }

    /** An end as the panel's own page writes one (JavaScript's toISOString()), in UTC. */
    private static function written(?int $deadline): ?string
    {
        return $deadline === null ? null : gmdate('Y-m-d\TH:i:s.000\Z', $deadline);
    }

    private static function passed(?int $deadline): bool
    {
        return $deadline !== null && $deadline <= now()->getTimestamp();
    }

    /**
     * A listed client's id, which every route about it takes; an object without one, a name, a switch, an end and a count
     * is no client, and is never read as one that is off or has no end.
     *
     * @param array<string, mixed> $client
     * @throws UnexpectedResponseException
     */
    private static function idOf(array $client): int
    {
        $id = $client['id'] ?? null;
        if (!is_int($id) || $id <= 0 || !is_string($client['name'] ?? null) || !is_bool($client['enabled'] ?? null) || !array_key_exists('expiresAt', $client) || !array_key_exists('transferRx', $client)) {
            throw new UnexpectedResponseException(200, 'a client without its id, name, switch, end or count', hint: WgEasyClient::HINT_NOT_API);
        }

        return $id;
    }

    private static function path(int $id): string
    {
        return self::CLIENTS . '/' . $id;
    }

    private static function missing(string $name): NotFoundException
    {
        return new NotFoundException("wg-easy has no client \"{$name}\".");
    }
}
