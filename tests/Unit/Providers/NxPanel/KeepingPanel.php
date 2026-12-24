<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\NxPanel;

use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\PanelFailures;

/**
 * An NX-Panel with one user (id 7) that keeps what a PATCH sends it, its link following its subscription id, and answers
 * every read with the user as it now is: a transport for a change of several writes, any of which it may lose — done or
 * not — on the way (`$losses`), and whose reads may go unanswered for a while (`$silent`).
 */
final class KeepingPanel
{
    private const LINK = 'https://sub.example.com/sub/';

    /** @var array<string, mixed> The user as the panel has it. */
    public array $user = [
        'id' => 7,
        'name' => 'amir_1',
        'enable' => true,
        'disabledReason' => '',
        'config' => ['uuid' => 'b1c0e3f4-1234-4abc-8def-0123456789ab', 'password' => 'Tr0jan-Pass-0123456789', 'flow' => 'xtls-rprx-vision'],
        'subId' => 'a1b2c3d4e5f60718',
        'volume' => 30 * 1024 ** 3,
        'ipLimit' => 1,
        'expiry' => 0,
        'duration' => 30 * 86400,
        'activatedAt' => 0,
        'up' => 0,
        'down' => 0,
        'onlineAt' => 0,
    ];

    /**
     * What becomes of the first, second… PATCH (from 1) in place of being done and answered: whether the panel did it, and
     * what comes back.
     *
     * @var array<int, array{bool, NetworkException|Response}>
     */
    public array $losses = [];

    /** How many reads of the user time out, once a PATCH was sent. */
    public int $silent = 0;

    /** @var list<string> The keys each PATCH sent. */
    public array $patches = [];

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        if ($request->getMethod() !== 'PATCH') {
            if ($this->patches !== [] && $this->silent > 0) {
                $this->silent--;

                return new RejectedPromise(PanelFailures::curl(PanelFailures::TIMEOUT));
            }
            $user = $this->answer();

            return new FulfilledPromise(self::json(str_ends_with($request->getUri()->getPath(), '/7') ? $user : ['items' => $this->matches($request) ? [$user] : [], 'total' => (int) $this->matches($request), 'limit' => 1000, 'offset' => 0]));
        }

        $sent = (array) json_decode((string) $request->getBody(), true);
        $this->patches[] = implode(',', array_keys($sent));
        [$done, $instead] = $this->losses[count($this->patches)] ?? [true, null];
        if ($done) {
            $this->user = $sent + $this->user;
        }

        return match (true) {
            $instead === null => new FulfilledPromise(self::json($this->answer())),
            $instead instanceof Response => new FulfilledPromise($instead),
            default => new RejectedPromise($instead),
        };
    }

    public function link(): string
    {
        return self::LINK . $this->user['subId'];
    }

    /** @return array<string, mixed> */
    private function answer(): array
    {
        return ['subUrl' => $this->link()] + $this->user;
    }

    /** Whether a search (`q`) finds the user: by its name or its subscription id. */
    private function matches(RequestInterface $request): bool
    {
        parse_str($request->getUri()->getQuery(), $query);

        return in_array($query['q'] ?? $this->user['name'], [$this->user['name'], $this->user['subId']], true);
    }

    private static function json(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
