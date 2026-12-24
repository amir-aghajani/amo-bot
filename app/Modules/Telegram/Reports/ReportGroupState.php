<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Modules\Telegram\Models\ReportChat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The current bot's report group state (`report_chats`, a row per bot): the connected group, its problem, until when
 * sending pauses, the one-time connect code and the last refused attempt (which spent the code). Every read asks the
 * table — the panel, the poller and the cron change it concurrently — and every change that depends on the current value
 * is one conditional UPDATE.
 */
final class ReportGroupState
{
    /** How long a connect link works. */
    public const CODE_MINUTES = 60;

    /** The connected group's chat id (-100…), or null when none is connected. */
    public function chatId(): ?int
    {
        return $this->row()?->chat_id;
    }

    public function title(): ?string
    {
        return $this->row()?->title;
    }

    public function connectedAt(): ?Carbon
    {
        return $this->row()?->connected_at;
    }

    /** What keeps reports from reaching the group (the bot was removed, lost its rights…); null when nothing does. */
    public function problem(): ?GroupProblem
    {
        return $this->row()?->problem;
    }

    /** Until when sending waits — a flood limit, an unreachable Telegram, a problem with the group; null once it is over. */
    public function pausedUntil(): ?Carbon
    {
        $until = $this->row()?->paused_until;

        return $until !== null && $until->isFuture() ? $until : null;
    }

    /** The connected group's chat id while reports may go to it now; null while none is connected or sending waits. */
    public function sendingTo(): ?int
    {
        $row = $this->row();
        $paused = $row?->paused_until !== null && $row->paused_until->isFuture();

        return $paused ? null : $row?->chat_id;
    }

    /** A group was connected: it is the report group from now on, with nothing wrong, no wait and no code outstanding. */
    public function connected(int $chatId, string $title): void
    {
        if (!ReportChat::query()->exists()) {
            // Of two processes making the bot's row at once, one makes it and the other finds it.
            ReportChat::query()->createOrFirst();
        }

        ReportChat::query()->update([
            'chat_id' => $chatId,
            'title' => $title,
            'connected_at' => now(),
            'problem' => null,
            'paused_until' => null,
            'code' => null,
            'code_expires_at' => null,
            'attempt_title' => null,
            'attempt_problem' => null,
            'attempted_at' => null,
        ]);
    }

    /** No report group any more, nor a code to connect one (the topic switches are settings, and stay). */
    public function forget(): void
    {
        ReportChat::query()->delete();
    }

    /** The connected group's new title. */
    public function retitle(string $title): void
    {
        ReportChat::query()->update(['title' => $title]);
    }

    /** Set what is wrong with the group (null: nothing), written only when it changes so a busy sender does not rewrite the row. */
    public function setProblem(?GroupProblem $problem): void
    {
        $changed = $problem === null
            ? ReportChat::query()->whereNotNull('problem')
            : ReportChat::query()->where(static fn(Builder $q) => $q->whereNull('problem')->orWhere('problem', '!=', $problem->value));

        $changed->update(['problem' => $problem?->value]);
    }

    /** A report got through: a problem that would have stopped it is over (GroupProblem::overOnceSent()). */
    public function reached(): void
    {
        ReportChat::query()->whereIn('problem', array_column(GroupProblem::overOnceSent(), 'value'))->update(['problem' => null]);
    }

    /** Hold sending for this long; a longer hold already in place stands. */
    public function pause(int $seconds): void
    {
        $until = now()->addSeconds(max(1, $seconds));

        ReportChat::query()
            ->where(static fn(Builder $q) => $q->whereNull('paused_until')->orWhere('paused_until', '<', $until))
            ->update(['paused_until' => $until]);
    }

    /** End any pause: sending may go on. */
    public function resume(): void
    {
        ReportChat::query()->whereNotNull('paused_until')->update(['paused_until' => null]);
    }

    /**
     * A new random connect code, replacing any other, good for CODE_MINUTES and kept encrypted; an earlier attempt's
     * refusal goes with the old code.
     *
     * @return array{code: string, expires_at: Carbon}
     */
    public function issueCode(): array
    {
        $code = bin2hex(random_bytes(16));
        $expiresAt = now()->addMinutes(self::CODE_MINUTES);

        ReportChat::query()->updateOrCreate([], ['code' => $code, 'code_expires_at' => $expiresAt, 'attempt_title' => null, 'attempt_problem' => null, 'attempted_at' => null]);

        return ['code' => $code, 'expires_at' => $expiresAt];
    }

    /**
     * The code outstanding, while it still works.
     *
     * @return array{code: string, expires_at: Carbon}|null
     */
    public function code(): ?array
    {
        return self::outstanding($this->row());
    }

    /** Whether `$code` is the code outstanding (read-only: checking a group's fitness does not use it up). */
    public function matches(string $code): bool
    {
        return self::same(self::outstanding($this->row()), $code);
    }

    /**
     * Use the code up with a compare-and-swap on the stored bytes, so of two messages carrying it exactly one connects a
     * group. True for the caller that took it.
     */
    public function claim(string $code): bool
    {
        $row = $this->row();
        if ($row === null || !self::same(self::outstanding($row), $code)) {
            return false;
        }

        return ReportChat::query()
            ->whereKey($row->id)
            ->where('code', $row->getRawOriginal('code'))
            ->update(['code' => null, 'code_expires_at' => null]) === 1;
    }

    /**
     * A group was offered with `$code` but refused: the code is spent — anyone in that group read it in the /start message,
     * and could connect a group of their own with it — and the refusal kept for the screens to say why, until a new code
     * is issued or a group connected. Only while `$code` is still the one outstanding, with a compare-and-swap on the
     * stored bytes: a new code made meanwhile stands, and no refusal of the old one is said beside it.
     */
    public function refused(string $code, string $title, GroupProblem $problem): void
    {
        $row = $this->row();
        if ($row === null || !self::same(self::outstanding($row), $code)) {
            return;
        }

        ReportChat::query()
            ->whereKey($row->id)
            ->where('code', $row->getRawOriginal('code'))
            ->update(['code' => null, 'code_expires_at' => null, 'attempt_title' => $title, 'attempt_problem' => $problem->value, 'attempted_at' => now()]);
    }

    /** @return array{title: string, problem: GroupProblem, at: Carbon}|null The last refused attempt, until a new code or a group connected */
    public function attempt(): ?array
    {
        $row = $this->row();
        if ($row === null || $row->attempt_problem === null || $row->attempted_at === null) {
            return null;
        }

        return ['title' => (string) $row->attempt_title, 'problem' => $row->attempt_problem, 'at' => $row->attempted_at];
    }

    /** The bot's row as the table holds it now; null while nothing is kept. */
    private function row(): ?ReportChat
    {
        return ReportChat::query()->first();
    }

    /** @return array{code: string, expires_at: Carbon}|null */
    private static function outstanding(?ReportChat $row): ?array
    {
        if ($row === null || $row->code === null || $row->code_expires_at === null || !$row->code_expires_at->isFuture()) {
            return null;
        }

        return ['code' => $row->code, 'expires_at' => $row->code_expires_at];
    }

    /** @param array{code: string, expires_at: Carbon}|null $outstanding */
    private static function same(?array $outstanding, string $code): bool
    {
        return $outstanding !== null && $code !== '' && hash_equals($outstanding['code'], $code);
    }
}
