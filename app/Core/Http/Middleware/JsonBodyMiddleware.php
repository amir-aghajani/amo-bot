<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Exceptions\TooLargeException;
use App\Core\Http\Json;
use App\Core\Support\Uploads;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;

/**
 * Reads a JSON body, no further than MAX_BYTES — or what its route says it takes (MOST_ARGUMENT: one whose JSON carries a
 * whole file) —: a larger one (by its Content-Length, or as it is read — a chunked body declares none) is a 413 before it
 * is decoded, signed in or not. The parsed body is an object or a list, else null. A route that takes more has its body
 * held to its size here and decoded only once its group's guards let the request in (LargeJsonBodyMiddleware, the
 * route's own): no one signed out makes the app decode megabytes.
 * Other bodies are not read (a multipart upload is PHP's). A POST past php.ini's post_max_size arrives emptied by PHP
 * and would look like a request that sent nothing, so it is the same 413.
 */
final class JsonBodyMiddleware implements MiddlewareInterface
{
    /** The largest body read: far more than anything the shop takes (a keyboard, a plan with its servers, an update). */
    public const MAX_BYTES = 1_048_576;

    public const TOO_LARGE = 'درخواست بزرگ‌تر از حد مجاز است.';

    /**
     * The route argument a route takes a larger body by — its most bytes, more than MAX_BYTES (less counts for none) —:
     * `POST /servers/custom/detect`, whose JSON carries a panel's API description. Such a route decodes it itself
     * (LargeJsonBodyMiddleware).
     */
    public const MOST_ARGUMENT = 'body_most';

    /** How much of a body is read at a time. */
    private const CHUNK = 65_536;

    public function __construct(private readonly StreamFactoryInterface $streams) {}

    /** @throws TooLargeException 413: a body over MAX_BYTES (or its route's own most), or one PHP took nothing of — past its post_max_size */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $type = Json::mediaType($request);
        $length = $request->getHeaderLine('Content-Length');
        $declared = ctype_digit($length) ? (int) $length : null;
        $most = self::most($request);
        $form = $type === 'multipart/form-data' || $type === 'application/x-www-form-urlencoded';
        $nothingParsed = in_array($request->getParsedBody(), [null, []], true) && $request->getUploadedFiles() === [];
        if ($form && $nothingParsed && self::pastPhpsLimit($request, $declared)) {
            throw new TooLargeException(self::TOO_LARGE);
        }
        if ($type === 'multipart/form-data') {
            return $handler->handle($request);
        }
        if ($declared !== null && $declared > $most) {
            throw new TooLargeException(self::TOO_LARGE);
        }
        if (!Json::isJson($type)) {
            return $handler->handle($request);
        }

        $json = self::read($request, $most);
        if ($json === '' && self::pastPhpsLimit($request, $declared)) {
            throw new TooLargeException(self::TOO_LARGE);
        }
        $request = $request->withBody($this->streams->createStream($json));
        if ($most > self::MAX_BYTES) {
            // Held to its size alone: the route decodes it once its guards let it in.
            return $handler->handle($request->withParsedBody(null));
        }

        $parsed = json_decode($json, true);

        return $handler->handle($request->withParsedBody(is_array($parsed) ? $parsed : null));
    }

    /** Whether PHP emptied the body for its size: a POST whose Content-Length is past post_max_size (0: no limit). */
    private static function pastPhpsLimit(ServerRequestInterface $request, ?int $declared): bool
    {
        $limit = Uploads::bytesOf('post_max_size');

        return $request->getMethod() === 'POST' && $limit > 0 && $declared !== null && $declared > $limit;
    }

    /** The most bytes of a body the request's route takes: MAX_BYTES, or its own MOST_ARGUMENT when that is more. */
    private static function most(ServerRequestInterface $request): int
    {
        $route = $request->getAttribute(RouteContext::ROUTE);
        $most = $route instanceof RouteInterface ? $route->getArgument(self::MOST_ARGUMENT) : null;

        return $most !== null && ctype_digit($most) && (int) $most > self::MAX_BYTES ? (int) $most : self::MAX_BYTES;
    }

    /**
     * The body as sent, read no further than one byte past `$most`.
     *
     * @throws TooLargeException
     */
    private static function read(ServerRequestInterface $request, int $most): string
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $json = '';
        while (!$body->eof() && strlen($json) <= $most) {
            $chunk = $body->read(self::CHUNK);
            if ($chunk === '') {
                break;
            }
            $json .= $chunk;
        }
        if (strlen($json) > $most) {
            throw new TooLargeException(self::TOO_LARGE);
        }

        return $json;
    }
}
