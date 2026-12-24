<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Bot\Texts;

use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Texts\EntityHtml;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Persian;

/**
 * A wording an admin sends the bot — a bot text's, a guide's steps, a note, a caption —, kept the way the panel keeps it
 * (of()): a message, a caption or a part as Telegram HTML — its formatting and premium emoji (EntityHtml) —; a popup or a
 * button as typed, its premium emoji written as the panel's picker writes them (a button's first one its icon) and
 * nothing else read. And what the screens that ask for one, show one and preview one say alike.
 */
final class Wording
{
    /** The button that asks for the wording as its code. */
    public const AS_CODE = "🧾 ویرایش با کد \u{2068}HTML\u{2069}";

    /** What a question for a wording sent as a message says: its formatting is kept. */
    public const FORMATTED = 'متن را همان‌طور که می‌خواهید مشتری ببیند بفرستید: پررنگ، کج، زیرخط، خط‌خورده، کد، مخفی، نقل‌قول، لینک و ایموجی پرمیوم همان‌طور ذخیره می‌شود.';

    /** What a question for the same as code says (HTML). */
    public const CODE = "کد \u{2068}HTML\u{2069} متن را بفرستید، همان‌طور که در پنل نوشته می‌شود: تگ‌هایی مثل \u{2068}&lt;b&gt;…&lt;/b&gt;\u{2069}؛ برای نوشتن خود نماد \u{2068}&lt;\u{2069} از \u{2068}&amp;lt;\u{2069} استفاده کنید.";

    /** The most of a wording one page of a screen shows (pages()), escaped. */
    private const PAGE = 1500;

    /**
     * The wording of `$message` (its text or caption, with their entities); `$html` for a kind Telegram reads as HTML.
     *
     * @param array<string, mixed> $message
     */
    public static function of(array $message, bool $html): string
    {
        $text = (string) ($message['text'] ?? $message['caption'] ?? '');
        $entities = array_values(array_filter((array) ($message['entities'] ?? $message['caption_entities'] ?? []), is_array(...)));

        return trim($html ? EntityHtml::of($text, $entities) : self::plain($text, $entities));
    }

    /**
     * A stored wording cut into the pages a screen shows it in, at its lines where it can.
     *
     * @return non-empty-list<string>
     */
    public static function pages(string $value): array
    {
        $pages = [];
        /** @var string|null $page the page being filled; null before its first line, which may be an empty one */
        $page = null;
        foreach (explode("\n", $value) as $line) {
            while (mb_strlen(Fmt::e($line)) > self::PAGE) {
                if ($page !== null) {
                    $pages[] = $page;
                    $page = null;
                }
                // Escaped, a line of tags runs up to six times its length: cut to what still fits.
                $take = self::PAGE;
                while (mb_strlen(Fmt::e(mb_substr($line, 0, $take))) > self::PAGE) {
                    $take = intdiv($take, 2);
                }
                $pages[] = mb_substr($line, 0, $take);
                $line = mb_substr($line, $take);
            }
            $next = $page === null ? $line : $page . "\n" . $line;
            if ($page !== null && mb_strlen(Fmt::e($next)) > self::PAGE) {
                $pages[] = $page;
                $next = $line;
            }
            $page = $next;
        }
        $pages[] = (string) $page;

        return $pages;
    }

    /**
     * The lines (HTML) of a question for code that show the code now, to copy: whole, or its first page — never a broken
     * tag or entity —, saying so. A part's leading line breaks are left out: it keeps its own whatever is sent.
     *
     * @return list<string>
     */
    public static function codeNow(string $value): array
    {
        $pages = self::pages(ltrim($value, "\n"));

        return [
            '',
            'کد فعلی' . (count($pages) > 1 ? ' (بخش اول از ' . Fmt::number(count($pages)) . '؛ بقیه در صفحه متن)' : '') . '؛ با زدن رویش کپی می‌شود:',
            '<code>' . Fmt::e($pages[0]) . '</code>',
        ];
    }

    /**
     * Why a preview did not go, in the admin's words by the kind of Telegram's refusal — never its English description;
     * `$what` was previewed, named for them to check.
     */
    public static function unsent(TelegramApiException $e, string $what = 'متن'): string
    {
        $retry = $e->retryAfter();

        return 'پیش‌نمایش فرستاده نشد: ' . match ($e->refusal()) {
            Refusal::Unreachable => 'تلگرام در دسترس نبود؛ کمی بعد دوباره امتحان کنید.',
            Refusal::FloodWait => 'تلگرام فعلا پیام بیشتری نمی‌پذیرد؛ ' . ($retry === null ? 'کمی' : Persian::number($retry) . ' ثانیه') . ' بعد دوباره امتحان کنید.',
            Refusal::Forbidden, Refusal::ChatGone => 'ربات نمی‌تواند به این گفتگو پیام بفرستد.',
            Refusal::CustomEmoji => 'تلگرام یکی از ایموجی‌های پرمیوم متن را نپذیرفت.',
            Refusal::Unparsable => 'تلگرام قالب متن را نخواند؛ متن را دوباره ذخیره کنید.',
            default => 'تلگرام آن را نپذیرفت؛ ' . $what . ' را بررسی کنید.',
        };
    }

    /**
     * The words as typed, each premium emoji in its tag. Offsets are UTF-16 code units, as Telegram counts them.
     *
     * @param list<array<string, mixed>> $entities
     */
    private static function plain(string $text, array $entities): string
    {
        $utf16 = (string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $units = intdiv(strlen($utf16), 2);
        $piece = static fn(int $from, int $to): string => $to > $from ? (string) mb_convert_encoding(substr($utf16, $from * 2, ($to - $from) * 2), 'UTF-8', 'UTF-16LE') : '';
        $emoji = array_values(array_filter($entities, static fn(array $entity): bool => ($entity['type'] ?? null) === 'custom_emoji' && PremiumText::isId($entity['custom_emoji_id'] ?? null)));
        usort($emoji, static fn(array $a, array $b): int => (int) ($a['offset'] ?? 0) <=> (int) ($b['offset'] ?? 0));

        $plain = '';
        $at = 0;
        foreach ($emoji as $entity) {
            $start = (int) ($entity['offset'] ?? 0);
            $end = $start + (int) ($entity['length'] ?? 0);
            if ($start < $at || $end <= $start || $end > $units) {
                continue;
            }
            $plain .= $piece($at, $start) . PremiumText::tag((string) $entity['custom_emoji_id'], $piece($start, $end));
            $at = $end;
        }

        return $plain . $piece($at, $units);
    }
}
