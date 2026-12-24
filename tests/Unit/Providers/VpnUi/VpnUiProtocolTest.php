<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Modules\Providers\Drivers\VpnUi\Protocol;
use App\Modules\Providers\Drivers\VpnUi\Secrets;
use PHPUnit\Framework\TestCase;
use Tests\Support\PanelDescription;

/**
 * What VPN-UI's protocols differ in, protocol by protocol, against the panel's own code: clientIdentityKey(),
 * vpnLoginProtocols, slotPoolProtocols (its service's inbound.go and vpnrange.go) and applyAccountCredential()
 * (accountproject.go). A protocol the panel's description names has a row here.
 */
final class VpnUiProtocolTest extends TestCase
{
    /**
     * By protocol: the field a client is known by, the credentials the shop gives an entry, what else a new one has,
     * whether Xray runs it, whether it draws addresses from a pool, whether the panel makes its keys.
     */
    private const PROTOCOLS = [
        'vmess' => ['id', ['id' => 'uuid'], ['security' => 'auto'], true, false, false],
        'vless' => ['id', ['id' => 'uuid'], [], true, false, false],
        'trojan' => ['password', ['password' => 'password'], [], true, false, false],
        'shadowsocks' => ['email', ['password' => 'password'], [], true, false, false],
        'hysteria' => ['auth', ['auth' => 'auth'], [], true, false, false],
        'hysteria2' => ['auth', ['auth' => 'auth'], [], true, false, false],
        'anytls' => ['password', ['password' => 'password'], [], true, false, false],
        'tuic' => ['id', ['id' => 'uuid', 'password' => 'password'], [], true, false, false],
        'naive' => ['password', ['password' => 'password'], [], true, false, false],
        'wireguard' => ['id', [], ['id' => 'amir_1'], false, false, true],
        'l2tp' => ['password', ['password' => 'password'], ['id' => 'amir_1'], false, true, false],
        'pptp' => ['password', ['password' => 'password'], ['id' => 'amir_1'], false, true, false],
        'openvpn' => ['password', ['password' => 'password'], ['id' => 'amir_1'], false, true, false],
        'openconnect' => ['password', ['password' => 'password'], ['id' => 'amir_1'], false, true, false],
        'sstp' => ['password', ['password' => 'password'], ['id' => 'amir_1'], false, true, false],
        'ikev2' => ['password', ['password' => 'password'], ['id' => 'amir_1'], false, true, false],
        'wg-c' => ['id', [], ['id' => 'amir_1'], false, true, true],
        'awg' => ['id', [], ['id' => 'amir_1'], false, true, true],
        'gre' => ['id', [], ['id' => 'amir_1'], false, true, false],
        'mtproto' => ['id', ['secret' => 'secret'], ['id' => 'amir_1'], false, false, false],
        'ssh' => ['id', ['password' => 'password'], ['id' => 'amir_1'], false, false, false],
    ];

    /** The credentials an entry may carry for the account's other inbounds (liftCarriedCredentials()). */
    private const CARRIED = ['uuid', 'password', 'vpnUsername', 'auth', 'secret', 'naiveUsername'];

    public function testEveryProtocolIsHandledAsThePanelHandlesIt(): void
    {
        $secrets = Secrets::mint();
        $carried = $secrets->carried();
        self::assertEqualsCanonicalizing(['uuid', 'password', 'auth', 'secret'], array_keys($carried));
        foreach (self::PROTOCOLS as $protocol => [$identity, $credentials, $named, $inXray, $pooled, $keyed]) {
            self::assertSame($identity, Protocol::identityKey($protocol), $protocol);
            self::assertEquals(array_map(static fn(string $kind): string => $carried[$kind], $credentials), $secrets->on($protocol, 'aes-256-gcm'), "{$protocol}: its credentials");
            self::assertSame($named, Protocol::named($protocol, 'amir_1'), "{$protocol}: its login, or what it is asked for besides");
            self::assertSame([$inXray, $pooled, $keyed], [Protocol::inXray($protocol), in_array($protocol, Protocol::POOLED, true), in_array($protocol, Protocol::KEYED, true)], $protocol);
            self::assertSame($inXray && $protocol !== 'shadowsocks', Protocol::identityIsSecret($protocol), "{$protocol}: whether a config carries what it is known by");

            // An entry with every credential there is keeps its protocol's own, and its other fields.
            $entry = ['id' => 'an id', 'email' => 'amir_1', 'username' => 'a name'] + array_fill_keys(self::CARRIED, 'old');
            $own = array_values(array_intersect(self::CARRIED, array_keys($credentials)));
            self::assertEqualsCanonicalizing(['id', 'email', 'username', ...$own], array_keys(Protocol::own($protocol, $entry)), "{$protocol}: what of an entry is its own");
            self::assertTrue(Protocol::carriesOthers($protocol, $entry), $protocol);
            self::assertFalse(Protocol::carriesOthers($protocol, Protocol::own($protocol, $entry) + ['vpnUsername' => 'amir_1']), "{$protocol}: the login never changes");
        }
    }

    /** The one with the most the panel checks at the inbound addressed first; one it does not know goes last. */
    public function testEveryProtocolSoldHasItsPlaceAmongThoseAClientIsAddressedTo(): void
    {
        $sold = array_diff(array_keys(self::PROTOCOLS), [Protocol::XRAY_WIREGUARD]);
        $places = array_combine($sold, array_map(Protocol::precedence(...), $sold));
        asort($places);

        self::assertCount(count($sold), array_unique($places));
        self::assertLessThan(Protocol::precedence('another'), max($places));
        $order = array_keys($places);
        self::assertSame(['ikev2', 'shadowsocks'], [$order[0], $order[count($order) - 1]]);
        $xray = array_filter($order, Protocol::inXray(...));
        self::assertSame(array_slice($order, -count($xray)), array_values($xray), 'Xray\'s after every other');
    }

    public function testNoProtocolOfThePanelsIsWithoutARow(): void
    {
        self::assertEqualsCanonicalizing(PanelDescription::of('vpn-ui')->spec['components']['schemas']['Protocol']['enum'], array_keys(self::PROTOCOLS));
    }
}
