<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\NxPanel;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PanelStatus;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use App\Modules\Providers\Support\WireGuardKey;
use Ramsey\Uuid\Uuid;

/**
 * ProviderInterface for NX-Panel (0.1.0 and later), on NxPanelClient — the client of one server's panel, built by
 * NxPanelDriver::connect().
 *
 * A client is an NX-Panel user, addressed by its `name` (unique on the panel, the contract's `name`); its routes take the
 * panel's integer id, which a search (`q`, matching names and more, read sorted by name to the exact one) finds and this
 * client keeps while it lives (ProviderRegistry). An id kept is read again before each write and held to the name — a
 * client deleted by hand frees its id for the next one —, so a call by name is a read and the call. The shop's inbounds
 * are NX-Panel's templates: a user is served on every node of its templates, named explicitly as it is made (left out,
 * NX-Panel would put it on all of them). The term is NX-Panel's own: a deadline (`expiry`, unix seconds), a length
 * counted from the first connection (`duration`, while `activatedAt` is 0), or neither. The device limit is its
 * `ipLimit` (source addresses at once, across nodes); the comment is the user's `desc`, the Telegram id its
 * `contact.telegram_id`.
 *
 * NX-Panel switches a user off itself (`enable` false, a `disabledReason` of its own) when its time or traffic runs out,
 * and back on when a write puts it within them again; only a person's off ("manual") is a client switched off to the
 * shop. Its subscription link is the user's `subUrl`, or the server's prefix in front of its subscription id; its configs
 * are the share links the panel gives for it (configsOf()). A token
 * answers a limited number of calls a minute (120 by default), so the users are listed 1,000 at a time, and a claim by
 * a config's credentials reads only the first few thousand.
 */
final class NxPanelProvider implements ProviderInterface
{
    /** The most rows a list of /api/v1 answers at once. */
    private const PAGE_SIZE = 1000;

    /** The most pages one listing reads (50,000 users), each a call against the token's minute. */
    private const MAX_PAGES = 50;

    /**
     * The most pages of a search for one name, sorted by name, whose matches are uncounted or more than MAX_PAGES hold: a
     * call by name stays within the requests one call may take. Counted within MAX_PAGES, they may all be read (named()).
     * The search stops at the first name the one asked for begins, which sorts after it in any collation.
     */
    private const NAME_PAGES = 3;

    /**
     * The most pages of users a config's credentials are matched against (findClientByLink()): the first 3,000, so a
     * customer's claim spends a few of the token's calls a minute, never a listing of the whole panel.
     */
    private const SCAN_PAGES = 3;

    /** NX-Panel's reasons for an off of its own that a person cannot lift for good: the reseller's allowance run out. */
    private const RESALE = 'resale-';

    /** The oldest NX-Panel the shop works with: the release that took the name. */
    private const FLOOR = '0.1.0';

    /** A release as /panel/info words it ("v0.2.1", "0.2.1-rc1"): its numbers. */
    private const VERSION = '/^v?(\d+\.\d+\.\d+)/';

    /** How recently NX-Panel must have seen a user's traffic to count it online — its own window. */
    private const ONLINE_WINDOW_SECONDS = 90;

    /** NX-Panel's reason for a person's off, the one off it never lifts itself. */
    private const BY_HAND = 'manual';

    /** A part of a subscription link that may be a user's subscription id or token. */
    private const TOKEN = '/^[A-Za-z0-9._~-]{8,128}$/D';

    /** The most parts of a link searched for at one try: each is a call. */
    private const TOKENS_MAX = 4;

    private const USERS = '/users';

    private const HINT_USER = 'نسخه پنل باید 0.1.0 یا بالاتر باشد و توکن به کاربرها دسترسی کامل داشته باشد.';

    /** @var array<string, int> NX-Panel's id of each user read or made, by name. */
    private array $ids = [];

    public function __construct(
        private readonly NxPanelClient $client,
        private readonly PanelConnection $connection,
    ) {}

    /**
     * The token and its admin read (/me, which any token may call), its scopes held to what the shop's calls need — one
     * missing is named now rather than at the first sale —, and the panel's release to the oldest the shop works with.
     * A token that may not read the panel's own readout (/panel/info) is let through unchecked: its release is unknown.
     */
    public function testConnection(): void
    {
        $me = $this->client->get('/me');
        if (Raw::string($me, 'username') === '') {
            throw new UnexpectedResponseException(200, 'an answer that is no admin');
        }
        $missing = is_array($me['scopes'] ?? null) ? self::missing(Raw::stringsOf($me['scopes'])) : [];
        if ($missing !== []) {
            throw AuthenticationException::insufficientScope('Missing scope: ' . implode(', ', $missing), NxPanelClient::scopeHint($missing));
        }

        $version = $this->version();
        if ($version !== null && version_compare($version, self::FLOOR, '<')) {
            throw NxPanelApiException::tooOld($version, self::FLOOR);
        }
    }

