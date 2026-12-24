<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Security\DecryptionException;
use App\Core\Security\Encrypter;
use PHPUnit\Framework\TestCase;

/**
 * Secrets at rest under APP_KEY: read back as they were and only whole, unchanged and under their own key; keyed hashes
 * under keys of their own, one a purpose; and an APP_KEY that is none of 32 bytes refused.
 */
final class EncrypterTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $encrypter = Encrypter::fromKey(Encrypter::generateKey());

        $payload = $encrypter->encrypt('panel-password-تست');

        self::assertNotSame('panel-password-تست', $payload);
        self::assertSame('panel-password-تست', $encrypter->decrypt($payload));
    }

    public function testEachEncryptionUsesAFreshNonce(): void
    {
        $encrypter = Encrypter::fromKey(Encrypter::generateKey());

        self::assertNotSame($encrypter->encrypt('same'), $encrypter->encrypt('same'));
    }

    public function testWrongKeyFails(): void
    {
        $payload = Encrypter::fromKey(Encrypter::generateKey())->encrypt('secret');

        $this->expectException(DecryptionException::class);
        Encrypter::fromKey(Encrypter::generateKey())->decrypt($payload);
    }

    public function testAPayloadChangedOrCutShortAnywhereFails(): void
    {
        $encrypter = Encrypter::fromKey(Encrypter::generateKey());
        $raw = (string) base64_decode($encrypter->encrypt('secret'), true);
        self::assertSame(12 + 16 + 6, strlen($raw), 'the IV, the tag and the text');

        $payloads = ['no base64' => 'not-base64!!', 'nothing' => '', 'cut to its IV and tag' => base64_encode(substr($raw, 0, 28)), 'shorter than those' => base64_encode(substr($raw, 0, 27)), 'its last byte gone' => base64_encode(substr($raw, 0, -1))];
        foreach (['its IV' => 0, 'its tag' => 12, 'its text' => 28] as $part => $at) {
            $changed = $raw;
            $changed[$at] = chr(ord($raw[$at]) ^ 1);
            $payloads["a bit of {$part} changed"] = base64_encode($changed);
        }
        foreach ($payloads as $what => $payload) {
            try {
                $encrypter->decrypt($payload);
                self::fail("{$what}: read all the same");
            } catch (DecryptionException $e) {
                self::assertStringNotContainsString('secret', $e->getMessage(), $what);
            }
        }
        self::assertSame('', $encrypter->decrypt($encrypter->encrypt('')), 'an empty text is one, its payload the IV and the tag alone');
    }

    public function testRejectsKeysOfWrongLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Encrypter::fromKey('base64:' . base64_encode('too-short'));
    }

    public function testAKeyedHashIsMadeUnderAKeyOfItsOwnNeverTheEncryptionKey(): void
    {
        $raw = random_bytes(32);
        $encrypter = Encrypter::fromKey('base64:' . base64_encode($raw));
        $code = 'sign_up|sara@example.com|123456';

        self::assertSame($encrypter->mac($code), $encrypter->mac($code), 'the same text hashes the same');
        self::assertNotSame(hash_hmac('sha256', $code, $raw), $encrypter->mac($code), 'never under the key that encrypts');
        self::assertSame(hash_hmac('sha256', $code, hash_hkdf('sha256', $raw, 32, 'amobot-mac')), $encrypter->mac($code), 'under the key derived from APP_KEY for it');
        self::assertNotSame($encrypter->mac($code), Encrypter::fromKey(Encrypter::generateKey())->mac($code), "another APP_KEY's hash is another");
        self::assertNotSame($encrypter->mac($code), $encrypter->mac($code, 'amobot-altcha'), 'nor does one purpose\'s hash pass for another\'s');
        self::assertSame(hash_hmac('sha256', $code, $encrypter->macKey('amobot-altcha')), $encrypter->mac($code, 'amobot-altcha'), 'the key a hash computed piece by piece is made with');
    }

    public function testEmptyKeyIsNotReady(): void
    {
        $encrypter = Encrypter::fromKey('');

        self::assertFalse($encrypter->isReady());
        $this->expectException(\RuntimeException::class);
        $encrypter->encrypt('x');
    }
}
