<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Telegram\Models\TelegramSession;

/**
 * A «✔️» of the bot's management whose process died once the work was done, before its chat was saved — for a BotTestCase:
 * the draft is there still, and the owner presses the same button again.
 */
trait UnsavedChat
{
    /** The owner presses `$button`, then — `$meanwhile` done — again with the chat as it was before the first press. */
    protected function pressedAgainUnsaved(string $button, ?\Closure $meanwhile = null): void
    {
        $chat = TelegramSession::query()->where('chat_id', self::OWNER)->firstOrFail();
        $before = $chat->getRawOriginal();
        $this->tapAs($button);
        if ($meanwhile !== null) {
            $meanwhile();
        }
        TelegramSession::query()->whereKey($chat->id)->toBase()->update(['state' => $before['state'], 'data' => $before['data']]);
        $this->tapAs($button);
    }
}
