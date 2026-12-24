<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\Json;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The JSON body of a route that takes more than JsonBodyMiddleware::MAX_BYTES (its MOST_ARGUMENT), decoded here — the
 * route's own middleware, so inside its group's: the session, the CSRF header and the sign-in come first, and a request
 * they refuse is never decoded. JsonBodyMiddleware held it to the route's size already. Such a body is a flat form — one
 * object of texts, numbers and booleans (a file's text among them) —, decoded no deeper (DEPTH): anything else is refused
 * before it is built, so megabytes of nested lists never become hundreds of megabytes of arrays. A body something
 * in-process parsed already (a form) is left as it is.
 */
final class LargeJsonBodyMiddleware implements MiddlewareInterface
{
    /** How deep the body is decoded: an object of plain values, nothing inside them. */
    private const DEPTH = 2;

    /** A body that is no flat form. */
    public const NOT_FLAT = 'بدنه این درخواست باید یک شیء ساده JSON باشد: فقط متن، عدد و true یا false، بدون آرایه یا شیء تودرتو.';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getParsedBody() !== null || !Json::isJson(Json::mediaType($request))) {
            return $handler->handle($request);
        }
        $json = (string) $request->getBody();
        $start = ltrim($json);
        if ($start === '') {
            return $handler->handle($request->withParsedBody(null));
        }
        // A list is refused before a byte of it is decoded; an object holding one, at its first bracket.
        $parsed = str_starts_with($start, '{') ? json_decode($json, true, self::DEPTH) : null;
        if (!is_array($parsed)) {
            throw new ValidationException([], self::NOT_FLAT);
        }

        return $handler->handle($request->withParsedBody($parsed));
    }
}
