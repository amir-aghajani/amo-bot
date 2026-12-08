<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Trial;

use App\Modules\Providers\Drivers\Custom\CustomClient;
use App\Modules\Providers\Drivers\Custom\Exchange;
use App\Modules\Providers\Drivers\Custom\UserReading;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Services\ProviderErrorPresenter;

/**
 * The steps of a test run, or the one request tried (CustomPanelStep): each step's last request and answer as the client
 * watched them (secrets masked), what it read (a user's password masked: user()), and why it failed — a panel's failure
 * worded for the owner, or a check of the run's own (StepFailed, with what it read all the same).
 */
final class Steps
{
    /** The request the step running made last; null while it has made none. */
    private ?Exchange $last = null;

    /** @var list<array{step: string, ok: bool, skipped: bool, request: array<string, mixed>|null, status: int|null, answer: string|null, cut: bool, read: array<string, mixed>|null, problem: string|null}> */
    private array $steps = [];

    private bool $failed = false;

    /** Watch every request `$client` makes, for the step running. */
    public function watch(CustomClient $client): void
    {
        $client->record(function (Exchange $exchange): void {
            $this->last = $exchange;
        });
    }

    /**
     * Run step `$step`: `$do` answers what it read (null: nothing to show), or throws why it failed. Whether it passed.
     *
     * @param \Closure(): (array<string, mixed>|null) $do
     */
    public function run(string $step, \Closure $do, string $after = ''): bool
    {
        $this->last = null;
        $read = null;
        $problem = null;
        try {
            $read = $do();
        } catch (ProviderException $e) {
            ['message' => $message, 'detail' => $detail] = ProviderErrorPresenter::explain($e);
            $problem = ProviderErrorPresenter::join($message, $detail);
        } catch (StepFailed $e) {
            $problem = $e->getMessage();
            $read = $e->read;
        }
        if ($problem !== null) {
            $this->failed = true;
            $problem = trim("{$problem} {$after}");
        }
        $shown = $this->last?->toArray() ?? ['request' => null, 'status' => null, 'answer' => null, 'cut' => false];
        $this->steps[] = ['step' => $step, 'ok' => $problem === null] + $shown + ['skipped' => false, 'read' => $read === [] ? null : $read, 'problem' => $problem];

        return $problem === null;
    }

    /** A step that did not run: the recipe has no such request, or one before it failed. */
    public function skip(string $step): void
    {
        $this->steps[] = ['step' => $step, 'ok' => false, 'skipped' => true, 'request' => null, 'status' => null, 'answer' => null, 'cut' => false, 'read' => null, 'problem' => null];
    }

    /** Whether a step failed. */
    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * A user's `read` as a step shows it: its username and password, where the recipe gives them, as `credentials` —
     * the password masked.
     *
     * @return array<string, mixed>
     */
    public static function user(UserReading $user): array
    {
        $read = array_diff_key($user->read, ['username' => true, 'password' => true]);
        $credentials = $user->client->credentials;

        return $credentials === null ? $read : $read + ['credentials' => [
            'username' => $credentials->username,
            'password' => $credentials->password === null ? null : Exchange::MASK,
        ]];
    }

    /**
     * A package of a package panel's catalogue as a step shows it: its key and terms, as the API's inbound `package`
     * names them.
     *
     * @return array{key: string, title: string, total_bytes: int, days: int, ip_limit: int, price: string|null}
     */
    public static function package(InboundInfo $inbound): array
    {
        $terms = $inbound->package;

        return [
            'key' => $inbound->key,
            'title' => $terms->title ?? $inbound->remark,
            'total_bytes' => $terms->totalBytes ?? 0,
            'days' => $terms->days ?? 0,
            'ip_limit' => $terms->ipLimit ?? 0,
            'price' => $terms?->price,
        ];
    }

    /**
     * Every step, in order, in the API's shape.
     *
     * @return list<array{step: string, ok: bool, skipped: bool, request: array<string, mixed>|null, status: int|null, answer: string|null, cut: bool, read: array<string, mixed>|null, problem: string|null}>
     */
    public function all(): array
    {
        return array_map(static fn(array $step): array => [
            'step' => $step['step'],
            'ok' => $step['ok'],
            'skipped' => $step['skipped'],
            'request' => $step['request'],
            'status' => $step['status'],
            'answer' => $step['answer'],
            'cut' => $step['cut'],
            'read' => $step['read'],
            'problem' => $step['problem'],
        ], $this->steps);
    }
}
