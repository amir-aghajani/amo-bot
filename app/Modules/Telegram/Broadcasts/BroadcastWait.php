<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Broadcasts;

use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;

/**
 * Why the current shop's broadcasts stand still, kept while they do: Telegram out of reach, or refusing the bot's token.
 * One for all of the shop's runs, as the bot is one; said on each that is being sent. With it, the customer a run is
 * stopped at by their own message, for the run to go on without them in the end (tried()).
 */
final class BroadcastWait
{
    public const UNREACHABLE = 'تلگرام در دسترس نیست و ارسال فعلا ایستاده است؛ تلگرام که در دسترس بود، ارسال خودکار ادامه پیدا می‌کند.';

    public const TOKEN_REJECTED = 'تلگرام توکن ربات را نمی‌پذیرد و ارسال فعلا ایستاده است؛ توکن درست که ثبت شد، ارسال خودکار ادامه پیدا می‌کند.';

    private const KEY = 'telegram.broadcasts_wait';

    /** The customer each run is stopped at by their own message (tried()), and how many runs are remembered. */
    private const STUCK = 'telegram.broadcasts_stuck';
    private const STUCK_KEPT = 5;

    public function __construct(private readonly Settings $settings) {}

    /** What the last batch stopped on, worded for the shop's admins; null while messages go. */
    public function why(): ?string
    {
        return match ($this->settings->get(self::KEY)) {
            Refusal::Unreachable->name => self::UNREACHABLE,
            Refusal::TokenRejected->name => self::TOKEN_REJECTED,
            default => null,
        };
    }

    /** A batch stopped on `$e`, a message that certainly did not go; a flood limit is over too soon to be told. */
    public function on(TelegramApiException $e): void
    {
        $kind = $e->refusal();
        if ($kind !== Refusal::FloodWait && $this->settings->get(self::KEY) !== $kind->name) {
            $this->settings->set(self::KEY, $kind->name);
        }
    }

    /**
     * One more batch of the run `$run` stopped by the customer `$user` alone: how many times in a row they did. Kept for
     * the last few runs: one cancelled while it waited leaves its count behind.
     */
    public function tried(int $run, int $user): int
    {
        $stuck = $this->stuck();
        [$who, $times] = $stuck[$run] ?? [0, 0];
        $times = $who === $user ? $times + 1 : 1;
        unset($stuck[$run]);
        $this->settings->set(self::STUCK, array_slice($stuck + [$run => [$user, $times]], -self::STUCK_KEPT, null, true));

        return $times;
    }

    /** The run is past the customer it was at. */
    public function passed(int $run): void
    {
        $stuck = $this->stuck();
        if (!isset($stuck[$run])) {
            return;
        }
        unset($stuck[$run]);
        $stuck === [] ? $this->settings->forget(self::STUCK) : $this->settings->set(self::STUCK, $stuck);
    }

    /** @return array<int, array{int, int}> By run: the customer it is at, and the batches they stopped */
    private function stuck(): array
    {
        $kept = $this->settings->get(self::STUCK);

        return is_array($kept) ? $kept : [];
    }

    /** Messages go (again). */
    public function over(): void
    {
        if ($this->settings->get(self::KEY) !== null) {
            $this->settings->forget(self::KEY);
        }
    }
}
