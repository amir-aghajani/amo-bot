<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Auth\Actor;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\DTO\KeptGift;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\KeptGifts;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The wheel's and the draw's prizes that are owed (Rewards::owe()) and nobody could say were given (PrizeState::Unsure):
 * the panel took the call and never answered, or the process died with one in hand. Each is settled later, once, its
 * customer and the report group told:
 * - Traffic and days are looked for on their panel (ProvisioningService::fateOf()): there, they are given; not there, they
 *   were not — a spin's cost goes back and it counts for no cooldown; a winner stays one support may still give it to,
 *   nobody drawn in their place. Never sent anew here. Days a package panel may have sold cannot be looked for: the prize
 *   stays unsure, for support.
 * - Toman and a plan's free service are the shop's own to tell: given now, unless they were (finish()).
 */
final class HeldPrizes
{
    /** The words of a spin whose prize was looked for and not found. */
    public const NOT_FOUND = 'جایزه به سرویس اضافه نشده بود.';

    /** What the report group reads a prize is of. */
    public const WHEEL = 'گردونه شانس';
    public const DRAW = 'قرعه‌کشی شبانه';

    public function __construct(
        private readonly KeptGifts $gifts,
        private readonly Rewards $rewards,
        private readonly ProvisioningService $provisioning,
        private readonly WalletService $wallet,
        private readonly TrafficPool $pool,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /** Settle the current shop's prizes whose time to be looked for has come, until `$until`. */
    public function settle(float $until): void
    {
        foreach ($this->gifts->due([GiftFor::SPIN, GiftFor::WINNER], CurrentBot::id()) as $kept) {
            if (microtime(true) >= $until) {
                return;
            }
            try {
                $this->settled($kept);
            } catch (ProviderException|ServiceBusyException $e) {
                $this->logger->info('Whether the prize of {kind} {id} was given is not known yet: {message}', ['kind' => $kept->kind, 'id' => $kept->id, 'message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('The prize of {kind} {id} could not be settled: {message}', ['kind' => $kept->kind, 'id' => $kept->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * A prize of traffic or days whose panel may have it: the service it went to kept on its row, and the report group
     * told of a spin's (a draw's winners are in its own report).
     */
    public function hold(WheelSpin|LotteryWinner $prize, User $customer, string $words, Subscription $service): void
    {
        $prize->forceFill(['subscription_id' => $service->id])->save();
        if ($prize instanceof WheelSpin) {
            $this->reports->prizeUnsure($customer, self::WHEEL, $words, $service);
        }
    }

    /** @throws ProviderException|ServiceBusyException */
    private function settled(KeptGift $kept): void
    {
        $prize = $kept->kind === GiftFor::SPIN ? WheelSpin::query()->with('user')->find($kept->id) : LotteryWinner::query()->with(['user', 'draw.prizePlan'])->find($kept->id);
        if ($prize === null || $prize->state() !== PrizeState::Unsure) {
            $this->gifts->forget($kept);

            return;
        }
        $reward = $prize instanceof WheelSpin ? Reward::of($prize->kind, $prize->amount, Plan::query()->find($kept->number('plan'))) : $prize->draw->reward();
        if ($reward === null || !$reward->kind->onService()) {
            $this->finish($prize, $kept, $reward);

            return;
        }
        $service = Subscription::query()->with(['server', 'user', 'plan'])->find($kept->service);
        if ($service !== null && $service->server->isBackingOff()) {
            return;
        }
        $words = Lottery::kept($reward);

        $given = match (true) {
            $service !== null => $this->provisioning->fateOf($service, $kept),
            $kept->is('landed') => true,
            // The service deleted since: days its package panel may have sold are no more known than they were.
            $kept->is('package') => null,
            default => false,
        };
        if ($given === null) {
            // Nothing to look for: support's from here. One whose process died was not told of yet.
            $now = $this->db->transaction(fn(): ?KeptGift => $this->gifts->take($kept), Ledger::ATTEMPTS);
            if ($now !== null && !$now->unsure) {
                $prize->forceFill(['subscription_id' => $service?->id])->save();
                $this->reports->prizeUnsure($prize->user, $prize instanceof WheelSpin ? self::WHEEL : self::DRAW, $words, $service);
            }

            return;
        }

        $won = $given
            ? $this->db->transaction(fn(): bool => $this->gifts->take($kept) !== null && $prize->settle($prize instanceof WheelSpin ? null : $words, $service?->id), Ledger::ATTEMPTS)
            : $this->giveBack($kept, $prize->user, $service, static fn(): bool => $prize->settle($prize instanceof WheelSpin ? self::NOT_FOUND : PrizeState::NotGiven->value, $service?->id));
        if (!$won) {
            return;
        }

        $this->reports->prizeSettled($prize->user, $prize instanceof WheelSpin ? self::WHEEL : self::DRAW, $words, $service, $given);
        match (true) {
            $given && $service !== null => $this->notifier->prizeAdded($prize->user, $service, $words),
            $given => null,
            $prize instanceof WheelSpin => $this->notifier->wheelPrizeNotAdded($prize->user, $prize->label, $kept->number('cost') > 0),
            default => $this->notifier->lotteryPrizeNotAdded($prize->user, $words),
        };
    }

    /**
     * A prize of Toman or of a plan's free service whose process died. Whether it was given is no question: the wallet's line
     * settles it in its own transaction, and the service's order is kept with it (Rewards::openKept()). So it is given now —
     * the same order settled, never a second —, or, when it cannot be, settled as not given.
     *
     * @throws ServiceBusyException another process settled it
     */
    private function finish(WheelSpin|LotteryWinner $prize, KeptGift $kept, ?Reward $reward): void
    {
        $spin = $prize instanceof WheelSpin;
        $of = $spin ? self::WHEEL : self::DRAW;
        $words = $reward !== null ? Lottery::kept($reward) : ($spin ? $prize->label : RewardKind::Plan->label());
        $for = new GiftFor($kept->kind, $kept->id, static function (?Subscription $service, ?Order $order) use ($prize, $spin, $words): void {
            $prize->settle($spin ? null : $words, $service?->id, $order?->id);
        });
        try {
            // Its plan deleted since: no service to make.
            $given = $this->rewards->give($prize->user, $reward ?? throw new RewardUnavailableException(RewardUnavailableException::NO_SERVER), $spin ? LuckyWheel::REASON : Lottery::REASON, tell: false, for: $for);
        } catch (ServiceBusyException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $why = LuckyWheel::why($e);
            if ($this->giveBack($kept, $prize->user, null, static fn(): bool => $prize->settle($spin ? $why : PrizeState::NotGiven->value))) {
                $this->logger->log(Rewards::failureLevel($e), 'The prize of {kind} {id}, left by a process that died, could not be given: {message}', ['kind' => $kept->kind, 'id' => $kept->id, 'message' => $e->getMessage(), 'exception' => $e]);
                $this->reports->prizeSettled($prize->user, $of, $words, null, false);
                // A draw's winner was told nothing yet, and hears from support.
                if ($spin) {
                    $this->notifier->wheelPrizeFailed($prize->user, $prize->label, $why, $kept->number('cost') > 0);
                }
            }

            return;
        }

        $this->rewards->sendQuietly($given, "{$kept->kind} {$kept->id}");
        $this->reports->prizeGivenLate($prize->user, $of, $words, $given->subscription);
        $spin ? $this->notifier->wheelPrizeGiven($prize->user, $prize->label, $given) : $this->notifier->lotteryWon($prize->user, $given->reward);
    }

    /**
     * A prize that was certainly not given: in one transaction, `$settle` (what the spin or the winner then says) with what
     * was spent on it back — a spin's cost, an agent's traffic — and nothing owed any more. Once: false when another process
     * settled it first.
     *
     * @param \Closure(): bool $settle Database work alone; false when it was settled already
     */
    public function notGiven(User $customer, GiftFor $for, ?Subscription $service, \Closure $settle): bool
    {
        $kept = $this->gifts->kept($for, $service);

        return $kept !== null && $this->giveBack($kept, $customer, $service, $settle);
    }

    /**
     * @param \Closure(): bool $settle
     * @throws ServiceBusyException it was sent since `$kept` was read, by a process that had only stalled
     */
    private function giveBack(KeptGift $kept, User $customer, ?Subscription $service, \Closure $settle): bool
    {
        return $this->db->transaction(function () use ($kept, $customer, $service, $settle): bool {
            // As it is kept now: a process that only stalled may have drawn its traffic since it was read.
            $now = $this->gifts->take($kept);
            if ($now !== null && $now->sent() && !$kept->sent()) {
                throw new ServiceBusyException();
            }
            if ($now === null || !$settle()) {
                return false;
            }
            if ($now->number('cost') > 0) {
                $this->wallet->credit($customer, $now->number('cost'), LuckyWheel::LINE_REFUND);
            }
            if ($now->number('pool') > 0) {
                $this->pool->giveBackExtension(Bot::query()->findOrFail($now->shop), $now->number('pool'), $service->remote_name ?? '', Actor::system());
            }

            return true;
        }, Ledger::ATTEMPTS);
    }
}
