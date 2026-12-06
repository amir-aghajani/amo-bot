<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers;

use App\Core\Http\AnswerCap;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * One call to an online gateway's API, made as every online driver makes it: never following a redirect (an answer is
 * the gateway's own host's or none), asking for JSON, an error status read like any other, an answer past ANSWER_MOST
 * never read (the gateway out of reach) — and back its HTTP status
 * and its JSON object, empty for anything else (a list, a page, nothing). Each driver brings its address, its
 * credentials, its guard against an empty one and what to make of a refusal — the gateway's own words in it cut short
 * alike (said()), a sum it names read alike (whole()), and the page it sends a customer to held to its own host
 * (page()).
 */
final class GatewayHttp
{
    /** The most of a gateway's own words a log line keeps. */
    private const SAID_MAX = 200;

    /** The most of a gateway's answer read, bytes: its JSON is a few hundred; past this it is no answer to read. */
    public const ANSWER_MOST = 1024 * 1024;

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
     * @param string $name The gateway as the log names it: "<name> is out of reach"
     * @param array<string, mixed> $options The request's own: `json`, `query`
     * @param array<string, string> $headers Its credentials
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or its answer past ANSWER_MOST (never read: AnswerCap)
     */
    public static function call(ClientInterface $http, string $name, string $method, string $url, array $options = [], array $headers = []): array
    {
        $stopped = false;
        $tooLarge = sprintf('%s answered more than %d KiB; the answer was not read', $name, intdiv(self::ANSWER_MOST, 1024));
        try {
            $response = $http->request($method, $url, [
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => $headers + ['Accept' => 'application/json'],
            ] + $options + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException $e) {
            throw new GatewayUnavailableException($stopped ? $tooLarge : "{$name} is out of reach: {$e->getMessage()}", $e);
        }
        if (AnswerCap::past($response, self::ANSWER_MOST)) {
            throw new GatewayUnavailableException($tooLarge);
        }
        $answer = json_decode((string) $response->getBody(), true);

        return [$response->getStatusCode(), is_array($answer) && !array_is_list($answer) ? $answer : []];
    }
}
