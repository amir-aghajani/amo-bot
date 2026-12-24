<?php

declare(strict_types=1);

namespace App\Modules\Auth\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Auth\PanelAuthMiddleware;

/**
 * A sign-in refused, in the words its page shows — the panels' and the website customers' alike. 401 is a sign-in that
 * opened nothing (what the throttle counts, failedSignIn()); 409 a conflict the user can resolve (another agent's
 * session here, an address taken a moment ago); 422 a way in the website has not set up; 403 a banned customer; 502 a
 * provider out of reach; 503 what the host must fix (no login set up, storage unwritable, no email going out).
 */
final class SignInRefusedException extends DomainRuleException
{
    public const WRONG_CREDENTIALS = 'نام کاربری یا رمز عبور اشتباه است.';
    public const NOT_SET_UP = 'ورود به پنل هنوز تنظیم نشده است؛ با «رمز را فراموش کرده‌اید؟» نام کاربری و رمز تازه بگذارید.';
    /** Worded as the agent's login page words it: the main bot's «نمایندگی», then the button. */
    public const LINK_REFUSED = 'این لینک ورود دیگر کار نمی‌کند؛ برای لینک تازه، در ربات اصلی به «نمایندگی» بروید و «🔐 ورود به پنل» را بزنید.';
    /** An agent's link opened where another agent is signed in; said before the link is spent. */
    public const ANOTHER_AGENT = 'در این مرورگر پنل نمایندگی دیگری باز است؛ ورود با این لینک از آن پنل خارج می‌شود.';
    /** The recovery key could not be written to storage/. */
    public const KEY_UNWRITABLE = 'کلید بازیابی در پوشه storage نوشته نشد؛ در File Manager هاست به پوشه storage اجازه نوشتن بدهید و دوباره امتحان کنید.';

    /** An id_token that does not verify (signature, form, unknown key). */
    public const TOKEN_INVALID = 'توکن ورود معتبر نیست؛ دوباره وارد شوید.';
    public const TOKEN_EXPIRED = 'زمان این ورود گذشته است؛ دوباره وارد شوید.';
    /** A token from another issuer, or for another client id. */
    public const TOKEN_ELSEWHERE = 'این ورود برای این وب‌سایت صادر نشده است؛ Client ID وب‌سایت را بررسی کنید.';
    /** A nonce or state never issued, already spent, expired, or not the token's. */
    public const SIGN_IN_SPENT = 'این درخواست ورود منقضی شده یا قبلا استفاده شده است؛ دوباره وارد شوید.';
    public const NO_TELEGRAM_ID = 'تلگرام شناسه حساب را نفرستاد؛ ورود باید دسترسی profile را بخواهد.';
    public const CODE_REFUSED = 'تلگرام کد ورود را نپذیرفت؛ دوباره وارد شوید.';
    public const TELEGRAM_OFF = 'ورود با تلگرام برای این وب‌سایت فعال نیست.';
    public const REDIRECT_OFF = 'ورود با redirect برای این وب‌سایت آماده نیست؛ Client Secret تلگرام در پنل وارد نشده است.';
    public const BANNED = 'حساب کاربری شما مسدود شده است.';
    /**
     * A Google account whose address belongs to an account that may not take it on by the address alone: one with
     * two-factor sign-in on (an address is no way past the second step), or one another Google account signs in to.
     */
    public const GOOGLE_ACCOUNT_EXISTS = 'این ایمیل از قبل حساب دارد؛ با روش همیشگی‌تان وارد شوید و گوگل را از تنظیمات حساب وصل کنید.';
    /** One answer whichever is wrong, so nobody learns which addresses have an account. */
    public const WRONG_EMAIL_OR_PASSWORD = 'ایمیل یا رمز عبور درست نیست.';
    public const EMAIL_OFF = 'ثبت‌نام با ایمیل برای این وب‌سایت فعال نیست.';
    public const MAIL_OFF = 'فعلا ایمیلی از این فروشگاه فرستاده نمی‌شود؛ کمی بعد دوباره امتحان کنید یا از راه دیگری وارد شوید.';
    public const EMAIL_TAKEN = 'با این ایمیل همین حالا حسابی ساخته شد؛ با ایمیل و رمز عبور وارد شوید.';
    /** A forgotten password of an account that holds a role in running the shop, without two-factor sign-in: a mailbox alone sets none. */
    public const STAFF_RESET = 'رمز این حساب با کد ایمیلی عوض نمی‌شود، چون در مدیریت فروشگاه نقش دارد؛ با تلگرام یا گوگل وارد شوید، ایمیل را از حساب جدا کنید و دوباره با رمز تازه اضافه کنید.';
    public const GOOGLE_OFF = 'ورود با Google برای این وب‌سایت فعال نیست.';
    /** A nonce asked while neither sign-in that brings one back (Telegram's, Google's) is on. */
    public const ID_TOKEN_OFF = 'ورود با تلگرام و Google برای این وب‌سایت فعال نیست.';
    public const GOOGLE_UNREACHABLE = 'Google در دسترس نبود؛ چند لحظه بعد دوباره امتحان کنید.';
    /** Sign-in by SMS asked of a site that does not take it: switched off, or no SMS goes out for it. */
    public const PHONE_OFF = 'ورود با شماره موبایل برای این وب‌سایت فعال نیست.';
    /** The shop's or the installation's budget of codes by SMS is spent for now. */
    public const SMS_OFF = 'فعلا پیامکی از این فروشگاه فرستاده نمی‌شود؛ کمی بعد دوباره امتحان کنید یا از راه دیگری وارد شوید.';

