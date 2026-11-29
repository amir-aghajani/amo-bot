<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Enums;

/**
 * Which device a tutorial platform («دستگاه») is for. Customers never read it as text: the mini app shows the platform of
 * the customer's own device first and draws its icon by it; the editors offer it by its label.
 */
enum PlatformKind: string
{
    case Android = 'android';
    case Ios = 'ios';
    case Windows = 'windows';
    case Macos = 'macos';
    case Linux = 'linux';
    case Tv = 'tv';
    case Other = 'other';

    /** Its name in the editors (the panels, the bot's «⚙️ مدیریت»). */
    public function label(): string
    {
        return match ($this) {
            self::Android => 'اندروید',
            self::Ios => 'آیفون و آیپد',
            self::Windows => 'ویندوز',
            self::Macos => 'مک',
            self::Linux => 'لینوکس',
            self::Tv => 'تلویزیون',
            self::Other => 'سایر',
        };
    }
}
