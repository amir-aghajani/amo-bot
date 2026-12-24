<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Session;

use App\Modules\Telegram\Models\TelegramSession;

/**
 * One chat's conversation: the step of a flow it is at (`state`, e.g. "topup.amount", "receipt:12") with that step's
 * scratch, and the chat's own facts, which outlive every flow (data keys starting with "_": whether a reply keyboard is
 * shown, a /start link a gate held back). Handlers change it; the dispatcher saves it after the update.
 */
final class ChatSession
{
    /** Whether a reply keyboard is on the client's screen: Telegram keeps one there until a message takes it away. */
    private const REPLY_KEYBOARD = '_keyboard';

    /**
     * What a /start link carried ("usertest") when a gate held it back, and when it was kept, until the update that gets
     * through takes it.
     */
    private const START_LINK = '_start';

    /** Seconds a held /start link waits: one taken later belongs to a visit long over. */
    private const START_LINK_WAITS = 3600;

    /** The messages the chat is owed (Notifications\OwedMessages): written by that alone, any process at any moment. */
    public const OWED = '_owed';

    private bool $dirty = false;

    public function __construct(private TelegramSession $model) {}

    /** The step the chat is at; null outside any flow. */
    public function state(): ?string
    {
        return $this->model->state;
    }

    /** Whether the chat is at `$prefix` or one of its steps ("agency" holds for "agency.note"). */
    public function inState(string $prefix): bool
    {
        $state = $this->state();

        return $state !== null && ($state === $prefix || str_starts_with($state, $prefix . '.'));
    }

    /**
     * Go to a step with its scratch: the previous step's scratch goes, the chat's own facts stay.
     *
     * @param array<string, mixed> $scratch
     */
    public function enter(string $state, array $scratch = []): void
    {
        $this->model->state = $state;
        $this->model->data = $scratch + $this->facts();
        $this->dirty = true;
    }

    /** A value of the step's scratch, or one of the chat's own facts. */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->model->data[$key] ?? $default;
    }

    /** Keep a value: in the step's scratch, or as a chat's fact when `$key` starts with "_". */
    public function put(string $key, mixed $value): void
    {
        // In place, keeping the bag's order: putting a value again as it was leaves the row unchanged, so nothing is written.
        $data = $this->model->data ?? [];
        $data[$key] = $value;
        $this->model->data = $data;
        $this->dirty = true;
    }

    /** Leave the flow: its state and scratch go, the chat's own facts stay. */
    public function clear(): void
    {
        $this->model->state = null;
        $this->model->data = $this->facts();
        $this->dirty = true;
    }

    /**
     * clear(), written at once: for a tap on another flow's screen, whose handler may still fail or read the chat again
     * (claim()) — the step it left must not come back with either.
     */
    public function leave(): void
    {
        $this->clear();
        $this->save();
    }

    /**
     * Leave the step `$state` after all, though what was to follow it failed: what the handler kept meanwhile is dropped,
     * and a chat another update brought to a step since stays there.
     */
    public function leaveAfterFailure(string $state): void
    {
        if ($this->claim($state)) {
            $this->reload();
            $this->leave();
        }
    }

    /**
     * Leave the flow at a last step that must run once (a broadcast sent, a link changed): one conditional update of
     * the stored state, so of two taps at the same moment only one gets true. The other — or a tap on an old message
     * after the chat moved on — changes nothing: the chat is read again as stored, so what the tap that won wrote, or the
     * step the chat is at now, is never written over.
     */
    public function claim(string $state): bool
    {
        $claimed = $this->model->newQuery()->whereKey($this->model->getKey())->where('state', $state)->update(['state' => null]) === 1;
        if (!$claimed) {
            $this->reload();

            return false;
        }

        $this->clear();
        // The row holds no state now, so a step entered again after all (a start refused at the last moment) is written.
        $this->model->syncOriginalAttribute('state');

        return true;
    }

    public function showsReplyKeyboard(): bool
    {
        return $this->get(self::REPLY_KEYBOARD) === true;
    }

    /** What the message just sent did to the reply keyboard: put one on the client's screen, or took it away. */
    public function markReplyKeyboard(bool $shown): void
    {
        $this->put(self::REPLY_KEYBOARD, $shown);
    }

    /** Keep what a /start link carried while a gate holds the customer back (the phone asked for, a channel to join). */
    public function keepStartLink(string $argument): void
    {
        $this->put(self::START_LINK, ['link' => $argument, 'at' => now()->getTimestamp()]);
    }

    /**
     * The /start link a gate held back, taken: it opens once, with the update that got through. Null when none waits, or
     * the one kept is over an hour old (it goes all the same).
     */
    public function takeStartLink(): ?string
    {
        $kept = $this->get(self::START_LINK);
        if ($kept === null) {
            return null;
        }

        $data = $this->model->data ?? [];
        unset($data[self::START_LINK]);
        $this->model->data = $data;
        $this->dirty = true;

        $link = is_array($kept) && (int) ($kept['at'] ?? 0) >= now()->getTimestamp() - self::START_LINK_WAITS ? ($kept['link'] ?? null) : null;

        return is_string($link) ? $link : null;
    }

    /**
     * Read the chat's row again, as another update of the chat left it while this one waited for its turn (the shop's
     * management, AdminHandler): what that one saved is what this one sees. Changes not saved yet are dropped.
     */
    public function reload(): void
    {
        if ($this->model->exists) {
            $this->model->refresh();
        }
        $this->dirty = false;
    }

    /**
     * The chat's row went with every other (a restore of a backup starts the chats over): made anew, for save() to write
     * what this update still holds of the chat — the state, the facts — into it.
     */
    public function startOver(): void
    {
        $held = $this->model;
        $this->model = TelegramSession::query()->createOrFirst(['chat_id' => $held->chat_id], ['data' => []]);
        $this->model->state = $held->state;
        $this->model->data = $held->data;
        $this->dirty = true;
    }

    /**
     * Write what the update changed (Eloquent skips values that are as they were) — but what the chat is owed (OWED), as
     * the row has it now: a notice may have been put down since the update read the chat, or one gone out.
     */
    public function save(): void
    {
        if (!$this->dirty) {
            return;
        }
        $dirty = $this->model->getDirty();
        if (!$this->model->exists || !isset($dirty['data'])) {
            $this->model->save();
        } elseif (!$this->isOwed() && $this->model->newQuery()->whereKey($this->model->getKey())->whereNull('data->' . self::OWED)->toBase()->update($dirty) === 1) {
            // Owed nothing then nor now, as nearly every chat: one write.
            $this->model->syncOriginal();
        } else {
            $this->model->getConnection()->transaction(function (): void {
                $stored = $this->model->newQuery()->whereKey($this->model->getKey())->lockForUpdate()->value('data');
                $data = $this->model->data ?? [];
                unset($data[self::OWED]);
                $this->model->data = $data + array_intersect_key(is_array($stored) ? $stored : [], [self::OWED => true]);
                $this->model->save();
            });
        }
        $this->dirty = false;
    }

    /** Whether the chat was owed a message as the update began. */
    public function isOwed(): bool
    {
        return $this->get(self::OWED) !== null;
    }

    /** @return array<string, mixed> The chat's own facts in the data bag: what outlives a flow. */
    private function facts(): array
    {
        return array_filter($this->model->data ?? [], static fn(string $key): bool => str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY);
    }
}