    /** The mini app's launch data does not hold: not Telegram's for this bot, or too old. */
    public const LAUNCH_REFUSED = 'ورود از مینی‌اپ تایید نشد؛ مینی‌اپ را ببندید و دوباره از ربات باز کنید.';

    private function __construct(
        string $message,
        private readonly int $status,
        ?\Throwable $previous = null,
        /** The one request field it is about, if any. */
        private readonly ?string $about = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function wrongCredentials(): self
    {
        return new self(self::WRONG_CREDENTIALS, 401);
    }

    public static function notSetUp(): self
    {
        return new self(self::NOT_SET_UP, 503);
    }

    public static function linkRefused(): self
    {
        return new self(self::LINK_REFUSED, 401);
    }

    public static function anotherAgent(): self
    {
        return new self(self::ANOTHER_AGENT, 409, about: 'replace');
    }

    /** A session that ended while the request ran: a 401 like the guard's. */
    public static function signedOut(): self
    {
        return new self(PanelAuthMiddleware::SIGNED_OUT, 401);
    }

    public static function keyUnwritable(): self
    {
        return new self(self::KEY_UNWRITABLE, 503);
    }

    public static function tokenInvalid(): self
    {
        return new self(self::TOKEN_INVALID, 401);
    }

    public static function tokenExpired(): self
    {
        return new self(self::TOKEN_EXPIRED, 401);
    }

    public static function tokenElsewhere(): self
    {
        return new self(self::TOKEN_ELSEWHERE, 401);
    }

    public static function signInSpent(): self
    {
        return new self(self::SIGN_IN_SPENT, 401);
    }

    public static function noTelegramId(): self
    {
        return new self(self::NO_TELEGRAM_ID, 401);
    }

    public static function codeRefused(): self
    {
        return new self(self::CODE_REFUSED, 401);
    }

    public static function telegramOff(): self
    {
        return new self(self::TELEGRAM_OFF, 422);
    }

    public static function redirectOff(): self
    {
        return new self(self::REDIRECT_OFF, 422);
    }

    public static function banned(): self
    {
        return new self(self::BANNED, 403);
    }

    public static function googleAccountExists(): self
    {
        return new self(self::GOOGLE_ACCOUNT_EXISTS, 409);
    }

    public static function wrongEmailOrPassword(): self
    {
        return new self(self::WRONG_EMAIL_OR_PASSWORD, 401);
    }

    public static function emailOff(): self
    {
        return new self(self::EMAIL_OFF, 422);
    }

    public static function mailOff(): self
    {
        return new self(self::MAIL_OFF, 503);
    }

    public static function emailTaken(): self
    {
        return new self(self::EMAIL_TAKEN, 409);
    }

    public static function staffReset(): self
    {
        return new self(self::STAFF_RESET, 403);
    }

    public static function googleOff(): self
    {
        return new self(self::GOOGLE_OFF, 422);
    }

    public static function idTokenOff(): self
    {
        return new self(self::ID_TOKEN_OFF, 422);
    }

    public static function phoneOff(): self
    {
        return new self(self::PHONE_OFF, 422);
    }

    public static function smsOff(): self
    {
        return new self(self::SMS_OFF, 503);
    }

    public static function launchRefused(): self
    {
        return new self(self::LAUNCH_REFUSED, 401);
    }

    public static function googleUnreachable(\Throwable $previous): self
    {
        return new self(self::GOOGLE_UNREACHABLE, 502, $previous);
    }

    public function status(): int
    {
        return $this->status;
    }

    protected function field(): ?string
    {
        return $this->about;
    }

    /** Whether this is a sign-in that opened nothing (what a throttle counts), not one the shop does not take at all. */
    public function failedSignIn(): bool
    {
        return $this->status === 401;
    }
}