    /**
     * The panel host's memory, disk and uptime, from its own readout. NX-Panel reports a load average, not a CPU load,
     * and its cores run on its nodes: their state is unknown here. A token that may not read it has no status to show.
     */
    public function status(): PanelStatus
    {
        try {
            $info = $this->client->get('/panel/info');
        } catch (AuthenticationException|NxPanelApiException $e) {
            throw self::refusedScope($e) ? new UnsupportedOperationException('The NX-Panel token may not read the panel\'s host statistics.') : $e;
        }

        return new PanelStatus(
            cpuPercent: null,
            memoryUsedBytes: Raw::int($info, 'sys_mem_used'),
            memoryTotalBytes: Raw::int($info, 'sys_mem_total'),
            diskUsedBytes: Raw::int($info, 'disk_used'),
            diskTotalBytes: Raw::int($info, 'disk_total'),
            coreState: CoreState::Unknown,
            uptimeSeconds: Raw::int($info, 'uptime'),
        );
    }

    /**
     * Every template, keyed by its id and titled by its name, its inbounds' tags as the tag. One without an inbound or
     * endpoint gives a user nothing: switched off.
     */
    public function listInbounds(): array
    {
        $inbounds = [];
        foreach ($this->rows('/templates', [], self::MAX_PAGES, static fn(): ProviderException => new UnsupportedOperationException('The NX-Panel panel lists too many templates.')) as $template) {
            $rows = Raw::objectsOf($template['inbounds'] ?? null);
            $id = Raw::string($template, 'id');
            $title = Raw::string($template, 'name') !== '' ? Raw::string($template, 'name') : Raw::string($template, 'remark');
            $inbounds[] = new InboundInfo(
                key: $id,
                tag: implode(', ', Raw::stringsOf(array_column($rows, 'tag'))),
                remark: $title !== '' ? $title : "#{$id}",
                enabled: $rows !== [] || Raw::objectsOf($template['endpoints'] ?? null) !== [],
            );
        }

        return $inbounds;
    }

    /** NX-Panel has no switch for its subscriptions: every user it answers about carries a link. */
    public function servesSubscriptions(): bool
    {
        return true;
    }

    /**
     * One POST: the user on the templates asked for — named, never left out: that would be every template —, switched on
     * or off as it is made, its term, limits, comment and Telegram id. An Idempotency-Key new to this call rides along, as
     * the panel's contract offers: the shop never sends a request twice (PanelHttp), so it guards only against something
     * in front of the panel sending it again; a key derived from the name would replay an old answer after a delete,
     * since the panel keeps keys a day. The answer is the user; one without its link is read again.
     */
    public function createClient(array $inboundKeys, ClientSpec $spec): ClientInfo
    {
        $templates = [];
        foreach (array_unique($inboundKeys) as $key) {
            $templates[] = filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: throw new \InvalidArgumentException("An NX-Panel template's key is its id, not \"{$key}\".");
        }
        if ($templates === []) {
            throw new \InvalidArgumentException('An NX-Panel user is served through templates: pass at least one template\'s id.');
        }

        $made = $this->client->post(self::USERS, [
            'name' => $spec->name,
            'enable' => $spec->enabled,
            'volume' => max(0, $spec->totalBytes),
            'ipLimit' => max(0, $spec->ipLimit),
            'allTemplates' => false,
            'templateIds' => $templates,
        ] + self::termOf($spec->expiry) + self::note($spec) + ($spec->telegramId !== null ? ['contact' => ['telegram_id' => (string) $spec->telegramId]] : []), [
            'Idempotency-Key' => bin2hex(random_bytes(16)),
        ]);

        try {
            $id = Raw::int($made, 'id');
            if ($id <= 0 || Raw::string($made, 'name') !== $spec->name) {
                $id = Raw::int($this->named($spec->name) ?? throw new NotFoundException("NX-Panel has no user \"{$spec->name}\" after making it."), 'id');
            }
            $this->ids[$spec->name] = $id;
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }

        return $this->clientOf($this->answered($made, $id, $spec->name), null);
    }

