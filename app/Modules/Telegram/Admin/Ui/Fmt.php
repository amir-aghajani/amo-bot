<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Support\Carbon;

/**
 * How the management screens say things — the way the bot's other messages do (Persian digits, Toman, gigabytes, Jalali
 * dates) — from the panels' JSON: money as decimal strings, moments as ISO 8601, bytes as integers. Everything returned
 * is HTML-safe, but for plain(), bare(), cut() and name(): plain text, for a button's label or a title.
 */
final class Fmt
{
    /** What is said for a value there is none of (Words'). */
    public const NONE = Words::NONE;

    /** How many marks bar() is. */
    private const BAR = 10;

    /** Text as HTML: what a person wrote, a name, anything from the panel. */
    public static function e(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** HTML (what Fmt returns, a line) as plain text — a button's label, a title, a notice: tags dropped, entities read back. */
    public static function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
    }

    /** Latin text inside a Persian line, isolated so it keeps its order (an address, a code, a username). */
    public static function ltr(?string $text): string
    {
        return $text === null || $text === '' ? self::NONE : Text::isolated(self::e($text));
    }

    /** Copyable text: a code, a link, a key — tapped, Telegram copies it. */
    public static function code(?string $text): string
    {
        return $text === null || $text === '' ? self::NONE : '<code>' . self::e($text) . '</code>';
    }

    /** An amount of money: "۱۲۰٬۰۰۰ تومان"; "—" for none. */
    public static function money(string|int|float|null $amount): string
    {
        return $amount === null || $amount === '' ? self::NONE : Money::format($amount);
    }

    /** A quota: "۳۰ گیگابایت", "نامحدود" for 0. */
    public static function quota(int|float|null $bytes): string
    {
        return Messages::traffic((int) ($bytes ?? 0));
    }

    /** An amount of traffic used: "۱٫۵ گیگابایت", "۰ مگابایت". */
    public static function bytes(int|float|null $bytes): string
    {
        return Messages::bytes((int) ($bytes ?? 0));
    }

    /** What is left of an agent's traffic: "۱۲ گیگابایت", below zero "۲٫۵ گیگابایت بدهی" (Messages::trafficBalance()). */
    public static function trafficBalance(int|float|null $bytes): string
    {
        return Messages::trafficBalance((int) ($bytes ?? 0));
    }

    /** A count, in Persian digits with separators. */
    public static function number(int|float|string|null $value): string
    {
        return $value === null || $value === '' ? self::NONE : Persian::number((float) $value);
    }

    /** Digits as they were, in Persian (an id, a year). */
    public static function digits(int|string|null $value): string
    {
        return $value === null || $value === '' ? self::NONE : Persian::digits((string) $value);
    }

    /** "#۱۲": a row's number. */
    public static function id(int|string|null $id): string
    {
        return $id === null ? self::NONE : '#' . Persian::digits((string) $id);
    }

    /** A moment the panel wrote (ISO 8601): "۲۶ شهریور ۱۴۰۵"; with `$time`, its hour too; "—" for none. */
    public static function date(?string $iso, bool $time = false): string
    {
        $moment = self::moment($iso);

        return $moment === null ? self::NONE : Persian::date($moment, $time);
    }

    /** A moment the panel wrote, as a date-time; null for none or one unreadable. */
    public static function moment(?string $iso): ?Carbon
    {
        if ($iso === null || $iso === '') {
            return null;
        }

        try {
            return Carbon::parse($iso);
        } catch (\Throwable) {
            return null;
        }
    }

    /** A duration in hours: "۳۰ روز", "۱۲ ساعت", "نامحدود" for 0. */
    public static function hours(?int $hours): string
    {
        return Messages::duration((int) ($hours ?? 0));
    }

    /** A percentage to one decimal, as the panel says it (formatPercent()): "۲۰٪", "۱۲٫۵٪". */
    public static function percent(int|float|string|null $value): string
    {
        return $value === null || $value === '' ? self::NONE : Persian::digits(str_replace(['.0', '.'], ['', '٫'], number_format((float) $value, 1, '.', ''))) . '٪';
    }

    /** A switch as it stands: «🟢 روشن» / «⏸ خاموش» (Words' chips). */
    public static function onOff(bool $on): string
    {
        return $on ? Words::ON : Words::OFF;
    }

    /** A row that sells or works as it stands (a plan, a code, a server): «🟢 فعال» / «⏸ غیرفعال». */
    public static function active(bool $active): string
    {
        return $active ? Words::ACTIVE : Words::INACTIVE;
    }

    /** A title without the emoji it starts with (a screen's name in another's path): «📦 یک‌ماهه» → «یک‌ماهه». */
    public static function bare(string $title): string
    {
        return trim(preg_replace('/^[\p{So}\p{Sk}\p{Mn}\x{200D}\s]+/u', '', $title) ?? $title);
    }

    /** A bar of `$part` of `$whole` used: «▰▰▰▱▱▱▱▱▱▱»; empty for no whole. */
    public static function bar(int $part, int $whole): string
    {
        if ($whole <= 0) {
            return '';
        }
        $filled = max(0, min(self::BAR, intdiv(max(0, $part) * self::BAR, $whole)));

        return str_repeat('▰', $filled) . str_repeat('▱', self::BAR - $filled);
    }

    /** «⚠️ {label}: {what is wrong}»: a refusal said on a form's card under the field it names. */
    public static function refused(string $label, string $message): string
    {
        return '⚠️ ' . self::e($label) . ': ' . self::e($message);
    }

    /** «بله» / «خیر». */
    public static function yesNo(bool $yes): string
    {
        return $yes ? 'بله' : 'خیر';
    }

    /** A count beside a section's name: " (۳)", nothing for none. */
    public static function badge(int $count): string
    {
        return $count > 0 ? ' (' . Persian::number($count) . ')' : '';
    }

    /**
     * A name the owner typed — a plan's, a category's, a server's, a level's — in a Persian line (plain text): one with
     * Latin letters set apart with direction marks, as the customers' bot sets it (PremiumText::inLine()) — bare,
     * «Atom · ۱۲۰٬۰۰۰ تومان» is laid out left to right —, cut to `$most` characters with «…», the marks counted: a button's
     * label keeps its length. Plain text: e() it into a line; a button's label or a title takes it as it is.
     */
    public static function name(?string $name, int $most = PHP_INT_MAX): string
    {
        $cut = self::cut($name, $most);
        $marked = PremiumText::name($cut, null)->inLine();
        $marks = mb_strlen($marked) - mb_strlen($cut);

        return mb_strlen($marked) <= $most ? $marked : PremiumText::name(self::cut($name, max(1, $most - $marks)), null)->inLine();
    }

    /** Text cut to `$most` characters with «…», for a line in a list — a quote it cuts through closed again («…»). */
    public static function cut(?string $text, int $most = 60): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text) ?? '');
        if (mb_strlen($text) <= $most) {
            return $text;
        }
        $kept = mb_substr($text, 0, $most - 1);
        if (!self::inQuote($kept)) {
            return rtrim($kept) . '…';
        }
        // One character more goes for the closing mark: the label keeps its length.
        $kept = mb_substr($kept, 0, -1);

        return rtrim($kept) . (self::inQuote($kept) ? '…»' : '…');
    }

    /** Whether the text ends inside a «quote». */
    private static function inQuote(string $text): bool
    {
        return substr_count($text, '«') > substr_count($text, '»');
    }
}
