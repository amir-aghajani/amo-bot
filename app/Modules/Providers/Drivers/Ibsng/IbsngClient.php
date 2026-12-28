<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Ibsng;

use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use Psr\Http\Message\ResponseInterface;

/**
 * Transport for the API of the free IBSng, A1.24: XML-RPC over HTTP, every call a POST of one struct to the address
 * itself. Written from the source at github.com/AfazTech/IBSng, commit 3a3d56c (core/server/). It is the one class that
 * knows how a call travels: the commercial IBSng's JSON-RPC would be another beside it, with the same call().
 *
 * There is no session and no key: the admin's username and password go in every call, in clear, so the address should be
 * HTTPS. The panel has four threads for this API, so calls go one after another.
 *
 * Failures are typed: ConnectionException (nothing answered: by default the port listens to its own server alone),
 * AuthenticationException (the sign-in refused, or an admin without the right), NotFoundException (IBSng's own words for
 * a user it does not have), UnexpectedResponseException (no XML-RPC, or some cut short, of which nothing is quoted: it
 * holds customers' passwords) and IbsngApiException (the panel said no).
 */
final class IbsngClient
{
    /** The permission an admin must have to give a user its traffic: IBSng checks one for it that it lets nobody grant. */
    public const GOD = 'GOD';

    /** The sign-in every new IBSng comes with, its username and its password. */
    private const FACTORY = 'system';

    private const PATH = '/';

    private const NO_USER = ['NORMAL_USERNAME_DOESNT_EXISTS', 'USERID_DOESNT_EXISTS'];
    private const NO_LOGIN = ['INCORRECT_PASSWORD', 'NO_SUCH_ADMIN', 'ADMIN_USERNAME_INVALID'];
    private const LOCKED = 'ADMIN_LOCKED';
    private const BANNED = 'ADDRESS_BANNED';
    private const NO_RIGHT = ['ACCESS_DENIED', 'DONT_HAVE_PERMISSION'];

    /** What a failure says in place of an answer that came cut short. */
    private const CUT_SHORT = 'an answer that is not whole XML-RPC';

    private const HINT_CLOSED = "\u{2068}API\u{2069} این پنل در ابتدا فقط از داخل خود سرورش باز است (\u{2068}127.0.0.1:1235\u{2069}). روی سرور \u{2068}IBSng\u{2069}، در تنظیمات \u{2068}Apache\u{2069} یک مسیر \u{2068}HTTPS\u{2069} به آن بدهید و فقط \u{2068}IP\u{2069} هاست فروشگاه را مجاز کنید؛ یا در تنظیمات پنل \u{2068}IBS_SERVER_IP\u{2069} را \u{2068}0.0.0.0\u{2069} بگذارید و پورت را در فایروال فقط برای همان \u{2068}IP\u{2069} باز کنید.";
    private const HINT_ADDRESS = "آدرس باید به \u{2068}API\u{2069} پنل برسد (\u{2068}XML-RPC\u{2069}، پورت \u{2068}1235\u{2069} یا مسیری که در \u{2068}Apache\u{2069} به آن داده‌اید)، نه به صفحه‌های وب \u{2068}/IBSng\u{2069}.";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا یک \u{2068}/\u{2069} در پایان مسیری که در \u{2068}Apache\u{2069} گذاشته‌اید.";
    private const HINT_BLOCKED = "وب‌سرور جلوی پنل این درخواست را نپذیرفت؛ \u{2068}IP\u{2069} هاست فروشگاه را در تنظیمات همان مسیر مجاز کنید.";
    private const HINT_DOWN = "وب‌سرور جواب داد ولی به هسته \u{2068}IBSng\u{2069} نرسید؛ ببینید سرویس \u{2068}IBSng\u{2069} روی سرورش روشن است.";
    private const HINT_LOCKED = "این ادمین در \u{2068}IBSng\u{2069} قفل است؛ در بخش \u{2068}Admin\u{2069} پنل قفلش را بردارید.";
    private const HINT_BANNED = "این ادمین در \u{2068}IBSng\u{2069} فقط از آدرس‌های مشخصی وارد می‌شود (\u{2068}LIMIT LOGIN ADDR\u{2069})؛ \u{2068}IP\u{2069} هاست فروشگاه را به آن‌ها اضافه کنید، یا اگر آدرس بالا از \u{2068}Apache\u{2069} خود سرور پنل می‌گذرد، \u{2068}127.0.0.1\u{2069} را: پنل آن درخواست‌ها را از خودش می‌بیند.";
    public const HINT_RIGHT = "ادمینی بدهید که در \u{2068}IBSng\u{2069} دسترسی \u{2068}GOD\u{2069} دارد: این نسخه تعیین حجم کاربر را به هیچ ادمین دیگری اجازه نمی‌دهد.";
    public const HINT_FACTORY = "رمز اولیه \u{2068}IBSng\u{2069} (\u{2068}system / system\u{2069}) پذیرفته نمی‌شود: هر کس آن را بداند کل سرور را در دست دارد. اول رمز این ادمین را در پنل عوض کنید.";

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /** The admin's username, which owns the users the shop makes. */
    public function admin(): string
    {
        return (string) $this->credentials->username;
    }

