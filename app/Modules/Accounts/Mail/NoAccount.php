<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Mail;

use App\Core\Mail\MailBody;
use App\Core\Mail\MailMessage;

/**
 * Sent instead of a reset code to an address without an account: it has none. The request answers the same either way,
 * so only the address's owner learns which — in the same time too where PHP closes a request early, every such email
 * going after the answer (EmailSignIn::forgot()); elsewhere an address told already that day, sent nothing, answers
 * sooner.
 */
final class NoAccount
{
    public static function message(string $to, string $shop): MailMessage
    {
        return MailBody::message($to, "بازیابی رمز عبور {$shop}", $shop, 'حسابی با این ایمیل نیست', [
            "کسی برای این ایمیل در {$shop} رمز عبور تازه خواست، ولی حسابی با این ایمیل در این فروشگاه نیست؛ برای همین کدی نفرستادیم.",
            'اگر با روش دیگری مثل تلگرام یا گوگل وارد می‌شوید، از همان راه وارد شوید.',
            'اگر این درخواست کار شما نبود، لازم نیست کاری بکنید.',
        ]);
    }
}