    /**
     * The user read, then one PATCH — never a PUT, which wipes what it leaves out — of the switch (switchFor()), the
     * limits, the term (termFor()), the comment and the Telegram id beside the user's other contacts; its templates,
     * credentials and link stay. An automatic reset the user had (an adopted one's) is switched off: the quota is once a
     * term. Kept off, a user NX-Panel switched off itself is switched on first, so the off is a person's (switchedOn());
     * a PATCH that fails then is one after a write.
     */
    public function updateClient(ClientSpec $spec): ClientInfo
    {
        $user = $this->userBefore($spec->name);
        $id = Raw::int($user, 'id');
        $switched = !$spec->enabled && $this->switchedOn($user);

        try {
            $answer = $this->client->patch(self::path($id), self::switchFor($spec, $user) + [
                'volume' => max(0, $spec->totalBytes),
                'ipLimit' => max(0, $spec->ipLimit),
            ] + self::termFor($spec->expiry, $user) + (Raw::bool($user, 'autoReset') ? ['autoReset' => false] : []) + self::note($spec) + self::contact($spec, $user));
        } catch (ProviderException $e) {
            throw $switched ? $e->afterWrite() : $e;
        }

        return $this->clientOf($this->answered($answer, $id, $spec->name), null);
    }

    /**
     * A new link first: a new subscription id, held to the link the panel answers after — one that does not carry it is
     * a panel whose links do not follow the id, and the old id is put back: nothing changed. Then new credentials — a
     * UUID, a password, Shadowsocks 2022 keys of 16 and 32 bytes, and a WireGuard private key (the panel derives the
     * peer's public key from the one in the config; sent always, whether the user had one or the panel made its own) —,
     * every other part of the config kept (its flow, its method). Credentials the panel refuses have the old id put back
     * too, so a refusal changed nothing. A write whose answer was lost is looked for (settled()): there, the rotation goes
     * on; not there, it is a refusal like any other. Where neither can be said, or the old id is not taken back, the new
     * link may stand over the old configs: ProviderException::inPart().
     */
    public function rotateClientCredentials(string $name): ClientInfo
    {
        $user = $this->userBefore($name);
        $id = Raw::int($user, 'id');
        $config = $user['config'] ?? null;
        $oldId = Raw::string($user, 'subId');
        $oldLink = Raw::string($user, 'subUrl');
        if (!is_array($config) || $oldId === '' || $oldLink === '') {
            throw new UnexpectedResponseException(200, 'a user without its credentials or link', hint: self::HINT_USER);
        }

        $subId = bin2hex(random_bytes(12));
        try {
            $moved = $this->settled($id, $name, ['subId' => $subId], [$subId], static fn(array $now): bool => Raw::string($now, 'subId') === $subId);
        } catch (ProviderException $e) {
            throw $e->mayHaveBeenDone() ? $e->inPart() : $e;
        }
        $link = Raw::string($moved, 'subUrl');
        if ($link === $oldLink || !self::carries($link, $subId)) {
            $this->putBack($id, $oldId, $subId);

            throw new UnsupportedOperationException('NX-Panel kept the user\'s link when its subscription id changed (its links do not carry the id): the old id was put back, nothing changed.');
        }

        $fresh = [
            'uuid' => Uuid::uuid4()->toString(),
            'password' => bin2hex(random_bytes(16)),
            'ss16' => base64_encode(random_bytes(16)),
            'ss32' => base64_encode(random_bytes(32)),
            'wgPrivateKey' => base64_encode(WireGuardKey::secret()),
        ];
        try {
            $rotated = $this->settled($id, $name, ['config' => $fresh + $config], array_values($fresh), static fn(array $now): bool => Raw::string(Raw::array($now, 'config'), 'uuid') === $fresh['uuid']);
        } catch (ProviderException $e) {
            // Not done: the old id put back — the user gone has none to put back.
            if (!$e->mayHaveBeenDone() && !$e instanceof NotFoundException) {
                try {
                    $this->putBack($id, $oldId, $subId);
                } catch (ProviderException) {
                    // The id not put back: the refusal still says why, the new id maybe kept over the old credentials.
                    throw $e->inPart();
                }
            }

            throw $e;
        }

        return $this->clientOf($rotated, null);
    }

    /**
     * The user read, then switched — once it is not as asked already. "On" is any but a person's off: one NX-Panel
     * switched off itself for its time or traffic is left to it, and switched off for good it is switched on first.
     */
    public function setClientEnabled(string $name, bool $enabled): void
    {
        $user = $this->userBefore($name);
        if (self::enabled($user) === $enabled) {
            return;
        }
        $switched = !$enabled && $this->switchedOn($user);

        try {
            $this->client->patch(self::path(Raw::int($user, 'id')), ['enable' => $enabled]);
        } catch (ProviderException $e) {
            throw $switched ? $e->afterWrite() : $e;
        }
    }

    /** NX-Panel deletes a user for good: its name is free again. */
    public function deleteClient(string $name): void
    {
        $this->client->delete(self::path(Raw::int($this->userBefore($name), 'id')));
        unset($this->ids[$name]);
    }

