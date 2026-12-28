<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\XPanel;

use App\Modules\Providers\Drivers\XPanel\XPanelClient;
use App\Modules\Providers\Drivers\XPanel\XPanelProvider;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * X-Panel's API as its ApiController answers it, over users kept in memory: the password the shop makes is random, so
 * only a panel that keeps what it was sent can answer it back. Each action does what the controller of that name does to
 * the row, in its order and with its slips — an edit that empties what it is not sent, a silent delete, an error for a
 * user that is not there —, and minute() what its cron does (FixerController). It keeps the server's Linux accounts too,
 * which its commands change without a look at how they went: an account that was there has its password set, one whose
 * customer is back in is not deleted, and a session through Dropbear ends for no command. A failure can be put in the way of a
 * request (fail()), or of its answer alone (lose()). It is a Guzzle handler.
 */
final class FakeXPanel
{
    public const TOKEN = '1767000000ABCDEFGH1234567';
    public const HOST = 'xp.example';

    /** @var list<array<string, mixed>> Rows of the panel's `users`, the traffic's total beside. */
    public array $users = [];

    /** @var list<array{request: RequestInterface, response: Response|\Throwable}> */
    public array $history = [];

    /** @var list<array{username: string, connection: string, ip: string, pid: string}> */
    public array $online = [];

    /** @var array{port_direct: ?string, port_tls: ?string, port_dropbear: ?string, message: string}|null Null: a panel older than the ports. */
    public ?array $ports = ['port_direct' => '22', 'port_tls' => '444', 'port_dropbear' => '2083', 'message' => 'success'];

    /** The panel's calendar: Tehran's in Persian, else UTC's. */
    public string $zone = 'Asia/Tehran';

    /** @var array<string, string> The server's Linux accounts and their passwords, the owner's own among them. */
    public array $accounts = ['root' => 'the owner\'s', 'deploy' => 'the owner\'s'];

    /** @var array<string, true> Accounts with a session open through sshd. */
    public array $sessions = [];

    /** @var array<string, true> Accounts with a session open through Dropbear. */
    public array $dropbear = [];

    /** @var array<string, array{password: string, times: int}> Customers whose app signs in again at once, so many times more, with the password it has. */
    public array $eager = [];

    /** @var array<int, \Closure(): void> By the number of the request, from 0. */
    private array $meanwhile = [];

    /** @var array<int, Response|\Throwable> By the number of the request, from 0. */
    private array $failures = [];

    /** @var array<int, \Throwable> */
    private array $lost = [];

    public function __construct(public readonly LoggerInterface $logger = new NullLogger()) {}

    public function provider(string $host = self::HOST): XPanelProvider
    {
        return new XPanelProvider($this->client(), $host, $this->logger);
    }

    public function client(?string $token = self::TOKEN): XPanelClient
    {
        $http = new PanelHttp(new Client(['handler' => HandlerStack::create($this)]), new NullLogger());

        return new XPanelClient($http, new PanelConnection('https://' . self::HOST . ':8082', secrets: array_filter([(string) $token])), new PanelCredentials(AuthMode::Token, token: $token));
    }

    /**
     * A user as the panel keeps one: active, endless, two connections, 1 GB.
     *
     * @param array<string, mixed> $row
     */
    public function has(array $row = [], string $total = '0'): self
    {
        $row += [
            'username' => 'amir_1',
            'password' => 'OLDPASS234567',
            'email' => null,
            'mobile' => null,
            'multiuser' => '2',
            'start_date' => '2026-12-01',
            'end_date' => null,
            'date_one_connect' => null,
            'customer_user' => 'API',
            'status' => 'active',
            'traffic' => '1024',
            'referral' => '',
            'desc' => null,
        ];
        $this->users[] = ['id' => count($this->users) + 1] + $row + ['total' => $total];
        if ($row['status'] === 'active') {
            $this->accounts[(string) $row['username']] = (string) $row['password'];
        }

        return $this;
    }

    /** The `$nth` request from now on (0: the next) fails so, the panel never having it. */
    public function fail(Response|\Throwable $failure, int $nth = 0): self
    {
        $this->failures[count($this->history) + $nth] = $failure;

        return $this;
    }

    /** The `$nth` request from now on is done, its answer lost. */
    public function lose(\Throwable $failure, int $nth = 0): self
    {
        $this->lost[count($this->history) + $nth] = $failure;

        return $this;
    }

    /** `$happens` just before the panel does the `$nth` request from now on: its cron, or a customer, in between two calls. */
    public function meanwhile(int $nth, \Closure $happens): self
    {
        $this->meanwhile[count($this->history) + $nth] = $happens;

        return $this;
    }

    /** `adduser`, refused by Linux for a name that is there, then `passwd`: neither looked at. */
    private function account(string $name, string $password): void
    {
        $this->accounts[$name] = $password;
    }

