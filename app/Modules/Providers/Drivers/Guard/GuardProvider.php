<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Guard;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\Raw;

/**
 * ProviderInterface for Guard panels (ErfJab's Go panel; the older GuardCore is another API), on GuardClient — the client
 * of one server's panel, built by GuardDriver::connect().
 *
 * A client is a Guard subscription, found by its username (lower case; the contract's `name`) through the list's
 * `usernames` filter — its answer held to the one name asked, never guessed from — and written through the bulk routes,
 * which name it in `usernames`; each write reads it first, so a missing one is the contract's NotFoundException. The
 * shop's inbounds are Guard's services: a subscription takes several at once, named as it is made, and an update leaves
 * them as they are. A seller's key sees only the services given to it and its own subscriptions. The term is Guard's
 * `limit_expire`: a deadline in unix seconds, 0 for none, or a negative term — its "on hold" — counted from the first
 * use; the quota is `limit_usage` in bytes, 0 or null for none; the traffic used is the lifetime's less what resets
 * wiped. Guard keeps no device limit: ClientSpec::$ipLimit is not sent.
 *
 * `enabled` is a person's switch: Guard tells a subscription out of time or traffic by its numbers. Its subscription
 * link is `subscription_link` (`<prefix>/<tag>/<access key>`, made absolute against the panel's origin when it is not),
 * or the server's own prefix before the access key. Revoking it gives a new access key: every link handed out before
 * stops working — but not its configs, which carry its `server_key`, unchanged (GuardDriver::capabilitiesOf()). Its
 * configs are the links the admin API gives for it that carry that key (configsOf()).
 */
final class GuardProvider implements ProviderInterface
{
    /** The most rows a list answers at once (its `limit`). */
    private const PAGE_SIZE = 100;

    /** The most pages one listing reads (50,000 rows), so a misbehaving panel cannot keep a sync paging forever. */
    private const MAX_PAGES = 500;

    /** The rows a lookup by name asks for, the panel's most: the one asked for among names it matched by a part. */
    private const LOOKUP_SIZE = 100;

    /**
     * The order a lookup by name lists its rows in — by name, as the dashboard's own lookup asks —: a name sorts before
     * every name that starts with it, so a filter matching by a part brings the one asked for ahead of those (amir_10,
     * amir_11 …) — though not of names that only end with it.
     */
    private const BY_NAME = ['sort_by' => 'username', 'sort_dir' => 'asc'];

    /**
     * The order the subscriptions are listed in, oldest first — the dashboard's own sort key (`created_at`, which its
     * list sorts either way) —, so a subscription made meanwhile lands on the last page and moves no row across pages.
     */
    private const OLDEST_FIRST = ['sort_by' => 'created_at', 'sort_dir' => 'asc'];

    private const SUBSCRIPTIONS = '/api/subscriptions';
    private const SERVICES = '/api/services';

    /** How recently Guard must have seen a subscription's traffic to count it online — its dashboard's window. */
    private const ONLINE_WINDOW_SECONDS = 120;

    /** What a subscription link's access key looks like: 32 hex digits. */
    private const ACCESS_KEY = '/^[0-9a-f]{32}$/D';

    /** How far the panel's clock may be from the shop's when a deadline already past comes back as the moment it was written. */
    private const CLOCK_SLACK = 300;

    private const HINT_ADMIN = "پنل به این ادمین اجازه دسترسی نداد؛ شاید ادمین در پنل غیرفعال است. کلید \u{2068}API\u{2069} یا نام کاربری و رمز یک ادمین فعال را بدهید.";
    private const HINT_FILTER = "پنل فهرست اشتراک‌ها را به نامی که خواسته شد محدود نکرد؛ نسخه پنل باید \u{2068}Guard\u{2069} تازه باشد، نه \u{2068}GuardCore\u{2069} قدیمی.";
    private const HINT_TWO = 'پنل برای یک نام کاربری دو اشتراک نشان داد؛ اشتراک‌های این نام را در پنل بررسی کنید.';
    private const HINT_ANSWER = 'پنل در جواب، اشتراکی را که خواسته شد نیاورد؛ وضعیت آن را در پنل بررسی کنید.';

    public function __construct(
        private readonly GuardClient $client,
        private readonly PanelConnection $connection,
    ) {}

