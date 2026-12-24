<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\ThreeXui;

use App\Modules\Providers\Drivers\ThreeXui\DTO\ClientPayload;
use App\Modules\Providers\Drivers\ThreeXui\DTO\ClientRecord;
use App\Modules\Providers\Drivers\ThreeXui\DTO\Inbound;
use App\Modules\Providers\Drivers\ThreeXui\DTO\PanelSettings;
use App\Modules\Providers\Drivers\ThreeXui\DTO\ServerStatus;
use App\Modules\Providers\Drivers\ThreeXui\DTO\Traffic;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\Raw;

/**
 * The 3x-ui v3 endpoints the shop calls, and only those — each held to the panel's own description by
 * ThreeXuiContractTest — in 3x-ui's terms: clients are first-class rows addressed by email, attached to any number of
 * inbounds (by id). A client the panel says it does not have is a NotFoundException (or null on a read), in the words
 * ThreeXuiApiException::$missing knows; any other refusal is one.
 */
final class ThreeXuiApi
{
    private const CLIENTS = '/panel/api/clients';

    /** The route of a client's counters, under CLIENTS. */
    private const TRAFFIC = '/traffic/';

    public function __construct(private readonly ThreeXuiClient $client) {}

    /**
     * GET /panel/api/inbounds/options — the cheapest call that needs an admin's rights, so a token that only monitors
     * fails here instead of at the first sale. Held to being the panel's inbounds, each with its id and protocol (none on a
     * new panel): another product may answer in the same envelope.
     *
     * @throws ProviderException
     */
    public function inboundOptions(): void
    {
        foreach (self::listed($this->client->get('/panel/api/inbounds/options'), 'inbounds') as $inbound) {
            if (!is_array($inbound) || Raw::int($inbound, 'id') <= 0 || Raw::string($inbound, 'protocol') === '') {
                throw self::without('inbounds');
            }
        }
    }

    /**
     * GET /panel/api/inbounds/list/slim — every inbound, its clients stripped to their email and switch: no client
     * secret crosses the wire.
     *
     * @return list<Inbound>
     * @throws ProviderException
     */
    public function inbounds(): array
    {
        return array_map(Inbound::fromArray(...), Raw::objectsOf(self::listed($this->client->get('/panel/api/inbounds/list/slim'), 'inbounds')));
    }

    /** @throws ProviderException */
    public function status(): ServerStatus
    {
        return ServerStatus::fromArray(Raw::objectOf($this->client->get('/panel/api/server/status')));
    }

    /**
     * POST /setting/all, held to its subscription switch: without it, a panel would seem to serve no links.
     *
     * @throws ProviderException
     */
    public function settings(): PanelSettings
    {
        $settings = Raw::objectOf($this->client->getByPost('/panel/api/setting/all'));

        return array_key_exists('subEnable', $settings) ? new PanelSettings($settings) : throw self::without('settings');
    }

    /**
     * GET /clients/list — every client, each with its traffic block.
     *
     * @return list<ClientRecord>
     * @throws ProviderException
     */
    public function clients(): array
    {
        return array_map(ClientRecord::fromArray(...), Raw::objectsOf(self::listed($this->client->get(self::CLIENTS . '/list'), 'clients')));
    }

    /**
     * GET /clients/get/{email} — the full row, secrets included, or null when the panel has none. The panel wraps it
     * (`{client: {…the row…}, inboundIds, externalLinks, …}`), unlike /list's flat rows; a flat answer reads too. One that
     * names no client is no row: read as one, it would be a client without limit or end, and an update would send its
     * blanks back over the real one.
     *
     * @throws ProviderException
     */
    public function client(string $email): ?ClientRecord
    {
        $raw = $this->clientRead('/get/', $email);
        if ($raw === null) {
            return null;
        }
        $row = Raw::nullableArray($raw, 'client') ?? $raw;

        return Raw::string($row, 'email') !== '' ? ClientRecord::fromArray($row) : throw self::without('client');
    }

    /**
     * GET /clients/traffic/{email} — the counters of a row that came without them; null when the panel keeps none. An
     * answer without both is no client that used nothing.
     *
     * @throws ProviderException
     */
    public function traffic(string $email): ?Traffic
    {
        $raw = $this->clientRead(self::TRAFFIC, $email);

        return match (true) {
            $raw === null => null,
            array_key_exists('up', $raw) && array_key_exists('down', $raw) => Traffic::fromArray($raw),
            default => throw self::without('traffic'),
        };
    }

    /**
     * GET /clients/subLinks/{subId} — the config links the subscription by this id serves, one string each, as a list
     * instead of its base64 body: the inbounds of its clients that are switched on and not left out of subscriptions, and
     * the outside links an admin added to them. Read with the subscription server off too; an id no client has is none. The
     * id is the customer's link: no failure names it.
     *
     * @return list<string>
     * @throws ProviderException
     */
    public function subLinks(string $subId): array
    {
        return Raw::stringsOf(self::listed($this->client->get(self::CLIENTS . '/subLinks/' . rawurlencode($subId), carried: $subId), 'links'));
    }

    /**
     * GET /clients/links/{email} — the client's config links on every inbound it is attached to, switched off or not (the
     * panel's «Copy URL»), one string each.
     *
     * @return list<string>
     * @throws NotFoundException|ProviderException
     */
    public function clientLinks(string $email): array
    {
        return Raw::stringsOf(self::listed($this->onClient($email, fn(): mixed => $this->client->get(self::CLIENTS . '/links/' . rawurlencode($email))), 'links'));
    }