    /** Whether a sign-in is the one every new IBSng comes with; the panel cuts the spaces around a password too. */
    public static function isFactory(?string $username, #[\SensitiveParameter] ?string $password): bool
    {
        return trim((string) $username) === self::FACTORY && trim((string) $password) === self::FACTORY;
    }

    /**
     * What `$method` answers, given its named arguments. `$carries`: the customer's secrets among them, which no failure
     * may quote.
     *
     * @param array<string, mixed> $arguments
     * @param list<string> $carries
     * @throws ProviderException
     */
    public function call(Method $method, #[\SensitiveParameter] array $arguments = [], #[\SensitiveParameter] array $carries = []): mixed
    {
        if (!$this->credentials->canLogin()) {
            throw AuthenticationException::missingCredentials();
        }
        $body = XmlRpc::call($method->value, ['auth_name' => $this->credentials->username, 'auth_pass' => $this->credentials->password, 'auth_type' => 'ADMIN'] + $arguments);

        try {
            $response = $this->http->send($this->connection, 'POST', self::PATH, ['headers' => ['Content-Type' => 'text/xml'], 'body' => $body, PanelHttp::CARRIES => $carries]);
        } catch (ConnectionException $e) {
            throw in_array($e->failure, [ConnectionFailure::Refused, ConnectionFailure::Timeout], true) ? $e->withHint(self::HINT_CLOSED) : $e;
        }

        return $this->read($method, $response);
    }

    /**
     * An answer that is a struct or a list; anything else is of no shape the shop knows, a write's one that may be done.
     *
     * @param array<string, mixed> $arguments
     * @param list<string> $carries
     * @return array<mixed>
     * @throws ProviderException
     */
    public function rows(Method $method, #[\SensitiveParameter] array $arguments = [], #[\SensitiveParameter] array $carries = []): array
    {
        $answer = $this->call($method, $arguments, $carries);

        return is_array($answer) ? $answer : throw self::misshapen($method);
    }

    /** An answer in XML-RPC that does not hold what the method gives. */
    public static function misshapen(Method $method): UnexpectedResponseException
    {
        return self::marked($method, new UnexpectedResponseException(200, "an answer to {$method->value} of another shape", hint: self::HINT_ADDRESS));
    }

    /** @throws ProviderException */
    private function read(Method $method, ResponseInterface $response): mixed
    {
        if (PanelHttp::isRedirect($response)) {
            throw PanelHttp::redirected($response, self::hints());
        }
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        if ($status === 500 && trim($body) === '') {
            throw IbsngApiException::brokeDown($method);
        }
        if (!XmlRpc::answers($body)) {
            $failure = PanelHttp::unreadable($response, $method->writes(), self::hints());

            // A success with nothing in it: the panel's answer lost on its way, not another site's page.
            throw trim($body) === '' && $status < 300 ? self::marked($method, $failure) : $failure;
        }
        try {
            $answer = XmlRpc::answer($body);
        } catch (\UnexpectedValueException) {
            $failure = new UnexpectedResponseException($status, self::CUT_SHORT);

            throw $status < 300 ? self::marked($method, $failure) : $failure;
        }

        return $answer['fault'] === null ? $answer['value'] : throw self::failed($method, $answer['fault']);
    }

    /** The typed failure a fault stands for, by the key it begins with. */
    private static function failed(Method $method, string $said): ProviderException
    {
        $key = IbsngApiException::keyOf($said);

        return match (true) {
            in_array($key, self::NO_USER, true) => new NotFoundException("IBSng {$method->value}: {$said}"),
            in_array($key, self::NO_LOGIN, true) => AuthenticationException::loginFailed($said, false),
            $key === self::LOCKED => AuthenticationException::loginFailed($said, false, self::HINT_LOCKED),
            $key === self::BANNED => AuthenticationException::loginFailed($said, false, self::HINT_BANNED),
            in_array($key, self::NO_RIGHT, true) => AuthenticationException::insufficientScope($said, self::HINT_RIGHT),
            default => IbsngApiException::refused($method, $said),
        };
    }

    /** `$failure` of an answer that came: a write it followed may be done. */
    private static function marked(Method $method, UnexpectedResponseException $failure): UnexpectedResponseException
    {
        return $method->writes() ? $failure->afterWrite() : $failure;
    }

    /** IBSng's likely causes of an answer that is not its API. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(
            redirect: self::HINT_REDIRECT,
            unknownRoute: self::HINT_ADDRESS,
            notApi: self::HINT_ADDRESS,
            refused: self::HINT_ADDRESS,
            byStatus: [401 => self::HINT_BLOCKED, 403 => self::HINT_BLOCKED, 502 => self::HINT_DOWN, 503 => self::HINT_DOWN],
        );
    }
}
