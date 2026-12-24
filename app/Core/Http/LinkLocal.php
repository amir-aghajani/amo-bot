<?php

declare(strict_types=1);

namespace App\Core\Http;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Link-local addresses (169.254.0.0/16, fe80::/10), which no outgoing call reaches: a cloud host's metadata answers there,
 * its keys among it, and nothing a shop talks to does. An address typed as one is refused by its form (holds()); a name
 * that leads to one is found out as the call connects, and what answered is never read (guard()).
 */
final class LinkLocal
{
    /** The IPv6 prefixes (of 12 bytes) an IPv4 address is written behind: mapped, compatible, and NAT64's. */
    private const CARRIERS = ["\0\0\0\0\0\0\0\0\0\0\xFF\xFF", "\0\0\0\0\0\0\0\0\0\0\0\0", "\0\x64\xFF\x9B\0\0\0\0\0\0\0\0"];

    /** Whether `$host` — a URL's host, or a typed one — is such an address, in any form a resolver reads as one («0xA9FEA9FE»). */
    public static function holds(string $host): bool
    {
        $host = rtrim(trim(rawurldecode($host), '[]'), '.');
        $bytes = filter_var($host, FILTER_VALIDATE_IP) !== false ? inet_pton($host) : self::numbers($host);
        if (!is_string($bytes)) {
            return false;
        }
        if (strlen($bytes) === 16 && in_array(substr($bytes, 0, 12), self::CARRIERS, true)) {
            $bytes = substr($bytes, 12);
        }

        return strlen($bytes) === 4
            ? str_starts_with($bytes, "\xA9\xFE")
            : $bytes[0] === "\xFE" && (ord($bytes[1]) & 0xC0) === 0x80;
    }

    /**
     * A Guzzle middleware for the shop's transports: a call to such an address is not made, and one whose name led there
     * fails with its answer unread (LinkLocalAddressException).
     *
     * @return \Closure(callable(RequestInterface, array<array-key, mixed>): PromiseInterface): (\Closure(RequestInterface, array<array-key, mixed>): PromiseInterface)
     */
    public static function guard(): \Closure
    {
        return static fn(callable $next): \Closure => static function (RequestInterface $request, array $options) use ($next): PromiseInterface {
            if (self::holds($request->getUri()->getHost())) {
                return Create::rejectionFor(new LinkLocalAddressException());
            }
            $reached = '';
            $told = $options['on_stats'] ?? null;
            $options['on_stats'] = static function (TransferStats $stats) use (&$reached, $told): void {
                $reached = $stats->getHandlerStat('primary_ip');
                if (is_callable($told)) {
                    $told($stats);
                }
            };

            return $next($request, $options)->then(static function (ResponseInterface $response) use (&$reached): ResponseInterface {
                return is_string($reached) && self::holds($reached) ? throw new LinkLocalAddressException() : $response;
            });
        };
    }

    /** The IPv4 address a host of one to four numbers is, decimal, octal or hexadecimal, the last filling what is left; null for a name. */
    private static function numbers(string $host): ?string
    {
        $parts = explode('.', $host);
        if (count($parts) > 4) {
            return null;
        }
        $address = 0;
        foreach ($parts as $i => $part) {
            if (preg_match('/^(?:0x[0-9a-f]{0,8}|\d{1,11})\z/i', $part) !== 1) {
                return null;
            }
            $number = (int) match (true) {
                stripos($part, '0x') === 0 => hexdec(substr($part, 2)),
                $part[0] === '0' => octdec($part),
                default => $part,
            };
            $last = $i === count($parts) - 1;
            if ($number >= 256 ** ($last ? 4 - $i : 1)) {
                return null;
            }
            $address += $last ? $number : $number << (8 * (3 - $i));
        }

        return pack('N', $address);
    }
}
