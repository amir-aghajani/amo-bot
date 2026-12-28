<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\ConfigLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A config that is a file's text (a WireGuard `.conf`), carried as one line among a client's config links: the text
 * comes back as it went in, the name is a `.conf`'s that a file can be saved under, and what is no whole file is no
 * file at all.
 */
final class ConfigFileTest extends TestCase
{
    private const CONF = "[Interface]\nPrivateKey = cGFzc3dvcmQtbm90LWEtcmVhbC1rZXktMDEyMzQ1Njc4OWFiY2Q=\nAddress = 10.8.0.2/32\nDNS = 1.1.1.1\n\n[Peer]\nPublicKey = c2VydmVyLXB1YmxpYy1rZXktbm90LXJlYWwtMDEyMzQ1Njc4OWE=\nAllowedIPs = 0.0.0.0/0, ::/0\nEndpoint = vpn.example.com:51820\n";

    public function testAFileGoesAsOneLineAndComesBackAsItWas(): void
    {
        $line = ConfigFile::line('amir_1.conf', self::CONF);

        self::assertNotNull($line);
        self::assertMatchesRegularExpression('~^conf://[A-Za-z0-9_-]+#amir_1\.conf\z~', $line, 'one word, no padding, the name after it');
        self::assertTrue(ConfigFile::is($line));
        $file = ConfigFile::read($line);
        self::assertNotNull($file);
        self::assertSame(['amir_1.conf', self::CONF], [$file->name, $file->text]);

        // As a panel on Windows would write it, and with space around it: the same file.
        self::assertSame($line, ConfigFile::line('amir_1.conf', "\r\n  " . str_replace("\n", "\r\n", self::CONF) . "\n\n"));
        // Persian in a comment of the file is text like any other.
        $named = ConfigFile::read((string) ConfigFile::line('a.conf', "# سرویس امیر\n" . self::CONF));
        self::assertSame("# سرویس امیر\n" . self::CONF, $named?->text);
    }

    public function testItNamesItselfAndItsLineFitsAConfigs(): void
    {
        self::assertSame('amir_1.conf', ConfigLinks::name((string) ConfigFile::line('amir 1.conf', self::CONF)), 'what the bot and the panels call it');
        self::assertLessThanOrEqual(ConfigLinks::MAX_LENGTH, strlen((string) ConfigFile::line(str_repeat('+', 200), str_repeat('a', ConfigFile::TEXT_MOST - 1))), 'the longest file with the longest name still fits a config\'s line');
    }

    public function testANameIsOneAFileCanBeSavedUnder(): void
    {
        $name = static fn(string $given): ?string => ConfigFile::read((string) ConfigFile::line($given, self::CONF))?->name;

        self::assertSame('wg0-amir_1.conf', $name('wg0-amir_1.conf'));
        self::assertSame('amir_1.conf', $name('  amir 1.conf '), 'no space');
        self::assertSame('_.._etc_passwd.conf', $name('../../etc/passwd'), 'no folder to climb, no dot first');
        self::assertSame('config.conf', $name(''));
        self::assertSame('config.conf', $name('سرویس.conf'), 'Latin only, and nothing left of it');
        self::assertSame('config.conf', $name('سرویس'));
        // WireGuard's apps name the tunnel after the file and take 15 characters: a longer `.conf` would not import.
        self::assertSame('amir_1234567890.conf', $name('amir_12345678901234567890.conf'));
        self::assertSame('amir_1234567890.conf', $name('amir_1234567890.conf'), 'fifteen stay');
        self::assertSame('amir_126789.xyz.conf', $name('amir_123456789.xyz.conf'), 'its start and its end');
        self::assertSame(['shopnam345678_1.conf', 'shopnam345678_2.conf'], [$name('shopname_12345678_1.conf'), $name('shopname_12345678_2.conf')], 'two services of one customer stay two tunnels');
        self::assertSame('amir_1234567890.conf', $name('amir_12345678901234567890.CONF'));
        self::assertSame(str_repeat('a', ConfigFile::TUNNEL_MOST) . '.conf', $name(str_repeat('a', 200)), 'without its extension too');
        self::assertSame('config.conf', $name(str_repeat('_', 7) . 'a' . str_repeat('_', 8)), 'nothing left after the cut either');
    }

