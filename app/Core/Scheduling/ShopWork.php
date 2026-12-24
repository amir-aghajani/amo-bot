<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

/**
 * The long works on the whole shop, of which one runs at a time (ShopWorks): an update installed or taken back, a backup
 * restored, an import's data kept, read or written.
 */
enum ShopWork: string
{
    case Install = 'install';
    case Restore = 'restore';
    case Import = 'import';

    /** What another of them is told while this one runs. */
    public function busy(): string
    {
        return match ($this) {
            self::Install => 'نسخه تازه همین حالا در حال نصب است؛ چند لحظه صبر کنید و دوباره امتحان کنید.',
            self::Restore => 'یک بازگردانی همین حالا در جریان است؛ تا تمام شدنش صبر کنید.',
            self::Import => 'انتقال از ربات دیگر همین حالا در جریان است؛ تا تمام شدنش صبر کنید، یا از «انتقال از ربات دیگر» لغوش کنید.',
        };
    }
}
