<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Mail;

use App\Core\Mail\MailBody;
use App\Core\Mail\MailMessage;

/**
 * Sent instead of a sign-up code to an address that has an account: it has one, and the way back in. The sign-up answers
 * the same either way, so only the address's owner learns which.
 */
final class AlreadyRegistered
{
    public static function message(string $to, string $shop): MailMessage
    {
        return MailBody::message($to, "حساب شما در {$shop}", $shop, 'شما از قبل حساب دارید', [
            "کسی خواست با این ایمیل در {$shop} ثبت‌نام کند، ولی شما از قبل با همین ایمیل در این فروشگاه حساب دارید؛ حساب تازه‌ای ساخته نشد.",
            'از همان راهی وارد شوید که قبلا وارد می‌شدید. اگر رمز عبور ندارید یا آن را فراموش کرده‌اید، در صفحه ورود وب‌سایت «فراموشی رمز عبور» را بزنید.',
            'اگر این کار شما نبود، لازم نیست کاری بکنید؛ حساب شما تغییری نکرده است.',
        ]);
    }
}
