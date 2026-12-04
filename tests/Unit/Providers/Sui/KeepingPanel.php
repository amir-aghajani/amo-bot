<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Sui;

use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\Support\FakePanel;

/**
 * An S-UI with one client (id 7) that keeps what a save sends it as S-UI does — its counters and totals unless both
 * counters come as 0 (then folded into the totals), its own columns; a delete by the bare id — and answers every read with the client as it now is, its list as S-UI's
 * (without config and links, the term's and totals' columns as zeros): a transport for a flow whose calls a queue cannot
 * say ahead (a sale, a renewal, a new link). With `coreDown`, it refuses to close sessions, as S-UI does while sing-box
 * is down.
 */
final class KeepingPanel
{
    /** The columns S-UI's client list leaves out, or answers as zeros. */
    private const SLIM = ['config' => null, 'links' => null, 'delayStart' => false, 'autoReset' => false, 'resetDays' => 0, 'nextReset' => 0, 'totalUp' => 0, 'totalDown' => 0];

    /** @var array<string, mixed>|null The client as the panel has it; null before it is made, and once deleted. */
    public ?array $row = null;

    /** @var list<array{action: string, data: mixed}> */
    public array $saves = [];

    /** @var list<string> Requests made, as "METHOD /path". */
    public array $calls = [];

    /** @var list<array<string, mixed>> The forms of closeSessions. */
    public array $closed = [];

    /** Whether sing-box is down: closeSessions is refused. */
    public bool $coreDown = false;

    /**
     * @param array<string, string> $settings What `settings` answers
     * @param list<array<string, mixed>> $inbounds What `inbounds` answers
     */
    public function __construct(private readonly array $settings, private readonly array $inbounds) {}

    /** Forget the calls and saves so far (the client stays). */
    public function forget(): void
    {
        $this->calls = [];
        $this->saves = [];
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $action = basename($request->getUri()->getPath());
        $this->calls[] = "{$request->getMethod()} {$request->getUri()->getPath()}";
        parse_str($request->getUri()->getQuery(), $query);
        parse_str((string) $request->getBody(), $form);
        if ($action === 'closeSessions') {
            $this->closed[] = $form;
            if ($this->coreDown) {
                return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"closeSessions: core is not running","obj":null}'));
            }
        }
        $obj = match ($action) {
            'settings' => $this->settings,
            'inbounds' => ['inbounds' => $this->inbounds],
            'clients' => ['clients' => $this->row === null ? [] : [isset($query['id']) ? $this->row : self::slim($this->row)]],
            'save' => $this->save((string) ($form['action'] ?? ''), json_decode((string) ($form['data'] ?? ''), true)),
            default => null,
        };

        return new FulfilledPromise(FakePanel::success($obj));
    }

    /** @return array<string, mixed> */
    private function save(string $action, mixed $data): array
    {
        $this->saves[] = ['action' => $action, 'data' => $data];
        if ($action === 'del') {
            if ($this->row !== null && $data === $this->row['id']) {
                $this->row = null;
            }

            return ['clients' => [], 'inbounds' => []];
        }

        $data = (array) $data;
        if ($this->row === null) {
            $this->row = ['id' => 7, 'createdAt' => 1764000000, 'onlineAt' => 0] + $data;

            return ['clients' => [self::slim($this->row)], 'inbounds' => []];
        }

        $kept = $this->row + ['totalUp' => 0, 'totalDown' => 0];
        $reset = ($data['up'] ?? null) === 0 && ($data['down'] ?? null) === 0;
        $this->row = [
            'id' => $kept['id'],
            'up' => $reset ? 0 : $kept['up'],
            'down' => $reset ? 0 : $kept['down'],
            // A reset folds the counters into the totals; any other edit keeps the panel's own.
            'totalUp' => $kept['totalUp'] + ($reset ? $kept['up'] : 0),
            'totalDown' => $kept['totalDown'] + ($reset ? $kept['down'] : 0),
            'createdAt' => $kept['createdAt'],
            'onlineAt' => $kept['onlineAt'],
        ] + $data;

        return ['clients' => [self::slim($this->row)], 'inbounds' => []];
    }

    /**
     * A client as S-UI's list has it.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function slim(array $row): array
    {
        return array_filter(array_replace($row, self::SLIM), static fn(mixed $value): bool => $value !== null);
    }
}
