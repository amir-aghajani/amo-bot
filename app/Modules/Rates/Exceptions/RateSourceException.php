<?php

declare(strict_types=1);

namespace App\Modules\Rates\Exceptions;

use App\Support\Persian;

/**
 * A rate source that gave no prices this time: out of reach, an answer past the cap, an error, an answer that is no price
 * list. Its message is the owner's («نرخ ارز», the report group); `detail` is the log's, in English. A source that asked
 * to be left alone a while says for how long (`retryAfter`, seconds): it is not asked again before.
 */
final class RateSourceException extends \RuntimeException
{
    /** The most of a source's own words kept in a message. */
    private const SAID_MOST = 120;

    public function __construct(
        string $message,
        public readonly string $detail,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function unreachable(string $name, string $detail, ?\Throwable $previous = null): self
    {
        return new self("منبع {$name} جواب نداد.", "{$name} is out of reach: {$detail}", previous: $previous);
    }

    public static function tooLarge(string $name, int $bytes): self
    {
        return new self("جواب منبع {$name} بیش از " . Persian::digits(intdiv($bytes, 1024 * 1024)) . ' مگابایت بود و خوانده نشد.', "{$name} answered more than {$bytes} bytes; the answer was not read");
    }

    /** An error status, or an answer that says it failed — with the source's own words, cut short, if it gave some. */
    public static function refused(string $name, int $status, mixed $said = null): self
    {
        $words = self::said($said);

        return new self("منبع {$name} خطا داد (HTTP {$status})" . ($words === '' ? '.' : ": \u{2068}{$words}\u{2069}"), "{$name} answered HTTP {$status}" . ($words === '' ? '' : ": {$words}"));
    }

    public static function unreadable(string $name, string $detail): self
    {
        return new self("جواب منبع {$name} فهرست قیمت نبود.", "{$name} answered no price list: {$detail}");
    }

    /**
     * An answer that priced none of the symbols asked — every market closed or without a price, every item stale, keys
     * renamed —: the source's failure, not a quiet nothing.
     */
    public static function nothingPriced(string $name): self
    {
        return new self("منبع {$name} برای هیچ‌یک از نمادهای خواسته‌شده قیمتی نداد.", "{$name} priced none of the symbols asked");
    }

    /** Asked to wait (a rate limit): not asked again for `$seconds`. */
    public static function limited(string $name, int $seconds): self
    {
        return new self("منبع {$name} فعلا درخواست بیشتری نمی‌پذیرد؛ " . Persian::digits($seconds) . ' ثانیه دیگر دوباره پرسیده می‌شود.', "{$name} limited the requests for {$seconds} s", $seconds);
    }

    /** A source whose form the owner has not filled (tgju's address). */
    public static function unset(string $name, string $missing): self
    {
        return new self("{$missing} منبع {$name} وارد نشده است.", "{$name} is not set up");
    }

    /** A source's own words for a message: one line of printable text, cut short; '' for anything else. */
    private static function said(mixed $words): string
    {
        if (!is_string($words)) {
            return '';
        }
        $line = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $words));

        return mb_substr($line, 0, self::SAID_MOST);
    }
}
