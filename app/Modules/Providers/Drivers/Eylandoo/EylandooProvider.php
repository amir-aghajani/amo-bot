<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Eylandoo;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;

/**
 * ProviderInterface for Eylandoo panels, on EylandooClient — the client of one server's panel, built by
 * EylandooDriver::connect().
 *
 * A client is a panel user, addressed by its username. The shop's inbounds are what a user is let into: OpenVPN, L2TP and
 * Cisco, a switch each and always listed (no route says whether the panel runs them), and every WireGuard instance and
 * sing-box inbound the key may give, keyed by its id — a rename keeps its key — and named to the panel as it is made. A
 * user is made on every node the key may give; an update leaves its protocols and nodes alone.
 *
 * The panel is closed and its reference leaves much unsaid, so a write is not taken for done on the panel's yes: after a
 * new user, an update, a switch, a new link and a traffic reset the user is read and held to what was asked — the quota
 * (EylandooQuota), the end (EylandooTerm), the device limit, the switch, another link, less traffic. A new user made
 * otherwise is deleted again, any other change is a failure after the write. A delete alone is taken at the panel's word.
 *
 * `is_active` is false for a user switched off by hand and may be for one out of time or traffic: where the answer does not
 * say `is_disabled` too, it cannot be told which of the two stopped a used-up user (switchOf(), clientOf()).
 */
final class EylandooProvider implements ProviderInterface
{
    private const USERS = '/api/v1/users';
    private const STATS = '/api/v1/users/stats';
    private const LIST = '/api/v1/users/list_all';

    /** A link's part that is a word, not a token: the folder before a name (`/subscribe/<name>`). */
    private const FOLDER = '/^[A-Z]?[a-z_-]+\z/';

    /** Names whose route is another than a user's: such a user could be made, never read. */
    private const ROUTES = ['stats', 'list_all'];

    /** A UUID: never a user's name in a link, but the secret of another panel's (Hiddify's). */
    private const UUID = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i';

    /** Where a letter and a digit follow each other, separators between them or not (looksDrawn()). */
    private const MIXED = '/[a-z](?=[_-]*[0-9])|[0-9](?=[_-]*[a-z])/i';

    /**
     * `max_clients` for no device limit: the panel takes 1 or more, documents no word for none and does not say its most.
     * As many or more is none, both ways: sent for a larger limit too (devicesOf()), and read back so (clientOf()).
     */
    private const NO_LIMIT = 100;

    /** The largest device limit there is on this panel (Capabilities::$mostDevices). */
    public const MOST_DEVICES = self::NO_LIMIT - 1;

    private const PORT_MOST = 65_535;

    /** The most a counter is read as, bytes: up and down together stay an integer. */
    private const BYTES_MOST = PHP_INT_MAX >> 1;

    /** The protocols a user is let into by a switch alone, by their inbound's key: the switch's name follows `enable_`. */
    private const PROTOCOLS = ['openvpn' => 'OpenVPN', 'l2tp' => 'L2TP', 'cisco' => 'Cisco'];

    /** The panel's default WireGuard, which has a switch of its own; the others are named in `wg_instances`. */
    private const DEFAULT_WIREGUARD = 'wg1';

    private const HINT_USER = "جواب پنل همه مشخصات کاربر را نداشت؛ پنل \u{2068}Eylandoo\u{2069} را به‌روز کنید و وضعیت کاربر را در پنل ببینید.";
    private const HINT_INBOUND = 'یکی از اینباندهای این پلن دیگر در پنل نیست یا به این کلید داده نشده؛ اینباندهای سرور را دوباره بخوانید و پلن را اصلاح کنید.';

    public function __construct(
        private readonly EylandooClient $client,
        private readonly PanelConnection $connection,
        /** The zone of the panel server's clock, which its dates are in. */
        private readonly \DateTimeZone $zone,
    ) {}

    /**
     * The key's own numbers with what it may give (allowed()): proves the address, the key and a panel new enough. Then,
     * where the key has a user, the first listed is read with its link as a sale reads one: a release that no longer says
     * a user's limits and term, or lists none of the users it counts, fails here, not after a customer paid. A list too
     * large to read proves nothing against it. No scopes of a key are documented, so that it may write is not proven.
     */
    public function testConnection(): void
    {
        if ($this->allowed()['users'] === 0) {
            return;
        }
        try {
            ['users' => $users, 'whole' => $whole] = $this->listed();
            if ($users === [] && $whole) {
                throw self::notUnderstood('a list without the users the panel counts');
            }
            $names = array_diff(array_column($users, 'username'), self::ROUTES);
            if ($names !== []) {
                $name = reset($names);
                $this->user($name);
                $this->linkOf($name);
            }
        } catch (ResponseTooLargeException|NotFoundException) {
            // Not read at once here, as in a sync; or a user deleted meanwhile.
        }
    }

