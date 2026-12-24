<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * What a VPN-UI panel answers, for the connector's tests, in the shapes its controllers write (held to its description by
 * VpnUiContractTest) — and a request's form fields as its framework reads them: a field sent again is one more of a list.
 */
final class VpnUiAnswers
{
    public const NAME = 'amir_1';

    public const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';

    /** The inbounds of the panel in these tests, by id: each one's protocol, and a Shadowsocks one's cipher. */
    private const INBOUNDS = [
        1 => ['vless', 'VLESS Reality', 443, null],
        2 => ['trojan', 'Trojan WS', 8443, null],
        3 => ['l2tp', 'L2TP', 1701, null],
        4 => ['openvpn', 'OpenVPN', 1194, null],
        5 => ['wg-c', 'WireGuard', 51820, null],
        6 => ['shadowsocks', 'SS 2022', 8388, '2022-blake3-aes-128-gcm'],
        7 => ['wireguard', 'Xray WG', 51821, null],
        8 => ['vmess', '', 10001, null],
        9 => ['mtproto', 'Telegram', 8444, null],
    ];

    /** What the account of these tests is known by on each inbound. */
    private const IDENTITIES = [1 => self::UUID, 2 => 'Tr0jan-Pass-1', 3 => 'Tr0jan-Pass-1', 4 => 'Tr0jan-Pass-1', 5 => self::NAME, 6 => self::NAME, 8 => self::UUID, 9 => self::NAME];