    /**
     * The admin the key or sign-in is (GET /api/admins/current, which any admin may read): proves the credentials, and
     * that the address answers as Guard. A 403 there is an admin the panel will not serve.
     */
    public function testConnection(): void
    {
        try {
            $admin = $this->client->get(GuardClient::CURRENT);
        } catch (GuardApiException $e) {
            throw $e->httpStatus === 403 ? AuthenticationException::insufficientScope($e->panelMessage, self::HINT_ADMIN) : $e;
        }
        if (Raw::string($admin, 'username') === '') {
            throw new UnexpectedResponseException(200, 'an answer that is no admin', hint: GuardClient::HINT_NOT_API);
        }
    }

    /** Guard reports no host statistics: user counts alone. */
    public function status(): PanelStatus
    {
        throw new UnsupportedOperationException('Guard reports no host statistics.');
    }

    /** Every service the admin may give (a seller's: those given to it), keyed by its id and titled by its name. */
    public function listInbounds(): array
    {
        $inbounds = [];
        foreach ($this->rows(self::SERVICES) as $service) {
            $id = Raw::int($service, 'id');
            if ($id <= 0) {
                continue;
            }
            $name = Raw::string($service, 'name') !== '' ? Raw::string($service, 'name') : "#{$id}";
            $inbounds[] = new InboundInfo(key: (string) $id, tag: $name, remark: $name, enabled: true);
        }

        return $inbounds;
    }

    /** Guard has no switch for its subscription links: every subscription it answers about carries one. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    /**
     * One POST of one subscription: its services, quota (left out for none), term (left out for none) and contact. Guard
     * makes it switched on — its create takes no switch —, so one kept off is switched off right after; a failure then is
     * one after the write. The answer is held to the limits sent, as an update's is: one the panel made with others (a
     * seller's cap) is less than its customer paid for, and is taken back (cutShort()).
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        $services = [];
        foreach (array_unique($inboundKeys) as $key) {
            $services[] = filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: throw new \InvalidArgumentException("A Guard service's key is its id, not \"{$key}\".");
        }
        if ($services === []) {
            throw new \InvalidArgumentException('A Guard subscription is served through services: pass at least one service\'s id.');
        }

        $expire = self::expireOf($spec->expiry);
        $made = $this->client->post(self::SUBSCRIPTIONS, [
            'username' => $spec->name,
            'services' => $services,
        ] + ($spec->totalBytes > 0 ? ['limit_usage' => $spec->totalBytes] : []) + ($expire !== 0 ? ['limit_expire' => $expire] : [])
            + ($spec->telegramId !== null ? ['telegram_id' => (string) $spec->telegramId] : []) + self::note($spec));
        $subscription = self::written($made, $spec->name);
        if (!self::keeps($subscription, max(0, $spec->totalBytes), $expire)) {
            throw $this->cutShort($spec->name);
        }

        if (!$spec->enabled) {
            try {
                $subscription = $this->switched($spec->name, enabled: false);
            } catch (ProviderException $e) {
                // Made all the same — even where the switch-off's own failure (a sign-in again before it) sent nothing.
                throw $e->afterWrite();
            }
        }

        return $this->clientOf($subscription, null);
    }

    /**
     * The subscription read, then one PUT of its quota (0 for none), its term (0 for none; a term from the first use goes
     * back on hold), its switch, its comment and — where it changes — its Telegram id. Never its name, access key,
     * services or owner. The answer is held to what was sent: other limits are a failure after the write.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $before = $this->subscriptionBefore($spec->name);
        $quota = max(0, $spec->totalBytes);
        $expire = self::expireOf($spec->expiry);

        $after = self::written($this->client->put(self::SUBSCRIPTIONS, [
            'usernames' => [$spec->name],
            'limit_usage' => $quota,
            'limit_expire' => $expire,
            'enabled' => $spec->enabled,
        ] + self::note($spec) + self::telegram($spec, $before)), $spec->name);
        if (!self::keeps($after, $quota, $expire)) {
            throw GuardApiException::notKept('PUT', self::SUBSCRIPTIONS)->afterWrite();
        }

        return $this->clientOf($after, null);
    }

    /**
     * Its access key revoked: a new one — a new link —; every link handed out before stops working. Its `server_key`, and
     * so its configs, stay as they were: no admin route renews it.
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $before = Raw::string($this->subscriptionBefore($name), 'access_key');
        $path = self::SUBSCRIPTIONS . '/revoke';
        $after = self::written($this->client->post($path, ['usernames' => [$name]]), $name);
        if ($before !== '' && Raw::string($after, 'access_key') === $before) {
            throw (new GuardApiException('POST', $path, 200, 'the access key did not change'))->afterWrite();
        }

        return $this->clientOf($after, null);
    }

    /** The subscription read, then switched — once it is not as asked already. */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        if (Raw::bool($this->subscriptionBefore($name), 'enabled', true) === $enabled) {
            return;
        }

