<?php

declare(strict_types=1);

namespace App\Modules\Telegram;

use App\Core\Database\ChangeFeed;
use App\Core\Logging\Redact;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Update\ReceivedUpdates;
use Illuminate\Support\Carbon;

/**
 * The current bot's runtime state, which the dashboard reads to say "webhook", "polling" or "offline": the webhook it
 * registered, the poller's heartbeat, and when the last update arrived.
 */
final class BotState
{
    private const WEBHOOK_URL = 'telegram.webhook_url';
    private const WEBHOOK_UPDATES = 'telegram.webhook_updates';
    private const POLL_HEARTBEAT_AT = 'telegram.poll_heartbeat_at';

    public function __construct(
        private readonly Settings $settings,
        private readonly ReceivedUpdates $updates,
        private readonly ChangeFeed $feed,
        private readonly BotApi $api,
    ) {}

    /**
     * The bot was put on its webhook at `$url`, kept with its secret masked (Redact): the settings go into every backup,
     * which a shop's admin downloads — and only whether there is one is ever read. `$updates`: the kinds of update it was
     * registered for, kept with the Telegram id of the bot they are of: a shop's token may be replaced by another bot's.
     *
     * @param list<string> $updates
     */
    public function webhookSet(string $url, array $updates): void
    {
        $this->settings->set(self::WEBHOOK_URL, Redact::text($url));
        $this->settings->set(self::WEBHOOK_UPDATES, ['bot' => $this->api->botId(), 'kinds' => $updates]);
    }

    /** The bot was taken off its webhook. */
    public function webhookCleared(): void
    {
        $this->settings->forget(self::WEBHOOK_URL);
        $this->settings->forget(self::WEBHOOK_UPDATES);
    }

    /** The poller is alive — said quietly: it would have every open settings page read again with each poll. */
    public function heartbeat(): void
    {
        $this->feed->quietly(fn() => $this->settings->set(self::POLL_HEARTBEAT_AT, now()->toIso8601String()));
    }

    /** The webhook URL registered (bot:webhook:set, the panel), its secret masked; null in polling mode. */
    public function webhookUrl(): ?string
    {
        $url = $this->settings->get(self::WEBHOOK_URL);

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * The kinds of update the webhook was registered for; null for none registered, one of another bot than the shop has
     * now, or one from before the shop kept them.
     *
     * @return list<string>|null
     */
    public function webhookUpdates(): ?array
    {
        $kept = $this->settings->get(self::WEBHOOK_UPDATES);
        $kinds = is_array($kept) ? $kept['kinds'] ?? null : null;

        return is_array($kinds) && ($kept['bot'] ?? null) === $this->api->botId() ? array_values(array_filter($kinds, is_string(...))) : null;
    }

    /** When the poller last said it is alive; null when it never did. */
    public function heartbeatAt(): ?Carbon
    {
        $value = $this->settings->get(self::POLL_HEARTBEAT_AT);

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }

    /** When the bot last got an update, by webhook or poll. */
    public function lastUpdateAt(): ?Carbon
    {
        return $this->updates->lastAt();
    }
}
