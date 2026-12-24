<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * The ways one call to a panel fails, whatever the panel, each with whether a write that met it may have been done all
 * the same (ProviderException::mayHaveBeenDone()): what every operation of every connector is held to. The panel's own
 * answers carry their words under each key a panel uses.
 */
final class PanelFailures
{
    public const TIMEOUT = 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received';

    private const WORDS = ['message' => 'No.', 'msg' => 'No.', 'detail' => 'No.'];

    /** cURL's errors once a connection was made, whose failure is no ConnectException of Guzzle's. */
    private const CONNECTED = [16, 18, 52, 55, 56, 92, 95];

    /** @return array<string, array{NetworkException|Response, bool}> The failure, and whether a write may have been done */
    public static function all(): array
    {
        return [
            'timed out once sent' => [self::curl(self::TIMEOUT), true],
            'cut off once sent' => [self::curl('cURL error 56: Recv failure: Connection reset by peer'), true],
            'a proxy that gave up waiting' => [new Response(504, ['Content-Type' => 'text/html'], '<html><body><h1>504 Gateway Time-out</h1></body></html>'), true],
            'the panel\'s own error' => [self::json(500), true],
            'no address for its name' => [self::curl('cURL error 6: Could not resolve host: panel.example'), false],
            'no connection made' => [self::curl('cURL error 7: Failed to connect to panel.example port 443: Connection refused'), false],
            'the panel\'s refusal' => [self::json(400), false],
            'another site\'s page' => [new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Welcome</h1></body></html>'), false],
        ];
    }

    /** The failure as the next answer of `$panel`. */
    public static function queue(FakePanel $panel, NetworkException|Response $failure): void
    {
        $failure instanceof Response ? $panel->raw($failure) : $panel->refuse($failure);
    }

    /**
     * cURL's `$message` ("cURL error 28: …") as Guzzle throws it when no answer came: a ConnectException for a connection
     * never made alone (its CurlFactory::createRejection()).
     */
    public static function curl(string $message): NetworkException
    {
        $code = preg_match('/^cURL error (\d+): /', $message, $match) === 1 ? (int) $match[1] : throw new \LogicException("No error of cURL's: {$message}");
        $request = new Request('GET', 'https://panel.example/');

        return match (true) {
            $code === 28 => preg_match('/: (Connection|Resolving) timed out/', $message) === 1 ? new ConnectTimeoutException($message, $request) : new NetworkTimeoutException($message, $request),
            in_array($code, self::CONNECTED, true) => new NetworkException($message, $request),
            default => new ConnectException($message, $request),
        };
    }

    private static function json(int $status): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['statusCode' => $status] + self::WORDS));
    }
}
