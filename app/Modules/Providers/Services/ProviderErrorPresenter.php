<?php

declare(strict_types=1);

namespace App\Modules\Providers\Services;

use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Persian;
use App\Support\Text;

/**
 * A connector failure in words, for two audiences. The owner, who runs the servers, gets the diagnosis — the same for
 * every panel, with the connector's remedy (`hint`) appended — and the technical detail apart (the panel's own words,
 * cURL's, where a redirect points): explain(), describe(). Anyone else (an agent, a website admin, an agent's report
 * group) gets summary(): what happened in a word, never the panel's host, path or answers. The caller decides which by
 * who reads it.
 */
final class ProviderErrorPresenter
{
    /** The most of a panel's own words (or of the address it redirects to) shown and kept: a panel sets no such limit. */
    private const WORDS_MAX = 500;

    /** @return array{message: string, detail: string} The owner's diagnosis and its technical detail. */
    public static function explain(ProviderException $e): array
    {
        [$message, $detail] = match (true) {
            $e instanceof ConnectionException => [self::withHint(self::connection($e->failure), $e->hint), $e->detail],
            $e instanceof AuthenticationException => [self::withHint(self::authentication($e), $e->hint), $e->panelMessage],
            $e instanceof UnexpectedResponseException => [self::withHint(self::unexpected($e), $e->hint), $e->isRedirect() ? '' : $e->excerpt],
            $e instanceof ResponseTooLargeException => [sprintf($e->most < PanelHttp::ANSWER_MOST
                ? "پاسخ پنل بزرگ‌تر از %s مگابایت بود و حافظه PHP این هاست برای خواندنش کافی نیست؛ \u{2068}memory_limit\u{2069} را در تنظیمات PHP هاست بیشتر کنید. اگر کاربرهای این پنل زیاد نیستند، آدرس آن را بررسی کنید."
                : 'پاسخ پنل بزرگ‌تر از %s مگابایت بود و خوانده نشد؛ مطمئن شوید آدرس پنل همان آدرس API آن است.', Persian::digits(intdiv($e->most, 1024 * 1024))), ''],
            $e instanceof NotFoundException => ['موردی که خواسته شد روی پنل پیدا نشد.', $e->getMessage()],
            $e instanceof UnsupportedOperationException => ['این پنل چنین امکانی ندارد.', $e->getMessage()],
            $e instanceof PanelApiException => [self::withHint('پنل درخواست را رد کرد.', $e->hint), $e->panelMessage !== '' ? $e->panelMessage : self::http($e->httpStatus)],
            default => ['ارتباط با پنل به مشکل خورد.', $e->getMessage()],
        };

        $left = $e->leftClient();

        return ['message' => $left === null ? $message : self::withHint($message, self::leftClient($left, $e->leftRetried())), 'detail' => self::line($detail)];
    }

    /**
     * What to do about a client the panel may have been left with (ProviderException::maybeLeft()) — `$retried`: one its
     * order's next try looks for and delivers.
     */
    public static function leftClient(string $name, bool $retried = false): string
    {
        return sprintf($retried
            ? 'شاید کلاینت %s روی پنل ساخته شده باشد. با «تلاش دوباره برای تحویل»، اگر آنجا باشد همان به مشتری می‌رسد و دوباره ساخته نمی‌شود. اگر مبلغ سفارش را برمی‌گردانید، خودتان از پنل حذفش کنید.'
            : 'شاید کلاینت %s روی پنل ساخته شده باشد؛ اگر آنجا هست و سرویس کسی نیست، از خود پنل حذفش کنید.', Text::isolated($name));
    }

    /** The owner's diagnosis on one line, the detail in parentheses: a server's `last_error`, a grant's failures. */
    public static function describe(ProviderException $e): string
    {
        ['message' => $message, 'detail' => $detail] = self::explain($e);

        return self::join($message, $detail);
    }

    /** What anyone but the owner may read: what happened in a word, nothing of the panel itself. */
    public static function summary(ProviderException $e): string
    {
        return match (true) {
            $e->unavailable() => 'سرور در دسترس نبود.',
            $e instanceof NotFoundException => 'این سرویس روی سرور پیدا نشد.',
            $e instanceof UnsupportedOperationException => 'این سرور چنین امکانی ندارد.',
            $e instanceof PanelApiException => 'سرور درخواست را نپذیرفت.',
            default => 'ارتباط با سرور به مشکل خورد.',
        };
    }

    /** A diagnosis and its detail on one line. */
    public static function join(string $message, string $detail): string
    {
        return $detail === '' ? $message : "{$message} ({$detail})";
    }