    /**
     * POST /clients/onlines — the emails connected within the panel's heartbeat window, on every node.
     *
     * @return list<string>
     * @throws ProviderException
     */
    public function onlines(): array
    {
        return Raw::stringsOf(self::listed($this->client->getByPost(self::CLIENTS . '/onlines'), 'clients online'));
    }

    /**
     * POST /clients/add — make the client and attach it to the inbounds in one call; the secrets left out (uuid,
     * password, keys, the subscription id) are the panel's to mint.
     *
     * @param list<int> $inboundIds
     * @throws ProviderException
     */
    public function addClient(ClientPayload $client, array $inboundIds): void
    {
        $this->client->post(self::CLIENTS . '/add', ['client' => $client->toArray(), 'inboundIds' => $inboundIds]);
    }

    /**
     * POST /clients/update/{email} — replaces the row (send every field to keep: ClientPayload::fromRecord()); every
     * inbound it is on follows.
     *
     * @throws NotFoundException|ProviderException
     */
    public function updateClient(string $email, ClientPayload $client): void
    {
        $this->onClient($email, fn() => $this->client->post(self::CLIENTS . '/update/' . rawurlencode($email), $client->toArray()));
    }

    /**
     * POST /clients/del/{email} — off every inbound, its counters with it.
     *
     * @throws NotFoundException|ProviderException
     */
    public function deleteClient(string $email): void
    {
        $this->onClient($email, fn() => $this->client->post(self::CLIENTS . '/del/' . rawurlencode($email)));
    }

    /**
     * POST /clients/resetTraffic/{email} — its counters to zero (and switched on again, should the quota have stopped it).
     *
     * @throws NotFoundException|ProviderException
     */
    public function resetClientTraffic(string $email): void
    {
        $this->onClient($email, fn() => $this->client->post(self::CLIENTS . '/resetTraffic/' . rawurlencode($email)));
    }

    /**
     * POST /clients/bulkEnable or /bulkDisable for the one client (the panel has no single-client switch). The answer
     * lists what it skipped and why instead of failing, so a skip is turned into the failure it is.
     *
     * @throws NotFoundException|ProviderException
     */
    public function setClientEnabled(string $email, bool $enabled): void
    {
        $path = self::CLIENTS . ($enabled ? '/bulkEnable' : '/bulkDisable');
        $answer = Raw::objectOf($this->client->post($path, ['emails' => [$email]]));

        $skipped = Raw::objectsOf($answer['skipped'] ?? null)[0] ?? null;
        $error = array_values(Raw::array($answer, 'errors'))[0] ?? null;
        $reason = match (true) {
            $skipped !== null => Raw::string($skipped, 'reason'),
            $error !== null => is_scalar($error) ? (string) $error : (string) json_encode($error),
            default => null,
        };
        if ($reason === null) {
            return;
        }

        throw $this->verdict($email, new ThreeXuiApiException('POST', $path, 200, $reason));
    }

    /**
     * A GET of one client's `$route`; null when the panel says it does not have what the route reads — the client's row
     * (its database's "record not found" too: the row asked for), or its counters — or gives null in place of it.
     * Anything else that is no object is no answer.
     *
     * @return array<string, mixed>|null
     * @throws ProviderException
     */
    private function clientRead(string $route, string $email): ?array
    {
        try {
            $raw = $this->client->get(self::CLIENTS . $route . rawurlencode($email));
        } catch (ThreeXuiApiException $e) {
            $gone = $e->missing !== null && ($route === self::TRAFFIC || $e->missing !== ThreeXuiApiException::COUNTERS);

            return $gone ? null : throw $e;
        }

        return $raw === null || is_array($raw) ? $raw : throw self::without('client');
    }

    /**
     * A read's content as the list it should be, null Go's empty one. Another product's content in the same envelope is no
     * list: read as an empty one, it would say that every client, or inbound, is gone.
     *
     * @return list<mixed>
     * @throws UnexpectedResponseException
     */
    private static function listed(mixed $content, string $what): array
    {
        $list = $content ?? [];

        return is_array($list) && array_is_list($list) ? $list : throw self::without($what);
    }

    private static function without(string $what): UnexpectedResponseException
    {
        return new UnexpectedResponseException(200, "an answer without the {$what} asked for");
    }

    /**
     * A call on one client — a write, or a read that must tell a missing client from an empty answer —, its refusal as
     * verdict() reads it; its `obj` otherwise.
     *
     * @param \Closure(): mixed $call
     * @throws NotFoundException|ProviderException
     */
    private function onClient(string $email, \Closure $call): mixed
    {
        try {
            return $call();
        } catch (ThreeXuiApiException $e) {
            throw $this->verdict($email, $e);
        }
    }

    /**
     * A refused call on one client as what it says: "client not found" is the client gone. Its counters, or a record not
     * said which — an inbound of the client's, say —, are asked about: the client gone only when its own read says so,
     * else the refusal as it is.
     */
    private function verdict(string $email, ThreeXuiApiException $e): ProviderException
    {
        try {
            $gone = $e->missing === ThreeXuiApiException::CLIENT || ($e->missing !== null && $this->client($email) === null);
        } catch (ProviderException) {
            $gone = false;
        }

        return $gone ? new NotFoundException("3x-ui has no client \"{$email}\".", 0, $e) : $e;
    }
}
