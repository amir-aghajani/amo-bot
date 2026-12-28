<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Eylandoo;

use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;

/**
 * HTTP transport for the Eylandoo panel's API (EylanPanel, OVPN Manager), under /api/v1 at the panel's root: JSON in,
 * JSON out, an API key of the main admin's or a reseller's in `X-API-KEY` — the one way in.
 *
 * The panel itself is closed. This was written from its API reference (https://eylandoo.github.io/, commit 3c3cb944 of
 * 2026-08-23, and its revisions 53f4cb40 of 2025-12 and bdcd0c2d of 2026-01, the only ones that show refusals) and its
 * maker's open-source bot (github.com/eylandoo/eylanpanel-bot, 449479ab); nothing was tried on a live panel.
 *
 * Every answer is an envelope: `success`, with `message` for a refusal. The reference gives no HTTP status for one, so
 * `success` decides, whatever the status, and a status of 400 or more is a refusal whatever `success` says. Failures are
 * typed: ConnectionException (nothing answered), AuthenticationException (the key), NotFoundException (the reference's own
 * words for a missing user, matched whole), UnexpectedResponseException (a page, another site's JSON) and
 * EylandooApiException (any other refusal). No body is quoted: the panel's answers carry customers' passwords and keys.
 */
final class EylandooClient
{
    public const HINT_NOT_API = "این آدرس جواب داد، اما نه مثل \u{2068}API\u{2069} پنل \u{2068}Eylandoo\u{2069}: آدرس پنل اشتباه است، یا نسخه پنل شکل دیگری جواب می‌دهد.";

    private const HINT_ADDRESS = "آدرس پنل فقط دامنه و پورت آن است (مثل \u{2068}https://panel.example.com:5000\u{2069})، بدون مسیر ورود؛ اگر آدرس درست است، پنل قدیمی است و باید به‌روز شود.";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_KEY = "کلید \u{2068}API\u{2069} اشتباه یا غیرفعال است؛ کلید فعال را از بخش \u{2068}API Keys\u{2069} پنل کپی کنید.";
    private const HINT_MAIN = "پنل این کار را فقط با کلید \u{2068}API\u{2069} ادمین اصلی انجام می‌دهد؛ کلید او را در تنظیمات اتصال سرور وارد کنید.";

    /** The reference's words for a key missing or not taken. */
    private const KEY_REFUSED = '/^(?:API key is missing|Invalid or inactive API key)\.?\z/i';

    /** Its words for a reseller's key where the main admin's is needed. */
    private const MAIN_NEEDED = '/^Permission denied: Main admin API key required\.?\z/i';

    /**
     * Its words for a user the key's owner does not have — another account's user too, which no answer the connector reads
     * tells apart from a deleted one, nor whose a key is: the card asks the owner to keep to one account's key.
     */
    private const NO_USER = '/^User not found(?: or permission denied)?\.?\z/i';

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /**
     * @param string|null $carried A part of the path that may be a customer's secret, masked in a failure (PanelHttp::CARRIES)
     * @return array<mixed>
     * @throws ProviderException
     */
    public function get(string $path, #[\SensitiveParameter] ?string $carried = null): array
    {
        return $this->request('GET', $path, carried: $carried);
    }

    /**
     * @param array<string, mixed>|null $json Null for a call without a body
     * @return array<mixed>
     * @throws ProviderException
     */
    public function post(string $path, ?array $json = null): array
    {
        return $this->request('POST', $path, $json);
    }

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>
     * @throws ProviderException
     */
    public function put(string $path, array $json): array
    {
        return $this->request('PUT', $path, $json);
    }

    /**
     * @return array<mixed>
     * @throws ProviderException
     */
    public function delete(string $path): array
    {
        return $this->request('DELETE', $path);
    }

    /**
     * One call, and the answer its envelope carries. A write answered with a success and no body is done, with nothing to
     * say of it: [].
     *
     * @param array<string, mixed>|null $json
     * @return array<mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, ?array $json = null, #[\SensitiveParameter] ?string $carried = null): array
    {
        if (!$this->credentials->usesToken()) {
            throw AuthenticationException::missingCredentials();
        }
        $response = $this->http->send($this->connection, $method, $path, ($json !== null ? ['json' => $json] : []) + [
            'headers' => ['Accept' => 'application/json', 'X-API-KEY' => (string) $this->credentials->token],
            PanelHttp::CARRIES => $carried !== null ? [$carried] : [],
        ]);

        $status = $response->getStatusCode();
        if ($status === 401) {
            throw AuthenticationException::rejectedToken($status, self::HINT_KEY, self::said($response->getBody()->__toString()));
        }
        $write = $method !== 'GET';
        $hints = new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API);
        $body = PanelHttp::json($response, $write, $hints);
        $success = $body['success'] ?? null;
        if ($status < 300 && ($success === true || ($write && $body === []))) {
            return $body;
        }
        if ($status < 300 && $success !== false) {
            throw PanelHttp::unreadable($response, $write, $hints);
        }

        $message = Raw::line($body['message'] ?? null);

        throw match (1) {
            preg_match(self::KEY_REFUSED, $message) => AuthenticationException::rejectedToken($status, self::HINT_KEY, $message),
            preg_match(self::MAIN_NEEDED, $message) => AuthenticationException::insufficientScope($message, self::HINT_MAIN),
            preg_match(self::NO_USER, $message) => new NotFoundException("Eylandoo {$method} {$path}: {$message}"),
            default => EylandooApiException::refused($method, $path, $status, $message),
        };
    }

    /** What a 401 says: its JSON `message`, or the start of its page. */
    private static function said(string $raw): string
    {
        $body = json_decode($raw, true);

        return is_array($body) ? Raw::line($body['message'] ?? null) : PanelHttp::excerpt($raw);
    }
}
