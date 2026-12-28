<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for WGDashboard's API (Python, Flask, under /api): JSON in, JSON out. Written from the source of v4.3.5
 * (commit 7e550c9e7a; main on 2026-12-28 had the same handlers): src/dashboard.py and src/modules.
 *
 * An API key in the `wg-dashboard-apikey` header is the one way in: the whole panel, past its password and two-factor
 * code. Keys are off on a new panel. A session would take the admin's password and a code, and ends whenever the panel
 * restarts, so the shop signs in to none.
 *
 * Every answer is `{status, message, data}`, and most refusals are an HTTP 200 whose `status` is false. A 401 says in its
 * words whether the key is wrong or the panel takes no keys at all. What the panel's code did not foresee — a peer that
 * is switched off asked to be deleted, say — is Flask's own page with a 500: the panel's fault, not a wrong address.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException, UnexpectedResponseException (a
 * wrong address) and WgDashboardApiException (the panel said no). No secret reaches a message or a log line: the key
 * travels in its header only, and nothing that looks like JSON is ever quoted — a peer's private key, and its tunnel's,
 * are in most answers —, nor anything at all of an answer that is a file of keys (file()).
 */
final class WgDashboardClient
{
    /**
     * The oldest WGDashboard the shop works with: before it, a panel that takes API keys could give a stranger an admin's
     * session without the password, and the shop needs that switch on.
     */
    public const FLOOR = '4.3.5';

    private const HEADER = 'wg-dashboard-apikey';

    /** What the panel says of a key it does not have, or no more; its other 401 is a panel that takes no keys. */
    private const NO_SUCH_KEY = 'API Key does not exist';

    /** Flask's own page for a fault of the panel's code. */
    private const FAULT = 'The server encountered an internal error';

    private const HINT_ADDRESS = "آدرس پنل همان آدرسی است که \u{2068}WGDashboard\u{2069} با آن باز می‌شود، همراه پیشوندش اگر دارد (مثل \u{2068}https://vpn.example.com:10086\u{2069})؛ نسخه پنل هم باید " . self::FLOOR . ' یا بالاتر باشد.';
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_KEY = "این کلید \u{2068}API\u{2069} در \u{2068}WGDashboard\u{2069} نیست، حذف شده یا مدتش تمام شده است. در پایین صفحه \u{2068}Settings\u{2069} پنل، بخش \u{2068}API Keys\u{2069}، کلید تازه‌ای با گزینه \u{2068}Never Expire\u{2069} بسازید و کاملش را اینجا وارد کنید.";
    private const HINT_KEYS_OFF = "\u{2068}WGDashboard\u{2069} کلید \u{2068}API\u{2069} نمی‌پذیرد چون این بخش در پنل خاموش است. در پایین صفحه \u{2068}Settings\u{2069} پنل، کلید کنار \u{2068}API Keys\u{2069} را روشن کنید و یک کلید با گزینه \u{2068}Never Expire\u{2069} بسازید.";

    /** What to do about an answer that is not WGDashboard's API. */
    public const HINT_NOT_API = "این آدرس جواب داد، اما نه مثل \u{2068}API\u{2069} پنل \u{2068}WGDashboard\u{2069}؛ احتمالا آدرس پنل یا پیشوند آن اشتباه است.";

    /** When the panel's last answer was written, by its own word (answeredAt()). */
    private ?int $answeredAt = null;

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /**
     * The `data` of a read.
     *
     * @param array<string, scalar> $query
     * @throws ProviderException
     */
    public function get(string $path, array $query = []): mixed
    {
        return $this->call('GET', $path, $query === [] ? [] : ['query' => $query]);
    }

    /**
     * get() of a file that holds private keys: no failure of the call quotes a word of what was answered, whatever shape
     * it came in — a bare text or a refusal may be the file as well as JSON.
     *
     * @param array<string, scalar> $query
     * @throws ProviderException
     */
    public function file(string $path, array $query): mixed
    {
        return $this->call('GET', $path, ['query' => $query], static fn(): string => '');
    }

    /**
     * The `data` of a write.
     *
     * @param array<string, mixed> $json
     * @throws ProviderException
     */
    public function post(string $path, array $json): mixed
    {
        return $this->call('POST', $path, ['json' => $json]);
    }

    /**
     * @param array<string, mixed> $json
     * @throws ProviderException
     */
    public function put(string $path, array $json): mixed
    {
        return $this->call('PUT', $path, ['json' => $json]);
    }

    /**
     * @param array<string, mixed> $json The panel's deletes say what in their body
     * @throws ProviderException
     */
    public function delete(string $path, array $json): mixed
    {
        return $this->call('DELETE', $path, ['json' => $json]);
    }

    /**
     * The moment of the panel's last answer, unix seconds: its `Date` header, which every web server writes in GMT; the
     * shop's own clock when it has none. What the panel's local time is measured against (PanelClock::measured()).
     */
    public function answeredAt(): int
    {
        return $this->answeredAt ?? now()->getTimestamp();
    }

    /**
     * The answer's `data`, or the typed failure it stands for. `$method` and `$path` name the call in the log.
     *
     * @param array<string, mixed> $options Guzzle request options
     * @param (\Closure(string): string)|null $hide What a failure may quote of the panel's words (PanelHttp::json())
     * @throws ProviderException
     */
    private function call(string $method, string $path, array $options, ?\Closure $hide = null): mixed
    {
        if (!$this->credentials->usesToken()) {
            throw AuthenticationException::missingCredentials()->beforeWrite();
        }
        $response = $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json', self::HEADER => (string) $this->credentials->token]));
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $response->getHeaderLine('Date'), new \DateTimeZone('UTC'));
        $this->answeredAt = $date !== false ? $date->getTimestamp() : null;

        return $this->decode($method, $path, $response, $hide);
    }

    /**
     * @param (\Closure(string): string)|null $hide
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response, ?\Closure $hide): mixed
    {
        $write = $method !== 'GET';
        $status = $response->getStatusCode();
        if ($status === 500 && str_contains((string) $response->getBody(), self::FAULT)) {
            throw WgDashboardApiException::refused($method, $path, $status, 'its code failed at the call');
        }
        $hints = new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API);
        $body = PanelHttp::json($response, $write, $hints, $hide);
        if (!is_bool($body['status'] ?? null)) {
            // Its envelope is its verdict: an empty success is none, and the write may be done.
            $failure = PanelHttp::unreadable($response, $write, $hints, $hide);
            throw $write && $status < 300 ? $failure->afterWrite() : $failure;
        }
        if ($body['status'] && $status < 300) {
            return $body['data'] ?? null;
        }
        $said = Raw::line($body['message'] ?? null);
        $told = $hide !== null ? $hide($said) : $said;

        throw match (true) {
            $status === 401 => AuthenticationException::rejectedToken(401, $said === self::NO_SUCH_KEY ? self::HINT_KEY : self::HINT_KEYS_OFF, $told),
            default => WgDashboardApiException::refused($method, $path, $status, $told),
        };
    }
}
