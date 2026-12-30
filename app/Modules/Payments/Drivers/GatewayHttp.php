<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers;

use App\Core\Http\AnswerCap;
use App\Core\Security\Encrypter;
use App\Core\Security\SecretMask;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * One call to an online gateway's API, made as every online driver makes it: never following a redirect (an answer is
 * the gateway's own host's or none), an error status read like any other, an answer past ANSWER_MOST never read (the
 * gateway out of reach) — and back its HTTP status and what it answered: its JSON object, empty for anything else (a
 * list, a page, nothing: call()), or its bare text (text()). Each driver brings its address, its credentials, its guard
 * against an empty one and what to make of a refusal — the gateway's own words in it cut short alike (said()), a sum, a
 * code and an id it names read alike (whole(), code(), id()), the page it sends a customer to held to its own host (page()), and the credential a
 * payment was opened with told apart by a keyed fingerprint alike (fingerprint(), Contracts\CredentialBound).
 */
final class GatewayHttp
{
    /** The most of a gateway's own words a log line keeps. */
    private const SAID_MAX = 200;

    /** The most of a gateway's answer read, bytes: its JSON is a few hundred; past this it is no answer to read. */
    public const ANSWER_MOST = 1024 * 1024;

    /** A bank's reference of a payment, as a gateway names it (id()): short enough for `payments.reference`. */
    public const REFERENCE = '/^[A-Za-z0-9-]{1,64}$/D';

    /** The HKDF label of a credential's fingerprint (fingerprint()). */
    private const PRINT_PURPOSE = 'amobot-gateway-credential';

    /** Hex characters of a credential's fingerprint: enough to tell two apart, nothing to give one away. */
    private const PRINT_LENGTH = 16;

    /** The headers a request carries the shop's credential in: Authorization, X-API-Key, Crypto-Pay-API-Token. */
    private const SECRET_HEADERS = '/auth|key|token/i';

    /** The fields of a request's body it does: AqayePardakht's pin, BitPay.ir's api, Zibal's merchant, Rikhtam's key and secret… */
    private const SECRET_FIELDS = ['api', 'api_key', 'key', 'merchant', 'merchant_id', 'pin', 'secret'];

    /** A credential shorter than this is a gateway's public test one (`zibal`, `sandbox`): its own name, not to be masked. */
    private const SECRET_LEAST = 8;

    /** @var list<string> The credentials the gateway asked last was sent. */
    private static array $sent = [];

    /** A gateway's own words for a log line, the shop's credential out of them (hide()), cut short; '' for none (anything but text). */
    public static function said(mixed $words): string
    {
        return is_string($words) ? mb_substr(self::hide($words), 0, self::SAID_MAX) : '';
    }

    /**
     * `$text`, which may quote the gateway asked last, without the credential it was sent: one that writes it back —
     * «bad key …», a page that quotes the request — must not put it in the log or the report group.
     * GatewayUnavailableException passes its detail through here, whatever the driver quoted.
     */
    public static function hide(string $text): string
    {
        return SecretMask::hide($text, self::$sent);
    }

    /**
     * The credentials a request carries: in its headers, in its body, and `$named` — what its caller says is one
     * elsewhere (a key that is part of the address).
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $options
     * @param list<string> $named
     * @return list<string>
     */
    private static function credentials(array $headers, array $options, array $named): array
    {
        $body = (array) ($options['json'] ?? $options['form_params'] ?? []);
        $secrets = [
            ...array_map(static fn(string $value): string => (string) preg_replace('/^Bearer /', '', $value), array_filter($headers, static fn(string $name): bool => preg_match(self::SECRET_HEADERS, $name) === 1, ARRAY_FILTER_USE_KEY)),
            ...array_filter(array_intersect_key($body, array_flip(self::SECRET_FIELDS)), is_string(...)),
            ...$named,
        ];

        return array_values(array_filter($secrets, static fn(string $secret): bool => strlen($secret) >= self::SECRET_LEAST));
    }