    /**
     * A line join() made, apart again — the screens show the detail on a line of its own, left to right: the parentheses
     * that close it, after a diagnosis (which ends with its full stop). A line of another shape is all diagnosis.
     *
     * @return array{message: string, detail: string}
     */
    public static function split(string $line): array
    {
        if (str_ends_with($line, ')')) {
            // Back to the parenthesis that opens the last one, bytewise: a parenthesis is never part of another UTF-8 character.
            $depth = 0;
            for ($open = strlen($line) - 1; $open > 0; $open--) {
                $depth += match ($line[$open]) {
                    ')' => 1,
                    '(' => -1,
                    default => 0,
                };
                if ($depth === 0) {
                    $message = substr($line, 0, $open - 1);
                    if ($line[$open - 1] === ' ' && str_ends_with($message, '.')) {
                        return ['message' => $message, 'detail' => substr($line, $open + 1, -1)];
                    }
                    break;
                }
            }
        }

        return ['message' => $line, 'detail' => ''];
    }

    private static function connection(ConnectionFailure $failure): string
    {
        return match ($failure) {
            ConnectionFailure::Address => 'آدرس پنل این سرور درست نیست؛ آن را در تنظیمات اتصال سرور اصلاح کنید.',
            ConnectionFailure::Dns => 'نام دامنه پنل پیدا نشد؛ آدرس پنل را بررسی کنید.',
            ConnectionFailure::Refused => 'پنل روی این آدرس و پورت پاسخ نمی‌دهد؛ پورت، فایروال و روشن بودن سرور را بررسی کنید.',
            ConnectionFailure::Timeout => 'پنل جواب نداد (تایم‌اوت)؛ دسترسی شبکه را بررسی کنید یا «تایم‌اوت اتصال» را در تنظیمات اتصال سرور بیشتر کنید.',
            ConnectionFailure::Tls => 'گواهی TLS پنل معتبر نیست؛ اگر گواهی خودامضا است، «بررسی گواهی TLS» را خاموش کنید.',
            ConnectionFailure::Proxy => 'اتصال از طریق پراکسی SOCKS5 سرور برقرار نشد؛ آدرس و پورت پراکسی، نام کاربری و رمز آن، و دسترسی پراکسی به آدرس پنل را بررسی کنید.',
            ConnectionFailure::Other => 'اتصال به پنل برقرار نشد؛ آدرس، پورت و دسترسی شبکه را بررسی کنید.',
        };
    }

    /** A refused token says the status it came with, when it came with one (Hiddify before 14 refuses with a 403). */
    private static function authentication(AuthenticationException $e): string
    {
        return match ($e->failure) {
            AuthenticationFailure::Missing => 'توکن API یا نام کاربری و رمز عبور وارد نشده است.',
            AuthenticationFailure::Token => 'پنل توکن API را نپذیرفت' . ($e->httpStatus > 0 ? ' (' . self::http($e->httpStatus) . ')' : '') . '.',
            AuthenticationFailure::Scope => 'این توکن یا ادمین دسترسی لازم را ندارد.',
            AuthenticationFailure::Login => 'پنل نام کاربری یا رمز عبور را نپذیرفت.',
            AuthenticationFailure::TwoFactor => 'ورود دومرحله‌ای روی پنل فعال است؛ کلید TOTP را وارد کنید.',
            AuthenticationFailure::Session => 'پنل Session را بلافاصله بعد از ورود رد کرد؛ تنظیمات کوکی یا ریورس‌پراکسی پنل را بررسی کنید.',
            AuthenticationFailure::Csrf => 'پنل درخواست ورود را رد کرد چون کوکی Session یا توکن CSRF به آن نرسید (' . self::http(403) . ')؛ اگر پنل پشت ریورس‌پراکسی است، مطمئن شوید کوکی‌ها و هدرها عبور می‌کنند.',
        };
    }

    private static function unexpected(UnexpectedResponseException $e): string
    {
        $http = self::http($e->httpStatus);

        return match (true) {
            $e->isRedirect() => 'پنل درخواست را به ' . self::line($e->location) . " هدایت می‌کند ({$http})؛ آدرس پنل را مطابق آن اصلاح کنید.",
            $e->httpStatus === 404 => "پنل این مسیر را نمی‌شناسد ({$http}).",
            $e->httpStatus === 403 => "پنل دسترسی به این درخواست را رد کرد ({$http}).",
            $e->httpStatus >= 500 => "پنل یا ریورس‌پراکسی جلوی آن خطای سرور داد ({$http})؛ لاگ پنل یا تنظیمات پراکسی را بررسی کنید.",
            default => "پاسخ پنل قابل خواندن نبود ({$http})؛ به جای API یک صفحه وب برگشت.",
        };
    }

    /** What the panel or cURL said, on one line of valid text, at most WORDS_MAX long. */
    private static function line(string $said): string
    {
        return Text::fit(trim((string) preg_replace('/\s+/u', ' ', mb_scrub($said))), self::WORDS_MAX);
    }

    /** The diagnosis, then the driver's remedy when it gave one. */
    private static function withHint(string $lead, string $hint): string
    {
        return $hint === '' ? $lead : "{$lead} {$hint}";
    }

    /** Status codes are identifiers, so they keep Latin digits like ports, versions and URLs. */
    private static function http(int $status): string
    {
        return "HTTP {$status}";
    }
}