    /** Whoever wrote the line: the file a customer is sent is a config to import, never a program their computer runs. */
    #[DataProvider('names')]
    public function testAFileIsAConfAndNothingElseHoweverItIsNamed(string $given, string $kept): void
    {
        self::assertSame($kept, ConfigFile::read('conf://W0ludGVyZmFjZV0#' . rawurlencode($given))?->name, 'read');
        self::assertStringEndsWith('#' . $kept, (string) ConfigFile::line($given, self::CONF), 'made');
        self::assertStringEndsWith('#' . $kept, (string) ConfigFile::line($kept, self::CONF), 'a kept name stays as it is');
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'a batch file' => ['update.bat', 'update.bat.conf'];
        yield 'a PowerShell script' => ['WireGuard.ps1', 'WireGuard.ps1.conf'];
        yield 'a page' => ['page.html', 'page.html.conf'];
        yield 'a script' => ['app.vbs', 'app.vbs.conf'];
        yield 'one after a .conf' => ['wg0.conf.cmd', 'wg0.conf.cmd.conf'];
        yield 'one after a .conf, up a folder' => ['../../x.conf.exe', '_.._x.conf.exe.conf'];
        yield 'one cut to a tunnel\'s length' => ['WireGuard-Setup.exe', 'WireGuaetup.exe.conf'];
        yield 'dots at the end, which Windows drops' => ['x.conf.', 'x.conf'];
        yield 'dots at the end of another' => ['x.exe..', 'x.exe.conf'];
        yield 'capitals' => ['amir_1.CONF', 'amir_1.conf'];
        yield 'only an extension' => ['.conf', 'config.conf'];
        yield 'only another extension' => ['.exe', 'exe.conf'];
        yield 'only dots' => ['...', 'config.conf'];
        yield 'none' => ['amir_1', 'amir_1.conf'];
    }

    public function testTheSchemeIsReadInEitherCase(): void
    {
        $line = 'CONF' . substr((string) ConfigFile::line('a.conf', self::CONF), strlen(ConfigFile::SCHEME));

        self::assertTrue(ConfigFile::is($line), 'never shown as a link for a capital letter');
        self::assertSame('a.conf', ConfigFile::read($line)?->name);
        self::assertFalse(ConfigFile::is('config://x'));
    }

    public function testWhatIsNoWholeFileIsNoFile(): void
    {
        self::assertNull(ConfigFile::line('a.conf', ''));
        self::assertNull(ConfigFile::line('a.conf', " \r\n "));
        self::assertNull(ConfigFile::line('a.conf', "bytes \xC3\x28 that are no text"));
        self::assertNull(ConfigFile::line('a.conf', "a\0b"));
        self::assertNull(ConfigFile::line('a.conf', str_repeat('a', ConfigFile::TEXT_MOST)), 'with its line break one byte too long: never half a file');
        self::assertNotNull(ConfigFile::line('a.conf', str_repeat('a', ConfigFile::TEXT_MOST - 1)));

        foreach ([
            'vless://id@vpn.example.com:443#de' => 'a link',
            'conf://' => 'nothing in it',
            'conf://IAo#a.conf' => 'nothing but space in it',
            'conf://not base64!#a.conf' => 'no base64',
            'conf://' . 'AAAA' . '#a.conf' => 'bytes that are no text',
            'conf://W0ludGVyZmFjZV0 #a.conf' => 'two words',
            'config://W0ludGVyZmFjZV0#a.conf' => 'another scheme',
            'conf://' . 'wyg' . '#a.conf' => 'no UTF-8',
        ] as $config => $why) {
            self::assertNull(ConfigFile::read($config), $why);
        }
        self::assertFalse(ConfigFile::is('vless://id@vpn.example.com:443#de'));
        self::assertSame('config.conf', ConfigFile::read('conf://W0ludGVyZmFjZV0')?->name, 'a line without a name is still its file');
    }
}
