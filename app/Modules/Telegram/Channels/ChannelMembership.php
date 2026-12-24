<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Channels;

use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Models\BotChannel;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;

/**
 * Whether a customer has joined the required channels, asked of Telegram per channel. A confirmed membership is trusted
 * for RECHECK_AFTER seconds, in the chat and through the Store API alike (the website, the mini app): one record per
 * shop, customer and list of channels, kept in the throttle folder (RateLimiter: a window that opens as it is
 * confirmed), so a check in either spares the other — and a list that changed is asked again. The rule holds while on,
 * for everyone but whoever manages the shop (AdminSeats::exempt()). A channel Telegram cannot answer for counts as
 * joined and, the channel itself the reason, is flagged for the admin: a broken channel must not lock the shop.
 */
final class ChannelMembership
{
    /** Seconds a confirmed membership is trusted before it is looked up again. */
    public const RECHECK_AFTER = 300;

    private const JOINED = ['creator', 'administrator', 'member'];

    public function __construct(
        private readonly BotSettings $settings,
        private readonly BotApi $api,
        private readonly LoggerInterface $logger,
        private readonly AdminSeats $seats,
        private readonly RateLimiter $confirmed,
    ) {}

    /**
     * The channels the customer has still to join, in the order they are shown — none while the rule is off, for whoever
     * manages the shop or the owner's open link being opened (AdminSeats::passGates()), or while a recent check holds
     * (`$fresh` asks Telegram whatever it says: "عضو شدم"). A channel with no way in (BotChannel::link()) is not asked: no
     * one could join it.
     *
     * @return list<BotChannel>
     */
    public function missing(Context $ctx, bool $fresh = false): array
    {
        if (!$this->settings->joinRequired() || $this->seats->passGates($ctx)) {
            return [];
        }

        return $this->lookedUp(self::joinable(), $ctx->user->telegram_id, $fresh);
    }

    /**
     * The channels a customer outside the chat has still to join (the Store API: the website, the mini app) — none while
     * the rule is off, for whoever manages the shop (AdminSeats::exempt(), as in the chat), for a customer without a
     * Telegram account (whom the rule cannot hold), or while a recent check holds, the chat's too. `$asking` runs once
     * just before Telegram is asked — never when it is not —, to count the request (or refuse it by throwing).
     *
     * @param (\Closure(): void)|null $asking
     * @return list<BotChannel>
     */
    public function missingFor(User $user, ?\Closure $asking = null): array
    {
        if (!$this->settings->joinRequired() || $user->telegram_id === null || $this->seats->exempt($user)) {
            return [];
        }

        return $this->lookedUp(self::joinable(), $user->telegram_id, asking: $asking);
    }

    /**
     * The channels of `$channels` the customer has still to join: none while a membership confirmed within RECHECK_AFTER
     * holds for this list (`$fresh` asks Telegram whatever it says), else asked of Telegram — `$asking` run first — and,
     * none missing, trusted from now on. A throttle folder that cannot be read or written only costs the trust: Telegram
     * is asked.
     *
     * @param Collection<int, BotChannel> $channels
     * @param (\Closure(): void)|null $asking
     * @return list<BotChannel>
     */
    private function lookedUp(Collection $channels, int $telegramId, bool $fresh = false, ?\Closure $asking = null): array
    {
        if ($channels->isEmpty()) {
            return [];
        }
        $record = 'channels-joined|' . CurrentBot::id() . '|' . $telegramId . '|' . implode(',', $channels->pluck('chat_id')->all());

        try {
            if (!$fresh && $this->confirmed->availableIn($record, 1) > 0) {
                return [];
            }
        } catch (ThrottleUnavailableException) {
            // Nothing trusted: asked below.
        }

        if ($asking !== null) {
            $asking();
        }
        $missing = $this->unjoined($channels, $telegramId);
        if ($missing === []) {
            try {
                $this->confirmed->hit($record, self::RECHECK_AFTER);
            } catch (ThrottleUnavailableException) {
                // Not kept: asked again next time.
            }
        }

        return $missing;
    }

    /** @return Collection<int, BotChannel> The required channels someone can join, in their order. */
    private static function joinable(): Collection
    {
        return BotChannel::ordered()->get()->filter(static fn(BotChannel $channel): bool => $channel->link() !== null)->values();
    }

    /**
     * @param Collection<int, BotChannel> $channels
     * @return list<BotChannel>
     */
    private function unjoined(Collection $channels, int $telegramId): array
    {
        return array_values(array_filter($channels->all(), fn(BotChannel $channel): bool => !$this->isMember($channel, $telegramId)));
    }

    /**
     * One channel asked of Telegram. Unanswered counts as joined; when the channel itself is the reason — not a moment's
     * outage, a token Telegram no longer takes, nor a refusal about this one customer (an id it does not know there) —, it is
     * flagged for the admin.
     */
    private function isMember(BotChannel $channel, int $telegramId): bool
    {
        try {
            $member = $this->api->getChatMember($channel->chat_id, $telegramId);
        } catch (TelegramApiException $e) {
            $this->logger->warning('Membership check for channel {chat} failed: {message}', ['chat' => $channel->chat_id, 'message' => $e->getMessage()]);
            if ($channel->bot_is_admin && !$e->refusal()->isTransient() && !$e->is(Refusal::TokenRejected) && !Refusal::aboutTheUser($e->getMessage())) {
                $channel->forceFill(['bot_is_admin' => false, 'checked_at' => now()])->save();
            }

            return true;
        }

        $status = (string) ($member['status'] ?? '');

        return in_array($status, self::JOINED, true) || ($status === 'restricted' && ($member['is_member'] ?? false) === true);
    }
}
