<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Support\Sleeper;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Telegram\Update\CallbackData;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Fakes\NullSleeper;

/**
 * A stand-in for api.telegram.org: records every Bot API call the code makes and answers it — with
 * what a test queued (`reply()`, `fail()`, `raw()`), or a plain success otherwise, so tests only spell
 * out the answers that matter (a member status, a refused file) and never count sendMessage calls
 * up front. It is a Guzzle handler: TestCase::telegram() makes it the transport every BotApi of the
 * container sends through; api() gives a client of its own (a unit test of BotApi).
 */
final class FakeTelegram
{
    /** The main bot's token while a test talks to the fake (TestCase::telegram()). */
    public const TOKEN = '4242:bot-token';

    /** The main bot's own user id: the number in front of its token. */
    public const BOT_ID = 4242;

    /** An agent's bot's token (Fixtures::agentBot()): its calls carry it in their URL — see tokenOf(). */
    public const AGENT_TOKEN = '777000:AAagent-bot-token-for-the-tests-0123';

    /** @var list<array{method: string, params: array<string, string>, files: array<string, string>, request: RequestInterface, options: array<string, mixed>}> */
    public array $history = [];

    /**
     * The calls this fake took and Telegram would not have, or not as sent (judge()): each the method, what is wrong and
     * the words or the button — a test with any fails (TestCase::tearDown()).
     *
     * @var list<string>
     */
    public array $faults = [];

    /**
     * Marks Telegram does not keep as sent (tdlib's clean_input_string()): two or more LRM/RLM side by side, all but the
     * last of which it turns into a zero-width non-joiner — the mark does nothing —, and the embeddings and overrides
     * (U+202A–U+202E), the line and paragraph separators (U+2028, U+2029), which it drops.
     */
    private const MANGLED = '/[\x{200E}\x{200F}]{2,}|[\x{202A}-\x{202E}\x{2028}\x{2029}]/u';

    /** @var list<Response> */
    private array $queue = [];

    /** @var array<string, \Closure(array<string, string>, string): mixed> Answers by method, ahead of the queue */
    private array $answers = [];

    private int $messageId = 100;

    /** A Bot API client that talks to this fake — and, unless a test watches the waiting, never sleeps through a flood wait. */
    public function api(?Sleeper $sleeper = null): BotApi
    {
        return new BotApi(new Client(['handler' => HandlerStack::create($this)]), static fn(): string => self::TOKEN, 'https://api.telegram.org', $sleeper ?? new NullSleeper());
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $files = [];
        if (str_starts_with($request->getHeaderLine('Content-Type'), 'multipart/')) {
            ['params' => $params, 'files' => $files] = self::multipart((string) $request->getBody(), $request->getHeaderLine('Content-Type'));
        } else {
            parse_str((string) $request->getBody(), $params);
        }
        $method = basename($request->getUri()->getPath());
        $this->history[] = ['method' => $method, 'params' => $params, 'files' => $files, 'request' => $request, 'options' => $options];

        if (isset($this->answers[$method])) {
            $answer = ($this->answers[$method])($params, self::tokenIn($request));
            $answer = $answer instanceof Response ? $answer : self::ok($answer);
        } else {
            $answer = array_shift($this->queue) ?? self::ok(['message_id' => ++$this->messageId]);
        }
        // What the test has Telegram refuse is refused: only a call it takes is held to what Telegram takes.
        if ($answer->getStatusCode() === 200) {
            $this->judge($method, $params);
        }

        return self::delivered($request, $options, $answer);
    }

    /**
     * The answer as a transport hands it over — what Guzzle's own MockHandler does with these options: `on_headers` sees
     * it first (what it throws fails the request), and a `sink` (a file's path) gets its body.
     *
     * @param array<string, mixed> $options
     */
    private static function delivered(RequestInterface $request, array $options, Response $response): PromiseInterface
    {
        if (isset($options['on_headers']) && is_callable($options['on_headers'])) {
            try {
                ($options['on_headers'])($response);
            } catch (\Throwable $e) {
                return new RejectedPromise(new ResponseException('An error was encountered during the on_headers event', $request, $response, $e));
            }
        }
        if (is_string($options['sink'] ?? null)) {
            file_put_contents($options['sink'], (string) $response->getBody());
        }

        return new FulfilledPromise($response);
    }

    /**
     * Answer every call of one method with what `$answer` makes of its parameters and the token it was made with (which
     * bot asks) — a successful result, or a Response (`error()`) — ahead of the queue, which the other methods keep using
     * in order.
     *
     * @param \Closure(array<string, string>, string): mixed $answer
     */
    public function on(string $method, \Closure $answer): void
    {
        $this->answers[$method] = $answer;
    }

    /**
     * A refusal as Telegram answers it — the error envelope under its HTTP status — for `raw()` or an `on()` answer.
     *
     * @param array<string, mixed> $parameters The ResponseParameters (retry_after…)
     */
    public static function error(int $code, string $description, array $parameters = []): Response
    {
        $status = $code >= 400 && $code < 600 ? $code : 400;

        return new Response($status, [], (string) json_encode(['ok' => false, 'error_code' => $code, 'description' => $description] + ($parameters === [] ? [] : ['parameters' => $parameters])));
    }

