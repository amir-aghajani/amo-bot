<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Support\ConfigLinks;
use PHPUnit\Framework\TestCase;

/**
 * A client's config links made fit to hand a customer: any scheme but a web address kept, comment lines, pseudo-configs,
 * links that only install a subscription and bytes that are no text left out, a remark's spaces encoded, the same link
 * once, a subscription body read as base64 or as lines, a config's own name on one line, and the configs that carry a
 * client's credentials.
 */
final class ConfigLinksTest extends TestCase
{
    private const ID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';

    public function testAnySchemeButAWebAddressIsKeptInOrderAndTheRestLeftOut(): void
    {
        $configs = ConfigLinks::clean([
            '  vless://' . self::ID . '@de.example.com:443?type=tcp#DE  ',
            '',
            '#profile-title: My shop',
            'not a link',
            'https://sub.example.com/sub/abc',
            'anytls://pass-word-1@de.example.com:443#A',
            'wireguard://PrivKey%3D@203.0.113.7:51820?publickey=abc#WG',
            'vless://' . self::ID . '@de.example.com:443?type=tcp#DE',
            42,
        ]);

        self::assertSame([
            'vless://' . self::ID . '@de.example.com:443?type=tcp#DE',
            'anytls://pass-word-1@de.example.com:443#A',
            'wireguard://PrivKey%3D@203.0.113.7:51820?publickey=abc#WG',
        ], $configs);
    }

    /** A file is one its connector made of its panel's answer: a line a panel lists itself is nobody's to hand a customer. */
    public function testAFileAPanelListsAmongItsLinksIsLeftOut(): void
    {
        $link = 'vless://' . self::ID . '@de.example.com:443?type=tcp#DE';
        $lines = [$link, 'conf://W0ludGVyZmFjZV0#update.bat', 'CONF://W0ludGVyZmFjZV0#../../x.conf.exe', 'conf://W0ludGVyZmFjZV0#wg 0.conf', 'conf://AAAA#broken.conf'];

        self::assertSame([$link], ConfigLinks::clean($lines));
        self::assertSame([$link], ConfigLinks::fromBody(base64_encode(implode("\n", $lines))));
    }

    public function testPseudoConfigsAreLeftOut(): void
    {
        $vmess = static fn(string $host, int|string $port): string => 'vmess://' . base64_encode((string) json_encode(['v' => '2', 'ps' => 'note', 'add' => $host, 'port' => $port, 'id' => self::ID]));

        self::assertSame([$vmess('de.example.com', 443)], ConfigLinks::clean([
            'vless://' . self::ID . '@x:443#Traffic%3A%2010%20GB',
            'socks://127.0.0.1:1080#info',
            'socks://192.0.2.1:1#refused',
            'vless://00000000-0000-0000-0000-000000000000@0.0.0.0:1#No%20hosts',
            'trojan://pass-word-1@localhost:443#local',
            'vless://' . self::ID . '@[::1]:443#v6',
            'trojan://pass-word-1@de.example.com:1#port-one',
            $vmess('127.0.0.1', '1'),
            $vmess('x', 443),
            $vmess('de.example.com', 443),
        ]));
    }

    public function testTooLongOrControlCharactersOrTooManyAreCut(): void
    {
        $long = 'vless://' . self::ID . '@de.example.com:443?x=' . str_repeat('a', ConfigLinks::MAX_LENGTH) . '#L';
        self::assertSame([], ConfigLinks::clean([$long, 'vless://' . self::ID . "@de.example.com:443#a\x07b"]));

        $many = array_map(static fn(int $i): string => "trojan://pass-word-{$i}@de.example.com:443#{$i}", range(1, ConfigLinks::MOST + 5));
        self::assertCount(ConfigLinks::MOST, ConfigLinks::clean($many));
    }

    public function testALinkOfBytesThatAreNoTextIsLeftOut(): void
    {
        // A Latin-1 remark in a body read as lines: never kept, so the list always writes as JSON.
        $latin1 = 'trojan://pass-word-1@de.example.com:443#Caf' . "\xE9";
        $kept = 'trojan://pass-word-2@de.example.com:443#Caf%C3%A9';

        self::assertSame([$kept], ConfigLinks::clean([$latin1, 'vless://' . self::ID . "@de.example.com:443?x=\xff\xfe#n", $kept]));
        self::assertSame([$kept], ConfigLinks::fromBody($latin1 . "\n" . $kept));
    }

    public function testARemarkWithSpacesIsKeptItsSpacesEncodedAndCleaningAgainChangesNothing(): void
    {
        $configs = ConfigLinks::clean([
            'vless://' . self::ID . '@de.example.com:443?type=tcp#Germany 1',
            'trojan://pass-word-1@de.example.com:443#آلمان  دو ',
            'trojan://pass word@de.example.com:443#spaces before the name',
        ]);

        self::assertSame(['vless://' . self::ID . '@de.example.com:443?type=tcp#Germany%201', 'trojan://pass-word-1@de.example.com:443#آلمان%20%20دو'], $configs, 'a space before the name is no link');
        self::assertSame(['Germany 1', 'آلمان دو'], array_map(ConfigLinks::name(...), $configs));
        self::assertSame($configs, ConfigLinks::clean($configs), 'what was cleaned is clean');
        $long = 'trojan://pass-word-1@de.example.com:443#' . str_repeat('a ', intdiv(ConfigLinks::MAX_LENGTH, 2) - 20);
        self::assertSame([], ConfigLinks::clean([$long]), 'its length counted as it is kept');
    }