    /** The panel's status route says that it is online and nothing more. */
    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('Eylandoo reports no host statistics.');
    }

    public function listInbounds(): array
    {
        $allowed = $this->allowed();
        $inbounds = [];
        foreach (self::PROTOCOLS as $key => $name) {
            $inbounds[] = new InboundInfo(key: $key, tag: $key, remark: $name, enabled: true, protocol: $key);
        }
        foreach ($allowed['wg'] as $id => $instance) {
            $inbounds[] = self::inbound("wg:{$id}", $instance, Raw::string($instance, 'name'), 'wireguard', 'port');
        }
        foreach ($allowed['sb'] as $id => $inbound) {
            $inbounds[] = self::inbound("sb:{$id}", $inbound, Raw::string($inbound, 'tag'), Raw::string($inbound, 'type'), 'listen_port');
        }

        return $inbounds;
    }

    /** Every user has a subscription link: the panel documents no switch for them. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    /**
     * What the key may give read first — the names of the inbounds, the nodes —, then one POST with every protocol's
     * switch said (the panel switches OpenVPN on when it is left out), and the user read and held to what was sent.
     *
     * To a reseller's key, the panel answers a name taken with a success and another name: that user is deleted again
     * and the name refused as taken. The main admin's gets a refusal in words the reference does not show, left to the
     * shop, which looks for the name. A user made switched on that is to be off is switched off right after, and taken
     * back when that fails.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        if ($inboundKeys === []) {
            throw new \InvalidArgumentException('An Eylandoo user needs a protocol: pass at least one inbound\'s key.');
        }
        if (in_array(strtolower($spec->name), self::ROUTES, true)) {
            throw EylandooApiException::taken(self::USERS, 'the name is one of the panel\'s own routes');
        }
        $allowed = ProviderException::readBefore($this->allowed(...));
        $access = self::accessOf(array_values(array_unique($inboundKeys)), $allowed);
        $quota = EylandooQuota::toPanel($spec->totalBytes);
        $devices = self::devicesOf($spec);
        $term = EylandooTerm::toPanel($spec->expiry, now()->toDateTimeImmutable(), $this->zone);

        $answer = $this->client->post(self::USERS, ['username' => $spec->name, 'max_clients' => $devices]
            + ($quota['data_limit'] !== null ? $quota : [])
            + array_filter($term, static fn(mixed $value): bool => $value !== null)
            + ($allowed['nodes'] !== [] ? ['nodes' => $allowed['nodes']] : [])
            + $access
            + self::notes($spec));
        $made = Raw::stringsOf($answer['created_users'] ?? null);
        if (count($made) !== 1) {
            throw (new UnexpectedResponseException(200, 'an answer without the user made', hint: self::HINT_USER))->afterWrite();
        }
        if ($made[0] !== $spec->name) {
            throw $this->remove($made[0])
                ? EylandooApiException::taken(self::USERS, "the name is taken; the panel offered \"{$made[0]}\"")
                : EylandooApiException::stray(self::USERS, $made[0]);
        }

        $user = ProviderException::afterwards(fn(): array => $this->user($spec->name));
        $other = self::differs($user, $quota, $devices, $term) ?? self::withheld($user, $access, $allowed['nodes']);
        if ($other !== null) {
            throw EylandooApiException::cutShort(self::USERS, $other, deleted: $this->remove($spec->name));
        }
        // One the answer says nothing of (used up already) is switched off all the same.
        if ($spec->enabled ? self::switchOf($user) === false : self::switchOf($user) !== false) {
            try {
                $user = $this->switched($user, $spec->enabled);
            } catch (ProviderException $e) {
                throw $this->remove($spec->name) ? $e->beforeWrite() : $e->afterWrite();
            }
        }

        return $this->clientOf($user, $spec->enabled, ProviderException::afterwards(fn(): string => $this->linkOf($spec->name)));
    }

    /**
     * One PUT between two reads, the second held to what was sent and, for what was not, to the first. The link is not
     * read: null here is "as it was". A term that is to wait for a connection again, for a user that has connected and
     * used traffic, is written as a deadline that far from now: only `reset_activation` makes it wait, and it empties the
     * traffic too. The shop takes that deadline for the term it sent (Capabilities::$wholeDays).
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $path = self::pathOf($spec->name);
        $before = ProviderException::readBefore(fn(): array => $this->user($spec->name));
        $quota = EylandooQuota::toPanel($spec->totalBytes);
        $devices = self::devicesOf($spec);
        $now = now()->toDateTimeImmutable();
        $again = $spec->expiry->pendingSeconds() !== null && EylandooTerm::hasConnected($before);
        $restarts = $again && array_sum(self::usage($before)) === 0;
        $term = EylandooTerm::toPanel($again && !$restarts ? EylandooTerm::startedNow($spec->expiry, $now) : $spec->expiry, $now, $this->zone, EylandooTerm::namesDayEnds($before));

        // The switch only where it changes: sent with a run-out user as it was read, the panel's own cut would become a
        // hand's. Raised limits switch a user on by themselves: one to be off is switched off once more below.
        $this->client->put($path, $quota + $term + ['max_clients' => $devices]
            + ($spec->enabled !== (self::switchOf($before) ?? false) ? ['is_disabled' => !$spec->enabled] : [])
            + ($restarts ? ['reset_activation' => true] : []) + self::notes($spec));

        $user = ProviderException::afterwards(fn(): array => $this->user($spec->name));
        $other = self::differs($user, $quota, $devices, $term);
        if ($other === null && $restarts && ($user['first_connection_at_iso'] ?? null) === $before['first_connection_at_iso']) {
            $other = 'end';
        }
        $other ??= self::reachChanged($before, $user);
        if ($other !== null) {
            throw EylandooApiException::notKept('PUT', $path, $other);
        }
        if (self::switchOf($user) === !$spec->enabled) {
            $user = ProviderException::afterwards(fn(): array => $this->switched($user, $spec->enabled));
        }

        return $this->clientOf($user, $spec->enabled);
    }

    /**
     * The subscription token revoked: a new link, read from the panel and held to be another; the old one dies at once.
     * Whether the secrets its configs carry change with it is not documented (EylandooDriver::capabilitiesOf()).
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        [$before, $was] = ProviderException::readBefore(fn(): array => [$this->user($name), $this->linkOf($name)]);
        $path = self::pathOf($name) . '/revoke';
        $this->client->post($path);

        return ProviderException::afterwards(function () use ($name, $before, $was, $path): ClientInfo {
            $user = $this->keptOff($name, $before);
            $link = $this->linkOf($name);

            return $link !== $was ? $this->clientOf($user, null, $link) : throw new EylandooApiException('POST', $path, 200, 'the subscription link did not change');
        });
    }

    /** The user read, then its switch written — once the panel does not say already that it is as asked. */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $user = ProviderException::readBefore(fn(): array => $this->user($name));
        if (self::switchOf($user) !== $enabled) {
            $this->switched($user, $enabled);
        }
    }

    /** The user read, so that one gone already is said so, then deleted: on the panel's word, not looked for after. */
    public function deleteClient(string $name): void
    {
        ProviderException::readBefore(fn(): array => $this->user($name));
        $this->client->delete(self::pathOf($name));
    }

    /** The user, and its subscription link from the route that gives it: two calls. */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        try {
            $user = $this->user($name);

            return $this->clientOf($user, null, $this->linkOf($name), $presence ? self::online($user) : null);
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * Every user of the panel's one, unpaged list, without its link (null: the list has none, and the shop keeps the one
     * it has). The reference shows only part of a row: one that does not say a user's limits, term, traffic and switch
     * is no reading of it, and the panel is then not listed at once — the shop asks for each service on its own, as it
     * does where the list is larger than this host reads.
     *
     * @throws UnsupportedOperationException when a row does not say all of a user, or the list is too large
     */
    public function listClients(): array
    {
        try {
            $users = $this->listed()['users'];
        } catch (ResponseTooLargeException) {
            throw new UnsupportedOperationException('Eylandoo answers its users in one list, which is larger than this host reads; its clients are read one by one.');
        }

        $clients = [];
        foreach ($users as $user) {
            if (!self::isTold($user)) {
                throw new UnsupportedOperationException('The Eylandoo panel lists its users without all of their limits; they are not read at once.');
            }
            $clients[] = $this->clientOf($user, null);
        }

        return $clients;
    }

    /**
     * A subscription link carries its user's name after its token (`/sub/<token>/<name>`): the panel is asked for the link
     * of the user named (mayBeOwn()), and only one with the same whole token is a match, never the name alone. An older
     * panel's link (`/sub/<name>?token=…`) claims nothing. A config is matched by its sing-box id or password in the
     * panel's list (configOwners()). Two users for one link are no claim.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $found = [];
        foreach ($link->pairs as [$token, $name]) {
            if (self::mayBeOwn($token, $name) && $this->hasToken($name, $token)) {
                $found[$name] = true;
            }
        }
        if ($found === [] && $link->credentials !== []) {
            $found = $this->configOwners($link);
        }

        return count($found) === 1 ? $this->findClient((string) array_key_first($found)) : null;
    }

    /**
     * Whether a link's last two parts may be this panel's token and username, asked before the name goes to the panel: the
     * last part of another panel's link may be its customer's secret (`/sub/<username>/<key>`, `/<path>/<id>`), so a name
     * that looks drawn is one only beside a token that does.
     */
    private static function mayBeOwn(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $name): bool
    {
        return strlen($token) >= ClientLink::MIN_LENGTH && preg_match(self::FOLDER, $token) !== 1
            && EylandooDriver::names()->allows($name) && !in_array(strtolower($name), self::ROUTES, true)
            && preg_match(self::UUID, $name) !== 1 && (self::looksDrawn($token) || !self::looksDrawn($name));
    }

    /** Whether a panel seems to have drawn a value at random: 16 characters or more, letters and digits mixed (MIXED). */
    private static function looksDrawn(#[\SensitiveParameter] string $value): bool
    {
        return strlen($value) >= 16 && preg_match_all(self::MIXED, $value) >= 3;
    }

    /**
     * The users whose sing-box id or password one of the link's configs carries, by name. A list that says neither of
     * anybody, or leaves resellers' users out, cannot say that a config is no one's.
     *
     * @return array<string, true>
     * @throws UnsupportedOperationException
     * @throws ProviderException
     */
    private function configOwners(ClientLink $link): array
    {
        ['users' => $users, 'whole' => $whole] = $this->listed();
        $found = [];
        $said = $users === [];
        foreach ($users as $user) {
            $said = $said || array_key_exists('singbox_uuid', $user) || array_key_exists('singbox_password', $user);
            if ($link->hasCredential(Raw::string($user, 'singbox_uuid'), Raw::string($user, 'singbox_password'))) {
                $found[$user['username']] = true;
            }
        }
        if ($found === [] && !($said && $whole)) {
            throw new UnsupportedOperationException('The Eylandoo panel does not list the sing-box id and password of every user; no user is found by a config.');
        }

        return $found;
    }

    /**
     * The user read, then its counters emptied — once it has used any — and read again: no less traffic than before is a
     * failure after the write. The panel switches a user back on with it: one that was off is switched off again.
     */
    public function resetClientTraffic(string $name): void
    {
        $before = ProviderException::readBefore(fn(): array => $this->user($name));
        $used = array_sum(self::usage($before));
        if ($used === 0) {
            return;
        }
        $path = self::pathOf($name) . '/reset_traffic';
        $this->client->post($path);
        $user = ProviderException::afterwards(fn(): array => $this->keptOff($name, $before));
        if (array_sum(self::usage($user)) >= $used) {
            throw EylandooApiException::notReset($path);
        }
    }

    /**
     * The share links of the user's sing-box inbounds, one per server of each; a server without one is left out, and
     * servers that all say none are not understood. Its WireGuard and OpenVPN files and its L2TP and Cisco logins are no
     * config links: the customer has them on the subscription link's page.
     */
    public function configsOf(string $name): array
    {
        $servers = [];
        foreach (self::rows($this->client->get(self::pathOf($name) . '/all_ovpn_links'), 'singbox_inbounds') as $inbound) {
            array_push($servers, ...self::rows($inbound, 'servers'));
        }
        $links = array_column($servers, 'share_link');
        if ($links === [] && $servers !== []) {
            throw self::notUnderstood('sing-box servers without a share link');
        }

        return ConfigLinks::clean($links);
    }

    /**
     * What the key may give: the WireGuard instances and sing-box inbounds by their ids, and its nodes' ids; and how many
     * users it has. A panel before `allowed_resources` — which takes the route for a user named "stats" — is too old for
     * the connector.
     *
     * @return array{wg: array<int, array<string, mixed>>, sb: array<int, array<string, mixed>>, nodes: list<int>, users: int}
     * @throws ProviderException
     */
    private function allowed(): array
    {
        try {
            $stats = $this->client->get(self::STATS);
        } catch (NotFoundException $e) {
            throw EylandooApiException::tooOld(self::STATS, "a panel without the stats route ({$e->getMessage()})");
        }
        $users = Raw::int($stats, 'total_users', -1);
        if ($users < 0) {
            throw new UnexpectedResponseException(200, 'an answer that is no summary of users', hint: EylandooClient::HINT_NOT_API);
        }
        if (!is_array($stats['allowed_resources'] ?? null)) {
            throw EylandooApiException::tooOld(self::STATS, 'a panel that does not say what the key may give');
        }
        $allowed = $stats['allowed_resources'];

        return [
            'wg' => self::byId($allowed, 'wg_instances', 'name'),
            'sb' => self::byId($allowed, 'singbox_inbounds', 'tag'),
            'nodes' => array_keys(self::byId($allowed, 'nodes')),
            'users' => $users,
        ];
    }

    /**
     * The rows under `$key` by their ids. One without an id of its own, or without the name it is given by (`$named`), is
     * not understood: left out, the shop would take an inbound for gone, or sell without a node.
     *
     * @param array<mixed> $allowed
     * @return array<int, array<string, mixed>>
     * @throws UnexpectedResponseException
     */
    private static function byId(array $allowed, string $key, ?string $named = null): array
    {
        $byId = [];
        foreach (self::rows($allowed, $key) as $row) {
            $id = Raw::int($row, 'id');
            if ($id <= 0 || isset($byId[$id]) || ($named !== null && Raw::string($row, $named) === '')) {
                throw self::notUnderstood("a row of {$key} without its id or name");
            }
            $byId[$id] = $row;
        }

        return $byId;
    }

    /**
     * The rows of the list an answer holds under `$key`, every item of it: one that is no object is not understood, never
     * left out.
     *
     * @param array<mixed> $answer
     * @return list<array<string, mixed>>
     * @throws UnexpectedResponseException
     */
    private static function rows(array $answer, string $key): array
    {
        $rows = PanelHttp::rows($answer, $key);

        return count($rows) === count($answer[$key] ?? []) ? $rows : throw self::notUnderstood("a list of {$key} with something else in it");
    }

    private static function notUnderstood(string $what): UnexpectedResponseException
    {
        return new UnexpectedResponseException(200, $what, hint: EylandooClient::HINT_NOT_API);
    }

    /** @param array<string, mixed> $row */
    private static function inbound(string $key, array $row, string $tag, string $protocol, string $port): InboundInfo
    {
        $name = Raw::string($row, 'display_name');
        $number = Raw::int($row, $port);

        return new InboundInfo(key: $key, tag: $tag, remark: $name !== '' ? $name : $tag, enabled: true, protocol: $protocol !== '' ? $protocol : null, port: $number > 0 && $number <= self::PORT_MOST ? $number : null);
    }

    /**
     * The access a plan's inbounds stand for, in the panel's fields, every switch said. An inbound the key may no longer
     * give is refused before anything is sent.
     *
     * @param list<string> $keys
     * @param array{wg: array<int, array<string, mixed>>, sb: array<int, array<string, mixed>>, nodes: list<int>, users: int} $allowed
     * @return array{enable_openvpn: bool, enable_l2tp: bool, enable_cisco: bool, enable_wg1: bool, wg_instances: list<string>, enable_singbox: bool, singbox_inbounds: list<string>}
     * @throws EylandooApiException
     */
    private static function accessOf(array $keys, array $allowed): array
    {
        $wireguards = [];
        $tags = [];
        foreach ($keys as $key) {
            if (isset(self::PROTOCOLS[$key])) {
                continue;
            }
            [$kind, $id] = explode(':', $key, 2) + [1 => ''];
            $row = $allowed[$kind === 'sb' ? 'sb' : 'wg'][(int) $id] ?? [];
            $name = match ($kind) {
                'wg' => Raw::string($row, 'name'),
                'sb' => Raw::string($row, 'tag'),
                default => '',
            };
            if ($name === '') {
                throw (new EylandooApiException('POST', self::USERS, 400, "the key may not give the inbound \"{$key}\"", self::HINT_INBOUND))->beforeWrite();
            }
            if ($kind === 'wg') {
                $wireguards[] = $name;
            } else {
                $tags[] = $name;
            }
        }

        return [
            'enable_openvpn' => in_array('openvpn', $keys, true),
            'enable_l2tp' => in_array('l2tp', $keys, true),
            'enable_cisco' => in_array('cisco', $keys, true),
            'enable_wg1' => in_array(self::DEFAULT_WIREGUARD, $wireguards, true),
            'wg_instances' => array_values(array_diff($wireguards, [self::DEFAULT_WIREGUARD])),
            'enable_singbox' => $tags !== [],
            'singbox_inbounds' => $tags,
        ];
    }

    /**
     * The first access asked for that the panel says the new user does not have (a reseller's key it is not allowed to);
     * null for none, or where it does not say. No node named is every node, as the maker's bot shows it.
     *
     * @param array<mixed> $user
     * @param list<int> $nodes
     * @param array{enable_openvpn: bool, enable_l2tp: bool, enable_cisco: bool, enable_wg1: bool, wg_instances: list<string>, enable_singbox: bool, singbox_inbounds: list<string>} $access
     */
    private static function withheld(array $user, array $access, array $nodes): ?string
    {
        foreach (['enable_openvpn', 'enable_l2tp', 'enable_cisco', 'enable_wg1', 'enable_singbox'] as $switch) {
            if ($access[$switch] && array_key_exists($switch, $user) && !Raw::bool($user, $switch)) {
                return "access ({$switch})";
            }
        }
        foreach (['allowed_wg_instances' => $access['wg_instances'], 'allowed_singbox_inbounds' => $access['singbox_inbounds']] as $list => $names) {
            if (is_array($user[$list] ?? null) && array_diff($names, Raw::stringsOf($user[$list])) !== []) {
                return "access ({$list})";
            }
        }
        $has = self::nodesOf($user);

        return $has !== null && $has !== [] && array_diff($nodes, $has) !== [] ? 'access (allowed_nodes)' : null;
    }

    /**
     * Which of a user's protocols, inbounds or nodes is another after a write that sent none of them; null for none, or
     * where either answer does not say.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function reachChanged(array $before, array $after): ?string
    {
        foreach (['enable_openvpn', 'enable_l2tp', 'enable_cisco', 'enable_wg1', 'enable_singbox'] as $switch) {
            if (array_key_exists($switch, $before) && array_key_exists($switch, $after) && Raw::bool($before, $switch) !== Raw::bool($after, $switch)) {
                return "access ({$switch})";
            }
        }
        foreach (['allowed_wg_instances', 'allowed_singbox_inbounds', 'allowed_nodes'] as $list) {
            if (array_key_exists($list, $before) && array_key_exists($list, $after)) {
                [$was, $is] = [Raw::stringsOf($before[$list]), Raw::stringsOf($after[$list])];
                if (array_diff($was, $is) !== [] || array_diff($is, $was) !== []) {
                    return "access ({$list})";
                }
            }
        }

        return null;
    }

    /**
     * The ids of the nodes a user may use (`allowed_nodes`: "1", or "node_1" in an older panel), [] for all of them; null
     * where the answer does not say, or names them otherwise.
     *
     * @param array<mixed> $user
     * @return list<int>|null
     */
    private static function nodesOf(array $user): ?array
    {
        if (!is_array($user['allowed_nodes'] ?? null)) {
            return null;
        }
        $ids = [];
        foreach (Raw::stringsOf($user['allowed_nodes']) as $node) {
            if ($node === 'main') {
                continue;
            }
            if (preg_match('/^(?:node_)?(\d+)\z/', $node, $id) !== 1) {
                return null;
            }
            $ids[] = (int) $id[1];
        }

        return $ids;
    }

    /**
     * Which limit of the user's is not what was sent (a quota: as the panel keeps it, rounded up); null for none. A device
     * limit the answer leaves out is not held.
     *
     * @param array<mixed> $user
     * @param array{data_limit: int|float|null, data_limit_unit: string} $quota
     * @param array{activation_type: string, expiry_date_str?: string|null, pending_activation_days?: int} $term
     */
    private static function differs(array $user, array $quota, int $devices, array $term): ?string
    {
        return match (true) {
            EylandooQuota::fromPanel($user) !== EylandooQuota::fromPanel($quota) => 'quota',
            is_numeric($user['max_clients'] ?? null) && (float) $user['max_clients'] !== (float) $devices => 'device limit',
            !EylandooTerm::isKept($term, $user) => 'end',
            default => null,
        };
    }

    /**
     * The user `$name`: an answer that names another, or does not say all of a user, is a failure. A 404 in words the
     * reference does not show is a missing user only once the panel's list, whole, says so.
     *
     * @phpstan-impure
     * @return array<string, mixed>
     * @throws NotFoundException
     * @throws ProviderException
     */
    private function user(string $name): array
    {
        try {
            $user = Raw::objectOf($this->client->get(self::pathOf($name)));
        } catch (EylandooApiException $e) {
            throw $e->httpStatus === 404 && $this->isUnlisted($name) ? new NotFoundException("Eylandoo has no user \"{$name}\": {$e->panelMessage}", 0, $e) : $e;
        }

        return ($user['username'] ?? null) === $name && self::isTold($user) ? $user : throw new UnexpectedResponseException(200, 'an answer without the user asked for, or without all of its limits', hint: self::HINT_USER);
    }

    /**
     * Whether an answer says all the shop reads of a user: quota, term, traffic and switch.
     *
     * @param array<mixed> $user
     */
    private static function isTold(array $user): bool
    {
        return EylandooQuota::fromPanel($user) !== null
            && EylandooTerm::isTold($user)
            && self::counters($user) !== null
            && (is_bool($user['is_active'] ?? null) || is_bool($user['is_disabled'] ?? null));
    }

    /**
     * The user's subscription link as its customer gets it: the panel's — made absolute against its address when it is
     * not —, or the server's own prefix before its token and name (`/sub/<token>/<name>`; an older panel's
     * `/sub/<name>?token=…`).
     *
     * @param bool $claimed The name is out of a customer's link, so it may be a secret: masked in a failure
     * @throws ProviderException
     */
    private function linkOf(string $name, bool $claimed = false): string
    {
        $url = Raw::string($this->client->get(self::pathOf($name) . '/sub', $claimed ? $name : null), 'sub_url');
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($path === '' || $path === '/') {
            throw new UnexpectedResponseException(200, 'an answer without the subscription link', hint: self::HINT_USER);
        }
        if ($this->connection->subscriptionUrl === null) {
            return preg_match('#^https?://#i', $url) === 1 ? $url : $this->connection->origin() . '/' . ltrim($url, '/');
        }
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $own = array_slice(explode('/', trim($path, '/')), $query !== '' ? -1 : -2);

        return $this->connection->subscriptionUrl . '/' . implode('/', $own) . ($query !== '' ? "?{$query}" : '');
    }

    /**
     * Whether the user `$name`'s own subscription link is `…/<$token>/<$name>`. One with its token in the query (an older
     * panel's) is no match: what stands before the name there is a folder every user shares.
     */
    private function hasToken(string $name, #[\SensitiveParameter] string $token): bool
    {
        try {
            $own = $this->linkOf($name, claimed: true);

            return !str_contains($own, '?') && in_array([$token, $name], ClientLink::find($own)->pairs ?? [], true);
        } catch (NotFoundException) {
            return false;
        }
    }

    /**
     * The panel's list, in each shape its reference and its maker's bot show: a reseller's `users`; the main admin's
     * `users`, `main_admin_users` or `main_admin.users`, with each reseller's own in `sub_admins[].users`. Anything else
     * is not understood, never an empty panel — nor is a row without its username, which would hide a user that is there.
     * `whole`: whether every reseller's users came with it.
     *
     * @return array{users: list<non-empty-array<string, mixed>&array{username: non-empty-string}>, whole: bool}
     * @throws ProviderException
     */
    private function listed(): array
    {
        $answer = $this->client->get(self::LIST);
        $rows = match (true) {
            array_key_exists('main_admin_users', $answer) => self::rows($answer, 'main_admin_users'),
            is_array($answer['main_admin'] ?? null) => self::rows($answer['main_admin'], 'users'),
            default => self::rows($answer, 'users'),
        };
        $whole = true;
        foreach (array_key_exists('sub_admins', $answer) ? self::rows($answer, 'sub_admins') : [] as $reseller) {
            $has = array_key_exists('users', $reseller);
            $whole = $whole && $has;
            array_push($rows, ...($has ? self::rows($reseller, 'users') : []));
        }
        $users = [];
        foreach ($rows as $row) {
            $name = $row['username'] ?? null;
            $users[] = is_string($name) && $name !== '' ? ['username' => $name] + $row : throw self::notUnderstood('a listed user without its username');
        }

        return ['users' => $users, 'whole' => $whole];
    }

    /** Whether the panel's list, whole, is without the user. */
    private function isUnlisted(string $name): bool
    {
        ['users' => $users, 'whole' => $whole] = $this->listed();

        return $whole && !in_array($name, array_column($users, 'username'), true);
    }

    /**
     * The user (`$before`, as last read) switched as asked, read after and held to it, and to the limits and the reach it
     * had, which are not sent; a panel that shows it otherwise is a failure after the write.
     *
     * @param array<string, mixed> $before
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function switched(array $before, bool $enabled): array
    {
        $name = Raw::string($before, 'username');
        $path = self::pathOf($name);
        $this->client->put($path, ['is_disabled' => !$enabled]);
        $user = ProviderException::afterwards(fn(): array => $this->user($name));

        $other = match (true) {
            self::switchOf($user) === !$enabled => 'switch',
            EylandooQuota::fromPanel($user) !== EylandooQuota::fromPanel($before) => 'quota',
            ($user['max_clients'] ?? null) != ($before['max_clients'] ?? null) => 'device limit',
            !EylandooTerm::isSame($before, $user) => 'end',
            default => self::reachChanged($before, $user),
        };

        return $other === null ? $user : throw EylandooApiException::notKept('PUT', $path, $other);
    }

    /**
     * The user after a write that may have switched it back on: switched off again when it was off before.
     *
     * @param array<string, mixed> $before
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function keptOff(string $name, array $before): array
    {
        $user = $this->user($name);

        return self::switchOf($before) === false && self::switchOf($user) !== false ? $this->switched($user, enabled: false) : $user;
    }

    /** Delete a user just made; whether nothing of it is left. */
    private function remove(string $name): bool
    {
        try {
            $this->client->delete(self::pathOf($name));
        } catch (NotFoundException) {
            return true;
        } catch (ProviderException) {
            return false;
        }

        return true;
    }

    /**
     * Whether a person left the user switched on: `is_disabled` where the panel says it, else `is_active`. The reference
     * shows `is_disabled` only as a field that is sent, so an answer may be without it; `is_active` false is then a hand's
     * doing only for a user with time and traffic left: of one used up it says nothing (null).
     *
     * @param array<string, mixed> $user
     */
    private static function switchOf(array $user): ?bool
    {
        return match (true) {
            is_bool($user['is_disabled'] ?? null) => !$user['is_disabled'],
            Raw::bool($user, 'is_active') => true,
            default => self::isUsedUp($user) ? null : false,
        };
    }

    /**
     * Whether the user is out of time or traffic, by the panel's word or its own numbers.
     *
     * @param array<string, mixed> $user
     */
    private static function isUsedUp(array $user): bool
    {
        $quota = EylandooQuota::fromPanel($user) ?? 0;
        $left = $user['remaining_days'] ?? null;
        $expired = is_bool($user['is_expired'] ?? null) ? $user['is_expired'] : is_numeric($left) && $left <= 0;

        return $expired || Raw::bool($user, 'is_data_limited') || ($quota > 0 && array_sum(self::usage($user)) >= $quota);
    }

    /**
     * The user as the contract's client; `$link` null: not read. `$enabled` is the switch just written, for a user whose
     * answer does not say it (switchOf() null). Without it such a user is off, never on: one support switched off must
     * not read as running, and the shop takes a used-up client that reads off for one its panel stopped
     * (ProvisioningService::usedUp()).
     *
     * @param array<string, mixed> $user
     */
    private function clientOf(array $user, ?bool $enabled, ?string $link = null, ?bool $online = null): ClientInfo
    {
        [$up, $down] = self::usage($user);
        $devices = $user['max_clients'] ?? null;

        return new ClientInfo(
            name: Raw::string($user, 'username'),
            enabled: self::switchOf($user) ?? $enabled ?? false,
            uploadBytes: $up,
            downloadBytes: $down,
            totalBytes: EylandooQuota::fromPanel($user) ?? 0,
            expiry: EylandooTerm::fromPanel($user, $this->zone),
            subscriptionUrl: $link,
            online: $online,
            ipLimit: match (true) {
                !is_numeric($devices) || $devices < 0 => null,
                $devices >= self::NO_LIMIT => 0,
                default => (int) $devices,
            },
        );
    }

    /**
     * The traffic of a user (isTold()), up and down.
     *
     * @param array<string, mixed> $user
     * @return array{int, int}
     */
    private static function usage(array $user): array
    {
        return self::counters($user) ?? throw self::notUnderstood('a user without its traffic');
    }

    /**
     * A user's traffic, up and down, adding up to the panel's own total where it says one: what its quota is held to.
     * Null where the answer says neither the total nor both parts, each a number from 0 to BYTES_MOST.
     *
     * @param array<mixed> $user
     * @return array{int, int}|null
     */
    private static function counters(array $user): ?array
    {
        $counter = static function (string $key) use ($user): ?int {
            $bytes = $user[$key] ?? null;

            return is_numeric($bytes) && $bytes >= 0 && $bytes <= self::BYTES_MOST ? (int) $bytes : null;
        };
        [$up, $down, $total] = [$counter('upload_bytes'), $counter('download_bytes'), $counter('total_traffic_bytes')];
        if ($total === null) {
            return $up !== null && $down !== null ? [$up, $down] : null;
        }
        $up = min($up ?? 0, $total);

        return [$up, $total - $up];
    }

    /** @param array<string, mixed> $user */
    private static function online(array $user): ?bool
    {
        return array_key_exists('is_online', $user) ? Raw::bool($user, 'is_online') : null;
    }

    /**
     * The `max_clients` of a client. A limit past MOST_DEVICES is no limit: never fewer devices than sold, and never a
     * refusal — it would come after what the shop writes first, a traffic reset.
     */
    private static function devicesOf(ClientSpec $spec): int
    {
        return $spec->ipLimit > 0 && $spec->ipLimit <= self::MOST_DEVICES ? $spec->ipLimit : self::NO_LIMIT;
    }

    /**
     * The comment (which carries the Telegram id) as the user's note; no comment leaves the panel's alone.
     *
     * @return array{notes?: string}
     */
    private static function notes(ClientSpec $spec): array
    {
        return $spec->comment !== null ? ['notes' => $spec->comment] : [];
    }

    private static function pathOf(string $name): string
    {
        return self::USERS . '/' . rawurlencode($name);
    }
}