    /** Presence comes with the user: traffic seen within NX-Panel's own window. */
    public function findClient(string $name, bool $presence = false): ?ClientInfo
    {
        try {
            $user = $this->user($name);
        } catch (NotFoundException) {
            return null;
        }

        $seen = Raw::int($user, 'onlineAt');

        return $this->clientOf($user, $presence ? $seen > 0 && $seen >= now()->getTimestamp() - self::ONLINE_WINDOW_SECONDS : null);
    }

    /**
     * Every user, 1,000 at a time in the order of their ids (rows()): a user made meanwhile comes last, one deleted
     * meanwhile shifts the rest a place back, so one may be missed — the sync asks for a client the list did not bring on
     * its own. A panel past MAX_PAGES is not listed at once: the sync then asks for each service on its own.
     *
     * @throws UnsupportedOperationException past MAX_PAGES
     */
    public function listClients(): array
    {
        $clients = [];
        foreach ($this->everyUser() as $user) {
            $name = Raw::string($user, 'name');
            if ($name !== '' && !isset($clients[$name])) {
                $this->ids[$name] = Raw::int($user, 'id');
                $clients[$name] = $this->clientOf($user, null);
            }
        }

        return array_values($clients);
    }

    /**
     * A subscription link's parts searched for (`q`, which matches subscription ids; at most TOKENS_MAX of them), each
     * answer held to the user's own subscription id or token — the search matches names and notes too, which are no
     * secret. A config's credentials only are matched against the users — its UUID, its password, its Shadowsocks keys —,
     * the first SCAN_PAGES pages of them in the order of their ids: a web link of any site has parts shaped like a
     * token, and a listing of the whole panel for each claim would spend the token's calls a minute. A value that is the
     * user's own name is no secret, so it matches nothing. The token's calls a minute run out meanwhile fail this claim
     * alone — the panel answered —, never as the server out of use: customers' claims put no server in backoff.
     */
    public function findClientByLink(ClientLink $link): ?ClientInfo
    {
        try {
            return $this->byLink($link);
        } catch (NxPanelApiException $e) {
            throw $e->httpStatus === 429 ? (new ProviderException('NX-Panel refused a lookup of a link: the token\'s calls a minute ran out (HTTP 429).', 429, $e))->quiet() : $e;
        }
    }

    /**
     * The current cycle's usage set to zero (the lifetime totals stay): the panel's bulk reset on this user alone, which
     * says how many it matched — none is a user gone.
     */
    public function resetClientTraffic(string $name): void
    {
        $answer = $this->client->post(self::USERS . '/bulk/reset-traffic', ['ids' => [Raw::int($this->userBefore($name), 'id')]]);
        if (Raw::int($answer, 'matched', 1) === 0) {
            unset($this->ids[$name]);

            throw new NotFoundException("NX-Panel has no user \"{$name}\" to reset.");
        }
        if (Raw::int($answer, 'failed') > 0 || Raw::string($answer, 'error') !== '') {
            throw NxPanelApiException::refused('POST', self::USERS . '/bulk/reset-traffic', 200, Raw::string($answer, 'error'));
        }
    }

    /**
     * The user read (user(): by the id kept, held to its name — an id freed and taken by another user never hands over that
     * one's configs), then its share links (GET /users/{id}/links): the entries its plain subscription carries, every node
     * its templates reach, one link each. Empty when its templates reach no node. The panel's 404 there is the user
     * deleted meanwhile — its id is dropped — once a read of the user by that id says so; with the user still there, it
     * is a release without the route, as Go's own 404 right after the user was read is: that panel gives no configs
     * (UnsupportedOperationException), which says nothing against the server.
     */
    public function configsOf(string $name): array
    {
        $id = Raw::int($this->user($name), 'id');
        try {
            $answer = $this->client->get(self::path($id) . '/links');
        } catch (NotFoundException $e) {
            if ($this->stillThere($id, $name)) {
                throw new UnsupportedOperationException('The NX-Panel panel answered the route of a user\'s config links as one it does not have, the user still there: a release before it gives no configs. Update NX-Panel to deliver configs.', 0, $e);
            }
            unset($this->ids[$name]);

            throw $e;
        } catch (UnexpectedResponseException $e) {
            throw $e->httpStatus === 404 ? new UnsupportedOperationException('The NX-Panel panel does not have the route of a user\'s config links: a release before it gives no configs. Update NX-Panel to deliver configs.', 0, $e) : $e;
        }

        return ConfigLinks::clean(PanelHttp::strings($answer, 'links'));
    }