    /** `killall` and `pkill` by the user, then `userdel -r`; whether the account is gone. */
    private function takeOff(string $name): bool
    {
        $this->kill($name);
        if (isset($this->sessions[$name])) {
            return false;
        }
        unset($this->accounts[$name]);

        return true;
    }

    /** `killall` and `pkill` by the user: Dropbear's processes are root's. An eager customer is back at once. */
    private function kill(string $name): void
    {
        unset($this->sessions[$name]);
        $eager = $this->eager[$name] ?? null;
        if ($eager !== null && $eager['times'] > 0 && ($this->accounts[$name] ?? null) === $eager['password']) {
            $this->eager[$name]['times']--;
            $this->sessions[$name] = true;
        }
    }

    /** @return list<string> Each request, "METHOD /path", the token named. */
    public function calls(): array
    {
        return array_map(static fn(array $entry): string => $entry['request']->getMethod() . ' ' . str_replace(self::TOKEN, '{token}', $entry['request']->getUri()->getPath()), $this->history);
    }

    /** @return array<string, string> The form of the `$i`th request, without the token. */
    public function form(int $i): array
    {
        return array_diff_key(self::fields($this->history[$i]['request']), ['token' => 1]);
    }

    /** @return array<string, mixed> The row of the user by that name. */
    public function row(string $name = 'amir_1'): array
    {
        return $this->users[$this->index($name) ?? throw new \LogicException("The panel has no {$name}.")];
    }

    /** The customer connects, seen by the panel's multiuser(): a waiting user's clock starts. */
    public function connects(string $name = 'amir_1'): void
    {
        $i = $this->index($name) ?? throw new \LogicException("The panel has no {$name}.");
        if (($this->users[$i]['start_date'] ?? '') === '') {
            $days = (int) $this->users[$i]['date_one_connect'];
            $this->users[$i] = ['start_date' => $this->today(), 'end_date' => $this->today($days)] + $this->users[$i];
        }
    }

    /** The panel's cronexp(), run each minute: active users whose end came or whose traffic is over are stopped. */
    public function minute(): void
    {
        foreach ($this->users as $i => $user) {
            if ($user['status'] !== 'active') {
                continue;
            }
            if (($user['end_date'] ?? '') !== '' && $user['end_date'] <= $this->today()) {
                $this->takeOff((string) $user['username']) && $this->users[$i]['status'] = 'expired';
            } elseif ((float) $user['traffic'] > 0 && (float) $user['traffic'] < (float) $user['total']) {
                $this->takeOff((string) $user['username']) && $this->users[$i]['status'] = 'traffic';
            }
        }
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $i = count($this->history);
        $happens = $this->meanwhile[$i] ?? null;
        if ($happens !== null) {
            unset($this->meanwhile[$i]);
            $happens();
        }
        $response = $this->failures[$i] ?? $this->answer($request);
        $response = $this->lost[$i] ?? $response;
        unset($this->failures[$i], $this->lost[$i]);
        $this->history[] = ['request' => $request, 'response' => $response];

        return $response instanceof \Throwable ? new RejectedPromise($response) : new FulfilledPromise($response);
    }

    private function answer(RequestInterface $request): Response
    {
        $path = trim($request->getUri()->getPath(), '/');
        $fields = self::fields($request);
        $parts = explode('/', $path);
        $token = $request->getMethod() === 'GET' ? ($parts[1] ?? '') : ($fields['token'] ?? '');
        if ($token !== self::TOKEN) {
            return self::refusal();
        }
        if ($request->getMethod() === 'GET') {
            return match ($parts[2] ?? '') {
                'listuser' => self::json(array_reverse(array_map(self::shown(...), $this->users))),
                'user' => $this->detail(rawurldecode($parts[3] ?? '')),
                'online' => self::json($this->online),
                'kill' => $this->killed(rawurldecode($parts[4] ?? '')),
                default => self::json(['message' => "The route {$path} could not be found."], 404),
            };
        }

        return $this->act($parts[1] ?? '', $fields);
    }

    /** kill(): the same answer whatever it ended. */
    private function killed(string $name): Response
    {
        $this->kill($name);

        return self::said('User Killed');
    }

