<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;

/**
 * A small panel with a Marzban-like API, as tests/Fixtures/custom-panel-marzban.json describes it — a stand-in for the
 * panel an owner describes to «پنل سفارشی»: users kept as they are made, read (one it has not: a 404 whose `detail`
 * says "User not found"), changed, switched, reset, revoked, listed (`offset` and `limit` kept, the total said) and
 * deleted, behind a sign-in by password (`POST /api/admin/token`, a bearer token). A test may break it (`$ignores`: a
 * field an update does not keep; `$refuses`: a method and path prefix it answers with a 500; `$pages`: one a web server
 * in front answers with its own HTML 404 page; `$breaks`: one whose handling throws, as a bug would; `$takes`: seconds
 * each answer takes on the app's clock — past the request's timeout, it times out then as cURL does) to see a run fail.
 * It is a Guzzle handler: TestCase::outgoingFake() makes it the transport of the container's outgoing client.
 */
final class FakeCustomPanel
{
    public const TOKEN = 'jwt-of-the-fake-panel';
    public const USERNAME = 'admin';
    public const PASSWORD = 'Secret-Pass1';

    /** What a web server in front answers for a route it does not know: nginx's own page. */
    public const PAGE = "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n</body>\r\n</html>\r\n";

    /** @var array<string, array<string, mixed>> By name */
    public array $users = [];

    /** @var list<string> Requests made, as "METHOD /path" */
    public array $calls = [];

    /** @var list<string> Fields of an update it does not keep ("status") */
    public array $ignores = [];

    /** A request it answers with a 500: "METHOD /path-prefix"; null for none. */
    public ?string $refuses = null;

    /** A request a web server in front answers with its HTML 404 page (PAGE): "METHOD /path-prefix"; null for none. */
    public ?string $pages = null;

    /** A request whose handling throws a RuntimeException, as a bug would: "METHOD /path-prefix"; null for none. */
    public ?string $breaks = null;

    /** Seconds each answer takes, on the app's clock (Carbon's test now, moved on): 0 for none. */
    public int $takes = 0;

    /** @var (\Closure(RequestInterface): void)|null Called with each request as it comes, before it is answered */
    public ?\Closure $watch = null;

    /** @var list<float|null> Each request's timeout, as it was sent */
    public array $timeouts = [];

    private int $ids = 0;

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $this->calls[] = "{$method} {$path}";
        $timeout = isset($options['timeout']) && is_numeric($options['timeout']) ? (float) $options['timeout'] : null;
        $this->timeouts[] = $timeout;
        if ($this->watch !== null) {
            ($this->watch)($request);
        }
        if ($this->breaks !== null && str_starts_with("{$method} {$path}", $this->breaks)) {
            throw new \RuntimeException('The fake panel broke on ' . $path);
        }
        if ($this->takes > 0 && $timeout !== null && $timeout > 0 && $this->takes > $timeout) {
            // Past the request's timeout: cURL gives up then (and this panel takes nothing of the request).
            Carbon::setTestNow(Carbon::now()->addMilliseconds((int) round($timeout * 1000)));

            return new RejectedPromise(new NetworkTimeoutException(sprintf('cURL error 28: Operation timed out after %d milliseconds with 0 bytes received', (int) round($timeout * 1000)), $request));
        }
        if ($this->takes > 0) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->takes));
        }

        return new FulfilledPromise($this->answer($request, $method, $path));
    }

    private function answer(RequestInterface $request, string $method, string $path): Response
    {
        if ($this->pages !== null && str_starts_with("{$method} {$path}", $this->pages)) {
            return new Response(404, ['Content-Type' => 'text/html'], self::PAGE);
        }
        if ($this->refuses !== null && str_starts_with("{$method} {$path}", $this->refuses)) {
            return self::json(500, ['detail' => 'Internal Server Error']);
        }
        if ($method === 'POST' && $path === '/api/admin/token') {
            parse_str((string) $request->getBody(), $form);

            return ($form['username'] ?? null) === self::USERNAME && ($form['password'] ?? null) === self::PASSWORD
                ? self::json(200, ['access_token' => self::TOKEN, 'token_type' => 'bearer'])
                : self::json(401, ['detail' => 'Incorrect username or password']);
        }
        if ($request->getHeaderLine('Authorization') !== 'Bearer ' . self::TOKEN) {
            return self::json(401, ['detail' => 'Could not validate credentials']);
        }
        $body = json_decode((string) $request->getBody(), true);
        $body = is_array($body) ? $body : [];

        if ($method === 'POST' && $path === '/api/user') {
            $name = (string) ($body['username'] ?? '');
            if (isset($this->users[$name])) {
                return self::json(409, ['detail' => 'User already exists']);
            }
            $this->users[$name] = ['id' => ++$this->ids, 'username' => $name, 'used_traffic' => 0, 'subscription_url' => '/sub/' . bin2hex(random_bytes(8)), 'links' => ['vless://' . bin2hex(random_bytes(4)) . '@fake.example:443#' . $name], 'online_at' => null] + self::terms($body);

            return self::json(200, $this->users[$name]);
        }
        if ($method === 'GET' && $path === '/api/users') {
            parse_str($request->getUri()->getQuery(), $query);
            $offset = is_numeric($query['offset'] ?? null) ? (int) $query['offset'] : 0;
            $limit = is_numeric($query['limit'] ?? null) ? (int) $query['limit'] : null;

            return self::json(200, ['users' => array_slice(array_values($this->users), $offset, $limit), 'total' => count($this->users)]);
        }
        if (preg_match('#^/api/user/([^/]+)(/reset|/revoke_sub)?$#', $path, $match) !== 1) {
            return self::json(404, ['detail' => 'Not Found']);
        }
        $name = rawurldecode($match[1]);
        if (!isset($this->users[$name])) {
            return self::json(404, ['detail' => 'User not found']);
        }

        return match (true) {
            $method === 'GET' && ($match[2] ?? '') === '' => self::json(200, $this->users[$name]),
            $method === 'PUT' && ($match[2] ?? '') === '' => self::json(200, $this->users[$name] = self::terms(array_diff_key($body, array_flip($this->ignores))) + $this->users[$name]),
            $method === 'DELETE' && ($match[2] ?? '') === '' => self::deleted($this->users, $name),
            $method === 'POST' && $match[2] === '/reset' => self::json(200, $this->users[$name] = ['used_traffic' => 0] + $this->users[$name]),
            $method === 'POST' && $match[2] === '/revoke_sub' => self::json(200, $this->users[$name] = ['subscription_url' => '/sub/' . bin2hex(random_bytes(8))] + $this->users[$name]),
            default => self::json(405, ['detail' => 'Method Not Allowed']),
        };
    }

    /**
     * What a write sets of a user's terms, as Marzban keeps them (and a device limit, as other panels do).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function terms(array $body): array
    {
        return array_intersect_key($body, array_flip(['expire', 'data_limit', 'status', 'on_hold_expire_duration', 'note', 'ip_limit']));
    }

    /** @param array<string, array<string, mixed>> $users */
    private static function deleted(array &$users, string $name): Response
    {
        unset($users[$name]);

        return self::json(200, ['detail' => 'User successfully deleted']);
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
