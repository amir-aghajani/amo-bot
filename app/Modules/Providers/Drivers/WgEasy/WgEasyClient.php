<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgEasy;

use App\Core\Http\Origin;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for wg-easy's API (Nuxt's server routes, under /api): JSON in, JSON out, but for a client's file, which
 * is text (file()). Written from the source of v15.5.0 (99970aaa): src/server/api and src/server/utils — the panel
 * publishes no description of its API and calls it unstable —, held against v15.2.0 to v15.4.0, and against its
 * unreleased master (tree 4141629f), whose two changes that reach the shop are taken already: the clients in pages
 * (clients()), and writes refused without the panel's own address as their `Origin`.
 *
 * The way in is HTTP Basic, an admin's username and password on every call: the panel has no API tokens. It keeps no
 * session for it, reports none and counts none. An admin who signs in with a two-factor code is refused (from 15.4),
 * in the very words of a wrong password.
 *
 * Every write carries `Origin`: master refuses one without it where the panel stands behind a proxy it was told of, and
 * later everywhere; no released version reads the header.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException, NotFoundException (the panel's
 * own words for a client it does not have), UnexpectedResponseException (a wrong address) and WgEasyApiException (the
 * panel said no). No secret reaches a message or a log line: the password travels in its header only, and nothing of a
 * client's file is ever quoted — it holds a private key.
 */
final class WgEasyClient
{
    /** The oldest wg-easy the shop works with: the first whose answer to a new client says which one it is. */
    public const FLOOR = '15.2.0';

    /** The panel's words for a client it does not have. */
    private const NO_CLIENT = 'Client not found';

    /** Its words for sign-in by password switched off, for a user switched off, and for a write from another address. */
    private const PASSWORDS_OFF = 'Password authentication is disabled';
    private const USER_OFF = 'User is disabled';
    private const WRONG_ORIGIN = 'Invalid request origin';

    /**
     * How wg-easy 14 and older refuse a call, as `error` alone: they take the bare password in `Authorization`, and have
     * no users.
     */
    private const OLD_REFUSALS = ['Incorrect Password', 'Not Logged In'];

    /** What a client's file has: its two sections. */
    private const FILE = '/^\[Interface\]\s*$.*^\[Peer\]\s*$/ms';

    private const HINT_ADDRESS = "آدرس پنل همان آدرسی است که صفحه ورود \u{2068}wg-easy\u{2069} با آن باز می‌شود (مثل \u{2068}https://vpn.example.com\u{2069})، و نسخه پنل باید " . self::FLOOR . ' یا بالاتر باشد.';
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_LOGIN = "نام کاربری یا رمز اشتباه است، یا ورود دومرحله‌ای (\u{2068}Two Factor Authentication\u{2069}) این کاربر روشن است: \u{2068}wg-easy\u{2069} برای هر دو همین یک جواب را می‌دهد و با ورود دومرحله‌ای هیچ برنامه‌ای را راه نمی‌دهد. اگر رمز درست است، ورود دومرحله‌ای را در صفحه \u{2068}Account\u{2069} پنل خاموش کنید.";
    private const HINT_PASSWORDS_OFF = "ورود با رمز روی این پنل \u{2068}wg-easy\u{2069} خاموش است و فروشگاه راه دیگری برای وصل شدن ندارد؛ متغیر \u{2068}DISABLE_PASSWORD_AUTH\u{2069} را از تنظیمات کانتینر پنل بردارید.";
    private const HINT_USER_OFF = "این کاربر در پنل \u{2068}wg-easy\u{2069} غیرفعال است؛ با کاربر ادمین پنل وصل شوید.";
    private const HINT_ADMIN = "فقط ادمین \u{2068}wg-easy\u{2069} کلاینت می‌سازد؛ نام کاربری و رمز همان کاربری را بدهید که هنگام راه‌اندازی پنل ساخته شده است.";

    /** What to do about an answer that is not wg-easy's API. */
    public const HINT_NOT_API = "این آدرس جواب داد، اما نه مثل \u{2068}API\u{2069} پنل \u{2068}wg-easy\u{2069}؛ احتمالا آدرس پنل اشتباه است.";

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /**
     * @return array<mixed>
     * @throws ProviderException
     */
    public function get(string $path): array
    {
        return $this->decode('GET', $path, $this->send('GET', $path));
    }

