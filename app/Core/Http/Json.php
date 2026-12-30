<?php

declare(strict_types=1);

namespace App\Core\Http;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Writes every JSON body: unescaped Unicode (the payloads are Persian), and one error shape; and tells a JSON request. */
final class Json
{
    /**
     * Invalid UTF-8 becomes U+FFFD rather than failing the answer; anything else that cannot be encoded throws — never
     * an empty body under a 200.
     */
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** The type a request says its body is, lower case and without its parameters; "" for none. */
    public static function mediaType(Request $request): string
    {
        return strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
    }

    /** Whether a media type is JSON's: `application/json`, or one built on it (`application/problem+json`). */
    public static function isJson(string $mediaType): bool
    {
        return $mediaType === 'application/json' || str_ends_with($mediaType, '+json');
    }

    /** `$data` as the answer's JSON body. */
    public static function respond(Response $response, mixed $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, self::FLAGS));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    /**
     * The error shape: {"message", "errors"?: {field: [messages]}, "now"?, "kept"?, "request_id", "debug"?}. `$facts` are
     * those a refusal has for a program to read (DomainRuleException::facts()): `now`, what settings changed by someone else
     * hold (SettingsChangedException), `kept`, whether a transfer's hash was kept; `request_id` is the request's (shown by
     * the panels, carried by its log lines); `debug` comes from ErrorHandler::debug().
     *
     * @param array<string, list<string>> $errors
     * @param array<string, mixed>|null $debug
     * @param array<string, mixed> $facts
     */
    public static function error(Response $response, string $message, int $status, array $errors = [], ?array $debug = null, array $facts = []): Response
    {
        $payload = ['message' => $message];
        if ($errors !== []) {
            $payload['errors'] = $errors;
        }
        $payload += $facts;
        $request = RequestId::current();
        if ($request !== null) {
            $payload['request_id'] = $request;
        }
        if ($debug !== null) {
            $payload['debug'] = $debug;
        }

        return self::respond($response, $payload, $status);
    }
}
