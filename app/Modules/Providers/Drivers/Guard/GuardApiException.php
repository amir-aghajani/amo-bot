<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Guard;

use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Support\Raw;

/**
 * Guard answered and refused the call: `panelMessage` is its `message`, with each field its validation refused; the
 * message names the call, for the log. A name taken is the 409 the shop takes for one (refused()), whatever status Guard
 * says it with; a 403 is a rule of the admin's (a service not given to a seller, a seller's cap), never another admin's
 * subscription — a seller's list leaves those out. An error of its own (a 5xx) on a write may have come after the write
 * was done (mayHaveBeenDone()).
 */
final class GuardApiException extends PanelApiException
{
    /** HTTP 409: what the shop takes for a name taken (ProvisioningService). */
    public const CONFLICT = 409;

    /** How a refusal may word a name taken — Guard's own words are not known: the usual ones. */
    private const TAKEN = '/already (?:exists|taken|in use)|duplicate|unique/i';

    /** The create route, where a refusal naming the username as taken in any words is a name taken (createTaken()). */
    private const CREATE = '/api/subscriptions';

    /** A field that is the username, as Go's validation may name it ("username", "Username", "[0].username"). */
    private const USERNAME_FIELD = '/(?:^|[.\]])user_?name$/i';

    /** Words naming the username, and words for one taken. */
    private const USERNAME_WORDS = '/user[ _-]?name/i';
    private const TAKEN_WORDS = '/exist|taken|already|duplicate|unique/i';

    /** Validation tags about a name's shape — a refusal the next name of the same shape would get too —, never one taken. */
    private const SHAPE_TAGS = ['required', 'min', 'max', 'len', 'lt', 'lte', 'gt', 'gte', 'eq', 'ne', 'oneof', 'lowercase', 'uppercase', 'alpha', 'alphanum', 'alphaunicode', 'alphanumunicode', 'numeric', 'number', 'ascii', 'printascii', 'excludes', 'excludesall', 'excludesrune', 'startswith', 'endswith', 'startsnotwith', 'endsnotwith', 'contains', 'containsany', 'containsrune', 'username'];
    private const SHAPE_WORDS = '/format|pattern|regex|valid|length|char|case|ascii|alpha|numeric|required|min|max/i';

    private const HINT_FORBIDDEN = 'پنل این کار را به این ادمین نمی‌دهد: مثلا سرویسی که به این فروشنده داده نشده، سقف کاربر یا حجم فروشنده که پر شده، یا ادمینی که غیرفعال است؛ دسترسی‌های ادمین را در پنل بررسی کنید.';
    private const HINT_NOT_KEPT = 'پنل حجم یا زمانی جز آنچه فرستاده شد نگه داشت؛ ممکن است سقف حجم یا زمان فروشنده آن را محدود کرده باشد. سرویس را در پنل بررسی کنید.';

    /** Whether the call was a write: anything but a GET. */
    private readonly bool $write;

    public function __construct(string $method, string $path, int $httpStatus, string $panelMessage, string $hint = '')
    {
        parent::__construct(self::callFailed('Guard', $method, $path, $httpStatus, $panelMessage), $httpStatus, $panelMessage, $hint);
        $this->write = $method !== 'GET';
    }

    /**
     * The panel's refusal of a call: a name taken said as the 409 it is, a 403 with what to check. `$body` is its answer:
     * its `message` alone is read for a name taken on any call — the fields its validation refused are another field's
     * as often (a Telegram id already used) —, and the whole of it for a create's (createTaken()). Without one, the
     * words `$panelMessage` gives are read.
     *
     * @param array<mixed> $body
     */
    public static function refused(string $method, string $path, int $httpStatus, string $panelMessage, array $body = []): self
    {
        $message = $body === [] ? $panelMessage : self::messageOf($body);
        $taken = $httpStatus >= 400 && $httpStatus < 500
            && (preg_match(self::TAKEN, $message) === 1 || ($method === 'POST' && $path === self::CREATE && self::createTaken($body)));
        $status = $taken ? self::CONFLICT : $httpStatus;

        return new self($method, $path, $status, $panelMessage, $status === 403 ? self::HINT_FORBIDDEN : '');
    }

    /**
     * An answer's `message` as one line — a list of them joined —; '' for none.
     *
     * @param array<mixed> $body
     */
    public static function messageOf(array $body): string
    {
        $message = $body['message'] ?? null;

        return match (true) {
            is_array($message) => implode('; ', Raw::stringsOf($message)),
            is_scalar($message) => (string) $message,
            default => '',
        };
    }

    /** A write answered as done whose subscription has other limits than were sent. */
    public static function notKept(string $method, string $path): self
    {
        return new self($method, $path, 200, 'the subscription has other limits than were sent', self::HINT_NOT_KEPT);
    }

    /** A seller's list leaves out another admin's subscriptions: a 403 is a rule of the admin's, no name taken. */
    public function hidesAnothersClient(): bool
    {
        return false;
    }

    /** A 5xx on a write is Guard's own error, which may have come after its database took the write. */
    public function mayHaveBeenDone(): bool
    {
        return !$this->sentNoWrite() && (parent::mayHaveBeenDone() || ($this->write && $this->httpStatus >= 500));
    }

    /**
     * Whether a create's refusal says its username is taken, in words of Guard's not known: a field refused that is the
     * username, for a reason (its tag) not about its shape; or its message, or a field's, naming the username with a word
     * for one taken. A wrong "no" holds a delivery up for good, a wrong "yes" costs the shop a try of its next name: the
     * shape refusals alone (pattern, lengths) are left as they are.
     *
     * @param array<mixed> $body
     */
    private static function createTaken(array $body): bool
    {
        $said = [is_scalar($body['message'] ?? null) ? (string) $body['message'] : ''];
        foreach (Raw::objectsOf($body['errors'] ?? null) as $issue) {
            $field = Raw::string($issue, 'field');
            $tag = strtolower(Raw::string($issue, 'tag'));
            if (preg_match(self::USERNAME_FIELD, $field) === 1 && $tag !== '' && !in_array($tag, self::SHAPE_TAGS, true) && preg_match(self::SHAPE_WORDS, $tag) !== 1) {
                return true;
            }
            $said[] = "{$field}: " . Raw::string($issue, 'message');
        }
        foreach ($said as $words) {
            if (preg_match(self::USERNAME_WORDS, $words) === 1 && preg_match(self::TAKEN_WORDS, $words) === 1) {
                return true;
            }
        }

        return false;
    }
}
