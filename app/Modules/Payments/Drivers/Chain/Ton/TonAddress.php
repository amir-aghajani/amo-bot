<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Ton;

/**
 * A TON address in its two forms: raw — the workchain and the account's 64 hex digits, `0:B113…`, as toncenter's answers
 * write it, compared here in capitals —, and friendly, which wallets show: 48 characters of base64 over a flag, the
 * workchain, the account and a checksum. Read in plain PHP, so a mistyped one is told without asking anybody.
 */
final class TonAddress
{
    /** The flag byte: whether money the account does not take comes back; and what is added to it on the test network. */
    private const BOUNCEABLE = 0x11;
    private const NON_BOUNCEABLE = 0x51;
    private const TEST = 0x80;

    /** Bytes of a friendly address, and of what its checksum is over. */
    private const BYTES = 36;
    private const BODY = 34;

    /**
     * A wallet's friendly address, either flag, in the one form customers are shown: «UQ…», which money reaches though the
     * wallet was never used. Null for what is no address, one of the test network and one of the masterchain (no wallet's).
     */
    public static function wallet(string $friendly): ?string
    {
        $read = self::read($friendly);
        if ($read === null || $read['flag'] >= self::TEST || $read['workchain'] !== 0) {
            return null;
        }
        $body = chr(self::NON_BOUNCEABLE) . "\0" . $read['account'];

        return strtr(base64_encode($body . pack('n', self::checksum($body))), '+/', '-_');
    }

    /** An address of either form, raw; null for what is none. */
    public static function raw(mixed $address): ?string
    {
        if (!is_string($address)) {
            return null;
        }
        if (preg_match('/\A(?:0|-1):[0-9a-f]{64}\z/i', $address) === 1) {
            return strtoupper($address);
        }
        $read = self::read($address);

        return $read === null ? null : "{$read['workchain']}:" . strtoupper(bin2hex($read['account']));
    }

    /** @return array{flag: int, workchain: int, account: string}|null */
    private static function read(string $friendly): ?array
    {
        if (preg_match('~\A(?:[A-Za-z0-9_-]{48}|[A-Za-z0-9+/]{48})\z~', $friendly) !== 1) {
            return null;
        }
        $bytes = (string) base64_decode(strtr($friendly, '-_', '+/'), true);
        $body = substr($bytes, 0, self::BODY);
        if (strlen($bytes) !== self::BYTES || pack('n', self::checksum($body)) !== substr($bytes, self::BODY)) {
            return null;
        }
        $flag = ord($body[0]);
        $workchain = ['00' => 0, 'ff' => -1][bin2hex($body[1])] ?? null;

        return $workchain === null || !in_array($flag & ~self::TEST, [self::BOUNCEABLE, self::NON_BOUNCEABLE], true)
            ? null
            : ['flag' => $flag, 'workchain' => $workchain, 'account' => substr($body, 2)];
    }

    /** CRC16/XMODEM: polynomial 0x1021 from zero. */
    private static function checksum(string $bytes): int
    {
        $sum = 0;
        foreach (str_split($bytes) as $byte) {
            $sum ^= ord($byte) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $sum = (($sum & 0x8000) !== 0 ? ($sum << 1) ^ 0x1021 : $sum << 1) & 0xFFFF;
            }
        }

        return $sum;
    }
}
