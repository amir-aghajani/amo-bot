<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Wui;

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
 * HTTP transport for W-UI's API (Go, under the panel's secret path and /api): JSON in, JSON out. Written from the
 * source of v3.4.3 (main at 015c5c38): its handlers in internal/api and internal/service, over docs/reference/api.md.
 *
 * An API token is the one way in, as a bearer: the owner's (`wui_…`, the whole panel) or an operator's (`wuo_…`, an
 * admin's or a reseller's: their own customers, on the tunnels given to them). A session wants a cookie beside its
 * token and may want a two-factor code, so the shop signs in to none. No token is read-only.
 *
 * A body with a field the panel does not know is refused, never ignored. Its refusals are `{error, code, field}`: a 401
 * is a token not taken, or an operator paused; a 403 a page or a part of the panel the token does not reach; both leave
 * the server out of use. A path outside the panel's secret one, and a route it does not have, is Go's plain-text 404;
 * any other path under it is the dashboard's page.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException, NotFoundException (the panel's
 * own words for a customer it does not have, matched whole), UnexpectedResponseException (a wrong address) and
 * WuiApiException (the panel said no). No secret reaches a message or a log line: the token travels in its header only,
 * and nothing that looks like JSON, or a list of links, is ever quoted.
 */
final class WuiClient
{
    /**
     * The oldest W-UI the shop works with: the first with operators' tokens, with new keys and a new link in one
     * change, and with whether links are served told beside a customer's own.
     */
    public const FLOOR = '3.3.0';

    /** What an operator's token begins with; the owner's begins with `wui_`. */
    private const OPERATOR_TOKEN = 'wuo_';

    /**
     * The panel's words for a customer it does not have, each whole: its reads' and its files'. Its links' («No client
     * 7») are none of them: it says those of any error of its database (WuiApiException::saysNoToken()).
     */
    private const NO_CLIENT = '/^(?:Client \d+|No such client)\z/';

    /** What the panel tells an operator who is paused: its account, its admin's, its term or its traffic. */
    private const PAUSED = '/^your (?:account|admin|data allowance)/i';

    private const HINT_ADDRESS = "آدرس پنل همان آدرسی است که \u{2068}W-UI\u{2069} با آن باز می‌شود، همراه مسیر مخفی‌اش (مثل \u{2068}https://vpn.example.com:2053/k3x9\u{2069})؛ نسخه پنل هم باید " . self::FLOOR . ' یا بالاتر باشد.';
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_TOKEN = "توکن \u{2068}API\u{2069} اشتباه است، باطل شده یا مدتش تمام شده است (توکن ادمین یا ریسلر اگر مدتی برایش ندهید 90 روزه است). توکن مالک (\u{2068}wui_\u{2069}) روی پورت ادمین‌ها و ریسلرها پذیرفته نمی‌شود؛ اگر مالک پورت جدا دارد، آدرس همان پورت را بدهید. توکن تازه مالک را در \u{2068}Settings\u{2069} › \u{2068}Authentication\u{2069} › \u{2068}API Token\u{2069} بسازید؛ توکن تازه ادمین یا ریسلر را از مالک پنل یا ادمین بالادست بگیرید.";
    private const HINT_PAUSED = "این ادمین یا ریسلر در \u{2068}W-UI\u{2069} متوقف است (حسابش خاموش شده، مدتش تمام شده، حجمش مصرف شده یا ادمین بالادستش متوقف است) و سرویس همه مشتری‌هایش قطع است؛ مالک پنل باید در بخش \u{2068}Admins\u{2069} یا \u{2068}Resellers\u{2069} آن را دوباره راه بیندازد.";
    private const HINT_FORBIDDEN = "اگر توکن یک ادمین \u{2068}W-UI\u{2069} است، مالک پنل باید در بخش \u{2068}Admins\u{2069} صفحه \u{2068}Customers\u{2069} را برایش روشن کند؛ یا با توکن مالک (\u{2068}wui_\u{2069}) وصل شوید.";

    /** What to do about an answer that is not W-UI's API. */
    public const HINT_NOT_API = "این آدرس جواب داد، اما نه مثل \u{2068}API\u{2069} پنل \u{2068}W-UI\u{2069}؛ احتمالا آدرس پنل یا مسیر مخفی آن اشتباه است.";

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /** Whether the token is an operator's, which reaches none of the owner's routes. */
    public function isOperators(): bool
    {
        return str_starts_with((string) $this->credentials->token, self::OPERATOR_TOKEN);
    }

    /**
     * @param array<string, scalar> $query
     * @return array<mixed>
     * @throws ProviderException
     */
    public function get(string $path, array $query = []): array
    {
        return $this->decode('GET', $path, $this->send('GET', $path, $query === [] ? [] : ['query' => $query]));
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

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>
     * @throws ProviderException
     */
    public function patch(string $path, array $json): array
    {
        return $this->decode('PATCH', $path, $this->send('PATCH', $path, ['json' => $json]));
    }

    /** @throws ProviderException */
    public function delete(string $path): void
    {
        $this->decode('DELETE', $path, $this->send('DELETE', $path, []));
    }

    /**
     * A GET answered with a list of links, base64 of one a line — W-UI's one answer that is not JSON —, as it came. One
     * that holds no link (a page, JSON, other text) is a failure, and none of it is quoted: a link is a customer's key.
     *
     * @param array<string, scalar> $query
     * @throws ProviderException
     */
    public function links(string $path, array $query): string
    {
        $response = $this->send('GET', $path, ['query' => $query]);
        if ($response->getStatusCode() >= 300) {
            $this->decode('GET', $path, $response);
        }
        $body = trim((string) $response->getBody());

        return str_contains((string) Raw::base64($body), '://') ? $body : throw new UnexpectedResponseException($response->getStatusCode(), 'an answer that is no list of links', hint: self::HINT_NOT_API);
    }

    /**
     * The answer's JSON body (PanelHttp::json()), or the typed failure it stands for. `$method` and `$path` name the
     * call in the log. JSON without W-UI's `error` is something in front of the panel, or another site.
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
        $said = $body['error'] ?? null;
        if (!is_string($said)) {
            throw new UnexpectedResponseException($status, hint: $status < 500 ? self::HINT_NOT_API : '');
        }

        throw match (true) {
            $status === 401 => AuthenticationException::rejectedToken(401, preg_match(self::PAUSED, $said) === 1 ? self::HINT_PAUSED : self::HINT_TOKEN, $said),
            $status === 403 => AuthenticationException::insufficientScope($said, self::HINT_FORBIDDEN),
            $status === 404 && preg_match(self::NO_CLIENT, $said) === 1 => new NotFoundException("W-UI {$method} {$path}: {$said}"),
            default => WuiApiException::refused($method, $path, $status, $said, Raw::string($body, 'code'), Raw::string($body, 'field')),
        };
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        if (!$this->credentials->usesToken()) {
            throw AuthenticationException::missingCredentials()->beforeWrite();
        }

        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $this->credentials->token]));
    }
}
