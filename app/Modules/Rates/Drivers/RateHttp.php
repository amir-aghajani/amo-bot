<?php

declare(strict_types=1);

namespace App\Modules\Rates\Drivers;

use App\Core\Http\AnswerCap;
use App\Modules\Rates\Exceptions\RateSourceException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * One GET to a rate source, as every source is asked: a few seconds to connect and a few more for the whole answer (a
 * source that hangs never holds the task up for long), no redirect followed, an answer past ANSWER_MOST never read,
 * and a User-Agent of no one in particular — no shop's name or address goes with it. Back: the status and the JSON.
 */
final class RateHttp
{
    /** The most of a source's answer read: Wallex's whole market list is about 430 KB. */
    public const ANSWER_MOST = 1024 * 1024;

    /** Seconds to connect, and for the whole answer. */
    public const CONNECT_SECONDS = 5.0;
    public const SECONDS = 10.0;

    /** What the request says it is: a generic client, the same for every shop. */
    public const USER_AGENT = 'Mozilla/5.0 (compatible; TraderBot/1.0)';

    /** The most a source's wait is kept to, seconds: an hour. */
    private const WAIT_MOST = 3600;

    /**
     * @param array<string, string> $query
     * @return array{int, mixed, string} The status, the answer's JSON decoded (null for none: a page, nothing), and the
     *                                   Retry-After header
     * @throws RateSourceException out of reach, or an answer past ANSWER_MOST
     */
    public static function get(ClientInterface $http, string $name, string $url, array $query = []): array
    {
        $stopped = false;
        try {
            $response = $http->request('GET', $url, [
                'query' => $query,
                'allow_redirects' => false,
                'http_errors' => false,
                // The cap counts the bytes that came: never an answer unpacked past it.
                'decode_content' => false,
                'connect_timeout' => self::CONNECT_SECONDS,
                'timeout' => self::SECONDS,
                'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'],
            ] + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException $e) {
            throw $stopped ? RateSourceException::tooLarge($name, self::ANSWER_MOST) : RateSourceException::unreachable($name, $e->getMessage(), $e);
        }
        if (AnswerCap::past($response, self::ANSWER_MOST)) {
            throw RateSourceException::tooLarge($name, self::ANSWER_MOST);
        }

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true, 64, JSON_BIGINT_AS_STRING), $response->getHeaderLine('Retry-After')];
    }

    /**
     * Seconds a source asked to wait — a number it said (a whole one, or with a fraction: rounded up) —, held to one
     * second at the least and WAIT_MOST at the most; a minute for anything else (an HTTP date, nothing).
     */
    public static function wait(mixed $seconds): int
    {
        $said = match (true) {
            is_int($seconds) => (float) $seconds,
            is_float($seconds) && is_finite($seconds) => $seconds,
            is_string($seconds) && preg_match('/^[0-9]{1,12}(?:\.[0-9]+)?$/D', trim($seconds)) === 1 => (float) trim($seconds),
            default => 60.0,
        };

        return (int) max(1.0, min((float) self::WAIT_MOST, ceil($said)));
    }
}
