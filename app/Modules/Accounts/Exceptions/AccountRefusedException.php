<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Accounts\Http\StaffSignInMiddleware;

/**
 * A change a website customer asks of their own account that the shop refuses (a 422, worded for them): two-factor sign-in
 * and password rules, ways in added or removed, merge tickets and the merges AccountMerger refuses.
 */
final class AccountRefusedException extends DomainRuleException
{
    public const TWO_FACTOR_NEEDS_PASSWORD = 'ورود دو مرحله‌ای برای ورود با ایمیل و رمز است؛ اول ایمیل و رمز عبور را به حساب اضافه کنید.';
    public const TWO_FACTOR_ON = 'ورود دو مرحله‌ای این حساب از قبل روشن است؛ برای کلید تازه، اول آن را خاموش کنید.';
    public const TWO_FACTOR_OFF = 'ورود دو مرحله‌ای این حساب روشن نیست.';
    public const NEEDS_EMAIL = 'اول یک ایمیل به حساب اضافه کنید.';
    public const OTHER_TELEGRAM = 'این حساب به حساب تلگرام دیگری وصل است؛ اول آن را جدا کنید.';
    public const OTHER_GOOGLE = 'این حساب به حساب گوگل دیگری وصل است؛ اول آن را جدا کنید.';
    public const HAS_EMAIL = 'این حساب از قبل ایمیل دارد؛ برای ایمیل تازه، اول آن را جدا کنید.';
    public const HAS_PHONE = 'این حساب شماره موبایل دارد؛ برای شماره تازه، اول آن را جدا کنید.';
    public const NOT_LINKED = 'این روش ورود به حساب وصل نیست.';
    public const LAST_WAY_IN = 'حداقل یک روش ورود باید بماند.';
    public const OFFER_GONE = 'این پیشنهاد ادغام دیگر معتبر نیست؛ دوباره تلاش کنید.';
    public const TWO_FACTOR_ACCOUNT = 'این ایمیل به حسابی با ورود دو مرحله‌ای وصل است؛ برای یکی کردن دو حساب، با همان ایمیل وارد شوید و روش ورود این حساب را از آنجا وصل کنید.';
    public const TWO_FACTOR_NUMBER = 'این شماره به حسابی با ورود دو مرحله‌ای وصل است؛ برای یکی کردن دو حساب، به همان حساب وارد شوید و روش ورود این حساب را از آنجا وصل کنید.';
    public const SAME_ACCOUNT = 'هر دو یک حساب هستند؛ چیزی برای ادغام نیست.';
    public const BANNED = 'یکی از دو حساب مسدود است؛ ادغام انجام نمی‌شود.';
    public const BOTH_HAVE = 'هر کدام از دو حساب %s جداگانه دارد؛ اول آن را از یکی از حساب‌ها جدا کنید.';
    public const BOTH_AGENTS = 'هر دو حساب نماینده هستند؛ دو نماینده با هم ادغام نمی‌شوند.';
    public const STAFF_TELEGRAM = 'این حساب در مدیریت فروشگاه نقش دارد و این نقش به همین حساب تلگرام داده شده است؛ برای همین تلگرامش از وب‌سایت جدا نمی‌شود. اگر نقش باید به حساب دیگری برسد، از مالک فروشگاه بخواهید.';
    public const STAFF_ACCOUNT = 'این روش ورود مال حساب دیگری است و آن حساب از اینجا با این یکی ادغام نمی‌شود؛ با تلگرام به همان حساب وارد شوید و روش ورود این حساب را از آنجا وصل کنید.';
    public const NOT_MINI_APP_SESSION = 'تایید با اثر انگشت یا چهره فقط وقتی کار می‌کند که با خود مینی‌اپ وارد شده باشید.';

    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /** A fingerprint secret asked for on a session the mini app's launch data did not sign in. */
    public static function notMiniAppSession(): self
    {
        return new self(self::NOT_MINI_APP_SESSION);
    }

    public static function twoFactorNeedsPassword(): self
    {
        return new self(self::TWO_FACTOR_NEEDS_PASSWORD);
    }

    public static function twoFactorOn(): self
    {
        return new self(self::TWO_FACTOR_ON);
    }

    public static function twoFactorOff(): self
    {
        return new self(self::TWO_FACTOR_OFF);
    }

    public static function needsEmail(): self
    {
        return new self(self::NEEDS_EMAIL);
    }

    public static function otherTelegram(): self
    {
        return new self(self::OTHER_TELEGRAM);
    }

    public static function otherGoogle(): self
    {
        return new self(self::OTHER_GOOGLE);
    }

    public static function hasEmail(): self
    {
        return new self(self::HAS_EMAIL);
    }

    public static function hasPhone(): self
    {
        return new self(self::HAS_PHONE);
    }

    public static function notLinked(): self
    {
        return new self(self::NOT_LINKED);
    }

    public static function lastWayIn(): self
    {
        return new self(self::LAST_WAY_IN);
    }

    public static function offerGone(): self
    {
        return new self(self::OFFER_GONE);
    }

    /** A merge by an email address — or, `$byNumber`, a mobile number — alone, which would get past the other account's second step. */
    public static function twoFactorAccount(bool $byNumber = false): self
    {
        return new self($byNumber ? self::TWO_FACTOR_NUMBER : self::TWO_FACTOR_ACCOUNT);
    }

    /** The Telegram account a role in running the shop was given to, taken off the account that holds it. */
    public static function staffTelegram(): self
    {
        return new self(self::STAFF_TELEGRAM);
    }

    /** A merge with another account that holds a role, asked from this one: it is made from there. Says nothing of the role. */
    public static function staffAccount(): self
    {
        return new self(self::STAFF_ACCOUNT);
    }

    /** A role given while a weak session was changing a way in: what StaffSignInMiddleware refuses from then on. */
    public static function staffWeakSignIn(): self
    {
        return new self(StaffSignInMiddleware::SIGN_IN_STRONGLY);
    }

    public static function sameAccount(): self
    {
        return new self(self::SAME_ACCOUNT);
    }

    public static function banned(): self
    {
        return new self(self::BANNED);
    }

    /** @param non-empty-list<string> $kinds The kinds of way in both have, a different one each: «تلگرام», «ایمیل» */
    public static function bothHave(array $kinds): self
    {
        return new self(sprintf(self::BOTH_HAVE, implode(' و ', $kinds)));
    }

    public static function bothAgents(): self
    {
        return new self(self::BOTH_AGENTS);
    }
}
