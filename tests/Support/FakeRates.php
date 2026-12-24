<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * The rate sources as the app's outgoing client reaches them (a Guzzle handler): Wallex, Nobitex (its Rial and Tether
 * markets apart), Sarfe and a tgju-live-prices-api server at TGJU, each answering its real response captured on
 * 2026-12-11 (tests/Fixtures/rates; tgju's built from its source code), tgju with the items asked alone. A test changes
 * an answer's JSON (edit()), replaces it (answer()) or takes a source out of reach (down()). Every request is kept with
 * how it was sent (calls(), options()).
 */
final class FakeRates
{
    /** Where the owner's tgju server is in the tests. */
    public const TGJU = 'https://prices.example.com';

    private const FIXTURES = __DIR__ . '/../Fixtures/rates/';

    /** @var list<array{request: RequestInterface, options: array<string, mixed>}> */
    private array $history = [];

    /** @var array<string, array<array-key, mixed>> Each source's JSON, by its name here */
    private array $json;

    /** @var array<string, Response> Answers given instead of the JSON */
    private array $answers = [];

    /** @var array<string, true> Sources out of reach */
    private array $down = [];

    public function __construct()
    {
        $this->json = [
            'wallex' => self::fixture('wallex-markets'),
            'nobitex:rls' => self::fixture('nobitex-stats-rls'),
            'nobitex:usdt' => self::fixture('nobitex-stats-usdt'),
            'sarfe' => self::fixture('sarfe-prices'),
            'tgju' => self::fixture('tgju-prices'),
        ];
    }

    /** @return array<array-key, mixed> A fixture's JSON */
    public static function fixture(string $name): array
    {
        $json = json_decode((string) file_get_contents(self::FIXTURES . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($json));

        return $json;
    }

    /**
     * Change what `$source` answers ('wallex', 'nobitex:rls', 'nobitex:usdt', 'sarfe', 'tgju').
     *
     * @param \Closure(array<array-key, mixed>): array<array-key, mixed> $change
     */
    public function edit(string $source, \Closure $change): void
    {
        $this->json[$source] = $change($this->json[$source]);
    }

    /** `$source` answers this instead of its JSON. */
    public function answer(string $source, Response $response): void
    {
        $this->answers[$source] = $response;
    }

    /** `$source` back to its JSON. */
    public function restore(string $source): void
    {
        unset($this->answers[$source], $this->down[$source]);
    }

    /** `$source` out of reach, as an unreachable host is. */
    public function down(string $source): void
    {
        $this->down[$source] = true;
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $this->history[] = ['request' => $request, 'options' => $options];
        $source = self::source($request);
        if ($source === null || isset($this->down[$source])) {
            return new RejectedPromise(new ConnectException("{$request->getUri()} is out of reach in this test.", $request));
        }

        return new FulfilledPromise($this->answers[$source] ?? new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($this->body($source, $request), JSON_UNESCAPED_UNICODE)));
    }

    /** @return list<string> Every request made, as "METHOD address" */
    public function calls(): array
    {
        return array_map(static fn(array $call): string => $call['request']->getMethod() . ' ' . $call['request']->getUri(), $this->history);
    }

    public function request(int $index): RequestInterface
    {
        return $this->history[$index]['request'] ?? throw new \OutOfRangeException("No request #{$index} reached a source.");
    }

    /** @return array<string, mixed> How the n-th request was sent: its options (redirects, time limits, the cap) */
    public function options(int $index): array
    {
        return $this->history[$index]['options'] ?? throw new \OutOfRangeException("No request #{$index} reached a source.");
    }

    /** @return array<array-key, mixed> The source's JSON — tgju's with the items the request asked alone, as it answers */
    private function body(string $source, RequestInterface $request): array
    {
        $json = $this->json[$source];
        if ($source !== 'tgju' || !is_array($json['data'] ?? null)) {
            return $json;
        }
        parse_str($request->getUri()->getQuery(), $query);
        $asked = is_string($query['symbols'] ?? null) ? explode(',', $query['symbols']) : [];
        $json['data'] = array_intersect_key($json['data'], array_flip($asked));

        return $json;
    }

    private static function source(RequestInterface $request): ?string
    {
        $uri = $request->getUri();
        parse_str($uri->getQuery(), $query);

        return match (true) {
            $uri->getHost() === 'api.wallex.ir' && $uri->getPath() === '/v1/markets' => 'wallex',
            $uri->getHost() === 'apiv2.nobitex.ir' && $uri->getPath() === '/market/stats' => 'nobitex:' . (is_string($query['dstCurrency'] ?? null) ? $query['dstCurrency'] : ''),
            $uri->getHost() === 'sarfe.erfjab.com' && $uri->getPath() === '/api/prices' => 'sarfe',
            'https://' . $uri->getHost() === self::TGJU && $uri->getPath() === '/api/prices' => 'tgju',
            default => null,
        };
    }
}