    /** Telegram's answer to too many requests: a 429 asking for `$seconds` of patience. */
    public static function flood(int $seconds): Response
    {
        return self::error(429, "Too Many Requests: retry after {$seconds}", ['retry_after' => $seconds]);
    }

    /** Queue a successful answer for the next call(s), in order. */
    public function reply(mixed ...$results): void
    {
        foreach ($results as $result) {
            $this->queue[] = self::ok($result);
        }
    }

    /** Queue a refusal for the next call. */
    public function fail(int $code, string $description): void
    {
        $this->queue[] = self::error($code, $description);
    }

    /** Queue a response as-is (a file download, a non-JSON body). */
    public function raw(Response $response): void
    {
        $this->queue[] = $response;
    }

    /** @return array<string, string> The uploaded files of the n-th call, by field name — the bytes themselves. */
    public function files(int $index): array
    {
        return $this->history[$index]['files'] ?? [];
    }

    /**
     * A multipart body as fields and files: a file part (one with a filename) goes to `files`, its
     * filename to `params` — so `params()` reads the same for uploads as for forms.
     *
     * @return array{params: array<string, string>, files: array<string, string>}
     */
    private static function multipart(string $body, string $contentType): array
    {
        preg_match('/boundary=([^;]+)/', $contentType, $m);
        $boundary = trim($m[1] ?? '', '"');
        $params = [];
        $files = [];

        foreach (explode('--' . $boundary, $body) as $part) {
            if (!str_contains($part, "\r\n\r\n")) {
                continue;
            }
            [$headers, $content] = explode("\r\n\r\n", $part, 2);
            if (preg_match('/name="([^"]+)"/', $headers, $name) !== 1) {
                continue;
            }
            $content = substr($content, 0, -2); // the CRLF before the next boundary
            if (preg_match('/filename="([^"]*)"/', $headers, $filename) === 1) {
                $files[$name[1]] = $content;
                $params[$name[1]] = $filename[1];
            } else {
                $params[$name[1]] = $content;
            }
        }

        return ['params' => $params, 'files' => $files];
    }

    /**
     * Keep in `faults` what Telegram would not take of a call, or not show as sent: words its HTML parser refuses, none
     * where it wants some, more than it takes (Limits, counted as it counts them); too many buttons, or one it refuses
     * (button()); marks it does not keep (direction()).
     *
     * @param array<array-key, mixed> $params
     */
    private function judge(string $method, array $params): void
    {
        $this->direction($method, $params);

        match (true) {
            $method === 'sendMessage', $method === 'editMessageText' => $this->words($method, $params['text'] ?? '', $params['parse_mode'] ?? null, Limits::MESSAGE, needed: true),
            $method === 'answerCallbackQuery' => $this->words($method, $params['text'] ?? '', null, Limits::POPUP),
            default => $this->words($method, $params['caption'] ?? '', $params['parse_mode'] ?? null, Limits::CAPTION),
        };
        // An edit's one media, or each of an album's.
        $media = json_decode((string) ($params['media'] ?? '[]'), true);
        foreach (is_array($media) && !array_is_list($media) ? [$media] : (array) $media as $item) {
            $this->words($method, $item['caption'] ?? '', $item['parse_mode'] ?? null, Limits::CAPTION);
        }

        $markup = self::markupOf($params);
        $inline = array_merge(...$markup['inline_keyboard'] ?? []);
        if (count($inline) > Limits::KEYBOARD_BUTTONS) {
            $this->faults[] = sprintf('%s: %d buttons under one message, of %d at most', $method, count($inline), Limits::KEYBOARD_BUTTONS);
        }
        foreach ([[$inline, true], [array_merge(...$markup['keyboard'] ?? []), false]] as [$buttons, $isInline]) {
            foreach ($buttons as $button) {
                $wrong = self::button((array) $button, $isInline);
                if ($wrong !== null) {
                    $this->faults[] = "{$method}: {$wrong}: " . self::quoted($button);
                }
            }
        }
    }

    /** Keep in `faults` what is wrong with the words of a call, read as `$mode` says (HTML, or as they are). */
    private function words(string $method, mixed $words, mixed $mode, int $most, bool $needed = false): void
    {
        $words = (string) $words;
        $html = $mode === 'HTML';
        $length = $html ? TelegramHtml::visibleLength($words) : Limits::length($words);
        $wrong = ($html ? TelegramHtml::problem($words) : null) ?? match (true) {
            $length > $most => "{$length} characters, of {$most} at most",
            $needed && trim($html ? TelegramHtml::visible($words) : $words) === '' => 'no words',
            default => null,
        };
        if ($wrong !== null) {
            $this->faults[] = "{$method}: {$wrong}: " . self::quoted(mb_substr($words, 0, 300));
        }
    }