    public function testALinkThatOnlyInstallsASubscriptionInAnAppIsLeftOut(): void
    {
        $config = 'vless://' . self::ID . '@de.example.com:443?type=xhttp&path=%2Fapi&host=cdn.example.com&url=cdn.example.com#DE';

        self::assertSame([$config], ConfigLinks::clean([
            'clash://install-config?url=https://de.example.com/sub/abc/clash&name=Shop',
            'clashmeta://install-config?url=https%3A%2F%2Fde.example.com%2Fsub%2Fabc%2Fclash%2Fmeta%2Fall.yml&name=Shop',
            'sing-box://import-remote-profile?url=https://de.example.com/sub/abc/singbox#Shop',
            'v2rayng://install-config?URL=http://de.example.com/sub/abc',
            $config,
        ]), 'a config whose options name no web address is kept');
    }

    public function testAnInstallingLinkIsSeenHoweverManyOptionsItHas(): void
    {
        $padded = 'clash://install-config?' . str_repeat('a&', 1200) . 'url=https://de.example.com/sub/abc';

        self::assertLessThan(ConfigLinks::MAX_LENGTH, strlen($padded));
        self::assertSame([], ConfigLinks::clean([$padded]), 'more options than PHP reads of a query (max_input_vars)');
    }

    public function testALinkThatInstallsASubscriptionByItsPathIsLeftOut(): void
    {
        $hosted = 'vless://' . self::ID . '@import.example.com:443?type=ws&path=%2Fimport%2Fhttps%3A%2F%2Fcdn.example.com#import/https://de.example.com';
        $remarked = 'trojan://pass-word-1@de.example.com:443#install-config/https://de.example.com/sub';

        self::assertSame([$hosted, $remarked], ConfigLinks::clean([
            'hiddify://import/https://de.example.com/sub/abc/?asn=unknown#Shop',
            'streisand://import/https%3A%2F%2Fde.example.com%2Fsub%2Fabc#Shop',
            'HIDDIFY://Import/HTTP://de.example.com/sub/abc',
            'clash://install-config/https://de.example.com/sub/abc/clash',
            $hosted,
            $remarked,
        ]), 'a web address after import/ or install-config/ in its path; never in a host, the options or the name');
    }

    public function testABodyIsReadAsBase64OrAsLines(): void
    {
        $lines = 'vless://' . self::ID . "@de.example.com:443#A\r\ntrojan://pass-word-1@de.example.com:443#B\n";

        self::assertSame(['vless://' . self::ID . '@de.example.com:443#A', 'trojan://pass-word-1@de.example.com:443#B'], ConfigLinks::fromBody($lines));
        self::assertSame(ConfigLinks::fromBody($lines), ConfigLinks::fromBody(base64_encode($lines)));
        self::assertSame(ConfigLinks::fromBody($lines), ConfigLinks::fromBody(rtrim(strtr(base64_encode($lines), '+/', '-_'), '=')));
        self::assertSame(ConfigLinks::fromBody($lines), ConfigLinks::fromBody(chunk_split(base64_encode($lines), 20, "\n")));
        self::assertSame([], ConfigLinks::fromBody(''));
        self::assertSame([], ConfigLinks::fromBody('<html>not found</html>'));
    }

    public function testABodyOfEndlessLinesIsReadToABound(): void
    {
        $config = 'trojan://pass-word-1@de.example.com:443#B';

        self::assertSame([$config], ConfigLinks::fromBody("{$config}\n" . str_repeat("#\n", 10000) . 'trojan://pass-word-2@de.example.com:443#C'));
    }

    public function testAConfigNamesItself(): void
    {
        self::assertSame('Ali 🇩🇪', ConfigLinks::name('vless://' . self::ID . '@de.example.com:443?type=tcp#Ali%20%F0%9F%87%A9%F0%9F%87%AA'));
        self::assertSame('DE vmess', ConfigLinks::name('vmess://' . base64_encode((string) json_encode(['ps' => 'DE vmess', 'add' => 'de.example.com', 'port' => 443, 'id' => self::ID]))));
        self::assertNull(ConfigLinks::name('trojan://pass-word-1@de.example.com:443'));
        self::assertNull(ConfigLinks::name('trojan://pass-word-1@de.example.com:443#'));
    }

    public function testANameIsOneLineWithoutControlCharacters(): void
    {
        self::assertSame('DE 1 two', ConfigLinks::name('vless://' . self::ID . '@de.example.com:443#%0ADE%091%00%0D%0Atwo%20'));
        self::assertSame('DE vmess', ConfigLinks::name('vmess://' . base64_encode((string) json_encode(['ps' => "DE\nvmess\x07", 'add' => 'de.example.com', 'port' => 443, 'id' => self::ID]))));
        $persian = "آلمان\u{200C}۱";
        self::assertSame($persian, ConfigLinks::name('trojan://pass-word-1@de.example.com:443#' . rawurlencode($persian)), 'a zero-width non-joiner is part of a Persian word');
        self::assertNull(ConfigLinks::name('trojan://pass-word-1@de.example.com:443#%0A%00'));
        self::assertNull(ConfigLinks::name('trojan://pass-word-1@de.example.com:443#%E9'), 'no text');
    }

    public function testOnlyConfigsCarryingTheClientsCredentialsAreKept(): void
    {
        $mine = 'vless://' . strtoupper(self::ID) . '@de.example.com:443#mine';
        $stale = 'vless://aaaaaaaa-1234-4abc-8def-0123456789ab@de.example.com:443#old';
        $trojan = 'trojan://pass-word-1@de.example.com:443#t';

        self::assertSame([$mine, $trojan], ConfigLinks::carrying([$mine, $stale, $trojan, 'wireguard://k@1.2.3.4:1#w'], [self::ID, 'pass-word-1']));
        self::assertSame([], ConfigLinks::carrying([$mine], []));
        self::assertSame([], ConfigLinks::carrying([$mine], ['']));
    }
}
