<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers;

use App\Core\Http\AnswerCap;
use App\Core\Security\Encrypter;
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
 * against an empty one and what to make of a refusal — the gateway's own words in it cut short alike (said()), a sum it
 * names read alike (whole()), the page it sends a customer to held to its own host (page()), and the credential a
 * payment was opened with told apart by a keyed fingerprint alike (fingerprint(), Contracts\CredentialBound).
 */
final class GatewayHttp
{
    /** The most of a gateway's own words a log line keeps. */
    private const SAID_MAX = 200;

    /** The most of a gateway's answer read, bytes: its JSON is a few hundred; past this it is no answer to read. */
    public const ANSWER_MOST = 1024 * 1024;

    /** The HKDF label of a credential's fingerprint (fingerprint()). */
    private const PRINT_PURPOSE = 'amobot-gateway-credential';

    /** Hex characters of a credential's fingerprint: enough to tell two apart, nothing to give one away. */
    private const PRINT_LENGTH = 16;

    /** A gateway's own words for a log line, cut short; '' for none (anything but text). */
    public static function said(mixed $words): string
    {
        return is_string($words) ? mb_substr($words, 0, self::SAID_MAX) : '';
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
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or its answer past ANSWER_MOST (never read: AnswerCap)
     */
    public static function call(ClientInterface $http, string $name, string $method, string $url, array $options = [], array $headers = []): array
    {
        $response = self::send($http, $name, $method, $url, $options, $headers + ['Accept' => 'application/json']);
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
        $response = self::send($http, $name, $method, $url, $options, $headers + ['Accept' => 'application/json, text/plain']);

        return [$response->getStatusCode(), trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $response->getBody()) ?? '')];
    }

    /**
     * The request, as call() and text() make it: no redirect followed, any status read, its answer held to ANSWER_MOST.
     *
     * @param array<string, mixed> $options
     * @param array<string, string> $headers
     * @throws GatewayUnavailableException
     */
    private static function send(ClientInterface $http, string $name, string $method, string $url, array $options, array $headers): ResponseInterface
    {
        $stopped = false;
        $tooLarge = sprintf('%s answered more than %d KiB; the answer was not read', $name, intdiv(self::ANSWER_MOST, 1024));
        try {
            $response = $http->request($method, $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => $headers,
            ] + $options + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException $e) {
            throw new GatewayUnavailableException($stopped ? $tooLarge : "{$name} is out of reach: {$e->getMessage()}", $e);
        }
        if (AnswerCap::past($response, self::ANSWER_MOST)) {
            throw new GatewayUnavailableException($tooLarge);
        }

        return $response;
    }
}
