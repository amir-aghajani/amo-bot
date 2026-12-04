<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Modules\Providers\Drivers\Hiddify\HiddifyKeys;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The secrets a Hiddify user is known by, minted as Hiddify mints them: version-4 UUIDs, WireGuard keys as `wg genkey`
 * writes them (pinned to RFC 7748's X25519 vector) and an Ed25519 pair as Python's `cryptography` serializes it —
 * OpenSSH's own private key container, and an "ssh-ed25519" line (pinned to RFC 8032's first vector).
 */
final class HiddifyKeysTest extends TestCase
{
    /** RFC 7748 §6.1: Alice's private key and its public key. */
    private const X25519_SECRET = '77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a';
    private const X25519_PUBLIC = '8520f0098930a754748b7ddcb43ef75a0dbf3a0d26381af4eba4a98eaa9b4e6a';

    /** RFC 8032 §7.1, test 1: the secret key (a seed) and its public key. */
    private const ED25519_SEED = '9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60';
    private const ED25519_PUBLIC = 'd75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a';

    private const UUID4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public function testAUuidIsVersionFourInLowerCase(): void
    {
        self::assertMatchesRegularExpression(self::UUID4, HiddifyKeys::uuid4());
        self::assertNotSame(HiddifyKeys::uuid4(), HiddifyKeys::uuid4());
        self::assertSame('abcdef01-2345-4789-bbcd-ef0123456789', HiddifyKeys::uuidOf('ABCDEF0123456789FBCDEF0123456789FFFF'), 'the first 32 digits, the version and variant set');
        self::assertSame('abcdef01-2345-6789-fbcd-ef0123456789', HiddifyKeys::format('ABCDEF0123456789FBCDEF0123456789'), 'written as it is');
    }

    #[RequiresPhpExtension('sodium')]
    public function testWireGuardKeysAreAClampedX25519PairAndAPresharedKey(): void
    {
        $keys = HiddifyKeys::wireGuard((string) hex2bin(self::X25519_SECRET), str_repeat("\x07", 32));

        self::assertSame(self::X25519_PUBLIC, bin2hex((string) base64_decode($keys['wg_pub'], true)));
        $secret = (string) base64_decode($keys['wg_pk'], true);
        self::assertSame('70', bin2hex($secret[0]), 'clamped as wg genkey does');
        self::assertSame('6a', bin2hex($secret[31]));
        self::assertSame(base64_encode(str_repeat("\x07", 32)), $keys['wg_psk']);

        $fresh = HiddifyKeys::wireGuard();
        foreach ($fresh as $key) {
            self::assertMatchesRegularExpression('#^[A-Za-z0-9+/]{43}=$#', $key, 'standard base64 of 32 bytes');
        }
        self::assertSame($fresh['wg_pub'], base64_encode(sodium_crypto_scalarmult_base((string) base64_decode($fresh['wg_pk'], true))));
    }

    #[RequiresPhpExtension('sodium')]
    public function testAnSshPairIsOpenSshsOwnContainerAndItsPublicLine(): void
    {
        $keys = HiddifyKeys::ssh((string) hex2bin(self::ED25519_SEED), 0x01020304);

        $blob = self::string('ssh-ed25519') . self::string((string) hex2bin(self::ED25519_PUBLIC));
        self::assertSame('ssh-ed25519 ' . base64_encode($blob), $keys['ed25519_public_key'], 'no comment, as cryptography writes it');

        $pem = $keys['ed25519_private_key'];
        self::assertStringStartsWith("-----BEGIN OPENSSH PRIVATE KEY-----\n", $pem);
        self::assertStringEndsWith("\n-----END OPENSSH PRIVATE KEY-----\n", $pem);
        $lines = explode("\n", trim($pem));
        foreach (array_slice($lines, 1, -1) as $line) {
            self::assertLessThanOrEqual(70, strlen($line), 'wrapped as OpenSSH wraps it');
        }

        $key = (string) base64_decode(implode('', array_slice($lines, 1, -1)), true);
        $at = 0;
        self::assertSame("openssh-key-v1\0", substr($key, 0, 15));
        $at = 15;
        self::assertSame(['none', 'none', ''], [self::read($key, $at), self::read($key, $at), self::read($key, $at)], 'no cipher, no KDF');
        self::assertSame(1, unpack('N', substr($key, $at, 4))[1]);
        $at += 4;
        self::assertSame($blob, self::read($key, $at), 'the public key');
        $private = self::read($key, $at);
        self::assertSame(strlen($key), $at, 'nothing after');

        self::assertSame(0, strlen($private) % 8, 'padded to the block');
        $at = 0;
        self::assertSame([0x01020304, 0x01020304], array_values(unpack('N2', substr($private, 0, 8))), 'the check number twice');
        $at = 8;
        self::assertSame('ssh-ed25519', self::read($private, $at));
        self::assertSame(self::ED25519_PUBLIC, bin2hex(self::read($private, $at)));
        $secret = self::read($private, $at);
        self::assertSame(self::ED25519_SEED . self::ED25519_PUBLIC, bin2hex($secret), 'the seed, then the public key');
        self::assertSame('', self::read($private, $at), 'an empty comment');
        self::assertSame(substr("\x01\x02\x03\x04\x05\x06\x07", 0, strlen($private) - $at), substr($private, $at), 'padding 1, 2, 3, …');

        $fresh = HiddifyKeys::ssh();
        self::assertNotSame($fresh['ed25519_public_key'], $keys['ed25519_public_key']);
    }

    public function testItSaysWhetherThisPhpCanMintTheKeys(): void
    {
        self::assertSame(extension_loaded('sodium'), HiddifyKeys::available());
    }

    private static function string(string $bytes): string
    {
        return pack('N', strlen($bytes)) . $bytes;
    }

    /** An SSH string at `$at`, which moves past it. */
    private static function read(string $bytes, int &$at): string
    {
        $length = unpack('N', substr($bytes, $at, 4));
        $length = is_array($length) && is_int($length[1] ?? null) ? $length[1] : 0;
        $value = substr($bytes, $at + 4, $length);
        $at += 4 + $length;

        return $value;
    }
}
