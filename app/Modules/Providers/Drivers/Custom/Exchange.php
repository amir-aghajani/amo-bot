<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

/**
 * One request to the panel and its answer as a test run shows them to the owner (CustomClient::record()): the address,
 * the headers and the body as sent, the status and the body that came back — every secret masked (MASK): the token, the
 * password and what a sign-in gave are written as MASK into what was sent, and wherever the answer carries them. An
 * answer past ANSWER_MOST is shortened; a JSON one stays JSON — its lists keep their first items, its objects their
 * first keys, its long strings their start —, so the editor can still draw it as a tree and map fields from it.
 */
final readonly class Exchange
{
    /** What a secret is shown as. */
    public const MASK = '••••';

    /** The most of an answer, or of a body sent, that is shown, in bytes. */
    public const ANSWER_MOST = 16384;

    /** A secret shorter than this is not looked for in an answer: it would mask half of it. */
    private const SECRET_LEAST = 4;

    /** The longest answer masked whole before it is shortened, in bytes: a longer one is cut down first (shown()). */
    private const WHOLE_MOST = 1024 * 1024;

    /**
     * How a JSON answer is shortened, step by step: the items a list keeps, the characters a string keeps, and the keys
     * an object keeps — more than a list's items, so a user's own fields stay whole while an object of users by their
     * names is cut like a list.
     */
    private const SHORTER = [[20, 2000, 100], [5, 500, 50], [2, 200, 30], [1, 60, 10]];

    /** @param list<array{string, string}> $headers */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers,
        public ?string $body,
        /** Null when no answer came. */
        public ?int $status = null,
        public ?string $answer = null,
        public bool $cut = false,
    ) {}

    /**
     * The same request with the answer that came back — shown with `$secrets` masked, and shortened to ANSWER_MOST.
     *
     * @param list<string> $secrets
     */
    public function answered(Answer $answer, array $secrets): self
    {
        [$shown, $cut] = self::shown($answer, self::worthMasking($secrets));

        return new self($this->method, $this->url, $this->headers, $this->body, $answer->status, $shown, $cut);
    }

    /**
     * The step's `request`, `status`, `answer` and `cut` (CustomPanelStep).
     *
     * @return array{request: array{method: string, url: string, headers: list<array{string, string}>, body: string|null}, status: int|null, answer: string|null, cut: bool}
     */
    public function toArray(): array
    {
        return [
            'request' => ['method' => $this->method, 'url' => $this->url, 'headers' => $this->headers, 'body' => $this->body],
            'status' => $this->status,
            'answer' => $this->answer,
            'cut' => $this->cut,
        ];
    }

    /** A body sent, as shown: at most ANSWER_MOST bytes, cut on a character. */
    public static function sent(?string $body): ?string
    {
        return $body === null || strlen($body) <= self::ANSWER_MOST ? $body : mb_strcut($body, 0, self::ANSWER_MOST);
    }

    /**
     * `$text` with each of `$secrets` long enough to look for written as MASK: the panel's words a failure quotes.
     *
     * @param list<string> $secrets
     */
    public static function mask(string $text, array $secrets): string
    {
        $secrets = self::worthMasking($secrets);

        return $secrets === [] ? $text : str_replace($secrets, self::MASK, $text);
    }

    /**
     * An answer's body as shown: secrets masked, then shortened — a JSON one to JSON still. One past WHOLE_MOST is cut
     * down first — a text to ANSWER_MOST and the longest secret, a JSON one's lists and objects to their first items and
     * keys — so masking never copies megabytes; a JSON one's strings are cut only once masked, so no secret shows in
     * part, and a text's last part that begins a secret the first cut went through is left out.
     *
     * @param list<string> $secrets
     * @return array{string, bool}
     */
    private static function shown(Answer $answer, array $secrets): array
    {
        $long = strlen($answer->body) > self::WHOLE_MOST;
        if (!$answer->isJson) {
            $text = $long ? mb_strcut($answer->body, 0, self::ANSWER_MOST + strlen($secrets[0] ?? '')) : $answer->body;
            $text = str_replace($secrets, self::MASK, $text);
            if (!$long && strlen($text) <= self::ANSWER_MOST) {
                return [$text, false];
            }
            $text = mb_strcut($text, 0, self::ANSWER_MOST);

            return [$long ? self::withoutSecretStart($text, $secrets) : $text, true];
        }
        $tree = $answer->json;
        $cut = false;
        if ($long) {
            $short = self::shortened($tree, self::SHORTER[0][0], PHP_INT_MAX, self::SHORTER[0][2]);
            $cut = $short !== $tree;
            $tree = $short;
        }
        $tree = self::masked($tree, $secrets);
        $json = self::encode($tree);
        if (strlen($json) <= self::ANSWER_MOST) {
            return [$json, $cut];
        }
        foreach (self::SHORTER as [$items, $characters, $keys]) {
            $json = self::encode(self::shortened($tree, $items, $characters, $keys));
            if (strlen($json) <= self::ANSWER_MOST) {
                return [$json, true];
            }
        }

        return [mb_strcut($json, 0, self::ANSWER_MOST), true];
    }

    /**
     * The secrets worth looking for: the long enough ones, longest first (so one inside another goes with it).
     *
     * @param list<string> $secrets
     * @return list<string>
     */
    private static function worthMasking(array $secrets): array
    {
        $secrets = array_values(array_unique(array_filter($secrets, static fn(string $secret): bool => mb_strlen($secret) >= self::SECRET_LEAST)));
        usort($secrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $secrets;
    }

    /**
     * A decoded JSON value with every string's secrets masked.
     *
     * @param list<string> $secrets
     */
    private static function masked(mixed $value, array $secrets): mixed
    {
        if (is_array($value)) {
            return array_map(static fn(mixed $item): mixed => self::masked($item, $secrets), $value);
        }

        return is_string($value) && $secrets !== [] ? str_replace($secrets, self::MASK, $value) : $value;
    }

    /**
     * `$text`, which a cut ended, without a last part that begins one of `$secrets`: a secret the first cut went through,
     * which masking what was before it brought into the shown part.
     *
     * @param list<string> $secrets
     */
    private static function withoutSecretStart(string $text, array $secrets): string
    {
        $start = 0;
        foreach ($secrets as $secret) {
            for ($length = min(strlen($secret), strlen($text)); $length > $start; $length--) {
                if (str_ends_with($text, substr($secret, 0, $length))) {
                    $start = $length;
                }
            }
        }

        return $start === 0 ? $text : substr($text, 0, -$start);
    }

    /**
     * A decoded JSON value with its lists cut to `$items`, its objects to their first `$keys` keys and its strings to
     * `$characters`.
     */
    private static function shortened(mixed $value, int $items, int $characters, int $keys): mixed
    {
        if (is_array($value)) {
            $kept = array_slice($value, 0, array_is_list($value) ? $items : $keys, true);

            return array_map(static fn(mixed $item): mixed => self::shortened($item, $items, $characters, $keys), $kept);
        }

        return is_string($value) && mb_strlen($value) > $characters ? mb_substr($value, 0, $characters) . '…' : $value;
    }

    private static function encode(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
