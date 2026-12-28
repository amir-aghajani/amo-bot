<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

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
 * HTTP transport for X-Panel's API (Laravel; routes/web.php, prefix `api`, and ApiController.php), read at the branch
 * `master` of xpanel-cp/XPanel-SSH-User-Management on 2026-12-28 — tree 8a5f5cde, `version.json` 400 —; both files are
 * the same in every tag from v3-9-7 (1766c171) to v4-0 (991feb1a).
 *
 * The token goes in the path of a GET (`/api/{token}/…`) and in the form of a POST. The panel says nearly everything with
 * a 200 and a `message`: a write is done only on the one message its handler gives for it; `Not Exist User` is a user it
 * does not have, `User Exist` a name taken; and a token it does not know, or an address outside the token's allowed one,
 * gets a page headed «Limit Access» — with a 200 too. Any other success is a failure, to a write one that may have been
 * done. Every call about a user is held to XPanelNames before it is sent: the panel puts names into a root shell.
 *
 * No secret reaches a message or a log line: a call is named by its route, `{token}` in the token's place, and the token
 * is masked in whatever is quoted, as a column of the server's own (PanelSecrets), a customer's password as one the call
 * carries.
 */
final class XPanelClient
{
    /** The oldest release whose API was read to be the one written for. */
    public const FLOOR = '3.9.7';

    /** What to do about an answer that is not X-Panel's API. */
    public const HINT_NOT_API = "احتمالا آدرس یا پورت پنل اشتباه است: آدرس خود پنل \u{2068}X-Panel\u{2069} را با پورت آن و بدون \u{2068}/cp\u{2069} بدهید.";

    private const HINT_TOKEN = "پنل \u{2068}X-Panel\u{2069} این توکن را نپذیرفت: یا توکن اشتباه است یا حذف و عوض شده، یا \u{2068}IP\u{2069} مجاز آن در «تنظیمات» › \u{2068}API\u{2069} پنل با \u{2068}IP\u{2069} هاست فروشگاه یکی نیست (اگر اتصال از پراکسی است، \u{2068}IP\u{2069} پراکسی).";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069} (در این پنل با پورتی دیگر)، یا آدرس دیگری برای پنل.";
    private const HINT_ADDRESS = "آدرس پنل را با پورت آن و بدون \u{2068}/cp\u{2069} بدهید؛ پنل باید \u{2068}X-Panel\u{2069} نسخه \u{2068}" . self::FLOOR . "\u{2069} یا بالاتر باشد (نه \u{2068}X-NET\u{2069}).";

    /** The heading of the page checktoken() ends a call with (resources/views/access.blade.php). */
    private const REFUSED = 'Limit Access';

    private const NO_USER = 'Not Exist User';
    private const NAME_TAKEN = 'User Exist';

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /**
     * What a GET under the token answers.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    public function get(string $route): array
    {
        $path = "/api/{token}/{$route}";

        return $this->decode('GET', $path, $this->send('GET', '/api/' . rawurlencode($this->token()) . "/{$route}"), false);
    }

    /**
     * What the panel says of the user `$name`.
     *
     * @return array<mixed>
     * @throws NotFoundException when it has none
     * @throws ProviderException
     */
    public function user(string $name): array
    {
        return $this->get('user/' . self::held($name, 'GET', '/api/{token}/user/{name}'));
    }

    /**
     * One write about the user `$name`, done only on `$done`, the panel's message for it. Answers whether the panel said so:
     * a success without a body — its answer to a delete of a user that is not active — says nothing.
     *
     * @param array<string, scalar|null> $fields Null: left out, which the panel reads as empty
     * @throws NotFoundException when the panel has no such user
     * @throws ProviderException
     */
    public function write(string $action, string $name, string $done, #[\SensitiveParameter] array $fields = []): bool
    {
        $path = "/api/{$action}";
        self::held($name, 'POST', $path);
        $password = $fields['password'] ?? null;
        $answer = $this->decode('POST', $path, $this->send('POST', $path, [
            'form_params' => ['token' => $this->token(), 'username' => $name] + array_filter($fields, static fn(string|int|float|bool|null $value): bool => $value !== null),
        ] + (is_string($password) ? [PanelHttp::CARRIES => [$password]] : [])), true);

        return self::said($answer, $done);
    }

    /**
     * The user's sessions ended: a write the panel takes by GET.
     *
     * @throws ProviderException
     */
    public function kill(string $name): void
    {
        $path = '/api/{token}/kill/user/{name}';
        $route = 'kill/user/' . self::held($name, 'GET', $path);
        self::said($this->decode('GET', $path, $this->send('GET', '/api/' . rawurlencode($this->token()) . "/{$route}"), true), 'User Killed');
    }

    /** `$name`, once it is one a call may carry (XPanelNames). */
    private static function held(string $name, string $method, string $path): string
    {
        return XPanelNames::allows($name) ? $name : throw XPanelApiException::badName($method, $path);
    }

    private function token(): string
    {
        return $this->credentials->usesToken() ? (string) $this->credentials->token : throw AuthenticationException::missingCredentials();
    }

    /**
     * Whether a write's answer says it is done; false for one that says nothing. Another message may be a later release's
     * word for the same: it may have been done.
     *
     * @param array<mixed> $answer
     * @throws UnexpectedResponseException
     */
    private static function said(array $answer, string $done): bool
    {
        return match (true) {
            $answer === [] => false,
            ($answer['message'] ?? null) === $done => true,
            default => throw (new UnexpectedResponseException(200, 'an answer that does not say the change was made', hint: self::HINT_NOT_API))->afterWrite(),
        };
    }

    /**
     * The answer's JSON (PanelHttp::json()), or the typed failure it stands for. A 404 is Laravel's for a route it does not
     * have: the API itself answers none.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response, bool $write): array
    {
        $status = $response->getStatusCode();
        if ($status < 300 && self::isRefusal((string) $response->getBody())) {
            throw AuthenticationException::rejectedToken($status, self::HINT_TOKEN, self::REFUSED);
        }

        $body = PanelHttp::json($response, $write, self::hints());
        $message = array_is_list($body) ? '' : Raw::string($body, 'message');

        return match (true) {
            $status === 404 => throw new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            $status >= 300 => throw XPanelApiException::refused($method, $path, $status, $message, $write),
            $message === self::NO_USER => throw new NotFoundException("X-Panel {$method} {$path}: {$message}"),
            $message === self::NAME_TAKEN => throw XPanelApiException::taken($message),
            default => $body,
        };
    }

    /** Whether a page is the panel's own refusal of the token or the address asking. */
    private static function isRefusal(string $body): bool
    {
        return !PanelHttp::looksJson($body) && str_contains($body, self::REFUSED);
    }

    /**
     * `Accept` asks Laravel for its errors in JSON: without it a field it will not take is answered with a redirect.
     *
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options = []): ResponseInterface
    {
        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json']));
    }

    /** X-Panel's likely causes of an answer that is not its API. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API);
    }
}