    /**
     * The scopes of `$needed` a token with `$scopes` lacks: none for one without any (unrestricted within its role), a
     * `:read` covered by its `:write`.
     *
     * @param list<string> $scopes
     * @return list<string>
     */
    private static function missing(array $scopes): array
    {
        if ($scopes === []) {
            return [];
        }

        return array_values(array_filter(NxPanelClient::SCOPES, static fn(string $scope): bool => !in_array($scope, $scopes, true)
            && !(str_ends_with($scope, ':read') && in_array(substr($scope, 0, -strlen(':read')) . ':write', $scopes, true))));
    }

    /**
     * The panel's release as /panel/info says it; null when it cannot be told — a token that may not read it, a readout
     * that fails, a route the address does not have, a release without numbers.
     *
     * @throws ProviderException
     */
    private function version(): ?string
    {
        try {
            $info = $this->client->get('/panel/info');
        } catch (AuthenticationException|NxPanelApiException|UnexpectedResponseException $e) {
            if ($e instanceof AuthenticationException && !self::refusedScope($e)) {
                throw $e;
            }

            return null;
        }

        return preg_match(self::VERSION, Raw::string($info, 'version'), $match) === 1 ? $match[1] : null;
    }

    /** Whether `$e` is the panel refusing the token a route (a scope or a role it lacks). */
    private static function refusedScope(ProviderException $e): bool
    {
        return ($e instanceof AuthenticationException && $e->failure === AuthenticationFailure::Scope)
            || ($e instanceof NxPanelApiException && $e->httpStatus === 403);
    }

    /**
     * The user by this name as the panel has it now: by the id kept, read and held to the name — a 404 or another name
     * is an id gone stale (the user deleted, its id another's) —, else searched for.
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function user(string $name): array
    {
        $kept = $this->ids[$name] ?? null;
        if ($kept !== null) {
            try {
                $user = $this->client->get(self::path($kept));
                if (Raw::string($user, 'name') === $name) {
                    return ['id' => $kept] + $user;
                }
            } catch (NotFoundException) {
                // Gone: searched for afresh below.
            }
            unset($this->ids[$name]);
        }

        return $this->named($name) ?? throw new NotFoundException("NX-Panel has no user \"{$name}\".");
    }

    /**
     * Whether the user `$name` is still at NX-Panel's id `$id`: read by that id alone, held to its name — never searched
     * for afresh, which another user by a similar name could answer. An answer that names nobody is no word on it.
     *
     * @throws ProviderException
     */
    private function stillThere(int $id, string $name): bool
    {
        try {
            $found = Raw::string($this->client->get(self::path($id)), 'name');
        } catch (NotFoundException) {
            return false;
        }

        return $found !== '' ? $found === $name : throw new UnexpectedResponseException(200, 'an answer without the user asked for', hint: self::HINT_USER);
    }

    /**
     * The user by this name, read before a write on it: a failure of the read sent no write
     * (ProviderException::readBefore()).
     *
     * @return array<string, mixed>
     * @throws NotFoundException when the panel has none
     * @throws ProviderException
     */
    private function userBefore(string $name): array
    {
        return ProviderException::readBefore(fn(): array => $this->user($name));
    }

    /**
     * findClientByLink() without its rate limit's failure.
     *
     * @throws ProviderException
     */
    private function byLink(ClientLink $link): ?ClientInfo
    {
        $tokens = array_slice(array_values(array_filter($link->tokens, static fn(string $token): bool => preg_match(self::TOKEN, $token) === 1)), 0, self::TOKENS_MAX);
        foreach ($tokens as $token) {
            foreach (self::items($this->client->get(self::USERS, ['q' => $token, 'limit' => self::PAGE_SIZE])) as $user) {
                if (array_filter(self::secrets($user, $user, 'subId', 'subToken'), $link->hasToken(...)) !== []) {
                    return $this->found($user);
                }
            }
        }

        if ($link->credentials === []) {
            return null;
        }
        foreach ($this->rows(self::USERS, [], self::SCAN_PAGES, null) as $user) {
            if ($link->hasCredential(...self::secrets($user, Raw::array($user, 'config'), 'uuid', 'password', 'ss16', 'ss32'))) {
                return $this->found($user);
            }
        }

        return null;
    }