    /**
     * A list of clients, whichever way this panel gives it: every one at once, as a list (the released versions, which
     * leave out of account what `$query` says of pages), or a page of them with how many there are (master's).
     *
     * @param array<string, scalar> $query
     * @return array{clients: list<array<string, mixed>>, total: int|null} `total` null where the panel does not say
     * @throws ProviderException
     */
    public function clients(string $path, array $query): array
    {
        $response = $this->send('GET', $path, ['query' => $query]);
        $body = $this->decode('GET', $path, $response);
        // An empty object decodes as an empty list does: it is no word that the panel has no client.
        if (array_is_list($body) && ($body !== [] || str_starts_with(ltrim((string) $response->getBody()), '['))) {
            return ['clients' => PanelHttp::rows(['clients' => $body], 'clients'), 'total' => count($body)];
        }

        return ['clients' => PanelHttp::rows($body, 'clients'), 'total' => is_int($body['total'] ?? null) ? $body['total'] : null];
    }

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>
     * @throws ProviderException
     */
    public function post(string $path, array $json = []): array
    {
        return $this->decode('POST', $path, $this->send('POST', $path, $json === [] ? [] : ['json' => $json]));
    }

    /** @throws ProviderException */
    public function delete(string $path): void
    {
        $this->decode('DELETE', $path, $this->send('DELETE', $path));
    }

    /**
     * The text of a client's WireGuard file, as the panel gave it. An answer that is no such file is a failure, and none
     * of it is quoted.
     *
     * @throws ProviderException
     */
    public function file(string $path): string
    {
        $response = $this->send('GET', $path);
        if ($response->getStatusCode() >= 300) {
            $this->decode('GET', $path, $response);
        }
        $text = str_replace("\r\n", "\n", (string) $response->getBody());

        return preg_match(self::FILE, $text) === 1 ? $text : throw new UnexpectedResponseException($response->getStatusCode(), 'an answer that is no WireGuard file', hint: self::HINT_NOT_API);
    }

    /**
     * The answer's JSON body (PanelHttp::json()), or the typed failure it stands for. `$method` and `$path` name the
     * call in the log. The panel's own refusals say their status beside their words; JSON without both is something in
     * front of the panel, or another site.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response): array
    {
        $body = PanelHttp::json($response, $method !== 'GET', new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API));
        $status = $response->getStatusCode();
        if ($status < 300) {
            return $body;
        }
        if ($status === 401 && in_array($body['error'] ?? null, self::OLD_REFUSALS, true)) {
            throw WgEasyApiException::tooOld(self::FLOOR);
        }
        $said = self::said($body);
        if ($said === null) {
            throw new UnexpectedResponseException($status, hint: $status < 500 ? self::HINT_NOT_API : '');
        }

        throw match (true) {
            $status === 401, $status === 400 && $said === 'Invalid Basic Authorization' => AuthenticationException::loginFailed($said, false, self::HINT_LOGIN),
            $status === 403 && $said === self::PASSWORDS_OFF => AuthenticationException::loginFailed($said, false, self::HINT_PASSWORDS_OFF),
            $status === 403 && $said === self::USER_OFF => AuthenticationException::loginFailed($said, false, self::HINT_USER_OFF),
            $status === 403 && $said === self::WRONG_ORIGIN => WgEasyApiException::wrongOrigin($method, $path, $said),
            $status === 403 => AuthenticationException::insufficientScope($said, self::HINT_ADMIN),
            $status === 404 && $said === self::NO_CLIENT => new NotFoundException("wg-easy {$method} {$path}: {$said}"),
            // A route the panel does not have: its words name the address, which no message repeats.
            $status === 404 => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            default => WgEasyApiException::refused($method, $path, $status, $said),
        };
    }

    /**
     * The panel's words for a refusal, null for JSON that is not its own: `statusCode` with `message` or `statusMessage`,
     * or — as master names them — `status` with `message` or `statusText`.
     *
     * @param array<mixed> $body
     */
    private static function said(array $body): ?string
    {
        if (!is_int($body['statusCode'] ?? $body['status'] ?? null)) {
            return null;
        }
        foreach (['message', 'statusMessage', 'statusText'] as $key) {
            $said = Raw::string($body, $key);
            if ($said !== '') {
                return $said;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options = []): ResponseInterface
    {
        if (!$this->credentials->canLogin()) {
            throw AuthenticationException::missingCredentials()->beforeWrite();
        }
        $headers = ['Accept' => 'application/json', 'Authorization' => 'Basic ' . base64_encode("{$this->credentials->username}:{$this->credentials->password}")];
        $origin = $method === 'GET' ? null : Origin::of($this->connection->baseUrl);

        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, $headers + ($origin !== null ? ['Origin' => $origin] : [])));
    }
}
