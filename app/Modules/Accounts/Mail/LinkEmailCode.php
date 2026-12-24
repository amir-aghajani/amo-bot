<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Mail;

use App\Core\Mail\MailBody;
use App\Core\Mail\MailMessage;
use App\Modules\Accounts\Services\AuthChallenges;
use App\Support\Persian;

/** The code that proves an address a signed-in customer adds to their account — on the website or in the mini app. */
final class LinkEmailCode
{
    public static function message(string $to, string $shop, string $code): MailMessage
    {
        return MailBody::message($to, "کد تایید ایمیل حساب {$shop}", $shop, 'افزودن ایمیل به حساب', [
            "برای اینکه این ایمیل به حساب‌تان در {$shop} اضافه شود و بتوانید با آن وارد شوید، این کد را در همان صفحه‌ای که ایمیل را نوشتید وارد کنید:",
        ], $code, [
            'این کد تا ' . Persian::digits((string) intdiv(AuthChallenges::CODE_SECONDS, 60)) . ' دقیقه دیگر کار می‌کند.',
            'اگر این درخواست کار شما نبود، این پیام را نادیده بگیرید؛ بدون این کد چیزی تغییر نمی‌کند.',
        ]);
    }
}
