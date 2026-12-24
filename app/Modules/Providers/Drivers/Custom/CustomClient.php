<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Drivers\Custom\Recipe\AnswerMatch;
use App\Modules\Providers\Drivers\Custom\Recipe\Attach;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSecrets;
use App\Modules\Providers\Support\PanelTokens;

/**
 * HTTP transport of a «پنل سفارشی» panel: a recipe's request written with its values (Templates) and sent through
 * PanelHttp — the server's TLS rule, timeout and SOCKS5 proxy, no redirect followed, an answer read to 64 MiB — to the
 * server's address alone, carrying the sign-in as the recipe's `auth` says: the form's token, its username and
 * password as HTTP Basic on every request (a blank one is a failure before any write), or a sign-in. A body of rows
 * goes URL-encoded or as multipart/form-data, whose boundary the shop sets.
 *
 * A sign-in by username and password (`auth.login`) gives a token or a session's cookies, kept for the client's life
 * and, for a saved server, across requests in the panels' token store (PanelTokens, encrypted under `panel.tokens`,
 * keyed by everything it was issued for: this server, its address and way there, the username and password, the
 * recipe's sign-in) — `minutes` long, or until shortly before the end a JWT names when that is sooner. An answer of 401
 * or 403 to a sign-in kept (not one made for that very call) — or a redirect, to a read on a session of cookies, which a
 * panel of pages sends to its sign-in page once it ends — forgets it, signs in once more and sends the call again. A
 * write answered with a redirect is not sent again: a panel of pages answers one it did so too. A sign-in's
 * failure is one before any write (beforeWrite()): the call it was for was not sent; so is a request a value would
 * break (a path left empty, a header with a line break): never sent.
 *
 * A test run watches it (record()): each request and answer, as the owner may see them (Exchange: secrets masked — a
 * user's password a request sent, `{{secret}}`, among them from then on), and holds it to its time (until()): a
 * request's timeout is what time it has left, and none is sent once that is gone. The panel's words a failure quotes
 * are masked the same way (masked()).
 */
final class CustomClient
{
    /** A request not sent: the test run's time was up. */
    public const OUT_OF_TIME = 'وقت آزمایش تمام شد و این درخواست فرستاده نشد؛ پنل کند جواب می‌دهد. «تایم‌اوت اتصال» و اتصال سرور به پنل را بررسی کنید.';

    /** A sign-in as the store keeps it: "custom1:<kind>:<until>:<value>". */
    private const KEPT = 'custom1';

    /** A sign-in answer's keys whose values are credentials too (a refresh token beside the token): never shown. */
    private const CREDENTIAL_KEY = '/token|secret|session|cookie|jwt|auth|key|password|sid/i';

    private const HINT_LOGIN = 'پنل نام کاربری و رمز را نپذیرفت؛ نام کاربری و رمز یک ادمین پنل را بدهید، و دستور «ورود به پنل» را بررسی کنید.';
    private const HINT_LOGIN_PATH = 'آدرس پنل، یا مسیر دستور ورود به پنل را بررسی کنید.';
    private const HINT_NO_TOKEN = 'جواب ورود به پنل در جایی که دستورها گفته توکنی نداشت؛ «جای توکن در جواب» را در دستور ورود به پنل بررسی کنید.';
    private const HINT_NO_COOKIE = 'جواب ورود به پنل کوکی‌ای نداشت؛ اگر پنل توکن می‌دهد، «جای توکن در جواب» را در دستور ورود به پنل بدهید.';

    /** A request a value would break, not sent: the request, then the part of it (the editor's word). */
    private const UNWRITTEN = 'درخواست «%s» با این مقدارها درست نوشته نمی‌شد و فرستاده نشد؛ «%s» آن را بررسی کنید (مقداری خالی ماند یا خط تازه داشت).';

    /** @var array{kind: string, value: string, until: int}|null The sign-in held: a token or a session's cookies */
    private ?array $session = null;

    /** @var (\Closure(Exchange): void)|null Who watches every request (a test run) */
    private ?\Closure $recorder = null;

    /** By when every request must have ended (a Unix time, with its fraction); null: the connection's timeout alone. */
    private ?float $deadline = null;

