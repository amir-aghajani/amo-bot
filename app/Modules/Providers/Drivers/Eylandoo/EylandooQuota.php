<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Eylandoo;

use App\Support\Traffic;

/**
 * A quota as Eylandoo keeps it: a number of `data_limit_unit` (GB or MB, of 1024s, as its maker's bot counts them) with at
 * most two decimals, more of them refused; none (null, or 0) is unlimited. The shop's bytes go as whole GB where they
 * are, else as MB rounded up to a hundredth (STEP), never less than was bought — and what comes back, sent again, is the
 * same quota.
 */
final class EylandooQuota
{
    /**
     * The step a quota is kept in, bytes (Capabilities::$quotaStep): fromPanel(toPanel($bytes)) is $bytes or up to one
     * less than this above it. A hundredth of a MB is 10,485.76 bytes: the round up adds less than that, and the
     * fraction of a byte is dropped, so 10,485 at most.
     */
    public const STEP = 10_486;

    /** The largest quota read, bytes: far past any sold, and what is computed on the way to it stays an integer. */
    private const MOST = PHP_INT_MAX >> 1;

    /** @return array{data_limit: int|float|null, data_limit_unit: string} */
    public static function toPanel(int $bytes): array
    {
        if ($bytes <= 0) {
            return ['data_limit' => null, 'data_limit_unit' => 'GB'];
        }
        if ($bytes % Traffic::GIGABYTE === 0) {
            return ['data_limit' => intdiv($bytes, Traffic::GIGABYTE), 'data_limit_unit' => 'GB'];
        }
        $hundredths = intdiv($bytes, Traffic::MEGABYTE) * 100 + (int) ceil(($bytes % Traffic::MEGABYTE) * 100 / Traffic::MEGABYTE);

        return ['data_limit' => $hundredths % 100 === 0 ? intdiv($hundredths, 100) : $hundredths / 100, 'data_limit_unit' => 'MB'];
    }

    /**
     * The quota an answer says, in bytes, 0 for none; null when it says none it can be read from: no `data_limit` at all,
     * no number, one below zero, smaller than a hundredth or past MOST, another unit. Read as unlimited, that would give
     * traffic away.
     *
     * @param array<mixed> $user
     */
    public static function fromPanel(array $user): ?int
    {
        if (!array_key_exists('data_limit', $user)) {
            return null;
        }
        $limit = $user['data_limit'];
        if ($limit === null || $limit === '') {
            return 0;
        }
        $unit = match ($user['data_limit_unit'] ?? 'GB') {
            'GB', '' => Traffic::GIGABYTE,
            'MB' => Traffic::MEGABYTE,
            default => null,
        };
        if (!is_numeric($limit) || $unit === null || (float) $limit < 0 || (float) $limit * $unit > self::MOST) {
            return null;
        }
        $hundredths = (int) round((float) $limit * 100);
        if ($hundredths === 0) {
            return (float) $limit > 0 ? null : 0;
        }

        return intdiv($hundredths, 100) * $unit + intdiv(($hundredths % 100) * $unit, 100);
    }
}
