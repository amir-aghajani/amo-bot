<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Trial;

use App\Modules\Providers\Drivers\Custom\CustomClient;
use App\Modules\Providers\Drivers\Custom\Exchange;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Services\ProviderErrorPresenter;

/**
 * The steps of a test run, or the one request tried (CustomPanelStep): each step's last request and answer as the client
 * watched them (secrets masked), what it read, and why it failed — a panel's failure worded for the owner, or a check
 * of the run's own (StepFailed).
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
