<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Services;

use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;
use Psr\Log\LoggerInterface;

/**
 * What keeps an agent's bot from running (its token refused, its updates taken elsewhere), kept on its row
 * (`bots.problem`) for the agent and the owner, and cleared once it runs again. The main bot's trouble goes to the log.
 */
final class BotHealth
{
    /** Telegram refuses the token (revoked in @BotFather): the agent hands over a new one from the main bot. */
    public const TOKEN_REFUSED = "تلگرام توکن این ربات را نمی‌پذیرد؛ توکن تازه را از \u{200E}@BotFather بگیرید و از ربات اصلی، بخش «ربات من»، بفرستید.";

    /** Another program takes the bot's updates: a second poller, or a webhook set for it elsewhere. */
    public const TOKEN_IN_USE = 'این ربات جای دیگری هم اجرا می‌شود (برنامه دیگری با همین توکن پیام‌هایش را می‌گیرد)؛ آن را متوقف کنید.';

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * A refusal that means the bot cannot run (token refused, updates taken elsewhere) is logged and kept on an agent's
     * row; true then. One already on the row is not logged again: the poller asks a refused bot every minute. Anything
     * else (out of reach, a flood) is the caller's to wait out: false.
     */
    public function refused(Bot $bot, TelegramApiException $e): bool
    {
        $problem = match ($e->refusal()) {
            Refusal::TokenRejected => self::TOKEN_REFUSED,
            Refusal::Conflict => self::TOKEN_IN_USE,
            default => null,
        };
        if ($problem === null) {
            return false;
        }

        if (!$bot->isMain() && $bot->problem === $problem) {
            return true;
        }
        $this->logger->warning('Bot #{bot} cannot run: {message}', ['bot' => $bot->id, 'message' => $e->getMessage()]);
        if (!$bot->isMain()) {
            $bot->forceFill(['problem' => $problem])->save();
        }

        return true;
    }

    /** The bot runs: what kept it from running is over. */
    public function running(Bot $bot): void
    {
        if (!$bot->isMain() && $bot->problem !== null) {
            $bot->forceFill(['problem' => null])->save();
        }
    }
}
