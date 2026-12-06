<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Http\RequestId;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The outermost middleware: gives the request its id before anything runs and sends it in `X-Request-Id`. The id is
 * always made here, never taken from the request. A web request keeps it to the end of the process (what runs after its
 * answer, and its shutdown, carry it); a request served inside another — the bot's management asking the panels' API
 * in-process — gives back the id it found, and on the command line (bot:poll) none: the lines written after it, and the
 * actor its guard named (Logging\Acting), are not its.
 */
final class RequestIdMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $outer = RequestId::current();
        $id = RequestId::generate();
        RequestId::begin($id);

        try {
            return $handler->handle($request)->withHeader(RequestId::HEADER, $id);
        } finally {
            if ($outer !== null || PHP_SAPI === 'cli') {
                RequestId::restore($outer);
            }
        }
    }
}