    /**
     * A whole sum as a gateway may write one in its answer — a number (50000, or 50000.0), or its digits —; null for
     * anything else.
     */
    public static function whole(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_float($value) && $value >= 0 && $value < 1e15 && fmod($value, 1.0) === 0.0 => (int) $value,
            is_string($value) && preg_match('/^\d{1,15}$/D', $value) === 1 => (int) $value,
            default => null,
        };
    }

    /**
     * A code or status as a gateway may write one in its answer — a number, or its digits, below 0 too —; null for
     * anything else.
     */
    public static function code(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^\s*-?\d{1,9}\s*$/D', $value) === 1 => (int) $value,
            default => null,
        };
    }

    /**
     * An id as a gateway may write one in its answer — text, or a number above 0 —, held to `$pattern` (REFERENCE for a
     * bank's reference); null for anything else.
     */
    public static function id(mixed $value, string $pattern): ?string
    {
        $id = is_int($value) && $value > 0 ? (string) $value : $value;

        return is_string($id) && preg_match($pattern, $id) === 1 ? $id : null;
    }

    /**
     * The page a gateway's answer sends a customer to, when it is one of its own: over https, on `$host` or a host under
     * it; null for anything else, which no customer is sent to.
     */
    public static function page(mixed $url, string $host): ?string
    {
        return is_string($url) && preg_match('~^https://([a-z0-9-]+\.)*' . preg_quote($host, '~') . '/[\x21-\x7e]*$~D', $url) === 1 ? $url : null;
    }

    /**
     * A credential's fingerprint (Contracts\CredentialBound) — the start of its hash keyed from APP_KEY: the database alone
     * never gives the credential away —; null for no credential, or no key to make one with.
     */
    public static function fingerprint(Encrypter $encrypter, string $credential): ?string
    {
        return $credential === '' || !$encrypter->isReady() ? null : substr($encrypter->mac($credential, self::PRINT_PURPOSE), 0, self::PRINT_LENGTH);
    }

    /**
     * Whether the payment was opened under another credential than the one whose fingerprint is `$now`: the one its open()
     * kept (CredentialBound::PRINT) differs. False when either is missing — a payment kept without one is asked as before.
     */
    public static function otherCredential(Payment $payment, ?string $now): bool
    {
        $kept = $payment->invoice[CredentialBound::PRINT] ?? null;

        return is_string($kept) && $now !== null && !hash_equals($kept, $now);
    }

    /**
     * A call whose answer is JSON, its object read.
     *
     * @param string $name The gateway as the log names it: "<name> is out of reach"
     * @param array<string, mixed> $options The request's own: `json`, `query`
     * @param array<string, string> $headers Its credentials
     * @param list<string> $secrets What else of the request is the shop's credential — a key that is part of the address (a
     *                              node of the owner's own) —: kept out of the log as the headers' and the body's are
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or its answer past ANSWER_MOST (never read: AnswerCap)
     */
    public static function call(ClientInterface $http, string $name, string $method, string $url, array $options = [], array $headers = [], array $secrets = []): array
    {
        $response = self::send($http, $name, $method, $url, $options, $headers + ['Accept' => 'application/json'], $secrets);
        $answer = json_decode((string) $response->getBody(), true);

        return [$response->getStatusCode(), is_array($answer) && !array_is_list($answer) ? $answer : []];
    }

    /**
     * A call to a gateway that answers in bare text (BitPay.ir: a number): its HTTP status and its body, trimmed of white
     * space and a byte-order mark.
     *
     * @param array<string, mixed> $options The request's own: `form_params`, `query`
     * @param array<string, string> $headers Its credentials
     * @return array{int, string}
     * @throws GatewayUnavailableException out of reach, or its answer past ANSWER_MOST (never read: AnswerCap)
     */
    public static function text(ClientInterface $http, string $name, string $method, string $url, array $options = [], array $headers = []): array
    {
        $response = self::send($http, $name, $method, $url, $options, $headers + ['Accept' => 'application/json, text/plain'], []);

        return [$response->getStatusCode(), trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $response->getBody()) ?? '')];
    }

    /**
     * The request, as call() and text() make it: no redirect followed, any status read, its answer held to ANSWER_MOST.
     *
     * @param array<string, mixed> $options
     * @param array<string, string> $headers
     * @param list<string> $secrets
     * @throws GatewayUnavailableException
     */
    private static function send(ClientInterface $http, string $name, string $method, string $url, array $options, array $headers, array $secrets): ResponseInterface
    {
        self::$sent = self::credentials($headers, $options, $secrets);
        $stopped = false;
        $tooLarge = sprintf('%s answered more than %d KiB; the answer was not read', $name, intdiv(self::ANSWER_MOST, 1024));
        try {
            $response = $http->request($method, $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => $headers,
            ] + $options + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException | \InvalidArgumentException $e) {
            // An address the client cannot make a request of (a port no address has) is thrown as no client's exception: out of
            // reach like any other, its words through the same mask.
            throw new GatewayUnavailableException($stopped ? $tooLarge : "{$name} is out of reach: {$e->getMessage()}", $e, oversized: $stopped);
        }
        if (AnswerCap::past($response, self::ANSWER_MOST)) {
            throw new GatewayUnavailableException($tooLarge, oversized: true);
        }

        return $response;
    }
}