    /**
     * What Telegram refuses a button for: no label, an inline one that does nothing or two things, callback data past its
     * 64 bytes, a mini app off https, a link that is no address; null for one it takes.
     *
     * @param array<array-key, mixed> $button
     */
    private static function button(array $button, bool $inline): ?string
    {
        $data = $button['callback_data'] ?? null;

        return match (true) {
            trim((string) ($button['text'] ?? '')) === '' => 'a button without a label',
            $inline && count(array_diff(array_keys($button), ['text', 'style', 'icon_custom_emoji_id'])) !== 1 => 'a button that does not do one thing',
            $data !== null && ($data === '' || strlen((string) $data) > CallbackData::MAX_BYTES) => 'callback data past its bytes, or none',
            isset($button['web_app']) && !str_starts_with((string) ($button['web_app']['url'] ?? ''), 'https://') => 'a mini app off https',
            isset($button['url']) && preg_match('~^(?:https?|tg)://\S+\z~', (string) $button['url']) !== 1 => 'a link that is no address',
            default => null,
        };
    }

    private static function quoted(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Keep in `faults` each text of a call — a parameter, or a string inside one sent as JSON (a keyboard's labels, a
     * popup's) — that Telegram would not show as sent (MANGLED).
     *
     * @param array<array-key, mixed> $params
     */
    private function direction(string $method, array $params): void
    {
        array_walk_recursive($params, function (mixed $value) use ($method): void {
            if (!is_string($value)) {
                return;
            }
            $decoded = str_starts_with($value, '{') || str_starts_with($value, '[') ? json_decode($value, true) : null;
            if (is_array($decoded)) {
                $this->direction($method, $decoded);
            } elseif (preg_match(self::MANGLED, $value) === 1) {
                $this->faults[] = "{$method}: marks Telegram does not keep: " . json_encode($value, JSON_UNESCAPED_SLASHES);
            }
        });
    }

    /** Forget the calls so far (the queue stays). */
    public function reset(): void
    {
        $this->history = [];
    }

    /** @return list<string> Bot API methods called, in order. */
    public function calls(): array
    {
        return array_column($this->history, 'method');
    }

    /** @return array<string, string> The form parameters of the n-th call. */
    public function params(int $index): array
    {
        return $this->history[$index]['params'] ?? throw new \OutOfRangeException("No Telegram call #{$index} was made (" . count($this->history) . ' so far).');
    }

    /** The token the n-th call was made with — which bot spoke (TOKEN, the main one; AGENT_TOKEN, an agent's). */
    public function tokenOf(int $index): string
    {
        return self::tokenIn($this->history[$index]['request'] ?? throw new \OutOfRangeException("No Telegram call #{$index} was made (" . count($this->history) . ' so far).'));
    }

    private static function tokenIn(RequestInterface $request): string
    {
        preg_match('~/bot([^/]+)/~', $request->getUri()->getPath(), $match);

        return $match[1] ?? '';
    }

    /**
     * What was said to a chat, in order: the text of each message sent there, or the caption of each picture.
     *
     * @return list<string>
     */
    public function sentTo(int $chat): array
    {
        $said = [];
        foreach ($this->history as $call) {
            if (in_array($call['method'], ['sendMessage', 'sendPhoto'], true) && ($call['params']['chat_id'] ?? null) === (string) $chat) {
                $said[] = $call['params']['text'] ?? $call['params']['caption'] ?? '';
            }
        }

        return $said;
    }

    /** @return list<list<array<string, mixed>>> The inline buttons under the last message sent to a chat, row by row. */
    public function buttonsSentTo(int $chat): array
    {
        $buttons = [];
        foreach ($this->history as $call) {
            if ($call['method'] === 'sendMessage' && ($call['params']['chat_id'] ?? null) === (string) $chat) {
                $buttons = self::markupOf($call['params'])['inline_keyboard'] ?? [];
            }
        }

        return $buttons;
    }

    /** The message the n-th call replies to; null when it is no reply. */
    public function replyTarget(int $index): ?int
    {
        $reply = $this->params($index)['reply_parameters'] ?? null;

        return $reply === null ? null : (int) (json_decode($reply, true)['message_id'] ?? 0);
    }

    /** @return array<mixed> The reply markup the n-th call carried, decoded (see markupOf()). */
    public function markup(int $index): array
    {
        return self::markupOf($this->params($index));
    }

    /**
     * The reply markup a call carried, decoded — its inline buttons, a reply keyboard, `remove_keyboard`, `force_reply` —
     * or [] when it carried none.
     *
     * @param array<string, string> $params The call's parameters (params(i), or one picked out of the history)
     * @return array<mixed>
     */
    public static function markupOf(array $params): array
    {
        $markup = json_decode($params['reply_markup'] ?? '{}', true);

        return is_array($markup) ? $markup : [];
    }

    public static function ok(mixed $result): Response
    {
        return new Response(200, [], (string) json_encode(['ok' => true, 'result' => $result]));
    }
}