    /** @var list<string> The secrets requests sent (`{{secret}}`: users' passwords), masked as the form's are from then on */
    private array $sent = [];

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly Auth $auth,
        /** The form's API token (`auth.mode` token). */
        #[\SensitiveParameter]
        private readonly ?string $token = null,
        private readonly ?string $username = null,
        #[\SensitiveParameter]
        private readonly ?string $password = null,
        /** Where the panel's own words of a refusal are (the recipe's `errors.message`). */
        private readonly ?string $messagePath = null,
        /** Where a sign-in outlives the client, for the saved server `$server`; null: for its life alone. */
        private readonly ?PanelTokens $tokens = null,
        private readonly ?int $server = null,
    ) {}

    /** Watch every request and its answer from now on (a test run), or no longer (null). */
    public function record(?\Closure $recorder): void
    {
        $this->recorder = $recorder;
    }

    /** End every request within `$seconds` from now (a test run's time), or by the connection's timeout alone (null). */
    public function until(?int $seconds): void
    {
        $this->deadline = $seconds === null ? null : self::clock() + $seconds;
    }

    /**
     * Whether `$e` is a request the time given (until()) cut short, or never sent for it: the panel's own timeout is no
     * matter then — the time of all the requests together ran out.
     */
    public function ranOut(ProviderException $e): bool
    {
        $cut = ($e instanceof ConnectionException && $e->failure === ConnectionFailure::Timeout) || $e->getMessage() === self::OUT_OF_TIME;

        return $cut && $this->deadline !== null && self::clock() >= $this->deadline - 1;
    }

    /**
     * Send the recipe's `$request` written with `$vars`, signed in as the recipe says, and answer what came back,
     * whatever its status.
     *
     * @throws ProviderException nothing answered (ConnectionException), an answer past 64 MiB, a sign-in that failed, a
     *                           request that cannot be written (a path or a header a value would break)
     */
    public function send(Request $request, Vars $vars): Answer
    {
        if ($this->auth->mode === Auth::BASIC && (($this->username ?? '') === '' || ($this->password ?? '') === '')) {
            throw AuthenticationException::missingCredentials()->beforeWrite();
        }
        if ($this->auth->mode !== Auth::LOGIN) {
            return $this->exchange($request, $vars, null);
        }

        $fresh = $this->session === null && ($this->session = $this->kept()) === null;
        $session = $this->session ?? $this->signIn();
        $answer = $this->exchange($request, $vars, $session);
        // A redirect may as well be how the panel says a write was done: such a write is never sent again.
        $ended = in_array($answer->status, [401, 403], true) || ($answer->redirects() && $session['kind'] === Attach::COOKIE && !CustomApiException::writes($request));
        if (!$fresh && $ended) {
            $this->http->logger->info('A custom panel at {host} refused the sign-in kept; signing in again', ['host' => parse_url($this->connection->baseUrl, PHP_URL_HOST)]);
            $this->drop($session);
            $answer = $this->exchange($request, $vars, $this->signIn());
        }

        return $answer;
    }

    /**
     * Sign in afresh with the form's username and password (`auth.login`) and hold what it gave — kept across requests
     * for a saved server. Any failure of it sent no write (beforeWrite()).
     *
     * @return array{kind: string, value: string, until: int}
     * @throws ProviderException
     */
    public function signIn(): array
    {
        $this->session = null;
        try {
            $session = $this->traded();
        } catch (ProviderException $e) {
            throw $e->beforeWrite();
        }
        $issuedFor = $this->issuedFor();
        if ($issuedFor !== null) {
            $this->tokens?->keep($issuedFor, implode(':', [self::KEPT, $session['kind'], $session['until'], $session['value']]));
        }

        return $this->session = $session;
    }

    /**
     * The username and password traded by the sign-in request for a token at the recipe's `token_path`, or the session's
     * cookies its answer sets (a redirect among the answers that may set them). A 2xx its `ok` test fails is a refusal
     * of the username and password, as a 4xx in the panel's words is; a 404, a 5xx or a web page is no word of the
     * panel's API on them — the address or the request's path is wrong, or the panel failed.
     *
     * @return array{kind: string, value: string, until: int}
     * @throws ProviderException
     */
    private function traded(): array
    {
        $login = $this->auth->login;
        if ($login === null || ($this->username ?? '') === '' || ($this->password ?? '') === '') {
            throw AuthenticationException::missingCredentials();
        }
        $cookies = $this->auth->cookies();
        // What the answer gives is a secret too: never shown.
        $given = function (Answer $answer) use ($cookies): array {
            [, $token] = $cookies ? [false, null] : Paths::get($answer->json, $this->auth->tokenPath);

            return [...array_values($answer->cookies), ...(is_scalar($token) ? [trim((string) $token)] : []), ...($answer->succeeded() ? self::credentials($answer->json) : [])];
        };
        $answer = $this->exchange($login, Vars::login((string) $this->username, (string) $this->password), null, $given);
        if (!$answer->succeeded() && !($cookies && $answer->redirects() && $answer->cookies !== [])) {
            if ($answer->redirects()) {
                throw new UnexpectedResponseException($answer->status, location: $this->masked($answer->location), hint: self::HINT_LOGIN_PATH);
            }
            if ($answer->status === 404 || $answer->status >= 500 || AnswerMatch::isPage($answer)) {
                throw new UnexpectedResponseException($answer->status, $answer->excerpt($this->masked(...)), hint: self::HINT_LOGIN_PATH);
            }

            throw AuthenticationException::loginFailed(Words::of($answer, $this->messagePath, $this->masked(...)), false, self::HINT_LOGIN);
        }
        if ($answer->succeeded() && $login->ok !== null) {
            if (!$answer->isJson) {
                throw new UnexpectedResponseException($answer->status, self::mayGiveToken($answer) ? '' : $answer->excerpt($this->masked(...)), hint: self::HINT_LOGIN_PATH);
            }
            if (!$login->ok->holds($answer->json)) {
                throw AuthenticationException::loginFailed(Words::of($answer, $this->messagePath, $this->masked(...)), false, self::HINT_LOGIN);
            }
        }

        $until = now()->getTimestamp() + $this->auth->minutes * 60;
        if ($cookies) {
            if ($answer->cookies === []) {
                throw new UnexpectedResponseException($answer->status, hint: self::HINT_NO_COOKIE);
            }

            return ['kind' => Attach::COOKIE, 'value' => implode('; ', array_map(static fn(string $name, string $value): string => "{$name}={$value}", array_keys($answer->cookies), $answer->cookies)), 'until' => $until];
        }
        [, $token] = Paths::get($answer->json, $this->auth->tokenPath);
        if (!is_scalar($token) || trim((string) $token) === '') {
            throw new UnexpectedResponseException($answer->status, hint: self::HINT_NO_TOKEN);
        }

        return ['kind' => 'token', 'value' => trim((string) $token), 'until' => min($until, PanelTokens::endOf(trim((string) $token)) ?? $until)];
    }

    /**
     * Whether a sign-in's answer the shop could not read may hold, or be, the token it gave: JSON cut short, or a success
     * that is neither JSON nor a page. None of it is shown or quoted: what it gave is not known, so no mask finds it.
     */
    private static function mayGiveToken(Answer $answer): bool
    {
        return !$answer->isJson && (PanelHttp::looksJson($answer->body) || ($answer->succeeded() && !AnswerMatch::isPage($answer)));
    }

    /**
     * One request: written, sent, watched.
     *
     * @param array{kind: string, value: string, until: int}|null $session
     * @param (\Closure(Answer): list<string>)|null $given The secrets the answer itself gives (a sign-in's), masked too
     * @throws ProviderException
     */
    private function exchange(Request $request, Vars $vars, ?array $session, ?\Closure $given = null): Answer
    {
        $secret = $vars->typed('secret');
        if (is_string($secret) && $secret !== '' && !in_array($secret, $this->sent, true)) {
            $this->sent[] = $secret;
        }
        $boundary = 'amo' . bin2hex(random_bytes(12));
        $sent = $this->written($request, $vars, $session, $boundary, masked: false);
        $shown = $this->recorder !== null ? $this->written($request, $vars->masked(), $session, $boundary, masked: true) : null;
        // What a test run shows: the mask readable where the query or a form encoded it.
        $exchange = $shown === null ? null : new Exchange(
            $request->method,
            str_replace(rawurlencode(Exchange::MASK), Exchange::MASK, $this->connection->baseUrl . $shown['path'] . ($shown['query'] !== '' ? '?' . $shown['query'] : '')),
            self::rows($shown['headers']),
            Exchange::sent($shown['body'] === null ? null : str_replace(urlencode(Exchange::MASK), Exchange::MASK, $shown['body'])),
        );

        $options = ['headers' => $sent['headers']] + ($sent['query'] !== '' ? ['query' => $sent['query']] : []) + ($sent['body'] !== null ? ['body' => $sent['body']] : []);
        if ($this->deadline !== null) {
            $left = $this->deadline - self::clock();
            if ($left < 1) {
                throw (new ProviderException(self::OUT_OF_TIME))->beforeWrite();
            }
            $usual = $this->connection->requestOptions();
            $options += ['timeout' => min($usual['timeout'], $left), 'connect_timeout' => min($usual['connect_timeout'], $left)];
        }
        try {
            $answer = Answer::of($this->http->send($this->connection, $request->method, $sent['path'], $options));
        } catch (ProviderException $e) {
            if ($exchange !== null && $this->recorder !== null) {
                ($this->recorder)($exchange);
            }

            throw $e;
        }
        if ($exchange !== null && $this->recorder !== null) {
            ($this->recorder)($exchange->answered($given !== null && self::mayGiveToken($answer) ? $answer->hidden() : $answer, [...$this->secrets(), ...($given !== null ? $given($answer) : [])]));
        }

        return $answer;
    }

    /**
     * The request as it goes: its path, query, headers and body written with `$vars` (a multipart one's parts between
     * `$boundary`), the sign-in on it — `$masked`, the sign-in as MASK (what a test run shows).
     *
     * @param array{kind: string, value: string, until: int}|null $session
     * @return array{path: string, query: string, headers: array<string, string>, body: string|null}
     * @throws ProviderException a part a value would break (writing()): nothing sent
     */
    private function written(Request $request, Vars $vars, ?array $session, string $boundary, bool $masked): array
    {
        $path = self::writing($request, 'مسیر', static fn(): string => Templates::path($request->path, $vars));
        $query = [];
        foreach ($request->query as [$name, $template]) {
            $value = Templates::text($template, $vars);
            if ($value !== null) {
                $query[] = [$name, $value];
            }
        }
        $headers = self::writing($request, 'هدرها', static function () use ($request, $vars): array {
            $headers = ['Accept' => 'application/json'];
            foreach ($request->headers as [$name, $template]) {
                $value = Templates::line($template, $vars);
                if ($value !== null) {
                    $headers = self::with($headers, $name, $value);
                }
            }

            return $headers;
        });
        $body = self::writing($request, 'بدنه درخواست', static fn(): ?string => match ($request->body) {
            'json' => Templates::json($request->json, $vars),
            'form' => self::encoded(self::fields($request, $vars)),
            'multipart' => self::multipart(self::fields($request, $vars), $boundary),
            default => null,
        });
        if ($request->body === 'multipart') {
            // Its boundary is the shop's: a type of the recipe's would lose it.
            $headers = self::with($headers, 'Content-Type', "multipart/form-data; boundary={$boundary}");
        } elseif ($body !== null && !self::has($headers, 'Content-Type')) {
            $headers['Content-Type'] = $request->body === 'json' ? 'application/json' : 'application/x-www-form-urlencoded';
        }

        $secret = $masked ? Exchange::MASK : null;
        self::writing($request, 'هدرها', function () use ($session, $secret, $masked, &$headers, &$query): void {
            if ($this->auth->mode === Auth::BASIC) {
                $headers = self::with($headers, 'Authorization', 'Basic ' . ($secret ?? $this->basic()));
            } elseif ($this->auth->mode === Auth::TOKEN && $this->auth->token !== null) {
                self::attach($this->auth->token, $secret ?? (string) $this->token, $headers, $query);
            } elseif ($session !== null && $session['kind'] === Attach::COOKIE) {
                $cookie = $masked ? (string) preg_replace('/=[^;]*/', '=' . Exchange::MASK, $session['value']) : $session['value'];
                $headers = self::withCookie($headers, $cookie);
            } elseif ($session !== null && $this->auth->send !== null) {
                self::attach($this->auth->send, $secret ?? $session['value'], $headers, $query);
            }
        });

        return ['path' => $path, 'query' => self::encoded($query, raw: true), 'headers' => $headers, 'body' => $body];
    }

    /**
     * One part of `$request` written (`$write`); one a value would break — a path left empty or of dots alone, a header
     * with a line break, a body that is no JSON — is no request the shop can send: a failure before any write, naming
     * the request and `$part` in the editor's words.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     * @throws ProviderException
     */
    private static function writing(Request $request, string $part, \Closure $write): mixed
    {
        try {
            return $write();
        } catch (\UnexpectedValueException|\JsonException) {
            throw (new ProviderException(sprintf(self::UNWRITTEN, $request->label(), $part)))->beforeWrite();
        }
    }

    /**
     * Put the token on the request as `$attach` says: a header, a query parameter, or a cookie.
     *
     * @param array<string, string> $headers
     * @param list<array{string, string}> $query
     * @throws \UnexpectedValueException
     */
    private static function attach(Attach $attach, #[\SensitiveParameter] string $token, array &$headers, array &$query): void
    {
        if ($attach->in === Attach::QUERY) {
            $query[] = [$attach->name, $token];

            return;
        }
        $value = (string) Templates::line($attach->value, Vars::token($token));
        if ($attach->in === Attach::COOKIE) {
            $headers = self::withCookie($headers, "{$attach->name}={$value}");

            return;
        }
        $headers = self::with($headers, $attach->name, $value);
    }

    /** @return array{kind: string, value: string, until: int}|null The sign-in kept across requests for this server and these credentials, while its time is not up */
    private function kept(): ?array
    {
        $issuedFor = $this->issuedFor();
        $line = $issuedFor !== null ? $this->tokens?->find($issuedFor) : null;
        if ($line === null) {
            return null;
        }
        $parts = explode(':', $line, 4);
        if (count($parts) !== 4 || $parts[0] !== self::KEPT || !in_array($parts[1], ['token', Attach::COOKIE], true) || !ctype_digit($parts[2]) || (int) $parts[2] <= now()->getTimestamp() || $parts[3] === '') {
            return null;
        }

        return ['kind' => $parts[1], 'value' => $parts[3], 'until' => (int) $parts[2]];
    }

    /**
     * Forget `$session`, which the panel refused — held, and kept across requests while it is still the one kept.
     *
     * @param array{kind: string, value: string, until: int} $session
     */
    private function drop(array $session): void
    {
        $this->session = null;
        $issuedFor = $this->issuedFor();
        if ($issuedFor !== null) {
            $this->tokens?->forget($issuedFor, implode(':', [self::KEPT, $session['kind'], $session['until'], $session['value']]));
        }
    }

    /**
     * Everything a sign-in is for: this connector, the saved server, the panel's address, the way there (the proxy, its
     * login included, and the TLS check), the username and password, and the recipe's sign-in. Null without a store or a
     * saved server: nothing is kept then.
     */
    private function issuedFor(): ?string
    {
        if ($this->tokens === null || $this->server === null) {
            return null;
        }

        return (string) json_encode(['custom', $this->server, $this->connection->baseUrl, $this->connection->proxy, $this->connection->verifyTls, $this->username, $this->password, $this->auth->toArray()]);
    }

    /** `$text` — the panel's words, a page's start, where a redirect points — with every secret masked: what a failure may quote. */
    public function masked(string $text): string
    {
        return PanelSecrets::mask($text, $this->secrets());
    }

    /**
     * What a test run must never show: the token, the password, what the sign-in gave, and the users' passwords sent.
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        // The username and password as HTTP Basic carries them, whatever the sign-in: a panel may quote a Basic header back.
        $secrets = [(string) $this->token, (string) $this->password, ...(($this->username ?? '') !== '' && ($this->password ?? '') !== '' ? [$this->basic()] : []), ...$this->sent];
        if ($this->session !== null) {
            $secrets[] = $this->session['value'];
            if ($this->session['kind'] === Attach::COOKIE) {
                foreach (explode('; ', $this->session['value']) as $pair) {
                    $secrets[] = explode('=', $pair, 2)[1] ?? '';
                }
            }
        }

        return array_values(array_filter($secrets, static fn(string $secret): bool => $secret !== ''));
    }

    /**
     * The values of a sign-in's answer under a key naming a credential (CREDENTIAL_KEY: a refresh token, a session id):
     * what it gave beside the token, masked as the token is.
     *
     * @return list<string>
     */
    private static function credentials(mixed $json): array
    {
        $found = [];
        if (is_array($json)) {
            foreach ($json as $key => $value) {
                if (is_array($value)) {
                    array_push($found, ...self::credentials($value));
                } elseif (is_string($value) && is_string($key) && preg_match(self::CREDENTIAL_KEY, $key) === 1) {
                    $found[] = $value;
                }
            }
        }

        return $found;
    }

    /** The form's username and password as HTTP Basic carries them: base64 of "username:password". */
    private function basic(): string
    {
        return base64_encode($this->username . ':' . $this->password);
    }

    /**
     * Rows as a query string or a form body, in order, each name once or more.
     *
     * @param list<array{string, string}> $rows
     */
    private static function encoded(array $rows, bool $raw = false): string
    {
        $encode = $raw ? rawurlencode(...) : urlencode(...);

        return implode('&', array_map(static fn(array $row): string => $encode($row[0]) . '=' . $encode($row[1]), $rows));
    }

    /**
     * A body of rows' fields written with `$vars`, in order — a field that is one placeholder alone, come out "no limit"
     * sent by omission, left out.
     *
     * @return list<array{string, string}>
     */
    private static function fields(Request $request, Vars $vars): array
    {
        $fields = [];
        foreach ($request->form as [$name, $template]) {
            $value = Templates::text($template, $vars);
            if ($value !== null) {
                $fields[] = [$name, $value];
            }
        }

        return $fields;
    }

    /**
     * Rows as a multipart/form-data body, each a part between `$boundary` (a name's quotes and line breaks
     * percent-encoded, as browsers send them).
     *
     * @param list<array{string, string}> $rows
     */
    private static function multipart(array $rows, string $boundary): string
    {
        $body = '';
        foreach ($rows as [$name, $value]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $name) . "\"\r\n\r\n{$value}\r\n";
        }

        return "{$body}--{$boundary}--\r\n";
    }

    /** @param array<string, string> $headers */
    private static function has(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $header) {
            if (strcasecmp((string) $header, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$headers` with `$name` as `$value`, in place of the same header in any case: two spellings of one would go as one
     * header of both values.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function with(array $headers, string $name, string $value): array
    {
        return array_filter($headers, static fn(string|int $header): bool => strcasecmp((string) $header, $name) !== 0, ARRAY_FILTER_USE_KEY) + [$name => $value];
    }

    /**
     * `$headers` with `$cookie` ("name=value", or several) after the cookies the recipe's own header sends.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function withCookie(array $headers, #[\SensitiveParameter] string $cookie): array
    {
        $sent = array_filter($headers, static fn(string|int $header): bool => strcasecmp((string) $header, 'Cookie') === 0, ARRAY_FILTER_USE_KEY);

        return self::with($headers, 'Cookie', implode('; ', [...array_values($sent), $cookie]));
    }

    /**
     * Headers as rows, for a test run to show.
     *
     * @param array<string, string> $headers
     * @return list<array{string, string}>
     */
    private static function rows(array $headers): array
    {
        return array_map(static fn(string|int $name, string $value): array => [(string) $name, $value], array_keys($headers), $headers);
    }

    /** Now, as a Unix time with its fraction, what a time all requests share is kept by: the app's clock, which a test may hold or move. */
    public static function clock(): float
    {
        return (float) now()->format('U.u');
    }
}
