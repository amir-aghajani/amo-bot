<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Core\Exceptions\ValidationException;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Support\Input;
use App\Support\Text;
use App\Support\Validation;

/** The editors' words as «آموزش» takes them: Telegram HTML as the bot texts take it, and web addresses for buttons. */
final class Words
{
    /** A web address's longest (a link's, a link item's). */
    public const URL_MAX = 512;

    /**
     * The Telegram HTML `$field` carries — a note, a guide's steps, a caption —, at most `$max` characters as shown,
     * written as Telegram reads it (TelegramHtml::problem()); null for none (blank, or nothing shown). What is wrong goes
     * into `$errors` under `$field`, `$label` naming it.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @throws ValidationException 422 on `$field`: not UTF-8
     */
    public static function html(array $input, string $field, int $max, string $label, array &$errors): ?string
    {
        $value = Input::text($input, $field);
        if ($value === '') {
            return null;
        }
        $problem = TelegramHtml::visibleLength($value) > $max ? Validation::tooLong($label, $max) : TelegramHtml::problem($value);
        if ($problem !== null) {
            $errors[$field][] = $problem;

            return null;
        }

        return Text::blank(TelegramHtml::visible($value)) ? null : $value;
    }

    /**
     * What is wrong with a button's web address, `$label` naming it, or null — as strict as Telegram is with a URL
     * button, so a guide's text is not refused for one (TutorialSender sends it again without them all the same): http
     * or https, URL_MAX at most; no space, control or invisible (format) character — a zero-width non-joiner of a Persian
     * word in its path aside —; no user name or password; a public host: a name with a dot, not localhost, not an IP.
     */
    public static function webAddressProblem(string $url, string $label): ?string
    {
        if (mb_strlen($url) > self::URL_MAX) {
            return Validation::tooLong($label, self::URL_MAX);
        }
        if (!mb_check_encoding($url, 'UTF-8') || preg_match('/[\s\p{Cc}\p{Z}]|(?!\x{200C})\p{Cf}/u', $url) === 1) {
            return "{$label} فاصله یا کاراکتر نامرئی دارد؛ آدرس را دوباره کپی کنید یا بنویسید.";
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || preg_match('~^https?://~i', $url) !== 1) {
            return "{$label} باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.";
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return "{$label} نباید نام کاربری یا رمز داشته باشد (بخشی که پیش از @ می‌آید).";
        }
        $labels = explode('.', $host);
        if (count($labels) < 2 || in_array('', $labels, true) || $host === 'localhost' || str_ends_with($host, '.localhost')
            || ctype_digit(end($labels)) || str_starts_with($host, '[') || preg_match('/\p{Cf}/u', $host) === 1) {
            return "{$label} باید به یک دامنه، مثل example.com، برود؛ localhost و آدرس IP پذیرفته نمی‌شود.";
        }

        return null;
    }
}