    /**
     * The user by this name, searched for: `q` matches names, notes, subscription ids and contacts alike, so its matches
     * are read sorted by name until the exact name, or a name it begins — one sorting after it in byte order and in a
     * locale's alike: past it, there is none —, or their end. NAME_PAGES at most, or — the matches counted within
     * MAX_PAGES — every page of them, as a listing reads: a short name (a digit or two) matches most users' notes, and
     * one already on the panel is found all the same. More is a failure, never a user missing.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function named(string $name): ?array
    {
        $tooMany = static fn(): ProviderException => new ProviderException(sprintf('NX-Panel matched more users sorting before "%s" than a search by name reads.', $name));
        foreach ($this->rows(self::USERS, ['q' => $name, 'sort' => 'name', 'order' => 'asc'], self::NAME_PAGES, $tooMany, self::MAX_PAGES) as $user) {
            $found = Raw::string($user, 'name');
            if ($found === $name) {
                // An id left out would address user 0: a 404 a caller takes for a client gone.
                $this->ids[$name] = Raw::int($user, 'id') ?: throw new UnexpectedResponseException(200, 'a user without its id', hint: self::HINT_USER);

                return $user;
            }
            if (str_starts_with($found, $name)) {
                return null;
            }
        }

        return null;
    }

    /**
     * Every user, page by page (rows()).
     *
     * @return \Generator<int, array<string, mixed>>
     * @throws UnsupportedOperationException past MAX_PAGES
     */
    private function everyUser(): \Generator
    {
        return $this->rows(self::USERS, [], self::MAX_PAGES, static fn(): ProviderException => new UnsupportedOperationException(sprintf('The NX-Panel panel lists more than %d users; its clients are read one by one.', self::MAX_PAGES * self::PAGE_SIZE)));
    }

    /**
     * The rows of a list route of /api/v1 (`{items, total, limit, offset}`), PAGE_SIZE asked at a time by offset, until
     * an empty page or the total the answer reports — a panel answering fewer a page is read on —, or without a total a
     * short page. `$pages` pages at most — `$bounded` when the first answer's total shows the rows end within them —;
     * more throws `$tooMany`'s failure, or without one ends with the rows read.
     *
     * @param array<string, scalar> $query
     * @param (\Closure(): ProviderException)|null $tooMany
     * @return \Generator<int, array<string, mixed>>
     * @throws ProviderException
     */
    private function rows(string $path, array $query, int $pages, ?\Closure $tooMany, int $bounded = 0): \Generator
    {
        $offset = 0;
        for ($page = 0; $page < $pages; $page++) {
            $answer = $this->client->get($path, $query + ['limit' => self::PAGE_SIZE, 'offset' => $offset]);
            $rows = self::items($answer);
            foreach ($rows as $row) {
                yield $row;
            }
            $offset += count($rows);
            $total = Raw::int($answer, 'total', -1);
            if ($offset === 0 && $total > 0) {
                throw new UnexpectedResponseException(200, 'a list without the rows its total counts', hint: self::HINT_USER);
            }
            if ($rows === [] || ($total >= 0 ? $offset >= $total : count($rows) < self::PAGE_SIZE)) {
                return;
            }
            if ($page === 0 && $total >= 0 && $total <= $bounded * self::PAGE_SIZE) {
                $pages = max($pages, $bounded);
            }
        }

        if ($tooMany !== null) {
            throw $tooMany();
        }
    }

    /**
     * The rows of a list's answer. One without its list (`items`) is no list of /api/v1 — a bare array of the unversioned
     * API, something in front of the panel —: read as none, a client would count as deleted. A null in its place, how Go
     * writes a list never filled, is an empty one only beside a total of 0; the panel's description says an array.
     *
     * @param array<string, mixed> $answer
     * @return list<array<string, mixed>>
     * @throws UnexpectedResponseException
     */
    private static function items(array $answer): array
    {
        $items = $answer['items'] ?? null;
        if ($items === null && array_key_exists('items', $answer) && ($answer['total'] ?? null) === 0) {
            return [];
        }

        return is_array($items) && array_is_list($items) ? Raw::objectsOf($items) : throw new UnexpectedResponseException(200, 'a list without its items', hint: self::HINT_USER);
    }

    /**
     * The user a write answered, held to its name; one without its link — or an answer that is no user — read again. A
     * read that fails then is a failure after the write.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function answered(array $answer, int $id, string $name): array
    {
        if (Raw::string($answer, 'name') === $name && Raw::string($answer, 'subUrl') !== '') {
            return $answer;
        }

        try {
            $user = $this->client->get(self::path($id));
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }

        return Raw::string($user, 'name') === $name ? $user : throw (new UnexpectedResponseException(200, 'an answer without the user asked for', hint: self::HINT_USER))->afterWrite();
    }

    /**
     * One of a rotation's writes: the user as the panel has it after (answered()). One that may have been done though no
     * answer came is looked for on the user, once: there by `$kept`, it was done; not there, it is a failure that left
     * nothing; unanswered again, or no such user in the answer, nobody knows (ProviderException::inPart()).
     *
     * @param array<string, mixed> $change
     * @param list<string> $secrets
     * @param \Closure(array<string, mixed>): bool $kept
     * @return array<string, mixed>
     * @throws NotFoundException when the user is gone
     * @throws ProviderException
     */
    private function settled(int $id, string $name, array $change, array $secrets, \Closure $kept): array
    {
        try {
            $answer = $this->client->patch(self::path($id), $change, $secrets);
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone()) {
                throw $e;
            }
            try {
                $user = $this->client->get(self::path($id));
            } catch (NotFoundException $gone) {
                throw $gone;
            } catch (ProviderException) {
                throw $e->inPart();
            }
            if (Raw::string($user, 'name') !== $name) {
                throw $e->inPart();
            }

            return $kept($user) ? $user : throw $e->beforeWrite();
        }