    /** @param array<string, string> $f */
    private function act(string $action, array $f): Response
    {
        $name = $f['username'] ?? '';
        $i = $this->index($name);
        // validate(): date_format:Y-m-d|after:today.
        if (isset($f['expdate']) && $f['expdate'] <= $this->today()) {
            return self::json(['message' => 'The expdate field must be a date after today.', 'errors' => ['expdate' => ['The expdate field must be a date after today.']]], 422);
        }
        if ($action === 'adduser') {
            if ($i !== null) {
                return self::said('User Exist');
            }
            $waits = ($f['connection_start'] ?? '') !== '';
            $this->has([
                'username' => $name,
                'password' => $f['password'],
                'email' => $f['email'] ?? null,
                'mobile' => $f['mobile'] ?? null,
                'multiuser' => $f['multiuser'],
                'start_date' => $waits ? '' : $this->today(),
                'end_date' => $f['expdate'] ?? null,
                'date_one_connect' => $f['connection_start'] ?? null,
                'traffic' => self::quota($f),
                'desc' => $f['desc'] ?? null,
            ]);

            return self::said('User Created');
        }
        if ($i === null) {
            // Only edit() and retraffic_user() look before they read the row.
            return in_array($action, ['edituser', 'retraffic'], true) ? self::said('Not Exist User') : self::json(['message' => 'Server Error'], 500);
        }

        switch ($action) {
            case 'edituser':
                $changed = $this->users[$i]['password'] !== $f['password'];
                $this->users[$i] = [
                    'password' => $f['password'],
                    'email' => $f['email'] ?? null,
                    'mobile' => $f['mobile'] ?? null,
                    'multiuser' => $f['multiuser'],
                    'traffic' => self::quota($f),
                    'end_date' => $f['expdate'] ?? null,
                    'status' => $f['activate'],
                    'desc' => $f['desc'] ?? null,
                ] + $this->users[$i];
                if ($f['activate'] === 'active') {
                    $this->account($name, $f['password']);
                } else {
                    $this->takeOff($name);
                    // passwd of an account that is gone fails, and is not looked at.
                    if ($changed && isset($this->accounts[$name])) {
                        $this->account($name, $f['password']);
                    }
                }

                return self::said('User Updated');
            case 'delete':
                $active = $this->users[$i]['status'] === 'active';
                $active && $this->takeOff($name);
                array_splice($this->users, $i, 1);

                return $active ? self::said('User Deleted') : new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], '');
            case 'active':
                $this->users[$i]['status'] = 'active';
                $this->account($name, (string) $this->users[$i]['password']);

                return self::said('User Activated');
            case 'deactive':
                $this->users[$i]['status'] = 'deactive';
                $this->takeOff($name);

                return self::said('User Deactivated');
            case 'retraffic':
                $this->users[$i]['total'] = '0';

                return self::said('User Reset Traffic');
            case 'renewal':
                $this->users[$i] = ['status' => 'active', 'end_date' => $this->today((int) $f['day_date'])] + $this->users[$i];
                $this->account($name, (string) $this->users[$i]['password']);
                if ($f['re_date'] === 'yes') {
                    $this->users[$i]['start_date'] = $this->today();
                }
                if ($f['re_traffic'] === 'yes') {
                    $this->users[$i]['total'] = '0';
                }

                return self::said('User Renewal');
            default:
                return self::json(['message' => "The route api/{$action} could not be found."], 404);
        }
    }

    /** show_detail(): every row by the name, whatever its case, then the ports. */
    private function detail(string $name): Response
    {
        $rows = array_values(array_filter($this->users, static fn(array $user): bool => strcasecmp((string) $user['username'], $name) === 0));
        if ($rows === []) {
            return self::said('Not Exist User');
        }

        return self::json([...array_map(self::shown(...), $rows), ...($this->ports !== null ? [$this->ports] : [])]);
    }

    /**
     * A row as Laravel writes it, its traffic's rows in it.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function shown(array $user): array
    {
        $total = (string) $user['total'];
        unset($user['total']);
        $times = ['created_at' => '2026-12-01T10:00:00.000000Z', 'updated_at' => '2026-12-01T10:00:00.000000Z'];

        return $user + $times + ['traffics' => [['id' => $user['id'], 'username' => $user['username'], 'download' => $total, 'upload' => '0', 'total' => $total] + $times]];
    }

    /** @param array<string, string> $f */
    private static function quota(array $f): string
    {
        return $f['type_traffic'] === 'gb' ? (string) ((float) $f['traffic'] * 1024) : $f['traffic'];
    }

    private function today(int $days = 0): string
    {
        return Carbon::now()->setTimezone($this->zone)->addDays($days)->format('Y-m-d');
    }

    private function index(string $name): ?int
    {
        foreach ($this->users as $i => $user) {
            if (strcasecmp((string) $user['username'], $name) === 0) {
                return $i;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function fields(RequestInterface $request): array
    {
        parse_str((string) $request->getBody(), $fields);

        return array_map(static fn(array|string $value): string => is_string($value) ? $value : throw new \LogicException('The panel takes no lists.'), array_combine(array_map(strval(...), array_keys($fields)), $fields));
    }

    /** checktoken()'s page, which it ends the call with: a 200. */
    public static function refusal(): Response
    {
        return new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], "<!DOCTYPE html>\n<html lang=\"en\"><head><title>Limit Access</title></head><body><div>403</div><div>Limit Access</div></body></html>");
    }

    private static function said(string $message): Response
    {
        return self::json(['message' => $message]);
    }

    public static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
