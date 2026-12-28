<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

/**
 * A number of a user's row, which the panel keeps as text: its API and its own pages write there what they were sent,
 * and an import whatever it had. One that is no number, or too large to count with, is that user's fault and is said
 * so: read as zero, it would be a user without a limit.
 */
final class XPanelNumber
{
    /**
     * The number in `$field`, `$most` at most; 0 for none, which the panel's pages take the word NULL for too. One below
     * zero is answered as it is.
     *
     * @param array<string, mixed> $row
     * @throws XPanelApiException
     */
    public static function of(array $row, string $field, int $most): float
    {
        $value = $row[$field] ?? '';
        if ($value === '' || $value === 'NULL') {
            return 0.0;
        }

        return is_numeric($value) && (float) $value <= $most ? (float) $value : throw XPanelApiException::unreadableNumber($field);
    }

    /**
     * The whole number in `$field`, a part cut off, from 1 to `$most`; 0 for none, which is an empty one, NULL or a plain
     * 0 alone: any other the panel holds the user to, however small, so one below 1 is no "without a limit".
     *
     * @param array<string, mixed> $row
     * @throws XPanelApiException
     */
    public static function count(array $row, string $field, int $most): int
    {
        if (in_array($row[$field] ?? '', ['', 'NULL', '0', 0], true)) {
            return 0;
        }
        $number = self::of($row, $field, $most);

        return $number >= 1 ? (int) $number : throw XPanelApiException::unreadableNumber($field);
    }
}
