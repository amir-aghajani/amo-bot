<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use Psr\Http\Message\ResponseInterface;

/**
 * One answer of the panel as the recipe reads it: its status, its body as text and — when it is JSON — decoded, and
 * the cookies it sets (a cookie session's sign-in).
 */
final readonly class Answer
{
    /** @param array<string, string> $cookies By name */
    public function __construct(
        public int $status,
        public string $body,
        public mixed $json = null,
        public bool $isJson = false,
        public array $cookies = [],
        /** Where a redirect points. */
        public string $location = '',
    ) {}

    public static function of(ResponseInterface $response): self
    {
        $body = (string) $response->getBody();
        $trimmed = trim($body);
        $isJson = $trimmed !== '' && json_validate($trimmed);
        $cookies = [];
        foreach ($response->getHeader('Set-Cookie') as $line) {
            $pair = explode(';', $line, 2)[0];
            [$name, $value] = array_map(trim(...), explode('=', $pair, 2)) + ['', ''];
            if ($name !== '') {
                $cookies[$name] = $value;
            }
        }

        return new self($response->getStatusCode(), $body, $isJson ? json_decode($trimmed, true) : null, $isJson, $cookies, $response->getHeaderLine('Location'));
    }

    /** A 3xx: the panel sends the request elsewhere, which the shop never follows. */
    public function redirects(): bool
    {
        return $this->status >= 300 && $this->status < 400;
    }

    /** A 2xx. */
    public function succeeded(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** The readable start of a body that is no JSON — a page's text, a plain-text message —, for a failure's detail. */
    public function excerpt(): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($this->body))), 0, 200);
    }
}
