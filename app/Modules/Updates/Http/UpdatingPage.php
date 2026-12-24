<?php

declare(strict_types=1);

namespace App\Modules\Updates\Http;

use App\Modules\Updates\Maintenance;

/**
 * What a browser gets while an update holds the shop: a small page that asks its own address again every few seconds, so
 * the customer sees what they came for the moment the shop opens — one coming back from a gateway above all: what the
 * gateway named is in that address. No script, nothing loaded; made without the app (public/index.php).
 */
final class UpdatingPage
{
    /** Its headers: a policy of its own (the API's would sandbox it), its styles inline; and never kept. */
    public const HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
        'Cache-Control' => 'no-store',
    ];

    public const TITLE = 'فروشگاه در حال به‌روزرسانی است';

    /** For a customer sent back by a gateway. */
    public const PAYMENT = 'اگر پرداخت را کامل کرده‌اید، دوباره پرداخت نکنید: به‌روزرسانی که تمام شد، پرداخت شما بررسی و ثبت می‌شود. این صفحه را باز نگه دارید؛ نتیجه همین‌جا نشان داده می‌شود.';

    /** For any other page of the shop. */
    public const ANY = 'این کار معمولا چند لحظه طول می‌کشد. صفحه را باز نگه دارید؛ به‌روزرسانی که تمام شد، خودش باز می‌شود.';

    /** Whether the request is a browser's, asking for a page. */
    public static function isFor(string $accept): bool
    {
        return str_contains($accept, 'text/html');
    }

    /** The page, saying `$text`. */
    public static function html(string $text): string
    {
        return '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<meta http-equiv="refresh" content="' . Maintenance::RETRY_SECONDS . '"><title>' . self::TITLE . '</title></head>'
            . '<body style="margin:0;padding:32px 16px;background:#f4f4f5;direction:rtl;text-align:right;font-family:Tahoma,\'Segoe UI\',Arial,sans-serif;color:#18181b;">'
            . '<main style="max-width:440px;margin:0 auto;padding:24px;border:1px solid #e4e4e7;border-radius:14px;background:#ffffff;">'
            . '<h1 style="margin:0 0 12px;font-size:19px;line-height:1.6;">' . self::TITLE . '</h1>'
            . '<p style="margin:0;font-size:15px;line-height:1.9;">' . htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>'
            . '</main></body></html>';
    }
}
