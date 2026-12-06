<?php

declare(strict_types=1);

namespace App\Core\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * The most of an outgoing call's answer the app reads, as every capped client holds it: cURL stops an answer as soon as
 * the size it announces, or what came of it so far, passes the cap (options()); a transport that cannot stop it has it
 * refused once it came, before anything reads it (past()).
 */
final class AnswerCap
{
    /**
     * The request options that stop cURL past `$most` bytes; `$stopped` turns true when they did — the transport's failure
     * that follows is the cap's, not the host's.
     *
     * @param-out bool $stopped
     * @return array{progress: \Closure(int, int): bool}
     */
    public static function options(int $most, ?bool &$stopped): array
    {
        $stopped = false;

        return ['progress' => static function (int $expected, int $received) use ($most, &$stopped): bool {
            return $stopped = max($expected, $received) > $most;
        }];
    }

    /** Whether an answer that came is past `$most` bytes: by its Content-Length, or by what it holds. */
    public static function past(ResponseInterface $response, int $most): bool
    {
        $length = $response->getHeaderLine('Content-Length');

        return (ctype_digit($length) && (int) $length > $most) || ($response->getBody()->getSize() ?? 0) > $most;
    }
}