        $this->switched($name, $enabled);
    }

    /** The subscription read, then deleted by the bulk route, which names it in its body. Guard keeps it as deleted. */
    public function deleteClient(string $name): void
    {
        $this->subscriptionBefore($name);
        $this->client->delete(self::SUBSCRIPTIONS, ['usernames' => [$name]]);
    }

    /** Presence comes with the subscription: traffic seen within Guard's own window. */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        $subscription = $this->subscription($name);

        return $subscription === null ? null : $this->clientOf($subscription, $presence ? self::online($subscription) : null);
    }

    /**
     * Every subscription (rows()), a client each. A panel past MAX_PAGES is not listed at once: the sync then asks for
     * each service on its own.
     *
     * @throws UnsupportedOperationException past MAX_PAGES
     */
    public function listClients(): array
    {
        $clients = [];
        foreach ($this->rows(self::SUBSCRIPTIONS, self::OLDEST_FIRST) as $subscription) {
            $name = Raw::string($subscription, 'username');
            if ($name !== '' && !isset($clients[$name])) {
                $clients[$name] = $this->clientOf($subscription, null);
            }
        }

        return array_values($clients);
    }

    /**
     * A subscription link's access key (32 hex digits, its last part) or a config's credentials, matched against every
     * subscription in one pass: its `access_key`, and its `server_key` — whole, and as a UUID when it is 32 hex digits.
     * Every match is gathered: one by its access key wins over any by a config's key, and two at the same strength are
     * no claim (null) — a config another subscription's key shares would hand over another customer's service. The public
     * routes of a link are never asked: the address in a customer's link is not the server's.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        $keys = array_values(array_filter(array_map(strtolower(...), $link->tokens), static fn(string $token): bool => preg_match(self::ACCESS_KEY, $token) === 1));
        if ($keys === [] && $link->credentials === []) {
            return null;
        }

        $byKey = [];
        $byConfig = [];
        foreach ($this->rows(self::SUBSCRIPTIONS, self::OLDEST_FIRST) as $subscription) {
            if (in_array(strtolower(Raw::string($subscription, 'access_key')), $keys, true)) {
                $byKey[self::rowKey($subscription)] = $subscription;
            } elseif ($link->hasCredential(...self::configKeys($subscription))) {
                $byConfig[self::rowKey($subscription)] = $subscription;
            }
        }
        $found = $byKey !== [] ? $byKey : $byConfig;

        return count($found) === 1 ? $this->clientOf(reset($found), null) : null;
    }

    /** The subscription read, then its usage reset — once it has used any: what resets wiped grows to its lifetime's. */
    public function resetClientTraffic(string $name): void
    {
        if (self::used($this->subscriptionBefore($name)) === 0) {
            return;
        }

        self::written($this->client->post(self::SUBSCRIPTIONS . '/reset', ['usernames' => [$name]]), $name);
    }

    /**
     * The subscription read (its `server_key`), then its config links as the admin API gives them (GET
     * /api/subscriptions/{username}/links, each item's `link`): only those that carry its `server_key` (carries()), of
     * any scheme — an owner's "statistic configs", notices on an address no one connects to under a random id, are mixed
     * in. An older Guard without the route answers it with its dashboard: such a panel gives no configs
     * (UnsupportedOperationException), which says nothing against the server. Untested on a live panel: the route and
     * its answer are as Guard's own description (its doc.json) gives them.
     */
    public function configsOf(string $name): array
    {
        $subscription = $this->subscription($name) ?? throw new NotFoundException("Guard has no subscription \"{$name}\".");
        try {
            $answer = $this->client->getIfServed(self::SUBSCRIPTIONS . '/' . rawurlencode($name) . '/links');
        } catch (GuardApiException $e) {
            // The route's 404 is the subscription deleted meanwhile only once the list says so too.
            throw $e->httpStatus === 404 && $this->subscription($name) === null ? new NotFoundException("Guard has no subscription \"{$name}\": {$e->panelMessage}", 0, $e) : $e;
        }
        if ($answer === null) {
            throw new UnsupportedOperationException('The Guard panel answered the route of a subscription\'s config links with its dashboard: a Guard before that route gives no configs. Update Guard to deliver configs.');
        }
        if (!array_key_exists('links', $answer)) {
            throw new UnexpectedResponseException(200, 'an answer without the links', hint: GuardClient::HINT_NOT_API);
        }

        $keys = self::configKeys($subscription);

        return ConfigLinks::clean(array_filter(Raw::stringsOf(array_column(Raw::objectsOf($answer['links']), 'link')), static fn(string $link): bool => self::carries($link, $keys)));
    }

    /**
     * The subscription `$name`, or null when the panel has none: the list filtered to it, matched exactly here — a filter
     * that matches more (part of a name) brings the one asked for among others, listed by name (BY_NAME). None among
     * every row the filter matched is none; none on a page short of them (a filter the panel did not apply, a page
     * without its rows), or two by that name, a failure, never a guess — one about this answer alone, which marks no
     * server down (GuardApiException).
     *
     * @phpstan-impure
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function subscription(string $name): ?array
    {
        $answer = $this->client->get(self::SUBSCRIPTIONS, ['usernames' => $name, 'limit' => self::LOOKUP_SIZE] + self::BY_NAME);
        $rows = self::items($answer);
        $named = [];
        foreach ($rows as $row) {
            if (Raw::string($row, 'username') === $name) {
                $named[self::rowKey($row)] = $row;
            }
        }
        if (count($named) > 1) {
            throw new GuardApiException('GET', self::SUBSCRIPTIONS, 200, 'two subscriptions by the one name asked for', self::HINT_TWO);
        }
        if ($named === [] && Raw::int($answer, 'total') > count($rows)) {
            throw new GuardApiException('GET', self::SUBSCRIPTIONS, 200, 'a list of more subscriptions than the one asked for', self::HINT_FILTER);
        }

        return $named === [] ? null : reset($named);
    }

    /**
     * The subscription `$name`, read before a write on it: a failure of the read sent no write
     * (ProviderException::readBefore()).
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function subscriptionBefore(string $name): array
    {
        return ProviderException::readBefore(fn(): array => $this->subscription($name) ?? throw new NotFoundException("Guard has no subscription \"{$name}\"."));
    }

    /**
     * The subscription switched on or off by its bulk route, held to the switch it answers with.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function switched(string $name, bool $enabled): array
    {
        $path = self::SUBSCRIPTIONS . '/' . ($enabled ? 'enable' : 'disable');
        $subscription = self::written($this->client->post($path, ['usernames' => [$name]]), $name);

        return Raw::bool($subscription, 'enabled', true) === $enabled ? $subscription : throw (new GuardApiException('POST', $path, 200, 'the subscription is not switched as asked'))->afterWrite();
    }

    /**
     * Every row of a list route (`{items, page, limit, total}`) once, PAGE_SIZE asked at a time by page (from 1) in
     * `$order` (query parameters; none: the panel's), until as many rows as the total the answer reports were given, or
     * an empty page — a row shifted onto the next page is not counted twice. A first page without rows beside a total, a
     * page of rows all given already (a panel that does not page) or more than MAX_PAGES end it: the list is not read at
     * once — a list read as none would disable every service, or count every client gone.
     *
     * @param array<string, string> $order
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException
     * @throws ProviderException
     */
    private function rows(string $path, array $order = []): \Generator
    {
        $seen = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $answer = $this->client->get($path, ['page' => $page, 'limit' => self::PAGE_SIZE] + $order);
            $rows = self::items($answer);
            $total = Raw::int($answer, 'total');
            if ($rows === [] && $page === 1 && $total > 0) {
                throw new UnsupportedOperationException(sprintf('The Guard panel answered the first page of %s without rows beside a total of %d; the list is not read at once.', $path, $total));
            }
            $fresh = 0;
            foreach ($rows as $row) {
                $key = self::rowKey($row);
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $fresh++;

                    yield $row;
                }
            }
            if ($rows === [] || count($seen) >= $total) {
                return;
            }
            if ($fresh === 0) {
                throw new UnsupportedOperationException(sprintf('The Guard panel answered page %d of %s with rows it had given already; the list is not read at once.', $page, $path));
            }
        }

        throw new UnsupportedOperationException(sprintf('The Guard panel lists more than %d rows at %s; they are not read at once.', self::MAX_PAGES * self::PAGE_SIZE, $path));
    }

    /**
     * What tells a row of a list apart: its id, else its name — a subscription's or a service's.
     *
     * @param array<string, mixed> $row
     */
    private static function rowKey(array $row): string
    {
        $id = Raw::string($row, 'id');
        $name = Raw::string($row, 'username') !== '' ? Raw::string($row, 'username') : Raw::string($row, 'name');

        return match (true) {
            $id !== '' => "#{$id}",
            $name !== '' => "@{$name}",
            default => (string) json_encode($row),
        };
    }

    /**
     * The rows of a list's answer — none for Go's null list, at any total: a page past the last one. One without its list
     * and total is no list of Guard's — an older GuardCore's, something in front of the panel —: read as none, a client
     * would count as deleted.
     *
     * @param array<mixed> $answer
     * @return list<array<string, mixed>>
     * @throws UnexpectedResponseException
     */
    private static function items(array $answer): array
    {
        $items = $answer['items'] ?? null;
        $total = $answer['total'] ?? null;
        if (is_numeric($total) && (is_array($items) && array_is_list($items) || ($items === null && array_key_exists('items', $answer)))) {
            return Raw::objectsOf($items ?? []);
        }

        throw new UnexpectedResponseException(200, 'a list without its items', hint: GuardClient::HINT_NOT_API);
    }

    /**
     * The subscription `$name` in a write's answer (a list of the subscriptions it wrote); one without it is a failure
     * after the write.
     *
     * @param array<mixed> $answer
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    private static function written(array $answer, string $name): array
    {
        foreach (Raw::objectsOf(array_is_list($answer) ? $answer : [$answer]) as $subscription) {
            if (Raw::string($subscription, 'username') === $name) {
                return $subscription;
            }
        }

        throw (new UnexpectedResponseException(200, 'an answer without the subscription written', hint: self::HINT_ANSWER))->afterWrite();
    }

    /** A term as Guard's `limit_expire`: a deadline's unix seconds, a term from the first use negative, none 0. */
    private static function expireOf(Expiry $expiry): int
    {
        $pending = $expiry->pendingSeconds();

        return match (true) {
            $pending !== null => -$pending,
            $expiry->deadline() !== null => $expiry->deadline()->getTimestamp(),
            default => 0,
        };
    }

    /**
     * Whether a subscription a write answered with has the quota and the term (`limit_expire`) that were sent.
     *
     * @param array<string, mixed> $subscription
     */
    private static function keeps(array $subscription, int $quota, int $expire): bool
    {
        return self::quota($subscription) === $quota && self::kept($expire, Raw::int($subscription, 'limit_expire'));
    }

    /**
     * The refusal of a subscription just made with other limits than were sent, once it is deleted again: nothing of it is
     * left (ProviderException::beforeWrite()). One the panel will not delete is there still, a failure after the write.
     */
    private function cutShort(string $name): GuardApiException
    {
        try {
            $this->client->delete(self::SUBSCRIPTIONS, ['usernames' => [$name]]);
        } catch (ProviderException) {
            return GuardApiException::notKept('POST', self::SUBSCRIPTIONS)->afterWrite();
        }

        return GuardApiException::notKept('POST', self::SUBSCRIPTIONS, deleted: true)->beforeWrite();
    }

    /**
     * Whether the panel kept the term `$sent` as `$back`: as it was sent, or — a deadline already past — as a moment not
     * after now (ProvisioningService reads such a term back so).
     */
    private static function kept(int $sent, int $back): bool
    {
        $now = now()->getTimestamp();

        return $back === $sent || ($sent > 0 && $sent <= $now && $back > 0 && $back <= $now + self::CLOCK_SLACK);
    }

    /**
     * The comment (which carries the Telegram id) as the subscription's note; no comment leaves the panel's alone.
     *
     * @return array{note?: string}
     */
    private static function note(ClientSpec $spec): array
    {
        return $spec->comment !== null ? ['note' => $spec->comment] : [];
    }

    /**
     * The Telegram id as the shop has it, sent only where it changes — cleared for a customer without one only where the
     * subscription has one —: a service handed to another customer keeps no trace of the one before.
     *
     * @param array<string, mixed> $subscription
     * @return array{telegram_id?: string}
     */
    private static function telegram(ClientSpec $spec, array $subscription): array
    {
        $wanted = $spec->telegramId !== null ? (string) $spec->telegramId : '';

        return Raw::string($subscription, 'telegram_id') === $wanted ? [] : ['telegram_id' => $wanted];
    }

    /**
     * The subscription as the contract's client. Guard counts one total, reported as download (the shop adds the two).
     *
     * @param array<string, mixed> $subscription
     */
    private function clientOf(array $subscription, ?bool $online): ClientInfo
    {
        $expire = Raw::int($subscription, 'limit_expire');

        return new ClientInfo(
            name: Raw::string($subscription, 'username'),
            enabled: Raw::bool($subscription, 'enabled', true),
            downloadBytes: self::used($subscription),
            totalBytes: self::quota($subscription),
            expiry: match (true) {
                $expire > 0 => Expiry::at(new \DateTimeImmutable('@' . $expire)),
                $expire < 0 => Expiry::afterFirstUse(-$expire),
                default => Expiry::never(),
            },
            subscriptionUrl: $this->linkOf($subscription),
            online: $online,
            lastOnlineAt: self::moment($subscription['last_online_at'] ?? null),
        );
    }

    /**
     * The traffic the subscription used, in bytes: its lifetime's less what resets wiped.
     *
     * @param array<string, mixed> $subscription
     */
    private static function used(array $subscription): int
    {
        return max(0, Raw::int($subscription, 'total_usage') - Raw::int($subscription, 'reset_usage'));
    }

    /**
     * The subscription's quota in bytes: 0 — or null, Guard's own word for it — is none.
     *
     * @param array<string, mixed> $subscription
     */
    private static function quota(array $subscription): int
    {
        return max(0, Raw::int($subscription, 'limit_usage'));
    }

    /**
     * Whether Guard saw the subscription's traffic within its window.
     *
     * @param array<string, mixed> $subscription
     */
    private static function online(array $subscription): bool
    {
        $seen = self::moment($subscription['last_online_at'] ?? null);

        return $seen !== null && $seen->getTimestamp() >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS;
    }

    /** A moment Guard wrote; null for none — null, empty, or Go's zero time (0001-01-01). */
    private static function moment(mixed $value): ?\DateTimeImmutable
    {
        $at = Raw::moment($value);

        return $at !== null && $at->getTimestamp() > 0 ? $at : null;
    }

    /**
     * The link the customer gets: the server's own prefix before the subscription's access key when one is set, or the
     * panel's `subscription_link` — absolute; one that is not is made so against the panel's origin, as its dashboard
     * makes it.
     *
     * @param array<string, mixed> $subscription
     */
    private function linkOf(array $subscription): ?string
    {
        $link = Raw::string($subscription, 'subscription_link');
        if ($this->connection->subscriptionUrl !== null) {
            $key = Raw::string($subscription, 'access_key');
            $key = $key !== '' ? $key : basename((string) parse_url($link, PHP_URL_PATH));

            return $key !== '' ? $this->connection->subscriptionUrl . '/' . rawurlencode($key) : null;
        }
        if ($link === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $link) === 1) {
            return $link;
        }

        return $this->connection->origin() . '/' . ltrim($link, '/');
    }

    /**
     * What a config of the subscription carries: its `server_key`, and as a UUID too when it is 32 hex digits.
     *
     * @param array<string, mixed> $subscription
     * @return list<string>
     */
    private static function configKeys(array $subscription): array
    {
        $key = Raw::string($subscription, 'server_key');
        $hex = strtolower(str_replace('-', '', $key));

        return preg_match(self::ACCESS_KEY, $hex) === 1 ? [$key, vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4))] : [$key];
    }

    /**
     * Whether a config is the subscription's: one of its `$keys` (configKeys()) written in it — as it is, percent-decoded,
     * or in a vmess config's JSON —, whatever its scheme, or among the credentials ClientLink reads from it (a Shadowsocks
     * password inside its base64). A key shorter than any a panel mints (ClientLink::MIN_LENGTH) — none at all — matches
     * nothing: written in every config, it would hand over the statistic ones too.
     *
     * @param list<string> $keys
     */
    private static function carries(string $link, array $keys): bool
    {
        $keys = array_values(array_filter($keys, static fn(string $key): bool => strlen($key) >= ClientLink::MIN_LENGTH));
        if ($keys === []) {
            return false;
        }
        $texts = [$link, rawurldecode($link)];
        if (stripos($link, 'vmess://') === 0) {
            $texts[] = (string) Raw::base64((string) preg_replace('/[?#].*\z/s', '', substr($link, 8)));
        }
        foreach ($keys as $key) {
            foreach ($texts as $text) {
                if (stripos($text, $key) !== false) {
                    return true;
                }
            }
        }

        return ClientLink::find($link)?->hasCredential(...$keys) ?? false;
    }
}