    public static function signedIn(string $session = 'c2Vzc2lvbi1vbmU='): Response
    {
        return new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => "vpn-ui={$session}; Path=/aX9k2m/; Max-Age=21600; HttpOnly; SameSite=Lax"], (string) json_encode(['success' => true, 'msg' => 'You have successfully logged into your account.', 'obj' => null]));
    }

    public static function ok(mixed $obj = null, string $msg = ''): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => true, 'msg' => $msg, 'obj' => $obj]));
    }

    /** A refusal as jsonMsg() writes one: the sentence, then the reason. */
    public static function refused(string $reason): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => "Something went wrong ({$reason})", 'obj' => null]));
    }

    /** What a request without a session is answered under /panel/api, and an unknown route anywhere. */
    public static function bare404(): Response
    {
        return new Response(404);
    }

    /** What a route kept for super admins answers any other. */
    public static function forbidden(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => 'You do not have permission to do that. Ask a super admin if you need access.', 'obj' => null]));
    }

    public static function permissions(): Response
    {
        return self::ok([['slug' => 'accessInbounds'], ['slug' => 'createInbound']]);
    }

    public static function assignable(): Response
    {
        $views = [];
        foreach (self::INBOUNDS as $id => [$protocol, $remark, $port, $method]) {
            $views[] = self::seat($id) + ($method !== null ? ['method' => $method] : []);
        }

        return self::ok($views);
    }

    /**
     * An account as the panel lists it, on `$inbounds`.
     *
     * @param list<int> $inbounds
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function row(array $inbounds = [1], array $overrides = []): array
    {
        return $overrides + [
            'id' => 11,
            'email' => self::NAME,
            'enable' => true,
            'subId' => 'sub0123456789abc',
            'comment' => '42 | amir',
            'totalGB' => 1 << 30,
            'expiryTime' => 0,
            'reset' => 0,
            'limitIp' => 2,
            'tgId' => 42,
            'speedLimitDown' => null,
            'speedLimitUp' => null,
            'userLimitOverride' => 2,
            'up' => 0,
            'down' => 0,
            'memberships' => $inbounds === [] ? null : array_map(static fn(int $id): array => ['clientId' => self::IDENTITIES[$id]] + self::seat($id), $inbounds),
            'ownedByReseller' => 0,
        ];
    }

    /** @param array<string, mixed> ...$rows */
    public static function listed(array ...$rows): Response
    {
        return self::page(array_values($rows), count($rows));
    }

    /** @param list<array<string, mixed>> $rows */
    public static function page(array $rows, int $total, int $page = 1): Response
    {
        return self::ok(['rows' => $rows, 'total' => $total, 'page' => $page, 'size' => 500, 'sort' => 'oldest']);
    }

    /**
     * One inbound with its settings, the account's entry on it between two others'.
     *
     * @param array<string, mixed> $entry What the account's entry has besides, or instead
     * @param array<string, mixed> $settings
     */
    public static function inbound(int $id, array $entry = [], array $settings = [], string $stream = '{"network":"tcp","security":"reality"}'): Response
    {
        [$protocol, $remark, $port, $method] = self::INBOUNDS[$id];
        $clients = [['id' => 'other', 'password' => 'other', 'email' => 'zed_9', 'enable' => true], $entry + self::entry($id), ['id' => 'more', 'password' => 'more', 'email' => 'amir_10', 'enable' => true]];

        return self::ok([
            'id' => $id, 'up' => 0, 'down' => 0, 'total' => 0, 'allTime' => 0, 'remark' => $remark, 'enable' => true, 'expiryTime' => 0, 'trafficReset' => 'never', 'lastTrafficResetTime' => 0, 'clientStats' => null, 'sortOrder' => 0,
            'trafficMultiplierEnable' => false, 'trafficMultiplierAfter' => 0, 'trafficMultiplier' => 1, 'speedLimitEnable' => false, 'speedLimitSeparate' => false, 'speedLimitDown' => 0, 'speedLimitUp' => 0, 'speedLimitAfter' => 0, 'ipLimit' => 0, 'ipLimitStrategy' => 'reject',
            'listen' => '', 'port' => $port, 'protocol' => $protocol,
            'settings' => (string) json_encode(['clients' => $clients] + $settings + ($method !== null ? ['method' => $method] : [])),
            'streamSettings' => $stream, 'tag' => "inbound-{$port}", 'sniffing' => '{}',
        ]);
    }

    /**
     * The account's entry on an inbound, as the panel keeps it: what is the account's, its protocol's credential, and —
     * on the inbound it was made on — the credentials carried for the others.
     *
     * @return array<string, mixed>
     */
    public static function entry(int $id): array
    {
        return match ($id) {
            1, 8 => ['id' => self::UUID],
            2 => ['password' => 'Tr0jan-Pass-1'],
            3, 4 => ['id' => self::NAME, 'password' => 'Tr0jan-Pass-1', 'slot' => 3],
            5 => ['id' => self::NAME, 'privKey' => 'device-one', 'pubKey' => 'public-one', 'psk' => '', 'devices' => [['privKey' => 'device-one', 'pubKey' => 'public-one']], 'slot' => 0],
            6 => ['password' => 'c2l4dGVlbi1ieXRlcy0wMQ=='],
            9 => ['id' => self::NAME, 'secret' => '0123456789abcdef0123456789abcdef'],
            default => throw new \LogicException("No entry on inbound {$id}."),
        } + ['email' => self::NAME, 'enable' => true, 'limitIp' => 2, 'userLimitOverride' => 2, 'totalGB' => 1 << 30, 'expiryTime' => 0, 'tgId' => 42, 'subId' => 'sub0123456789abc', 'comment' => '42 | amir', 'reset' => 0, 'created_at' => 1798000000000, 'updated_at' => 1798000000000];
    }

    public static function settings(bool $on = true, string $uri = 'https://sub.example.com:2097/sub/'): Response
    {
        return self::ok(['expireDiff' => 0, 'trafficDiff' => 0, 'pageSize' => 50, 'subEnable' => $on, 'subJsonEnable' => false, 'subClashEnable' => true, 'subURI' => $on ? $uri : '', 'subJsonURI' => '', 'subClashURI' => '']);
    }

    public static function addressing(int $id, int $used, int $most): Response
    {
        return self::ok(['inboundId' => $id, 'protocol' => self::INBOUNDS[$id][0], 'ranges' => ['10.1.0.2-10.1.0.254'], 'subnets' => ['10.1.0'], 'userLimit' => ['posted' => 1, 'effective' => 1, 'rule' => 'explicit'], 'capacity' => $most, 'maxAccounts' => $most, 'used' => $used, 'accounts' => []]);
    }

    public static function version(string $version): Response
    {
        return self::ok(['current' => $version, 'latest' => $version, 'available' => false, 'notes' => '', 'publishedAt' => '', 'url' => '']);
    }

    /**
     * A form body as the panel reads it: every value sent under each name.
     *
     * @return array<string, list<string>>
     */
    public static function form(RequestInterface $request): array
    {
        $fields = [];
        foreach (array_filter(explode('&', (string) $request->getBody()), static fn(string $pair): bool => $pair !== '') as $pair) {
            [$name, $value] = explode('=', $pair, 2) + ['', ''];
            $fields[urldecode($name)][] = urldecode($value);
        }

        return $fields;
    }

    /**
     * The one client's entry a write sent in its `settings`.
     *
     * @return array<string, mixed>
     */
    public static function sentEntry(RequestInterface $request): array
    {
        $settings = json_decode(self::form($request)['settings'][0] ?? '', true);
        $clients = is_array($settings) ? $settings['clients'] ?? null : null;

        return is_array($clients) && count($clients) === 1 && is_array($clients[0]) ? $clients[0] : throw new \LogicException('The request carries no one client.');
    }

    /** @return array<string, mixed> */
    private static function seat(int $id): array
    {
        [$protocol, $remark, $port] = self::INBOUNDS[$id];

        return ['inboundId' => $id, 'protocol' => $protocol, 'remark' => $remark, 'port' => $port, 'enable' => true, 'slot' => null, 'clientId' => ''];
    }
}
