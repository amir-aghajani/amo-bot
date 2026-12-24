<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Core\Support\Files;

/**
 * Holds the shop while an update works. While it swaps the app's files, public/index.php answers every other request a
 * 503 with Retry-After before loading the app: the flag (storage/updating.flag) holds the time the work last said it is
 * alive, and one older than SECONDS is ignored, so a crashed update never keeps the owner out of their panel. The files in
 * place, the shop stays held for as long as its database is behind them (UpdatingMiddleware), flag or none.
 */
final class Maintenance
{
    /** The flag's path from the app's folder; public/index.php reads it before there is a container. */
    public const FLAG = 'storage/updating.flag';

    /** How long a flag holds after its last refresh: an install's longest part, with room. */
    public const SECONDS = 120;

    /** The answer every request gets while an update installs. */
    public const MESSAGE = 'فروشگاه در حال به‌روزرسانی است؛ چند لحظه دیگر دوباره امتحان کنید.';

    /** The owner's panel's own answer while the database waits for its upgrades: nothing moves until they press it. */
    public const UNFINISHED = 'به‌روزرسانی فروشگاه هنوز تمام نشده است. صفحه را تازه کنید و دکمه «ادامه به‌روزرسانی» را بزنید؛ تا آن وقت فروشگاه به مشتری‌ها جواب «در حال به‌روزرسانی» می‌دهد.';

    public const UNWRITABLE = 'فایل storage/updating.flag ساخته نشد و بدون آن نمی‌شود فروشگاه را هنگام نصب موقتا بست؛ اجازه نوشتن در پوشه storage را بررسی کنید.';

    /** The longest a held request is told to wait before it asks again: an install takes seconds. */
    public const RETRY_SECONDS = 10;

    /** How often a long work refreshes the hold (keep()): well within SECONDS, never a write per query. */
    private const REFRESH_SECONDS = 10;

    /** When this process last wrote the flag. */
    private int $heldAt = 0;

    public function __construct(private readonly string $flag) {}

    /**
     * Hold the shop, or refresh the hold.
     *
     * @throws \RuntimeException when the flag cannot be written
     */
    public function hold(): void
    {
        $now = time();
        Files::writeAtomically($this->flag, (string) $now);
        $this->heldAt = $now;
    }

    /**
     * Keep the hold alive from inside a long work: refreshed once REFRESH_SECONDS passed since it was last written. A flag
     * that cannot be written now stops nothing: the database is behind the files, which holds the shop too.
     */
    public function keep(): void
    {
        if (time() - $this->heldAt < self::REFRESH_SECONDS) {
            return;
        }
        try {
            $this->hold();
        } catch (\RuntimeException) {
            $this->heldAt = time();
        }
    }

    /** The shop open again. */
    public function release(): void
    {
        Files::delete($this->flag);
    }

    /** The Retry-After seconds while the flag at `$flag` holds the shop; null when none, stale or unreadable. */
    public static function retryAfter(string $flag, int $now): ?int
    {
        $since = trim(Files::read($flag) ?? '');
        $left = preg_match('/^\d{1,12}$/D', $since) === 1 ? (int) $since + self::SECONDS - $now : 0;

        return $left > 0 && $left <= self::SECONDS ? min($left, self::RETRY_SECONDS) : null;
    }
}