        return $this->answered($answer, $id, $name);
    }

    /**
     * The user's old subscription id put back after a rotation that cannot go on; a failure then leaves it the new one,
     * over the old credentials: a rotation in part.
     *
     * @throws ProviderException
     */
    private function putBack(int $id, string $oldId, string $subId): void
    {
        try {
            $this->client->patch(self::path($id), ['subId' => $oldId], [$oldId, $subId]);
        } catch (ProviderException $e) {
            throw $e->inPart();
        }
    }

    /**
     * A user NX-Panel switched off itself (its time or traffic out), switched on — a write of the switch that changes
     * nothing is no write, and only a person's off is one the panel keeps: what a PATCH switching it off then makes it.
     * Whether it wrote.
     *
     * @param array<string, mixed> $user
     * @throws ProviderException
     */
    private function switchedOn(array $user): bool
    {
        if (Raw::bool($user, 'enable', true) || !self::enabled($user)) {
            return false;
        }
        $this->client->patch(self::path(Raw::int($user, 'id')), ['enable' => true]);

        return true;
    }

    /**
     * The switch an update sends `$user`: `$spec`'s — except for one NX-Panel switched off itself that the new quota and
     * term do not bring back within them, left as it is: a change that is no switch never turns on a client the panel
     * switched off, and the panel lifts its own off once the user is within them again.
     *
     * @param array<string, mixed> $user
     * @return array{enable?: bool}
     */
    private static function switchFor(ClientSpec $spec, array $user): array
    {
        $ownOff = !Raw::bool($user, 'enable', true) && self::enabled($user);

        return $spec->enabled && $ownOff && !self::within($spec, $user) ? [] : ['enable' => $spec->enabled];
    }

    /**
     * Whether `$spec` leaves the user within its limits: time — a deadline ahead, none, or a length still to start — and
     * traffic below its quota, or none. A reseller's allowance run out (`resale-…`) is the reseller's, never within.
     *
     * @param array<string, mixed> $user
     */
    private static function within(ClientSpec $spec, array $user): bool
    {
        $deadline = $spec->expiry->deadline();

        return !str_starts_with(Raw::string($user, 'disabledReason'), self::RESALE)
            && ($deadline === null || $deadline->getTimestamp() > now()->getTimestamp())
            && ($spec->totalBytes <= 0 || Raw::int($user, 'up') + Raw::int($user, 'down') < $spec->totalBytes);
    }

    /**
     * The term a user is made with: a deadline, a length from the first connection, or neither.
     *
     * @return array{expiry: int, duration: int}
     */
    private static function termOf(Expiry $expiry): array
    {
        $pending = $expiry->pendingSeconds();

        return match (true) {
            $pending !== null => ['expiry' => 0, 'duration' => $pending],
            $expiry->deadline() !== null => ['expiry' => $expiry->deadline()->getTimestamp(), 'duration' => 0],
            default => ['expiry' => 0, 'duration' => 0],
        };
    }

    /**
     * The term an update sends `$user`. A deadline, or none, with no length: a length left would have the panel count the
     * date from the first connection over it. A length from the first connection is a term starting at the next one — a
     * renewal of a service that ended sends one —: to a user waiting with that length already, the length alone (a field
     * sent as it is changes nothing, and an expiry of 0 on one that started meanwhile would be no end); to any other, the
     * length with no date until it starts, and the start of one it had cleared — a length sent as it is would not set the
     * clock back.
     *
     * @param array<string, mixed> $user
     * @return array{expiry?: int, duration: int, activatedAt?: int}
     */
    private static function termFor(Expiry $expiry, array $user): array
    {
        $pending = $expiry->pendingSeconds();
        if ($pending === null) {
            return self::termOf($expiry);
        }

        $started = Raw::int($user, 'activatedAt');
        if ($started === 0 && Raw::int($user, 'duration') === $pending) {
            return ['duration' => $pending];
        }

        return ['expiry' => 0, 'duration' => $pending] + ($started > 0 ? ['activatedAt' => 0] : []);
    }

    /**
     * The comment (which carries the Telegram id) as the user's `desc` — no comment leaves the panel's alone. `remark` is
     * no note: NX-Panel puts it before every config's name.
     *
     * @return array{desc?: string}
     */
    private static function note(ClientSpec $spec): array
    {
        return $spec->comment !== null ? ['desc' => $spec->comment] : [];
    }

    /**
     * The user's contacts with its Telegram id as the shop has it — none for a customer without one: a service handed to
     * another keeps no trace of the one before —, the others kept (a PATCH replaces them whole); nothing when they stay.
     *
     * @param array<string, mixed> $user
     * @return array{contact?: array<string, string>|\stdClass}
     */
    private static function contact(ClientSpec $spec, array $user): array
    {
        $contact = [];
        foreach (Raw::array($user, 'contact') as $key => $value) {
            if (is_scalar($value) && (string) $value !== '') {
                $contact[$key] = (string) $value;
            }
        }

        $telegram = $spec->telegramId !== null ? (string) $spec->telegramId : null;
        if (($contact['telegram_id'] ?? null) === $telegram) {
            return [];
        }
        unset($contact['telegram_id']);
        if ($telegram !== null) {
            $contact['telegram_id'] = $telegram;
        }

        return ['contact' => $contact === [] ? new \stdClass() : $contact];
    }

    /**
     * Whether the user is on as the shop counts it: any but a person's off — NX-Panel's own off for its time or traffic
     * (`disabledReason` expiry, volume, resale-…) it lifts itself once the user is within them again.
     *
     * @param array<string, mixed> $user
     */
    private static function enabled(array $user): bool
    {
        return Raw::bool($user, 'enable', true) || !in_array(Raw::string($user, 'disabledReason'), ['', self::BY_HAND], true);
    }

    /**
     * The user's term: a length still waiting for the first connection, a deadline, or none.
     *
     * @param array<string, mixed> $user
     */
    private static function expiryOf(array $user): Expiry
    {
        $length = Raw::int($user, 'duration');
        $deadline = Raw::seconds(Raw::int($user, 'expiry'));

        return match (true) {
            $length > 0 && Raw::int($user, 'activatedAt') === 0 => Expiry::afterFirstUse($length),
            $deadline !== null => Expiry::at($deadline),
            default => Expiry::never(),
        };
    }

    /**
     * A user as the contract's client: the current cycle's counters, its quota, term and device limit.
     *
     * @param array<string, mixed> $user
     */
    private function clientOf(array $user, ?bool $online): ClientInfo
    {
        return new ClientInfo(
            name: Raw::string($user, 'name'),
            enabled: self::enabled($user),
            uploadBytes: Raw::int($user, 'up'),
            downloadBytes: Raw::int($user, 'down'),
            totalBytes: max(0, Raw::int($user, 'volume')),
            expiry: self::expiryOf($user),
            subscriptionUrl: $this->linkOf($user),
            online: $online,
            lastOnlineAt: Raw::seconds(Raw::int($user, 'onlineAt')),
            ipLimit: max(0, Raw::int($user, 'ipLimit')),
        );
    }

    /**
     * A user found by its link, its id kept.
     *
     * @param array<string, mixed> $user
     */
    private function found(array $user): ClientInfo
    {
        $this->ids[Raw::string($user, 'name')] = Raw::int($user, 'id');

        return $this->clientOf($user, null);
    }

    /**
     * The values of `$keys` in `$values` (the user, or its config) that are secrets of `$user`'s: not empty, nor its own
     * name.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private static function secrets(array $user, array $values, string ...$keys): array
    {
        $name = Raw::string($user, 'name');
        $secrets = [];
        foreach ($keys as $key) {
            $value = Raw::string($values, $key);
            if ($value !== '' && strcasecmp($value, $name) !== 0) {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    /** Whether the link `$url` carries the subscription id `$id` as a part of its path. */
    private static function carries(string $url, string $id): bool
    {
        return in_array($id, array_map(rawurldecode(...), explode('/', (string) parse_url($url, PHP_URL_PATH))), true);
    }

    /**
     * The link the customer gets: the server's own prefix before the user's subscription id when one is set, or the
     * panel's `subUrl` — absolute; one written as a path is made so against the panel's origin, never its secret path.
     *
     * @param array<string, mixed> $user
     */
    private function linkOf(array $user): ?string
    {
        $subId = Raw::string($user, 'subId');
        if ($this->connection->subscriptionUrl !== null && $subId !== '') {
            return $this->connection->subscriptionUrl . '/' . rawurlencode($subId);
        }

        $url = Raw::string($user, 'subUrl');
        if ($url === '') {
            return null;
        }

        return str_starts_with($url, '/') ? $this->connection->origin() . $url : $url;
    }

    private static function path(int $id): string
    {
        return self::USERS . '/' . $id;
    }
}
